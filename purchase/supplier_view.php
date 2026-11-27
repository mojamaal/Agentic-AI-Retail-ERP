<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_permission('suppliers.view');

$pdo = db();
$id = input_int($_GET, 'id');
$load = function () use ($pdo, $id) { $s = $pdo->prepare('SELECT * FROM suppliers WHERE id = :id'); $s->execute([':id' => $id]); return $s->fetch(); };
$supplier = $load();
if (!$supplier) { flash('error', 'Supplier not found.'); redirect('/purchase/suppliers.php'); }
$errors = [];
// Suppliers are shared, but each branch pays its own bills: show / pay the balance of the current branch.
$bq = $pdo->prepare('SELECT ' . supplier_balance_sql('s') . ' FROM suppliers s WHERE s.id = :id');
$bq->execute([':id' => $id]);
$supplier['balance'] = (float) $bq->fetchColumn();
$byBranch = $pdo->prepare('SELECT b.name, sb.balance FROM supplier_balances sb JOIN branches b ON b.id = sb.branch_id WHERE sb.supplier_id = :id AND sb.balance <> 0 ORDER BY b.is_main DESC, b.name');
$byBranch->execute([':id' => $id]);
$byBranch = $byBranch->fetchAll();

require_once __DIR__ . '/../includes/widgets.php';
require_once __DIR__ . '/../includes/analytics.php';
handle_actions([
    'terms' => ['suppliers.manage', function ($p) use ($id) {
        $type = in_array(input($p, 'supplier_type'), ['distributor', 'importer', 'manufacturer', 'wholesaler'], true) ? input($p, 'supplier_type') : 'distributor';
        db()->prepare('UPDATE suppliers SET supplier_type = ?, lead_time_days = ?, credit_limit = ? WHERE id = ?')->execute([$type, max(0, input_int($p, 'lead_time_days')), input($p, 'credit_limit') !== '' ? max(0, input_float($p, 'credit_limit')) : null, $id]);
        return ['Supply terms saved.'];
    }],
    'contact' => ['suppliers.manage', function ($p) use ($id) { need(input($p, 'name') !== '', 'Enter the name.'); db()->prepare('INSERT INTO supplier_contacts (supplier_id, name, role, phone, email) VALUES (?,?,?,?,?)')->execute([$id, input($p, 'name'), input($p, 'role') ?: null, input($p, 'phone') ?: null, input($p, 'email') ?: null]); return ['Contact added.']; }],
    'remove_contact' => ['suppliers.manage', function ($p) use ($id) { db()->prepare('DELETE FROM supplier_contacts WHERE id = ? AND supplier_id = ?')->execute([input_int($p, 'contact_id'), $id]); return ['Contact removed.']; }],
    'supply' => ['suppliers.manage', function ($p) use ($id) {
        $v = input_int($p, 'variant_id'); $price = input_float($p, 'unit_price'); need($v > 0 && $price > 0, 'Choose a product and price.');
        $old = scalar('SELECT unit_price FROM supplier_products WHERE supplier_id = ? AND variant_id = ?', [$id, $v]);
        if (!empty($p['is_preferred'])) db()->prepare('UPDATE supplier_products SET is_preferred = 0 WHERE variant_id = ?')->execute([$v]);
        db()->prepare('INSERT INTO supplier_products (supplier_id, variant_id, unit_price, supplier_sku, lead_time_days, min_order_qty, is_preferred) VALUES (?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE unit_price = VALUES(unit_price), supplier_sku = VALUES(supplier_sku), lead_time_days = VALUES(lead_time_days), min_order_qty = VALUES(min_order_qty), is_preferred = VALUES(is_preferred)')
            ->execute([$id, $v, $price, input($p, 'supplier_sku') ?: null, input($p, 'lead') !== '' ? input_int($p, 'lead') : null, max(1, input_int($p, 'min_order_qty', 1)), empty($p['is_preferred']) ? 0 : 1]);
        if ($old === false || abs((float) $old - $price) > 0.001) db()->prepare('INSERT INTO supplier_price_history (supplier_id, variant_id, price, effective_date) VALUES (?,?,?,CURDATE())')->execute([$id, $v, $price]);
        return ['Purchase price saved for ' . variant_name($v) . '.'];
    }],
]);

