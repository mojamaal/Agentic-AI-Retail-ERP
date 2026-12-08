<?php
/** Read-only tools (included by ai_tools()). */

$r = function (string $name, string $agent, string|array $perm, string $desc, array $params, callable $run) use (&$tools) {
    $tools[$name] = ['kind' => 'read', 'agent' => $agent, 'perm' => $perm, 'desc' => $desc, 'params' => $params, 'run' => $run];
};
$P = ['from' => ['string', 'Start date YYYY-MM-DD'], 'to' => ['string', 'End date YYYY-MM-DD']];
$B = ['branch' => ['string', 'Branch/location name (Colombo, Kandy, Galle, Central Warehouse, Online). Omit for all.']];

// ---------------- Sales agent ----------------
$r('sales_report', 'sales', ['sales.view_all', 'reports.view'], 'Sales totals and a breakdown (revenue, orders, units, gross profit, discounts) grouped by day, week, month, branch, channel, product, category, salesperson, customer or brand. Use for top sellers, comparisons of today vs yesterday (call twice), highest gross profit categories.',
    $P + $B + ['group_by' => ['enum:day|week|month|branch|channel|product|category|salesperson|customer|brand', 'Dimension'], 'channel' => ['string', 'store, online (all non-store), whatsapp, social, marketplace, phone'], 'sort_by' => ['enum:revenue|units|gross_profit|orders', 'Ranking measure'], 'limit' => ['integer', 'Max rows, default 10']],
    function (array $a) {
        [$f, $t] = period_args($a, 7); $br = scope_branch($a); $g = a_str($a, 'group_by', 'day'); $ch = a_str($a, 'channel') ?: null;
        $tot = sales_totals($f, $t, $br, $ch);
        $rows = sales_breakdown($f, $t, $g, $br, $ch, 400);
        $sort = a_str($a, 'sort_by');
        if (in_array($sort, ['revenue', 'units', 'gross_profit', 'orders'], true)) usort($rows, fn($x, $y) => $y[$sort] <=> $x[$sort]);
        $rows = array_slice($rows, 0, in_array($g, ['day', 'week', 'month'], true) ? 400 : max(1, a_int($a, 'limit', 10)));
        if ($g === 'channel') foreach ($rows as &$x) $x['label'] = channel_label($x['label']);
        unset($x);
        $rows = strip_cost($rows);
        $title = 'Sales by ' . $g . ' · ' . fmt_date($f) . ' – ' . fmt_date($t) . ($br ? ' · ' . branch_row($br)['name'] : '');
        $blocks = [b_stats(array_filter(['Revenue' => money($tot['revenue']), 'Orders' => number_format($tot['orders']), 'Avg order' => money($tot['avg_order_value']), 'Gross margin' => can('products.view_cost') ? $tot['margin_pct'] . '%' : null]))];
        if (count($rows) > 1) $blocks[] = b_chart($title, array_column($rows, 'label'), array_column($rows, 'revenue'));
        $blocks[] = b_table($title, $rows, ['label' => ucfirst($g), 'orders' => ['Orders', 'int'], 'units' => ['Units', 'int'], 'revenue' => ['Revenue', 'money'], 'gross_profit' => ['Gross profit', 'money']], "/reports/sales.php?from=$f&to=$t");
        return res(['period' => [$f, $t], 'totals' => strip_cost([$tot])[0], 'rows' => $rows],
            'Revenue was **' . money($tot['revenue']) . '** from ' . number_format($tot['orders']) . ' orders (' . fmt_date($f) . ' – ' . fmt_date($t) . ").\n\n" . ($rows ? list_names($rows, 'label', fn($x) => money($x['revenue']) . ', ' . (int) $x['units'] . ' units') : 'No sales in this period.'), $blocks);
    });

$r('compare_channels', 'sales', ['sales.view_all', 'reports.view'], 'Compare online-channel sales with physical store sales: revenue, orders, average order value, margin, growth versus the previous period, best categories.', $P,
    function (array $a) {
        [$f, $t] = period_args($a, 30); $br = scope_branch([]);
        $days = (int) round((strtotime($t) - strtotime($f)) / 86400) + 1; $pt = date('Y-m-d', strtotime("$f -1 day")); $pf = date('Y-m-d', strtotime("$pt -" . ($days - 1) . ' days'));
        $out = [];
        foreach (['store' => 'Physical stores', 'online' => 'Online channels'] as $k => $label) {
            $n = sales_totals($f, $t, $br, $k); $p = sales_totals($pf, $pt, $br, $k);
            $cats = array_slice(sales_breakdown($f, $t, 'category', $br, $k), 0, 3);
            $out[] = ['channel' => $label] + $n + ['growth_pct' => pct_change($n['revenue'], $p['revenue']), 'top_categories' => implode(', ', array_column($cats, 'label'))];
        }
        $out = strip_cost($out);
        return res(['period' => [$f, $t], 'channels' => $out], list_names($out, 'channel', fn($x) => money($x['revenue']) . ', ' . $x['orders'] . ' orders, average ' . money($x['avg_order_value']) . ($x['growth_pct'] !== null ? ', ' . ($x['growth_pct'] >= 0 ? 'up ' : 'down ') . abs($x['growth_pct']) . '% on the previous period' : '') . '. Top categories: ' . $x['top_categories']),
            [b_chart('Revenue by channel', array_column($out, 'channel'), array_column($out, 'revenue')), b_table('Channel comparison', $out, ['channel' => 'Channel', 'revenue' => ['Revenue', 'money'], 'orders' => ['Orders', 'int'], 'avg_order_value' => ['Avg order', 'money'], 'margin_pct' => ['Margin', 'pct'], 'growth_pct' => ['Growth', 'pct'], 'top_categories' => 'Top categories'])]);
    });

$r('compare_branches', 'sales', 'reports.view', 'Compare store performance with the previous period and investigate why a branch is under-performing: revenue, orders, average order value, margin, discounts, category drops and best sellers that are out of stock. Use for "why did sales decline in Kandy".', $P,
    function (array $a) {
        [$f, $t] = period_args($a, 30);
        $c = branch_comparison($f, $t);
        $b = $c['branches'];
        if (!$b) throw new ToolError('No stores to compare.');
        usort($b, fn($x, $y) => ($x['revenue_change_pct'] ?? 0) <=> ($y['revenue_change_pct'] ?? 0));
        $worst = $b[0];
        $why = [];
        if ($worst['out_of_stock_sellers']) $why[] = 'now out of stock after selling previously: ' . implode(', ', array_column($worst['out_of_stock_sellers'], 'product'));
        if ($worst['biggest_category_drops']) $why[] = 'largest category falls: ' . implode(', ', array_map(fn($k, $v) => "$k (" . money($v) . ')', array_keys($worst['biggest_category_drops']), $worst['biggest_category_drops']));
        if ($worst['orders_change_pct'] !== null) $why[] = 'transactions ' . ($worst['orders_change_pct'] >= 0 ? '+' : '') . $worst['orders_change_pct'] . '%, average order ' . ($worst['aov_change_pct'] >= 0 ? '+' : '') . $worst['aov_change_pct'] . '%';
        $summary = list_names($b, 'branch', fn($x) => money($x['revenue']) . ' (' . ($x['revenue_change_pct'] === null ? 'no previous data' : ($x['revenue_change_pct'] >= 0 ? '+' : '') . $x['revenue_change_pct'] . '%') . '), margin ' . $x['margin_pct'] . '%')
            . "\n\n**Weakest trend: {$worst['branch']}.** Recorded facts: " . ($why ? implode('; ', $why) : 'no clear driver in the data') . '. These are likely contributors, not proof of cause.';
        return res($c, $summary, [b_chart('Revenue by store', array_column($b, 'branch'), array_column($b, 'revenue')),
            b_table('Store performance vs previous period', $b, ['branch' => 'Store', 'revenue' => ['Revenue', 'money'], 'revenue_change_pct' => ['Change', 'pct'], 'orders' => ['Orders', 'int'], 'avg_order_value' => ['Avg order', 'money'], 'margin_pct' => ['Margin', 'pct'], 'discounts' => ['Discounts', 'money']], "/reports/branches.php?from=$f&to=$t"),
            b_table($worst['branch'] . ': sellers now out of stock', $worst['out_of_stock_sellers'], ['product' => 'Product', 'previous_revenue' => ['Previous-period sales', 'money']])]);
    });

