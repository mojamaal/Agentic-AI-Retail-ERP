<?php
/**
 * Customer return processing. A return is created (pending or immediately
 * approved) by return_form.php and finalized here, so the same rules apply
 * whether a cashier with manager override or a manager later approves it.
 */

function return_reasons(): array
{
    return ['Defective / not working', 'Damaged item', 'Wrong item or size', 'Expired product', 'Not as described', 'Customer changed mind', 'Other'];
}

/** Condition of a returned item => [label, goes back on the shelf?] */
function return_conditions(): array
{
    return [
        'resellable'      => ['Good: back to saleable stock', true],
        'inspection'      => ['Needs inspection', false],
        'damaged'         => ['Damaged', false],
        'defective'       => ['Defective', false],
        'supplier_return' => ['Send back to supplier', false],
    ];
}

function refund_methods(): array
{
    return ['cash' => 'Cash', 'card' => 'Card reversal', 'bank_transfer' => 'Bank Transfer', 'mobile_wallet' => 'Mobile Payment', 'store_credit' => 'Credit to customer account'];
}

/** Quantities already returned or awaiting approval, per sale_item_id. */
function returned_quantities(PDO $pdo, int $saleId): array
{
    $s = $pdo->prepare(
        "SELECT ri.sale_item_id, SUM(ri.quantity) AS qty, SUM(ri.line_total) AS value
         FROM sale_return_items ri JOIN sale_returns r ON r.id = ri.return_id
         WHERE r.sale_id = :s AND r.status IN ('pending','processed') GROUP BY ri.sale_item_id"
    );
    $s->execute([':s' => $saleId]);
    $out = [];
    foreach ($s->fetchAll() as $r) { $out[(int) $r['sale_item_id']] = ['qty' => (int) $r['qty'], 'value' => (float) $r['value']]; }
    return $out;
}

/**
 * Finalize an approved return: restock (saleable or damaged bucket), refund to
 * the customer's account when chosen, update the original sale, and stamp the
 * approver. Runs inside the caller's transaction.
 */
function process_sale_return(PDO $pdo, int $returnId, int $approverId): void
{
    $r = $pdo->prepare("SELECT * FROM sale_returns WHERE id = :id FOR UPDATE");
    $r->execute([':id' => $returnId]);
    $ret = $r->fetch();
    if (!$ret || $ret['status'] !== 'pending') throw new RuntimeException('This return is no longer pending.');

    $items = $pdo->prepare('SELECT * FROM sale_return_items WHERE return_id = :id');
    $items->execute([':id' => $returnId]);
    foreach ($items->fetchAll() as $it) {
        $pdo->prepare('UPDATE sale_items SET returned_qty = returned_qty + :q WHERE id = :id')->execute([':q' => $it['quantity'], ':id' => $it['sale_item_id']]);
        if (!(return_conditions()[$it['item_condition']][1] ?? false)) {
            // Held out of saleable stock until someone inspects it.
            $disposition = $it['item_condition'] === 'inspection' ? 'pending' : $it['item_condition'];
            $pdo->prepare('INSERT INTO return_inspections (return_id, variant_id, branch_id, quantity, disposition) VALUES (?,?,?,?,?)')
                ->execute([$returnId, $it['variant_id'], $ret['branch_id'], $it['quantity'], $disposition]);
            apply_stock_change($pdo, (int) $it['variant_id'], (int) $it['quantity'], 'return_damaged', 'sale_return', $returnId, 'Damaged return ' . $ret['return_number'] . ' — held out of saleable stock', 'damaged', (int) $ret['branch_id']);
        } else {
            apply_stock_change($pdo, (int) $it['variant_id'], (int) $it['quantity'], 'sale_return', 'sale_return', $returnId, 'Customer return ' . $ret['return_number'], 'saleable', (int) $ret['branch_id']);
        }
    }

    // Take back loyalty points earned on the refunded value (never below zero).
    if ($ret['customer_id']) {
        $pts = (int) floor((float) $ret['total_amount'] / max(1, (float) setting('loyalty_spend_per_point', '1000')));
        $h = $pdo->prepare('SELECT loyalty_points, loyalty_member FROM customers WHERE id = ?'); $h->execute([$ret['customer_id']]); $c = $h->fetch();
        if ($c && $c['loyalty_member'] && ($pts = min($pts, (int) $c['loyalty_points'])) > 0) {
            require_once __DIR__ . '/commerce.php';
            loyalty_change($pdo, (int) $ret['customer_id'], -$pts, 'adjust', (int) $ret['sale_id'], 'Return ' . $ret['return_number']);
        }
    }

    if ($ret['return_type'] === 'refund' && $ret['refund_method'] === 'store_credit' && $ret['customer_id']) {
        $c = $pdo->prepare('SELECT credit_balance FROM customers WHERE id = :id FOR UPDATE');
        $c->execute([':id' => $ret['customer_id']]);
        $newBal = (float) $c->fetchColumn() - (float) $ret['total_amount'];
        $pdo->prepare('UPDATE customers SET credit_balance = :b WHERE id = :id')->execute([':b' => $newBal, ':id' => $ret['customer_id']]);
        $pdo->prepare("INSERT INTO customer_ledger (customer_id, branch_id, sale_id, type, amount, balance_after, note, created_by) VALUES (:c,:br,:s,'refund',:a,:b,:n,:u)")
            ->execute([':c' => $ret['customer_id'], ':br' => $ret['branch_id'], ':s' => $ret['sale_id'], ':a' => -(float) $ret['total_amount'], ':b' => $newBal, ':n' => 'Return ' . $ret['return_number'], ':u' => $approverId]);
    }

    $left = $pdo->prepare('SELECT COALESCE(SUM(quantity - returned_qty),0) FROM sale_items WHERE sale_id = :s');
    $left->execute([':s' => $ret['sale_id']]);
    $newStatus = (int) $left->fetchColumn() <= 0 ? 'refunded' : 'partially_refunded';
    $pdo->prepare("UPDATE sales SET status = :st WHERE id = :id AND status IN ('completed','partially_refunded')")->execute([':st' => $newStatus, ':id' => $ret['sale_id']]);

    $pdo->prepare("UPDATE sale_returns SET status = 'processed', approved_by = :a, approved_at = NOW() WHERE id = :id")->execute([':a' => $approverId, ':id' => $returnId]);
}

