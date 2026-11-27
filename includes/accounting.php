<?php
/**
 * General ledger. Journal entries are derived from the operational records (sales,
 * returns, receipts, payments, expenses, payroll, assets ...), one entry per source
 * document (unique ref_type + ref_id), so syncing is safe to repeat at any time.
 * Double entry: every entry's debits equal its credits.
 */
require_once __DIR__ . '/functions.php';

function account_ids(): array
{
    static $m = null;
    return $m ??= db()->query('SELECT code, id FROM accounts')->fetchAll(PDO::FETCH_KEY_PAIR);
}

function gl_sync(): int
{
    $pdo = db();
    $A = array_map('intval', account_ids());
    if (!$A) return 0;
    $pdo->beginTransaction();
    try {
        // Cancelled sales and rejected documents leave the books.
        $pdo->exec("DELETE je FROM journal_entries je JOIN sales s ON s.id = je.ref_id WHERE je.ref_type = 'sale' AND s.status IN ('voided','cancelled','held')");
        $max = (int) $pdo->query('SELECT COALESCE(MAX(id),0) FROM journal_entries')->fetchColumn();
        $head = fn(string $type, string $select) => $pdo->exec("INSERT IGNORE INTO journal_entries (entry_date, ref_type, ref_id, memo, branch_id) SELECT $select");
        /** One side of the entries just created for $type. */
        $line = function (string $type, string $account, string $side, string $amountSql, string $join, string $where = '1=1') use ($pdo, $max) {
            $d = $side === 'dr' ? "ROUND($amountSql,2)" : '0';
            $c = $side === 'cr' ? "ROUND($amountSql,2)" : '0';
            $pdo->exec("INSERT INTO journal_lines (entry_id, account_id, debit, credit) SELECT je.id, $account, $d, $c FROM journal_entries je $join WHERE je.ref_type = '$type' AND je.id > $max AND ($where) AND ROUND($amountSql,2) <> 0");
        };
        $money = fn(string $col) => "(CASE WHEN $col = 'cash' THEN {$A['1000']} ELSE {$A['1010']} END)";

        // Sales
        $head('sale', "DATE(sale_date), 'sale', id, CONCAT('Sale ', invoice_number), branch_id FROM sales WHERE status IN " . SALE_COUNTED);
        $tender = "(CASE sp.method WHEN 'cash' THEN {$A['1000']} WHEN 'store_credit' THEN {$A['1100']} WHEN 'exchange' THEN {$A['2300']} WHEN 'loyalty' THEN {$A['2400']} ELSE {$A['1010']} END)";
        $line('sale', $tender, 'dr', 'sp.amount', 'JOIN sale_payments sp ON sp.sale_id = je.ref_id');
        $s = 'JOIN sales s ON s.id = je.ref_id';
        $line('sale', (string) $A['4000'], 'cr', 's.total_amount - s.tax_amount - s.delivery_fee', $s);
        $line('sale', (string) $A['4200'], 'cr', 's.delivery_fee', $s);
        $line('sale', (string) $A['2100'], 'cr', 's.tax_amount', $s);
        $cost = 'JOIN (SELECT sale_id, SUM(unit_cost * quantity) AS c FROM sale_items GROUP BY sale_id) x ON x.sale_id = je.ref_id';
        $line('sale', (string) $A['5000'], 'dr', 'x.c', $cost);
        $line('sale', (string) $A['1200'], 'cr', 'x.c', $cost);

        // Customer returns
        $head('sale_return', "DATE(COALESCE(approved_at, created_at)), 'sale_return', id, CONCAT('Return ', return_number), branch_id FROM sale_returns WHERE status = 'processed'");
        $r = 'JOIN sale_returns r ON r.id = je.ref_id';
        $line('sale_return', (string) $A['4100'], 'dr', 'r.total_amount - r.tax_amount', $r);
        $line('sale_return', (string) $A['2100'], 'dr', 'r.tax_amount', $r);
        $line('sale_return', "(CASE WHEN r.return_type = 'exchange' THEN {$A['2300']} WHEN r.refund_method = 'cash' THEN {$A['1000']} WHEN r.refund_method = 'store_credit' THEN {$A['1100']} ELSE {$A['1010']} END)", 'cr', 'r.total_amount', $r);
        $line('sale_return', (string) $A['1200'], 'dr', 'r.cost_amount', $r);
        $line('sale_return', (string) $A['5000'], 'cr', 'r.cost_amount', $r);

        // Goods received / returned to suppliers
        $head('grn', "received_date, 'grn', id, CONCAT('Goods received ', grn_number), branch_id FROM goods_received_notes");
        $line('grn', (string) $A['1200'], 'dr', 'g.total_amount', 'JOIN goods_received_notes g ON g.id = je.ref_id');
        $line('grn', (string) $A['2000'], 'cr', 'g.total_amount', 'JOIN goods_received_notes g ON g.id = je.ref_id');
        $head('purchase_return', "return_date, 'purchase_return', id, CONCAT('Supplier return ', return_number), branch_id FROM purchase_returns");
        $line('purchase_return', (string) $A['2000'], 'dr', 'p.total_amount', 'JOIN purchase_returns p ON p.id = je.ref_id');
        $line('purchase_return', (string) $A['1200'], 'cr', 'p.total_amount', 'JOIN purchase_returns p ON p.id = je.ref_id');
        $head('supplier_payment', "payment_date, 'supplier_payment', id, 'Supplier payment', branch_id FROM supplier_payments");
        $j = 'JOIN supplier_payments p ON p.id = je.ref_id';
        $line('supplier_payment', (string) $A['2000'], 'dr', 'p.amount', $j);
        $line('supplier_payment', $money('p.payment_method'), 'cr', 'p.amount', $j);

        // Expenses, customer receipts
        $head('expense', "expense_date, 'expense', id, LEFT(description,190), branch_id FROM expenses");
        $j = 'JOIN expenses x ON x.id = je.ref_id';
        $line('expense', (string) $A['6000'], 'dr', 'x.amount', $j);
        $line('expense', $money('x.payment_method'), 'cr', 'x.amount', $j);
        $head('receipt', "DATE(created_at), 'receipt', id, 'Customer payment', branch_id FROM customer_ledger WHERE type = 'payment_received'");
        $j = 'JOIN customer_ledger l ON l.id = je.ref_id';
        $line('receipt', $money("COALESCE(l.method,'cash')"), 'dr', 'ABS(l.amount)', $j);
        $line('receipt', (string) $A['1100'], 'cr', 'ABS(l.amount)', $j);

        // Cash/bank movements: transfers between accounts, owner injections and drawings
        $head('cash_txn', "txn_date, 'cash_txn', id, LEFT(COALESCE(note, type),190), branch_id FROM cash_transactions");
        $j = 'JOIN cash_transactions t ON t.id = je.ref_id';
        $line('cash_txn', "(CASE t.to_account WHEN 'cash' THEN {$A['1000']} WHEN 'bank' THEN {$A['1010']} ELSE {$A['3000']} END)", 'dr', 't.amount', $j);
        $line('cash_txn', "(CASE t.from_account WHEN 'cash' THEN {$A['1000']} WHEN 'bank' THEN {$A['1010']} ELSE {$A['3000']} END)", 'cr', 't.amount', $j);

        // Stock adjustments that change value
        $head('adjustment', "DATE(approved_at), 'adjustment', id, CONCAT('Stock adjustment ', adj_number), branch_id FROM stock_adjustments WHERE status = 'approved' AND value_change <> 0");
        $j = 'JOIN stock_adjustments a ON a.id = je.ref_id';
        $line('adjustment', "(CASE WHEN a.value_change < 0 THEN {$A['5100']} ELSE {$A['1200']} END)", 'dr', 'ABS(a.value_change)', $j);
        $line('adjustment', "(CASE WHEN a.value_change < 0 THEN {$A['1200']} ELSE {$A['5100']} END)", 'cr', 'ABS(a.value_change)', $j);

        // Payroll (when paid)
        $head('payroll', "paid_at, 'payroll', id, CONCAT('Payroll ', period), 1 FROM payroll_runs WHERE status = 'paid'");
        $j = 'JOIN payroll_runs p ON p.id = je.ref_id';
        $line('payroll', (string) $A['6100'], 'dr', 'p.total_gross + p.total_employer', $j);
        $line('payroll', (string) $A['1010'], 'cr', 'p.total_net', $j);
        $line('payroll', (string) $A['2200'], 'cr', 'p.total_gross + p.total_employer - p.total_net', $j);

        // Fixed assets and monthly straight-line depreciation
        $head('asset', "purchase_date, 'asset', id, CONCAT('Asset ', name), branch_id FROM fixed_assets");
        $line('asset', (string) $A['1500'], 'dr', 'f.cost', 'JOIN fixed_assets f ON f.id = je.ref_id');
        $line('asset', (string) $A['1010'], 'cr', 'f.cost', 'JOIN fixed_assets f ON f.id = je.ref_id');
        $dep = $pdo->prepare("INSERT IGNORE INTO journal_entries (entry_date, ref_type, ref_id, memo, branch_id) VALUES (?, 'depreciation', ?, ?, ?)");
        $depLine = $pdo->prepare('INSERT INTO journal_lines (entry_id, account_id, debit, credit) VALUES (?,?,?,?)');
        foreach ($pdo->query('SELECT * FROM fixed_assets')->fetchAll() as $f) {
            $monthly = round(((float) $f['cost'] - (float) $f['salvage_value']) / max(1, (int) $f['life_months']), 2);
            $m = new DateTime(date('Y-m-t', strtotime($f['purchase_date'])));
            for ($n = 1; $n <= (int) $f['life_months'] && $m < new DateTime('today') && $monthly > 0; $n++) {
                $dep->execute([$m->format('Y-m-d'), (int) $f['id'] * 1000 + $n, 'Depreciation ' . $f['name'], $f['branch_id']]);
                if ($dep->rowCount()) { $e = (int) $pdo->lastInsertId(); $depLine->execute([$e, $A['6200'], $monthly, 0]); $depLine->execute([$e, $A['1590'], 0, $monthly]); }
                $m->modify('last day of next month');
            }
        }

        // Cash drawer over / short
        $head('shift', "DATE(closed_at), 'shift', id, 'Cash drawer difference', branch_id FROM cash_shifts WHERE status = 'closed' AND difference <> 0");
        $j = 'JOIN cash_shifts c ON c.id = je.ref_id';
        $line('shift', "(CASE WHEN c.difference < 0 THEN {$A['6900']} ELSE {$A['1000']} END)", 'dr', 'ABS(c.difference)', $j);
        $line('shift', "(CASE WHEN c.difference < 0 THEN {$A['1000']} ELSE {$A['6900']} END)", 'cr', 'ABS(c.difference)', $j);

        $n = (int) $pdo->query("SELECT COUNT(*) FROM journal_entries WHERE id > $max")->fetchColumn();
        $pdo->commit();
        return $n;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

/** Balance per account up to $to (optionally from $from for income statements). */
function trial_balance(string $to, ?string $from = null): array
{
    $params = [$to];
    $cond = 'je.entry_date <= ?';
    if ($from) { $cond .= ' AND je.entry_date >= ?'; $params[] = $from; }
    $b = current_branch_id();
    if ($b !== null) $cond .= ' AND je.branch_id = ' . (int) $b;
    $s = db()->prepare("SELECT a.id, a.code, a.name, a.type, COALESCE(x.debit,0) AS debit, COALESCE(x.credit,0) AS credit
        FROM accounts a LEFT JOIN (SELECT l.account_id, SUM(l.debit) debit, SUM(l.credit) credit FROM journal_lines l JOIN journal_entries je ON je.id = l.entry_id WHERE $cond GROUP BY l.account_id) x ON x.account_id = a.id ORDER BY a.code");
    $s->execute($params);
    return $s->fetchAll();
}
