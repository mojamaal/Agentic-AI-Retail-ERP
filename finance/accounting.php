<?php
/** Accounting: general ledger, trial balance, income statement, balance sheet, bank reconciliation, assets. */
require_once __DIR__ . '/../includes/widgets.php';
require_once __DIR__ . '/../includes/analytics.php';
require_once __DIR__ . '/../includes/accounting.php';
require_permission('accounting.view');

handle_actions([
    'account' => ['accounting.manage', function ($p) { $c = input($p, 'code'); $n = input($p, 'name'); $t = input($p, 'type'); need((bool) preg_match('/^\d{4}$/', $c) && $n !== '' && in_array($t, ['asset', 'liability', 'equity', 'income', 'expense'], true), 'Use a 4-digit code, a name and a type.'); need(!scalar('SELECT COUNT(*) FROM accounts WHERE code = ?', [$c]), 'That code is used.'); db()->prepare('INSERT INTO accounts (code, name, type) VALUES (?,?,?)')->execute([$c, $n, $t]); return ["Account $c added."]; }],
    'journal' => ['accounting.manage', function ($p) {
        $dr = input_int($p, 'debit_account'); $cr = input_int($p, 'credit_account'); $amt = input_float($p, 'amount'); $memo = input($p, 'memo'); $date = input_date($p, 'entry_date', date('Y-m-d'));
        need($dr && $cr && $dr !== $cr && $amt > 0 && $memo !== '', 'Choose two different accounts, an amount and a description.');
        $ref = (int) scalar("SELECT COALESCE(MAX(ref_id),0) + 1 FROM journal_entries WHERE ref_type = 'manual'");
        db()->prepare("INSERT INTO journal_entries (entry_date, ref_type, ref_id, memo, branch_id, created_by) VALUES (?,'manual',?,?,?,?)")->execute([$date, $ref, $memo, current_branch_id() ?? 1, current_user()['id']]);
        $e = (int) db()->lastInsertId(); $l = db()->prepare('INSERT INTO journal_lines (entry_id, account_id, debit, credit) VALUES (?,?,?,?)'); $l->execute([$e, $dr, $amt, 0]); $l->execute([$e, $cr, 0, $amt]);
        return ['Journal entry posted.'];
    }],
    'bank_import' => ['accounting.manage', function ($p) {
        $n = 0;
        foreach (preg_split('/\r?\n/', trim((string) ($p['csv'] ?? ''))) as $line) {
            $c = str_getcsv($line, ',', '"', '\\'); if (count($c) < 3 || !preg_match('/^\d{4}-\d{2}-\d{2}$/', trim($c[0])) || !is_numeric(trim($c[2]))) continue;
            db()->prepare('INSERT INTO bank_statement_lines (txn_date, description, amount) VALUES (?,?,?)')->execute([trim($c[0]), mb_substr(trim($c[1]), 0, 190), (float) $c[2]]); $n++;
        }
        need($n > 0, 'No valid lines. Use: YYYY-MM-DD,description,amount');
        return ["$n statement line(s) imported."];
    }],
    'reconcile' => ['accounting.manage', function ($p) {
        $line = rows('SELECT * FROM bank_statement_lines WHERE id = ? AND reconciled_at IS NULL', [input_int($p, 'id')])[0] ?? null; need((bool) $line, 'Already reconciled.');
        $ref = input($p, 'matched_ref'); need($ref !== '', 'Choose the matching ledger entry or type a reference.');
        db()->prepare('UPDATE bank_statement_lines SET matched_ref = ?, reconciled_at = NOW(), reconciled_by = ? WHERE id = ?')->execute([mb_substr($ref, 0, 60), current_user()['id'], $line['id']]);
        return ['Statement line reconciled.'];
    }],
    'asset' => ['accounting.manage', function ($p) {
        $n = input($p, 'name'); $cost = input_float($p, 'cost'); $life = input_int($p, 'life_months'); $date = input_date($p, 'purchase_date'); need($n !== '' && $cost > 0 && $life > 0 && $date, 'Name, date, cost and useful life are required.');
        db()->prepare('INSERT INTO fixed_assets (name, category, branch_id, purchase_date, cost, salvage_value, life_months) VALUES (?,?,?,?,?,?,?)')->execute([$n, input($p, 'category') ?: null, input_int($p, 'branch_id', 1), $date, $cost, max(0, input_float($p, 'salvage_value')), $life]);
        return ['Asset registered.'];
    }],
]);

