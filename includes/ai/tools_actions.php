<?php
/**
 * Action tools (included by ai_tools()). prepare() validates and describes the change;
 * run() performs it inside a transaction opened by the agent; undo() reverses it.
 * risk: low | medium | high. High-risk actions always wait for the user's approval.
 */

$act = function (string $name, string $agent, string|array $perm, string $risk, string $desc, array $params, callable $prepare, callable $run, ?callable $undo = null) use (&$tools) {
    $tools[$name] = ['kind' => 'action', 'agent' => $agent, 'perm' => $perm, 'risk' => $risk, 'desc' => $desc, 'params' => $params, 'prepare' => $prepare, 'run' => $run, 'undo' => $undo];
};
$plan = fn(string $title, array $lines, array $args, ?string $risk = null) => ['title' => $title, 'preview' => implode("\n", array_filter($lines)), 'args' => $args, 'risk' => $risk];
$done = fn(string $message, ?string $link = null, ?array $undo = null) => ['message' => $message, 'link' => $link ? app_url($link) : null, 'undo' => $undo];

// ---------------- Products ----------------
$act('create_product', 'operations', 'products.manage', 'medium', 'Create a new product as an unpublished DRAFT for review. Only include specifications the user provided or that appear in an uploaded document; never invent them.',
    ['name!' => ['string', 'Product name'], 'category!' => ['string', 'Category name'], 'price' => ['number', 'Selling price LKR'], 'cost_price' => ['number', 'Purchase cost LKR'], 'brand' => ['string', 'Brand'], 'description' => ['string', 'Description based only on supplied facts'], 'warranty_months' => ['integer', 'Warranty months'], 'sku' => ['string', 'SKU']],
    function (array $a) use ($plan) {
        $name = a_str($a, 'name'); if (mb_strlen($name) < 3) throw new ToolError('Give the product name.');
        if (scalar('SELECT COUNT(*) FROM products WHERE name = ?', [$name])) throw new ToolError('A product called "' . $name . '" already exists.');
        $c = find_one('categories', 'name', a_str($a, 'category'), 'category');
        $sku = strtoupper(a_str($a, 'sku'));
        if ($sku !== '' && !variant_code_available('sku', $sku)) throw new ToolError('SKU ' . $sku . ' is already used.');
        $price = max(0, a_num($a, 'price')); $cost = max(0, a_num($a, 'cost_price'));
        $args = ['name' => $name, 'category_id' => (int) $c['id'], 'price' => $price, 'cost_price' => $cost, 'brand' => a_str($a, 'brand'), 'description' => a_str($a, 'description'), 'warranty_months' => max(0, a_int($a, 'warranty_months')), 'sku' => $sku];
        return $plan("Create draft product “{$name}”", ["Category: {$c['name']}", $args['brand'] ? "Brand: {$args['brand']}" : '', 'Selling price: ' . ($price ? money($price) : 'to be set'), 'Cost: ' . ($cost ? money($cost) : 'to be set'), $args['warranty_months'] ? "Warranty: {$args['warranty_months']} months" : '', $args['description'] ? "Description: {$args['description']}" : 'Description: empty', 'Saved as **draft** — it cannot be sold until someone reviews and activates it.'], $args);
    },
    function (array $a) use ($done) {
        db()->prepare("INSERT INTO products (name, category_id, brand, description, warranty_months, status, created_by) VALUES (?,?,?,?,?,'draft',?)")->execute([$a['name'], $a['category_id'], $a['brand'] ?: null, $a['description'] ?: null, $a['warranty_months'], current_user()['id']]);
        $pid = (int) db()->lastInsertId();
        db()->prepare('INSERT INTO product_variants (product_id, sku, barcode, price, cost_price, reorder_level) VALUES (?,?,?,?,?,5)')->execute([$pid, $a['sku'] ?: generate_sku($a['name']), generate_barcode(), $a['price'], $a['cost_price']]);
        return $done('Draft product “' . $a['name'] . '” created. Review it and set the status to Active when it is correct.', '/inventory/product_view.php?id=' . $pid, ['product_id' => $pid]);
    },
    function (array $u) {
        if (scalar('SELECT COUNT(*) FROM sale_items si JOIN product_variants v ON v.id = si.variant_id WHERE v.product_id = ?', [$u['product_id']]) || scalar('SELECT COUNT(*) FROM stock_movements m JOIN product_variants v ON v.id = m.variant_id WHERE v.product_id = ?', [$u['product_id']])) throw new ToolError('This product already has stock history, so it cannot be removed.');
        db()->prepare('DELETE FROM products WHERE id = ?')->execute([$u['product_id']]);
    });

$act('update_product', 'operations', 'products.manage', 'low', 'Update a product description, brand, warranty or status (draft/active/discontinued).',
    ['product!' => ['string', 'Product name or SKU'], 'description' => ['string', 'New description'], 'brand' => ['string', 'Brand'], 'warranty_months' => ['integer', 'Warranty months'], 'warranty_terms' => ['string', 'Warranty terms'], 'status' => ['enum:draft|active|discontinued', 'Status']],
    function (array $a) use ($plan) {
        $v = find_variant(a_str($a, 'product'));
        $p = rows('SELECT * FROM products WHERE id = ?', [$v['product_id']])[0];
        $set = [];
        foreach (['description', 'brand', 'warranty_months', 'warranty_terms', 'status'] as $k) if (isset($a[$k]) && a_str($a, $k) !== '' && a_str($a, $k) !== (string) $p[$k]) $set[$k] = a_str($a, $k);
        if (!$set) throw new ToolError('There is nothing different to change.');
        $lines = []; foreach ($set as $k => $val) $lines[] = ucfirst(str_replace('_', ' ', $k)) . ': “' . mb_strimwidth((string) $p[$k], 0, 80, '…') . '” → “' . $val . '”';
        return $plan('Update ' . $p['name'], $lines, ['product_id' => (int) $p['id'], 'set' => $set, 'name' => $p['name']], isset($set['status']) ? 'medium' : 'low');
    },
    function (array $a) use ($done) {
        $old = rows('SELECT * FROM products WHERE id = ?', [$a['product_id']])[0];
        $cols = array_intersect(array_keys($a['set']), ['description', 'brand', 'warranty_months', 'warranty_terms', 'status']);
        db()->prepare('UPDATE products SET ' . implode(', ', array_map(fn($c) => "`$c` = ?", $cols)) . ' WHERE id = ?')->execute([...array_map(fn($c) => $a['set'][$c], $cols), $a['product_id']]);
        return $done($a['name'] . ' updated.', '/inventory/product_view.php?id=' . $a['product_id'], ['product_id' => $a['product_id'], 'old' => array_intersect_key($old, array_flip($cols))]);
    },
    function (array $u) {
        $cols = array_intersect(array_keys($u['old']), ['description', 'brand', 'warranty_months', 'warranty_terms', 'status']);
        db()->prepare('UPDATE products SET ' . implode(', ', array_map(fn($c) => "`$c` = ?", $cols)) . ' WHERE id = ?')->execute([...array_map(fn($c) => $u['old'][$c], $cols), $u['product_id']]);
    });

