<?php
/** One customer order: items, stock availability, lifecycle steps and history. */
require_once __DIR__ . '/../includes/widgets.php';
require_once __DIR__ . '/../includes/analytics.php';
require_once __DIR__ . '/../includes/transfers.php';
require_permission('orders.view');

$id = input_int($_GET, 'id');
$o = rows('SELECT o.*, b.name AS branch, pb.name AS pickup_branch, s.invoice_number FROM orders o JOIN branches b ON b.id = o.branch_id LEFT JOIN branches pb ON pb.id = o.pickup_branch_id LEFT JOIN sales s ON s.id = o.sale_id WHERE o.id = ?', [$id])[0] ?? null;
if (!$o) { flash('error', 'Order not found.'); redirect('/orders/index.php'); }
assert_branch_access((int) $o['branch_id']);

handle_actions([
    'step' => ['orders.fulfil', function ($p) use ($id, $o) {
        $step = input($p, 'step');
        need($step !== 'cancel' || can('orders.manage'), 'You cannot cancel orders.');
        $s = order_transition(db(), $id, $step, ['courier' => input($p, 'courier'), 'tracking_no' => input($p, 'tracking_no'), 'note' => input($p, 'note') ?: null]);
        return [$o['order_number'] . ' is now ' . order_status_label($s) . '.'];
    }],
    'paid' => ['orders.manage', function () use ($id, $o) { db()->prepare("UPDATE orders SET payment_status = 'paid' WHERE id = ?")->execute([$id]); order_event(db(), $id, $o['status'], 'Payment received'); return ['Payment recorded.']; }],
    'transfer' => ['orders.manage', function ($p) use ($id, $o) {
        $src = input_int($p, 'source'); $dest = (int) ($o['pickup_branch_id'] ?: $o['branch_id']);
        need(isset(branches_all()[$src]) && $src !== $dest, 'Choose another location.');
        $items = array_map(fn($i) => ['variant_id' => (int) $i['variant_id'], 'qty' => (int) $i['quantity']], rows('SELECT variant_id, quantity FROM order_items WHERE order_id = ?', [$id]));
        $t = request_stock_transfer(db(), $src, $dest, $items, 'For order ' . $o['order_number'], $id);
        order_event(db(), $id, $o['status'], 'Transfer requested from ' . branch_row($src)['name']);
        return ['Transfer requested from ' . branch_row($src)['name'] . '.', '/inventory/transfer_view.php?id=' . $t];
    }],
    'reroute' => ['orders.manage', function ($p) use ($id, $o) {
        $src = input_int($p, 'source'); need(isset(branches_all()[$src]), 'Choose a location.');
        need(in_array($o['status'], ['confirmed', 'backordered', 'picking'], true), 'This order can no longer be re-routed.');
        close_reservations(db(), 'order', $id);
        foreach (rows('SELECT variant_id, quantity FROM order_items WHERE order_id = ?', [$id]) as $i) reserve_stock(db(), (int) $i['variant_id'], $src, (int) $i['quantity'], 'order', $id);
        db()->prepare("UPDATE orders SET branch_id = ?, fulfilment_type = 'delivery', pickup_branch_id = NULL, status = 'confirmed' WHERE id = ?")->execute([$src, $id]);
        order_event(db(), $id, 'confirmed', 'Re-routed to home delivery from ' . branch_row($src)['name']);
        return ['The order will be delivered from ' . branch_row($src)['name'] . '.'];
    }],
]);