$r('branch_report', 'sales', 'reports.view', 'Multi-month report for every selling location: monthly revenue, gross profit, average order value and inventory turnover. Exportable table and chart.', ['months' => ['integer', 'Number of months, default 6']],
    function (array $a) {
        $m = max(1, min(24, a_int($a, 'months', 6)));
        $from = date('Y-m-01', strtotime('-' . ($m - 1) . ' months')); $to = date('Y-m-d');
        $summary = []; $monthly = [];
        foreach (accessible_branches() as $id => $b) {
            if ($b['type'] === 'online') continue;
            $t = sales_totals($from, $to, $id);
            $stock = (float) scalar('SELECT COALESCE(SUM(stock_qty * cost_price),0) FROM branch_stock WHERE branch_id = ?', [$id]);
            $cogs = $t['revenue'] - $t['gross_profit'];
            $summary[] = ['branch' => $b['name'], 'revenue' => $t['revenue'], 'gross_profit' => $t['gross_profit'], 'orders' => $t['orders'], 'avg_order_value' => $t['avg_order_value'], 'inventory_turnover' => $stock > 0 ? round($cogs / $stock * (12 / $m), 2) : null];
            foreach (sales_breakdown($from, $to, 'month', $id) as $x) $monthly[] = ['month' => $x['label'], 'branch' => $b['name'], 'revenue' => $x['revenue'], 'gross_profit' => $x['gross_profit'], 'orders' => $x['orders']];
        }
        usort($monthly, fn($x, $y) => [$x['month'], $x['branch']] <=> [$y['month'], $y['branch']]);
        $byMonth = []; foreach ($monthly as $x) $byMonth[$x['month']] = ($byMonth[$x['month']] ?? 0) + (float) $x['revenue'];
        usort($summary, fn($x, $y) => $y['revenue'] <=> $x['revenue']);
        return res(['from' => $from, 'to' => $to, 'branches' => $summary, 'monthly' => $monthly, 'note' => 'Turnover is annualised cost of goods sold divided by current stock at cost.'],
            "Report for the last $m months:\n\n" . list_names($summary, 'branch', fn($x) => money($x['revenue']) . ' revenue, ' . money($x['gross_profit']) . ' gross profit, turnover ' . ($x['inventory_turnover'] ?? 'n/a') . '×'),
            [b_chart('Monthly revenue (all stores)', array_keys($byMonth), array_values($byMonth)), b_table("Branch summary · last $m months", $summary, ['branch' => 'Branch', 'revenue' => ['Revenue', 'money'], 'gross_profit' => ['Gross profit', 'money'], 'orders' => ['Orders', 'int'], 'avg_order_value' => ['Avg order', 'money'], 'inventory_turnover' => 'Turnover ×']),
             b_table('Month by month', $monthly, ['month' => 'Month', 'branch' => 'Branch', 'revenue' => ['Revenue', 'money'], 'gross_profit' => ['Gross profit', 'money'], 'orders' => ['Orders', 'int']])]);
    });

// ---------------- Inventory agent ----------------
$r('stockout_risk', 'inventory', ['inventory.view', 'purchase.manage', 'reports.view'], 'Products selling well that are at risk of running out within N days, with stock, daily sales, incoming purchase orders, supplier lead time and recommended order quantity. Also use for "which products should we reorder".',
    $B + ['days' => ['integer', 'Horizon in days, default 7']],
    function (array $a) {
        $d = max(1, min(90, a_int($a, 'days', 7))); $br = scope_branch($a, 'branch', true);
        $rows = strip_cost(stockout_risk($d, $br));
        return res(['horizon_days' => $d, 'items' => $rows], $rows ? "**" . count($rows) . " product(s)** could run out within $d days" . ($br ? ' at ' . branch_row($br)['name'] : '') . ":\n\n" . list_names($rows, 'product', fn($x) => $x['available'] . ' available, ' . $x['daily_sales'] . '/day, about ' . $x['days_cover'] . ' days left, ' . ((int) $x['incoming'] ? $x['incoming'] . ' on order (due ' . fmt_date($x['eta']) . ')' : 'nothing on order') . ', suggested order ' . $x['recommended_qty']) : "No selling product is expected to run out within $d days.",
            [b_table("Stock-out risk · next $d days", $rows, ['product' => 'Product', 'available' => ['Available', 'int'], 'daily_sales' => 'Per day', 'days_cover' => 'Days left', 'incoming' => ['On order', 'int'], 'lead_days' => 'Lead (days)', 'recommended_qty' => ['Order qty', 'int'], 'supplier' => 'Supplier'], '/reports/insights.php?view=replenishment')]);
    });

$r('replenishment_plan', 'procurement', ['purchase.manage', 'requisitions.create', 'inventory.view'], 'Replenishment calculation for one product: stock, reservations, demand, lead time, safety stock, incoming orders, budget and a comparison of every supplier, with a recommended supplier and quantity. Call this before creating a requisition.',
    ['product!' => ['string', 'Product name or SKU']] + $B,
    function (array $a) {
        $v = find_variant(a_str($a, 'product')); $br = scope_branch($a, 'branch', true);
        $p = replenishment_plan((int) $v['variant_id'], $br);
        if (!$p) throw new ToolError('No stock data for that product.');
        $budget = can('finance.view') || can('purchase.manage') ? purchase_budget_status() : null;
        $cost = $p['recommended'] ? $p['quantity'] * (float) $p['recommended']['unit_price'] : 0;
        $data = ['product' => $v['product'], 'stock' => $p['item']['stock'], 'reserved' => $p['item']['reserved'], 'available' => $p['item']['available'], 'daily_sales' => $p['item']['daily_sales'], 'incoming' => $p['item']['incoming'], 'safety_stock' => $p['item']['safety_stock'],
            'days_of_cover' => $p['days_cover'], 'suppliers' => strip_cost($p['suppliers']), 'recommended_supplier' => $p['recommended']['supplier'] ?? null, 'recommended_quantity' => $p['quantity'], 'estimated_cost' => $cost, 'budget' => $budget, 'explanation' => $p['explanation']];
        $summary = "**{$v['product']}**: " . $p['explanation'] . "\n\n" . ($p['quantity'] ? "Recommended: order **{$p['quantity']} units** from **{$data['recommended_supplier']}** (about " . money($cost) . ')' . ($budget ? '. Purchasing budget left this month: ' . money($budget['remaining']) . ($cost > $budget['remaining'] ? ' — **over budget**' : '') : '') . '.' : 'No order is needed right now.');
        return res($data, $summary, [b_stats(['Available' => number_format((int) $p['item']['available']), 'Sold per day' => $p['item']['daily_sales'], 'Days of cover' => $p['days_cover'] ?? '—', 'Order qty' => number_format($p['quantity'])]),
            b_table('Supplier comparison', $p['suppliers'], ['supplier' => 'Supplier', 'unit_price' => ['Unit price', 'money'], 'lead_days' => 'Lead time (days)', 'min_order_qty' => ['Min qty', 'int']])]);
    });

$r('stock_levels', 'inventory', ['inventory.view', 'products.view'], 'Stock list: search a product, or filter low (at/below reorder level), out of stock, or more than 90 days of stock (excess). Shows physical, reserved and available.',
    $B + ['search' => ['string', 'Product text'], 'filter' => ['enum:all|low|out|excess', 'Filter']],
    function (array $a) {
        $br = scope_branch($a, 'branch', true); $f = a_str($a, 'filter', 'all'); $s = strtolower(a_str($a, 'search'));
        $ids = $s !== '' ? array_column(search_variants($s, 40), 'variant_id') : null;
        $rows = array_filter(stock_position($br, 90), function ($x) use ($f, $ids) {
            if ($ids !== null && !in_array($x['variant_id'], $ids)) return false;
            $cover = (float) $x['daily_sales'] > 0 ? $x['stock'] / $x['daily_sales'] : ($x['stock'] > 0 ? 999 : 0);
            return match ($f) { 'low' => $x['available'] <= $x['reorder_level'], 'out' => $x['available'] <= 0, 'excess' => $x['stock'] > 0 && $cover > 90, default => true };
        });
        foreach ($rows as &$x) $x['days_cover'] = (float) $x['daily_sales'] > 0 ? (int) min(999, round($x['available'] / $x['daily_sales'])) : null;
        unset($x);
        usort($rows, fn($x, $y) => $f === 'excess' ? $y['stock'] * $y['cost_price'] <=> $x['stock'] * $x['cost_price'] : $x['available'] <=> $y['available']);
        $n = count($rows); $rows = strip_cost(array_slice($rows, 0, 40));
        return res(['count' => $n, 'location' => $br ? branch_row($br)['name'] : 'All locations', 'items' => $rows], $n ? "**$n item(s)** match" . ($br ? ' at ' . branch_row($br)['name'] : ' across the business') . ":\n\n" . list_names($rows, 'product', fn($x) => $x['available'] . ' available (' . $x['stock'] . ' physical, ' . $x['reserved'] . ' reserved), reorder at ' . $x['reorder_level']) : 'No items match.',
            [b_table('Stock' . ($br ? ' · ' . branch_row($br)['name'] : ''), $rows, ['product' => 'Product', 'stock' => ['Physical', 'int'], 'reserved' => ['Reserved', 'int'], 'available' => ['Available', 'int'], 'reorder_level' => ['Reorder at', 'int'], 'days_cover' => 'Days of stock', 'incoming' => ['On order', 'int']], '/inventory/products.php')]);
    });