if (is_post() && input($_POST, 'action') === 'pay') {
    verify_csrf();
    require_permission('suppliers.pay');
    $amount = round(input_float($_POST, 'amount'), 2);
    $method = input($_POST, 'payment_method');
    $date = input_date($_POST, 'payment_date', date('Y-m-d'));
    $ref = input($_POST, 'reference_no');
    $note = input($_POST, 'note');
    $payBranch = write_branch();   // paid from THIS branch's cash / bank
    if ($amount <= 0) $errors[] = 'Enter a valid payment amount.';
    elseif ($amount > (float) $supplier['balance'] + 0.001) $errors[] = 'Payment (' . format_money($amount) . ') is more than the ' . format_money($supplier['balance']) . ' owed.';
    if (!isset(money_methods()[$method])) $errors[] = 'Choose a payment method.';
    if (in_array($method, ['cheque', 'bank_transfer'], true) && $ref === '') $errors[] = 'Enter the ' . ($method === 'cheque' ? 'cheque' : 'transfer') . ' reference number.';
    if (!$errors) {
        $pdo->beginTransaction();
        $pdo->prepare('INSERT INTO supplier_payments (supplier_id, branch_id, amount, payment_method, reference_no, payment_date, note, created_by) VALUES (:s,:br,:a,:m,:r,:d,:n,:u)')
            ->execute([':s' => $id, ':br' => $payBranch, ':a' => $amount, ':m' => $method, ':r' => $ref ?: null, ':d' => $date, ':n' => $note ?: null, ':u' => current_user()['id']]);
        supplier_balance_adjust($pdo, $id, $payBranch, -$amount);
        $pdo->commit();
        log_activity('supplier_payment', 'Paid ' . $supplier['name'] . ' ' . format_money($amount) . ' by ' . method_label($method) . ($ref ? ' #' . $ref : ''), 'supplier', $id);
        flash('success', 'Payment of ' . format_money($amount) . ' recorded. Balance now ' . format_money((float) $supplier['balance'] - $amount) . '.');
        redirect('/purchase/supplier_view.php?id=' . $id . '&tab=statement');
    }
}

$tab = input($_GET, 'tab') ?: 'statement';
// Account statement: deliveries (we owe more), returns and payments (we owe less).
$stmt = $pdo->prepare(
    "SELECT * FROM (
        SELECT g.received_date AS d, g.created_at AS ts, 'Delivery' AS kind, g.grn_number AS ref, CONCAT('Goods received', IF(g.supplier_invoice_no IS NULL, '', CONCAT(' · inv ', g.supplier_invoice_no))) AS descr, g.total_amount AS charge, 0 AS credit, CONCAT('/purchase/grn_view.php?id=', g.id) AS link
          FROM goods_received_notes g JOIN purchase_orders po ON po.id = g.po_id WHERE po.supplier_id = :s1" . branch_and('g') . "
        UNION ALL
        SELECT pr.return_date, pr.created_at, 'Return', pr.return_number, COALESCE(pr.reason, 'Goods returned'), 0, pr.total_amount, CONCAT('/purchase/return_view.php?id=', pr.id) FROM purchase_returns pr WHERE pr.supplier_id = :s2" . branch_and('pr') . "
        UNION ALL
        SELECT sp.payment_date, sp.created_at, 'Payment', sp.reference_no, CONCAT('Paid by ', REPLACE(sp.payment_method, '_', ' '), IF(sp.note IS NULL, '', CONCAT(' · ', sp.note))), 0, sp.amount, NULL FROM supplier_payments sp WHERE sp.supplier_id = :s3" . branch_and('sp') . "
     ) x ORDER BY d, ts"
);
$stmt->execute([':s1' => $id, ':s2' => $id, ':s3' => $id]);
$entries = $stmt->fetchAll();
$running = 0.0;
foreach ($entries as &$en) { $running += (float) $en['charge'] - (float) $en['credit']; $en['balance'] = $running; }
unset($en);
$opening = (float) $supplier['balance'] - $running; // any balance that pre-dates recorded transactions
$entries = array_reverse($entries);

