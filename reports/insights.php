<?php
/** Cross-department analyses: replenishment, transfers, slow stock, ageing, margins, promotions, suppliers, catalogue, customers. */
require_once __DIR__ . '/../includes/widgets.php';
require_once __DIR__ . '/../includes/analytics.php';
require_permission(['reports.view', 'inventory.view', 'products.view']);

$views = ['replenishment' => ['Replenishment', 'alert-triangle', ['inventory.view', 'reports.view']], 'transfers' => ['Transfers', 'repeat', ['inventory.view', 'reports.view']], 'slow' => ['Slow stock', 'snail', ['inventory.view', 'reports.view']], 'ageing' => ['Stock ageing', 'hourglass', ['reports.view']],
    'promo' => ['Promotion ideas', 'tags', ['promotions.manage', 'reports.view']], 'margins' => ['Margins', 'percent', ['products.view_cost']], 'suppliers' => ['Suppliers', 'building-2', ['suppliers.view']], 'channels' => ['Channels & staff', 'split', ['reports.view']], 'catalog' => ['Catalogue gaps', 'image-off', ['products.view']]];
$views = array_filter($views, fn($v) => can_any($v[2]));
$view = input($_GET, 'view', (string) array_key_first($views));
if (!isset($views[$view])) $view = (string) array_key_first($views);
$b = current_branch_id();
$cost = can('products.view_cost');

$pageTitle = 'Business Insights';
require __DIR__ . '/../includes/header.php';
page_header('Business insights', 'Live analysis of ' . e(branch_scope_label()) . '.', ask_ai(['replenishment' => 'Which products are selling well but are at risk of running out of stock in the next seven days?', 'transfers' => 'Find products that are out of stock in Kandy but available in Colombo', 'slow' => 'Which products have not sold in the last 30 days?', 'ageing' => 'Show me products with more than 90 days of stock', 'promo' => 'Find products with high stock levels and declining sales that we could promote without selling below our minimum margin', 'margins' => 'Which categories generated the highest gross profit this month?', 'suppliers' => 'Which suppliers have increased their prices during the last three months?', 'channels' => 'Compare our online sales with physical store sales over the last 30 days', 'catalog' => 'Show me all products that have no product images or descriptions'][$view], 'Explain with AI'));
echo tab_bar(array_map(fn($v) => [$v[0], $v[1]], $views), $view, 'view');
$name = fn($r) => '<strong>' . e($r['product']) . '</strong>';