$act('set_price', 'pricing', 'products.manage', 'high', 'Change the selling price of a product at one branch or everywhere. Refused below the minimum margin.', ['product!' => ['string', 'Product'], 'price!' => ['number', 'New price LKR'], 'branch' => ['string', 'Branch; omit for all']],
    function (array $a) use ($plan) {
        $v = find_variant(a_str($a, 'product')); $price = round(a_num($a, 'price'), 2); $br = find_branch(a_str($a, 'branch'));
        if ($br !== null && !isset(accessible_branches()[$br])) throw new ToolError('You do not have access to that branch.');
        if ($br === null && !user_has_all_branches()) $br = (int) current_user()['branch_id'];
        $floor = (float) $v['cost_price'] / (1 - (float) setting('min_margin_pct', '15') / 100);
        if ($price <= 0 || $price < $floor - 0.01) throw new ToolError('That price is below the minimum margin of ' . setting('min_margin_pct', '15') . '% (lowest allowed: ' . money($floor) . ').');
        return $plan('Change price of ' . $v['product'], ['Where: ' . ($br ? branch_row($br)['name'] : 'all locations'), 'Price: ' . money($v['price']) . ' → ' . money($price), 'Margin after: ' . round(($price - $v['cost_price']) / $price * 100, 1) . '%'], ['variant_id' => (int) $v['variant_id'], 'price' => $price, 'branch' => $br, 'name' => $v['product']]);
    },
    function (array $a) use ($done) {
        $old = ['base' => scalar('SELECT price FROM product_variants WHERE id = ?', [$a['variant_id']]), 'rows' => rows('SELECT branch_id, price FROM branch_stock WHERE variant_id = ?', [$a['variant_id']])];
        if ($a['branch']) set_branch_price(db(), $a['variant_id'], $a['branch'], $a['price']);
        else { db()->prepare('UPDATE product_variants SET price = ? WHERE id = ?')->execute([$a['price'], $a['variant_id']]); db()->prepare('UPDATE branch_stock SET price = ? WHERE variant_id = ?')->execute([$a['price'], $a['variant_id']]); }
        return $done('Price of ' . $a['name'] . ' updated to ' . money($a['price']) . '.', null, ['variant_id' => $a['variant_id'], 'old' => $old]);
    },
    function (array $u) {
        db()->prepare('UPDATE product_variants SET price = ? WHERE id = ?')->execute([$u['old']['base'], $u['variant_id']]);
        foreach ($u['old']['rows'] as $r) db()->prepare('UPDATE branch_stock SET price = ? WHERE variant_id = ? AND branch_id = ?')->execute([$r['price'], $u['variant_id'], $r['branch_id']]);
    });

// ---------------- Procurement ----------------
$act('create_requisition', 'procurement', 'requisitions.create', 'medium', 'Create a purchase requisition (an internal request to buy, which a manager approves before it becomes a purchase order). Use the replenishment_plan first for quantity and supplier.',
    ['items!' => ['items', 'Products and quantities'], 'supplier' => ['string', 'Supplier; omit to use the recommended one'], 'branch' => ['string', 'Receiving location, usually the Central Warehouse'], 'reason' => ['string', 'Why it is needed']],
    function (array $a) use ($plan) {
        $items = item_lines($a); $br = a_str($a, 'branch') !== '' ? action_branch($a) : (user_has_all_branches() ? (find_branch('warehouse') ?? action_branch($a)) : action_branch($a));
        $why = '';
        if (a_str($a, 'supplier') !== '') $s = find_one('suppliers', 'name', a_str($a, 'supplier'), 'supplier');
        else { $p = replenishment_plan($items[0]['variant_id']); if (!$p || !$p['recommended']) throw new ToolError('Which supplier should this come from?'); $s = rows('SELECT * FROM suppliers WHERE id = ?', [$p['recommended']['supplier_id']])[0]; $why = $p['explanation']; }
        $lines = []; $total = 0;
        foreach ($items as &$it) { $c = (float) (scalar('SELECT unit_price FROM supplier_products WHERE supplier_id = ? AND variant_id = ?', [$s['id'], $it['variant_id']]) ?: scalar('SELECT cost_price FROM product_variants WHERE id = ?', [$it['variant_id']])); $it['unit_cost'] = $c; $total += $c * $it['qty']; $lines[] = "• {$it['qty']} × {$it['name']} @ " . money($c); }
        unset($it);
        $b = purchase_budget_status();
        return $plan('Purchase requisition for ' . $s['name'], ['Receive at: ' . branch_row($br)['name'], ...$lines, 'Total: **' . money($total) . '**', 'Budget left this month: ' . money($b['remaining']) . ($total > $b['remaining'] ? ' — ⚠️ over budget' : ''), $why, 'A manager must approve it before a purchase order is created.'],
            ['branch' => $br, 'supplier_id' => (int) $s['id'], 'items' => $items, 'reason' => a_str($a, 'reason', 'Replenishment'), 'explanation' => $why]);
    },
    function (array $a) use ($done) {
        $id = create_requisition(db(), $a['branch'], $a['supplier_id'], $a['items'], $a['reason'], $a['explanation'], 'ai');
        $n = scalar('SELECT pr_number FROM purchase_requisitions WHERE id = ?', [$id]);
        return $done("Requisition $n created and waiting for approval.", '/purchase/requisition_view.php?id=' . $id, ['requisition_id' => $id]);
    },
    function (array $u) {
        $s = db()->prepare("UPDATE purchase_requisitions SET status = 'rejected', rejected_reason = 'Undone from the AI assistant' WHERE id = ? AND status = 'pending'"); $s->execute([$u['requisition_id']]);
        if (!$s->rowCount()) throw new ToolError('The requisition has already been decided, so it cannot be undone.');
    });