$items = rows('SELECT i.*, ' . VNAME . ' AS product, v.sku, bc.code AS bin FROM order_items i JOIN product_variants v ON v.id = i.variant_id JOIN products p ON p.id = v.product_id LEFT JOIN variant_bins vb ON vb.variant_id = v.id AND vb.branch_id = ? LEFT JOIN bins bc ON bc.id = vb.bin_id WHERE i.order_id = ?', [$o['branch_id'], $id]);
$events = rows('SELECT e.*, u.full_name FROM order_events e LEFT JOIN users u ON u.id = e.user_id WHERE e.order_id = ? ORDER BY e.id DESC', [$id]);
$linked = rows('SELECT id, order_number, status FROM orders WHERE parent_order_id = ? OR id = ?', [$id, (int) $o['parent_order_id']]);
$transfers = rows('SELECT id, transfer_number, status FROM stock_transfers WHERE order_id = ?', [$id]);
$short = $o['status'] === 'backordered';
$options = [];
if (in_array($o['status'], ['backordered', 'confirmed', 'picking'], true)) foreach ($items as $i) foreach (fulfilment_options((int) $i['variant_id'], (int) $i['quantity'], (int) ($o['pickup_branch_id'] ?: $o['branch_id'])) as $f) $options[] = $f + ['product' => $i['product']];

$steps = $o['fulfilment_type'] === 'pickup' ? ['confirmed', 'picking', 'packed', 'ready_for_pickup', 'collected'] : ['confirmed', 'picking', 'packed', 'dispatched', 'delivered'];
$at = array_search($o['status'], $steps, true);
$actions = ask_ai('Find the best fulfilment option for order ' . $o['order_number']);
$pageTitle = $o['order_number'];
require __DIR__ . '/../includes/header.php';
page_header($o['order_number'], e(channel_label($o['channel'])) . ' · ' . e($o['contact_name']) . ' · ' . status_badge($o['status']), $actions, [['Online orders', '/orders/index.php'], [$o['order_number'], null]]);
?>
<div class="steps"><?php foreach ($steps as $n => $s): ?><div class="step <?= $at !== false && $n < $at ? 'done' : ($n === $at ? 'current' : '') ?>"><span class="n"><?= $n + 1 ?></span> <?= e(order_status_label($s)) ?></div><?php endforeach; ?></div>
<?php if ($short): ?><div class="alert alert-warning"><?= icon('hourglass', 18) ?><span>No stock was available at <strong><?= e($o['branch']) ?></strong>, so this order is waiting. Choose a fulfilment option below.</span></div><?php endif; ?>
<?php $next = order_next_actions($o); if ($next && can('orders.fulfil')): ?>
<div class="card mb-4"><div class="flex gap-2 flex-wrap items-center"><strong class="flex-1">Next step</strong>
  <?php foreach ($next as $k => $label): if ($k === 'cancel' && !can('orders.manage')) continue; ?>
    <?php if ($k === 'dispatch'): ?><form method="post" class="flex gap-2 flex-wrap"><?= csrf_field() ?><input type="hidden" name="action" value="step"><input type="hidden" name="step" value="dispatch"><input class="form-control sm" name="courier" placeholder="Courier / driver"><input class="form-control sm" name="tracking_no" placeholder="Tracking no."><button class="btn btn-primary" type="submit"><?= icon('truck', 15) ?> Dispatch</button></form>
    <?php else: echo post_button('step', ['step' => $k], e($label), $k === 'cancel' ? 'btn-danger-outline' : 'btn-primary', $k === 'cancel' ? 'Cancel this order and release the stock?' : ''); endif; ?>
  <?php endforeach; ?>