$orders = $pdo->prepare('SELECT * FROM purchase_orders WHERE supplier_id = :id' . branch_and() . ' ORDER BY id DESC LIMIT 50');
$orders->execute([':id' => $id]);
$orders = $orders->fetchAll();
$ytd = $pdo->prepare("SELECT COALESCE(SUM(g.total_amount),0) FROM goods_received_notes g JOIN purchase_orders po ON po.id = g.po_id WHERE po.supplier_id = :id AND g.received_date >= DATE_FORMAT(CURDATE(), '%Y-01-01')" . branch_and('g'));
$ytd->execute([':id' => $id]);
$ytd = (float) $ytd->fetchColumn();
$top = $pdo->prepare('SELECT p.name, pv.variant_label, SUM(gi.quantity) AS qty, SUM(gi.quantity * gi.unit_cost) AS value FROM grn_items gi JOIN goods_received_notes g ON g.id = gi.grn_id JOIN purchase_orders po ON po.id = g.po_id JOIN product_variants pv ON pv.id = gi.variant_id JOIN products p ON p.id = pv.product_id WHERE po.supplier_id = :id' . branch_and('g') . ' GROUP BY pv.id ORDER BY qty DESC LIMIT 6');
$top->execute([':id' => $id]);
$top = $top->fetchAll();

$pageTitle = $supplier['name'];
require __DIR__ . '/../includes/header.php';
$a = '';
if (can('suppliers.pay') && (float) $supplier['balance'] > 0 && current_branch_id() !== null) $a .= '<button class="btn btn-primary" type="button" data-modal-open="#payModal">' . icon('banknote', 16) . ' Record payment</button>';
if (can('purchase.manage')) $a .= '<a class="btn btn-secondary" href="' . e(app_url('/purchase/order_form.php?supplier_id=' . $id)) . '">' . icon('file-plus', 16) . ' New order</a>';
if (can('suppliers.manage')) $a .= '<button class="btn btn-secondary" type="button" onclick=\'openSupplier(' . json_encode($supplier, JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP) . ')\'>' . icon('pencil', 16) . ' Edit</button>';
page_header($supplier['name'], e(implode(' · ', array_filter([$supplier['contact_person'], $supplier['phone'], $supplier['email']]))) . ($supplier['is_active'] ? '' : ' · ' . status_badge('inactive')), $a, [['Suppliers', '/purchase/suppliers.php'], [$supplier['name'], null]]);
?>
<?php foreach ($errors as $err): ?><div class="alert alert-error"><?= icon('alert-circle', 18) ?><span><?= e($err) ?></span></div><?php endforeach; ?>
<?php if (count(branches_all()) > 1 && $byBranch): ?>
  <div class="callout mb-3 text-sm"><?= icon('building-2', 14) ?> <strong>Each branch pays its own bills.</strong> Currently owed by branch:
    <?php foreach ($byBranch as $bb): ?><span class="badge badge-<?= (float) $bb['balance'] > 0 ? 'warning' : 'neutral' ?>"><?= e($bb['name']) ?> · <?= format_money($bb['balance']) ?></span> <?php endforeach; ?>
    <?= current_branch_id() === null ? '— pick a branch in the top bar to record a payment.' : '' ?></div>
