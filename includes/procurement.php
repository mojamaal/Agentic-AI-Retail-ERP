<?php
/**
 * Procurement: requisition → approval → purchase order → supplier communication,
 * supplier invoices (matched against goods received) and payments.
 */
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/commerce.php';

/**
 * @param array $items [['variant_id','qty','unit_cost'?]]
 * Runs inside the caller's transaction. Returns the requisition id.
 */
function create_requisition(PDO $pdo, int $branchId, ?int $supplierId, array $items, string $reason = '', string $explanation = '', string $source = 'manual', ?string $neededBy = null): int
{
    $lines = [];
    foreach ($items as $it) {
        $vid = (int) ($it['variant_id'] ?? 0); $q = (int) ($it['qty'] ?? 0);
        if (!$vid || $q <= 0) continue;
        $cost = isset($it['unit_cost']) && $it['unit_cost'] > 0 ? (float) $it['unit_cost'] : null;
        if ($cost === null) {
            $s = $pdo->prepare('SELECT COALESCE((SELECT unit_price FROM supplier_products WHERE variant_id = v.id AND supplier_id = ?), v.cost_price) FROM product_variants v WHERE v.id = ?');
            $s->execute([$supplierId, $vid]);
            $c = $s->fetchColumn();
            if ($c === false) throw new RuntimeException('A selected product no longer exists.');
            $cost = (float) $c;
        }
        $lines[] = [$vid, $q, $cost];
    }
    if (!$lines) throw new RuntimeException('Add at least one product and quantity.');
    $total = array_sum(array_map(fn($l) => $l[1] * $l[2], $lines));
    $number = next_document_number(setting('requisition_prefix', 'PR'), 'purchase_requisitions', 'pr_number', $branchId);
    $pdo->prepare('INSERT INTO purchase_requisitions (pr_number, branch_id, supplier_id, source, reason, explanation, needed_by, total_amount, requested_by) VALUES (?,?,?,?,?,?,?,?,?)')
        ->execute([$number, $branchId, $supplierId ?: null, $source, mb_substr($reason, 0, 255) ?: null, $explanation ?: null, $neededBy, $total, current_user()['id'] ?? null]);
    $id = (int) $pdo->lastInsertId();
    $ins = $pdo->prepare('INSERT INTO purchase_requisition_items (requisition_id, variant_id, quantity, unit_cost) VALUES (?,?,?,?)');
    foreach ($lines as $l) $ins->execute([$id, ...$l]);
    return $id;
}

/** Spend committed this month against the purchasing budget. */
function purchase_budget_status(): array
{
    $period = date('Y-m');
    $b = db()->prepare("SELECT amount FROM budgets WHERE period = ? AND category = 'purchasing'"); $b->execute([$period]);
    $budget = $b->fetchColumn();
    $budget = $budget === false ? (float) setting('purchase_budget_monthly', '25000000') : (float) $budget;
    $s = db()->prepare("SELECT COALESCE(SUM(total_amount),0) FROM purchase_orders WHERE status NOT IN ('draft','cancelled') AND order_date >= ?");
    $s->execute([$period . '-01']);
    $committed = (float) $s->fetchColumn();
    return ['period' => $period, 'budget' => $budget, 'committed' => $committed, 'remaining' => $budget - $committed];
}

/** Approve and (optionally) convert to a purchase order in one step. Inside a transaction. */
function approve_requisition(PDO $pdo, int $id, bool $convert = false): ?int
{
    $s = $pdo->prepare('SELECT * FROM purchase_requisitions WHERE id = ? FOR UPDATE'); $s->execute([$id]);
    $r = $s->fetch();
    if (!$r || $r['status'] !== 'pending') throw new RuntimeException('This requisition is no longer waiting for approval.');
    $pdo->prepare("UPDATE purchase_requisitions SET status = 'approved', approved_by = ?, approved_at = NOW() WHERE id = ?")->execute([current_user()['id'] ?? null, $id]);
    return $convert ? convert_requisition($pdo, $id) : null;
}