$act('approve_requisition', 'procurement', 'requisitions.approve', 'high', 'Approve a pending requisition, create the purchase order and optionally send it to the supplier.', ['pr_number!' => ['string', 'Requisition number'], 'send_to_supplier' => ['boolean', 'E-mail the order to the supplier (default true)']],
    function (array $a) use ($plan) {
        $r = find_one('purchase_requisitions', 'pr_number', a_str($a, 'pr_number'), 'requisition');
        if ($r['status'] !== 'pending') throw new ToolError($r['pr_number'] . ' is already ' . $r['status'] . '.');
        assert_ai_branch((int) $r['branch_id']);
        $s = scalar('SELECT name FROM suppliers WHERE id = ?', [$r['supplier_id']]);
        $send = !isset($a['send_to_supplier']) || filter_var($a['send_to_supplier'], FILTER_VALIDATE_BOOL);
        return $plan('Approve ' . $r['pr_number'] . ' (' . money($r['total_amount']) . ')', ["Supplier: $s", 'A purchase order will be created and placed.', $send ? 'The order will be queued to the supplier by e-mail.' : 'It will not be sent automatically.', 'This commits money and cannot be undone here.'], ['id' => (int) $r['id'], 'send' => $send]);
    },
    function (array $a) use ($done) {
        $po = approve_requisition(db(), $a['id'], true);
        $n = scalar('SELECT po_number FROM purchase_orders WHERE id = ?', [$po]); $msg = "Approved. Purchase order $n created.";
        if ($a['send']) { try { send_purchase_order($po); $msg .= ' It is in the outbox for the supplier.'; } catch (RuntimeException $e) { $msg .= ' Not sent: ' . $e->getMessage(); } }
        return $done($msg, '/purchase/order_view.php?id=' . $po);
    });

$act('draft_supplier_message', 'procurement', 'purchase.manage', 'high', 'Write an e-mail to a supplier (price enquiry, delivery follow-up) and queue it in the outbox after approval.', ['supplier!' => ['string', 'Supplier'], 'subject!' => ['string', 'Subject'], 'message!' => ['string', 'Body text']],
    function (array $a) use ($plan) {
        $s = find_one('suppliers', 'name', a_str($a, 'supplier'), 'supplier');
        if (!$s['email']) throw new ToolError($s['name'] . ' has no e-mail address.');
        return $plan('E-mail ' . $s['name'], ['To: ' . $s['email'], 'Subject: ' . a_str($a, 'subject'), '', a_str($a, 'message')], ['to' => $s['email'], 'subject' => a_str($a, 'subject'), 'message' => a_str($a, 'message'), 'supplier_id' => (int) $s['id']]);
    },
    function (array $a) use ($done) { $id = queue_message('email', $a['to'], $a['subject'], $a['message'], 'supplier', $a['supplier_id']); return $done('Message queued in the outbox.', '/outbox.php', ['message_id' => $id]); },
    function (array $u) { db()->prepare("DELETE FROM outbox WHERE id = ? AND status = 'queued'")->execute([$u['message_id']]); });

// ---------------- Inventory / fulfilment ----------------
$act('create_transfer_request', 'inventory', 'transfers.manage', 'medium', 'Request a stock transfer between locations (no stock moves until it is approved and dispatched).', ['items!' => ['items', 'Products and quantities'], 'from_branch!' => ['string', 'Sending location'], 'to_branch!' => ['string', 'Receiving location'], 'note' => ['string', 'Note']],
    function (array $a) use ($plan) {
        $items = item_lines($a); $from = find_branch(a_str($a, 'from_branch')); $to = find_branch(a_str($a, 'to_branch'));
        if (!$from || !$to || $from === $to) throw new ToolError('Give two different locations.');
        if (!isset(accessible_branches()[$to]) && !isset(accessible_branches()[$from])) throw new ToolError('You can only request transfers involving your own branch.');
        $lines = [];
        foreach ($items as $it) { $f = available_qty($it['variant_id'], $from); if ($f < $it['qty']) throw new ToolError(branch_row($from)['name'] . " only has $f available of {$it['name']}."); $lines[] = "• {$it['qty']} × {$it['name']} ($f available)"; }
        return $plan('Transfer request: ' . branch_row($from)['name'] . ' → ' . branch_row($to)['name'], [...$lines, 'The sender approves and dispatches it; the receiver confirms what arrives.'], ['from' => $from, 'to' => $to, 'items' => $items, 'note' => a_str($a, 'note', 'Requested via AI assistant')]);
    },
    function (array $a) use ($done) {
        $id = request_stock_transfer(db(), $a['from'], $a['to'], $a['items'], $a['note']);
        return $done('Transfer ' . scalar('SELECT transfer_number FROM stock_transfers WHERE id = ?', [$id]) . ' requested.', '/inventory/transfer_view.php?id=' . $id, ['transfer_id' => $id]);
    },
    function (array $u) { $t = scalar('SELECT status FROM stock_transfers WHERE id = ?', [$u['transfer_id']]); if (!in_array($t, ['requested', 'approved'], true)) throw new ToolError('The goods have already moved.'); advance_transfer_request(db(), $u['transfer_id'], 'reject'); });

