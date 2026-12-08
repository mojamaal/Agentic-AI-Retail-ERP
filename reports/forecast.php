<?php
/** Forecasting & recommendations: what is likely to happen, what to do about it, and how reliable that is. */
require_once __DIR__ . '/../includes/widgets.php';
require_once __DIR__ . '/../includes/forecast/prescribe.php';
require_permission(['reports.view', 'inventory.view', 'finance.view']);

handle_actions([
    'assumptions' => ['settings.manage', function ($p) {
        $vals = ['service_level' => max(50, min(99.5, input_float($p, 'service_level', 95))), 'price_elasticity' => max(0.5, min(5, input_float($p, 'price_elasticity', 1.8))), 'holding_cost_pct' => max(0, min(20, input_float($p, 'holding_cost_pct', 2)))];
        foreach ($vals as $k => $v) db()->prepare('INSERT INTO settings (setting_key, setting_value) VALUES (?,?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)')->execute([$k, $v]);
        return ['Planning assumptions saved.'];
    }],
]);
$meta = fc_ensure(input($_GET, 'recalculate') === '1');

$tabs = ['actions' => ['What to do', 'list-checks', ['reports.view', 'inventory.view']], 'sales' => ['Sales outlook', 'trending-up', ['reports.view']], 'products' => ['Product demand', 'package-search', ['reports.view', 'inventory.view']],
    'reorder' => ['Reorder plan', 'truck', ['purchase.manage', 'requisitions.create', 'inventory.view']], 'transfers' => ['Stock moves', 'repeat', ['inventory.view', 'reports.view']], 'markdowns' => ['Overstock', 'badge-percent', ['products.view_cost']],
    'cash' => ['Cash flow', 'wallet', ['finance.view']], 'customers' => ['Customers at risk', 'user-round-x', ['customers.view', 'marketing.manage']], 'accuracy' => ['Accuracy', 'target', ['reports.view', 'inventory.view']]];
$tabs = array_filter($tabs, fn($t) => can_any($t[2]));
$tab = input($_GET, 'tab', (string) array_key_first($tabs));
if (!isset($tabs[$tab])) $tab = (string) array_key_first($tabs);
$b = current_branch_id();
if (!user_has_all_branches()) $b = (int) current_user()['branch_id'];
$cost = can('products.view_cost');

$chart = function (array $c) { return '<div class="card mb-4"><div class="card-head"><div><h3>' . e($c['title']) . '</h3><div class="sub">' . e($c['sub'] ?? '') . '</div></div><div class="fc-legend">' . ($c['actual'] ? '<span class="a">Actual</span>' : '') . '<span class="f">Forecast</span>' . ($c['high'] ? '<span class="r">Likely range</span>' : '') . '</div></div><div class="fc-chart" data-forecast=\'' . e(json_encode($c)) . '\'></div></div>'; };
// Days between the last recorded sale and today have no figure: keep them on the date axis, left blank.
$gap = function (array &$labels, array &$actual) use ($meta) {
    if (!$meta) return;
    for ($d = date('Y-m-d', strtotime($meta['asof'] . ' +1 day')); $d < date('Y-m-d'); $d = date('Y-m-d', strtotime("$d +1 day"))) { $labels[] = $d; $actual[] = null; }
};
$ask = fn(string $prompt, string $label = 'Prepare with AI') => can('ai.use') ? '<button type="button" class="btn btn-secondary btn-sm" data-ai-ask="' . e($prompt) . '">' . $label . '</button>' : '';

$pageTitle = 'Forecasting';
require __DIR__ . '/../includes/header.php';
page_header('Forecasting', $meta ? 'Built from sales up to <strong>' . e(fmt_date($meta['asof'])) . '</strong> · recalculated daily' : 'Not enough sales history yet.',
    ask_ai('What does the forecast say we should do this week, and how reliable is it?', 'Explain with AI') . '<a class="btn btn-secondary" href="?tab=' . e($tab) . '&recalculate=1">' . icon('refresh-cw', 15) . ' Recalculate</a>');
if (!$meta) { echo '<div class="card">' . empty_state('trending-up', 'Nothing to forecast yet', 'Forecasts appear once there are a few months of sales.') . '</div>'; require __DIR__ . '/../includes/footer.php'; exit; }
if ((time() - strtotime($meta['asof'])) / 86400 > 2.5) echo '<div class="alert alert-warning">' . icon('alert-triangle', 18) . '<span>The latest sales are from ' . e(fmt_date($meta['asof'])) . '. Forecasts assume nothing unusual happened since.</span></div>';
echo tab_bar(array_map(fn($t) => [$t[0], $t[1]], $tabs), $tab);

