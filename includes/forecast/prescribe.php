<?php
/**
 * Prescriptive layer: turns forecasts into decisions — what to order, from whom and when;
 * what to move between locations; what to mark down; whether cash will cover the month;
 * and which customers to win back. Every recommendation carries its numbers and assumptions.
 */
require_once __DIR__ . '/service.php';
require_once __DIR__ . '/../analytics.php';
require_once __DIR__ . '/../procurement.php';

const FC_REVIEW_DAYS = 14;   // how often replenishment is reviewed

function fc_service_level(): float
{
    return max(50, min(99.5, (float) setting('service_level', '95'))) / 100;
}

/** Day (0 = today) on which stock is expected to run out, counting an incoming delivery. */
function fc_stockout_day(array $daily, float $onHand, float $incoming = 0, ?string $eta = null): ?int
{
    $etaDay = $eta ? max(0, (int) round((strtotime($eta) - strtotime(date('Y-m-d'))) / 86400)) : null;
    $left = $onHand;
    foreach ($daily as $i => $d) {
        if ($etaDay === $i) { $left += $incoming; $incoming = 0; }
        $left -= $d;
        if ($left < 0) return $i;
    }
    return null;
}

/** Probability that demand over the period exceeds what is available, and the expected units short. */
function fc_shortage(float $mean, float $sigma, float $available): array
{
    if ($sigma <= 0) return [$mean > $available ? 1.0 : 0.0, max(0.0, $mean - $available)];
    $k = ($available - $mean) / $sigma;
    $p = 1 - fc_phi($k);
    return [$p, max(0.0, $sigma * fc_pdf($k) + ($mean - $available) * $p)];
}

/**
 * What to order. Order-up-to level = demand over (lead time + review) + safety stock for the
 * chosen service level. The supplier is the one with the lowest purchase cost plus expected
 * margin lost while waiting (unreliable suppliers are assumed to arrive later).
 */