/**
 * Record a return request that waits for approval (used by customer service and the AI agent).
 * @param array<int,array{qty:int,condition:string}> $pick keyed by sale_item_id. Inside a transaction.
 */
function create_pending_return(PDO $pdo, array $sale, array $pick, string $reason, string $refundMethod, int $branchId): int
{
    $it = $pdo->prepare('SELECT * FROM sale_items WHERE sale_id = ?');
    $it->execute([$sale['id']]);
    $already = returned_quantities($pdo, (int) $sale['id']);
    $lines = [];
    $total = $tax = $cost = 0.0;
    foreach ($it->fetchAll() as $row) {
        $q = (int) ($pick[$row['id']]['qty'] ?? 0);
        if ($q <= 0) continue;
        $left = (int) $row['quantity'] - ($already[(int) $row['id']]['qty'] ?? 0);
        if ($q > $left) throw new RuntimeException('Only ' . $left . ' unit(s) of that line can still be returned.');
        $value = $q === $left ? round((float) $row['line_total'] - ($already[(int) $row['id']]['value'] ?? 0), 2) : round((float) $row['line_total'] / (int) $row['quantity'] * $q, 2);
        $lt = round((float) $row['tax_amount'] / max(1, (int) $row['quantity']) * $q, 2);
        $cond = isset(return_conditions()[$pick[$row['id']]['condition'] ?? '']) ? $pick[$row['id']]['condition'] : 'inspection';
        $lines[] = [$row['id'], $row['variant_id'], $q, $row['unit_price'], $row['unit_cost'], $lt, $value, $cond];
        $total += $value; $tax += $lt; $cost += $q * (float) $row['unit_cost'];
    }
    if (!$lines) throw new RuntimeException('Choose at least one item to return.');
    $number = next_document_number('RET', 'sale_returns', 'return_number', $branchId);
    $pdo->prepare("INSERT INTO sale_returns (sale_id, branch_id, customer_id, return_number, status, return_type, total_amount, tax_amount, cost_amount, refund_amount, refund_method, reason, created_by) VALUES (?,?,?,?,'pending','refund',?,?,?,?,?,?,?)")
        ->execute([$sale['id'], $branchId, $sale['customer_id'], $number, $total, $tax, $cost, $total, $refundMethod, mb_substr($reason, 0, 255), current_user()['id'] ?? null]);
    $id = (int) $pdo->lastInsertId();
    $ins = $pdo->prepare('INSERT INTO sale_return_items (return_id, sale_item_id, variant_id, quantity, unit_price, unit_cost, tax_amount, line_total, item_condition) VALUES (?,?,?,?,?,?,?,?,?)');
    foreach ($lines as $l) $ins->execute([$id, ...$l]);
    return $id;
}
