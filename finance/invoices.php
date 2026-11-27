<?php
/** Supplier invoices matched against receipts, due dates, disputes and payments; purchasing budget. */
require_once __DIR__ . '/../includes/widgets.php';
require_once __DIR__ . '/../includes/analytics.php';
require_once __DIR__ . '/../includes/procurement.php';
require_permission('finance.view');

handle_actions([
    'record' => ['expenses.manage', function ($p) {
        $po = input_int($p, 'po_id');
        $sup = $po ? (int) scalar('SELECT supplier_id FROM purchase_orders WHERE id = ?', [$po]) : input_int($p, 'supplier_id');
        $id = record_supplier_invoice(db(), ['supplier_id' => $sup, 'po_id' => $po, 'invoice_number' => input($p, 'invoice_number'), 'amount' => input_float($p, 'amount'), 'invoice_date' => input_date($p, 'invoice_date'), 'due_date' => input_date($p, 'due_date'), 'note' => input($p, 'note'), 'branch_id' => current_branch_id() ?? (int) current_user()['branch_id']]);
        $i = rows('SELECT * FROM supplier_invoices WHERE id = ?', [$id])[0];
        return ['Invoice ' . $i['invoice_number'] . ' recorded' . ($i['status'] === 'disputed' ? ' — it differs from the goods received by ' . format_money($i['amount'] - $i['expected_amount']) . ' and is on hold.' : '.')];
    }],
    'pay' => ['suppliers.pay', function ($p) { $id = input_int($p, 'id'); $b = scalar('SELECT branch_id FROM supplier_invoices WHERE id = ?', [$id]); need((bool) $b, 'Invoice not found.'); assert_branch_access((int) $b); pay_supplier_invoice(db(), $id, input_float($p, 'amount'), input($p, 'method'), input($p, 'reference_no')); return ['Payment recorded.']; }],
    'resolve' => ['suppliers.pay', function ($p) {
        $i = rows("SELECT * FROM supplier_invoices WHERE id = ? AND status = 'disputed'", [input_int($p, 'id')])[0] ?? null; need((bool) $i, 'Not a disputed invoice.');
        $amt = input_float($p, 'amount'); $note = input($p, 'note'); need($amt > 0 && $note !== '', 'Enter the agreed amount and how it was resolved.');
        db()->prepare("UPDATE supplier_invoices SET amount = ?, status = 'unpaid', note = ? WHERE id = ?")->execute([$amt, mb_substr('Resolved: ' . $note . ' (was ' . format_money($i['amount']) . ')', 0, 255), $i['id']]);
        return ['Dispute on ' . $i['invoice_number'] . ' resolved at ' . format_money($amt) . '.'];
    }],
    'budget' => ['accounting.manage', function ($p) { $a = input_float($p, 'amount'); need($a > 0, 'Enter the budget.'); db()->prepare("INSERT INTO budgets (period, category, amount) VALUES (?, 'purchasing', ?) ON DUPLICATE KEY UPDATE amount = VALUES(amount)")->execute([date('Y-m'), $a]); return ['Purchasing budget for this month set to ' . format_money($a) . '.']; }],
]);

$f = input($_GET, 'status', 'open');
$where = ['open' => "i.status <> 'paid'", 'due' => "i.status <> 'paid' AND i.due_date <= CURDATE() + INTERVAL 7 DAY", 'disputed' => "i.status = 'disputed'", 'paid' => "i.status = 'paid'", 'all' => '1=1'][$f] ?? '1=1';
$list = rows("SELECT i.*, s.name AS supplier, po.po_number FROM supplier_invoices i JOIN suppliers s ON s.id = i.supplier_id LEFT JOIN purchase_orders po ON po.id = i.po_id WHERE $where" . branch_and('i') . ' ORDER BY i.due_date LIMIT 200');
$sum = fn(string $w) => (float) scalar("SELECT COALESCE(SUM(amount - paid_amount),0) FROM supplier_invoices i WHERE $w" . branch_and('i'));
$budget = purchase_budget_status();

$pageTitle = 'Supplier Invoices';
require __DIR__ . '/../includes/header.php';
page_header('Finance', 'Supplier invoices are matched to what was actually received; mismatches are held until resolved.', ask_ai('Which suppliers have invoices due within the next seven days, and are any disputed?') . (can('expenses.manage') ? '<button class="btn btn-primary" type="button" data-modal-open="#invModal">' . icon('plus', 16) . ' Record invoice</button>' : ''));
nav_finance();
echo '<div class="grid grid-4 mb-4">' . kpi('Outstanding', format_money_short($sum("i.status <> 'paid'")), 'file-clock', 'red') . kpi('Due in 7 days', format_money_short($sum("i.status <> 'paid' AND i.due_date <= CURDATE() + INTERVAL 7 DAY")), 'calendar-clock', 'amber', 'Includes overdue', '/finance/invoices.php?status=due')
    . kpi('Disputed', format_money_short($sum("i.status = 'disputed'")), 'alert-octagon', 'purple', 'On hold', '/finance/invoices.php?status=disputed') . kpi('Purchasing budget left', format_money_short($budget['remaining']), 'wallet', $budget['remaining'] < 0 ? 'red' : 'green', format_money_short($budget['committed']) . ' committed of ' . format_money_short($budget['budget'])) . '</div>';