/** Approved requisition → formal purchase order. Inside a transaction. */
function convert_requisition(PDO $pdo, int $id): int
{
    $s = $pdo->prepare('SELECT * FROM purchase_requisitions WHERE id = ? FOR UPDATE'); $s->execute([$id]);
    $r = $s->fetch();
    if (!$r || $r['status'] !== 'approved') throw new RuntimeException('Only an approved requisition can become a purchase order.');
    if (!$r['supplier_id']) throw new RuntimeException('Choose a supplier on the requisition first.');
    $items = $pdo->prepare('SELECT * FROM purchase_requisition_items WHERE requisition_id = ?'); $items->execute([$id]); $items = $items->fetchAll();
    $lt = $pdo->prepare('SELECT lead_time_days FROM suppliers WHERE id = ?'); $lt->execute([$r['supplier_id']]);
    $expected = date('Y-m-d', strtotime('+' . max(1, (int) $lt->fetchColumn()) . ' days'));
    $number = next_document_number(setting('po_prefix', 'PO'), 'purchase_orders', 'po_number', (int) $r['branch_id']);
    $pdo->prepare("INSERT INTO purchase_orders (po_number, branch_id, supplier_id, status, order_date, expected_date, notes, subtotal, total_amount, created_by) VALUES (?,?,?,'ordered',CURDATE(),?,?,?,?,?)")
        ->execute([$number, $r['branch_id'], $r['supplier_id'], $expected, 'From requisition ' . $r['pr_number'], $r['total_amount'], $r['total_amount'], current_user()['id'] ?? null]);
    $poId = (int) $pdo->lastInsertId();
    $ins = $pdo->prepare('INSERT INTO purchase_order_items (po_id, variant_id, quantity, unit_cost) VALUES (?,?,?,?)');
    foreach ($items as $it) $ins->execute([$poId, $it['variant_id'], $it['quantity'], $it['unit_cost']]);
    $pdo->prepare("UPDATE purchase_requisitions SET status = 'converted', po_id = ? WHERE id = ?")->execute([$poId, $id]);
    return $poId;
}

/** Queue the purchase order to the supplier through the outbox. Returns the message id. */
function send_purchase_order(int $poId): int
{
    $s = db()->prepare('SELECT po.*, s.name AS supplier, s.email, s.contact_person, b.name AS branch FROM purchase_orders po JOIN suppliers s ON s.id = po.supplier_id JOIN branches b ON b.id = po.branch_id WHERE po.id = ?');
    $s->execute([$poId]);
    $po = $s->fetch();
    if (!$po) throw new RuntimeException('Purchase order not found.');
    if (!in_array($po['status'], ['ordered', 'partially_received'], true)) throw new RuntimeException('Place the order before sending it to the supplier.');
    if (!$po['email']) throw new RuntimeException('Add an e-mail address for ' . $po['supplier'] . ' first.');
    $it = db()->prepare('SELECT i.quantity, i.unit_cost, i.variant_id, v.sku, sp.supplier_sku FROM purchase_order_items i JOIN product_variants v ON v.id = i.variant_id LEFT JOIN supplier_products sp ON sp.variant_id = v.id AND sp.supplier_id = ? WHERE i.po_id = ?');
    $it->execute([$po['supplier_id'], $poId]);
    $lines = [];
    foreach ($it->fetchAll() as $r) $lines[] = sprintf('- %s [%s] x %d @ %s', variant_name((int) $r['variant_id']), $r['supplier_sku'] ?: $r['sku'], $r['quantity'], format_money($r['unit_cost']));
    $body = "Dear " . ($po['contact_person'] ?: $po['supplier']) . ",\n\nPlease supply the following against purchase order {$po['po_number']}:\n\n" . implode("\n", $lines)
        . "\n\nOrder total: " . format_money($po['total_amount']) . "\nDeliver to: {$po['branch']}\nRequired by: " . fmt_date($po['expected_date'])
        . "\n\nPlease confirm the quantities and delivery date.\n\n" . setting('store_name', APP_NAME) . "\n" . setting('store_phone');
    $mid = queue_message('email', $po['email'], 'Purchase order ' . $po['po_number'] . ' from ' . setting('store_name', APP_NAME), $body, 'purchase_order', $poId);
    db()->prepare('UPDATE purchase_orders SET sent_at = NOW() WHERE id = ?')->execute([$poId]);
    return $mid;
}