<?php endif; ?>
<div class="grid grid-4 mb-4">
  <div class="kpi-card"><div class="kpi-top"><span class="kpi-label">We owe<?= current_branch_id() !== null && count(branches_all()) > 1 ? ' · ' . e(branch_scope_label()) : '' ?></span></div><div class="kpi-value <?= (float) $supplier['balance'] > 0 ? 'tone-neg' : '' ?>"><?= format_money($supplier['balance']) ?></div><div class="kpi-desc"><?= (int) $supplier['payment_terms_days'] ? (int) $supplier['payment_terms_days'] . '-day terms' : 'Cash on delivery' ?></div></div>
  <?= kpi('Purchased this year', format_money($ytd), 'package-check', 'green') ?>
  <?= kpi('Open orders', (string) count(array_filter($orders, fn($o) => in_array($o['status'], ['ordered', 'partially_received'], true))), 'truck', 'blue') ?>
  <?= kpi('Total deliveries', (string) count(array_filter($entries, fn($e) => $e['kind'] === 'Delivery')), 'calendar', 'purple') ?>
</div>

<div class="layout-2-1">
  <div>
    <nav class="subnav">
      <a class="subnav-item <?= $tab === 'statement' ? 'active' : '' ?>" href="?id=<?= $id ?>&tab=statement"><?= icon('scroll-text', 15) ?> Account statement</a>
      <a class="subnav-item <?= $tab === 'orders' ? 'active' : '' ?>" href="?id=<?= $id ?>&tab=orders"><?= icon('file-text', 15) ?> Purchase history</a>
    </nav>
    <div class="card flush">
    <?php if ($tab === 'orders'): ?>
      <div class="table-wrap"><table class="data-table">
        <thead><tr><th>Order</th><th>Date</th><th class="num">Total</th><th>Status</th></tr></thead>
        <tbody><?php foreach ($orders as $o): ?><tr><td class="strong"><a href="<?= e(app_url('/purchase/order_view.php?id=' . $o['id'])) ?>"><?= e($o['po_number']) ?></a><?= $o['is_direct'] ? ' <span class="badge badge-neutral">Direct</span>' : '' ?></td><td class="text-secondary"><?= e(fmt_date($o['order_date'])) ?></td><td class="num"><?= format_money($o['total_amount']) ?></td><td><?= status_badge($o['status']) ?></td></tr><?php endforeach; ?></tbody>
      </table><?php if (!$orders) echo empty_state('file-text', 'No orders yet'); ?></div>
    <?php else: ?>
      <div class="table-wrap" style="max-height:640px;overflow:auto;"><table class="data-table">
        <thead><tr><th>Date</th><th>Entry</th><th>Reference</th><th class="num">Purchases</th><th class="num">Paid / returned</th><th class="num">Balance</th></tr></thead>
        <tbody>
        <?php foreach ($entries as $en): ?>
          <tr>
            <td class="nowrap text-secondary"><?= e(fmt_date($en['d'])) ?></td>
            <td><?= e($en['kind']) ?><div class="cell-sub"><?= e($en['descr']) ?></div></td>
            <td><?= $en['link'] ? '<a class="link" href="' . e(app_url($en['link'])) . '">' . e($en['ref']) . '</a>' : e($en['ref'] ?? '—') ?></td>
            <td class="num"><?= (float) $en['charge'] ? format_money($en['charge']) : '' ?></td>
            <td class="num text-success"><?= (float) $en['credit'] ? format_money($en['credit']) : '' ?></td>
            <td class="num strong"><?= format_money($en['balance'] + $opening) ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table><?php if (!$entries) echo empty_state('scroll-text', 'No transactions yet'); ?></div>
    <?php endif; ?>
    </div>
  </div>
  <div class="grid">
    <div class="card">
      <h3 class="mb-3">Business details</h3>
      <dl class="desc-list">
        <dt>Business reg. no.</dt><dd><?= e($supplier['business_reg_no'] ?? '—') ?></dd>
        <dt>VAT / TIN</dt><dd><?= e($supplier['tax_id'] ?? '—') ?></dd>
        <dt>Contact</dt><dd><?= e($supplier['contact_person'] ?? '—') ?></dd>
        <dt>Phone</dt><dd><?= e($supplier['phone'] ?? '—') ?></dd>
        <dt>Email</dt><dd><?= e($supplier['email'] ?? '—') ?></dd>
        <dt>Address</dt><dd><?= e($supplier['address'] ?? '—') ?></dd>
      </dl>
      <?php if ($supplier['notes']): ?><div class="callout mt-3"><?= e($supplier['notes']) ?></div><?php endif; ?>
    </div>
    <div class="card">
      <h3 class="mb-3">Products supplied</h3>
      <div class="list-rows"><?php foreach ($top as $i => $t): ?><div><span class="flex items-center gap-2"><span class="rank"><?= $i + 1 ?></span><?= e($t['name']) ?><?= $t['variant_label'] ? ' — ' . e($t['variant_label']) : '' ?></span><span class="text-secondary text-sm"><?= number_format((int) $t['qty']) ?> units</span></div><?php endforeach; ?>
      <?php if (!$top): ?><div class="text-muted">Nothing received yet.</div><?php endif; ?></div>
    </div>
  </div>