gl_sync();
$tab = input($_GET, 'tab', 'statements');
$to = input_date($_GET, 'to', date('Y-m-d')); $from = input_date($_GET, 'from', date('Y-01-01'));
$pageTitle = 'Accounting';
require __DIR__ . '/../includes/header.php';
page_header('Accounting', 'Double-entry books built automatically from sales, purchases, payments, payroll and assets · ' . e(branch_scope_label()), ask_ai('Why did our gross profit change this month?'));
echo tab_bar(['statements' => ['Statements', 'scale'], 'trial' => ['Trial balance', 'list'], 'ledger' => ['General ledger', 'book-open'], 'accounts' => ['Chart of accounts', 'folder-tree'], 'bank' => ['Bank reconciliation', 'landmark'], 'assets' => ['Fixed assets', 'warehouse']], $tab);
$accounts = db()->query('SELECT id, CONCAT(code, " · ", name) FROM accounts ORDER BY code')->fetchAll(PDO::FETCH_KEY_PAIR);
$range = fn(bool $withFrom) => '<form method="get" class="card tight mb-4 filter-bar"><input type="hidden" name="tab" value="' . e($tab) . '"><div class="range-inputs">' . ($withFrom ? 'From <input class="form-control sm" type="date" name="from" value="' . e($from) . '">' : '') . ' to <input class="form-control sm" type="date" name="to" value="' . e($to) . '"><button class="btn btn-secondary btn-sm">Apply</button></div></form>';
$tbl = fn(array $list) => data_table(['Account' => fn($r) => e($r['name']), '#Amount' => fn($r) => $r['total'] ? '<strong>' . e($r['value']) . '</strong>' : e($r['value'])], $list);