function reorder_plan(?int $branch = null, int $limit = 60): array
{
    fc_ensure();
    $z = fc_zscore(fc_service_level());
    $offers = [];
    foreach (rows('SELECT sp.variant_id, sp.supplier_id, s.name AS supplier, sp.unit_price, COALESCE(sp.lead_time_days, s.lead_time_days) AS lead_days, sp.min_order_qty FROM supplier_products sp JOIN suppliers s ON s.id = sp.supplier_id WHERE s.is_active = 1') as $o) $offers[(int) $o['variant_id']][] = $o;
    $onTime = [];
    foreach (supplier_performance() as $p) $onTime[(int) $p['supplier_id']] = $p['on_time_pct'] === null ? 80.0 : (float) $p['on_time_pct'];
    $pending = db()->query("SELECT i.variant_id, SUM(i.quantity) FROM purchase_requisition_items i JOIN purchase_requisitions r ON r.id = i.requisition_id WHERE r.status IN ('pending','approved') GROUP BY i.variant_id")->fetchAll(PDO::FETCH_KEY_PAIR);

    $out = [];
    foreach (stock_position($branch) as $s) {
        $vid = (int) $s['variant_id'];
        $f = fc_demand($vid, $branch, FC_HORIZON - fc_offset());
        if (!$f || array_sum(array_slice($f['daily'], 0, 30)) < 0.5) continue;
        $available = max(0, (int) $s['available']);
        $position = $available + (int) $s['incoming'] + (int) ($pending[$vid] ?? 0);
        $dailySigma = $f['sigma'] / sqrt(count($f['daily']));
        $best = null;
        foreach ($offers[$vid] ?? [['supplier_id' => null, 'supplier' => null, 'unit_price' => $s['cost_price'], 'lead_days' => $s['lead_days'], 'min_order_qty' => 1]] as $o) {
            $lead = max(1, (int) $o['lead_days']);
            $effective = (int) ceil($lead * (1 + (1 - ($onTime[(int) $o['supplier_id']] ?? 80) / 100) * 0.35));
            $horizon = min(count($f['daily']), $effective + FC_REVIEW_DAYS);
            $mean = array_sum(array_slice($f['daily'], 0, $horizon));
            $safety = $z * $dailySigma * sqrt($horizon);
            $upTo = $mean + $safety;
            $qty = $upTo - $position;
            if ($qty > 0) $qty = max((int) $o['min_order_qty'], $qty >= 20 ? (int) (ceil($qty / 10) * 10) : (int) ceil($qty));
            else $qty = 0;
            // Lost margin while waiting for this supplier.
            $waitMean = array_sum(array_slice($f['daily'], 0, $effective));
            $etaDay = $s['eta'] && (int) $s['incoming'] > 0 ? max(0, (int) ceil((strtotime($s['eta']) - time()) / 86400)) : null;
            $arrives = $etaDay !== null && $etaDay < $effective;
            [$risk, $short] = fc_shortage($waitMean, $dailySigma * sqrt($effective), $available + ($arrives ? (int) $s['incoming'] : 0));
            if ($arrives && $etaDay > 0) {   // running dry before the order already on its way lands
                [$r2, $s2] = fc_shortage(array_sum(array_slice($f['daily'], 0, $etaDay)), $dailySigma * sqrt($etaDay), $available);
                $risk = max($risk, $r2); $short = max($short, $s2);
            }
            $lost = $short * max(0, (float) $s['price'] - (float) $o['unit_price']);
            $total = $qty * (float) $o['unit_price'] + $lost;
            $choice = ['supplier_id' => $o['supplier_id'] ? (int) $o['supplier_id'] : null, 'supplier' => $o['supplier'], 'unit_price' => (float) $o['unit_price'], 'lead_days' => $lead, 'effective_lead' => $effective,
                'quantity' => $qty, 'safety_stock' => (int) ceil($safety), 'reorder_point' => (int) ceil($waitMean + $z * $dailySigma * sqrt($effective)), 'stockout_risk' => $risk, 'units_at_risk' => $short, 'lost_margin' => $lost, 'total_cost' => $total,
                'score' => (float) $o['unit_price'] + ($qty > 0 ? $lost / $qty : $lost)];
            if ($best === null || $choice['score'] < $best['score']) $best = $choice;
        }
        if ($best['quantity'] <= 0 || $position > $best['reorder_point'] + $best['safety_stock'] && $best['stockout_risk'] < 0.05) continue;
        $day = fc_stockout_day($f['daily'], $available, (int) $s['incoming'], $s['eta']);
        $urgency = $day !== null && $day <= $best['effective_lead'] ? 'Order today' : ($day !== null && $day <= $best['effective_lead'] + 7 ? 'This week' : 'Plan');
        $out[] = ['variant_id' => $vid, 'product' => $s['product'], 'available' => $available, 'incoming' => (int) $s['incoming'], 'eta' => $s['eta'], 'requested' => (int) ($pending[$vid] ?? 0),
            'forecast_14d' => round(array_sum(array_slice($f['daily'], 0, 14))), 'forecast_30d' => round(array_sum(array_slice($f['daily'], 0, 30))),
            'stockout_in_days' => $day, 'stockout_date' => $day === null ? null : date('Y-m-d', strtotime("+$day days")), 'urgency' => $urgency,
            'revenue_at_risk' => round($best['units_at_risk'] * (float) $s['price']), 'order_cost' => round($best['quantity'] * $best['unit_price']), 'accuracy_wape' => $f['wape']] + $best;
    }
    $rank = ['Order today' => 0, 'This week' => 1, 'Plan' => 2];
    usort($out, fn($a, $b) => [$rank[$a['urgency']], -$a['revenue_at_risk'], $a['stockout_in_days'] ?? 999] <=> [$rank[$b['urgency']], -$b['revenue_at_risk'], $b['stockout_in_days'] ?? 999]);
    return array_slice($out, 0, $limit);
}

