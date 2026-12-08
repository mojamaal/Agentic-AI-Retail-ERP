<?php
/**
 * Background agents: they monitor the business without being asked, raise issues and
 * opportunities (ai_insights) and prepare proposals (ai_actions) that a person approves.
 * Run by cron/agents.php (Task Scheduler) and lazily from the dashboard.
 * Deterministic rules on real data — no model call is needed to detect a condition.
 */
require_once __DIR__ . '/agent.php';
require_once __DIR__ . '/../forecast/prescribe.php';

const AGENT_INTERVAL_MIN = 30;

function run_agents(bool $force = false): array
{
    if (!$force) {
        $last = scalar('SELECT MAX(created_at) FROM ai_agent_runs');
        if ($last && strtotime($last) > time() - AGENT_INTERVAL_MIN * 60) return [];
    }
    if (!(int) scalar("SELECT GET_LOCK('calimax_ai_agents', 0)")) return [];
    $out = [];
    try {
        // Agents look at the whole business, whatever branch the viewer has selected.
        with_branch(null, function () use (&$out) {
            foreach (['inventory', 'procurement', 'sales', 'pricing', 'customer', 'order', 'finance', 'operations'] as $agent) {
                $t = microtime(true); $found = 0; $proposed = 0; $error = null; $seen = [];
                try {
                    $add = function (string $key, string $kind, string $severity, string $title, string $detail, string $prompt, string $link, string $perm, ?int $branch = null) use ($agent, &$found, &$seen) {
                        $k = "$agent:$key"; $seen[] = $k; $found++;
                        db()->prepare("INSERT INTO ai_insights (agent, kind, severity, title, detail, prompt, link, permission, branch_id, dedupe_key) VALUES (?,?,?,?,?,?,?,?,?,?)
                            ON DUPLICATE KEY UPDATE title = VALUES(title), detail = VALUES(detail), severity = VALUES(severity), updated_at = NOW(),
                            status = IF(status = 'done', 'open', status)")->execute([$agent, $kind, $severity, mb_substr($title, 0, 190), $detail, $prompt, $link, $perm, $branch, $k]);
                    };
                    $proposed = (int) ("agent_$agent")($add);
                    // Conditions that no longer hold are closed automatically.
                    $ph = $seen ? ' AND dedupe_key NOT IN (' . implode(',', array_fill(0, count($seen), '?')) . ')' : '';
                    db()->prepare("UPDATE ai_insights SET status = 'done', updated_at = NOW() WHERE agent = ? AND status = 'open'$ph")->execute([$agent, ...$seen]);
                } catch (Throwable $e) { $error = mb_substr($e->getMessage(), 0, 255); error_log("Agent $agent failed: " . $e->getMessage()); }
                db()->prepare('INSERT INTO ai_agent_runs (agent, found, proposed, error, duration_ms) VALUES (?,?,?,?,?)')->execute([$agent, $found, $proposed, $error, (int) ((microtime(true) - $t) * 1000)]);
                $out[$agent] = compact('found', 'proposed', 'error');
            }
        });
    } finally {
        scalar("SELECT RELEASE_LOCK('calimax_ai_agents')");
    }
    return $out;
}

/** Open insights this user may see, most severe first. */
function open_insights(int $limit = 50, ?string $kind = null): array
{
    $out = [];
    $r = rows("SELECT i.*, u.full_name AS assignee FROM ai_insights i LEFT JOIN users u ON u.id = i.assigned_to WHERE i.status = 'open'" . ($kind ? ' AND i.kind = ' . db()->quote($kind) : '') . " ORDER BY FIELD(i.severity,'high','medium','low'), i.updated_at DESC, i.id");
    $b = current_branch_id();
    foreach ($r as $x) {
        if (!can($x['permission'])) continue;
        if ($x['branch_id'] && (($b !== null && (int) $x['branch_id'] !== $b) || (!user_has_all_branches() && !isset(accessible_branches()[(int) $x['branch_id']])))) continue;
        $out[] = $x;
        if (count($out) >= $limit) break;
    }
    return $out;
}

/**
 * Replenishment workflow: inventory detects the shortage → demand is measured → procurement
 * compares suppliers → finance checks the budget → the orchestrator prepares a requisition
 * for human approval. Nothing is ordered until someone approves.
 */
function agent_inventory(callable $add): int
{
    $risk = stockout_risk(10, null, 40);
    $proposed = 0;
    $budget = purchase_budget_status();
    $warehouse = (int) (scalar("SELECT id FROM branches WHERE type = 'warehouse' AND is_active = 1 LIMIT 1") ?: 1);
    foreach (array_slice(array_filter($risk, fn($x) => $x['runs_out_before_resupply']), 0, 6) as $x) {
        $vid = (int) $x['variant_id'];
        $plan = replenishment_plan($vid);
        $detail = "Stock cover is about {$x['days_cover']} days ({$x['available']} available, {$x['daily_sales']} sold a day). " . ((int) $x['incoming'] ? "{$x['incoming']} on order, expected " . fmt_date($x['eta']) . '.' : 'Nothing is on order; supplier lead time is ' . $x['lead_days'] . ' days.');
        $add("stockout:$vid", 'issue', $x['days_cover'] <= 4 ? 'high' : 'medium', $x['product'] . ' — stock-out risk', $detail, 'Explain the stock-out risk for ' . $x['product'] . ' and recommend what to do', '/reports/insights.php?view=replenishment', 'inventory.view');

        if (setting('ai_auto_replenish', '1') !== '1' || !$plan || !$plan['recommended'] || $plan['quantity'] <= 0) continue;
        // Skip when a decision is already pending or was made recently.
        if (scalar("SELECT COUNT(*) FROM ai_actions WHERE dedupe_key = ? AND (status = 'proposed' OR created_at > NOW() - INTERVAL 3 DAY)", ["replenish:$vid"])) continue;
        if (scalar("SELECT COUNT(*) FROM purchase_requisition_items i JOIN purchase_requisitions r ON r.id = i.requisition_id WHERE i.variant_id = ? AND r.status IN ('pending','approved')", [$vid])) continue;
        $s = $plan['recommended']; $qty = $plan['quantity']; $cost = $qty * (float) $s['unit_price'];
        $transfers = transfer_opportunities(null, 2, $x['product']);
        $preview = implode("\n", array_filter([
            "1. **Inventory agent:** {$x['available']} available ({$x['reserved']} reserved), selling {$x['daily_sales']}/day, about {$x['days_cover']} days of cover.",
            "2. **Demand:** {$x['sold']} units sold in 30 days; {$x['incoming']} already on order.",
            '3. **Procurement agent:** ' . implode('; ', array_map(fn($z) => $z['supplier'] . ' ' . format_money($z['unit_price']) . ' / ' . $z['lead_days'] . ' days', $plan['suppliers'])) . ". Recommended: **{$s['supplier']}**.",
            '4. **Finance agent:** cost ' . format_money($cost) . ', budget left this month ' . format_money($budget['remaining']) . ($cost > $budget['remaining'] ? ' — ⚠️ exceeds budget' : ' — within budget') . '.',
            $transfers ? '   Also consider transferring stock: ' . $transfers[0]['surplus_at'] . ' holds ' . $transfers[0]['surplus_qty'] . '.' : '',
            "**Order {$qty} × {$x['product']}** to the warehouse. " . $plan['explanation'],
        ]));
        $args = ['branch' => $warehouse, 'supplier_id' => (int) $s['supplier_id'], 'items' => [['variant_id' => $vid, 'qty' => $qty, 'name' => $x['product'], 'unit_cost' => (float) $s['unit_price']]], 'reason' => 'AI replenishment: stock-out risk', 'explanation' => $plan['explanation']];
        db()->prepare("INSERT INTO ai_actions (user_id, branch_id, agent, tool, title, preview, args, risk, dedupe_key) VALUES (NULL, ?, 'inventory', 'create_requisition', ?, ?, ?, 'medium', ?)")
            ->execute([$warehouse, "Replenish {$x['product']}: {$qty} units from {$s['supplier']}", $preview, json_encode($args), "replenish:$vid"]);
        $proposed++;
    }
    $t = transfer_opportunities(null, 6);
    if ($t) $add('redistribute', 'opportunity', 'medium', 'Excess stock can be redistributed', implode(' ', array_map(fn($x) => "{$x['surplus_qty']} × {$x['product']} at {$x['surplus_at']} while {$x['short_at']} has {$x['short_qty']}.", array_slice($t, 0, 2))), 'Prepare a transfer of ' . $t[0]['product'] . ' from ' . $t[0]['surplus_at'] . ' to ' . $t[0]['short_at'], '/reports/insights.php?view=transfers', 'transfers.view');
    $slow = slow_movers(60, null, 0, 100);
    if ($slow) $add('slow', 'opportunity', 'low', count($slow) . ' product(s) have not sold in 60 days', format_money(array_sum(array_column($slow, 'stock_value'))) . ' of stock at cost is not moving.', 'Which products have not sold in the last 60 days?', '/reports/insights.php?view=slow', 'reports.view');
    $neg = (int) scalar('SELECT COUNT(*) FROM branch_stock WHERE stock_qty < 0');
    if ($neg) $add('negative', 'issue', 'high', "$neg stock record(s) are negative", 'This points to a stock discrepancy; run a stock count.', 'Show stock discrepancies', '/inventory/counts.php', 'inventory.view');
    return $proposed;
}

function agent_procurement(callable $add): int
{
    foreach (array_slice(overdue_purchase_orders(), 0, 5) as $p) $add("po:{$p['id']}", 'issue', $p['days_late'] > 5 ? 'high' : 'medium', "{$p['po_number']} is {$p['days_late']} day(s) overdue", "{$p['supplier']} was due on " . fmt_date($p['expected_date']) . ' (' . format_money($p['total_amount']) . ').' . ($p['confirmed_at'] ? '' : ' The supplier never confirmed.'), "Draft a follow-up e-mail to {$p['supplier']} about {$p['po_number']}", '/purchase/order_view.php?id=' . $p['id'], 'purchase.manage');
    $un = rows("SELECT po.id, po.po_number, s.name FROM purchase_orders po JOIN suppliers s ON s.id = po.supplier_id WHERE po.status = 'ordered' AND po.sent_at IS NOT NULL AND po.confirmed_at IS NULL AND po.sent_at < NOW() - INTERVAL 2 DAY LIMIT 5");
    foreach ($un as $p) $add("confirm:{$p['id']}", 'issue', 'low', "{$p['po_number']} awaits supplier confirmation", "{$p['name']} has not confirmed the order.", "Draft a confirmation request to {$p['name']} for {$p['po_number']}", '/purchase/order_view.php?id=' . $p['id'], 'purchase.manage');
    $up = array_filter(price_changes(3), fn($x) => $x['change_pct'] >= 5);
    if ($up) { $x = array_values($up)[0]; $add('prices', 'issue', 'medium', count($up) . ' supplier price increase(s) in 3 months', "Largest: {$x['supplier']} {$x['product']} +{$x['change_pct']}%.", 'Which suppliers have increased their prices during the last three months?', '/reports/insights.php?view=suppliers', 'suppliers.view'); }
    $pr = (int) scalar("SELECT COUNT(*) FROM purchase_requisitions WHERE status = 'pending'");
    if ($pr) $add('requisitions', 'issue', 'medium', "$pr requisition(s) waiting for approval", 'Approve or reject them so ordering is not delayed.', 'Show requisitions waiting for approval', '/purchase/requisitions.php?status=pending', 'requisitions.approve');
    return 0;
}

function agent_sales(callable $add): int
{
    $to = date('Y-m-d', strtotime('-1 day')); $from = date('Y-m-d', strtotime('-30 days'));
    foreach (branch_comparison($from, $to)['branches'] as $b) {
        if ($b['revenue_change_pct'] === null) continue;
        if ($b['revenue_change_pct'] <= -10) $add("decline:{$b['branch_id']}", 'issue', 'high', "{$b['branch']} — sales decline", 'Sales are ' . abs($b['revenue_change_pct']) . '% below the previous 30 days.' . ($b['out_of_stock_sellers'] ? ' Out of stock now: ' . implode(', ', array_slice(array_column($b['out_of_stock_sellers'], 'product'), 0, 3)) . '.' : ''), "Why did sales decline at {$b['branch']}?", '/reports/branches.php', 'reports.view', $b['branch_id']);
        elseif ($b['revenue_change_pct'] >= 15) $add("growth:{$b['branch_id']}", 'opportunity', 'low', "{$b['branch']} — sales growing", "Up {$b['revenue_change_pct']}% on the previous 30 days. Check stock can support it.", "Is there enough stock to support the growth at {$b['branch']}?", '/reports/branches.php', 'reports.view', $b['branch_id']);
    }
    $now = array_column(sales_breakdown(date('Y-m-d', strtotime('-29 days')), date('Y-m-d'), 'category'), 'revenue', 'label');
    $prev = array_column(sales_breakdown(date('Y-m-d', strtotime('-59 days')), date('Y-m-d', strtotime('-30 days')), 'category'), 'revenue', 'label');
    foreach ($now as $c => $v) if (($p = (float) ($prev[$c] ?? 0)) > 100000 && ($g = pct_change((float) $v, $p)) >= 25) $add('catgrowth:' . $c, 'opportunity', 'low', "$c selling {$g}% faster", 'Demand is rising; confirm stock and reorder levels.', "Which $c products are at risk of running out?", '/reports/sales.php', 'reports.view');
    return 0;
}

function agent_pricing(callable $add): int
{
    $min = (float) setting('min_margin_pct', '15');
    $low = rows("SELECT COUNT(*) AS n FROM product_variants v JOIN products p ON p.id = v.product_id WHERE v.is_active = 1 AND p.status = 'active' AND v.price > 0 AND (v.price - v.cost_price) / v.price * 100 < ?", [$min])[0]['n'];
    if ($low) $add('margin', 'issue', 'medium', "$low product(s) priced below the minimum margin", "Their margin is under {$min}%.", 'Which products are priced below the minimum margin?', '/reports/insights.php?view=margins', 'products.view_cost');
    $c = promotion_candidates();
    if ($c) $add('candidates', 'opportunity', 'low', count($c) . ' overstocked product(s) could be promoted', "{$c[0]['product']} has {$c[0]['days_cover']} days of cover; up to {$c[0]['suggested_discount_pct']}% off keeps the margin.", 'Find products with high stock levels and declining sales that we could promote without selling below our minimum margin', '/reports/insights.php?view=promo', 'promotions.manage');
    $pending = (int) scalar("SELECT COUNT(*) FROM promotions WHERE status = 'pending'");
    if ($pending) $add('pending', 'issue', 'low', "$pending promotion(s) awaiting approval", 'Approve them before their start date.', 'Show promotions awaiting approval', '/promotions/index.php', 'promotions.approve');
    return 0;
}

function agent_customer(callable $add): int
{
    $risk = churn_model(500);
    if ($risk['customers']) $add('churn', 'opportunity', 'medium', count($risk['customers']) . ($risk['method'] === 'model' ? ' customers predicted likely to leave' : ' regular customers are overdue'), 'About ' . format_money(array_sum(array_column($risk['customers'], 'value_at_risk'))) . ' of quarterly spend is at stake.', 'Which customers are at risk of not coming back?', '/reports/forecast.php?tab=customers', 'marketing.manage');
    $in = customer_segment('inactive', '90', 2000);
    if ($in) $add('inactive', 'opportunity', 'medium', count($in) . ' frequent customers have gone quiet', 'They bought at least three times but nothing in the last 90 days.', 'Prepare a win-back campaign for previously frequent customers who have been inactive for 90 days', '/customers/segments.php?segment=inactive', 'marketing.manage');
    $x = customer_segment('cross_sell', 'Televisions|Audio', 2000);
    if (count($x) >= 5) $add('crosssell', 'opportunity', 'low', count($x) . ' TV buyers have no audio equipment', 'A cross-selling campaign could suit them.', 'Find customers who purchased a television but not audio equipment and prepare a campaign', '/customers/segments.php?segment=cross_sell&param=Televisions%7CAudio', 'marketing.manage');
    $t = (int) scalar("SELECT COUNT(*) FROM support_tickets WHERE status IN ('open','in_progress') AND due_date < CURDATE()");
    if ($t) $add('tickets', 'issue', 'medium', "$t customer service ticket(s) overdue", 'Customers are waiting for a resolution.', 'Show overdue service tickets', '/service/index.php?status=overdue', 'support.view');
    return 0;
}

function agent_order(callable $add): int
{
    $late = (int) scalar("SELECT COUNT(*) FROM orders WHERE due_date < CURDATE() AND status NOT IN ('delivered','collected','cancelled','backordered')");
    if ($late) $add('late', 'issue', 'high', "$late customer order(s) overdue", 'They have passed their promised date.', 'Which customer orders are overdue?', '/orders/index.php?status=overdue', 'orders.view');
    $due = (int) scalar("SELECT COUNT(*) FROM orders WHERE status = 'confirmed' AND due_date <= CURDATE() + INTERVAL 1 DAY");
    if ($due) $add('pick', 'issue', 'medium', "$due order(s) must be picked by tomorrow", 'Picking tasks are waiting in the warehouse queue.', 'Which orders are awaiting picking and due tomorrow?', '/inventory/warehouse.php?tab=picking', 'orders.fulfil');
    foreach (rows("SELECT id, order_number, branch_id FROM orders WHERE status = 'backordered' ORDER BY id LIMIT 5") as $o) {
        $items = rows('SELECT variant_id, quantity FROM order_items WHERE order_id = ?', [$o['id']]);
        $ready = $items && !array_filter($items, fn($i) => available_qty((int) $i['variant_id'], (int) $o['branch_id']) < (int) $i['quantity']);
        $add("backorder:{$o['id']}", $ready ? 'opportunity' : 'issue', 'medium', "{$o['order_number']} is backordered", $ready ? 'Stock has arrived — the order can be confirmed.' : 'Waiting for stock. Check other locations for a faster option.', "Find the best fulfilment option for order {$o['order_number']}", '/orders/view.php?id=' . $o['id'], 'orders.view', (int) $o['branch_id']);
    }
    return 0;
}

function agent_finance(callable $add): int
{
    foreach (array_slice(invoice_mismatches(), 0, 5) as $m) $add("mismatch:{$m['id']}", 'issue', 'high', 'Supplier invoice discrepancy', "{$m['supplier']} invoice {$m['invoice_number']} differs from " . ($m['po_number'] ?: 'the receipt') . ' by ' . format_money($m['difference']) . '. It is on hold until finance reviews it.', "Assign the {$m['invoice_number']} payment discrepancy to the finance officer", '/finance/invoices.php?status=disputed', 'finance.view');
    $due = invoices_due(7);
    if ($due) $add('due', 'issue', 'medium', count($due) . ' supplier invoice(s) due within 7 days', format_money(array_sum(array_column($due, 'outstanding'))) . ' outstanding.', 'Which suppliers have invoices due within the next seven days?', '/finance/invoices.php', 'finance.view');
    $dup = duplicate_expenses(60);
    if ($dup) $add('duplicates', 'issue', 'medium', 'Possible duplicated expense', "“{$dup[0]['description']}” " . format_money($dup[0]['amount']) . " appears {$dup[0]['times']} times on " . fmt_date($dup[0]['expense_date']) . '.', 'Check for unusual or duplicated expenses', '/finance/expenses.php', 'finance.view');
    $c = cashflow_forecast(45);
    if ($c && $c['lowest'] < 0) $add('cashflow', 'issue', 'high', 'Cash shortfall forecast', $c['advice'] . ' Lowest point ' . format_money($c['lowest']) . '.', 'Explain the cash flow forecast', '/reports/forecast.php?tab=cash', 'finance.view');
    $b = purchase_budget_status();
    if ($b['budget'] > 0 && $b['committed'] > $b['budget'] * 0.9) $add('budget', 'issue', 'medium', 'Purchasing budget nearly used', format_money($b['committed']) . ' of ' . format_money($b['budget']) . ' committed this month.', 'How much of the purchasing budget is left?', '/finance/invoices.php', 'finance.view');
    return 0;
}

function agent_operations(callable $add): int
{
    foreach (rows("SELECT s.id, s.branch_id, b.name, u.full_name, s.opened_at FROM cash_shifts s JOIN branches b ON b.id = s.branch_id JOIN users u ON u.id = s.cashier_id WHERE s.status = 'open' AND DATE(s.opened_at) < CURDATE()") as $s) {
        $add("shift:{$s['id']}", 'issue', 'high', "{$s['name']} — cash reconciliation not completed", "{$s['full_name']}'s drawer opened " . fmt_datetime($s['opened_at']) . ' is still open.', "How much cash should be in the drawer at {$s['name']}?", '/pos/shifts.php', 'pos.checkout', (int) $s['branch_id']);
        if (!scalar("SELECT COUNT(*) FROM tasks WHERE source = ? AND status = 'open'", ["agent:shift:{$s['id']}"])) {
            $mgr = scalar("SELECT id FROM users WHERE role = 'manager' AND branch_id = ? AND is_active = 1 LIMIT 1", [$s['branch_id']]) ?: null;
            db()->prepare('INSERT INTO tasks (branch_id, title, detail, assigned_to, due_date, source) VALUES (?,?,?,?,CURDATE(),?)')->execute([$s['branch_id'], 'Complete cash reconciliation', "Close and count {$s['full_name']}'s drawer.", $mgr, "agent:shift:{$s['id']}"]);
        }
    }
    foreach (rows("SELECT t.to_branch_id, b.name, COUNT(*) AS n FROM stock_transfers t JOIN branches b ON b.id = t.to_branch_id WHERE t.status = 'in_transit' AND t.created_at < NOW() - INTERVAL 2 DAY GROUP BY t.to_branch_id") as $r) $add("receive:{$r['to_branch_id']}", 'issue', 'medium', "{$r['name']} — {$r['n']} delivery(ies) not received", 'Transfers have been in transit for more than two days.', "Show transfers waiting to be received at {$r['name']}", '/inventory/transfers.php?status=in_transit', 'transfers.view', (int) $r['to_branch_id']);
    $sat = date('Y-m-d', strtotime(date('N') >= 6 ? 'today' : 'next saturday'));
    $gaps = staffing_gaps($sat, date('Y-m-d', strtotime("$sat +1 day")));
    if ($gaps) $add('staffing', 'issue', 'medium', count($gaps) . ' understaffed shift(s) this weekend', implode(' ', array_map(fn($g) => "{$g['branch']} {$g['day']}: {$g['scheduled']}/{$g['required']}.", array_slice($gaps, 0, 3))), 'Which branches have insufficient staff scheduled for this weekend? Propose a schedule.', '/hr/roster.php', 'hr.view');
    return 0;
}