$r('stock_by_location', 'inventory', ['inventory.view', 'products.view'], 'Stock of one product at every location (physical, reserved, available, damaged).', ['product!' => ['string', 'Product name or SKU']],
    function (array $a) {
        $v = find_variant(a_str($a, 'product'));
        $rows = [];
        foreach (variant_branch_rows((int) $v['variant_id']) as $x) { $res = reserved_qty((int) $v['variant_id'], (int) $x['branch_id']); $rows[] = ['location' => $x['name'], 'physical' => (int) $x['stock_qty'], 'reserved' => $res, 'available' => (int) $x['stock_qty'] - $res, 'damaged' => (int) $x['damaged_qty'], 'price' => (float) $x['price']]; }
        $tot = array_sum(array_column($rows, 'available'));
        return res(['product' => $v['product'], 'sku' => $v['sku'], 'locations' => $rows, 'total_available' => $tot], "**{$v['product']}** — $tot available in total:\n\n" . list_names($rows, 'location', fn($x) => $x['available'] . ' available (' . $x['physical'] . ' physical, ' . $x['reserved'] . ' reserved)', 8),
            [b_table($v['product'] . ' by location', $rows, ['location' => 'Location', 'physical' => ['Physical', 'int'], 'reserved' => ['Reserved', 'int'], 'available' => ['Available', 'int'], 'damaged' => ['Damaged', 'int'], 'price' => ['Price', 'money']])]);
    });

$r('transfer_opportunities', 'inventory', ['inventory.view', 'transfers.view'], 'Products short or out of stock in one store but available elsewhere, with suggested transfer quantities.', ['to_branch' => ['string', 'Store that is short'], 'search' => ['string', 'Product text']],
    function (array $a) {
        $rows = transfer_opportunities(find_branch(a_str($a, 'to_branch')), 25, a_str($a, 'search') ?: null);
        return res($rows, $rows ? "Suggested transfers:\n\n" . list_names($rows, 'product', fn($x) => $x['short_at'] . ' has ' . $x['short_qty'] . ', ' . $x['surplus_at'] . ' has ' . $x['surplus_qty'] . ' → move ' . $x['suggested_qty']) : 'No transfer opportunities right now.',
            [b_table('Transfer suggestions', $rows, ['product' => 'Product', 'short_at' => 'Short at', 'short_qty' => ['Has', 'int'], 'surplus_at' => 'Available at', 'surplus_qty' => ['Has', 'int'], 'suggested_qty' => ['Move', 'int']], '/reports/insights.php?view=transfers')]);
    });

$r('slow_movers', 'inventory', ['inventory.view', 'reports.view', 'promotions.manage'], 'Products not sold in the last N days, or holding more than a number of days of stock (e.g. more than 90 days).', $B + ['days' => ['integer', 'No-sales window, default 30'], 'cover_days' => ['integer', 'If set, items with more than this many days of stock']],
    function (array $a) {
        $d = max(7, min(365, a_int($a, 'days', 30))); $cv = a_int($a, 'cover_days'); $br = scope_branch($a, 'branch', true);
        $rows = strip_cost(slow_movers($cv ? max($d, 60) : $d, $br, $cv));
        $label = $cv ? "more than $cv days of stock" : "no sales in $d days";
        return res(['criterion' => $label, 'items' => $rows], $rows ? "Items with $label:\n\n" . list_names($rows, 'product', fn($x) => $x['stock'] . ' units' . (isset($x['stock_value']) ? ', ' . money($x['stock_value']) . ' at cost' : '')) : "No items with $label.",
            [b_table(ucfirst($label), $rows, ['product' => 'Product', 'stock' => ['Units', 'int'], 'sold' => ['Sold', 'int'], 'days_cover' => 'Days of stock', 'stock_value' => ['Value at cost', 'money']], '/reports/insights.php?view=slow')]);
    });

// ---------------- Catalogue / store floor ----------------
$r('product_info', 'operations', ['products.view', 'pos.access'], 'Price, stock, description, warranty and the return policy for a product.', ['product!' => ['string', 'Product name, SKU or barcode']],
    function (array $a) {
        $m = search_variants(a_str($a, 'product'), 6);
        if (!$m) throw new ToolError('No product matches that.');
        $policy = ['return_window_days' => (int) setting('return_window_days', '30'), 'return_policy' => setting('return_policy')];
        $out = [];
        $br = current_branch_id() ?? (int) current_user()['branch_id'];
        foreach ($m as $v) {
            $p = rows('SELECT p.description, p.brand, p.warranty_months, p.warranty_terms, c.name AS category FROM products p LEFT JOIN categories c ON c.id = p.category_id WHERE p.id = ?', [$v['product_id']])[0];
            $out[] = ['product' => $v['product'], 'sku' => $v['sku'], 'price' => (float) effective_price((int) $v['variant_id'], (float) $v['price'], $br), 'available_here' => available_qty((int) $v['variant_id'], $br), 'warranty' => (int) $p['warranty_months'] ? $p['warranty_months'] . ' months' : 'No warranty recorded', 'warranty_terms' => $p['warranty_terms'], 'category' => $p['category'], 'brand' => $p['brand'], 'description' => $p['description']];
        }
        return res(['products' => $out, 'policy' => $policy], list_names($out, 'product', fn($x) => money($x['price']) . ', ' . $x['available_here'] . ' available here, warranty: ' . $x['warranty'] . ($x['warranty_terms'] ? ' (' . $x['warranty_terms'] . ')' : '')) . "\n\n**Return policy:** " . $policy['return_policy'],
            [b_table('Products', $out, ['product' => 'Product', 'price' => ['Price', 'money'], 'available_here' => ['Here', 'int'], 'warranty' => 'Warranty'])]);
    });

$r('catalog_quality', 'operations', 'products.view', 'Products with missing images, descriptions, category or supplier, and unpublished drafts.', [],
    function () {
        $rows = catalog_quality();
        $c = ['image' => count(array_filter($rows, fn($x) => $x['missing_image'])), 'description' => count(array_filter($rows, fn($x) => $x['missing_description']))];
        return res(['count' => count($rows), 'missing_image' => $c['image'], 'missing_description' => $c['description'], 'products' => array_slice($rows, 0, 60)], '**' . count($rows) . " product(s)** have incomplete records: {$c['image']} without an image, {$c['description']} without a description.",
            [b_table('Incomplete product records', $rows, ['name' => 'Product', 'category' => 'Category', 'missing_image' => 'No image', 'missing_description' => 'No description', 'missing_supplier' => 'No supplier', 'status' => 'Status'], '/reports/insights.php?view=catalog')]);
    });

// ---------------- Procurement agent ----------------
$r('supplier_overview', 'procurement', 'suppliers.view', 'Supplier details: contacts, terms, lead time, balance owed, products supplied with purchase prices. Give a supplier name, or a product to compare supplier prices. Omit both to list suppliers.', ['supplier' => ['string', 'Supplier name'], 'product' => ['string', 'Product to compare prices for']],
    function (array $a) {
        if (a_str($a, 'product') !== '') {
            $v = find_variant(a_str($a, 'product'));
            $rows = rows('SELECT s.name AS supplier, sp.unit_price, COALESCE(sp.lead_time_days, s.lead_time_days) AS lead_days, sp.min_order_qty, s.payment_terms_days, IF(sp.is_preferred, "yes", "") AS preferred FROM supplier_products sp JOIN suppliers s ON s.id = sp.supplier_id WHERE sp.variant_id = ? ORDER BY sp.unit_price', [$v['variant_id']]);
            return res(['product' => $v['product'], 'suppliers' => $rows], $rows ? "Suppliers for **{$v['product']}**:\n\n" . list_names($rows, 'supplier', fn($x) => money($x['unit_price']) . ', ' . $x['lead_days'] . ' days lead') : 'No supplier is linked to that product.',
                [b_table('Supplier prices · ' . $v['product'], $rows, ['supplier' => 'Supplier', 'unit_price' => ['Price', 'money'], 'lead_days' => 'Lead (days)', 'min_order_qty' => ['Min qty', 'int'], 'payment_terms_days' => 'Credit days', 'preferred' => 'Preferred'])]);
        }
        $name = a_str($a, 'supplier');
        if ($name !== '') {
            $s = find_one('suppliers', 'name', $name, 'supplier');
            $prods = rows('SELECT ' . VNAME . ' AS product, sp.unit_price FROM supplier_products sp JOIN product_variants v ON v.id = sp.variant_id JOIN products p ON p.id = v.product_id WHERE sp.supplier_id = ? LIMIT 60', [$s['id']]);
            $contacts = rows('SELECT name, role, phone, email FROM supplier_contacts WHERE supplier_id = ?', [$s['id']]);
            $info = array_intersect_key($s, array_flip(['name', 'contact_person', 'phone', 'email', 'address', 'business_reg_no', 'tax_id', 'payment_terms_days', 'credit_limit', 'lead_time_days', 'balance']));
            return res(['supplier' => $info, 'contacts' => $contacts, 'products' => $prods], "**{$s['name']}** — " . ($s['contact_person'] ?: 'no contact') . ', ' . ($s['phone'] ?: '') . ', terms ' . $s['payment_terms_days'] . ' days, lead time ' . $s['lead_time_days'] . ' days, we owe ' . money($s['balance']) . '.',
                [b_table($s['name'] . ': products and prices', $prods, ['product' => 'Product', 'unit_price' => ['Price', 'money']], '/purchase/supplier_view.php?id=' . $s['id'])]);
        }
        $rows = rows('SELECT s.name AS supplier, s.contact_person, s.phone, s.lead_time_days, s.payment_terms_days, s.balance, (SELECT COUNT(*) FROM supplier_products WHERE supplier_id = s.id) AS products FROM suppliers s WHERE s.is_active = 1 ORDER BY s.name');
        return res($rows, list_names($rows, 'supplier', fn($x) => $x['products'] . ' products, lead ' . $x['lead_time_days'] . ' days, owed ' . money($x['balance']), 10), [b_table('Suppliers', $rows, ['supplier' => 'Supplier', 'contact_person' => 'Contact', 'phone' => 'Phone', 'products' => ['Products', 'int'], 'lead_time_days' => 'Lead (days)', 'balance' => ['Owed', 'money']], '/purchase/suppliers.php')]);
    });