</div>

<?php if (can('suppliers.pay')): ?>
<div class="modal-overlay" id="payModal" <?= $errors ? '' : 'hidden' ?>>
  <div class="modal">
    <div class="modal-header"><h3>Pay <?= e($supplier['name']) ?></h3><button class="modal-close" type="button" data-modal-close>&times;</button></div>
    <p class="text-muted text-sm">Outstanding: <strong><?= format_money($supplier['balance']) ?></strong></p>
    <form method="post">
      <?= csrf_field() ?><input type="hidden" name="action" value="pay">
      <div class="form-row">
        <div class="form-group"><label>Amount</label><input class="form-control" type="number" step="0.01" min="0.01" max="<?= e($supplier['balance']) ?>" name="amount" required value="<?= e(number_format((float) $supplier['balance'], 2, '.', '')) ?>"></div>
        <div class="form-group"><label>Date</label><input class="form-control" type="date" name="payment_date" value="<?= date('Y-m-d') ?>" max="<?= date('Y-m-d') ?>"></div>
      </div>
      <div class="form-row">
        <div class="form-group"><label>Method</label><select class="form-control" name="payment_method"><?php foreach (money_methods() as $k => $l): ?><option value="<?= $k ?>"><?= e($l) ?></option><?php endforeach; ?></select></div>
        <div class="form-group"><label>Reference <span class="label-opt">(cheque / transfer no.)</span></label><input class="form-control" type="text" name="reference_no" maxlength="60"></div>
      </div>
      <div class="form-group"><label>Note</label><input class="form-control" type="text" name="note" maxlength="255" placeholder="e.g. Settlement of October invoices"></div>
      <div class="modal-footer"><button class="btn btn-secondary" type="button" data-modal-close>Cancel</button><button class="btn btn-primary" type="submit">Record payment</button></div>
    </form>
  </div>