$act('arrange_fulfilment', 'order', 'orders.manage', 'medium', 'Fix an order that cannot be fulfilled from its current location: request a transfer to the pickup store, or ship the order from another location.', ['order_number!' => ['string', 'Order'], 'method!' => ['enum:transfer|deliver_from', 'transfer = move stock to the pickup store; deliver_from = home delivery from the source'], 'source_branch!' => ['string', 'Where the stock is']],
    function (array $a) use ($plan) {
        $o = find_one('orders', 'order_number', a_str($a, 'order_number'), 'order');
        if (!in_array($o['status'], ['confirmed', 'backordered', 'picking'], true)) throw new ToolError($o['order_number'] . ' is ' . order_status_label($o['status']) . ' and cannot be re-routed.');
        $src = find_branch(a_str($a, 'source_branch')); if (!$src) throw new ToolError('Which location should supply it?');
        $m = a_str($a, 'method') === 'deliver_from' ? 'deliver_from' : 'transfer';
        $dest = (int) ($o['pickup_branch_id'] ?: $o['branch_id']);
        $items = rows('SELECT variant_id, quantity AS qty FROM order_items WHERE order_id = ?', [$o['id']]);
        $lines = [];
        foreach ($items as $it) { $f = available_qty((int) $it['variant_id'], $src); if ($f < $it['qty']) throw new ToolError(branch_row($src)['name'] . " has only $f of " . variant_name((int) $it['variant_id']) . '.'); $lines[] = "• {$it['qty']} × " . variant_name((int) $it['variant_id']); }
        if ($m === 'transfer' && $src === $dest) throw new ToolError('The stock is already at the pickup store.');
        return $plan(($m === 'transfer' ? 'Transfer stock for ' : 'Deliver from ' . branch_row($src)['name'] . ': ') . $o['order_number'], [...$lines, $m === 'transfer' ? 'Request a transfer ' . branch_row($src)['name'] . ' → ' . branch_row($dest)['name'] . ' linked to the order.' : 'The order changes to home delivery from ' . branch_row($src)['name'] . ' and stock is reserved there. Confirm this choice with the customer.'], ['order_id' => (int) $o['id'], 'method' => $m, 'source' => $src, 'dest' => $dest, 'items' => $items]);
    },
    function (array $a) use ($done) {
        $o = rows('SELECT * FROM orders WHERE id = ? FOR UPDATE', [$a['order_id']])[0];
        if ($a['method'] === 'transfer') {
            $id = request_stock_transfer(db(), $a['source'], $a['dest'], $a['items'], 'For order ' . $o['order_number'], (int) $o['id']);
            order_event(db(), (int) $o['id'], $o['status'], 'Transfer requested from ' . branch_row($a['source'])['name']);
            return $done('Transfer requested for ' . $o['order_number'] . '.', '/inventory/transfer_view.php?id=' . $id, ['transfer_id' => $id]);
        }
        close_reservations(db(), 'order', (int) $o['id']);
        foreach ($a['items'] as $it) reserve_stock(db(), (int) $it['variant_id'], $a['source'], (int) $it['qty'], 'order', (int) $o['id']);
        db()->prepare("UPDATE orders SET branch_id = ?, fulfilment_type = 'delivery', pickup_branch_id = NULL, status = 'confirmed' WHERE id = ?")->execute([$a['source'], $o['id']]);
        order_event(db(), (int) $o['id'], 'confirmed', 'Re-routed: delivery from ' . branch_row($a['source'])['name']);
        return $done($o['order_number'] . ' will now be delivered from ' . branch_row($a['source'])['name'] . '.', '/orders/view.php?id=' . $o['id']);
    },
    function (array $u) { if (!empty($u['transfer_id'])) advance_transfer_request(db(), $u['transfer_id'], 'reject'); });

$act('update_order_status', 'order', 'orders.fulfil', 'medium', 'Move an order to its next step: start_picking, pack, ready, dispatch, collect, deliver, release (backorder) or cancel.', ['order_number!' => ['string', 'Order'], 'step!' => ['enum:start_picking|pack|ready|dispatch|collect|deliver|release|cancel', 'Next step']],
    function (array $a) use ($plan) {
        $o = find_one('orders', 'order_number', a_str($a, 'order_number'), 'order'); assert_ai_branch((int) $o['branch_id']);
        $step = a_str($a, 'step'); $next = order_next_actions($o);
        if (!isset($next[$step])) throw new ToolError($o['order_number'] . ' is ' . order_status_label($o['status']) . '. Possible: ' . (implode(', ', array_keys($next)) ?: 'nothing') . '.');
        if ($step === 'cancel' && !can('orders.manage')) throw new ToolError('You cannot cancel orders.');
        return $plan($next[$step] . ': ' . $o['order_number'], ['Customer: ' . $o['contact_name'], in_array($step, ['dispatch', 'collect']) ? 'Records the sale and deducts stock.' : '', in_array($step, ['ready', 'dispatch', 'deliver']) ? 'The customer is notified through the outbox.' : ''], ['order_id' => (int) $o['id'], 'step' => $step, 'number' => $o['order_number']], in_array($step, ['cancel', 'dispatch', 'collect'], true) ? 'high' : 'medium');
    },
    function (array $a) use ($done) { $s = order_transition(db(), $a['order_id'], $a['step']); return $done($a['number'] . ' is now ' . order_status_label($s) . '.', '/orders/view.php?id=' . $a['order_id']); });