$r('supplier_price_changes', 'procurement', 'suppliers.view', 'Which suppliers changed purchase prices over the last N months, and by how much.', ['months' => ['integer', 'Default 3']],
    function (array $a) {
        $m = max(1, min(36, a_int($a, 'months', 3))); $rows = price_changes($m);
        return res($rows, $rows ? "Price changes in the last $m months:\n\n" . list_names($rows, 'supplier', fn($x) => $x['product'] . ' ' . money($x['old_price']) . ' → ' . money($x['new_price']) . ' (' . ($x['change_pct'] > 0 ? '+' : '') . $x['change_pct'] . '%)', 10) : "No supplier price changes in the last $m months.",
            [b_table("Supplier price changes · $m months", $rows, ['supplier' => 'Supplier', 'product' => 'Product', 'old_price' => ['Was', 'money'], 'new_price' => ['Now', 'money'], 'change_pct' => ['Change', 'pct'], 'changed_on' => ['Since', 'date']], '/reports/insights.php?view=suppliers')]);
    });

$r('supplier_performance', 'procurement', 'suppliers.view', 'Supplier delivery performance: on-time rate, fill rate, rejected goods, lead time and score, optionally for a product category.', ['category' => ['string', 'Category such as Electronics'], 'months' => ['integer', 'Default 12']],
    function (array $a) {
        $rows = supplier_performance(a_str($a, 'category') ?: null, max(1, a_int($a, 'months', 12)));
        return res($rows, $rows ? "Delivery performance" . (a_str($a, 'category') ? ' for ' . a_str($a, 'category') : '') . ":\n\n" . list_names($rows, 'supplier', fn($x) => 'on time ' . ($x['on_time_pct'] ?? 'n/a') . '%, fill rate ' . ($x['fill_rate_pct'] ?? 'n/a') . '%, ' . $x['units_rejected'] . ' rejected, score ' . ($x['score'] ?? 'n/a')) : 'No purchase history to measure.',
            [b_table('Supplier performance', $rows, ['supplier' => 'Supplier', 'orders' => ['Orders', 'int'], 'on_time_pct' => ['On time', 'pct'], 'fill_rate_pct' => ['Fill rate', 'pct'], 'units_rejected' => ['Rejected', 'int'], 'avg_lead_days' => 'Lead (days)', 'score' => 'Score'], '/reports/insights.php?view=suppliers')]);
    });

$r('purchasing_status', 'procurement', ['purchase.manage', 'purchase.receive', 'requisitions.create'], 'Purchase orders (overdue, open) and requisitions waiting for approval.', ['filter' => ['enum:overdue|open|requisitions', 'Which list']],
    function (array $a) {
        $f = a_str($a, 'filter', 'overdue'); $br = scope_branch($a);
        if ($f === 'requisitions') {
            $rows = rows("SELECT r.pr_number, b.name AS branch, s.name AS supplier, r.total_amount, r.source, r.reason, r.created_at FROM purchase_requisitions r JOIN branches b ON b.id = r.branch_id LEFT JOIN suppliers s ON s.id = r.supplier_id WHERE r.status = 'pending'" . bsql($br, 'r.branch_id') . ' ORDER BY r.id DESC');
            return res($rows, $rows ? count($rows) . " requisition(s) waiting for approval:\n\n" . list_names($rows, 'pr_number', fn($x) => $x['supplier'] . ', ' . money($x['total_amount']) . ', ' . $x['branch']) : 'No requisitions are waiting.', [b_table('Requisitions awaiting approval', $rows, ['pr_number' => 'Requisition', 'branch' => 'For', 'supplier' => 'Supplier', 'total_amount' => ['Value', 'money'], 'source' => 'Source'], '/purchase/requisitions.php')]);
        }
        $rows = $f === 'open' ? rows("SELECT po.po_number, s.name AS supplier, b.name AS branch, po.expected_date, po.status, po.total_amount FROM purchase_orders po JOIN suppliers s ON s.id = po.supplier_id JOIN branches b ON b.id = po.branch_id WHERE po.status IN ('ordered','partially_received')" . bsql($br, 'po.branch_id') . ' ORDER BY po.expected_date') : overdue_purchase_orders($br);
        return res($rows, $rows ? count($rows) . " $f purchase order(s):\n\n" . list_names($rows, 'po_number', fn($x) => $x['supplier'] . ', expected ' . fmt_date($x['expected_date']) . (isset($x['days_late']) ? ' (' . $x['days_late'] . ' days late)' : '') . ', ' . money($x['total_amount'])) : "No $f purchase orders.",
            [b_table(ucfirst($f) . ' purchase orders', $rows, ['po_number' => 'PO', 'supplier' => 'Supplier', 'branch' => 'Deliver to', 'expected_date' => ['Expected', 'date'], 'days_late' => ['Days late', 'int'], 'total_amount' => ['Value', 'money']], '/purchase/orders.php')]);
    });

// ---------------- Pricing agent ----------------
$r('promotion_candidates', 'pricing', ['promotions.manage', 'promotions.view', 'reports.view'], 'Overstocked or slow products that can be promoted without selling below the minimum margin, with the maximum and suggested discount.', $B + ['min_margin_pct' => ['number', 'Minimum gross margin to keep; company default if omitted']],
    function (array $a) {
        $floor = (float) setting('min_margin_pct', '15'); $m = max($floor, a_num($a, 'min_margin_pct', $floor));
        $rows = strip_cost(promotion_candidates($m, scope_branch($a, 'branch', true)));
        return res(['minimum_margin_pct' => $m, 'candidates' => $rows], $rows ? "Candidates that keep at least {$m}% margin:\n\n" . list_names($rows, 'product', fn($x) => $x['stock'] . ' units, ' . $x['days_cover'] . ' days of cover, suggest ' . $x['suggested_discount_pct'] . '% off' . (isset($x['max_discount_pct']) ? ' (max ' . $x['max_discount_pct'] . '%)' : '')) : 'No suitable promotion candidates.',
            [b_table('Promotion candidates', $rows, ['product' => 'Product', 'stock' => ['Stock', 'int'], 'days_cover' => 'Days of cover', 'sales_trend_pct' => ['Trend', 'pct'], 'price' => ['Price', 'money'], 'margin_pct' => ['Margin', 'pct'], 'suggested_discount_pct' => ['Suggest off', 'pct'], 'margin_after_pct' => ['Margin after', 'pct']], '/promotions/index.php')]);
    });

$r('promotion_performance', 'pricing', ['promotions.view', 'reports.view'], 'Promotions with their status and the sales, discount cost and gross profit they produced.', [],
    function () {
        $rows = strip_cost(promotion_performance());
        return res($rows, $rows ? list_names($rows, 'name', fn($x) => $x['status'] . ', ' . money($x['revenue']) . ' sales, ' . money($x['discount_given']) . ' discount given') : 'No promotions yet.', [b_table('Promotions', $rows, ['name' => 'Promotion', 'status' => 'Status', 'units' => ['Units', 'int'], 'revenue' => ['Revenue', 'money'], 'discount_given' => ['Discount', 'money'], 'gross_profit' => ['Gross profit', 'money']], '/promotions/index.php')]);
    });

