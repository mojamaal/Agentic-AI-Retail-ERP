<?php
require_once __DIR__ . '/../includes/widgets.php';
require_once __DIR__ . '/../includes/analytics.php';
require_once __DIR__ . '/../includes/procurement.php';
require_permission(['requisitions.create', 'requisitions.approve']);

$id = input_int($_GET, 'id');
$r = rows('SELECT r.*, b.name AS branch, s.name AS supplier, u.full_name AS requester, a.full_name AS approver, po.po_number FROM purchase_requisitions r JOIN branches b ON b.id = r.branch_id LEFT JOIN suppliers s ON s.id = r.supplier_id LEFT JOIN users u ON u.id = r.requested_by LEFT JOIN users a ON a.id = r.approved_by LEFT JOIN purchase_orders po ON po.id = r.po_id WHERE r.id = ?', [$id])[0] ?? null;
if (!$r) { flash('error', 'Requisition not found.'); redirect('/purchase/requisitions.php'); }
assert_branch_access((int) $r['branch_id']);

handle_actions([
    'approve' => ['requisitions.approve', function ($p) use ($id, $r) {
        need($r['status'] === 'pending', 'Already decided.');
        // The approver may adjust supplier and quantities before approving.
        $sup = input_int($p, 'supplier_id'); need($sup > 0, 'Choose the supplier.');
        $total = 0;
        foreach (rows('SELECT * FROM purchase_requisition_items WHERE requisition_id = ?', [$id]) as $it) {
            $q = (int) ($p['qty'][$it['id']] ?? $it['quantity']); $c = (float) ($p['cost'][$it['id']] ?? $it['unit_cost']);
            need($q > 0 && $c >= 0, 'Quantities must be at least 1.');
            db()->prepare('UPDATE purchase_requisition_items SET quantity = ?, unit_cost = ? WHERE id = ?')->execute([$q, $c, $it['id']]); $total += $q * $c;
        }
        db()->prepare('UPDATE purchase_requisitions SET supplier_id = ?, total_amount = ? WHERE id = ?')->execute([$sup, $total, $id]);
        $po = approve_requisition(db(), $id, true);
        $msg = $r['pr_number'] . ' approved; purchase order ' . scalar('SELECT po_number FROM purchase_orders WHERE id = ?', [$po]) . ' created.';
        if (!empty($p['send'])) { try { send_purchase_order($po); $msg .= ' Queued to the supplier.'; } catch (RuntimeException $e) { $msg .= ' Not sent: ' . $e->getMessage(); } }
        return [$msg, '/purchase/order_view.php?id=' . $po];
    }],
    'reject' => ['requisitions.approve', function ($p) use ($id, $r) {
        $why = input($p, 'rejected_reason'); need($why !== '', 'Give a reason.'); need($r['status'] === 'pending', 'Already decided.');
        db()->prepare("UPDATE purchase_requisitions SET status = 'rejected', rejected_reason = ?, approved_by = ?, approved_at = NOW() WHERE id = ?")->execute([$why, current_user()['id'], $id]);
        return [$r['pr_number'] . ' rejected.'];
    }],
]);

$items = rows('SELECT i.*, ' . VNAME . ' AS product, v.sku FROM purchase_requisition_items i JOIN product_variants v ON v.id = i.variant_id JOIN products p ON p.id = v.product_id WHERE i.requisition_id = ?', [$id]);
$pos = array_column(stock_position(null), null, 'variant_id');
$decide = $r['status'] === 'pending' && can('requisitions.approve');
$budget = purchase_budget_status();
$sups = db()->query('SELECT id, name FROM suppliers WHERE is_active = 1 ORDER BY name')->fetchAll(PDO::FETCH_KEY_PAIR);