$act('create_draft_sale', 'sales', 'pos.access', 'low', 'Prepare a draft invoice (held cart) that a cashier completes at the POS.', ['items!' => ['items', 'Products and quantities'], 'customer' => ['string', 'Customer name or phone'], 'branch' => ['string', 'Store']],
    function (array $a) use ($plan) {
        $items = item_lines($a); $br = action_branch($a); $c = null;
        if (a_str($a, 'customer') !== '') $c = rows('SELECT id, name FROM customers WHERE name LIKE ? OR phone = ? LIMIT 1', ['%' . a_str($a, 'customer') . '%', a_str($a, 'customer')])[0] ?? null;
        $total = 0; $lines = [];
        foreach ($items as &$it) { $p = effective_price($it['variant_id'], (float) scalar('SELECT COALESCE((SELECT price FROM branch_stock WHERE variant_id = v.id AND branch_id = ?), v.price) FROM product_variants v WHERE v.id = ?', [$br, $it['variant_id']]), $br); $it['price'] = $p; $total += $p * $it['qty']; $lines[] = "• {$it['qty']} × {$it['name']} @ " . money($p); }
        unset($it);
        return $plan('Draft invoice' . ($c ? ' for ' . $c['name'] : ''), [...$lines, 'Total: ' . money($total), 'Saved as a held sale at ' . branch_row($br)['name'] . '; no stock or money moves yet.'], ['branch' => $br, 'customer_id' => $c ? (int) $c['id'] : null, 'items' => $items, 'total' => $total]);
    },
    function (array $a) use ($done) {
        $n = next_document_number(setting('invoice_prefix', 'INV'), 'sales', 'invoice_number', $a['branch']);
        db()->prepare("INSERT INTO sales (invoice_number, branch_id, customer_id, cashier_id, subtotal, total_amount, status, notes) VALUES (?,?,?,?,?,?,'held','Prepared by AI assistant')")->execute([$n, $a['branch'], $a['customer_id'], current_user()['id'], $a['total'], $a['total']]);
        $id = (int) db()->lastInsertId();
        foreach ($a['items'] as $it) db()->prepare('INSERT INTO sale_items (sale_id, variant_id, quantity, unit_price, unit_cost, line_total) VALUES (?,?,?,?,(SELECT cost_price FROM product_variants WHERE id = ?),?)')->execute([$id, $it['variant_id'], $it['qty'], $it['price'], $it['variant_id'], $it['price'] * $it['qty']]);
        return $done("Draft invoice $n is waiting at the POS.", '/pos/index.php', ['sale_id' => $id]);
    },
    function (array $u) { db()->prepare("DELETE FROM sales WHERE id = ? AND status = 'held'")->execute([$u['sale_id']]); });

// ---------------- Pricing, marketing, customers ----------------
$act('create_promotion', 'pricing', 'promotions.manage', 'medium', 'Prepare a promotion that waits for approval. Percent discounts below the minimum margin are refused.', ['name!' => ['string', 'Name'], 'type!' => ['enum:percent|fixed|bogo|bundle', 'Type'], 'value' => ['number', 'Percent, LKR off per unit, or bundle price'], 'buy_qty' => ['integer', 'BOGO/bundle quantity'], 'get_qty' => ['integer', 'Free quantity'], 'products' => ['list', 'Product names/SKUs'], 'category' => ['string', 'Or a whole category'], 'start_date' => ['string', 'YYYY-MM-DD'], 'end_date' => ['string', 'YYYY-MM-DD'], 'channel' => ['string', 'store or online; omit for all'], 'coupon_code' => ['string', 'Coupon code'], 'loyalty_only' => ['boolean', 'Members only']],
    function (array $a) use ($plan) {
        $type = a_str($a, 'type', 'percent'); $val = a_num($a, 'value'); $buy = a_int($a, 'buy_qty'); $get = a_int($a, 'get_qty');
        if (!in_array($type, ['percent', 'fixed', 'bogo', 'bundle'], true)) throw new ToolError('Unknown promotion type.');
        if ($type === 'percent' && ($val <= 0 || $val >= 90)) throw new ToolError('Give a discount percentage between 1 and 89.');
        if ($type === 'bogo' && ($buy < 1 || $get < 1)) throw new ToolError('Give buy and free quantities.');
        if (in_array($type, ['fixed', 'bundle'], true) && $val <= 0) throw new ToolError('Give the amount.');
        $vars = []; foreach ((array) ($a['products'] ?? []) as $p) $vars[] = find_variant((string) $p);
        $cat = a_str($a, 'category') !== '' ? find_one('categories', 'name', a_str($a, 'category'), 'category') : null;
        if (!$vars && !$cat) throw new ToolError('Say which products or category the promotion covers.');
        $start = preg_match('/^\d{4}-\d{2}-\d{2}$/', a_str($a, 'start_date')) ? a_str($a, 'start_date') : date('Y-m-d');
        $end = preg_match('/^\d{4}-\d{2}-\d{2}$/', a_str($a, 'end_date')) ? a_str($a, 'end_date') : date('Y-m-d', strtotime("$start +14 days"));
        if ($end < $start) throw new ToolError('The end date is before the start date.');
        $min = (float) setting('min_margin_pct', '15'); $lines = [];
        foreach ($vars as $v) {
            if (in_array($type, ['percent', 'fixed'], true)) {
                $new = $type === 'percent' ? $v['price'] * (1 - $val / 100) : $v['price'] - $val;
                $m = $new > 0 ? ($new - $v['cost_price']) / $new * 100 : -100;
                if ($m < $min - 0.05) throw new ToolError(sprintf('%s would sell at %s, a %.1f%% margin — below the %s%% minimum. Use a smaller discount.', $v['product'], money($new), $m, $min));
                $lines[] = "• {$v['product']}: " . money($v['price']) . ' → ' . money($new) . (can('products.view_cost') ? sprintf(' (margin %.1f%%)', $m) : '');
            } else $lines[] = '• ' . $v['product'];
        }
        $label = ['percent' => "$val% off", 'fixed' => money($val) . ' off each', 'bogo' => "buy $buy get $get free", 'bundle' => "$buy for " . money($val)][$type];
        return $plan('Promotion: ' . a_str($a, 'name'), ["Offer: $label", $cat ? 'Category: ' . $cat['name'] . ' (discounts are capped at the minimum margin at checkout)' : '', ...$lines, "Runs $start to $end", 'Saved as **pending** — a manager approves it before it applies.'],
            ['name' => a_str($a, 'name', 'Promotion'), 'type' => $type, 'value' => $val, 'buy' => $buy, 'get' => $get, 'variants' => array_map(fn($v) => (int) $v['variant_id'], $vars), 'category_id' => $cat ? (int) $cat['id'] : null, 'start' => $start, 'end' => $end, 'channel' => a_str($a, 'channel') ?: null, 'coupon' => strtoupper(a_str($a, 'coupon_code')) ?: null, 'loyalty' => !empty($a['loyalty_only']) ? 1 : 0]);
    },
    function (array $a) use ($done) {
        db()->prepare("INSERT INTO promotions (name, type, value, buy_qty, get_qty, coupon_code, channel, loyalty_only, start_date, end_date, status, source, created_by) VALUES (?,?,?,?,?,?,?,?,?,?,'pending','ai',?)")
            ->execute([$a['name'], $a['type'], $a['value'], $a['buy'], $a['get'], $a['coupon'], $a['channel'], $a['loyalty'], $a['start'], $a['end'], current_user()['id']]);
        $id = (int) db()->lastInsertId();
        foreach ($a['variants'] as $v) db()->prepare('INSERT INTO promotion_items (promotion_id, variant_id) VALUES (?,?)')->execute([$id, $v]);
        if ($a['category_id']) db()->prepare('INSERT INTO promotion_items (promotion_id, category_id) VALUES (?,?)')->execute([$id, $a['category_id']]);
        return $done('Promotion “' . $a['name'] . '” prepared and waiting for approval.', '/promotions/index.php', ['promotion_id' => $id]);
    },
    function (array $u) { $s = db()->prepare("DELETE FROM promotions WHERE id = ? AND status = 'pending'"); $s->execute([$u['promotion_id']]); if (!$s->rowCount()) throw new ToolError('The promotion was already approved.'); });