// ---------------- Customer agent ----------------
$r('find_customer', 'customer', 'customers.view', 'Find a customer and show profile, loyalty points, credit and purchase history.', ['query!' => ['string', 'Name or phone']],
    function (array $a) {
        $q = a_str($a, 'query');
        $m = rows('SELECT * FROM customers WHERE name LIKE ? OR phone LIKE ? OR email LIKE ? LIMIT 6', ["%$q%", "%$q%", "%$q%"]);
        if (!$m) throw new ToolError("No customer matches \"$q\".");
        if (count($m) > 1) return res(['matches' => array_map(fn($c) => ['name' => $c['name'], 'phone' => $c['phone']], $m)], "Several customers match:\n\n" . list_names($m, 'name', fn($c) => (string) $c['phone']));
        $c = $m[0];
        $hist = rows('SELECT s.invoice_number, s.sale_date, s.total_amount, s.status, s.channel, b.name AS branch, GROUP_CONCAT(p.name SEPARATOR ", ") AS items FROM sales s JOIN branches b ON b.id = s.branch_id JOIN sale_items si ON si.sale_id = s.id JOIN product_variants v ON v.id = si.variant_id JOIN products p ON p.id = v.product_id WHERE s.customer_id = ? AND s.status <> "held" GROUP BY s.id ORDER BY s.sale_date DESC LIMIT 15', [$c['id']]);
        $info = array_intersect_key($c, array_flip(['name', 'phone', 'email', 'address', 'customer_group', 'loyalty_member', 'loyalty_points', 'credit_balance', 'marketing_consent', 'preferred_channel', 'preferences']));
        $info['lifetime_value'] = (float) scalar('SELECT COALESCE(SUM(total_amount),0) FROM sales WHERE customer_id = ? AND status IN ' . SALE_COUNTED, [$c['id']]);
        $info['open_tickets'] = rows("SELECT ticket_number, subject, status FROM support_tickets WHERE customer_id = ? AND status <> 'closed'", [$c['id']]);
        return res(['customer' => $info, 'history' => $hist], "**{$c['name']}** ({$c['phone']}) — lifetime " . money($info['lifetime_value']) . ', ' . $c['loyalty_points'] . ' points, owes ' . money($c['credit_balance']) . ".\n\n" . ($hist ? list_names($hist, 'invoice_number', fn($x) => fmt_date($x['sale_date']) . ' ' . money($x['total_amount']) . ' — ' . $x['items']) : 'No purchases yet.'),
            [b_stats(['Lifetime value' => money($info['lifetime_value']), 'Loyalty points' => number_format((int) $c['loyalty_points']), 'Owes' => money($c['credit_balance'])]), b_table('Purchase history', $hist, ['invoice_number' => 'Invoice', 'sale_date' => ['Date', 'date'], 'branch' => 'Branch', 'items' => 'Items', 'total_amount' => ['Total', 'money']], '/customers/view.php?id=' . $c['id'])]);
    });

$r('customer_segment', 'customer', ['customers.view', 'marketing.manage'], 'Customer segments: frequent, high_value, inactive (previously frequent, nothing in 90 days), discount_sensitive, loyalty, category (bought a category/product), cross_sell (bought A but not B, param "A|B").', ['segment!' => ['enum:frequent|high_value|inactive|discount_sensitive|loyalty|category|cross_sell|all', 'Segment'], 'param' => ['string', 'Category/product for category; "Televisions|Audio" for cross_sell; days for inactive']],
    function (array $a) {
        $s = a_str($a, 'segment', 'frequent'); $p = a_str($a, 'param') ?: null;
        $rows = customer_segment($s, $p, 2000);
        $consent = count(array_filter($rows, fn($x) => $x['marketing_consent']));
        $label = (SEGMENTS[$s] ?? $s) . ($p ? " ($p)" : '');
        return res(['segment' => $label, 'count' => count($rows), 'with_marketing_consent' => $consent, 'sample' => array_slice($rows, 0, 25)], '**' . count($rows) . " customer(s)** — $label. $consent have agreed to marketing.\n\n" . list_names($rows, 'name', fn($x) => money($x['spent']) . ' over ' . $x['purchases'] . ' purchases, last ' . fmt_date($x['last_purchase'])),
            [b_table($label, $rows, ['name' => 'Customer', 'phone' => 'Phone', 'purchases' => ['Purchases', 'int'], 'spent' => ['Spent', 'money'], 'last_purchase' => ['Last purchase', 'date']], '/customers/segments.php?segment=' . urlencode($s) . '&param=' . urlencode((string) $p))]);
    });