echo '<div class="flex gap-2 flex-wrap mb-4"><div class="chip-group flex-1">'; foreach (['open' => 'Unpaid', 'due' => 'Due soon', 'disputed' => 'Disputed', 'paid' => 'Paid', 'all' => 'All'] as $k => $l) echo '<a class="chip ' . ($f === $k ? 'active' : '') . '" href="?status=' . $k . '">' . $l . '</a>'; echo '</div>' . (can('accounting.manage') ? '<button class="btn btn-secondary btn-sm" data-modal-open="#budgetModal">Set budget</button>' : '') . '</div>';
echo card('Invoices', data_table([
    'Invoice' => fn($i) => '<strong>' . e($i['invoice_number']) . '</strong><div class="cell-sub">' . e(fmt_date($i['invoice_date'])) . '</div>', 'Supplier' => fn($i) => e($i['supplier']), 'Purchase order' => fn($i) => $i['po_id'] ? '<a class="link" href="' . e(app_url('/purchase/order_view.php?id=' . $i['po_id'])) . '">' . e($i['po_number']) . '</a>' : '—',
    'Due' => fn($i) => '<span class="' . ($i['status'] !== 'paid' && $i['due_date'] < date('Y-m-d') ? 'text-error fw-700' : '') . '">' . e(fmt_date($i['due_date'])) . '</span>', '#Amount' => fn($i) => format_money($i['amount']) . ($i['status'] === 'disputed' ? '<div class="cell-sub text-error">Received ' . format_money($i['expected_amount']) . ' · diff ' . format_money($i['amount'] - $i['expected_amount']) . '</div>' : ''), '#Outstanding' => fn($i) => format_money($i['amount'] - $i['paid_amount']), 'Status' => fn($i) => status_badge($i['status']),
    '' => fn($i) => !can('suppliers.pay') || $i['status'] === 'paid' ? '' : ($i['status'] === 'disputed' ? '<button class="btn btn-secondary btn-sm" data-modal-open="#res' . (int) $i['id'] . '">Resolve</button>' . modal('res' . (int) $i['id'], 'Resolve ' . $i['invoice_number'], field('Agreed amount', 'amount', 'number', $i['expected_amount'], 'step="0.01" required') . field('How was it resolved?', 'note', 'text', '', 'required'), 'resolve', 'Resolve', ['id' => $i['id']])
        : '<button class="btn btn-primary btn-sm" data-modal-open="#pay' . (int) $i['id'] . '">Pay</button>' . modal('pay' . (int) $i['id'], 'Pay ' . $i['invoice_number'], field('Amount', 'amount', 'number', $i['amount'] - $i['paid_amount'], 'step="0.01" required') . select_field('Method', 'method', money_methods(), 'bank_transfer') . field('Reference', 'reference_no'), 'pay', 'Record payment', ['id' => $i['id']])),
], $list, 'No invoices here', '', 'file-check'));
if (can('expenses.manage')) {
    $pos = ['' => 'No purchase order'] + db()->query("SELECT po.id, CONCAT(po.po_number, ' — ', s.name, ' (', FORMAT(po.total_amount, 0), ')') FROM purchase_orders po JOIN suppliers s ON s.id = po.supplier_id WHERE po.status IN ('ordered','partially_received','received') AND NOT EXISTS (SELECT 1 FROM supplier_invoices i WHERE i.po_id = po.id) ORDER BY po.id DESC LIMIT 60")->fetchAll(PDO::FETCH_KEY_PAIR);
    echo modal('invModal', 'Record supplier invoice', select_field('Purchase order (used for matching)', 'po_id', $pos) . select_field('Supplier (when there is no order)', 'supplier_id', ['' => '—'] + db()->query('SELECT id, name FROM suppliers ORDER BY name')->fetchAll(PDO::FETCH_KEY_PAIR)) . '<div class="form-row">' . field('Invoice number', 'invoice_number', 'text', '', 'required') . field('Amount', 'amount', 'number', '', 'step="0.01" min="0.01" required') . '</div><div class="form-row">' . field('Invoice date', 'invoice_date', 'date', date('Y-m-d')) . field('Due date (blank = supplier terms)', 'due_date', 'date') . '</div>' . field('Note', 'note'), 'record', 'Record invoice');
}
echo modal('budgetModal', 'Purchasing budget for ' . date('F Y'), field('Amount', 'amount', 'number', $budget['budget'], 'step="1000" required'), 'budget', 'Save');
require __DIR__ . '/../includes/footer.php';