$act('create_campaign', 'customer', 'marketing.manage', 'low', 'Prepare a customer campaign (draft). Marketing approves audience and message before anything is sent; only consenting customers are included.', ['name!' => ['string', 'Campaign name'], 'segment!' => ['enum:frequent|high_value|inactive|discount_sensitive|loyalty|category|cross_sell|all', 'Audience'], 'segment_param' => ['string', 'Category, or "A|B"'], 'channel' => ['enum:sms|email', 'Channel'], 'subject' => ['string', 'E-mail subject'], 'message!' => ['string', 'Message; {name} is replaced by the customer name']],
    function (array $a) use ($plan) {
        $seg = a_str($a, 'segment'); $param = a_str($a, 'segment_param') ?: null; $ch = a_str($a, 'channel', 'sms') === 'email' ? 'email' : 'sms';
        $aud = array_filter(customer_segment($seg, $param, 2000), fn($c) => $c['marketing_consent'] && ($ch === 'email' ? $c['email'] : $c['phone']));
        return $plan('Campaign draft: ' . a_str($a, 'name'), ['Audience: ' . (SEGMENTS[$seg] ?? $seg) . ($param ? " ($param)" : '') . ' — **' . count($aud) . ' consenting customer(s)**', 'Channel: ' . strtoupper($ch), '', a_str($a, 'message'), '', 'Nothing is sent until the campaign is approved.'],
            ['name' => a_str($a, 'name'), 'segment' => $seg, 'param' => $param, 'channel' => $ch, 'subject' => a_str($a, 'subject'), 'message' => a_str($a, 'message'), 'count' => count($aud)]);
    },
    function (array $a) use ($done) {
        db()->prepare("INSERT INTO campaigns (name, segment, segment_param, channel, subject, message, audience_count, source, created_by) VALUES (?,?,?,?,?,?,?,'ai',?)")->execute([$a['name'], $a['segment'], $a['param'], $a['channel'], $a['subject'] ?: null, $a['message'], $a['count'], current_user()['id']]);
        $id = (int) db()->lastInsertId();
        return $done('Campaign draft saved for review.', '/customers/campaigns.php', ['campaign_id' => $id]);
    },
    function (array $u) { db()->prepare("DELETE FROM campaigns WHERE id = ? AND status = 'draft'")->execute([$u['campaign_id']]); });

$act('create_customer', 'customer', 'customers.create', 'low', 'Create a customer record.', ['name!' => ['string', 'Full name'], 'phone!' => ['string', 'Phone'], 'email' => ['string', 'Email'], 'address' => ['string', 'Address']],
    function (array $a) use ($plan) {
        $n = a_str($a, 'name'); $p = a_str($a, 'phone');
        if ($n === '' || !preg_match('/^[0-9+ ()-]{7,20}$/', $p)) throw new ToolError('A name and a valid phone number are required.');
        if ($x = scalar('SELECT name FROM customers WHERE phone = ?', [$p])) throw new ToolError("Phone $p already belongs to $x.");
        return $plan('New customer ' . $n, ["Phone: $p", a_str($a, 'email') ? 'Email: ' . a_str($a, 'email') : '', 'Marketing consent: not given (ask the customer)'], ['name' => $n, 'phone' => $p, 'email' => a_str($a, 'email'), 'address' => a_str($a, 'address')]);
    },
    function (array $a) use ($done) { db()->prepare('INSERT INTO customers (name, phone, email, address, created_by) VALUES (?,?,?,?,?)')->execute([$a['name'], $a['phone'], $a['email'] ?: null, $a['address'] ?: null, current_user()['id']]); $id = (int) db()->lastInsertId(); return $done('Customer ' . $a['name'] . ' created.', '/customers/view.php?id=' . $id, ['customer_id' => $id]); },
    function (array $u) { if (scalar('SELECT COUNT(*) FROM sales WHERE customer_id = ?', [$u['customer_id']])) throw new ToolError('The customer already has sales.'); db()->prepare('DELETE FROM customers WHERE id = ?')->execute([$u['customer_id']]); });

