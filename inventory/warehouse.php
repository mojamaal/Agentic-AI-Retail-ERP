<?php
/** Warehouse management: receiving, put-away, picking, packing, dispatch, bins, performance. */
require_once __DIR__ . '/../includes/widgets.php';
require_once __DIR__ . '/../includes/analytics.php';
require_once __DIR__ . '/../includes/transfers.php';
require_permission(['warehouse.manage', 'orders.fulfil']);

// The warehouse screen works on one location: the selected branch, else the central warehouse.
$wh = current_branch_id() ?? (int) (scalar("SELECT id FROM branches WHERE type = 'warehouse' AND is_active = 1 LIMIT 1") ?: 1);
if (!isset(accessible_branches()[$wh])) $wh = (int) array_key_first(accessible_branches());

handle_actions([
    'step' => ['orders.fulfil', function ($p) {
        $id = input_int($p, 'order_id'); $o = rows('SELECT * FROM orders WHERE id = ?', [$id])[0] ?? null; need((bool) $o, 'Order not found.'); assert_branch_access((int) $o['branch_id']);
        $step = input($p, 'step'); need($step !== 'cancel', 'Cancel orders from the order page.');
        $s = order_transition(db(), $id, $step);
        return [$o['order_number'] . ' is now ' . order_status_label($s) . '.'];
    }],
    'add_bin' => ['warehouse.manage', function ($p) use ($wh) {
        $code = strtoupper(input($p, 'code')); need((bool) preg_match('/^[A-Z0-9-]{2,20}$/', $code), 'Bin codes use letters, numbers and dashes.');
        need(!scalar('SELECT COUNT(*) FROM bins WHERE branch_id = ? AND code = ?', [$wh, $code]), 'That bin already exists.');
        db()->prepare('INSERT INTO bins (branch_id, code, zone) VALUES (?,?,?)')->execute([$wh, $code, input($p, 'zone') ?: null]);
        return ["Bin $code added."];
    }],
    'put_away' => ['warehouse.manage', function ($p) use ($wh) {
        $v = input_int($p, 'variant_id'); $bin = input_int($p, 'bin_id');
        need((bool) scalar('SELECT COUNT(*) FROM bins WHERE id = ? AND branch_id = ?', [$bin, $wh]), 'Choose a bin.');
        db()->prepare('INSERT INTO variant_bins (variant_id, branch_id, bin_id) VALUES (?,?,?) ON DUPLICATE KEY UPDATE bin_id = VALUES(bin_id)')->execute([$v, $wh, $bin]);
        return [variant_name($v) . ' assigned to bin ' . scalar('SELECT code FROM bins WHERE id = ?', [$bin]) . '.'];
    }],
]);

$tab = input($_GET, 'tab', 'picking');
$tabs = ['receiving' => ['Receiving', 'package-plus'], 'putaway' => ['Put-away', 'move-down-left'], 'picking' => ['Picking', 'package-search'], 'packing' => ['Packing & dispatch', 'truck'], 'bins' => ['Bins', 'grid-3x3'], 'performance' => ['Performance', 'gauge']];
if (!isset($tabs[$tab])) $tab = 'picking';

$orderItems = fn(int $oid) => rows('SELECT i.quantity, ' . VNAME . ' AS product, v.sku, v.barcode, b.code AS bin FROM order_items i JOIN product_variants v ON v.id = i.variant_id JOIN products p ON p.id = v.product_id LEFT JOIN variant_bins vb ON vb.variant_id = v.id AND vb.branch_id = ? LEFT JOIN bins b ON b.id = vb.bin_id WHERE i.order_id = ? ORDER BY b.code', [$wh, $oid]);
$ordersIn = fn(string $st) => rows("SELECT * FROM orders WHERE branch_id = ? AND status IN ($st) ORDER BY due_date, id", [$wh]);

