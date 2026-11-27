<?php
/** Pricing & promotions: offers with approval and margin guard, special price rules, performance. */
require_once __DIR__ . '/../includes/widgets.php';
require_once __DIR__ . '/../includes/analytics.php';
require_permission('promotions.view');

handle_actions([
    'create' => ['promotions.manage', function ($p) {
        $name = input($p, 'name'); $type = input($p, 'type'); $val = input_float($p, 'value'); $buy = input_int($p, 'buy_qty'); $get = input_int($p, 'get_qty');
        $start = input_date($p, 'start_date'); $end = input_date($p, 'end_date');
        need($name !== '' && $start && $end && $end >= $start, 'Give a name and a valid date range.');
        need(in_array($type, ['percent', 'fixed', 'bogo', 'bundle'], true), 'Choose a promotion type.');
        need($type !== 'percent' || ($val > 0 && $val < 90), 'Percent must be between 1 and 89.');
        need($type !== 'bogo' || ($buy > 0 && $get > 0), 'Enter buy and free quantities.');
        need(!in_array($type, ['fixed', 'bundle'], true) || $val > 0, 'Enter the amount.');
        need($type !== 'bundle' || $buy > 1, 'A bundle needs a quantity of 2 or more.');
        $vars = array_filter(array_map('intval', (array) ($p['variants'] ?? []))); $cats = array_filter(array_map('intval', (array) ($p['categories'] ?? [])));
        need($vars || $cats, 'Choose products or categories.');
        $min = (float) setting('min_margin_pct', '15');
        if (in_array($type, ['percent', 'fixed'], true)) foreach ($vars as $v) {
            $x = rows('SELECT price, cost_price FROM product_variants WHERE id = ?', [$v])[0];
            $new = $type === 'percent' ? $x['price'] * (1 - $val / 100) : $x['price'] - $val;
            need($new > 0 && ($new - $x['cost_price']) / $new * 100 >= $min - 0.05, variant_name($v) . " would fall below the minimum margin of {$min}%.");
        }
        db()->prepare("INSERT INTO promotions (name, type, value, buy_qty, get_qty, coupon_code, channel, branch_id, loyalty_only, min_spend, start_date, end_date, status, created_by) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,'pending',?)")
            ->execute([$name, $type, $val, $buy, $get, strtoupper(input($p, 'coupon_code')) ?: null, input($p, 'channel') ?: null, input_int($p, 'branch_id') ?: null, empty($p['loyalty_only']) ? 0 : 1, max(0, input_float($p, 'min_spend')), $start, $end, current_user()['id']]);
        $id = (int) db()->lastInsertId();
        foreach ($vars as $v) db()->prepare('INSERT INTO promotion_items (promotion_id, variant_id) VALUES (?,?)')->execute([$id, $v]);
        foreach ($cats as $c) db()->prepare('INSERT INTO promotion_items (promotion_id, category_id) VALUES (?,?)')->execute([$id, $c]);
        return ["Promotion “{$name}” saved and waiting for approval."];
    }],
    'approve' => ['promotions.approve', function ($p) { $s = db()->prepare("UPDATE promotions SET status = 'active', approved_by = ?, approved_at = NOW() WHERE id = ? AND status = 'pending'"); $s->execute([current_user()['id'], input_int($p, 'id')]); need($s->rowCount() > 0, 'Already decided.'); return ['Promotion approved. It applies automatically at the POS and online between its dates.']; }],
    'reject' => ['promotions.approve', function ($p) { db()->prepare("UPDATE promotions SET status = 'rejected' WHERE id = ? AND status = 'pending'")->execute([input_int($p, 'id')]); return ['Promotion rejected.']; }],
    'end' => ['promotions.manage', function ($p) { db()->prepare("UPDATE promotions SET status = 'ended', end_date = LEAST(end_date, CURDATE()) WHERE id = ? AND status = 'active'")->execute([input_int($p, 'id')]); return ['Promotion ended.']; }],
    'price_rule' => ['promotions.manage', function ($p) {
        $v = input_int($p, 'variant_id'); $price = input_float($p, 'price'); need($v > 0 && $price > 0, 'Choose a product and price.');
        $cost = (float) scalar('SELECT cost_price FROM product_variants WHERE id = ?', [$v]); $min = (float) setting('min_margin_pct', '15');
        need(($price - $cost) / $price * 100 >= $min - 0.05, "That price is below the minimum margin of {$min}%.");
        $ch = input($p, 'channel') ?: null; $grp = input($p, 'customer_group') ?: null; $br = input_int($p, 'branch_id') ?: null;
        need($ch || $grp || $br, 'A special price needs a channel, customer group or branch.');
        db()->prepare('INSERT INTO price_rules (variant_id, branch_id, channel, customer_group, price, start_date, end_date, created_by) VALUES (?,?,?,?,?,?,?,?)')->execute([$v, $br, $ch, $grp, $price, input_date($p, 'start_date'), input_date($p, 'end_date'), current_user()['id']]);
        return ['Special price saved for ' . variant_name($v) . '.'];
    }],
    'delete_rule' => ['promotions.manage', function ($p) { db()->prepare('DELETE FROM price_rules WHERE id = ?')->execute([input_int($p, 'id')]); return ['Special price removed.']; }],
]);