$act('create_return_request', 'customer', 'returns.create', 'medium', 'Record a return request for an invoice. It waits for manager approval; no refund or stock change happens now.', ['invoice_number!' => ['string', 'Invoice'], 'items!' => ['items', 'Products, quantities and condition (resellable, inspection, damaged, defective, supplier_return)'], 'reason!' => ['string', 'Return reason'], 'refund_method' => ['enum:cash|card|bank_transfer|mobile_wallet|store_credit', 'Refund method']],
    function (array $a) use ($plan) {
        $s = find_one('sales', 'invoice_number', a_str($a, 'invoice_number'), 'sale'); assert_ai_branch((int) $s['branch_id']);
        if (!in_array($s['status'], ['completed', 'partially_refunded'], true)) throw new ToolError('That sale cannot be returned (' . $s['status'] . ').');
        $lines = rows('SELECT si.id, p.name, si.quantity, si.returned_qty FROM sale_items si JOIN product_variants v ON v.id = si.variant_id JOIN products p ON p.id = v.product_id WHERE si.sale_id = ?', [$s['id']]);
        $pick = []; $out = [];
        foreach ((array) ($a['items'] ?? []) as $it) {
            $it = (array) $it; $q = strtolower((string) ($it['product'] ?? ''));
            $m = array_values(array_filter($lines, fn($l) => $q === '' || str_contains(strtolower($l['name']), rtrim($q, 's')) || str_contains($q, strtolower($l['name']))));
            if (count($m) !== 1) throw new ToolError('Items on this invoice: ' . implode(', ', array_column($lines, 'name')) . '. Which one?');
            $qty = max(1, (int) ($it['quantity'] ?? 1)); $cond = isset(return_conditions()[$it['condition'] ?? '']) ? $it['condition'] : 'inspection';
            if ($qty > $m[0]['quantity'] - $m[0]['returned_qty']) throw new ToolError('Only ' . ($m[0]['quantity'] - $m[0]['returned_qty']) . ' of ' . $m[0]['name'] . ' can still be returned.');
            $pick[(int) $m[0]['id']] = ['qty' => $qty, 'condition' => $cond]; $out[] = "• $qty × {$m[0]['name']} — $cond";
        }
        if (!$pick) throw new ToolError('Which item is being returned?');
        $age = (int) floor((time() - strtotime($s['sale_date'])) / 86400); $win = (int) setting('return_window_days', '30');
        $method = a_str($a, 'refund_method', 'cash');
        return $plan('Return request for ' . $s['invoice_number'], [...$out, 'Reason: ' . a_str($a, 'reason'), "Bought $age days ago" . ($age > $win ? " — ⚠️ outside the $win-day window" : ''), 'Refund method: ' . (refund_methods()[$method] ?? 'Cash'), 'Waits for manager approval.'], ['sale_id' => (int) $s['id'], 'branch' => (int) $s['branch_id'], 'pick' => $pick, 'reason' => a_str($a, 'reason'), 'method' => isset(refund_methods()[$method]) ? $method : 'cash']);
    },
    function (array $a) use ($done) {
        $sale = rows('SELECT * FROM sales WHERE id = ? FOR UPDATE', [$a['sale_id']])[0];
        $id = create_pending_return(db(), $sale, $a['pick'], $a['reason'], $a['method'], $a['branch']);
        return $done('Return ' . scalar('SELECT return_number FROM sale_returns WHERE id = ?', [$id]) . ' created for approval.', '/pos/return_view.php?id=' . $id, ['return_id' => $id]);
    },
    function (array $u) { db()->prepare("UPDATE sale_returns SET status = 'rejected', rejected_reason = 'Undone from the AI assistant' WHERE id = ? AND status = 'pending'")->execute([$u['return_id']]); });

$act('create_support_ticket', 'customer', ['support.manage', 'support.view'], 'low', 'Open a customer service ticket (complaint, warranty, repair or enquiry).', ['subject!' => ['string', 'Subject'], 'description' => ['string', 'Details'], 'type' => ['enum:complaint|warranty|repair|enquiry', 'Type'], 'priority' => ['enum:low|normal|high|urgent', 'Priority'], 'customer' => ['string', 'Customer name or phone'], 'invoice_number' => ['string', 'Related invoice']],
    function (array $a) use ($plan) {
        $c = a_str($a, 'customer') !== '' ? (rows('SELECT id, name FROM customers WHERE name LIKE ? OR phone = ? LIMIT 1', ['%' . a_str($a, 'customer') . '%', a_str($a, 'customer')])[0] ?? null) : null;
        $sale = a_str($a, 'invoice_number') !== '' ? scalar('SELECT id FROM sales WHERE invoice_number = ?', [a_str($a, 'invoice_number')]) : null;
        $args = ['subject' => a_str($a, 'subject'), 'description' => a_str($a, 'description'), 'type' => a_str($a, 'type', 'complaint'), 'priority' => a_str($a, 'priority', 'normal'), 'customer_id' => $c['id'] ?? null, 'sale_id' => $sale ?: null, 'branch' => action_branch($a)];
        if ($args['subject'] === '') throw new ToolError('What is the ticket about?');
        return $plan('Service ticket: ' . $args['subject'], ['Type: ' . $args['type'] . ' · priority ' . $args['priority'], $c ? 'Customer: ' . $c['name'] : '', $args['description']], $args);
    },
    function (array $a) use ($done) {
        $n = next_document_number(setting('ticket_prefix', 'TKT'), 'support_tickets', 'ticket_number', $a['branch']);
        db()->prepare('INSERT INTO support_tickets (ticket_number, branch_id, customer_id, sale_id, type, priority, subject, description, due_date, created_by) VALUES (?,?,?,?,?,?,?,?,CURDATE() + INTERVAL 3 DAY,?)')->execute([$n, $a['branch'], $a['customer_id'], $a['sale_id'], $a['type'], $a['priority'], $a['subject'], $a['description'] ?: null, current_user()['id']]);
        $id = (int) db()->lastInsertId(); return $done("Ticket $n opened.", '/service/index.php?id=' . $id, ['ticket_id' => $id]);
    },
    function (array $u) { db()->prepare("DELETE FROM support_tickets WHERE id = ? AND status = 'open'")->execute([$u['ticket_id']]); });

