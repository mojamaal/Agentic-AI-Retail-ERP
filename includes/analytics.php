<?php
/**
 * Business intelligence queries shared by the dashboards, the insight reports,
 * the background agents and the AI copilot's tools. Read-only.
 * $branch: a branch id, or null for the whole business.
 */
require_once __DIR__ . '/commerce.php';
require_once __DIR__ . '/finance.php';
require_once __DIR__ . '/forecast/service.php';

function rows(string $sql, array $params = []): array
{
    $s = db()->prepare($sql);
    $s->execute($params);
    return $s->fetchAll();
}

function scalar(string $sql, array $params = []): mixed
{
    $s = db()->prepare($sql);
    $s->execute($params);
    return $s->fetchColumn();
}

function bsql(?int $branch, string $col): string
{
    return $branch === null ? '' : " AND $col = " . (int) $branch;
}

const VNAME = "CONCAT(p.name, IF(v.variant_label IS NULL OR v.variant_label = '', '', CONCAT(' (', v.variant_label, ')')))";

/** Per-item stock position with demand: velocity (last N days), reservations, inbound and lead time. */
function stock_position(?int $branch = null, int $velocityDays = 30): array
{
    $d = max(1, $velocityDays);
    $position = rows("SELECT v.id AS variant_id, p.id AS product_id, " . VNAME . " AS product, v.sku, c.name AS category,
        COALESCE(st.qty,0) AS stock, COALESCE(rv.qty,0) AS reserved, COALESCE(st.qty,0) - COALESCE(rv.qty,0) AS available,
        COALESCE(sd.qty,0) AS sold, ROUND(COALESCE(sd.qty,0)/$d, 2) AS daily_sales, COALESCE(inc.qty,0) AS incoming, inc.eta,
        COALESCE(sp.lead_time_days, sup.lead_time_days, 7) AS lead_days, sup.id AS supplier_id, sup.name AS supplier, COALESCE(sp.unit_price, v.cost_price) AS buy_price,
        v.reorder_level, v.safety_stock, v.cost_price, v.price
      FROM product_variants v JOIN products p ON p.id = v.product_id LEFT JOIN categories c ON c.id = p.category_id
      LEFT JOIN (SELECT variant_id, SUM(stock_qty) qty FROM branch_stock WHERE 1=1" . bsql($branch, 'branch_id') . " GROUP BY variant_id) st ON st.variant_id = v.id
      LEFT JOIN (SELECT variant_id, SUM(quantity) qty FROM stock_reservations WHERE status = 'active'" . bsql($branch, 'branch_id') . " GROUP BY variant_id) rv ON rv.variant_id = v.id
      LEFT JOIN (SELECT si.variant_id, SUM(si.quantity - si.returned_qty) qty FROM sale_items si JOIN sales s ON s.id = si.sale_id
                 WHERE s.status IN " . SALE_COUNTED . " AND s.sale_date >= CURDATE() - INTERVAL $d DAY" . bsql($branch, 's.branch_id') . " GROUP BY si.variant_id) sd ON sd.variant_id = v.id
      LEFT JOIN (SELECT i.variant_id, SUM(i.quantity - i.received_qty) qty, MIN(COALESCE(po.confirmed_date, po.expected_date)) eta FROM purchase_order_items i JOIN purchase_orders po ON po.id = i.po_id
                 WHERE po.status IN ('ordered','partially_received')" . bsql($branch, 'po.branch_id') . " GROUP BY i.variant_id) inc ON inc.variant_id = v.id
      LEFT JOIN supplier_products sp ON sp.variant_id = v.id AND sp.is_preferred = 1
      LEFT JOIN suppliers sup ON sup.id = sp.supplier_id
      WHERE v.is_active = 1 AND p.is_active = 1 AND p.status = 'active'");
    // "daily_sales" is the forecast for the next two weeks (calendar-aware, stock-outs allowed for);
    // the plain recent average is kept for comparison and for items without a forecast.
    $rates = fc_ensure() ? fc_daily_rates($branch) : [];
    foreach ($position as &$r) {
        $r['recent_daily_sales'] = $r['daily_sales'];
        if (isset($rates[(int) $r['variant_id']])) $r['daily_sales'] = number_format($rates[(int) $r['variant_id']], 2, '.', '');
    }
    unset($r);
    return $position;
}

/** Items likely to run out within $days, with a recommended replenishment quantity. */
function stockout_risk(int $days = 7, ?int $branch = null, int $limit = 25): array
{
    $out = [];
    foreach (stock_position($branch) as $r) {
        $v = (float) $r['daily_sales'];
        if ($v < 0.15) continue;
        $cover = max(0, (int) $r['available']) / $v;
        if ($cover > $days) continue;
        $need = $v * ((int) $r['lead_days'] + 14) + (int) $r['safety_stock'] - max(0, (int) $r['available']) - (int) $r['incoming'];
        $r['days_cover'] = round($cover, 1);
        $r['runs_out_before_resupply'] = $r['eta'] ? ($cover < (strtotime($r['eta']) - time()) / 86400) : ($cover < (int) $r['lead_days']);
        $r['recommended_qty'] = $need > 0 ? (int) (ceil($need / 10) * 10) : 0;
        $out[] = $r;
    }
    usort($out, fn($a, $b) => $a['days_cover'] <=> $b['days_cover'] ?: $b['daily_sales'] <=> $a['daily_sales']);
    return array_slice($out, 0, $limit);
}

/** Replenishment recommendation for one item, comparing every supplier. */
function replenishment_plan(int $variantId, ?int $branch = null): ?array
{
    $pos = null;
    foreach (stock_position($branch) as $r) if ((int) $r['variant_id'] === $variantId) { $pos = $r; break; }
    if (!$pos) return null;
    $v = (float) $pos['daily_sales'];
    $suppliers = rows('SELECT s.id AS supplier_id, s.name AS supplier, sp.unit_price, COALESCE(sp.lead_time_days, s.lead_time_days) AS lead_days, sp.min_order_qty, sp.is_preferred
        FROM supplier_products sp JOIN suppliers s ON s.id = sp.supplier_id WHERE sp.variant_id = ? AND s.is_active = 1 ORDER BY sp.unit_price', [$variantId]);
    $cover = $v > 0 ? max(0, (int) $pos['available']) / $v : null;
    // Cheapest supplier that arrives before stock runs out; otherwise the fastest.
    $pick = null;
    foreach ($suppliers as $s) if ($cover === null || (int) $s['lead_days'] <= $cover) { $pick = $s; break; }
    $why = $pick ? 'Lowest price among suppliers that can deliver before stock runs out.' : '';
    if (!$pick && $suppliers) { $sorted = $suppliers; usort($sorted, fn($a, $b) => $a['lead_days'] <=> $b['lead_days']); $pick = $sorted[0]; $why = 'No supplier can deliver before stock runs out, so the fastest one limits the gap.'; }
    $lead = (int) ($pick['lead_days'] ?? $pos['lead_days']);
    $need = $v * ($lead + 14) + (int) $pos['safety_stock'] - max(0, (int) $pos['available']) - (int) $pos['incoming'];
    $qty = max((int) ($pick['min_order_qty'] ?? 1), $need > 0 ? (int) (ceil($need / 10) * 10) : 0);
    return ['item' => $pos, 'suppliers' => $suppliers, 'recommended' => $pick, 'quantity' => $need > 0 ? $qty : 0, 'days_cover' => $cover === null ? null : round($cover, 1),
        'explanation' => sprintf('%s available (%d reserved), selling %.1f a day%s. Demand over the %d-day lead time plus a 14-day review period is about %d units; safety stock %d and %d units already on order are included. %s',
            number_format((int) $pos['available']), $pos['reserved'], $v, $cover !== null ? sprintf(' (%.1f days of cover)', $cover) : '', $lead, (int) round($v * ($lead + 14)), $pos['safety_stock'], $pos['incoming'], $why)];
}

/** Items short in one location while another holds spare stock. */
function transfer_opportunities(?int $toBranch = null, int $limit = 20, ?string $search = null): array
{
    $params = [];
    $q = '';
    if ($search) { $q = ' AND (p.name LIKE ? OR v.sku LIKE ?)'; $params = ["%$search%", "%$search%"]; }
    $r = rows("SELECT v.id AS variant_id, " . VNAME . " AS product, tb.id AS to_branch_id, tb.name AS short_at, t.stock_qty AS short_qty, fb.id AS from_branch_id, fb.name AS surplus_at, f.stock_qty AS surplus_qty, v.reorder_level
        FROM branch_stock t JOIN branches tb ON tb.id = t.branch_id AND tb.type = 'store' AND tb.is_active = 1
        JOIN product_variants v ON v.id = t.variant_id AND v.is_active = 1 JOIN products p ON p.id = v.product_id AND p.is_active = 1
        JOIN branch_stock f ON f.variant_id = t.variant_id AND f.branch_id <> t.branch_id JOIN branches fb ON fb.id = f.branch_id AND fb.type <> 'online' AND fb.is_active = 1
        WHERE t.stock_qty <= v.reorder_level AND f.stock_qty > v.reorder_level * 2 + 2" . bsql($toBranch, 't.branch_id') . "$q
        ORDER BY t.stock_qty ASC, (fb.type = 'warehouse') DESC, f.stock_qty DESC LIMIT 400", $params);
    $seen = [];
    $out = [];
    foreach ($r as $x) {
        $k = $x['variant_id'] . ':' . $x['to_branch_id'];
        if (isset($seen[$k])) continue;
        $seen[$k] = 1;
        $x['suggested_qty'] = max(1, min((int) $x['surplus_qty'] - (int) $x['reorder_level'], max(2, (int) $x['reorder_level'] * 2 - (int) $x['short_qty'])));
        $out[] = $x;
        if (count($out) >= $limit) break;
    }
    return $out;
}

/** Stock that is not moving: nothing sold in $days, or more than $coverDays of cover. */
function slow_movers(int $days = 30, ?int $branch = null, int $coverDays = 0, int $limit = 30): array
{
    $out = [];
    foreach (stock_position($branch, $days) as $r) {
        if ((int) $r['stock'] <= 0) continue;
        $cover = (float) $r['daily_sales'] > 0 ? (int) $r['stock'] / (float) $r['daily_sales'] : null;
        $match = $coverDays > 0 ? ($cover === null || $cover > $coverDays) : (int) $r['sold'] === 0;
        if (!$match) continue;
        $out[] = $r + ['days_cover' => $cover === null ? null : (int) round($cover), 'stock_value' => round((int) $r['stock'] * (float) $r['cost_price'], 2)];
    }
    usort($out, fn($a, $b) => $b['stock_value'] <=> $a['stock_value']);
    return array_slice($out, 0, $limit);
}

/** Overstocked or declining items that can be discounted while staying above the minimum margin. */
function promotion_candidates(?float $minMargin = null, ?int $branch = null, int $limit = 15): array
{
    $minMargin = $minMargin ?? (float) setting('min_margin_pct', '15');
    $prev = array_column(rows("SELECT si.variant_id, SUM(si.quantity) qty FROM sale_items si JOIN sales s ON s.id = si.sale_id WHERE s.status IN " . SALE_COUNTED . "
        AND s.sale_date >= CURDATE() - INTERVAL 60 DAY AND s.sale_date < CURDATE() - INTERVAL 30 DAY" . bsql($branch, 's.branch_id') . " GROUP BY si.variant_id"), 'qty', 'variant_id');
    $out = [];
    foreach (stock_position($branch) as $r) {
        $stock = (int) $r['stock']; $price = (float) $r['price']; $cost = (float) $r['cost_price'];
        if ($stock < 10 || $price <= 0) continue;
        $cover = (float) $r['daily_sales'] > 0 ? $stock / (float) $r['daily_sales'] : 999;
        $before = (int) ($prev[$r['variant_id']] ?? 0);
        $trend = $before > 0 ? ((int) $r['sold'] - $before) / $before * 100 : null;
        if ($cover < 60) continue;
        // Largest discount that keeps margin >= minimum: price*(1-d) >= cost/(1-m)
        $maxDisc = floor(max(0, 1 - ($cost / (1 - $minMargin / 100)) / $price) * 100);
        if ($maxDisc < 5) continue;
        $suggest = (int) min($maxDisc, $cover > 120 ? 20 : 10);
        $out[] = ['variant_id' => (int) $r['variant_id'], 'product' => $r['product'], 'category' => $r['category'], 'stock' => $stock, 'sold_30d' => (int) $r['sold'], 'sales_trend_pct' => $trend === null ? null : round($trend),
            'days_cover' => (int) min(999, round($cover)), 'price' => $price, 'cost' => $cost, 'margin_pct' => round(($price - $cost) / $price * 100, 1), 'max_discount_pct' => (int) $maxDisc, 'suggested_discount_pct' => $suggest,
            'margin_after_pct' => round(($price * (1 - $suggest / 100) - $cost) / ($price * (1 - $suggest / 100)) * 100, 1), 'stock_value' => $stock * $cost];
    }
    usort($out, fn($a, $b) => $b['stock_value'] <=> $a['stock_value']);
    return array_slice($out, 0, $limit);
}

/** Sales grouped by a dimension, with units, revenue, gross profit. */
function sales_breakdown(string $from, string $to, string $group = 'day', ?int $branch = null, ?string $channel = null, int $limit = 50): array
{
    $dims = [
        'day' => ['DATE(s.sale_date)', 'label'], 'week' => ["DATE_FORMAT(s.sale_date, '%x-W%v')", 'label'], 'month' => ["DATE_FORMAT(s.sale_date, '%Y-%m')", 'label'],
        'branch' => ['b.name', 'rev'], 'channel' => ['s.channel', 'rev'], 'product' => [VNAME, 'rev'], 'category' => ["COALESCE(c.name,'Uncategorised')", 'rev'],
        'salesperson' => ["u.full_name", 'rev'], 'customer' => ["COALESCE(cu.name,'Walk-in')", 'rev'], 'brand' => ["COALESCE(p.brand,'Unbranded')", 'rev'],
    ];
    if (!isset($dims[$group])) $group = 'day';
    [$expr, $order] = $dims[$group];
    $params = [$from . ' 00:00:00', date('Y-m-d', strtotime($to . ' +1 day'))];
    $ch = '';
    if ($channel === 'online') $ch = " AND s.channel <> 'store'";
    elseif ($channel) { $ch = ' AND s.channel = ?'; $params[] = $channel; }
    $limit = max(1, min(400, $limit));
    return rows("SELECT $expr AS label, COUNT(DISTINCT s.id) AS orders, SUM(si.quantity) AS units, ROUND(SUM(si.line_total),2) AS revenue,
        ROUND(SUM(si.line_total - si.tax_amount - si.unit_cost * si.quantity),2) AS gross_profit, ROUND(SUM(si.discount_amount),2) AS discounts
      FROM sales s JOIN sale_items si ON si.sale_id = s.id JOIN product_variants v ON v.id = si.variant_id JOIN products p ON p.id = v.product_id
      LEFT JOIN categories c ON c.id = p.category_id JOIN branches b ON b.id = s.branch_id JOIN users u ON u.id = COALESCE(s.salesperson_id, s.cashier_id) LEFT JOIN customers cu ON cu.id = s.customer_id
      WHERE s.status IN " . SALE_COUNTED . " AND s.sale_date >= ? AND s.sale_date < ?" . bsql($branch, 's.branch_id') . "$ch
      GROUP BY label ORDER BY " . ($order === 'rev' ? 'revenue DESC' : 'label') . " LIMIT $limit", $params);
}

function sales_totals(string $from, string $to, ?int $branch = null, ?string $channel = null): array
{
    $params = [$from . ' 00:00:00', date('Y-m-d', strtotime($to . ' +1 day'))];
    $ch = '';
    if ($channel === 'online') $ch = " AND s.channel <> 'store'";
    elseif ($channel) { $ch = ' AND s.channel = ?'; $params[] = $channel; }
    $t = rows("SELECT COUNT(*) AS orders, COALESCE(SUM(total_amount),0) AS revenue, COALESCE(SUM(discount_amount),0) AS discounts, COALESCE(SUM(tax_amount),0) AS tax
        FROM sales s WHERE status IN " . SALE_COUNTED . " AND sale_date >= ? AND sale_date < ?" . bsql($branch, 'branch_id') . $ch, $params)[0];
    $cogs = (float) scalar("SELECT COALESCE(SUM(si.unit_cost * si.quantity),0) FROM sale_items si JOIN sales s ON s.id = si.sale_id WHERE s.status IN " . SALE_COUNTED . " AND s.sale_date >= ? AND s.sale_date < ?" . bsql($branch, 's.branch_id') . $ch, $params);
    $net = (float) $t['revenue'] - (float) $t['tax'];
    return ['orders' => (int) $t['orders'], 'revenue' => (float) $t['revenue'], 'discounts' => (float) $t['discounts'], 'gross_profit' => round($net - $cogs, 2),
        'margin_pct' => $net > 0 ? round(($net - $cogs) / $net * 100, 1) : 0, 'avg_order_value' => (int) $t['orders'] ? round((float) $t['revenue'] / (int) $t['orders'], 2) : 0];
}

function pct_change(float $now, float $before): ?float
{
    return $before > 0 ? round(($now - $before) / $before * 100, 1) : null;
}

/** Store-by-store comparison with the previous equal-length period and the likely drivers. */
function branch_comparison(string $from, string $to): array
{
    $days = (int) round((strtotime($to) - strtotime($from)) / 86400) + 1;
    $pTo = date('Y-m-d', strtotime("$from -1 day"));
    $pFrom = date('Y-m-d', strtotime("$pTo -" . ($days - 1) . ' days'));
    $out = [];
    foreach (accessible_branches() as $id => $b) {
        if ($b['type'] !== 'store') continue;   // the warehouse and web storefront are reported by channel
        $now = sales_totals($from, $to, $id); $prev = sales_totals($pFrom, $pTo, $id);
        $cats = array_column(sales_breakdown($pFrom, $pTo, 'category', $id), 'revenue', 'label');
        $changes = [];
        foreach (sales_breakdown($from, $to, 'category', $id) as $c) $changes[$c['label']] = (float) $c['revenue'] - (float) ($cats[$c['label']] ?? 0);
        foreach ($cats as $k => $v) if (!isset($changes[$k])) $changes[$k] = -(float) $v;
        asort($changes);
        // Out-of-stock: items that sold in the previous period but have nothing left now.
        $stockouts = rows("SELECT " . VNAME . " AS product, SUM(si.line_total) AS previous_revenue FROM sale_items si JOIN sales s ON s.id = si.sale_id JOIN product_variants v ON v.id = si.variant_id JOIN products p ON p.id = v.product_id
            LEFT JOIN branch_stock bs ON bs.variant_id = v.id AND bs.branch_id = s.branch_id WHERE s.branch_id = ? AND s.status IN " . SALE_COUNTED . " AND s.sale_date >= ? AND s.sale_date < ? AND COALESCE(bs.stock_qty,0) <= 0
            GROUP BY v.id ORDER BY previous_revenue DESC LIMIT 5", [$id, $pFrom, date('Y-m-d', strtotime("$pTo +1 day"))]);
        $out[] = ['branch_id' => $id, 'branch' => $b['name']] + $now + ['previous_revenue' => $prev['revenue'], 'revenue_change_pct' => pct_change($now['revenue'], $prev['revenue']),
            'orders_change_pct' => pct_change($now['orders'], $prev['orders']), 'aov_change_pct' => pct_change($now['avg_order_value'], $prev['avg_order_value']), 'margin_change_pts' => round($now['margin_pct'] - $prev['margin_pct'], 1),
            'biggest_category_drops' => array_slice(array_filter($changes, fn($v) => $v < 0), 0, 3, true), 'out_of_stock_sellers' => $stockouts];
    }
    return ['period' => [$from, $to], 'previous_period' => [$pFrom, $pTo], 'branches' => $out];
}

/** Supplier unit price movement over the last N months. */
function price_changes(int $months = 3): array
{
    $since = date('Y-m-d', strtotime("-$months months"));
    $out = [];
    foreach (rows('SELECT h.supplier_id, h.variant_id, h.price, h.effective_date, s.name AS supplier, ' . VNAME . ' AS product FROM supplier_price_history h JOIN suppliers s ON s.id = h.supplier_id JOIN product_variants v ON v.id = h.variant_id JOIN products p ON p.id = v.product_id ORDER BY h.effective_date') as $r) {
        $k = $r['supplier_id'] . ':' . $r['variant_id'];
        if ($r['effective_date'] <= $since || !isset($out[$k])) { $out[$k] = ['supplier' => $r['supplier'], 'product' => $r['product'], 'old_price' => (float) $r['price'], 'new_price' => (float) $r['price'], 'changed_on' => null]; continue; }
        if ((float) $r['price'] !== $out[$k]['new_price']) { $out[$k]['new_price'] = (float) $r['price']; $out[$k]['changed_on'] = $r['effective_date']; }
    }
    $out = array_filter($out, fn($x) => $x['changed_on'] !== null && $x['new_price'] != $x['old_price']);
    foreach ($out as &$x) $x['change_pct'] = round(($x['new_price'] - $x['old_price']) / $x['old_price'] * 100, 1);
    unset($x);
    usort($out, fn($a, $b) => $b['change_pct'] <=> $a['change_pct']);
    return $out;
}

/** Delivery performance: on-time rate, fill rate, rejected goods, average lead time. */
function supplier_performance(?string $category = null, int $months = 12): array
{
    $params = [$months];
    $filter = '';
    if ($category) {
        $ids = array_map('intval', array_column(rows('SELECT c.id FROM categories c LEFT JOIN categories pc ON pc.id = c.parent_id WHERE c.name LIKE ? OR pc.name LIKE ?', ["%$category%", "%$category%"]), 'id'));
        $filter = ' AND EXISTS (SELECT 1 FROM purchase_order_items i JOIN product_variants v ON v.id = i.variant_id JOIN products p ON p.id = v.product_id WHERE i.po_id = po.id AND p.category_id IN (' . ($ids ? implode(',', $ids) : '0') . '))';
    }
    $r = rows("SELECT s.id AS supplier_id, s.name AS supplier, COUNT(*) AS orders,
        SUM(CASE WHEN g.first_received IS NOT NULL THEN 1 ELSE 0 END) AS delivered,
        SUM(CASE WHEN g.first_received IS NOT NULL AND g.first_received <= COALESCE(po.expected_date, g.first_received) THEN 1 ELSE 0 END) AS on_time,
        SUM(CASE WHEN po.status IN ('ordered','partially_received') AND po.expected_date < CURDATE() THEN 1 ELSE 0 END) AS overdue_open,
        ROUND(AVG(DATEDIFF(g.first_received, po.order_date)),1) AS avg_lead_days,
        COALESCE(SUM(i.ordered),0) AS units_ordered, COALESCE(SUM(i.received),0) AS units_received, COALESCE(SUM(g.rejected),0) AS units_rejected, ROUND(SUM(po.total_amount),0) AS value
      FROM purchase_orders po JOIN suppliers s ON s.id = po.supplier_id
      LEFT JOIN (SELECT po_id, SUM(quantity) ordered, SUM(received_qty) received FROM purchase_order_items GROUP BY po_id) i ON i.po_id = po.id
      LEFT JOIN (SELECT g.po_id, MIN(g.received_date) first_received, SUM(gi.rejected_qty) rejected FROM goods_received_notes g JOIN grn_items gi ON gi.grn_id = g.id GROUP BY g.po_id) g ON g.po_id = po.id
      WHERE po.status NOT IN ('draft','cancelled') AND po.order_date >= CURDATE() - INTERVAL ? MONTH $filter GROUP BY s.id", $params);
    foreach ($r as &$x) {
        $x['on_time_pct'] = (int) $x['delivered'] ? round($x['on_time'] / $x['delivered'] * 100, 1) : null;
        $x['fill_rate_pct'] = (int) $x['units_ordered'] ? round($x['units_received'] / $x['units_ordered'] * 100, 1) : null;
        $x['score'] = $x['on_time_pct'] === null ? null : round($x['on_time_pct'] * 0.6 + (float) $x['fill_rate_pct'] * 0.4 - min(20, (int) $x['units_rejected'] / max(1, (int) $x['units_received']) * 200));
    }
    unset($x);
    usort($r, fn($a, $b) => ($b['score'] ?? -1) <=> ($a['score'] ?? -1));
    return $r;
}

function overdue_purchase_orders(?int $branch = null): array
{
    return rows("SELECT po.id, po.po_number, s.name AS supplier, b.name AS branch, po.expected_date, DATEDIFF(CURDATE(), po.expected_date) AS days_late, po.total_amount, po.status, po.sent_at, po.confirmed_at
        FROM purchase_orders po JOIN suppliers s ON s.id = po.supplier_id JOIN branches b ON b.id = po.branch_id
        WHERE po.status IN ('ordered','partially_received') AND po.expected_date < CURDATE()" . bsql($branch, 'po.branch_id') . ' ORDER BY po.expected_date');
}

function invoices_due(int $days = 7, ?int $branch = null): array
{
    return rows("SELECT i.id, i.invoice_number, s.name AS supplier, i.due_date, DATEDIFF(i.due_date, CURDATE()) AS days_left, i.amount - i.paid_amount AS outstanding, i.status
        FROM supplier_invoices i JOIN suppliers s ON s.id = i.supplier_id WHERE i.status <> 'paid' AND i.due_date <= CURDATE() + INTERVAL " . (int) $days . ' DAY' . bsql($branch, 'i.branch_id') . ' ORDER BY i.due_date');
}

function invoice_mismatches(?int $branch = null): array
{
    return rows("SELECT i.id, i.invoice_number, s.name AS supplier, po.po_number, i.amount AS invoiced, i.expected_amount AS expected, i.amount - i.expected_amount AS difference, i.due_date
        FROM supplier_invoices i JOIN suppliers s ON s.id = i.supplier_id LEFT JOIN purchase_orders po ON po.id = i.po_id WHERE i.status = 'disputed'" . bsql($branch, 'i.branch_id') . ' ORDER BY ABS(i.amount - i.expected_amount) DESC');
}

function duplicate_expenses(int $days = 90, ?int $branch = null): array
{
    return rows("SELECT e1.description, e1.amount, e1.expense_date, COUNT(*) AS times, c.name AS category FROM expenses e1 LEFT JOIN expense_categories c ON c.id = e1.category_id
        WHERE e1.expense_date >= CURDATE() - INTERVAL " . (int) $days . ' DAY' . bsql($branch, 'e1.branch_id') . ' GROUP BY e1.branch_id, e1.category_id, e1.description, e1.amount, e1.expense_date HAVING times > 1 ORDER BY e1.expense_date DESC');
}

function expense_changes(string $from, string $to, ?int $branch = null): array
{
    $days = (int) round((strtotime($to) - strtotime($from)) / 86400) + 1;
    $pTo = date('Y-m-d', strtotime("$from -1 day")); $pFrom = date('Y-m-d', strtotime("$pTo -" . ($days - 1) . ' days'));
    $q = fn($a, $b) => array_column(rows("SELECT COALESCE(c.name,'Other') AS name, SUM(e.amount) AS total FROM expenses e LEFT JOIN expense_categories c ON c.id = e.category_id WHERE e.expense_date BETWEEN ? AND ?" . bsql($branch, 'e.branch_id') . ' GROUP BY name', [$a, $b]), 'total', 'name');
    $now = $q($from, $to); $prev = $q($pFrom, $pTo);
    $out = [];
    foreach (array_unique(array_merge(array_keys($now), array_keys($prev))) as $k) $out[] = ['category' => $k, 'current' => (float) ($now[$k] ?? 0), 'previous' => (float) ($prev[$k] ?? 0), 'change' => (float) ($now[$k] ?? 0) - (float) ($prev[$k] ?? 0)];
    usort($out, fn($a, $b) => $b['change'] <=> $a['change']);
    return ['period' => [$from, $to], 'previous_period' => [$pFrom, $pTo], 'categories' => $out];
}

/** Explain a gross profit movement: volume, margin, discounts, returns, product mix. */
function gross_profit_explain(string $from, string $to, ?int $branch = null): array
{
    $days = (int) round((strtotime($to) - strtotime($from)) / 86400) + 1;
    $pTo = date('Y-m-d', strtotime("$from -1 day")); $pFrom = date('Y-m-d', strtotime("$pTo -" . ($days - 1) . ' days'));
    $now = sales_totals($from, $to, $branch); $prev = sales_totals($pFrom, $pTo, $branch);
    $ret = fn($a, $b) => (float) scalar("SELECT COALESCE(SUM(total_amount),0) FROM sale_returns WHERE status = 'processed' AND created_at >= ? AND created_at < ?" . bsql($branch, 'branch_id'), [$a, date('Y-m-d', strtotime("$b +1 day"))]);
    $pc = array_column(sales_breakdown($pFrom, $pTo, 'category', $branch), null, 'label');
    $mix = [];
    foreach (sales_breakdown($from, $to, 'category', $branch) as $c) {
        $p = $pc[$c['label']] ?? ['gross_profit' => 0, 'revenue' => 0];
        $mix[] = ['category' => $c['label'], 'gross_profit' => (float) $c['gross_profit'], 'previous_gross_profit' => (float) $p['gross_profit'], 'change' => round($c['gross_profit'] - $p['gross_profit'], 2)];
        unset($pc[$c['label']]);
    }
    foreach ($pc as $k => $p) $mix[] = ['category' => $k, 'gross_profit' => 0, 'previous_gross_profit' => (float) $p['gross_profit'], 'change' => -(float) $p['gross_profit']];
    usort($mix, fn($a, $b) => $a['change'] <=> $b['change']);
    return ['period' => [$from, $to], 'previous_period' => [$pFrom, $pTo], 'current' => $now, 'previous' => $prev, 'gross_profit_change' => round($now['gross_profit'] - $prev['gross_profit'], 2),
        'returns_current' => $ret($from, $to), 'returns_previous' => $ret($pFrom, $pTo), 'by_category' => $mix, 'note' => 'Gross profit uses the cost recorded on each sale line; it excludes operating expenses.'];
}

const SEGMENTS = ['frequent' => 'Frequent buyers', 'high_value' => 'High-value customers', 'inactive' => 'Previously frequent, now inactive', 'discount_sensitive' => 'Discount-sensitive', 'category' => 'Bought a category', 'cross_sell' => 'Bought A but not B', 'loyalty' => 'Loyalty members', 'all' => 'All consenting customers'];

/** Customers in a behavioural segment. $param: category name, or "A|B" for cross_sell. */
function customer_segment(string $segment, ?string $param = null, int $limit = 200): array
{
    $base = "SELECT c.id, c.name, c.phone, c.email, c.marketing_consent, c.loyalty_points, COUNT(s.id) AS purchases, ROUND(COALESCE(SUM(s.total_amount),0),0) AS spent, MAX(s.sale_date) AS last_purchase
        FROM customers c LEFT JOIN sales s ON s.customer_id = c.id AND s.status IN " . SALE_COUNTED . ' WHERE c.is_active = 1';
    $limit = max(1, min(2000, $limit));
    $catIds = function (string $name): string {
        $ids = array_map('intval', array_column(rows('SELECT c.id FROM categories c LEFT JOIN categories pc ON pc.id = c.parent_id LEFT JOIN categories gp ON gp.id = pc.parent_id WHERE c.name LIKE ? OR pc.name LIKE ? OR gp.name LIKE ?', ["%$name%", "%$name%", "%$name%"]), 'id'));
        return $ids ? implode(',', $ids) : '0';
    };
    $bought = fn(string $name) => "EXISTS (SELECT 1 FROM sales sx JOIN sale_items six ON six.sale_id = sx.id JOIN product_variants vx ON vx.id = six.variant_id JOIN products px ON px.id = vx.product_id
        WHERE sx.customer_id = c.id AND sx.status IN " . SALE_COUNTED . ' AND (px.category_id IN (' . $catIds($name) . ') OR px.name LIKE ' . db()->quote("%$name%") . '))';
    $where = ''; $having = '';
    switch ($segment) {
        case 'frequent': $having = 'HAVING purchases >= 5 AND last_purchase >= CURDATE() - INTERVAL 90 DAY'; break;
        case 'high_value': $having = 'HAVING spent >= 200000'; break;
        case 'inactive': $having = 'HAVING purchases >= 3 AND last_purchase < CURDATE() - INTERVAL ' . max(30, (int) ($param ?: 90)) . ' DAY'; break;
        case 'discount_sensitive': $having = 'HAVING purchases >= 2 AND SUM(s.discount_amount > 0) / purchases >= 0.5'; break;
        case 'category': $where = ' AND ' . $bought((string) $param); break;
        case 'cross_sell': [$a, $b] = array_pad(explode('|', (string) $param, 2), 2, ''); $where = ' AND ' . $bought($a) . ' AND NOT ' . $bought($b); break;
        case 'loyalty': $where = ' AND c.loyalty_member = 1'; break;
        default: $where = ' AND c.marketing_consent = 1';
    }
    return rows("$base$where GROUP BY c.id $having ORDER BY spent DESC LIMIT $limit");
}

function customer_retention(int $days = 90): array
{
    $now = (int) scalar("SELECT COUNT(DISTINCT customer_id) FROM sales WHERE customer_id IS NOT NULL AND status IN " . SALE_COUNTED . " AND sale_date >= CURDATE() - INTERVAL $days DAY");
    $prev = (int) scalar("SELECT COUNT(DISTINCT customer_id) FROM sales WHERE customer_id IS NOT NULL AND status IN " . SALE_COUNTED . " AND sale_date >= CURDATE() - INTERVAL " . ($days * 2) . " DAY AND sale_date < CURDATE() - INTERVAL $days DAY");
    $kept = (int) scalar("SELECT COUNT(*) FROM (SELECT DISTINCT customer_id FROM sales WHERE customer_id IS NOT NULL AND status IN " . SALE_COUNTED . " AND sale_date >= CURDATE() - INTERVAL $days DAY) a
        JOIN (SELECT DISTINCT customer_id FROM sales WHERE status IN " . SALE_COUNTED . " AND sale_date >= CURDATE() - INTERVAL " . ($days * 2) . " DAY AND sale_date < CURDATE() - INTERVAL $days DAY) b ON a.customer_id = b.customer_id");
    $repeat = (int) scalar("SELECT COUNT(*) FROM (SELECT customer_id FROM sales WHERE customer_id IS NOT NULL AND status IN " . SALE_COUNTED . " AND sale_date >= CURDATE() - INTERVAL $days DAY GROUP BY customer_id HAVING COUNT(*) > 1) x");
    return ['days' => $days, 'active_customers' => $now, 'previous_active' => $prev, 'retention_pct' => $prev ? round($kept / $prev * 100, 1) : null, 'repeat_rate_pct' => $now ? round($repeat / $now * 100, 1) : null,
        'avg_lifetime_value' => (float) scalar("SELECT COALESCE(ROUND(AVG(t),0),0) FROM (SELECT SUM(total_amount) t FROM sales WHERE customer_id IS NOT NULL AND status IN " . SALE_COUNTED . ' GROUP BY customer_id) x')];
}

/** Stock value by how long ago the item last arrived. */
function stock_ageing(?int $branch = null): array
{
    return rows("SELECT CASE WHEN age <= 30 THEN '0-30 days' WHEN age <= 60 THEN '31-60 days' WHEN age <= 90 THEN '61-90 days' WHEN age <= 180 THEN '91-180 days' ELSE '180+ days' END AS bucket,
        COUNT(*) AS items, SUM(qty) AS units, ROUND(SUM(qty * cost),0) AS value, MIN(age) AS ord
      FROM (SELECT bs.variant_id, bs.branch_id, bs.stock_qty AS qty, bs.cost_price AS cost, DATEDIFF(CURDATE(), COALESCE((SELECT MAX(m.created_at) FROM stock_movements m WHERE m.variant_id = bs.variant_id AND m.branch_id = bs.branch_id AND m.change_qty > 0 AND m.type IN ('purchase','initial','transfer_in')), '2020-01-01')) AS age
            FROM branch_stock bs WHERE bs.stock_qty > 0" . bsql($branch, 'bs.branch_id') . ') x GROUP BY bucket ORDER BY ord');
}

function promotion_performance(): array
{
    return rows("SELECT pr.id, pr.name, pr.status, pr.start_date, pr.end_date, COUNT(DISTINCT si.sale_id) AS sales, COALESCE(SUM(si.quantity),0) AS units, ROUND(COALESCE(SUM(si.line_total),0),0) AS revenue,
        ROUND(COALESCE(SUM(si.discount_amount),0),0) AS discount_given, ROUND(COALESCE(SUM(si.line_total - si.tax_amount - si.unit_cost * si.quantity),0),0) AS gross_profit
      FROM promotions pr LEFT JOIN sale_items si ON si.promotion_id = pr.id LEFT JOIN sales s ON s.id = si.sale_id GROUP BY pr.id ORDER BY pr.start_date DESC");
}

/** Days/branches where rostered staff (minus approved leave) fall below the branch minimum. */
function staffing_gaps(string $from, string $to, ?int $branch = null): array
{
    $out = [];
    for ($t = strtotime($from); $t <= strtotime($to) && count($out) < 100; $t += 86400) {
        $d = date('Y-m-d', $t);
        foreach (branches_all() as $id => $b) {
            if ($b['type'] === 'online' || ($branch !== null && $branch !== $id)) continue;
            $n = (int) scalar("SELECT COUNT(*) FROM roster r JOIN employees e ON e.id = r.employee_id AND e.is_active = 1 WHERE r.work_date = ? AND r.branch_id = ?
                AND NOT EXISTS (SELECT 1 FROM leave_requests l WHERE l.employee_id = r.employee_id AND l.status = 'approved' AND ? BETWEEN l.from_date AND l.to_date)", [$d, $id, $d]);
            if ($n >= (int) $b['min_staff']) continue;
            $free = array_column(rows("SELECT e.full_name FROM employees e WHERE e.branch_id = ? AND e.is_active = 1 AND NOT EXISTS (SELECT 1 FROM roster r WHERE r.employee_id = e.id AND r.work_date = ?)
                AND NOT EXISTS (SELECT 1 FROM leave_requests l WHERE l.employee_id = e.id AND l.status = 'approved' AND ? BETWEEN l.from_date AND l.to_date) LIMIT 5", [$id, $d, $d]), 'full_name');
            $out[] = ['date' => $d, 'day' => date('D', $t), 'branch_id' => $id, 'branch' => $b['name'], 'scheduled' => $n, 'required' => (int) $b['min_staff'], 'available_staff' => $free];
        }
    }
    return $out;
}

function catalog_quality(): array
{
    return rows("SELECT p.id AS product_id, p.name, c.name AS category, IF(p.image IS NULL OR p.image = '', 'yes', '') AS missing_image, IF(p.description IS NULL OR p.description = '', 'yes', '') AS missing_description,
        IF(p.category_id IS NULL, 'yes', '') AS missing_category, IF(NOT EXISTS (SELECT 1 FROM supplier_products sp JOIN product_variants v ON v.id = sp.variant_id WHERE v.product_id = p.id), 'yes', '') AS missing_supplier, p.status
      FROM products p LEFT JOIN categories c ON c.id = p.category_id WHERE p.is_active = 1 AND (p.image IS NULL OR p.image = '' OR p.description IS NULL OR p.description = '' OR p.category_id IS NULL OR p.status = 'draft') ORDER BY (p.description IS NULL) DESC, p.name");
}
