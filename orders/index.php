<?php
/** Customer orders from the online store and other channels. */
require_once __DIR__ . '/../includes/widgets.php';
require_once __DIR__ . '/../includes/analytics.php';
require_permission('orders.view');

handle_actions([
    'create_order' => ['orders.manage', function ($p) {
        $branch = input_int($p, 'branch_id');
        need(isset(branch_options()[$branch]), 'Choose a fulfilment location you have access to.');
        need(input_int($p, 'customer_id') > 0 || input($p, 'contact_name') !== '', 'Choose a customer or enter a contact name.');
        $type = input($p, 'fulfilment_type');
        need($type !== 'delivery' || input($p, 'delivery_address') !== '' || input_int($p, 'customer_id') > 0, 'Enter the delivery address.');
        $id = create_order(db(), ['channel' => input($p, 'channel'), 'customer_id' => input_int($p, 'customer_id'), 'fulfilment_type' => $type, 'branch_id' => $branch, 'pickup_branch_id' => $branch, 'payment_method' => input($p, 'payment_method', 'card'), 'paid' => !empty($p['paid']),
            'contact_name' => input($p, 'contact_name'), 'contact_phone' => input($p, 'contact_phone'), 'delivery_address' => input($p, 'delivery_address'), 'coupon' => input($p, 'coupon'), 'due_date' => input_date($p, 'due_date'), 'notes' => input($p, 'notes'), 'items' => posted_items($p)]);
        $o = rows('SELECT order_number, status FROM orders WHERE id = ?', [$id])[0];
        return [$o['order_number'] . ' created' . ($o['status'] === 'backordered' ? ' as a backorder (no stock at that location).' : ' and stock reserved.'), '/orders/view.php?id=' . $id];
    }],
]);

$status = input($_GET, 'status', 'open');
$channel = input($_GET, 'channel');
$q = input($_GET, 'q');
$where = '1=1' . branch_and('o'); $params = [];
if ($status === 'open') $where .= " AND o.status NOT IN ('delivered','collected','cancelled')";
elseif ($status === 'overdue') $where .= " AND o.due_date < CURDATE() AND o.status NOT IN ('delivered','collected','cancelled')";
elseif ($status !== 'all') { $where .= ' AND o.status = ?'; $params[] = $status; }
if (isset(order_channels()[$channel])) { $where .= ' AND o.channel = ?'; $params[] = $channel; }
if ($q !== '') { $where .= ' AND (o.order_number LIKE ? OR o.contact_name LIKE ? OR o.contact_phone LIKE ?)'; array_push($params, "%$q%", "%$q%", "%$q%"); }
$list = rows("SELECT o.*, b.name AS branch, (SELECT SUM(quantity) FROM order_items WHERE order_id = o.id) AS units FROM orders o JOIN branches b ON b.id = o.branch_id WHERE $where ORDER BY FIELD(o.status,'backordered','confirmed','picking','packed','ready_for_pickup','dispatched','delivered','collected','cancelled'), o.due_date, o.id DESC LIMIT 200", $params);
$count = fn(string $c) => (int) scalar("SELECT COUNT(*) FROM orders o WHERE $c" . branch_and('o'));

$pageTitle = 'Online Orders';
require __DIR__ . '/../includes/header.php';
page_header('Online orders', 'Orders from the website, WhatsApp, social media and marketplaces — from reservation to delivery.', ask_ai('Which orders are overdue or awaiting picking, and what should we do first?') . (can('orders.manage') ? '<button class="btn btn-primary" type="button" data-modal-open="#newOrder">' . icon('plus', 16) . ' New order</button>' : ''));
?>
<div class="grid grid-4 mb-4">
  <?= kpi('To pick', (string) $count("o.status IN ('confirmed','picking')"), 'package-search', 'blue', 'Confirmed and picking', '/orders/index.php?status=confirmed') ?>
  <?= kpi('Ready / packed', (string) $count("o.status IN ('packed','ready_for_pickup')"), 'package-check', 'purple', 'Waiting to leave or be collected', '/orders/index.php?status=packed') ?>
  <?= kpi('Overdue', (string) $count("o.due_date < CURDATE() AND o.status NOT IN ('delivered','collected','cancelled')"), 'alarm-clock', 'red', 'Past the promised date', '/orders/index.php?status=overdue') ?>
  <?= kpi('Backordered', (string) $count("o.status = 'backordered'"), 'hourglass', 'amber', 'Waiting for stock', '/orders/index.php?status=backordered') ?>