$pageTitle = 'Warehouse';
require __DIR__ . '/../includes/header.php';
page_header('Warehouse', 'Working in <strong>' . e(branch_row($wh)['name']) . '</strong> — change location with the branch selector.', ask_ai('Which orders are still awaiting picking and are due for delivery tomorrow?'));
$open = (int) scalar("SELECT COUNT(*) FROM orders WHERE branch_id = ? AND status IN ('confirmed','picking')", [$wh]);
$due = (int) scalar("SELECT COUNT(*) FROM orders WHERE branch_id = ? AND status IN ('confirmed','picking') AND due_date <= CURDATE() + INTERVAL 1 DAY", [$wh]);
$unbinned = rows('SELECT v.id AS variant_id, ' . VNAME . ' AS product, v.sku, bs.stock_qty FROM branch_stock bs JOIN product_variants v ON v.id = bs.variant_id JOIN products p ON p.id = v.product_id LEFT JOIN variant_bins vb ON vb.variant_id = v.id AND vb.branch_id = bs.branch_id WHERE bs.branch_id = ? AND bs.stock_qty > 0 AND vb.bin_id IS NULL ORDER BY p.name', [$wh]);
echo '<div class="grid grid-4 mb-4">' . kpi('Awaiting picking', (string) $open, 'package-search', 'blue', "$due due by tomorrow") . kpi('Packed, not dispatched', (string) scalar("SELECT COUNT(*) FROM orders WHERE branch_id = ? AND status = 'packed'", [$wh]), 'package-check', 'purple')
    . kpi('Deliveries expected', (string) scalar("SELECT COUNT(*) FROM purchase_orders WHERE branch_id = ? AND status IN ('ordered','partially_received')", [$wh]), 'truck', 'amber', 'Open purchase orders') . kpi('Awaiting put-away', (string) count($unbinned), 'move-down-left', count($unbinned) ? 'red' : 'green', 'Items without a bin') . '</div>';
echo tab_bar($tabs, $tab);