$pageTitle = $r['pr_number'];
require __DIR__ . '/../includes/header.php';
page_header($r['pr_number'], 'For ' . e($r['branch']) . ' · ' . status_badge($r['status']) . ($r['source'] === 'ai' ? ' · <span class="badge badge-orange">Prepared by AI</span>' : ''), ask_ai('Review requisition ' . $r['pr_number'] . ': is the quantity and supplier right?'), [['Requisitions', '/purchase/requisitions.php'], [$r['pr_number'], null]]);
if ($r['explanation']) echo '<div class="alert alert-info">' . icon('sparkles', 18) . '<span><strong>Why:</strong> ' . e($r['explanation']) . '</span></div>';
?>
<form method="post" class="layout-2-1">
  <?= csrf_field() ?><input type="hidden" name="action" value="approve">
  <?= card('Items', data_table([
      'Product' => fn($i) => e($i['product']) . '<div class="cell-sub mono">' . e($i['sku']) . '</div>',
      '#Available' => fn($i) => (int) ($pos[$i['variant_id']]['available'] ?? 0), '#Sold / day' => fn($i) => e((string) ($pos[$i['variant_id']]['daily_sales'] ?? 0)), '#On order' => fn($i) => (int) ($pos[$i['variant_id']]['incoming'] ?? 0),
      '#Quantity' => fn($i) => $decide ? '<input class="form-control sm" style="width:90px" type="number" min="1" name="qty[' . (int) $i['id'] . ']" value="' . (int) $i['quantity'] . '">' : (string) (int) $i['quantity'],
      '#Unit cost' => fn($i) => $decide ? '<input class="form-control sm" style="width:120px" type="number" step="0.01" min="0" name="cost[' . (int) $i['id'] . ']" value="' . e($i['unit_cost']) . '">' : format_money($i['unit_cost']),
      '#Line' => fn($i) => format_money($i['quantity'] * $i['unit_cost']),
  ], $items)) ?>
  <div class="grid">
    <div class="card"><h4 class="mb-2">Request</h4><dl class="desc-list"><dt>Value</dt><dd><strong><?= format_money($r['total_amount']) ?></strong></dd><dt>Budget left</dt><dd class="<?= $r['total_amount'] > $budget['remaining'] ? 'text-error' : '' ?>"><?= format_money($budget['remaining']) ?></dd><dt>Supplier</dt><dd><?= e($r['supplier'] ?? '—') ?></dd><dt>Reason</dt><dd><?= e($r['reason'] ?? '—') ?></dd><dt>Needed by</dt><dd><?= e(fmt_date($r['needed_by'])) ?></dd><dt>Requested by</dt><dd><?= e($r['requester'] ?? 'AI agent') ?></dd>
      <?php if ($r['approver']): ?><dt>Decided by</dt><dd><?= e($r['approver']) ?> · <?= e(fmt_datetime($r['approved_at'])) ?></dd><?php endif; ?><?php if ($r['rejected_reason']): ?><dt>Rejected because</dt><dd><?= e($r['rejected_reason']) ?></dd><?php endif; ?><?php if ($r['po_number']): ?><dt>Purchase order</dt><dd><a class="link" href="<?= e(app_url('/purchase/order_view.php?id=' . $r['po_id'])) ?>"><?= e($r['po_number']) ?></a></dd><?php endif; ?></dl></div>
    <?php if ($decide): ?><div class="card"><h4 class="mb-2">Decision</h4><?= select_field('Supplier', 'supplier_id', ['' => 'Choose…'] + $sups, $r['supplier_id']) ?><label class="check mb-3"><input type="checkbox" name="send" value="1" checked> E-mail the purchase order to the supplier</label><button class="btn btn-success btn-block" type="submit"><?= icon('check', 16) ?> Approve &amp; order</button><button class="btn btn-danger-outline btn-block mt-2" type="button" data-modal-open="#rejectPr">Reject</button></div><?php endif; ?>
  </div>
</form>
<?= $decide ? modal('rejectPr', 'Reject requisition', field('Reason', 'rejected_reason', 'text', '', 'required'), 'reject', 'Reject') : '' ?>
<?php require __DIR__ . '/../includes/footer.php';
