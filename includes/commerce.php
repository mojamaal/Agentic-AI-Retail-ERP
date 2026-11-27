<?php
/**
 * Omnichannel commerce engine: stock reservations, channel pricing, promotions,
 * loyalty, customer orders (reserve → pick → pack → dispatch/collect), cash shifts.
 * All stock changes still go through apply_stock_change().
 */
require_once __DIR__ . '/functions.php';

// ---------------------------------------------------------------------
// Reservations: available = physical - reserved
// ---------------------------------------------------------------------

function reserved_qty(int $variantId, int $branchId): int
{
    $s = db()->prepare("SELECT COALESCE(SUM(quantity),0) FROM stock_reservations WHERE variant_id = ? AND branch_id = ? AND status = 'active'");
    $s->execute([$variantId, $branchId]);
    return (int) $s->fetchColumn();
}

function physical_qty(int $variantId, int $branchId): int
{
    $s = db()->prepare('SELECT stock_qty FROM branch_stock WHERE variant_id = ? AND branch_id = ?');
    $s->execute([$variantId, $branchId]);
    return (int) $s->fetchColumn();
}

function available_qty(int $variantId, int $branchId): int
{
    return physical_qty($variantId, $branchId) - reserved_qty($variantId, $branchId);
}

/** Reserve stock for an order or approved transfer. Must run inside a transaction. */
function reserve_stock(PDO $pdo, int $variantId, int $branchId, int $qty, string $refType, int $refId): void
{
    ensure_branch_stock($pdo, $variantId, $branchId);
    $s = $pdo->prepare('SELECT stock_qty FROM branch_stock WHERE variant_id = ? AND branch_id = ? FOR UPDATE');
    $s->execute([$variantId, $branchId]);
    $free = (int) $s->fetchColumn() - reserved_qty($variantId, $branchId);
    if ($free < $qty) {
        throw new RuntimeException('Only ' . max(0, $free) . ' available to sell of ' . variant_name($variantId) . ' at ' . (branch_row($branchId)['name'] ?? 'that location') . '.');
    }
    $pdo->prepare('INSERT INTO stock_reservations (variant_id, branch_id, quantity, ref_type, ref_id) VALUES (?,?,?,?,?)')->execute([$variantId, $branchId, $qty, $refType, $refId]);
}

function close_reservations(PDO $pdo, string $refType, int $refId, string $status = 'released'): void
{
    $pdo->prepare("UPDATE stock_reservations SET status = ? WHERE ref_type = ? AND ref_id = ? AND status = 'active'")->execute([$status, $refType, $refId]);
}

function variant_name(int $variantId): string
{
    $s = db()->prepare("SELECT CONCAT(p.name, IF(v.variant_label IS NULL OR v.variant_label = '', '', CONCAT(' (', v.variant_label, ')'))) FROM product_variants v JOIN products p ON p.id = v.product_id WHERE v.id = ?");
    $s->execute([$variantId]);
    return (string) ($s->fetchColumn() ?: 'item #' . $variantId);
}

// ---------------------------------------------------------------------
// Pricing & promotions
// ---------------------------------------------------------------------