if ($tab === 'actions') {
    $list = recommended_actions($b, 14);
    echo card('Recommended actions, most urgent first', data_table(['When' => fn($r) => '<span class="badge badge-' . ($r['when'] === 'Order today' ? 'error' : ($r['when'] === 'This week' ? 'warning' : 'neutral')) . '">' . e($r['when'] === 'Order today' ? 'Today' : $r['when']) . '</span>',
        'Do this' => fn($r) => '<strong>' . e($r['action']) . '</strong><div class="cell-sub">' . e($r['area']) . ' · ' . e($r['why']) . '</div>', '#At stake' => fn($r) => $r['impact'] > 1000 ? format_money($r['impact']) . '<div class="cell-sub">' . e($r['impact_label']) . '</div>' : '—', '' => fn($r) => $ask($r['prompt'])], $list, 'Nothing needs doing', 'Stock and cash look healthy against the forecast.', 'check-circle-2'),
        'Worked out from the demand forecast, supplier lead times, stock already on order and your service level. You approve anything before it happens.');
} elseif ($tab === 'sales') {
    $bid = $b ?? 0;
    $f30 = fc_revenue($bid, 30); $f7 = fc_revenue($bid, 7);
    if (!$f30) echo '<div class="card">' . empty_state('trending-up', 'No sales forecast for this location') . '</div>';
    else {
        $from = date('Y-m-d', strtotime($meta['asof'] . ' -59 days'));
        $sold = array_column(sales_breakdown($from, $meta['asof'], 'day', $b, null, 400), 'revenue', 'label');
        $labels = []; $actual = [];
        for ($d = $from; $d <= $meta['asof']; $d = date('Y-m-d', strtotime("$d +1 day"))) { $labels[] = $d; $actual[] = (float) ($sold[$d] ?? 0); }
        $last30 = (float) array_sum(array_slice($actual, -30));
        $gap($labels, $actual);
        $d60 = fc_revenue($bid, 60);
        echo '<div class="grid grid-4 mb-4">' . kpi('Next 7 days', format_money_short($f7['total']), 'calendar', 'blue', format_money_short($f7['low']) . ' – ' . format_money_short($f7['high']))
            . kpi('Next 30 days', format_money_short($f30['total']), 'calendar-range', 'purple', format_money_short($f30['low']) . ' – ' . format_money_short($f30['high']))
            . kpi('Against the last 30 days', $last30 > 0 ? sprintf('%+.0f%%', ($f30['total'] - $last30) / $last30 * 100) : '—', 'trending-up', 'green', 'Last 30: ' . format_money_short($last30))
            . kpi('Typical error', $f30['wape'] === null ? '—' : $f30['wape'] . '%', 'target', 'amber', 'On 2-week totals it had not seen') . '</div>';
        $sd = $d60['sigma_day'];
        echo $chart(['title' => 'Daily sales: recent and expected', 'sub' => branch_scope_label(), 'money' => true,
            'labels' => array_merge($labels, $d60['dates']), 'actual' => $actual, 'forecast' => array_map(fn($v) => round($v), $d60['daily']),
            'low' => array_map(fn($v) => round(max(0, $v - FC_Z80 * $sd * 0.5)), $d60['daily']), 'high' => array_map(fn($v) => round($v + FC_Z80 * $sd * 0.5), $d60['daily'])]);
        $rows = [];
        foreach (accessible_branches() as $id => $br) { $x = fc_revenue($id, 30); if (!$x) continue; $prev = sales_totals(date('Y-m-d', strtotime($meta['asof'] . ' -29 days')), $meta['asof'], $id)['revenue']; $rows[] = $x + ['name' => $br['name'], 'prev' => $prev]; }
        if (count($rows) > 1) echo card('Next 30 days by location', data_table(['Location' => fn($r) => '<strong>' . e($r['name']) . '</strong>', '#Last 30 days' => fn($r) => format_money($r['prev']), '#Forecast' => fn($r) => '<strong>' . format_money($r['total']) . '</strong>', '#Likely range' => fn($r) => format_money_short($r['low']) . ' – ' . format_money_short($r['high']), '#Change' => fn($r) => $r['prev'] > 0 ? sprintf('%+.0f%%', ($r['total'] - $r['prev']) / $r['prev'] * 100) : '—'], $rows));
    }
} elseif ($tab === 'products') {
    $position = array_column(stock_position($b), null, 'variant_id');
    $sel = input_int($_GET, 'product');
    if ($sel && isset($position[$sel]) && ($f = fc_demand($sel, $b, 45))) {
        $from = date('Y-m-d', strtotime($meta['asof'] . ' -59 days'));
        $sold = array_column(rows('SELECT DATE(s.sale_date) d, SUM(si.quantity) q FROM sale_items si JOIN sales s ON s.id = si.sale_id WHERE si.variant_id = ? AND s.status IN ' . SALE_COUNTED . ' AND s.sale_date >= ?' . bsql($b, 's.branch_id') . ' GROUP BY d', [$sel, $from]), 'q', 'd');
        $labels = []; $actual = [];
        for ($d = $from; $d <= $meta['asof']; $d = date('Y-m-d', strtotime("$d +1 day"))) { $labels[] = $d; $actual[] = (float) ($sold[$d] ?? 0); }
        $gap($labels, $actual);
        for ($i = 0; $i < count($f['daily']); $i++) $labels[] = date('Y-m-d', strtotime("+$i days"));
        $sd = $f['sigma'] / sqrt(count($f['daily']));
        $s = $position[$sel];
        $out = fc_stockout_day($f['daily'], max(0, (float) $s['available']), (float) $s['incoming'], $s['eta']);
        $f14 = fc_demand($sel, $b, 14);
        echo '<div class="grid grid-4 mb-4">' . kpi('Expected in 14 days', number_format(round($f14['units'])), 'package', 'blue', 'Likely ' . floor($f14['low']) . ' – ' . ceil($f14['high']))
            . kpi('Available now', number_format((int) $s['available']), 'boxes', 'purple', (int) $s['incoming'] ? (int) $s['incoming'] . ' on order, ' . fmt_date($s['eta']) : 'Nothing on order')
            . kpi('Runs out', $out === null ? 'Not in 45 days' : ($out === 0 ? 'Today' : 'In ' . $out . ' days'), 'alarm-clock', $out !== null && $out < 10 ? 'red' : 'green', $out === null ? '' : fmt_date(date('Y-m-d', strtotime("+$out days"))))
            . kpi('Typical error', $f['wape'] === null ? '—' : $f['wape'] . '%', 'target', 'amber', 'Method: ' . $f['model']) . '</div>';
        echo $chart(['title' => $s['product'] . ': units per day', 'sub' => branch_scope_label(), 'money' => false, 'labels' => $labels, 'actual' => $actual,
            'forecast' => array_map(fn($v) => round($v, 1), $f['daily']), 'low' => array_map(fn($v) => round(max(0, $v - FC_Z80 * $sd), 1), $f['daily']), 'high' => array_map(fn($v) => round($v + FC_Z80 * $sd, 1), $f['daily'])]);
    }
    $list = [];
    foreach ($position as $vid => $s) {
        $f = fc_demand((int) $vid, $b, 30); if (!$f) continue;
        $list[] = $s + ['f14' => array_sum(array_slice($f['daily'], 0, 14)), 'f30' => $f['units'], 'lo' => $f['low'], 'hi' => $f['high'], 'out' => fc_stockout_day($f['daily'], max(0, (float) $s['available']), (float) $s['incoming'], $s['eta']), 'wape' => $f['wape']];
    }
    usort($list, fn($x, $y) => $y['f30'] * $y['price'] <=> $x['f30'] * $x['price']);
    echo card('Demand forecast by product', data_table(['Product' => fn($r) => '<a class="link" href="?tab=products&product=' . (int) $r['variant_id'] . '">' . e($r['product']) . '</a>', '#Available' => fn($r) => (int) $r['available'], '#Next 14 days' => fn($r) => number_format(round($r['f14'])), '#Next 30 days' => fn($r) => '<strong>' . number_format(round($r['f30'])) . '</strong>', '#Range (30 days)' => fn($r) => floor($r['lo']) . ' – ' . ceil($r['hi']),
        '#Runs out in' => fn($r) => $r['out'] === null ? '30+ days' : '<span class="badge badge-' . ($r['out'] <= 10 ? 'error' : 'warning') . '">' . $r['out'] . ' days</span>', '#Typical error' => fn($r) => $r['wape'] === null ? '—' : $r['wape'] . '%'], $list, 'No forecasts'), 'Select a product to see its chart');
} elseif ($tab === 'reorder') {
    $plan = reorder_plan(null, 60);   // buying is central: the whole business, whatever branch is selected
    echo card('Reorder plan', data_table(['Product' => fn($r) => '<strong>' . e($r['product']) . '</strong><div class="cell-sub">' . (int) $r['available'] . ' available · ' . (int) $r['incoming'] . ' on order' . ($r['requested'] ? ' · ' . (int) $r['requested'] . ' requested' : '') . '</div>', 'When' => fn($r) => '<span class="badge badge-' . ($r['urgency'] === 'Order today' ? 'error' : ($r['urgency'] === 'This week' ? 'warning' : 'neutral')) . '">' . e($r['urgency']) . '</span>',
        '#Runs out' => fn($r) => $r['stockout_date'] ? e(date('j M', strtotime($r['stockout_date']))) : '—', '#Forecast 14d' => fn($r) => (int) $r['forecast_14d'], '#Risk before delivery' => fn($r) => round($r['stockout_risk'] * 100) . '%', '#Order' => fn($r) => '<strong>' . (int) $r['quantity'] . '</strong><div class="cell-sub">safety ' . (int) $r['safety_stock'] . '</div>',
        'Supplier' => fn($r) => e($r['supplier'] ?? '—') . '<div class="cell-sub">' . (int) $r['lead_days'] . ' day lead</div>'] + ($cost ? ['#Cost' => fn($r) => format_money($r['order_cost'])] : []) + ['' => fn($r) => can('requisitions.create') ? $ask('Prepare a requisition for ' . $r['quantity'] . ' ' . $r['product'] . ($r['supplier'] ? ' from ' . $r['supplier'] : '')) : ''], $plan, 'Nothing to order', 'Stock plus incoming orders covers the forecast.', 'check-circle-2'),
        'Whole business. Order-up-to = forecast over lead time + 14 days, plus safety stock for a ' . setting('service_level', '95') . '% service level. Supplier chosen on price plus expected lost margin while waiting.');
} elseif ($tab === 'transfers') {
    echo card('Move stock before it runs out', data_table(['Product' => fn($r) => '<strong>' . e($r['product']) . '</strong>', 'From' => fn($r) => e($r['from']), 'To' => fn($r) => e($r['to']), '#Move' => fn($r) => '<strong>' . (int) $r['quantity'] . '</strong>', '#They have' => fn($r) => (int) $r['to_has'], '#Sell per week' => fn($r) => e($r['to_weekly_demand']), '#Sales protected' => fn($r) => format_money($r['sales_protected']),
        '' => fn($r) => can('transfers.manage') ? $ask("Prepare a transfer request of {$r['quantity']} {$r['product']} from {$r['from']} to {$r['to']}") : ''], rebalance_plan(60), 'Stock is where demand is', '', 'check-circle-2'), 'Stores with under a week of cover, filled from locations that keep six weeks for themselves');
} elseif ($tab === 'markdowns') {
    echo card('Overstock: discount or hold?', data_table(['Product' => fn($r) => '<strong>' . e($r['product']) . '</strong>', '#Stock' => fn($r) => (int) $r['stock'], '#Value at cost' => fn($r) => format_money($r['stock_value']), '#Expected in 90 days' => fn($r) => (int) $r['demand_90d'], '#Months to clear' => fn($r) => $r['months_to_clear'] ?? 'Never', 'Recommendation' => fn($r) => '<span class="badge badge-' . ($r['discount_pct'] ? 'orange' : ($r['demand_90d'] ? 'neutral' : 'error')) . '">' . e($r['action']) . '</span>', '#Extra profit' => fn($r) => $r['gain'] > 0 ? format_money($r['gain']) : '—',
        '' => fn($r) => $r['discount_pct'] && can('promotions.manage') ? $ask("Prepare a {$r['discount_pct']}% promotion on {$r['product']}") : ''], markdown_plan($b, 50), 'No overstock', '', 'check-circle-2'),
        'Assumes a price elasticity of ' . setting('price_elasticity', '1.8') . ' (not measured: your history has too few price changes) and holding cost of ' . setting('holding_cost_pct', '2') . '% a month. Never below the minimum margin.');
} elseif ($tab === 'cash') {
    $c = cashflow_forecast(60);
    echo '<div class="alert alert-' . ($c['lowest'] < 0 ? 'error' : 'info') . '">' . icon('wallet', 18) . '<span><strong>' . e($c['advice']) . '</strong></span></div>';
    echo '<div class="grid grid-4 mb-4">' . kpi('Cash + bank today', format_money_short($c['opening']), 'landmark', 'blue') . kpi('Lowest point', format_money_short($c['lowest']), 'trending-down', $c['lowest'] < 0 ? 'red' : 'amber', fmt_date($c['lowest_date'])) . kpi('In 60 days', format_money_short($c['closing']), 'calendar-range', 'green') . kpi('Supplier payments', format_money_short($c['supplier_payments']), 'file-clock', 'purple', 'Payroll ' . format_money_short($c['payroll'])) . '</div>';
    echo $chart(['title' => 'Projected cash and bank balance', 'sub' => $c['assumptions'], 'money' => true, 'labels' => array_column($c['series'], 'date'), 'actual' => [], 'forecast' => array_column($c['series'], 'balance'), 'low' => [], 'high' => []]);
} elseif ($tab === 'customers') {
    $m = churn_model(60);
    echo '<div class="alert alert-info">' . icon('info', 18) . '<span>' . ($m['method'] === 'model' ? 'Ranked by a model that predicts who will not buy in the next 90 days (ranking quality AUC ' . $m['auc'] . ' on customers it was not trained on).' : 'The churn model did not rank unseen customers reliably' . ($m['auc'] !== null ? ' (AUC ' . $m['auc'] . ', 0.5 is chance)' : '') . ', so it is not used. This list shows customers who are well overdue against their own buying rhythm.') . '</span></div>';
    echo card('Customers to win back', data_table(['Customer' => fn($r) => '<a class="link" href="' . e(app_url('/customers/view.php?id=' . $r['customer_id'])) . '">' . e($r['name']) . '</a><div class="cell-sub">' . e($r['phone']) . '</div>'] + ($m['method'] === 'model' ? ['#Chance of leaving' => fn($r) => $r['churn_probability'] . '%'] : []) + ['#Quiet for' => fn($r) => (int) $r['days_quiet'] . ' days', '#Usually every' => fn($r) => (int) $r['usual_gap_days'] . ' days', '#Purchases' => fn($r) => (int) $r['purchases'], '#Quarterly value' => fn($r) => format_money($r['value_at_risk']), 'Marketing' => fn($r) => $r['consent'] ? '<span class="badge badge-success">Agreed</span>' : '<span class="badge badge-neutral">No consent</span>'], $m['customers'], 'Nobody looks at risk', '', 'check-circle-2'), '', can('marketing.manage') ? $ask('Prepare a win-back campaign for customers who are overdue against their usual buying rhythm', 'Draft campaign with AI') : '');
} else {
    $row = fn($name, $x) => ['name' => $name] + $x;
    $acc = [$row('Product units', $meta['products']), $row('Revenue, each location', $meta['revenue'])];
    if (($all = fc_revenue(0, 14)) && $all['wape'] !== null) $acc[] = $row('Revenue, whole business', ['wape' => $all['wape'], 'baseline_wape' => $all['baseline_wape'], 'coverage80' => null, 'bias' => null]);
    echo card('How accurate has it been?', data_table(['Forecast' => fn($r) => '<strong>' . e($r['name']) . '</strong>', '#This system' => fn($r) => $r['wape'] . '% error', '#Simple 30-day average' => fn($r) => $r['baseline_wape'] . '% error', '#Better by' => fn($r) => $r['baseline_wape'] > 0 ? sprintf('%+.0f%%', ($r['baseline_wape'] - $r['wape']) / $r['baseline_wape'] * 100) : '—', '#Actual inside 80% range' => fn($r) => $r['coverage80'] === null ? '—' : $r['coverage80'] . '%', '#Bias' => fn($r) => $r['bias'] === null ? '—' : sprintf('%+.1f%%', $r['bias'])], $acc),
        'Measured on the latest 8 weeks (four 2-week windows), which were not used to choose the models. Error = total absolute miss ÷ actual.');
    echo '<div class="card mb-4"><h3 class="mb-2">How to read this</h3><ul class="text-sm" style="list-style:disc;padding-left:18px"><li>' . e((string) $meta['history_days']) . ' days of history, so each season has been seen only once: expect larger misses around festivals until there are two years.</li><li>Days that look like stock-outs are not counted as zero demand.</li><li>The back-test cannot judge promotions, price changes or events the history does not contain.</li><li>Calculated ' . e(fmt_datetime($meta['at'])) . ' in ' . e((string) $meta['seconds']) . 's for ' . (int) $meta['series'] . ' series.</li></ul></div>';
    if (can('settings.manage')) echo '<form method="post" class="card" style="max-width:720px">' . csrf_field() . '<input type="hidden" name="action" value="assumptions"><h3 class="mb-3">Planning assumptions</h3><div class="form-row">' . field('Service level % (chance of not running out)', 'service_level', 'number', setting('service_level', '95'), 'step="0.5" min="50" max="99.5"') . field('Price elasticity', 'price_elasticity', 'number', setting('price_elasticity', '1.8'), 'step="0.1" min="0.5" max="5"') . field('Holding cost % per month', 'holding_cost_pct', 'number', setting('holding_cost_pct', '2'), 'step="0.5" min="0"') . '</div><button class="btn btn-primary">Save</button></form>';
}
require __DIR__ . '/../includes/footer.php';