$tab = input($_GET, 'tab', 'promotions');
$offer = fn($p) => ['percent' => (float) $p['value'] . '% off', 'fixed' => format_money($p['value']) . ' off each', 'bogo' => "Buy {$p['buy_qty']} get {$p['get_qty']} free", 'bundle' => "{$p['buy_qty']} for " . format_money($p['value'])][$p['type']] ?? $p['type'];
$targets = function ($id) { return implode(', ', array_column(rows("SELECT COALESCE(c.name, CONCAT(p.name, IF(v.variant_label IS NULL,'',CONCAT(' ',v.variant_label)))) AS t FROM promotion_items i LEFT JOIN categories c ON c.id = i.category_id LEFT JOIN product_variants v ON v.id = i.variant_id LEFT JOIN products p ON p.id = v.product_id WHERE i.promotion_id = ?", [$id]), 't')); };

$pageTitle = 'Promotions & Pricing';
require __DIR__ . '/../includes/header.php';
page_header('Promotions & pricing', 'Offers apply automatically after approval and never take a discounted line below the ' . e(setting('min_margin_pct', '15')) . '% minimum margin.',
    ask_ai('Find products with high stock levels and declining sales that we could promote without selling below our minimum margin', 'Ask AI what to promote') . (can('promotions.manage') ? '<button class="btn btn-primary" type="button" data-modal-open="#' . ($tab === 'prices' ? 'ruleModal' : 'promoModal') . '">' . icon('plus', 16) . ($tab === 'prices' ? ' Special price' : ' New promotion') . '</button>' : ''));
echo tab_bar(['promotions' => ['Promotions', 'tags'], 'prices' => ['Special prices', 'badge-percent'], 'performance' => ['Performance', 'trending-up']], $tab);