if ($tab === 'receiving') {
    $pos = rows("SELECT po.*, s.name AS supplier, (SELECT SUM(quantity - received_qty) FROM purchase_order_items WHERE po_id = po.id) AS pending FROM purchase_orders po JOIN suppliers s ON s.id = po.supplier_id WHERE po.branch_id = ? AND po.status IN ('ordered','partially_received') ORDER BY COALESCE(po.confirmed_date, po.expected_date)", [$wh]);
    echo card('Expected supplier deliveries', data_table(['Purchase order' => fn($r) => e($r['po_number']), 'Supplier' => fn($r) => e($r['supplier']), 'Expected' => fn($r) => '<span class="' . ($r['expected_date'] < date('Y-m-d') ? 'text-error fw-700' : '') . '">' . e(fmt_date($r['confirmed_date'] ?: $r['expected_date'])) . '</span>', '#Units pending' => fn($r) => (int) $r['pending'], 'Status' => fn($r) => status_badge($r['status']),
        '' => fn($r) => can('purchase.receive') && current_branch_id() === $wh ? '<a class="btn btn-primary btn-sm" href="' . e(app_url('/purchase/grn_form.php?po_id=' . $r['id'])) . '">Receive &amp; check</a>' : '<span class="text-muted text-sm">Select this branch to receive</span>'], $pos, 'No deliveries expected'), 'Open the order, compare quantities, record damaged goods and discrepancies');
    $disc = rows('SELECT g.grn_number, g.received_date, s.name AS supplier, SUM(gi.rejected_qty) AS rejected, (SELECT SUM(quantity - received_qty) FROM purchase_order_items WHERE po_id = g.po_id) AS missing, g.id FROM goods_received_notes g JOIN grn_items gi ON gi.grn_id = g.id JOIN purchase_orders po ON po.id = g.po_id JOIN suppliers s ON s.id = po.supplier_id WHERE g.branch_id = ? AND g.received_date >= CURDATE() - INTERVAL 60 DAY GROUP BY g.id HAVING rejected > 0 OR missing > 0 ORDER BY g.received_date DESC', [$wh]);
    echo card('Receiving discrepancies (60 days)', data_table(['Receipt' => fn($r) => '<a class="link" href="' . e(app_url('/purchase/grn_view.php?id=' . $r['id'])) . '">' . e($r['grn_number']) . '</a>', 'Supplier' => fn($r) => e($r['supplier']), 'Date' => fn($r) => e(fmt_date($r['received_date'])), '#Rejected / damaged' => fn($r) => (int) $r['rejected'], '#Still missing' => fn($r) => (int) $r['missing']], $disc, 'No discrepancies'), 'Flagged for purchasing and finance');
} elseif ($tab === 'putaway') {
    $bins = db()->query("SELECT id, CONCAT(code, ' · ', COALESCE(zone,'')) FROM bins WHERE branch_id = $wh ORDER BY code")->fetchAll(PDO::FETCH_KEY_PAIR);
    echo card('Items without a storage location', data_table(['Product' => fn($r) => e($r['product']) . '<div class="cell-sub mono">' . e($r['sku']) . '</div>', '#In stock' => fn($r) => (int) $r['stock_qty'],
        'Put away to' => function ($r) use ($bins) { if (!$bins) return 'Create a bin first'; $h = '<form method="post" class="flex gap-2">' . csrf_field() . '<input type="hidden" name="action" value="put_away"><input type="hidden" name="variant_id" value="' . (int) $r['variant_id'] . '"><select class="form-control sm" name="bin_id">'; foreach ($bins as $i => $l) $h .= '<option value="' . $i . '">' . e($l) . '</option>'; return $h . '</select><button class="btn btn-primary btn-sm">Put away</button></form>'; }], $unbinned, 'Everything has a bin', '', 'check-circle-2'));
} elseif ($tab === 'picking') {
    $list = $ordersIn("'confirmed','picking'");
    if (!$list) echo '<div class="card">' . empty_state('check-circle-2', 'Nothing to pick', 'Confirmed orders appear here automatically.') . '</div>';
    echo '<div class="no-print mb-3"><button class="btn btn-secondary btn-sm" type="button" onclick="window.print()">' . icon('printer', 15) . ' Print picking list</button></div>';
    foreach ($list as $o) {
        $urgent = $o['due_date'] <= date('Y-m-d', strtotime('+1 day'));
        echo card($o['order_number'] . ' · due ' . fmt_date($o['due_date']), data_table(['Bin' => fn($i) => '<strong class="mono">' . e($i['bin'] ?: '—') . '</strong>', 'Product' => fn($i) => e($i['product']), 'SKU / barcode' => fn($i) => '<span class="mono">' . e($i['sku']) . ' · ' . e($i['barcode']) . '</span>', '#Pick' => fn($i) => '<strong>' . (int) $i['quantity'] . '</strong>'], $orderItems((int) $o['id'])),
            channel_label($o['channel']) . ' · ' . $o['contact_name'] . ($urgent ? ' · URGENT' : ''), status_badge($o['status']) . post_button('step', ['order_id' => $o['id'], 'step' => $o['status'] === 'confirmed' ? 'start_picking' : 'pack'], $o['status'] === 'confirmed' ? 'Start picking' : 'Picked &amp; packed', 'btn-primary btn-sm'));
    }
    $tr = rows("SELECT t.id, t.transfer_number, tb.name AS dest, t.status, (SELECT SUM(quantity) FROM stock_transfer_items WHERE transfer_id = t.id) AS units FROM stock_transfers t JOIN branches tb ON tb.id = t.to_branch_id WHERE t.from_branch_id = ? AND t.status IN ('requested','approved') ORDER BY t.id", [$wh]);
    echo card('Branch transfers to prepare', data_table(['Transfer' => fn($r) => '<a class="link" href="' . e(app_url('/inventory/transfer_view.php?id=' . $r['id'])) . '">' . e($r['transfer_number']) . '</a>', 'To' => fn($r) => e($r['dest']), '#Units' => fn($r) => (int) $r['units'], 'Status' => fn($r) => status_badge($r['status'])], $tr, 'No transfers waiting'));
} elseif ($tab === 'packing') {
    $list = $ordersIn("'packed','ready_for_pickup','dispatched'");
    echo card('Packed, dispatched and awaiting collection', data_table(['Order' => fn($o) => '<a class="link" href="' . e(app_url('/orders/view.php?id=' . $o['id'])) . '">' . e($o['order_number']) . '</a>', 'Customer' => fn($o) => e($o['contact_name']), 'Method' => fn($o) => $o['fulfilment_type'] === 'pickup' ? 'Pickup' : 'Delivery', 'Due' => fn($o) => e(fmt_date($o['due_date'])), 'Status' => fn($o) => status_badge($o['status']),
        '' => function ($o) { $n = order_next_actions($o); $k = array_key_first($n); if (!$k) return ''; if ($k === 'dispatch') return '<a class="btn btn-primary btn-sm" href="' . e(app_url('/orders/view.php?id=' . $o['id'])) . '">Dispatch…</a>'; return post_button('step', ['order_id' => $o['id'], 'step' => $k], e($n[$k]), 'btn-primary btn-sm'); }], $list, 'Nothing waiting to leave'));
} elseif ($tab === 'bins') {
    $bins = rows('SELECT b.*, COUNT(vb.variant_id) AS items, COALESCE(SUM(bs.stock_qty),0) AS units FROM bins b LEFT JOIN variant_bins vb ON vb.bin_id = b.id LEFT JOIN branch_stock bs ON bs.variant_id = vb.variant_id AND bs.branch_id = b.branch_id WHERE b.branch_id = ? GROUP BY b.id ORDER BY b.code', [$wh]);
    echo card('Storage locations', data_table(['Bin' => fn($r) => '<strong class="mono">' . e($r['code']) . '</strong>', 'Zone' => fn($r) => e($r['zone']), '#Products' => fn($r) => (int) $r['items'], '#Units' => fn($r) => (int) $r['units']], $bins, 'No bins yet'), '', can('warehouse.manage') ? '<button class="btn btn-primary btn-sm" type="button" data-modal-open="#binModal">Add bin</button>' : '');
    echo modal('binModal', 'Add storage bin', field('Bin code', 'code', 'text', '', 'required placeholder="A-05"') . field('Zone', 'zone'), 'add_bin', 'Add bin');
} else {
    $m = fn(string $sql) => scalar($sql, [$wh]);
    echo '<div class="grid grid-4 mb-4">' . kpi('Orders shipped (30 days)', (string) $m("SELECT COUNT(*) FROM orders WHERE branch_id = ? AND status IN ('dispatched','delivered','collected') AND updated_at >= NOW() - INTERVAL 30 DAY"), 'truck', 'green')
        . kpi('Online units shipped (30 days)', number_format((int) $m("SELECT COALESCE(SUM(si.quantity),0) FROM sale_items si JOIN sales s ON s.id = si.sale_id WHERE s.branch_id = ? AND s.channel <> 'store' AND s.sale_date >= NOW() - INTERVAL 30 DAY")), 'boxes', 'blue')
        . kpi('Receipts (30 days)', (string) $m('SELECT COUNT(*) FROM goods_received_notes WHERE branch_id = ? AND received_date >= CURDATE() - INTERVAL 30 DAY'), 'package-plus', 'purple')
        . kpi('Damaged on hand', number_format((int) $m('SELECT COALESCE(SUM(damaged_qty),0) FROM branch_stock WHERE branch_id = ?')), 'package-x', 'red') . '</div>';
    echo card('Cycle counts', '<div style="padding:16px">Plan and approve physical counts under <a class="link" href="' . e(app_url('/inventory/counts.php')) . '">Stock counts</a>; returned goods are checked under <a class="link" href="' . e(app_url('/pos/inspections.php')) . '">Returns inspection</a>.</div>');
}
require __DIR__ . '/../includes/footer.php';
