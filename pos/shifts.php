<?php
/** Cashier shifts: opening float, cash movements, expected vs counted cash, store closing report. */
require_once __DIR__ . '/../includes/widgets.php';
require_once __DIR__ . '/../includes/analytics.php';
require_permission('pos.checkout');

$owns = fn(array $s) => (int) $s['cashier_id'] === (int) current_user()['id'] || can('sales.view_all') || can('sales.void');
handle_actions([
    'open' => ['pos.checkout', function ($p) {
        $br = write_branch(); need(!open_shift(null, $br), 'You already have an open shift.');
        $float = input_float($p, 'opening_balance', -1); need($float >= 0, 'Enter the opening float.');
        db()->prepare('INSERT INTO cash_shifts (cashier_id, branch_id, opening_balance) VALUES (?,?,?)')->execute([current_user()['id'], $br, $float]);
        return ['Shift opened with ' . format_money($float) . ' float.'];
    }],
    'move' => ['pos.checkout', function ($p) use ($owns) {
        $s = rows("SELECT * FROM cash_shifts WHERE id = ? AND status = 'open'", [input_int($p, 'shift_id')])[0] ?? null; need($s && $owns($s), 'That shift is not open.');
        assert_branch_access((int) $s['branch_id']);
        $amt = input_float($p, 'amount'); $reason = input($p, 'reason'); $type = input($p, 'type') === 'paid_in' ? 'paid_in' : 'paid_out'; need($amt > 0 && $reason !== '', 'Enter an amount and reason.');
        db()->prepare('INSERT INTO shift_movements (shift_id, type, amount, reason, created_by) VALUES (?,?,?,?,?)')->execute([$s['id'], $type, $amt, $reason, current_user()['id']]);
        return [($type === 'paid_in' ? 'Cash added: ' : 'Cash taken out: ') . format_money($amt) . '.'];
    }],
    'close' => ['pos.checkout', function ($p) use ($owns) {
        $s = rows("SELECT * FROM cash_shifts WHERE id = ? AND status = 'open' FOR UPDATE", [input_int($p, 'shift_id')])[0] ?? null; need($s && $owns($s), 'That shift is not open.');
        assert_branch_access((int) $s['branch_id']);
        $counted = input_float($p, 'closing_balance', -1); need($counted >= 0, 'Enter the cash counted in the drawer.');
        $x = shift_expected($s); $diff = round($counted - $x['expected'], 2);
        need(abs($diff) < 0.01 || input($p, 'note') !== '', 'There is a difference of ' . format_money($diff) . '. Add a note explaining it.');
        db()->prepare("UPDATE cash_shifts SET status = 'closed', closing_balance = ?, expected_cash = ?, difference = ?, note = ?, closed_at = NOW() WHERE id = ?")->execute([$counted, $x['expected'], $diff, input($p, 'note') ?: null, $s['id']]);
        return ['Shift closed. Difference: ' . format_money($diff) . '.', '/pos/shifts.php?report=' . $s['id']];
    }],
]);

$rid = input_int($_GET, 'report');
$all = can('sales.view_all') || can('sales.void');
$base = 'SELECT s.*, u.full_name, b.name AS branch FROM cash_shifts s JOIN users u ON u.id = s.cashier_id JOIN branches b ON b.id = s.branch_id WHERE 1=1' . branch_and('s') . ($all ? '' : ' AND s.cashier_id = ' . (int) current_user()['id']);
$open = rows("$base AND s.status = 'open' ORDER BY s.opened_at");
$closed = rows("$base AND s.status = 'closed' ORDER BY s.closed_at DESC LIMIT 60");