/** Record a supplier invoice and match it against what was actually received. */
function record_supplier_invoice(PDO $pdo, array $d): int
{
    $supplierId = (int) $d['supplier_id']; $amount = round((float) $d['amount'], 2);
    $number = trim((string) $d['invoice_number']);
    if (!$supplierId || $number === '' || $amount <= 0) throw new RuntimeException('Supplier, invoice number and amount are required.');
    $dup = $pdo->prepare('SELECT COUNT(*) FROM supplier_invoices WHERE supplier_id = ? AND invoice_number = ?'); $dup->execute([$supplierId, $number]);
    if ($dup->fetchColumn()) throw new RuntimeException('Invoice ' . $number . ' from this supplier is already recorded (possible duplicate).');
    $expected = null; $poId = !empty($d['po_id']) ? (int) $d['po_id'] : null; $branch = (int) ($d['branch_id'] ?: write_branch());
    if ($poId) {
        $p = $pdo->prepare('SELECT branch_id, supplier_id, total_amount FROM purchase_orders WHERE id = ?'); $p->execute([$poId]); $po = $p->fetch();
        if (!$po || (int) $po['supplier_id'] !== $supplierId) throw new RuntimeException('That purchase order belongs to a different supplier.');
        $branch = (int) $po['branch_id'];
        $g = $pdo->prepare('SELECT SUM(total_amount) FROM goods_received_notes WHERE po_id = ?'); $g->execute([$poId]);
        $expected = (float) ($g->fetchColumn() ?: $po['total_amount']);
    }
    $status = $expected !== null && abs($expected - $amount) > 0.5 ? 'disputed' : 'unpaid';
    $terms = $pdo->prepare('SELECT payment_terms_days FROM suppliers WHERE id = ?'); $terms->execute([$supplierId]);
    $date = ($d['invoice_date'] ?? '') ?: date('Y-m-d');
    $due = ($d['due_date'] ?? '') ?: date('Y-m-d', strtotime($date . ' +' . (int) $terms->fetchColumn() . ' days'));
    $pdo->prepare('INSERT INTO supplier_invoices (invoice_number, supplier_id, branch_id, po_id, grn_id, invoice_date, due_date, amount, expected_amount, status, note, created_by) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)')
        ->execute([$number, $supplierId, $branch, $poId, ($d['grn_id'] ?? null) ?: null, $date, $due, $amount, $expected, $status, ($d['note'] ?? '') ?: null, current_user()['id'] ?? null]);
    return (int) $pdo->lastInsertId();
}

/** Pay (part of) a supplier invoice; disputed invoices must be resolved first. Inside a transaction. */
function pay_supplier_invoice(PDO $pdo, int $invoiceId, float $amount, string $method, ?string $reference): void
{
    $s = $pdo->prepare('SELECT * FROM supplier_invoices WHERE id = ? FOR UPDATE'); $s->execute([$invoiceId]);
    $i = $s->fetch();
    if (!$i) throw new RuntimeException('Invoice not found.');
    if ($i['status'] === 'disputed') throw new RuntimeException('This invoice is disputed. Resolve the difference before paying it.');
    $left = round((float) $i['amount'] - (float) $i['paid_amount'], 2);
    if ($amount <= 0 || $amount > $left + 0.001) throw new RuntimeException('Enter an amount up to ' . format_money($left) . '.');
    if (!isset(money_methods()[$method])) throw new RuntimeException('Choose a payment method.');
    $pdo->prepare('INSERT INTO supplier_payments (supplier_id, branch_id, po_id, amount, payment_method, reference_no, payment_date, note, created_by) VALUES (?,?,?,?,?,?,CURDATE(),?,?)')
        ->execute([$i['supplier_id'], $i['branch_id'], $i['po_id'], $amount, $method, $reference ?: null, 'Invoice ' . $i['invoice_number'], current_user()['id'] ?? null]);
    supplier_balance_adjust($pdo, (int) $i['supplier_id'], (int) $i['branch_id'], -$amount);
    $paid = (float) $i['paid_amount'] + $amount;
    $pdo->prepare('UPDATE supplier_invoices SET paid_amount = ?, status = ? WHERE id = ?')->execute([$paid, $paid >= (float) $i['amount'] - 0.001 ? 'paid' : 'partial', $invoiceId]);
}