// ---------------- Operations ----------------
$act('create_task', 'operations', 'ai.use', 'low', 'Create a task and optionally assign it to a staff member (by name) — e.g. assign a payment discrepancy to the finance officer.', ['title!' => ['string', 'Task'], 'detail' => ['string', 'Details'], 'assignee' => ['string', 'Staff name or role'], 'branch' => ['string', 'Branch'], 'due_date' => ['string', 'YYYY-MM-DD']],
    function (array $a) use ($plan) {
        $who = null; $q = a_str($a, 'assignee');
        if ($q !== '') { $who = rows('SELECT id, full_name FROM users WHERE is_active = 1 AND (full_name LIKE ? OR username = ? OR role = ?) ORDER BY id LIMIT 1', ["%$q%", $q, str_replace(' ', '_', strtolower(str_ireplace([' manager', ' officer'], '', $q)))])[0] ?? null; if (!$who) throw new ToolError('No staff member matches "' . $q . '".'); }
        $args = ['title' => a_str($a, 'title'), 'detail' => a_str($a, 'detail'), 'user' => $who['id'] ?? null, 'branch' => action_branch($a), 'due' => preg_match('/^\d{4}-\d{2}-\d{2}$/', a_str($a, 'due_date')) ? a_str($a, 'due_date') : date('Y-m-d', strtotime('+2 days'))];
        if ($args['title'] === '') throw new ToolError('What is the task?');
        return $plan('Task: ' . $args['title'], [$who ? 'Assign to: ' . $who['full_name'] : 'Unassigned', 'Due: ' . $args['due'], $args['detail']], $args);
    },
    function (array $a) use ($done) { db()->prepare("INSERT INTO tasks (branch_id, title, detail, assigned_to, due_date, source, created_by) VALUES (?,?,?,?,?,'ai',?)")->execute([$a['branch'], $a['title'], $a['detail'] ?: null, $a['user'], $a['due'], current_user()['id']]); $id = (int) db()->lastInsertId(); return $done('Task created.', '/tasks.php', ['task_id' => $id]); },
    function (array $u) { db()->prepare('DELETE FROM tasks WHERE id = ?')->execute([$u['task_id']]); });

$act('fill_staff_roster', 'operations', 'hr.manage', 'medium', 'Propose and add shifts to cover understaffed days using available employees.', ['from!' => ['string', 'YYYY-MM-DD'], 'to!' => ['string', 'YYYY-MM-DD'], 'branch' => ['string', 'Branch']],
    function (array $a) use ($plan) {
        [$f, $t] = period_args($a, 2); $gaps = staffing_gaps($f, $t, scope_branch($a)); $add = []; $lines = [];
        foreach ($gaps as $g) {
            $names = array_slice($g['available_staff'], 0, $g['required'] - $g['scheduled']);
            foreach ($names as $n) { $eid = (int) scalar('SELECT id FROM employees WHERE full_name = ? AND branch_id = ?', [$n, $g['branch_id']]); $add[] = [$eid, $g['branch_id'], $g['date']]; $lines[] = "• {$g['branch']} {$g['day']} {$g['date']}: $n"; }
            if (count($names) < $g['required'] - $g['scheduled']) $lines[] = "  ⚠️ {$g['branch']} {$g['date']} still short — nobody else is free";
        }
        if (!$add) throw new ToolError($gaps ? 'There are gaps but nobody is available to fill them.' : 'There are no staffing gaps in that period.');
        return $plan('Add ' . count($add) . ' shift(s) to the roster', [...$lines, 'Shifts 09:00–18:00.'], ['shifts' => $add]);
    },
    function (array $a) use ($done) {
        $ids = [];
        foreach ($a['shifts'] as [$e, $b, $d]) { $s = db()->prepare('INSERT IGNORE INTO roster (employee_id, branch_id, work_date) VALUES (?,?,?)'); $s->execute([$e, $b, $d]); if ($s->rowCount()) $ids[] = (int) db()->lastInsertId(); }
        return $done(count($ids) . ' shift(s) added to the roster.', '/hr/roster.php', ['roster_ids' => $ids]);
    },
    function (array $u) { foreach ($u['roster_ids'] as $id) db()->prepare('DELETE FROM roster WHERE id = ?')->execute([$id]); });

$act('remember', 'orchestrator', 'ai.use', 'low', 'Save a preference or fact the user asks you to remember for future conversations.', ['fact!' => ['string', 'What to remember']],
    function (array $a) use ($plan) { $f = a_str($a, 'fact'); if ($f === '') throw new ToolError('Nothing to remember.'); return $plan('Remember this', [$f], ['fact' => mb_substr($f, 0, 600)]); },
    function (array $a) use ($done) { require_once __DIR__ . '/memory.php'; $id = memory_remember((int) current_user()['id'], $a['fact']); return $done('I will remember that.', null, ['memory_id' => $id]); },
    function (array $u) { db()->prepare('DELETE FROM ai_memory WHERE id = ? AND user_id = ?')->execute([$u['memory_id'], current_user()['id']]); });

/** Staff tied to a branch may only act on that branch's records. */
if (!function_exists('assert_ai_branch')) {
    function assert_ai_branch(int $branchId): void
    {
        if (!user_has_all_branches() && !isset(accessible_branches()[$branchId])) throw new ToolError('That record belongs to another branch.');
    }
}