$pageTitle = 'Cash Shifts';
require __DIR__ . '/../includes/header.php';
$canOpen = current_branch_id() !== null && !open_shift();
page_header('Cash shifts', 'Open a drawer before selling, record cash in and out, then count it at closing.', ask_ai('How much cash should be in the drawer at the end of this shift?') . '<a class="btn btn-secondary" href="' . e(app_url('/pos/index.php')) . '">' . icon('scan-barcode', 16) . ' Back to POS</a>' . ($canOpen ? '<button class="btn btn-primary" type="button" data-modal-open="#openShift">' . icon('unlock', 16) . ' Open shift</button>' : ''));
if ($rid && ($s = rows("$base AND s.id = " . $rid)[0] ?? null)) {
    $x = shift_expected($s);
    $m = rows("SELECT sp.method, COUNT(DISTINCT sa.id) AS n, SUM(sp.amount) AS total FROM sale_payments sp JOIN sales sa ON sa.id = sp.sale_id WHERE sa.shift_id = ? AND sa.status IN " . SALE_COUNTED . ' GROUP BY sp.method', [$rid]);
    echo '<div class="card mb-4"><div class="card-head"><div><h3>Closing report · ' . e($s['full_name']) . ' · ' . e($s['branch']) . '</h3><div class="sub">' . e(fmt_datetime($s['opened_at'])) . ' – ' . e($s['closed_at'] ? fmt_datetime($s['closed_at']) : 'still open') . '</div></div><button class="btn btn-secondary btn-sm no-print" onclick="window.print()">' . icon('printer', 14) . ' Print</button></div><dl class="desc-list">'
        . '<dt>Opening float</dt><dd>' . format_money($x['opening']) . '</dd><dt>Cash sales</dt><dd>' . format_money($x['cash_sales']) . '</dd><dt>Cash refunds</dt><dd>− ' . format_money($x['cash_refunds']) . '</dd><dt>Paid in</dt><dd>' . format_money($x['paid_in']) . '</dd><dt>Paid out</dt><dd>− ' . format_money($x['paid_out']) . '</dd><dt>Expected in drawer</dt><dd><strong>' . format_money($x['expected']) . '</strong></dd>'
        . ($s['status'] === 'closed' ? '<dt>Counted</dt><dd>' . format_money($s['closing_balance']) . '</dd><dt>Difference</dt><dd class="' . ($s['difference'] < 0 ? 'text-error' : 'text-success') . '">' . format_money($s['difference']) . ($s['note'] ? ' · ' . e($s['note']) : '') . '</dd>' : '') . '</dl>'
        . data_table(['Payment method' => fn($r) => e(method_label($r['method'])), '#Sales' => fn($r) => (int) $r['n'], '#Total' => fn($r) => format_money($r['total'])], $m, 'No sales in this shift') . '</div>';
}
if (!$open) echo '<div class="card mb-4">' . empty_state('lock', 'No open shift', current_branch_id() === null ? 'Choose a branch in the top bar to open one.' : 'Open a shift to track the drawer.') . '</div>';
echo '<div class="grid grid-2 mb-4">';
foreach ($open as $s) {
    $x = shift_expected($s); $stale = substr($s['opened_at'], 0, 10) < date('Y-m-d');
    echo '<div class="card"><div class="card-head"><div><h3>' . e($s['full_name']) . '</h3><div class="sub">' . e($s['branch']) . ' · opened ' . e(fmt_datetime($s['opened_at'])) . '</div></div>' . ($stale ? '<span class="badge badge-error">Not reconciled</span>' : status_badge('open')) . '</div>'
        . '<div class="kpi-value">' . format_money($x['expected']) . '</div><div class="text-muted text-sm mb-3">Expected = float ' . format_money($x['opening']) . ' + cash sales ' . format_money($x['cash_sales']) . ' − refunds ' . format_money($x['cash_refunds']) . ' + in ' . format_money($x['paid_in']) . ' − out ' . format_money($x['paid_out']) . '</div>'
        . '<div class="flex gap-2 flex-wrap"><button class="btn btn-primary btn-sm" data-modal-open="#close' . (int) $s['id'] . '">Count &amp; close</button><button class="btn btn-secondary btn-sm" data-modal-open="#move' . (int) $s['id'] . '">Cash in / out</button><a class="btn btn-secondary btn-sm" href="?report=' . (int) $s['id'] . '">X report</a></div></div>';
    echo modal('close' . (int) $s['id'], 'Close shift — ' . $s['full_name'], field('Cash counted in the drawer', 'closing_balance', 'number', '', 'step="0.01" min="0" required') . field('Note (required if there is a difference)', 'note'), 'close', 'Close shift', ['shift_id' => $s['id']]);
    echo modal('move' . (int) $s['id'], 'Cash movement', select_field('Type', 'type', ['paid_out' => 'Paid out', 'paid_in' => 'Paid in']) . field('Amount', 'amount', 'number', '', 'step="0.01" min="0.01" required') . field('Reason', 'reason', 'text', '', 'required'), 'move', 'Record', ['shift_id' => $s['id']]);
}
echo '</div>';
echo card('Closed shifts', data_table(['Cashier' => fn($s) => e($s['full_name']) . '<div class="cell-sub">' . e($s['branch']) . '</div>', 'Closed' => fn($s) => e(fmt_datetime($s['closed_at'])), '#Expected' => fn($s) => format_money($s['expected_cash']), '#Counted' => fn($s) => format_money($s['closing_balance']), '#Difference' => fn($s) => '<span class="' . ($s['difference'] < 0 ? 'text-error fw-700' : '') . '">' . format_money($s['difference']) . '</span>', '' => fn($s) => '<a class="btn btn-secondary btn-sm" href="?report=' . (int) $s['id'] . '">Report</a>'], $closed, 'No closed shifts yet'));
echo modal('openShift', 'Open cash shift', field('Opening float', 'opening_balance', 'number', '25000', 'step="0.01" min="0" required'), 'open', 'Open shift');
require __DIR__ . '/../includes/footer.php';