if ($view === 'replenishment') {
    $d = max(1, min(90, input_int($_GET, 'days', 14)));
    echo '<div class="chip-group mb-4">'; foreach ([7, 14, 30] as $n) echo '<a class="chip ' . ($d === $n ? 'active' : '') . '" href="?view=replenishment&days=' . $n . '">Runs out within ' . $n . ' days</a>'; echo '</div>';
    echo card('Stock-out risk', data_table(['Product' => $name, '#Available' => fn($r) => (int) $r['available'], '#Reserved' => fn($r) => (int) $r['reserved'], '#Sold / day' => fn($r) => e($r['daily_sales']), '#Days left' => fn($r) => '<span class="badge badge-' . ($r['days_cover'] <= 4 ? 'error' : 'warning') . '">' . e((string) $r['days_cover']) . '</span>', '#On order' => fn($r) => (int) $r['incoming'] ? (int) $r['incoming'] . '<div class="cell-sub">' . e(fmt_date($r['eta'])) . '</div>' : '—', '#Lead (days)' => fn($r) => (int) $r['lead_days'], '#Suggested order' => fn($r) => '<strong>' . (int) $r['recommended_qty'] . '</strong>', 'Supplier' => fn($r) => e($r['supplier'] ?? '—'),
        '' => fn($r) => can('requisitions.create') ? '<button type="button" class="btn btn-secondary btn-sm" data-ai-ask="' . e('Prepare a replenishment requisition for ' . $r['product']) . '">Prepare with AI</button>' : ''], stockout_risk($d, $b, 80), 'No stock-out risk', '', 'check-circle-2'), 'Suggested quantity covers lead time plus 14 days and safety stock, less stock already on order');
} elseif ($view === 'transfers') {
    echo card('Move stock to where it is needed', data_table(['Product' => $name, 'Short at' => fn($r) => e($r['short_at']), '#Has' => fn($r) => (int) $r['short_qty'], 'Available at' => fn($r) => e($r['surplus_at']), '#Holds' => fn($r) => (int) $r['surplus_qty'], '#Suggested move' => fn($r) => '<strong>' . (int) $r['suggested_qty'] . '</strong>', '' => fn($r) => can('transfers.manage') ? '<button type="button" class="btn btn-secondary btn-sm" data-ai-ask="' . e("Prepare a transfer request of {$r['suggested_qty']} {$r['product']} from {$r['surplus_at']} to {$r['short_at']}") . '">Request with AI</button>' : ''], transfer_opportunities($b, 80), 'Stock is well balanced', '', 'check-circle-2'));
} elseif ($view === 'slow') {
    $d = max(7, min(365, input_int($_GET, 'days', 30)));
    echo '<div class="chip-group mb-4">'; foreach ([30, 60, 90] as $n) echo '<a class="chip ' . ($d === $n ? 'active' : '') . '" href="?view=slow&days=' . $n . '">No sales in ' . $n . ' days</a>'; echo '</div>';
    $c = ['Product' => $name, 'Category' => fn($r) => e($r['category']), '#In stock' => fn($r) => (int) $r['stock']]; if ($cost) $c['#Value at cost'] = fn($r) => format_money($r['stock_value']);
    echo card('Not selling', data_table($c, slow_movers($d, $b, 0, 100), 'Everything has sold', '', 'check-circle-2'));
    $c['#Days of stock'] = fn($r) => $r['days_cover'] === null ? 'No sales' : (int) $r['days_cover'];
    echo card('More than 90 days of stock', data_table($c, slow_movers(60, $b, 90, 100), 'No excess stock'));
} elseif ($view === 'ageing') {
    $age = stock_ageing($b);
    $c = ['Age since last receipt' => fn($r) => '<strong>' . e($r['bucket']) . '</strong>', '#Stock lines' => fn($r) => (int) $r['items'], '#Units' => fn($r) => number_format((int) $r['units'])]; if ($cost) $c['#Value at cost'] = fn($r) => format_money($r['value']);
    if ($cost && $age) { $chart = ['title' => 'Stock value by age', 'labels' => array_column($age, 'bucket'), 'values' => array_map('floatval', array_column($age, 'value'))]; echo '<div class="card mb-4"><div class="chart-wrap" data-chart=\'' . e(json_encode($chart)) . '\'></div></div>'; }
    echo card('Stock ageing', data_table($c, $age, 'No stock'));
} elseif ($view === 'promo') {
    echo card('Promotion candidates', data_table(['Product' => $name, '#Stock' => fn($r) => (int) $r['stock'], '#Sold (30 days)' => fn($r) => (int) $r['sold_30d'], '#Trend' => fn($r) => $r['sales_trend_pct'] === null ? '—' : $r['sales_trend_pct'] . '%', '#Days of cover' => fn($r) => (int) $r['days_cover'], '#Price' => fn($r) => format_money($r['price'])] + ($cost ? ['#Margin' => fn($r) => $r['margin_pct'] . '%', '#Max discount' => fn($r) => $r['max_discount_pct'] . '%', '#Margin after' => fn($r) => $r['margin_after_pct'] . '%'] : []) + ['#Suggested' => fn($r) => '<span class="badge badge-orange">' . $r['suggested_discount_pct'] . '% off</span>'], promotion_candidates(null, $b, 40), 'Nothing needs promoting'), 'Overstocked items that stay above the ' . setting('min_margin_pct', '15') . '% minimum margin');
} elseif ($view === 'margins') {
    $min = (float) setting('min_margin_pct', '15');
    echo card('Lowest margins', data_table(['Product' => $name, '#Cost' => fn($r) => format_money($r['cost_price']), '#Price' => fn($r) => format_money($r['price']), '#Margin' => fn($r) => '<span class="badge badge-' . ($r['m'] < $min ? 'error' : 'neutral') . '">' . round($r['m'], 1) . '%</span>'], rows('SELECT ' . VNAME . ' AS product, v.price, v.cost_price, (v.price - v.cost_price) / v.price * 100 AS m FROM product_variants v JOIN products p ON p.id = v.product_id WHERE v.is_active = 1 AND v.price > 0 ORDER BY m LIMIT 25')), 'Minimum allowed: ' . $min . '%');
    echo card('Gross profit by category (30 days)', data_table(['Category' => fn($r) => e($r['label']), '#Revenue' => fn($r) => format_money($r['revenue']), '#Gross profit' => fn($r) => format_money($r['gross_profit']), '#Discounts' => fn($r) => format_money($r['discounts'])], sales_breakdown(date('Y-m-d', strtotime('-29 days')), date('Y-m-d'), 'category', $b)));
} elseif ($view === 'suppliers') {
    echo card('Delivery performance (12 months)', data_table(['Supplier' => fn($r) => '<strong>' . e($r['supplier']) . '</strong>', '#Orders' => fn($r) => (int) $r['orders'], '#On time' => fn($r) => ($r['on_time_pct'] ?? '—') . '%', '#Fill rate' => fn($r) => ($r['fill_rate_pct'] ?? '—') . '%', '#Rejected units' => fn($r) => (int) $r['units_rejected'], '#Avg lead (days)' => fn($r) => e($r['avg_lead_days']), '#Overdue now' => fn($r) => (int) $r['overdue_open'], '#Score' => fn($r) => '<span class="badge badge-' . ($r['score'] >= 80 ? 'success' : ($r['score'] >= 60 ? 'warning' : 'error')) . '">' . e($r['score']) . '</span>'], supplier_performance()), 'Score = 60% on-time + 40% fill rate, less rejected goods');
    echo card('Purchase price changes (3 months)', data_table(['Supplier' => fn($r) => e($r['supplier']), 'Product' => $name, '#Was' => fn($r) => format_money($r['old_price']), '#Now' => fn($r) => format_money($r['new_price']), '#Change' => fn($r) => '<span class="badge badge-' . ($r['change_pct'] > 0 ? 'error' : 'success') . '">' . ($r['change_pct'] > 0 ? '+' : '') . $r['change_pct'] . '%</span>', 'Since' => fn($r) => e(fmt_date($r['changed_on']))], price_changes(3), 'No price changes'));
} elseif ($view === 'channels') {
    $f = date('Y-m-d', strtotime('-29 days')); $t = date('Y-m-d');
    $c = ['#Orders' => fn($r) => number_format((int) $r['orders']), '#Units' => fn($r) => number_format((int) $r['units']), '#Revenue' => fn($r) => format_money($r['revenue'])] + ($cost ? ['#Gross profit' => fn($r) => format_money($r['gross_profit'])] : []) + ['#Discounts' => fn($r) => format_money($r['discounts'])];
    echo card('Sales by channel (30 days)', data_table(['Channel' => fn($r) => e(channel_label($r['label']))] + $c, sales_breakdown($f, $t, 'channel', $b)));
    echo card('Sales by salesperson (30 days)', data_table(['Staff' => fn($r) => e($r['label'])] + $c, sales_breakdown($f, $t, 'salesperson', $b)));
} else {
    echo card('Incomplete product records', data_table(['Product' => fn($r) => '<a class="link" href="' . e(app_url('/inventory/product_view.php?id=' . $r['product_id'])) . '">' . e($r['name']) . '</a>', 'Category' => fn($r) => e($r['category']), 'Image' => fn($r) => $r['missing_image'] ? '<span class="badge badge-warning">Missing</span>' : '✓', 'Description' => fn($r) => $r['missing_description'] ? '<span class="badge badge-error">Missing</span>' : '✓', 'Supplier' => fn($r) => $r['missing_supplier'] ? '<span class="badge badge-warning">None</span>' : '✓', 'Status' => fn($r) => status_badge($r['status'])], catalog_quality(), 'The catalogue is complete', '', 'check-circle-2'));
}
require __DIR__ . '/../includes/footer.php';