</div>
<?php endif; ?>
<?php
$__perf = current(array_filter(supplier_performance(), fn($x) => (int) $x['supplier_id'] === $id)) ?: null;
$__s = rows('SELECT * FROM suppliers WHERE id = ?', [$id])[0];
echo '<div class="grid grid-4 mt-4 mb-4">' . kpi('Delivery score', $__perf && $__perf['score'] !== null ? (string) $__perf['score'] : '—', 'gauge', 'purple', 'Last 12 months') . kpi('On-time deliveries', $__perf ? ($__perf['on_time_pct'] ?? '—') . '%' : '—', 'clock', 'blue') . kpi('Fill rate', $__perf ? ($__perf['fill_rate_pct'] ?? '—') . '%' : '—', 'package-check', 'green', $__perf ? (int) $__perf['units_rejected'] . ' units rejected' : '') . kpi('Lead time', (int) $__s['lead_time_days'] . ' days', 'truck', 'amber', ucfirst($__s['supplier_type']) . ($__s['credit_limit'] !== null ? ' · credit limit ' . format_money_short($__s['credit_limit']) : '')) . '</div>';
$__manage = can('suppliers.manage');
echo card('Products supplied & purchase prices', data_table(['Product' => fn($r) => e($r['product']) . ($r['is_preferred'] ? ' <span class="badge badge-orange">Preferred</span>' : '') . '<div class="cell-sub mono">' . e($r['sku'] . ($r['supplier_sku'] ? ' · theirs ' . $r['supplier_sku'] : '')) . '</div>', '#Price' => fn($r) => format_money($r['unit_price']), '#Lead (days)' => fn($r) => e((string) ($r['lead_time_days'] ?? $__s['lead_time_days'])), '#Min order' => fn($r) => (int) $r['min_order_qty'], 'Updated' => fn($r) => e(fmt_date($r['updated_at']))],
    rows('SELECT sp.*, ' . VNAME . ' AS product, v.sku FROM supplier_products sp JOIN product_variants v ON v.id = sp.variant_id JOIN products p ON p.id = v.product_id WHERE sp.supplier_id = ? ORDER BY p.name', [$id]), 'No products linked'), 'Used by the replenishment agent to compare suppliers', ($__manage ? '<button class="btn btn-secondary btn-sm" data-modal-open="#termsModal">Supply terms</button><button class="btn btn-primary btn-sm" data-modal-open="#supplyModal">Add / update price</button>' : '') . ask_ai('Which products does ' . $__s['name'] . ' supply, and have their prices increased?'));
echo card('Contact persons', data_table(['Name' => fn($c) => e($c['name']), 'Role' => fn($c) => e($c['role']), 'Phone' => fn($c) => e($c['phone']), 'E-mail' => fn($c) => e($c['email']), '' => fn($c) => $__manage ? post_button('remove_contact', ['contact_id' => $c['id']], 'Remove', 'btn-secondary btn-sm', 'Remove this contact?') : ''], rows('SELECT * FROM supplier_contacts WHERE supplier_id = ?', [$id]), 'No extra contacts'), '', $__manage ? '<button class="btn btn-primary btn-sm" data-modal-open="#contactModal">Add contact</button>' : '');
if ($__manage) {
    echo modal('supplyModal', 'Purchase price', select_field('Product', 'variant_id', ['' => 'Choose…'] + variant_options()) . '<div class="form-row">' . field('Unit price', 'unit_price', 'number', '', 'step="0.01" min="0.01" required') . field('Supplier code', 'supplier_sku') . '</div><div class="form-row">' . field('Lead time (days)', 'lead', 'number', '', 'min="0"') . field('Minimum order', 'min_order_qty', 'number', '1', 'min="1"') . '</div><label class="check mb-3"><input type="checkbox" name="is_preferred" value="1"> Preferred supplier for this product</label>', 'supply');
    echo modal('termsModal', 'Supply terms', select_field('Supplier type', 'supplier_type', ['distributor' => 'Distributor', 'importer' => 'Importer', 'manufacturer' => 'Manufacturer', 'wholesaler' => 'Wholesaler'], $__s['supplier_type']) . '<div class="form-row">' . field('Lead time (days)', 'lead_time_days', 'number', $__s['lead_time_days'], 'min="0"') . field('Credit limit', 'credit_limit', 'number', $__s['credit_limit'], 'min="0" step="0.01"') . '</div>', 'terms');
    echo modal('contactModal', 'Add contact', field('Name', 'name', 'text', '', 'required') . field('Role', 'role') . '<div class="form-row">' . field('Phone', 'phone') . field('E-mail', 'email', 'email') . '</div>', 'contact', 'Add');
}
?>
<?php require __DIR__ . '/_supplier_modal.php'; ?>
<?php require __DIR__ . '/../includes/footer.php'; ?>