/** Move stock from where forecast demand cannot use it to where it will run out. */
function rebalance_plan(int $limit = 40): array
{
    fc_ensure();
    $stock = [];
    foreach (rows("SELECT bs.variant_id, bs.branch_id, bs.stock_qty - COALESCE((SELECT SUM(quantity) FROM stock_reservations r WHERE r.variant_id = bs.variant_id AND r.branch_id = bs.branch_id AND r.status = 'active'),0) AS qty, b.name, b.type, v.price, " . VNAME . " AS product
        FROM branch_stock bs JOIN branches b ON b.id = bs.branch_id AND b.is_active = 1 AND b.type <> 'online' JOIN product_variants v ON v.id = bs.variant_id AND v.is_active = 1 JOIN products p ON p.id = v.product_id AND p.is_active = 1") as $r) $stock[(int) $r['variant_id']][(int) $r['branch_id']] = $r;
    $out = [];
    foreach ($stock as $vid => $places) {
        $need = []; $spare = [];
        foreach ($places as $b => $r) {
            $f = fc_demand($vid, $b, 30);
            if (!$f) continue 2;
            $rate = $f['units'] / 30;
            if ($r['type'] === 'store' && $rate > 0.05 && $r['qty'] < $rate * 7) $need[$b] = ['qty' => (int) ceil($rate * 21 - max(0, $r['qty'])), 'rate' => $rate, 'row' => $r];
            // A source keeps six weeks of its own demand (the warehouse keeps nothing for itself).
            $keep = $r['type'] === 'warehouse' ? 0 : (int) ceil($rate * 42);
            if ($r['qty'] - $keep >= 1) $spare[$b] = (int) $r['qty'] - $keep;
        }
        uasort($need, fn($a, $b) => $b['rate'] <=> $a['rate']);
        foreach ($need as $to => $n) {
            arsort($spare);
            foreach ($spare as $from => $have) {
                if ($from === $to || $have < 1 || $n['qty'] < 1) continue;
                $move = min($have, $n['qty']);
                $out[] = ['variant_id' => $vid, 'product' => $n['row']['product'], 'from_branch_id' => $from, 'from' => $places[$from]['name'], 'to_branch_id' => $to, 'to' => $n['row']['name'], 'quantity' => $move,
                    'to_has' => (int) $n['row']['qty'], 'to_weekly_demand' => round($n['rate'] * 7, 1), 'sales_protected' => round(min($move, $n['rate'] * 14) * (float) $n['row']['price'])];
                $spare[$from] -= $move;
                break;
            }
        }
    }
    usort($out, fn($a, $b) => $b['sales_protected'] <=> $a['sales_protected']);
    return array_slice($out, 0, $limit);
}

/**
 * Markdown optimiser for overstock. For each allowed discount it estimates 90-day gross profit
 * minus the cost of holding what is left, using an ASSUMED price elasticity (a setting) — the
 * history has too little price variation to measure it. Never below the minimum margin.
 */
function markdown_plan(?int $branch = null, int $limit = 25): array
{
    fc_ensure();
    $e = max(0.5, min(5, (float) setting('price_elasticity', '1.8')));
    $hold = max(0, (float) setting('holding_cost_pct', '2')) / 100 * 3;      // per 90 days
    $min = (float) setting('min_margin_pct', '15') / 100;
    $out = [];
    foreach (stock_position($branch) as $s) {
        $stock = (int) $s['available']; $price = (float) $s['price']; $cost = (float) $s['cost_price'];
        $f = fc_demand((int) $s['variant_id'], $branch, 30);
        if ($stock < 5 || $price <= 0 || !$f) continue;
        $d90 = $f['units'] * 3;
        if ($stock <= $d90 * 1.5) continue;                                   // a normal amount of cover
        $maxDisc = (int) floor(max(0, 1 - ($cost / (1 - $min)) / $price) * 100);
        $value = function (int $disc) use ($price, $cost, $e, $d90, $stock, $hold) {
            $units = min($stock, max($d90, 1) * pow(1 - $disc / 100, -$e));
            return ['units' => $units, 'value' => $units * ($price * (1 - $disc / 100) - $cost) - ($stock - $units) * $cost * $hold];
        };
        $keep = $value(0); $best = $keep + ['disc' => 0];
        for ($disc = 5; $disc <= min($maxDisc, 40); $disc += 5) { $v = $value($disc); if ($v['value'] > $best['value']) $best = $v + ['disc' => $disc]; }
        $out[] = ['variant_id' => (int) $s['variant_id'], 'product' => $s['product'], 'stock' => $stock, 'stock_value' => round($stock * $cost), 'demand_90d' => round($d90),
            'months_to_clear' => $d90 > 0 ? round($stock / $d90 * 3, 1) : null, 'discount_pct' => $best['disc'], 'expected_units_90d' => round($best['units']), 'gain' => round($best['value'] - $keep['value']),
            'max_discount_pct' => $maxDisc, 'action' => $best['disc'] ? "Discount {$best['disc']}%" : ($d90 < 1 ? 'No demand: clear out or return to supplier' : 'Keep the price: stop reordering'), 'assumed_elasticity' => $e];
    }
    usort($out, fn($a, $b) => $b['stock_value'] <=> $a['stock_value']);
    return array_slice($out, 0, $limit);
}

/** Day-by-day projection of cash + bank from forecast sales and known or recurring payments. */
function cashflow_forecast(int $days = 45): array
{
    fc_ensure();
    $rev = fc_revenue(0, $days);
    if (!$rev) return [];
    $opening = with_branch(null, fn() => cashbook_balance('cash') + cashbook_balance('bank'));
    $out = array_fill(0, $days, ['supplier' => 0.0, 'payroll' => 0.0, 'expenses' => 0.0]);
    $slot = fn(string $date) => (int) round((strtotime($date) - strtotime(date('Y-m-d'))) / 86400);
    foreach (rows("SELECT due_date, amount - paid_amount AS due FROM supplier_invoices WHERE status <> 'paid'") as $i) { $d = max(0, $slot($i['due_date'])); if ($d < $days) $out[$d]['supplier'] += (float) $i['due']; }
    foreach (rows("SELECT po.total_amount, COALESCE(po.confirmed_date, po.expected_date, CURDATE()) AS eta, s.payment_terms_days FROM purchase_orders po JOIN suppliers s ON s.id = po.supplier_id
            WHERE po.status IN ('ordered','partially_received') AND NOT EXISTS (SELECT 1 FROM supplier_invoices i WHERE i.po_id = po.id)") as $p) {
        $d = max(0, $slot(date('Y-m-d', strtotime($p['eta'] . ' +' . (int) $p['payment_terms_days'] . ' days'))));
        if ($d < $days) $out[$d]['supplier'] += (float) $p['total_amount'];
    }
    // Future replenishment: stock sold has to be bought again, paid on typical terms (about a month later).
    $terms = (int) (scalar('SELECT ROUND(AVG(payment_terms_days)) FROM suppliers WHERE is_active = 1') ?: 30);
    $cogsRatio = (float) (scalar('SELECT SUM(si.unit_cost * si.quantity) / NULLIF(SUM(si.line_total),0) FROM sale_items si JOIN sales s ON s.id = si.sale_id WHERE s.sale_date >= CURDATE() - INTERVAL 90 DAY') ?: 0.75);
    for ($d = $terms; $d < $days; $d++) $out[$d]['supplier'] += $rev['daily'][$d - $terms] * $cogsRatio;
    $pay = rows("SELECT total_net + (total_gross + total_employer - total_net) AS total FROM payroll_runs ORDER BY period DESC LIMIT 1")[0]['total'] ?? 0;
    for ($d = 0; $d < $days; $d++) if ((int) date('j', strtotime("+$d days")) === 28) $out[$d]['payroll'] += (float) $pay;
    $daily = (float) scalar('SELECT COALESCE(SUM(amount),0) / 90 FROM expenses WHERE expense_date >= CURDATE() - INTERVAL 90 DAY');
    $balance = $opening; $low = $opening; $lowDay = 0; $series = [];
    $sumIn = $sumSup = $sumPay = $sumExp = 0.0;
    for ($d = 0; $d < $days; $d++) {
        $in = $rev['daily'][$d]; $exp = $daily + $out[$d]['expenses'];
        $balance += $in - $out[$d]['supplier'] - $out[$d]['payroll'] - $exp;
        $sumIn += $in; $sumSup += $out[$d]['supplier']; $sumPay += $out[$d]['payroll']; $sumExp += $exp;
        if ($balance < $low) { $low = $balance; $lowDay = $d; }
        $series[] = ['date' => date('Y-m-d', strtotime("+$d days")), 'inflow' => round($in), 'outflow' => round($out[$d]['supplier'] + $out[$d]['payroll'] + $exp), 'balance' => round($balance)];
    }
    $weekOut = array_sum(array_column(array_slice($series, 0, 7), 'outflow'));
    $advice = $low < 0 ? 'Cash is projected to go negative around ' . fmt_date($series[$lowDay]['date']) . '. Delay or split non-urgent purchases and chase customer balances now.'
        : ($low < $weekOut ? 'Cash gets tight around ' . fmt_date($series[$lowDay]['date']) . '. Schedule large supplier payments after then.' : 'Cash covers the projected payments for the whole period.');
    return ['days' => $days, 'opening' => round($opening), 'closing' => round($balance), 'lowest' => round($low), 'lowest_date' => $series[$lowDay]['date'], 'inflows' => round($sumIn), 'supplier_payments' => round($sumSup), 'payroll' => round($sumPay), 'expenses' => round($sumExp), 'series' => $series, 'advice' => $advice,
        'assumptions' => 'Sales are collected on the day; stock sold is rebought and paid after ' . $terms . ' days; operating expenses continue at the 90-day average; payroll on the 28th.'];
}

/**
 * Which customers are likely not to come back in the next 90 days. Logistic regression on
 * recency, frequency, spend and buying rhythm, trained on earlier snapshots and checked on
 * the latest completed one (AUC).
 */
function churn_model(int $limit = 40): array
{
    static $cache = null;
    if ($cache === null) {
        $buys = [];
        foreach (rows('SELECT customer_id, DATE(sale_date) AS d, SUM(total_amount) AS v FROM sales WHERE customer_id IS NOT NULL AND status IN ' . SALE_COUNTED . ' GROUP BY customer_id, d ORDER BY d') as $r) $buys[(int) $r['customer_id']][$r['d']] = (float) $r['v'];
        $asof = fc_asof();
        $features = function (array $days, string $at): ?array {
            $past = array_filter($days, fn($d) => $d <= $at, ARRAY_FILTER_USE_KEY);
            if (count($past) < 2) return null;
            $dates = array_keys($past);
            $first = strtotime($dates[0]); $last = strtotime(end($dates)); $now = strtotime($at);
            $recency = ($now - $last) / 86400; $gap = max(1, ($last - $first) / 86400 / (count($dates) - 1)); $age = max(1, ($now - $first) / 86400);
            return [log(1 + $recency), log(count($dates) / $age * 30 + 0.01), log(1 + array_sum($past) / count($past)), log($gap), min(10, $recency / $gap)];
        };
        $snapshot = function (int $back) use ($buys, $features, $asof) {
            $at = date('Y-m-d', strtotime("$asof -$back days")); $end = date('Y-m-d', strtotime("$at +90 days"));
            $rows = [];
            foreach ($buys as $days) {
                $x = $features($days, $at);
                if ($x === null) continue;
                $came = (bool) array_filter(array_keys($days), fn($d) => $d > $at && $d <= $end);
                $rows[] = [$x, $came ? 0 : 1];                       // 1 = churned
            }
            return $rows;
        };
        $train = array_merge($snapshot(180), $snapshot(210), $snapshot(240));
        $test = $snapshot(90);
        if (count($train) < 60) return ['method' => 'rhythm', 'auc' => null, 'customers' => [], 'trained_on' => count($train)];
        $k = 5; $mean = array_fill(0, $k, 0.0); $sd = array_fill(0, $k, 0.0); $n = count($train);
        foreach ($train as [$x]) for ($j = 0; $j < $k; $j++) $mean[$j] += $x[$j] / $n;
        foreach ($train as [$x]) for ($j = 0; $j < $k; $j++) $sd[$j] += ($x[$j] - $mean[$j]) ** 2 / $n;
        for ($j = 0; $j < $k; $j++) $sd[$j] = sqrt($sd[$j]) ?: 1.0;
        $norm = fn(array $x) => array_map(fn($v, $j) => ($v - $mean[$j]) / $sd[$j], $x, array_keys($x));
        $w = array_fill(0, $k, 0.0); $bias = 0.0;
        $Z = array_map(fn($r) => [$norm($r[0]), $r[1]], $train);
        for ($it = 0; $it < 600; $it++) {
            $g = array_fill(0, $k, 0.0); $gb = 0.0;
            foreach ($Z as [$x, $y]) { $s = $bias; for ($j = 0; $j < $k; $j++) $s += $w[$j] * $x[$j]; $err = 1 / (1 + exp(-$s)) - $y; $gb += $err; for ($j = 0; $j < $k; $j++) $g[$j] += $err * $x[$j]; }
            $bias -= 0.5 * $gb / $n; for ($j = 0; $j < $k; $j++) $w[$j] -= 0.5 * ($g[$j] / $n + 0.01 * $w[$j]);
        }
        $score = function (array $x) use ($norm, $w, &$bias) { $z = $norm($x); $s = $bias; foreach ($z as $j => $v) $s += $w[$j] * $v; return 1 / (1 + exp(-$s)); };
        // AUC on the held-out snapshot.
        $pos = []; $neg = [];
        foreach ($test as [$x, $y]) { $p = $score($x); if ($y) $pos[] = $p; else $neg[] = $p; }
        $wins = 0; foreach ($pos as $a) foreach ($neg as $b) $wins += $a > $b ? 1 : ($a == $b ? 0.5 : 0);
        $auc = $pos && $neg ? round($wins / (count($pos) * count($neg)), 2) : null;

        $info = [];
        foreach (rows('SELECT id, name, phone, marketing_consent FROM customers WHERE is_active = 1') as $c) $info[(int) $c['id']] = $c;
        // The model's probabilities are shown only when it ranks unseen customers well enough.
        $trusted = $auc !== null && $auc >= 0.65;
        $list = [];
        foreach ($buys as $id => $days) {
            $x = $features($days, $asof);
            if ($x === null || !isset($info[$id])) continue;
            $recency = (strtotime($asof) - strtotime(array_key_last($days))) / 86400;
            $gap = max(1, (strtotime(array_key_last($days)) - strtotime(array_key_first($days))) / 86400 / (count($days) - 1));
            $quarter = array_sum($days) / max(90, (strtotime($asof) - strtotime(array_key_first($days))) / 86400) * 90;
            $p = $trusted ? $score($x) : null;
            // Fallback rule: quiet for at least 45 days and three times their usual gap.
            if (!$trusted && !(count($days) >= 3 && $recency >= 45 && $recency >= 3 * $gap)) continue;
            $list[] = ['customer_id' => $id, 'name' => $info[$id]['name'], 'phone' => $info[$id]['phone'], 'consent' => (bool) $info[$id]['marketing_consent'], 'churn_probability' => $p === null ? null : round($p * 100),
                'days_quiet' => (int) $recency, 'usual_gap_days' => (int) round($gap), 'last_purchase' => array_key_last($days), 'purchases' => count($days), 'value_at_risk' => round(($p ?? 1) * $quarter)];
        }
        usort($list, fn($a, $b) => $b['value_at_risk'] <=> $a['value_at_risk']);
        $cache = ['method' => $trusted ? 'model' : 'rhythm', 'auc' => $auc, 'customers' => $list, 'trained_on' => count($train), 'tested_on' => count($test), 'churn_rate_pct' => $test ? round(count($pos) / count($test) * 100) : null];
    }
    return ['customers' => array_slice($cache['customers'], 0, $limit)] + $cache;
}

/** One ranked to-do list across the predictions, by money at stake. */
function recommended_actions(?int $branch = null, int $limit = 12): array
{
    $out = [];
    foreach (array_slice(reorder_plan(null, 8), 0, 6) as $r) if ($r['urgency'] !== 'Plan') $out[] = ['area' => 'Replenish', 'action' => "Order {$r['quantity']} × {$r['product']}" . ($r['supplier'] ? " from {$r['supplier']}" : ''),
        'why' => ($r['stockout_in_days'] === null ? 'Stock is below the reorder point' : "Runs out in about {$r['stockout_in_days']} day(s)") . '; ' . $r['forecast_14d'] . ' expected to sell in 14 days.', 'impact' => max($r['revenue_at_risk'], round($r['forecast_14d'] * 1)), 'impact_label' => 'sales at risk', 'when' => $r['urgency'],
        'prompt' => "Prepare a requisition for {$r['quantity']} {$r['product']}" . ($r['supplier'] ? " from {$r['supplier']}" : '')];
    foreach (array_slice(rebalance_plan(6), 0, 4) as $r) $out[] = ['area' => 'Transfer', 'action' => "Move {$r['quantity']} × {$r['product']} from {$r['from']} to {$r['to']}", 'why' => "{$r['to']} has {$r['to_has']} and sells about {$r['to_weekly_demand']} a week.", 'impact' => $r['sales_protected'], 'impact_label' => 'sales protected', 'when' => 'This week',
        'prompt' => "Prepare a transfer request of {$r['quantity']} {$r['product']} from {$r['from']} to {$r['to']}"];
    foreach (array_slice(array_filter(markdown_plan($branch, 15), fn($x) => $x['discount_pct'] > 0 && $x['gain'] > 0), 0, 3) as $r) $out[] = ['area' => 'Markdown', 'action' => "{$r['discount_pct']}% off {$r['product']}", 'why' => "{$r['stock']} in stock, only {$r['demand_90d']} expected in 90 days (assumed price elasticity {$r['assumed_elasticity']}).", 'impact' => $r['gain'], 'impact_label' => 'extra profit', 'when' => 'Plan',
        'prompt' => "Prepare a {$r['discount_pct']}% promotion on {$r['product']}"];
    if ($branch === null && (can('finance.view'))) { $c = cashflow_forecast(45); if ($c && $c['lowest'] < 0) $out[] = ['area' => 'Cash', 'action' => 'Reschedule supplier payments', 'why' => $c['advice'], 'impact' => abs($c['lowest']), 'impact_label' => 'shortfall', 'when' => 'Order today', 'prompt' => 'Explain the cash flow forecast and which payments could be moved']; }
    $rank = ['Order today' => 0, 'This week' => 1, 'Plan' => 2];
    usort($out, fn($a, $b) => [$rank[$a['when']], -$a['impact']] <=> [$rank[$b['when']], -$b['impact']]);
    return array_slice($out, 0, $limit);
}