if ($tab === 'prices') {
    $rules = rows('SELECT r.*, ' . VNAME . ' AS product, v.price AS standard, b.name AS branch FROM price_rules r JOIN product_variants v ON v.id = r.variant_id JOIN products p ON p.id = v.product_id LEFT JOIN branches b ON b.id = r.branch_id ORDER BY p.name');
    echo card('Channel, branch and customer-group prices', data_table(['Product' => fn($r) => e($r['product']), 'Applies to' => fn($r) => e(implode(' · ', array_filter([$r['channel'] ? channel_label($r['channel']) : null, $r['customer_group'] ? ucfirst($r['customer_group']) . ' customers' : null, $r['branch']]))), '#Standard' => fn($r) => format_money($r['standard']), '#Special' => fn($r) => '<strong>' . format_money($r['price']) . '</strong>', 'Dates' => fn($r) => $r['start_date'] || $r['end_date'] ? e(fmt_date($r['start_date']) . ' – ' . fmt_date($r['end_date'])) : 'Always', '' => fn($r) => can('promotions.manage') ? post_button('delete_rule', ['id' => $r['id']], 'Remove', 'btn-secondary btn-sm', 'Remove this special price?') : ''], $rules, 'No special prices'), 'Branch standard prices are set on each product page');
} elseif ($tab === 'performance') {
    $perf = promotion_performance();
    echo card('Promotion performance', data_table(['Promotion' => fn($r) => e($r['name']), 'Status' => fn($r) => status_badge($r['status']), '#Sales' => fn($r) => (int) $r['sales'], '#Units' => fn($r) => (int) $r['units'], '#Revenue' => fn($r) => format_money($r['revenue']), '#Discount given' => fn($r) => format_money($r['discount_given']), '#Gross profit' => fn($r) => can('products.view_cost') ? format_money($r['gross_profit']) : '—'], $perf, 'No promotions yet'));
} else {
    $list = rows("SELECT p.*, u.full_name AS creator, b.name AS branch FROM promotions p LEFT JOIN users u ON u.id = p.created_by LEFT JOIN branches b ON b.id = p.branch_id ORDER BY FIELD(p.status,'pending','active','ended','rejected'), p.start_date DESC");
    echo card('Promotions', data_table([
        'Promotion' => fn($p) => '<strong>' . e($p['name']) . '</strong>' . ($p['source'] === 'ai' ? ' <span class="badge badge-orange">AI</span>' : '') . '<div class="cell-sub">' . e($targets($p['id'])) . '</div>',
        'Offer' => fn($p) => e($offer($p)) . '<div class="cell-sub">' . e(implode(' · ', array_filter([$p['coupon_code'] ? 'Code ' . $p['coupon_code'] : null, $p['loyalty_only'] ? 'Members only' : null, $p['channel'] ? channel_label($p['channel']) : null, $p['branch'], $p['min_spend'] > 0 ? 'Min ' . format_money($p['min_spend']) : null]))) . '</div>',
        'Runs' => fn($p) => e(fmt_date($p['start_date']) . ' – ' . fmt_date($p['end_date'])), 'By' => fn($p) => e($p['creator'] ?? '—'),
        'Status' => fn($p) => status_badge($p['status'] === 'active' && $p['end_date'] < date('Y-m-d') ? 'ended' : ($p['status'])) . ($p['status'] === 'active' && $p['start_date'] > date('Y-m-d') ? '<div class="cell-sub">Scheduled</div>' : ''),
        '' => fn($p) => $p['status'] === 'pending' && can('promotions.approve') ? post_button('approve', ['id' => $p['id']], 'Approve', 'btn-success btn-sm') . ' ' . post_button('reject', ['id' => $p['id']], 'Reject', 'btn-secondary btn-sm') : ($p['status'] === 'active' && can('promotions.manage') ? post_button('end', ['id' => $p['id']], 'End now', 'btn-secondary btn-sm', 'End this promotion today?') : ''),
    ], $list, 'No promotions yet', '', 'tags'));
}
if (can('promotions.manage')) {
    $cats = db()->query('SELECT c.id, CONCAT(IF(p.name IS NULL, "", CONCAT(p.name, " › ")), c.name) FROM categories c LEFT JOIN categories p ON p.id = c.parent_id WHERE c.is_active = 1 ORDER BY 2')->fetchAll(PDO::FETCH_KEY_PAIR);
    $multi = function (string $label, string $name, array $opts) { $h = '<div class="form-group"><label>' . e($label) . '</label><select class="form-control" name="' . $name . '[]" multiple size="6">'; foreach ($opts as $k => $l) $h .= '<option value="' . (int) $k . '">' . e($l) . '</option>'; return $h . '</select><div class="form-hint">Ctrl-click to choose several.</div></div>'; };
    $channels = ['' => 'All channels', 'store' => 'Physical stores'] + order_channels(); $brs = ['' => 'All branches'] + branch_options(false, false);
    echo modal('promoModal', 'New promotion', field('Name', 'name', 'text', '', 'required') . '<div class="form-row">' . select_field('Type', 'type', ['percent' => 'Percentage off', 'fixed' => 'Fixed amount off each', 'bogo' => 'Buy X get Y free', 'bundle' => 'Bundle price']) . field('Percent / amount / bundle price', 'value', 'number', '', 'step="0.01" min="0"') . field('Buy qty', 'buy_qty', 'number', '', 'min="0"') . field('Free qty', 'get_qty', 'number', '', 'min="0"') . '</div>'
        . '<div class="form-row">' . $multi('Products', 'variants', variant_options()) . $multi('Categories', 'categories', $cats) . '</div>'
        . '<div class="form-row">' . field('Starts', 'start_date', 'date', date('Y-m-d'), 'required') . field('Ends', 'end_date', 'date', date('Y-m-d', strtotime('+14 days')), 'required') . select_field('Channel', 'channel', $channels) . select_field('Branch', 'branch_id', $brs) . '</div>'
        . '<div class="form-row">' . field('Coupon code (optional)', 'coupon_code') . field('Minimum spend', 'min_spend', 'number', '', 'min="0"') . '</div><label class="check mb-3"><input type="checkbox" name="loyalty_only" value="1"> Loyalty members only</label>', 'create', 'Submit for approval');
    echo modal('ruleModal', 'Special price', select_field('Product', 'variant_id', ['' => 'Choose…'] + variant_options()) . field('Price', 'price', 'number', '', 'step="0.01" min="0.01" required') . '<div class="form-row">' . select_field('Channel', 'channel', $channels) . select_field('Customer group', 'customer_group', ['' => 'Everyone', 'wholesale' => 'Wholesale', 'vip' => 'VIP', 'retail' => 'Retail']) . select_field('Branch', 'branch_id', $brs) . '</div><div class="form-row">' . field('From', 'start_date', 'date') . field('Until', 'end_date', 'date') . '</div>', 'price_rule', 'Save price');
}
require __DIR__ . '/../includes/footer.php';