/** Standard branch price, overridden by the most specific active price rule (channel / branch / customer group). */
function effective_price(int $variantId, float $basePrice, int $branchId, string $channel = 'store', ?string $group = null): float
{
    $s = db()->prepare("SELECT price FROM price_rules WHERE variant_id = ? AND (branch_id IS NULL OR branch_id = ?) AND (channel IS NULL OR channel = ?) AND (customer_group IS NULL OR customer_group = ?)
        AND (start_date IS NULL OR start_date <= CURDATE()) AND (end_date IS NULL OR end_date >= CURDATE())
        ORDER BY (customer_group IS NOT NULL) DESC, (channel IS NOT NULL) DESC, (branch_id IS NOT NULL) DESC, id DESC LIMIT 1");
    $s->execute([$variantId, $branchId, $channel, $group ?? 'retail']);
    $p = $s->fetchColumn();
    return $p === false ? $basePrice : (float) $p;
}

/** Approved promotions running today, with their item/category targets. */
function active_promotions(int $branchId, string $channel, ?array $customer = null, ?string $coupon = null): array
{
    $s = db()->prepare("SELECT * FROM promotions WHERE status = 'active' AND start_date <= CURDATE() AND end_date >= CURDATE() AND (branch_id IS NULL OR branch_id = ?) AND (channel IS NULL OR channel = ?)");
    $s->execute([$branchId, $channel]);
    $out = [];
    foreach ($s->fetchAll() as $p) {
        if ($p['coupon_code'] && strcasecmp($p['coupon_code'], trim((string) $coupon)) !== 0) continue;
        if ((int) $p['loyalty_only'] && empty($customer['loyalty_member'])) continue;
        $it = db()->prepare('SELECT variant_id, category_id FROM promotion_items WHERE promotion_id = ?');
        $it->execute([$p['id']]);
        $rows = $it->fetchAll();
        $p['variants'] = array_filter(array_map(fn($r) => (int) $r['variant_id'], $rows));
        $p['categories'] = array_filter(array_map(fn($r) => (int) $r['category_id'], $rows));
        $out[] = $p;
    }
    return $out;
}

/** Category id plus its ancestors (a promotion on "Electronics" covers "Televisions"). */
function category_chain(?int $id): array
{
    static $parents = null;
    if ($parents === null) $parents = db()->query('SELECT id, parent_id FROM categories')->fetchAll(PDO::FETCH_KEY_PAIR);
    $chain = [];
    while ($id && !in_array($id, $chain, true)) { $chain[] = $id; $id = (int) ($parents[$id] ?? 0); }
    return $chain;
}

/**
 * Best single promotion per line (promotions never stack). A discount is capped so the
 * line never sells below cost + the minimum margin, unless the promotion is a free-item offer.
 * @param array $lines [['variant_id','qty','unit_price','unit_cost','category_id']]
 * @return array variant_id => ['discount' => float, 'promotion_id' => int, 'name' => string]
 */
function apply_promotions(array $lines, array $promos): array
{
    $out = [];
    $cartTotal = array_sum(array_map(fn($l) => $l['unit_price'] * $l['qty'], $lines));
    $minMargin = (float) setting('min_margin_pct', '15') / 100;
    foreach ($lines as $l) {
        $chain = category_chain((int) ($l['category_id'] ?? 0));
        foreach ($promos as $p) {
            if ($cartTotal < (float) $p['min_spend']) continue;
            $targeted = $p['variants'] || $p['categories'];
            if ($targeted && !in_array((int) $l['variant_id'], $p['variants'], true) && !array_intersect($chain, $p['categories'])) continue;
            $gross = $l['unit_price'] * $l['qty'];
            $d = 0.0;
            switch ($p['type']) {
                case 'percent': $d = $gross * (float) $p['value'] / 100; break;
                case 'fixed':   $d = (float) $p['value'] * $l['qty']; break;
                case 'bogo':    // buy X get Y free
                    $group = (int) $p['buy_qty'] + (int) $p['get_qty'];
                    if ($group > 0) $d = intdiv((int) $l['qty'], $group) * (int) $p['get_qty'] * $l['unit_price'];
                    break;
                case 'bundle':  // buy N for a fixed bundle price
                    $n = (int) $p['buy_qty'];
                    if ($n > 0) $d = max(0, intdiv((int) $l['qty'], $n) * ($n * $l['unit_price'] - (float) $p['value']));
                    break;
            }
            if (in_array($p['type'], ['percent', 'fixed'], true) && isset($l['unit_cost']) && $minMargin < 1) {
                $floor = $l['unit_cost'] / (1 - $minMargin) * $l['qty'];
                $d = min($d, max(0, $gross - $floor));
            }
            $d = round(min($d, $gross), 2);
            if ($d > ($out[$l['variant_id']]['discount'] ?? 0)) $out[$l['variant_id']] = ['discount' => $d, 'promotion_id' => (int) $p['id'], 'name' => $p['name']];
        }
    }
    return $out;
}

// ---------------------------------------------------------------------
// Loyalty
// ---------------------------------------------------------------------

function loyalty_change(PDO $pdo, int $customerId, int $points, string $type, ?int $saleId, string $note): int
{
    $s = $pdo->prepare('SELECT loyalty_points FROM customers WHERE id = ? FOR UPDATE');
    $s->execute([$customerId]);
    $bal = (int) $s->fetchColumn() + $points;
    if ($bal < 0) throw new RuntimeException('The customer does not have enough loyalty points.');
    $pdo->prepare('UPDATE customers SET loyalty_points = ? WHERE id = ?')->execute([$bal, $customerId]);
    $pdo->prepare('INSERT INTO loyalty_transactions (customer_id, type, points, balance_after, sale_id, note, created_by) VALUES (?,?,?,?,?,?,?)')
        ->execute([$customerId, $type, $points, $bal, $saleId, $note, current_user()['id'] ?? null]);
    return $bal;
}

/** Points earned on money actually paid (never on redeemed points). */
function loyalty_earn(PDO $pdo, array $customer, float $paid, int $saleId, string $ref): int
{
    if (setting('loyalty_enabled', '1') !== '1' || empty($customer['loyalty_member'])) return 0;
    $pts = (int) floor($paid / max(1, (float) setting('loyalty_spend_per_point', '1000')));
    if ($pts > 0) loyalty_change($pdo, (int) $customer['id'], $pts, 'earn', $saleId, 'Earned on ' . $ref);
    return $pts;
}

// ---------------------------------------------------------------------
// Customer orders (online store, WhatsApp, social, marketplace, phone)
// ---------------------------------------------------------------------

function order_channels(): array
{
    return ['online' => 'Online store', 'whatsapp' => 'WhatsApp', 'social' => 'Social media', 'marketplace' => 'Marketplace', 'phone' => 'Phone', 'app' => 'Mobile app'];
}

function channel_label(?string $c): string
{
    return $c === 'store' ? 'Physical store' : (order_channels()[$c] ?? ucfirst((string) $c));
}

function order_status_label(string $s): string
{
    return ['confirmed' => 'Confirmed', 'picking' => 'Picking', 'packed' => 'Packed', 'dispatched' => 'Dispatched', 'delivered' => 'Delivered', 'ready_for_pickup' => 'Ready for pickup', 'collected' => 'Collected', 'cancelled' => 'Cancelled', 'backordered' => 'Backordered'][$s] ?? ucfirst($s);
}

function order_event(PDO $pdo, int $orderId, string $status, ?string $note = null): void
{
    $pdo->prepare('INSERT INTO order_events (order_id, status, note, user_id) VALUES (?,?,?,?)')->execute([$orderId, $status, $note, current_user()['id'] ?? null]);
}

/**
 * Create an order and reserve stock at the fulfilling location. Quantities that cannot be
 * reserved become a linked backorder (partial fulfilment) when $allowBackorder.
 * @param array $data channel, customer_id, fulfilment_type, branch_id, pickup_branch_id, payment_method, paid, contact_*, delivery_address, coupon, due_date, notes, items[{variant_id,qty}]
 * Runs inside the caller's transaction. Returns the order id.
 */
function create_order(PDO $pdo, array $data, bool $allowBackorder = true): int
{
    $branchId = (int) $data['branch_id'];
    if (!branch_row($branchId)) throw new RuntimeException('Choose the location that will fulfil the order.');
    $channel = isset(order_channels()[$data['channel'] ?? '']) ? $data['channel'] : 'online';
    $type = ($data['fulfilment_type'] ?? '') === 'pickup' ? 'pickup' : 'delivery';
    $customer = null;
    if (!empty($data['customer_id'])) {
        $c = $pdo->prepare('SELECT * FROM customers WHERE id = ?'); $c->execute([(int) $data['customer_id']]); $customer = $c->fetch() ?: null;
    }
    $merged = [];
    foreach ($data['items'] ?? [] as $it) { $v = (int) ($it['variant_id'] ?? 0); $q = (int) ($it['qty'] ?? 0); if ($v && $q > 0) $merged[$v] = ($merged[$v] ?? 0) + $q; }
    if (!$merged) throw new RuntimeException('Add at least one product to the order.');
    $ph = implode(',', array_fill(0, count($merged), '?'));
    $s = $pdo->prepare("SELECT v.id, COALESCE(bs.price, v.price) AS price, COALESCE(bs.cost_price, v.cost_price) AS cost, p.tax_rate, p.category_id, p.status, v.is_active
        FROM product_variants v JOIN products p ON p.id = v.product_id LEFT JOIN branch_stock bs ON bs.variant_id = v.id AND bs.branch_id = $branchId WHERE v.id IN ($ph)");
    $s->execute(array_keys($merged));
    $cat = []; foreach ($s->fetchAll() as $r) $cat[(int) $r['id']] = $r;

    $now = []; $later = [];
    foreach ($merged as $vid => $qty) {
        if (!isset($cat[$vid]) || !$cat[$vid]['is_active'] || $cat[$vid]['status'] !== 'active') throw new RuntimeException(variant_name($vid) . ' is not available for sale.');
        $free = max(0, available_qty($vid, $branchId));
        if ($free >= $qty) $now[$vid] = $qty;
        elseif ($allowBackorder) { if ($free > 0) $now[$vid] = $free; $later[$vid] = $qty - $free; }
        else throw new RuntimeException('Only ' . $free . ' available of ' . variant_name($vid) . '.');
    }

    $make = function (array $items, string $status, ?int $parent, float $fee) use ($pdo, $data, $cat, $branchId, $channel, $type, $customer) {
        $inc = setting('prices_include_tax', '1') === '1';
        $lines = [];
        foreach ($items as $vid => $qty) $lines[] = ['variant_id' => $vid, 'qty' => $qty, 'unit_price' => effective_price($vid, (float) $cat[$vid]['price'], $branchId, $channel, $customer['customer_group'] ?? null), 'unit_cost' => (float) $cat[$vid]['cost'], 'category_id' => (int) $cat[$vid]['category_id']];
        $promo = apply_promotions($lines, active_promotions($branchId, $channel, $customer, $data['coupon'] ?? null));
        $sub = $disc = $tax = $total = 0.0;
        foreach ($lines as &$l) {
            $d = $promo[$l['variant_id']]['discount'] ?? 0;
            $net = round($l['unit_price'] * $l['qty'] - $d, 2);
            $rate = (float) $cat[$l['variant_id']]['tax_rate'];
            $t = $inc ? round($net - $net / (1 + $rate / 100), 2) : round($net * $rate / 100, 2);
            $l += ['disc' => $d, 'rate' => $rate, 'tax' => $t, 'total' => $inc ? $net : $net + $t, 'promo' => $promo[$l['variant_id']]['promotion_id'] ?? null];
            $sub += $l['unit_price'] * $l['qty']; $disc += $d; $tax += $t; $total += $l['total'];
        }
        unset($l);
        $number = next_document_number(setting('order_prefix', 'ORD'), 'orders', 'order_number', $branchId);
        $paid = !empty($data['paid']);
        $pdo->prepare('INSERT INTO orders (order_number, channel, customer_id, fulfilment_type, branch_id, pickup_branch_id, status, payment_status, payment_method, subtotal, discount_amount, tax_amount, delivery_fee, total_amount, coupon_code, contact_name, contact_phone, delivery_address, due_date, parent_order_id, notes, created_by)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')->execute([$number, $channel, $customer['id'] ?? null, $type, $branchId, $type === 'pickup' ? (int) ($data['pickup_branch_id'] ?: $branchId) : null, $status,
            $paid ? 'paid' : 'unpaid', $data['payment_method'] ?? 'cash', $sub, $disc, $tax, $fee, $total + $fee, ($data['coupon'] ?? '') ?: null,
            ($data['contact_name'] ?? '') ?: ($customer['name'] ?? 'Online customer'), ($data['contact_phone'] ?? '') ?: ($customer['phone'] ?? null), ($data['delivery_address'] ?? '') ?: ($customer['address'] ?? null),
            ($data['due_date'] ?? '') ?: date('Y-m-d', strtotime('+2 days')), $parent, ($data['notes'] ?? '') ?: null, current_user()['id'] ?? null]);
        $oid = (int) $pdo->lastInsertId();
        $ins = $pdo->prepare('INSERT INTO order_items (order_id, variant_id, quantity, unit_price, discount_amount, tax_rate, tax_amount, line_total, promotion_id) VALUES (?,?,?,?,?,?,?,?,?)');
        foreach ($lines as $l) {
            $ins->execute([$oid, $l['variant_id'], $l['qty'], $l['unit_price'], $l['disc'], $l['rate'], $l['tax'], $l['total'], $l['promo']]);
            if ($status !== 'backordered') reserve_stock($pdo, $l['variant_id'], $branchId, $l['qty'], 'order', $oid);
        }
        order_event($pdo, $oid, $status, $status === 'backordered' ? 'Waiting for stock' : 'Order confirmed, stock reserved');
        return $oid;
    };

    $fee = $type === 'delivery' ? (float) setting('delivery_fee', '750') : 0.0;
    if ($now) {
        $id = $make($now, 'confirmed', null, $fee);
        if ($later) $make($later, 'backordered', $id, 0);
        return $id;
    }
    return $make($later, 'backordered', null, $fee);
}

/** Next allowed steps for an order. */
function order_next_actions(array $o): array
{
    return match ($o['status']) {
        'confirmed' => ['start_picking' => 'Start picking', 'cancel' => 'Cancel order'],
        'picking' => ['pack' => 'Mark packed', 'cancel' => 'Cancel order'],
        'packed' => $o['fulfilment_type'] === 'pickup' ? ['ready' => 'Ready for pickup', 'cancel' => 'Cancel order'] : ['dispatch' => 'Dispatch', 'cancel' => 'Cancel order'],
        'ready_for_pickup' => ['collect' => 'Customer collected', 'cancel' => 'Cancel order'],
        'dispatched' => ['deliver' => 'Mark delivered'],
        'backordered' => ['release' => 'Stock arrived: confirm', 'cancel' => 'Cancel order'],
        default => [],
    };
}

/** Move an order along its lifecycle. Runs inside the caller's transaction. */
function order_transition(PDO $pdo, int $orderId, string $action, array $extra = []): string
{
    $s = $pdo->prepare('SELECT * FROM orders WHERE id = ? FOR UPDATE'); $s->execute([$orderId]);
    $o = $s->fetch();
    if (!$o) throw new RuntimeException('Order not found.');
    if (!isset(order_next_actions($o)[$action])) throw new RuntimeException('That step is not available for an order that is ' . strtolower(order_status_label($o['status'])) . '.');
    $items = $pdo->prepare('SELECT * FROM order_items WHERE order_id = ?'); $items->execute([$orderId]); $items = $items->fetchAll();
    $set = fn(string $st) => $pdo->prepare('UPDATE orders SET status = ? WHERE id = ?')->execute([$st, $orderId]);
    $note = $extra['note'] ?? null;
    switch ($action) {
        case 'start_picking': $set($new = 'picking'); break;
        case 'pack':
            $pdo->prepare('UPDATE order_items SET picked_qty = quantity WHERE order_id = ?')->execute([$orderId]);
            $set($new = 'packed'); break;
        case 'ready': $set($new = 'ready_for_pickup'); $note = $note ?: 'Customer notified';
            if ($o['contact_phone']) queue_message('sms', $o['contact_phone'], 'Order ready', 'Your order ' . $o['order_number'] . ' is ready for collection.', 'order', $orderId);
            break;
        case 'dispatch':
            order_complete_sale($pdo, $o, $items);   // goods leave the building: stock and revenue are recorded now
            $pdo->prepare('UPDATE orders SET status = ?, courier = ?, tracking_no = ? WHERE id = ?')->execute([$new = 'dispatched', ($extra['courier'] ?? '') ?: null, ($extra['tracking_no'] ?? '') ?: null, $orderId]);
            if ($o['contact_phone']) queue_message('sms', $o['contact_phone'], 'Order dispatched', 'Your order ' . $o['order_number'] . ' is on its way.' . (!empty($extra['tracking_no']) ? ' Tracking: ' . $extra['tracking_no'] : ''), 'order', $orderId);
            break;
        case 'collect':
            order_complete_sale($pdo, $o, $items);
            $set($new = 'collected'); break;
        case 'deliver':
            $pdo->prepare("UPDATE orders SET status = 'delivered', payment_status = 'paid' WHERE id = ?")->execute([$orderId]); $new = 'delivered';
            if ($o['contact_phone']) queue_message('sms', $o['contact_phone'], 'Order delivered', 'Your order ' . $o['order_number'] . ' was delivered. Thank you!', 'order', $orderId);
            break;
        case 'release':
            foreach ($items as $it) reserve_stock($pdo, (int) $it['variant_id'], (int) $o['branch_id'], (int) $it['quantity'], 'order', $orderId);
            $set($new = 'confirmed'); break;
        case 'cancel':
            close_reservations($pdo, 'order', $orderId);
            $pdo->prepare("UPDATE orders SET status = 'cancelled', payment_status = IF(payment_status = 'paid', 'refunded', payment_status) WHERE id = ?")->execute([$orderId]); $new = 'cancelled';
            break;
        default: throw new RuntimeException('Unknown step.');
    }
    order_event($pdo, $orderId, $new, $note);
    return $new;
}

/** Turn a dispatched/collected order into a sale: deducts reserved stock and records revenue + payment. */
function order_complete_sale(PDO $pdo, array $o, array $items): int
{
    if ($o['sale_id']) return (int) $o['sale_id'];
    $branch = (int) $o['branch_id'];
    close_reservations($pdo, 'order', (int) $o['id'], 'fulfilled');
    $inv = next_document_number(setting('invoice_prefix', 'INV'), 'sales', 'invoice_number', $branch);
    $uid = current_user()['id'] ?? $o['created_by'] ?? 1;
    $pdo->prepare("INSERT INTO sales (invoice_number, branch_id, customer_id, cashier_id, subtotal, discount_amount, tax_amount, total_amount, status, channel, order_id, delivery_fee, promo_discount, coupon_code, notes)
        VALUES (?,?,?,?,?,?,?,?,'completed',?,?,?,?,?,?)")->execute([$inv, $branch, $o['customer_id'], $uid, $o['subtotal'], $o['discount_amount'], $o['tax_amount'], $o['total_amount'], $o['channel'], $o['id'], $o['delivery_fee'], $o['discount_amount'], $o['coupon_code'], 'Order ' . $o['order_number']]);
    $saleId = (int) $pdo->lastInsertId();
    $ins = $pdo->prepare('INSERT INTO sale_items (sale_id, variant_id, quantity, unit_price, unit_cost, discount_amount, tax_rate, tax_amount, line_total, promotion_id) VALUES (?,?,?,?,?,?,?,?,?,?)');
    foreach ($items as $it) {
        $c = $pdo->prepare('SELECT COALESCE(bs.cost_price, v.cost_price) FROM product_variants v LEFT JOIN branch_stock bs ON bs.variant_id = v.id AND bs.branch_id = ? WHERE v.id = ?'); $c->execute([$branch, $it['variant_id']]);
        if (physical_qty((int) $it['variant_id'], $branch) < (int) $it['quantity']) throw new RuntimeException('Not enough physical stock of ' . variant_name((int) $it['variant_id']) . ' to fulfil this order.');
        $ins->execute([$saleId, $it['variant_id'], $it['quantity'], $it['unit_price'], (float) $c->fetchColumn(), $it['discount_amount'], $it['tax_rate'], $it['tax_amount'], $it['line_total'], $it['promotion_id']]);
        apply_stock_change($pdo, (int) $it['variant_id'], -(int) $it['quantity'], 'sale', 'sale', $saleId, 'Order ' . $o['order_number'], 'saleable', $branch);
    }
    $method = $o['payment_method'] === 'cod' ? 'cash' : $o['payment_method'];
    $pdo->prepare('INSERT INTO sale_payments (sale_id, method, amount, reference_no) VALUES (?,?,?,?)')->execute([$saleId, $method, $o['total_amount'], $o['order_number']]);
    if ($o['customer_id']) {
        $c = $pdo->prepare('SELECT * FROM customers WHERE id = ?'); $c->execute([$o['customer_id']]);
        if ($cust = $c->fetch()) loyalty_earn($pdo, $cust, (float) $o['total_amount'] - (float) $o['delivery_fee'], $saleId, $inv);
    }
    $pdo->prepare('UPDATE orders SET sale_id = ? WHERE id = ?')->execute([$saleId, $o['id']]);
    return $saleId;
}

/** Ways to get a product to a customer who wants it at (or near) a preferred location. */
function fulfilment_options(int $variantId, int $qty, int $preferredBranch): array
{
    $options = [];
    $pref = branch_row($preferredBranch);
    $free = available_qty($variantId, $preferredBranch);
    if ($free >= $qty) $options[] = ['type' => 'pickup', 'branch_id' => $preferredBranch, 'label' => 'Collect at ' . $pref['name'] . ' today', 'eta_days' => 0, 'available' => $free];
    foreach (branches_all() as $b) {
        $id = (int) $b['id'];
        if ($id === $preferredBranch || $b['type'] === 'online') continue;
        $f = available_qty($variantId, $id);
        if ($f < $qty) continue;
        $days = $b['type'] === 'warehouse' ? 1 : 2;
        $options[] = ['type' => 'transfer', 'branch_id' => $id, 'label' => 'Transfer from ' . $b['name'] . ' to ' . $pref['name'] . ', then collect', 'eta_days' => $days, 'available' => $f];
        $options[] = ['type' => 'delivery', 'branch_id' => $id, 'label' => 'Home delivery from ' . $b['name'], 'eta_days' => $days + ($b['type'] === 'warehouse' ? 0 : 1), 'available' => $f];
    }
    $s = db()->prepare("SELECT po.po_number, COALESCE(po.confirmed_date, po.expected_date) AS eta, SUM(i.quantity - i.received_qty) AS qty FROM purchase_order_items i JOIN purchase_orders po ON po.id = i.po_id
        WHERE i.variant_id = ? AND po.status IN ('ordered','partially_received') GROUP BY po.id HAVING qty > 0 ORDER BY eta LIMIT 3");
    $s->execute([$variantId]);
    foreach ($s->fetchAll() as $po) $options[] = ['type' => 'backorder', 'branch_id' => $preferredBranch, 'label' => 'Wait for supplier delivery ' . $po['po_number'] . ' (' . $po['qty'] . ' units)', 'eta_days' => max(1, (int) ceil((strtotime((string) $po['eta']) - time()) / 86400)), 'available' => (int) $po['qty']];
    usort($options, fn($a, $b) => $a['eta_days'] <=> $b['eta_days']);
    return $options;
}

// ---------------------------------------------------------------------
// Outbox (the approved communication channel). Messages are recorded here;
// e-mail is delivered when PHP mail is configured, otherwise staff send them.
// ---------------------------------------------------------------------

function queue_message(string $channel, string $to, string $subject, string $body, ?string $relType = null, ?int $relId = null): int
{
    db()->prepare('INSERT INTO outbox (channel, recipient, subject, body, related_type, related_id, created_by) VALUES (?,?,?,?,?,?,?)')
        ->execute([$channel, $to, mb_substr($subject, 0, 190), $body, $relType, $relId, current_user()['id'] ?? null]);
    return (int) db()->lastInsertId();
}

// ---------------------------------------------------------------------
// Cash drawer shifts
// ---------------------------------------------------------------------

function open_shift(?int $cashierId = null, ?int $branchId = null): ?array
{
    $s = db()->prepare("SELECT * FROM cash_shifts WHERE cashier_id = ? AND branch_id = ? AND status = 'open' ORDER BY id DESC LIMIT 1");
    $s->execute([$cashierId ?? current_user()['id'], $branchId ?? write_branch()]);
    return $s->fetch() ?: null;
}

/** Expected drawer cash = float + cash sales - cash refunds + paid in - paid out. */
function shift_expected(array $shift): array
{
    $id = (int) $shift['id'];
    $q = function (string $sql, array $p) { $s = db()->prepare($sql); $s->execute($p); return (float) $s->fetchColumn(); };
    $sales = $q("SELECT COALESCE(SUM(sp.amount),0) FROM sale_payments sp JOIN sales s ON s.id = sp.sale_id WHERE s.shift_id = ? AND sp.method = 'cash' AND s.status IN " . SALE_COUNTED, [$id]);
    $end = $shift['closed_at'] ?: date('Y-m-d H:i:s');
    $refunds = $q("SELECT COALESCE(SUM(refund_amount),0) FROM sale_returns WHERE branch_id = ? AND status = 'processed' AND refund_method = 'cash' AND COALESCE(approved_by, created_by) = ? AND COALESCE(approved_at, created_at) BETWEEN ? AND ?",
        [$shift['branch_id'], $shift['cashier_id'], $shift['opened_at'], $end]);
    $in = $q("SELECT COALESCE(SUM(amount),0) FROM shift_movements WHERE shift_id = ? AND type = 'paid_in'", [$id]);
    $out = $q("SELECT COALESCE(SUM(amount),0) FROM shift_movements WHERE shift_id = ? AND type = 'paid_out'", [$id]);
    return ['opening' => (float) $shift['opening_balance'], 'cash_sales' => $sales, 'cash_refunds' => $refunds, 'paid_in' => $in, 'paid_out' => $out,
        'expected' => round((float) $shift['opening_balance'] + $sales - $refunds + $in - $out, 2)];
}