</div>
<div class="card flush">
  <form method="get" class="filter-bar" style="padding:16px 16px 0;">
    <div class="chip-group"><?php foreach (['open' => 'Open', 'confirmed' => 'Confirmed', 'picking' => 'Picking', 'packed' => 'Packed', 'dispatched' => 'Dispatched', 'ready_for_pickup' => 'Pickup', 'backordered' => 'Backordered', 'delivered' => 'Delivered', 'cancelled' => 'Cancelled', 'all' => 'All'] as $k => $l): ?><a class="chip <?= $status === $k ? 'active' : '' ?>" href="<?= e(query_with(['status' => $k])) ?>"><?= $l ?></a><?php endforeach; ?></div>
    <div class="range-inputs"><select class="form-control sm" name="channel" onchange="this.form.submit()"><option value="">All channels</option><?php foreach (order_channels() as $k => $l): ?><option value="<?= $k ?>" <?= $channel === $k ? 'selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select>
    <input type="hidden" name="status" value="<?= e($status) ?>"><input class="form-control sm" type="search" name="q" placeholder="Order, name or phone" value="<?= e($q) ?>"></div>
  </form>
  <?= data_table([
      'Order' => fn($o) => '<a class="link" href="' . e(app_url('/orders/view.php?id=' . $o['id'])) . '">' . e($o['order_number']) . '</a><div class="cell-sub">' . e(channel_label($o['channel'])) . '</div>',
      'Customer' => fn($o) => e($o['contact_name']) . '<div class="cell-sub">' . e($o['contact_phone']) . '</div>',
      'Fulfilment' => fn($o) => ($o['fulfilment_type'] === 'pickup' ? 'Store pickup' : 'Delivery') . '<div class="cell-sub">' . e($o['branch']) . '</div>',
      'Due' => fn($o) => '<span class="' . ($o['due_date'] < date('Y-m-d') && !in_array($o['status'], ['delivered', 'collected', 'cancelled']) ? 'text-error fw-700' : '') . '">' . e(fmt_date($o['due_date'])) . '</span>',
      '#Units' => fn($o) => (int) $o['units'],
      '#Total' => fn($o) => '<strong>' . format_money($o['total_amount']) . '</strong><div class="cell-sub">' . e(ucfirst($o['payment_status'])) . '</div>',
      'Status' => fn($o) => status_badge($o['status']),
  ], $list, 'No orders match', 'Change the filter, or create an order.', 'shopping-bag') ?>
</div>
<?php if (can('orders.manage')) {
    $custs = ['' => 'New / walk-in contact'] + db()->query("SELECT id, CONCAT(name, ' — ', COALESCE(phone,'')) FROM customers WHERE is_active = 1 ORDER BY name LIMIT 1000")->fetchAll(PDO::FETCH_KEY_PAIR);
    echo modal('newOrder', 'New customer order',
        '<div class="form-row">' . select_field('Channel', 'channel', order_channels()) . select_field('Fulfil from / pickup at', 'branch_id', branch_options(), current_branch_id() ?? 1) . select_field('Fulfilment', 'fulfilment_type', ['delivery' => 'Home delivery', 'pickup' => 'Click & collect']) . '</div>'
        . select_field('Customer', 'customer_id', $custs)
        . '<div class="form-row">' . field('Contact name', 'contact_name') . field('Phone', 'contact_phone') . '</div>' . field('Delivery address', 'delivery_address')
        . item_rows()
        . '<div class="form-row">' . select_field('Payment', 'payment_method', ['card' => 'Card', 'bank_transfer' => 'Bank transfer', 'mobile_wallet' => 'Mobile payment', 'cod' => 'Cash on delivery']) . field('Coupon code', 'coupon') . field('Promised date', 'due_date', 'date', date('Y-m-d', strtotime('+2 days'))) . '</div>'
        . '<label class="check mb-3"><input type="checkbox" name="paid" value="1"> Payment already received</label>' . field('Notes', 'notes'), 'create_order', 'Create order');
}
require __DIR__ . '/../includes/footer.php';