// ---------------- Order agent ----------------
$r('order_list', 'order', 'orders.view', 'Customer orders by status; due="today"|"tomorrow"|"overdue" to filter by delivery date. Use for orders awaiting picking.', $B + ['status' => ['enum:open|confirmed|picking|packed|dispatched|ready_for_pickup|backordered|delivered|collected|cancelled', 'Status; open = not finished'], 'due' => ['enum:today|tomorrow|overdue|any', 'Due date filter'], 'order_number' => ['string', 'A specific order']],
    function (array $a) {
        $br = scope_branch($a); $where = '1=1' . bsql($br, 'o.branch_id'); $params = [];
        $st = a_str($a, 'status', 'open'); $num = a_str($a, 'order_number');
        if ($num !== '') { $where .= ' AND o.order_number LIKE ?'; $params[] = "%$num%"; }
        elseif ($st === 'open') $where .= " AND o.status NOT IN ('delivered','collected','cancelled')";
        else { $where .= ' AND o.status = ?'; $params[] = $st; }
        $due = a_str($a, 'due');
        if ($due === 'today') $where .= ' AND o.due_date = CURDATE()'; elseif ($due === 'tomorrow') $where .= ' AND o.due_date <= CURDATE() + INTERVAL 1 DAY'; elseif ($due === 'overdue') $where .= " AND o.due_date < CURDATE() AND o.status NOT IN ('delivered','collected','cancelled')";
        $rows = rows("SELECT o.order_number, o.channel, o.contact_name AS customer, o.status, o.fulfilment_type, b.name AS fulfil_from, pb.name AS pickup_at, o.due_date, o.total_amount, o.payment_status,
            (SELECT GROUP_CONCAT(CONCAT(i.quantity, ' x ', p.name) SEPARATOR ', ') FROM order_items i JOIN product_variants v ON v.id = i.variant_id JOIN products p ON p.id = v.product_id WHERE i.order_id = o.id) AS items
            FROM orders o JOIN branches b ON b.id = o.branch_id LEFT JOIN branches pb ON pb.id = o.pickup_branch_id WHERE $where ORDER BY o.due_date, o.id LIMIT 80", $params);
        return res($rows, $rows ? count($rows) . " order(s):\n\n" . list_names($rows, 'order_number', fn($x) => order_status_label($x['status']) . ', ' . $x['customer'] . ', due ' . fmt_date($x['due_date']) . ' — ' . $x['items'], 8) : 'No matching orders.',
            [b_table('Orders', $rows, ['order_number' => 'Order', 'customer' => 'Customer', 'status' => 'Status', 'items' => 'Items', 'fulfil_from' => 'From', 'due_date' => ['Due', 'date'], 'total_amount' => ['Total', 'money']], '/orders/index.php')]);
    });

$r('fulfilment_options', 'order', ['orders.view', 'inventory.view'], 'Find the best way to fulfil an order or product that is not available at the preferred store: other locations, transfers, home delivery, incoming supplier deliveries.', ['order_number' => ['string', 'Order number'], 'product' => ['string', 'Product (when no order)'], 'branch' => ['string', 'Preferred store'], 'quantity' => ['integer', 'Default 1']],
    function (array $a) {
        $num = a_str($a, 'order_number'); $lines = []; $pref = null;
        if ($num !== '') {
            $o = find_one('orders', 'order_number', $num, 'order'); $pref = (int) ($o['pickup_branch_id'] ?: $o['branch_id']);
            foreach (rows('SELECT variant_id, quantity FROM order_items WHERE order_id = ?', [$o['id']]) as $i) $lines[] = [(int) $i['variant_id'], (int) $i['quantity']];
        } else { $v = find_variant(a_str($a, 'product')); $lines[] = [(int) $v['variant_id'], max(1, a_int($a, 'quantity', 1))]; }
        $pref = find_branch(a_str($a, 'branch')) ?? $pref ?? current_branch_id() ?? (int) current_user()['branch_id'];
        $out = []; $text = [];
        foreach ($lines as [$vid, $q]) {
            $opts = fulfilment_options($vid, $q, $pref);
            $name = variant_name($vid);
            foreach ($opts as $o2) $out[] = ['product' => $name, 'option' => $o2['label'], 'eta_days' => $o2['eta_days'], 'available' => $o2['available'], 'method' => $o2['type'], 'source' => branch_row($o2['branch_id'])['name']];
            $here = available_qty($vid, $pref);
            $text[] = "**$name** at " . branch_row($pref)['name'] . ": $here available. " . ($opts ? 'Fastest option: ' . $opts[0]['label'] . ' (' . ($opts[0]['eta_days'] ? 'about ' . $opts[0]['eta_days'] . ' day(s)' : 'today') . ').' : 'No stock anywhere and nothing on order.');
        }
        return res(['preferred_branch' => branch_row($pref)['name'], 'options' => $out], implode("\n", $text), [b_table('Fulfilment options', $out, ['product' => 'Product', 'option' => 'Option', 'eta_days' => 'Days', 'available' => ['Available', 'int']])]);
    });

// ---------------- Returns / service ----------------
$r('return_eligibility', 'customer', ['returns.create', 'returns.approve', 'support.view'], 'Check whether items on a sale can be returned: purchase date, return window, warranty, already-returned quantities and the next steps.', ['invoice_number' => ['string', 'Invoice number'], 'customer' => ['string', 'Customer name or phone'], 'product' => ['string', 'Product text']],
    function (array $a) {
        $inv = a_str($a, 'invoice_number'); $params = []; $where = "s.status IN ('completed','partially_refunded','refunded')";
        if ($inv !== '') { $where .= ' AND s.invoice_number LIKE ?'; $params[] = "%$inv%"; }
        else {
            $c = a_str($a, 'customer'); $p = a_str($a, 'product');
            if ($c === '' && $p === '') throw new ToolError('Give the invoice number, or the customer and product.');
            if ($c !== '') { $where .= ' AND (cu.name LIKE ? OR cu.phone LIKE ?)'; array_push($params, "%$c%", "%$c%"); }
            if ($p !== '') { $where .= ' AND p.name LIKE ?'; $params[] = '%' . preg_replace('/s$/', '', $p) . '%'; }
        }
        $rows = rows("SELECT s.invoice_number, s.sale_date, cu.name AS customer, p.name AS product, si.quantity, si.returned_qty, si.line_total, p.warranty_months, p.warranty_terms FROM sales s JOIN sale_items si ON si.sale_id = s.id JOIN product_variants v ON v.id = si.variant_id JOIN products p ON p.id = v.product_id LEFT JOIN customers cu ON cu.id = s.customer_id WHERE $where ORDER BY s.sale_date DESC LIMIT 12", $params);
        if (!$rows) throw new ToolError('I could not find a matching sale.');
        $win = (int) setting('return_window_days', '30');
        foreach ($rows as &$x) {
            $age = (int) floor((time() - strtotime($x['sale_date'])) / 86400);
            $until = (int) $x['warranty_months'] ? date('Y-m-d', strtotime($x['sale_date'] . ' +' . (int) $x['warranty_months'] . ' months')) : null;
            $left = (int) $x['quantity'] - (int) $x['returned_qty'];
            $x['days_since_purchase'] = $age; $x['warranty_until'] = $until;
            $x['verdict'] = $left <= 0 ? 'Already returned' : ($age <= $win ? 'Within return window' : ($until && $until >= date('Y-m-d') ? 'Return window closed: warranty repair/claim' : 'Outside return window and warranty'));
        }
        unset($x);
        return res(['return_window_days' => $win, 'policy' => setting('return_policy'), 'lines' => $rows, 'steps' => 'Create the return, record the reason and condition, inspect the product, then a manager approves the refund or exchange.'],
            list_names($rows, 'product', fn($x) => $x['invoice_number'] . ', bought ' . fmt_date($x['sale_date']) . ' (' . $x['days_since_purchase'] . ' days ago): **' . $x['verdict'] . '**' . ($x['warranty_until'] ? ', warranty until ' . fmt_date($x['warranty_until']) : '')) . "\n\n**Policy:** " . setting('return_policy') . "\n\nNext: record the return with its reason and condition; a manager approves any refund.",
            [b_table('Return eligibility', $rows, ['invoice_number' => 'Invoice', 'product' => 'Product', 'sale_date' => ['Bought', 'date'], 'warranty_until' => ['Warranty until', 'date'], 'verdict' => 'Verdict'], '/pos/return_form.php?invoice=' . urlencode($rows[0]['invoice_number']))]);
    });

// ---------------- Finance agent ----------------
$r('finance_summary', 'finance', 'finance.view', 'Profit and loss for a period (accounting figures): revenue, COGS, gross profit, expenses, net profit, cash and bank, receivables and payables.', $P + $B,
    function (array $a) {
        [$f, $t] = period_args($a, 30); $br = scope_branch($a);
        $d = with_branch($br, function () use ($f, $t) { $p = fin_pnl($f, $t); return ['net_sales_ex_tax' => $p['sales']['net_ex_tax'], 'gross_profit' => $p['gross_profit'], 'gross_margin_pct' => round($p['gross_margin'], 1), 'expenses' => $p['expenses'], 'net_profit' => $p['net_profit'], 'discounts' => $p['discounts'], 'returns' => $p['returns']['total'], 'cash' => cashbook_balance('cash'), 'bank' => cashbook_balance('bank'), 'customers_owe' => receivables_total(), 'we_owe_suppliers' => payables_total()]; });
        $labels = ['net_sales_ex_tax' => 'Net sales', 'gross_profit' => 'Gross profit', 'expenses' => 'Expenses', 'net_profit' => 'Net profit', 'cash' => 'Cash', 'bank' => 'Bank', 'customers_owe' => 'Receivable', 'we_owe_suppliers' => 'Payable'];
        $stats = []; foreach ($labels as $k => $l) $stats[$l] = money($d[$k]);
        return res(['period' => [$f, $t]] + $d, 'Profit and loss ' . fmt_date($f) . ' – ' . fmt_date($t) . ': net sales ' . money($d['net_sales_ex_tax']) . ', gross profit **' . money($d['gross_profit']) . '** (' . $d['gross_margin_pct'] . '%), expenses ' . money($d['expenses']) . ', net profit **' . money($d['net_profit']) . '**.', [b_stats($stats)]);
    });

$r('gross_profit_analysis', 'finance', ['finance.view', 'reports.view'], 'Why gross profit changed versus the previous period: category mix, discounts, returns, margin.', $P + $B,
    function (array $a) {
        [$f, $t] = period_args($a, 30); $d = gross_profit_explain($f, $t, scope_branch($a));
        $c = $d['current']; $p = $d['previous'];
        $top = array_slice($d['by_category'], 0, 4);
        return res($d, 'Gross profit ' . ($d['gross_profit_change'] >= 0 ? 'rose' : 'fell') . ' by **' . money(abs($d['gross_profit_change'])) . '** to ' . money($c['gross_profit']) . ".\n\n- Revenue: " . money($p['revenue']) . ' → ' . money($c['revenue']) . "\n- Margin: {$p['margin_pct']}% → {$c['margin_pct']}%\n- Discounts: " . money($p['discounts']) . ' → ' . money($c['discounts']) . "\n- Returns: " . money($d['returns_previous']) . ' → ' . money($d['returns_current']) . "\n\nBiggest category movements: " . implode(', ', array_map(fn($x) => $x['category'] . ' ' . ($x['change'] >= 0 ? '+' : '') . money($x['change']), $top)) . "\n\n" . $d['note'],
            [b_table('Gross profit by category', $d['by_category'], ['category' => 'Category', 'previous_gross_profit' => ['Previous', 'money'], 'gross_profit' => ['Current', 'money'], 'change' => ['Change', 'money']])]);
    });

$r('supplier_payables', 'finance', ['finance.view', 'suppliers.view'], 'Supplier invoices due within N days (including overdue) and outstanding amounts.', ['days' => ['integer', 'Default 7']],
    function (array $a) {
        $d = max(0, min(365, a_int($a, 'days', 7))); $rows = invoices_due($d, scope_branch([]));
        $tot = array_sum(array_column($rows, 'outstanding'));
        return res(['days' => $d, 'total_outstanding' => $tot, 'invoices' => $rows], $rows ? count($rows) . ' invoice(s) due within ' . $d . ' days, **' . money($tot) . "** outstanding:\n\n" . list_names($rows, 'supplier', fn($x) => $x['invoice_number'] . ' ' . money($x['outstanding']) . ' due ' . fmt_date($x['due_date']) . ($x['days_left'] < 0 ? ' (overdue)' : '') . ($x['status'] === 'disputed' ? ' — disputed' : ''), 10) : "Nothing due within $d days.",
            [b_table("Supplier invoices due within $d days", $rows, ['supplier' => 'Supplier', 'invoice_number' => 'Invoice', 'due_date' => ['Due', 'date'], 'days_left' => ['Days', 'int'], 'outstanding' => ['Outstanding', 'money'], 'status' => 'Status'], '/finance/invoices.php')]);
    });

$r('customer_receivables', 'finance', ['finance.view', 'customers.view'], 'Customers who owe money (outstanding / overdue balances).', [],
    function () {
        $rows = rows("SELECT c.name, c.phone, c.credit_balance AS owes, c.credit_limit, (SELECT MIN(l.created_at) FROM customer_ledger l WHERE l.customer_id = c.id AND l.type = 'credit_sale') AS first_credit,
            (SELECT MAX(l.created_at) FROM customer_ledger l WHERE l.customer_id = c.id AND l.type = 'payment_received') AS last_payment FROM customers c WHERE c.credit_balance > 0 ORDER BY c.credit_balance DESC LIMIT 60");
        return res($rows, $rows ? count($rows) . " customer(s) owe **" . money(array_sum(array_column($rows, 'owes'))) . "**:\n\n" . list_names($rows, 'name', fn($x) => money($x['owes']) . ', last payment ' . fmt_date($x['last_payment']), 8) : 'No customer balances outstanding.', [b_table('Customer balances', $rows, ['name' => 'Customer', 'phone' => 'Phone', 'owes' => ['Owes', 'money'], 'last_payment' => ['Last payment', 'date']], '/finance/receivables.php')]);
    });

$r('expense_analysis', 'finance', 'finance.view', 'Expenses by category compared with the previous period: which expenses increased most.', $P + $B,
    function (array $a) {
        [$f, $t] = period_args($a, 30); $d = expense_changes($f, $t, scope_branch($a));
        return res($d, "Expense changes against the previous period:\n\n" . list_names($d['categories'], 'category', fn($x) => money($x['previous']) . ' → ' . money($x['current']) . ' (' . ($x['change'] >= 0 ? '+' : '') . money($x['change']) . ')'), [b_table('Expenses by category', $d['categories'], ['category' => 'Category', 'previous' => ['Previous', 'money'], 'current' => ['Current', 'money'], 'change' => ['Change', 'money']], '/finance/expenses.php')]);
    });

$r('finance_checks', 'finance', 'finance.view', 'Unusual items: supplier invoices that differ from the purchase order / goods received, and possibly duplicated expenses.', [],
    function () {
        $br = scope_branch([]); $m = invoice_mismatches($br); $d = duplicate_expenses(90, $br);
        return res(['invoice_mismatches' => $m, 'possible_duplicate_expenses' => $d], ($m ? count($m) . " disputed invoice(s):\n\n" . list_names($m, 'supplier', fn($x) => $x['invoice_number'] . ' billed ' . money($x['invoiced']) . ' vs expected ' . money($x['expected']) . ' — difference **' . money($x['difference']) . '**') : 'No invoice mismatches.') . "\n\n" . ($d ? count($d) . " possible duplicate expense(s):\n\n" . list_names($d, 'description', fn($x) => money($x['amount']) . ' × ' . $x['times'] . ' on ' . fmt_date($x['expense_date'])) : 'No duplicate expenses found.'),
            [b_table('Invoice mismatches', $m, ['supplier' => 'Supplier', 'invoice_number' => 'Invoice', 'po_number' => 'PO', 'invoiced' => ['Invoiced', 'money'], 'expected' => ['Expected', 'money'], 'difference' => ['Difference', 'money']], '/finance/invoices.php?status=disputed'), b_table('Possible duplicate expenses', $d, ['description' => 'Expense', 'amount' => ['Amount', 'money'], 'times' => ['Times', 'int'], 'expense_date' => ['Date', 'date']])]);
    });

// ---------------- Store operations ----------------
$r('cash_drawer', 'operations', ['pos.checkout', 'finance.view'], 'Expected cash in the drawer for open shifts: opening float, cash sales, refunds, paid in/out.', $B,
    function (array $a) {
        $br = scope_branch($a);
        $where = "s.status = 'open'" . bsql($br, 's.branch_id') . (can('sales.view_all') ? '' : ' AND s.cashier_id = ' . (int) current_user()['id']);
        $rows = [];
        foreach (rows("SELECT s.*, u.full_name, b.name AS branch FROM cash_shifts s JOIN users u ON u.id = s.cashier_id JOIN branches b ON b.id = s.branch_id WHERE $where") as $s) $rows[] = ['cashier' => $s['full_name'], 'branch' => $s['branch'], 'opened' => $s['opened_at']] + shift_expected($s);
        return res($rows, $rows ? list_names($rows, 'cashier', fn($x) => 'expected **' . money($x['expected']) . '** = float ' . money($x['opening']) . ' + sales ' . money($x['cash_sales']) . ' − refunds ' . money($x['cash_refunds']) . ' + in ' . money($x['paid_in']) . ' − out ' . money($x['paid_out'])) : 'There is no open cash shift. Open one under Sales → Cash shifts.',
            [b_table('Open cash drawers', $rows, ['cashier' => 'Cashier', 'branch' => 'Branch', 'opening' => ['Float', 'money'], 'cash_sales' => ['Cash sales', 'money'], 'cash_refunds' => ['Refunds', 'money'], 'expected' => ['Expected', 'money']], '/pos/shifts.php')]);
    });

$r('staffing_check', 'operations', ['hr.view', 'hr.manage'], 'Branches with fewer staff rostered than required, and who is available. Use for "this weekend".', $P + $B,
    function (array $a) {
        $from = preg_match('/^\d{4}-\d{2}-\d{2}$/', a_str($a, 'from')) ? a_str($a, 'from') : date('Y-m-d', strtotime(date('N') >= 6 ? 'today' : 'next saturday'));
        $to = preg_match('/^\d{4}-\d{2}-\d{2}$/', a_str($a, 'to')) ? a_str($a, 'to') : date('Y-m-d', strtotime($from . (date('N', strtotime($from)) == 6 ? ' +1 day' : ' +0 day')));
        $rows = staffing_gaps($from, $to, scope_branch($a));
        foreach ($rows as &$x) $x['available'] = implode(', ', $x['available_staff']);
        unset($x);
        return res(['from' => $from, 'to' => $to, 'gaps' => $rows], $rows ? "Understaffed shifts:\n\n" . implode("\n", array_map(fn($x) => "- **{$x['branch']}** {$x['day']} " . fmt_date($x['date']) . ": {$x['scheduled']} of {$x['required']} scheduled. Available: " . ($x['available'] ?: 'nobody'), $rows)) : 'Every branch meets its minimum staffing for ' . fmt_date($from) . ' – ' . fmt_date($to) . '.',
            [b_table('Staffing gaps', $rows, ['date' => ['Date', 'date'], 'day' => 'Day', 'branch' => 'Branch', 'scheduled' => ['Scheduled', 'int'], 'required' => ['Required', 'int'], 'available' => 'Available staff'], '/hr/roster.php')]);
    });

$r('daily_briefing', 'orchestrator', 'ai.use', 'Current issues and opportunities found by the background agents (the daily briefing).', [],
    function () {
        require_once __DIR__ . '/agents.php';
        $rows = open_insights(14);
        return res($rows, $rows ? "Today's briefing:\n\n" . implode("\n", array_map(fn($x) => '- ' . ($x['kind'] === 'opportunity' ? '💡' : '⚠️') . " **{$x['title']}** — {$x['detail']}", $rows)) : 'Nothing needs your attention right now.');
    });

// ---------------- Forecasting (predictive and prescriptive) ----------------
require_once __DIR__ . '/../forecast/prescribe.php';
$fcNote = function (): string { $m = fc_meta(); return $m ? 'Forecast from sales up to ' . fmt_date($m['asof']) . '. Typical error on unseen 2-week windows: ' . $m['products']['wape'] . '% for product units, ' . $m['revenue']['wape'] . '% for location revenue.' : ''; };

$r('forecast_demand', 'inventory', ['inventory.view', 'reports.view'], 'PREDICT future unit sales of one product (or the top products) over the next N days, with a likely range and the date it is expected to run out. Use for any "how many will we sell", "forecast", "next week/month" question about products.',
    $B + ['product' => ['string', 'Product name or SKU; omit for the biggest sellers'], 'days' => ['integer', 'Horizon, default 14, max 60']],
    function (array $a) use ($fcNote) {
        if (!fc_ensure()) throw new ToolError('There is not enough sales history to forecast.');
        $days = max(1, min(60, a_int($a, 'days', 14))); $br = scope_branch($a, 'branch', true);
        $pos = array_column(stock_position($br), null, 'variant_id');
        $ids = a_str($a, 'product') !== '' ? [(int) find_variant(a_str($a, 'product'))['variant_id']] : array_keys($pos);
        $out = [];
        foreach ($ids as $id) {
            $f = fc_demand((int) $id, $br, $days); if (!$f || !isset($pos[$id])) continue;
            $s = $pos[$id]; $long = fc_demand((int) $id, $br, 60);
            $day = fc_stockout_day($long['daily'], max(0, (float) $s['available']), (float) $s['incoming'], $s['eta']);
            $out[] = ['product' => $s['product'], 'expected' => round($f['units']), 'low' => floor($f['low']), 'high' => ceil($f['high']), 'available' => (int) $s['available'], 'incoming' => (int) $s['incoming'], 'runs_out' => $day === null ? null : date('Y-m-d', strtotime("+$day days")), 'daily' => $f['daily'], 'typical_error_pct' => $f['wape'], 'method' => $f['model']];
        }
        if (!$out) throw new ToolError('No forecast is available for that product.');
        usort($out, fn($x, $y) => $y['expected'] <=> $x['expected']); $out = array_slice($out, 0, 15);
        $blocks = [];
        if (count($out) === 1) { $d = $out[0]['daily']; $blocks[] = b_chart($out[0]['product'] . ': expected units per day', array_map(fn($i) => date('j M', strtotime("+$i days")), array_keys($d)), array_map(fn($v) => round($v, 1), $d), 'int'); }
        $blocks[] = b_table("Demand forecast · next $days days", $out, ['product' => 'Product', 'expected' => ['Expected', 'int'], 'low' => ['Low', 'int'], 'high' => ['High', 'int'], 'available' => ['Available', 'int'], 'incoming' => ['On order', 'int'], 'runs_out' => ['Runs out', 'date']], '/reports/forecast.php?tab=products');
        $data = array_map(fn($x) => array_diff_key($x, ['daily' => 1]), $out);
        return res(['horizon_days' => $days, 'forecasts' => $data, 'note' => $fcNote()], "Expected sales in the next $days days" . ($br ? ' at ' . branch_row($br)['name'] : '') . ":\n\n" . list_names($data, 'product', fn($x) => '**' . $x['expected'] . '** units (likely ' . $x['low'] . '–' . $x['high'] . '), ' . $x['available'] . ' available' . ($x['runs_out'] ? ', runs out about ' . fmt_date($x['runs_out']) : '')) . "\n\n" . $fcNote(), $blocks);
    });

$r('forecast_sales', 'sales', 'reports.view', 'PREDICT revenue for the next N days for the business and each location, with likely ranges.', $B + ['days' => ['integer', 'Default 30, max 60']],
    function (array $a) use ($fcNote) {
        if (!fc_ensure()) throw new ToolError('There is not enough sales history to forecast.');
        $days = max(1, min(60, a_int($a, 'days', 30))); $br = scope_branch($a);
        $main = fc_revenue($br ?? 0, $days);
        if (!$main) throw new ToolError('No revenue forecast for that location.');
        $rows = [];
        foreach ($br ? [$br => branch_row($br)] : accessible_branches() as $id => $b) { $x = fc_revenue($id, $days); if ($x) $rows[] = ['location' => $b['name'], 'expected' => round($x['total']), 'low' => round($x['low']), 'high' => round($x['high'])]; }
        return res(['days' => $days, 'total' => round($main['total']), 'low' => round($main['low']), 'high' => round($main['high']), 'locations' => $rows, 'note' => $fcNote()], "Expected revenue for the next $days days: **" . money($main['total']) . '** (likely ' . money($main['low']) . ' – ' . money($main['high']) . ").\n\n" . list_names($rows, 'location', fn($x) => money($x['expected'])) . "\n\n" . $fcNote(),
            [b_chart('Expected daily revenue', array_map(fn($d) => date('j M', strtotime($d)), $main['dates']), array_map('round', $main['daily'])), b_table("Revenue forecast · $days days", $rows, ['location' => 'Location', 'expected' => ['Expected', 'money'], 'low' => ['Low', 'money'], 'high' => ['High', 'money']], '/reports/forecast.php?tab=sales')]);
    });

$r('recommended_actions', 'orchestrator', ['inventory.view', 'reports.view'], 'PRESCRIBE what to do next: a ranked list of orders, transfers, markdowns and cash actions derived from the forecasts. Use for "what should we do", "recommendations", "priorities".', $B,
    function (array $a) use ($fcNote) {
        $rows = recommended_actions(scope_branch($a), 12);
        return res(['actions' => $rows, 'note' => $fcNote()], $rows ? "Recommended actions:\n\n" . implode("\n", array_map(fn($x) => '- **' . $x['action'] . '** (' . ($x['when'] === 'Order today' ? 'today' : strtolower($x['when'])) . ') — ' . $x['why'], array_slice($rows, 0, 8))) : 'Nothing needs doing: stock and cash look healthy against the forecast.',
            [b_table('Recommended actions', $rows, ['when' => 'When', 'area' => 'Area', 'action' => 'Do this', 'impact' => ['At stake', 'money']], '/reports/forecast.php')]);
    });

$r('reorder_recommendations', 'procurement', ['purchase.manage', 'requisitions.create', 'inventory.view'], 'PRESCRIBE what to order, how much, from which supplier and by when, using forecast demand, safety stock and lead times. Buying is central, so the plan covers the whole business.', [],
    function () {
        $rows = strip_cost(reorder_plan(null, 25));
        foreach ($rows as &$x) $x['risk_pct'] = round($x['stockout_risk'] * 100);
        unset($x);
        return res(['service_level_pct' => setting('service_level', '95'), 'orders' => $rows], $rows ? "Reorder plan:\n\n" . list_names($rows, 'product', fn($x) => 'order **' . $x['quantity'] . '** from ' . ($x['supplier'] ?? 'a supplier') . ' (' . strtolower($x['urgency']) . ($x['stockout_date'] ? ', runs out ' . fmt_date($x['stockout_date']) : '') . ', ' . $x['risk_pct'] . '% risk before delivery)') : 'Nothing needs ordering.',
            [b_table('Reorder plan', $rows, ['product' => 'Product', 'urgency' => 'When', 'quantity' => ['Order', 'int'], 'supplier' => 'Supplier', 'stockout_date' => ['Runs out', 'date'], 'risk_pct' => ['Risk', 'pct']], '/reports/forecast.php?tab=reorder')]);
    });

$r('forecast_cashflow', 'finance', 'finance.view', 'PREDICT the cash and bank balance for the coming weeks from forecast sales, supplier invoices, open orders, payroll and expenses.', ['days' => ['integer', 'Default 45']],
    function (array $a) {
        $c = cashflow_forecast(max(7, min(75, a_int($a, 'days', 45))));
        if (!$c) throw new ToolError('Not enough data to project cash flow.');
        $data = array_diff_key($c, ['series' => 1]);
        return res($data, "**{$c['advice']}**\n\n- Today: " . money($c['opening']) . "\n- Lowest: " . money($c['lowest']) . ' on ' . fmt_date($c['lowest_date']) . "\n- After {$c['days']} days: " . money($c['closing']) . "\n\nAssumptions: {$c['assumptions']}",
            [b_chart('Projected balance', array_map(fn($x) => date('j M', strtotime($x['date'])), $c['series']), array_column($c['series'], 'balance'))]);
    });

$r('churn_risk', 'customer', ['customers.view', 'marketing.manage'], 'PREDICT which customers are at risk of not returning, ranked by value, and how reliable the method is.', [],
    function () {
        $m = churn_model(25);
        $how = $m['method'] === 'model' ? "Predicted by a model (ranking quality AUC {$m['auc']})." : 'The statistical churn model is not reliable on this data yet, so these are customers well overdue against their own buying rhythm (a rule, not a prediction).';
        return res(['method' => $m['method'], 'auc' => $m['auc'], 'explanation' => $how, 'customers' => $m['customers']], $m['customers'] ? "$how\n\n" . list_names($m['customers'], 'name', fn($x) => 'quiet ' . $x['days_quiet'] . ' days (usually every ' . $x['usual_gap_days'] . '), about ' . money($x['value_at_risk']) . ' a quarter') : 'No customers look at risk.',
            [b_table('Customers at risk', $m['customers'], ['name' => 'Customer', 'phone' => 'Phone', 'days_quiet' => ['Days quiet', 'int'], 'usual_gap_days' => ['Usual gap', 'int'], 'value_at_risk' => ['Quarterly value', 'money']], '/reports/forecast.php?tab=customers')]);
    });

$r('forecast_accuracy', 'orchestrator', ['reports.view', 'inventory.view'], 'How accurate the forecasting models have been in back-tests, compared with a simple average.', [],
    function () {
        $m = fc_ensure(); if (!$m) throw new ToolError('No forecasts yet.');
        $all = fc_revenue(0, 14);
        $whole = $all && $all['wape'] !== null ? "\n- Whole-business revenue: {$all['wape']}% vs {$all['baseline_wape']}%" . ($all['wape'] > $all['baseline_wape'] ? ' (the simple average did better here).' : '.') : '';
        if ($whole) $m['whole_business_revenue'] = ['wape' => $all['wape'], 'baseline_wape' => $all['baseline_wape']];
        return res($m, "Back-test on the latest 8 weeks (not used to choose models):\n\n- Product units: {$m['products']['wape']}% error vs {$m['products']['baseline_wape']}% for a simple 30-day average; actual inside the 80% range {$m['products']['coverage80']}% of the time.\n- Location revenue: {$m['revenue']['wape']}% vs {$m['revenue']['baseline_wape']}%; inside range {$m['revenue']['coverage80']}%.$whole\n\nOnly one year of history, so seasonal peaks are less certain.");
    });