if ($tab === 'statements') {
    echo $range(true);
    $pl = trial_balance($to, $from); $bs = trial_balance($to);
    $inc = []; $ti = $te = 0;
    foreach ($pl as $a) if (in_array($a['type'], ['income', 'expense'], true) && ($a['debit'] || $a['credit'])) { $v = $a['type'] === 'income' ? $a['credit'] - $a['debit'] : $a['debit'] - $a['credit']; if ($a['code'] === '4100') { $ti -= $a['debit'] - $a['credit']; $inc[] = ['name' => 'Less: ' . $a['name'], 'value' => '(' . format_money($a['debit'] - $a['credit']) . ')', 'total' => false]; continue; } $a['type'] === 'income' ? $ti += $v : $te += $v; $inc[] = ['name' => $a['name'], 'value' => format_money($v), 'total' => false]; }
    $inc[] = ['name' => 'Total income', 'value' => format_money($ti), 'total' => true]; $inc[] = ['name' => 'Total costs and expenses', 'value' => format_money($te), 'total' => true]; $inc[] = ['name' => 'Net profit', 'value' => format_money($ti - $te), 'total' => true];
    $sec = []; $sum = ['asset' => 0, 'liability' => 0, 'equity' => 0]; $profit = 0;
    foreach ($bs as $a) { if (in_array($a['type'], ['income', 'expense'], true)) { $profit += $a['credit'] - $a['debit']; continue; } $v = $a['type'] === 'asset' ? $a['debit'] - $a['credit'] : $a['credit'] - $a['debit']; $sum[$a['type']] += $v; if (abs($v) > 0.004) $sec[$a['type']][] = ['name' => $a['name'], 'value' => format_money($v), 'total' => false]; }
    $bsRows = array_merge($sec['asset'] ?? [], [['name' => 'Total assets', 'value' => format_money($sum['asset']), 'total' => true]], $sec['liability'] ?? [], [['name' => 'Total liabilities', 'value' => format_money($sum['liability']), 'total' => true]], $sec['equity'] ?? [], [['name' => 'Retained earnings', 'value' => format_money($profit), 'total' => false], ['name' => 'Total equity', 'value' => format_money($sum['equity'] + $profit), 'total' => true], ['name' => 'Liabilities + equity', 'value' => format_money($sum['liability'] + $sum['equity'] + $profit), 'total' => true]]);
    echo '<div class="grid grid-2">' . card('Income statement', $tbl($inc), fmt_date($from) . ' – ' . fmt_date($to)) . card('Balance sheet', $tbl($bsRows), 'As at ' . fmt_date($to)) . '</div>';
    echo '<div class="callout text-sm">' . icon('info', 14) . ' Figures are derived from recorded transactions. Opening inventory and balances that were never entered are not included, so have your accountant review before filing.</div>';
} elseif ($tab === 'trial') {
    echo $range(false); $t = array_filter(trial_balance($to), fn($a) => $a['debit'] || $a['credit']); $dr = $cr = 0;
    foreach ($t as &$a) { $n = $a['debit'] - $a['credit']; $a['d'] = $n > 0 ? $n : 0; $a['c'] = $n < 0 ? -$n : 0; $dr += $a['d']; $cr += $a['c']; } unset($a);
    $t[] = ['code' => '', 'name' => 'TOTAL', 'type' => '', 'd' => $dr, 'c' => $cr];
    echo card('Trial balance', data_table(['Code' => fn($a) => e($a['code']), 'Account' => fn($a) => '<strong>' . e($a['name']) . '</strong>', 'Type' => fn($a) => e(ucfirst($a['type'])), '#Debit' => fn($a) => $a['d'] ? format_money($a['d']) : '', '#Credit' => fn($a) => $a['c'] ? format_money($a['c']) : ''], array_values($t)), 'As at ' . fmt_date($to), abs($dr - $cr) < 1 ? '<span class="badge badge-success">Balanced</span>' : '<span class="badge badge-error">Out by ' . format_money($dr - $cr) . '</span>');
} elseif ($tab === 'ledger') {
    $acc = input_int($_GET, 'account'); $page = max(1, input_int($_GET, 'page', 1)); $w = 'je.entry_date BETWEEN ? AND ?' . branch_and('je') . ($acc ? ' AND l.account_id = ' . $acc : '');
    $total = (int) scalar("SELECT COUNT(*) FROM journal_lines l JOIN journal_entries je ON je.id = l.entry_id WHERE $w", [$from, $to]);
    $list = rows("SELECT je.entry_date, je.memo, je.ref_type, a.code, a.name, l.debit, l.credit FROM journal_lines l JOIN journal_entries je ON je.id = l.entry_id JOIN accounts a ON a.id = l.account_id WHERE $w ORDER BY je.entry_date DESC, je.id DESC, l.id LIMIT 60 OFFSET " . (($page - 1) * 60), [$from, $to]);
    echo '<form method="get" class="card tight mb-4 filter-bar"><input type="hidden" name="tab" value="ledger"><div class="range-inputs"><select class="form-control sm" name="account"><option value="">All accounts</option>'; foreach ($accounts as $i => $l) echo '<option value="' . $i . '"' . ($acc === $i ? ' selected' : '') . '>' . e($l) . '</option>'; echo '</select><input class="form-control sm" type="date" name="from" value="' . e($from) . '"><input class="form-control sm" type="date" name="to" value="' . e($to) . '"><button class="btn btn-secondary btn-sm">Apply</button></div></form>';
    echo card('Journal lines', data_table(['Date' => fn($r) => e(fmt_date($r['entry_date'])), 'Description' => fn($r) => e($r['memo']) . '<div class="cell-sub">' . e(str_replace('_', ' ', $r['ref_type'])) . '</div>', 'Account' => fn($r) => e($r['code'] . ' · ' . $r['name']), '#Debit' => fn($r) => $r['debit'] > 0 ? format_money($r['debit']) : '', '#Credit' => fn($r) => $r['credit'] > 0 ? format_money($r['credit']) : ''], $list, 'No entries'), number_format($total) . ' lines', can('accounting.manage') ? '<button class="btn btn-primary btn-sm" data-modal-open="#jeModal">Manual journal</button>' : '');
    render_pagination($page, 60, $total);
    echo modal('jeModal', 'Manual journal entry', field('Date', 'entry_date', 'date', date('Y-m-d')) . '<div class="form-row">' . select_field('Debit', 'debit_account', ['' => '—'] + $accounts) . select_field('Credit', 'credit_account', ['' => '—'] + $accounts) . '</div>' . field('Amount', 'amount', 'number', '', 'step="0.01" min="0.01" required') . field('Description', 'memo', 'text', '', 'required'), 'journal', 'Post');
} elseif ($tab === 'accounts') {
    $t = trial_balance(date('Y-m-d'));
    echo card('Chart of accounts', data_table(['Code' => fn($a) => '<strong class="mono">' . e($a['code']) . '</strong>', 'Account' => fn($a) => e($a['name']), 'Type' => fn($a) => e(ucfirst($a['type'])), '#Balance' => fn($a) => format_money(in_array($a['type'], ['asset', 'expense']) ? $a['debit'] - $a['credit'] : $a['credit'] - $a['debit'])], $t), '', can('accounting.manage') ? '<button class="btn btn-primary btn-sm" data-modal-open="#accModal">Add account</button>' : '');
    echo modal('accModal', 'Add account', field('Code', 'code', 'text', '', 'required pattern="\d{4}"') . field('Name', 'name', 'text', '', 'required') . select_field('Type', 'type', ['asset' => 'Asset', 'liability' => 'Liability', 'equity' => 'Equity', 'income' => 'Income', 'expense' => 'Expense']), 'account', 'Add');
} elseif ($tab === 'bank') {
    $lines = rows('SELECT * FROM bank_statement_lines ORDER BY (reconciled_at IS NULL) DESC, txn_date DESC LIMIT 150'); $bank = (int) account_ids()['1010'];
    $suggest = function (array $l) use ($bank) { $col = $l['amount'] >= 0 ? 'debit' : 'credit'; return rows("SELECT je.id, je.entry_date, je.memo FROM journal_lines jl JOIN journal_entries je ON je.id = jl.entry_id WHERE jl.account_id = ? AND ABS(jl.$col - ?) < 1 AND je.entry_date BETWEEN ? - INTERVAL 5 DAY AND ? + INTERVAL 5 DAY LIMIT 5", [$bank, abs($l['amount']), $l['txn_date'], $l['txn_date']]); };
    echo card('Bank statement', data_table(['Date' => fn($l) => e(fmt_date($l['txn_date'])), 'Description' => fn($l) => e($l['description']), '#Amount' => fn($l) => '<span class="' . ($l['amount'] < 0 ? 'text-error' : 'text-success') . '">' . format_money($l['amount']) . '</span>',
        'Match' => function ($l) use ($suggest) { if ($l['reconciled_at']) return '<span class="badge badge-success">' . e($l['matched_ref']) . '</span>'; if (!can('accounting.manage')) return 'Unmatched'; $h = '<form method="post" class="flex gap-2">' . csrf_field() . '<input type="hidden" name="action" value="reconcile"><input type="hidden" name="id" value="' . (int) $l['id'] . '"><input class="form-control sm" name="matched_ref" list="m' . (int) $l['id'] . '" placeholder="Ledger entry or reference" value="' . (($s = $suggest($l)) ? 'JE' . $s[0]['id'] . ' ' . e(mb_substr($s[0]['memo'], 0, 40)) : '') . '"><datalist id="m' . (int) $l['id'] . '">'; foreach ($s as $x) $h .= '<option value="JE' . (int) $x['id'] . ' ' . e(mb_substr($x['memo'], 0, 40)) . '">'; return $h . '</datalist><button class="btn btn-primary btn-sm">Reconcile</button></form>'; }], $lines, 'No statement lines'), (string) scalar('SELECT COUNT(*) FROM bank_statement_lines WHERE reconciled_at IS NULL') . ' line(s) unreconciled · suggested matches are filled in', can('accounting.manage') ? '<button class="btn btn-primary btn-sm" data-modal-open="#bankModal">Import CSV</button>' : '');
    echo modal('bankModal', 'Import bank statement', field('Paste lines: date,description,amount (money out is negative)', 'csv', 'textarea', '', 'required placeholder="2026-11-20,CARD SETTLEMENT,125000"'), 'bank_import', 'Import');
} else {
    $assets = rows('SELECT f.*, b.name AS branch FROM fixed_assets f JOIN branches b ON b.id = f.branch_id ORDER BY f.purchase_date');
    $dep = db()->query("SELECT FLOOR(je.ref_id/1000), SUM(l.debit) FROM journal_entries je JOIN journal_lines l ON l.entry_id = je.id WHERE je.ref_type = 'depreciation' GROUP BY 1")->fetchAll(PDO::FETCH_KEY_PAIR);
    echo card('Fixed asset register', data_table(['Asset' => fn($a) => e($a['name']) . '<div class="cell-sub">' . e($a['category']) . ' · ' . e($a['branch']) . '</div>', 'Bought' => fn($a) => e(fmt_date($a['purchase_date'])), '#Cost' => fn($a) => format_money($a['cost']), '#Depreciation / month' => fn($a) => format_money(($a['cost'] - $a['salvage_value']) / max(1, $a['life_months'])), '#Accumulated' => fn($a) => format_money($dep[$a['id']] ?? 0), '#Book value' => fn($a) => '<strong>' . format_money($a['cost'] - ($dep[$a['id']] ?? 0)) . '</strong>'], $assets, 'No assets'), 'Straight-line depreciation', can('accounting.manage') ? '<button class="btn btn-primary btn-sm" data-modal-open="#assetModal">Add asset</button>' : '');
    echo modal('assetModal', 'Register asset', field('Name', 'name', 'text', '', 'required') . '<div class="form-row">' . field('Category', 'category') . select_field('Location', 'branch_id', branch_options()) . field('Bought on', 'purchase_date', 'date', date('Y-m-d'), 'required') . '</div><div class="form-row">' . field('Cost', 'cost', 'number', '', 'step="0.01" required') . field('Salvage value', 'salvage_value', 'number', '0', 'step="0.01"') . field('Useful life (months)', 'life_months', 'number', '60', 'min="1" required') . '</div>', 'asset', 'Save');
}
require __DIR__ . '/../includes/footer.php';