</div></div>
<?php endif; ?>
<div class="layout-2-1">
  <div>
    <?= card('Items', data_table(['Product' => fn($i) => e($i['product']) . '<div class="cell-sub mono">' . e($i['sku']) . ($i['bin'] ? ' · bin ' . e($i['bin']) : '') . '</div>', '#Qty' => fn($i) => (int) $i['quantity'], '#Picked' => fn($i) => (int) $i['picked_qty'],
        '#Available there' => fn($i) => available_qty((int) $i['variant_id'], (int) $o['branch_id']), '#Price' => fn($i) => format_money($i['unit_price']), '#Discount' => fn($i) => format_money($i['discount_amount']), '#Total' => fn($i) => '<strong>' . format_money($i['line_total']) . '</strong>'], $items)) ?>
    <?php if ($options) echo card('Fulfilment options', data_table(['Product' => fn($f) => e($f['product']), 'Option' => fn($f) => e($f['label']), '#Days' => fn($f) => (int) $f['eta_days'], '#Available' => fn($f) => (int) $f['available'],
        '' => fn($f) => !can('orders.manage') ? '' : ($f['type'] === 'transfer' ? post_button('transfer', ['source' => $f['branch_id']], 'Request transfer', 'btn-secondary btn-sm', 'Request this transfer?') : ($f['type'] === 'delivery' ? post_button('reroute', ['source' => $f['branch_id']], 'Deliver from here', 'btn-secondary btn-sm', 'Change to home delivery from this location? Confirm with the customer first.') : ''))], $options), 'Checked across every location and open supplier orders'); ?>
    <?= card('History', data_table(['When' => fn($e1) => e(fmt_datetime($e1['created_at'])), 'Status' => fn($e1) => status_badge($e1['status']), 'Note' => fn($e1) => e($e1['note']), 'By' => fn($e1) => e($e1['full_name'] ?? 'System')], $events)) ?>
  </div>
  <div class="grid">
    <div class="card"><h4 class="mb-2">Order</h4><dl class="desc-list">
      <dt>Fulfilment</dt><dd><?= $o['fulfilment_type'] === 'pickup' ? 'Collect at ' . e($o['pickup_branch']) : 'Delivery from ' . e($o['branch']) ?></dd>
      <dt>Promised</dt><dd><?= e(fmt_date($o['due_date'])) ?></dd>
      <dt>Subtotal</dt><dd><?= format_money($o['subtotal']) ?></dd><dt>Discount</dt><dd><?= format_money($o['discount_amount']) ?></dd><dt>Delivery fee</dt><dd><?= format_money($o['delivery_fee']) ?></dd><dt>Total</dt><dd><strong><?= format_money($o['total_amount']) ?></strong></dd>
      <dt>Payment</dt><dd><?= e($o['payment_method'] === 'cod' ? 'Cash on delivery' : method_label($o['payment_method'])) ?> · <?= status_badge($o['payment_status']) ?></dd>
      <?php if ($o['invoice_number']): ?><dt>Invoice</dt><dd><a class="link" href="<?= e(app_url('/pos/sale_view.php?id=' . $o['sale_id'])) ?>"><?= e($o['invoice_number']) ?></a></dd><?php endif; ?>
      <?php if ($o['courier'] || $o['tracking_no']): ?><dt>Delivery</dt><dd><?= e(trim($o['courier'] . ' ' . $o['tracking_no'])) ?></dd><?php endif; ?>
    </dl><?php if ($o['payment_status'] === 'unpaid' && can('orders.manage')) echo post_button('paid', [], 'Mark payment received', 'btn-secondary btn-sm mt-2'); ?></div>
    <div class="card"><h4 class="mb-2">Customer</h4><dl class="desc-list"><dt>Name</dt><dd><?= $o['customer_id'] && can('customers.view') ? '<a class="link" href="' . e(app_url('/customers/view.php?id=' . $o['customer_id'])) . '">' . e($o['contact_name']) . '</a>' : e($o['contact_name']) ?></dd><dt>Phone</dt><dd><?= e($o['contact_phone'] ?: '—') ?></dd><dt>Address</dt><dd><?= e($o['delivery_address'] ?: '—') ?></dd></dl></div>
    <?php if ($linked || $transfers): ?><div class="card"><h4 class="mb-2">Linked</h4><div class="list-rows">
      <?php foreach ($linked as $l): if ((int) $l['id'] === $id) continue; ?><a href="<?= e(app_url('/orders/view.php?id=' . $l['id'])) ?>"><span><?= e($l['order_number']) ?></span><?= status_badge($l['status']) ?></a><?php endforeach; ?>
      <?php foreach ($transfers as $t): ?><a href="<?= e(app_url('/inventory/transfer_view.php?id=' . $t['id'])) ?>"><span><?= e($t['transfer_number']) ?></span><?= status_badge($t['status']) ?></a><?php endforeach; ?>
    </div></div><?php endif; ?>
  </div>
</div>
<?php require __DIR__ . '/../includes/footer.php';
