<?php
/** Purchase requisitions: internal requests to buy, approved before they become purchase orders. */
require_once __DIR__ . '/../includes/widgets.php';
require_once __DIR__ . '/../includes/analytics.php';
require_once __DIR__ . '/../includes/procurement.php';
require_permission(['requisitions.create', 'requisitions.approve']);

handle_actions([
    'create' => ['requisitions.create', function ($p) {
        $br = input_int($p, 'branch_id'); need(isset(branch_options()[$br]), 'Choose a receiving location.');
        $id = create_requisition(db(), $br, input_int($p, 'supplier_id') ?: null, posted_items($p), input($p, 'reason'), '', 'manual', input_date($p, 'needed_by'));
        return ['Requisition submitted for approval.', '/purchase/requisition_view.php?id=' . $id];
    }],
]);

$status = input($_GET, 'status');
$where = '1=1' . branch_and('r'); $params = [];
if (in_array($status, ['pending', 'approved', 'converted', 'rejected'], true)) { $where .= ' AND r.status = ?'; $params[] = $status; }
$list = rows("SELECT r.*, b.name AS branch, s.name AS supplier, u.full_name AS requester, po.po_number FROM purchase_requisitions r JOIN branches b ON b.id = r.branch_id LEFT JOIN suppliers s ON s.id = r.supplier_id LEFT JOIN users u ON u.id = r.requested_by LEFT JOIN purchase_orders po ON po.id = r.po_id WHERE $where ORDER BY (r.status = 'pending') DESC, r.id DESC LIMIT 150", $params);
$budget = purchase_budget_status();

$pageTitle = 'Requisitions';
require __DIR__ . '/../includes/header.php';
page_header('Purchase requisitions', 'Request → manager approval → purchase order → supplier.', ask_ai('Which products should we reorder this week?', 'Ask AI what to reorder') . (can('requisitions.create') ? '<button class="btn btn-primary" type="button" data-modal-open="#newPr">' . icon('plus', 16) . ' New requisition</button>' : ''));
nav_purchase();
$risk = stockout_risk(10, null, 8);
echo '<div class="grid grid-3 mb-4">' . kpi('Waiting for approval', (string) scalar("SELECT COUNT(*) FROM purchase_requisitions r WHERE status = 'pending'" . branch_and('r')), 'hourglass', 'amber', '', '/purchase/requisitions.php?status=pending')
    . kpi('Budget left this month', format_money_short($budget['remaining']), 'wallet', $budget['remaining'] < 0 ? 'red' : 'green', format_money_short($budget['committed']) . ' of ' . format_money_short($budget['budget']) . ' committed')
    . kpi('Items at stock-out risk', (string) count($risk), 'alert-triangle', 'red', 'Within 10 days', '/reports/insights.php?view=replenishment') . '</div>';
?>
<div class="card flush">
  <div style="padding:16px 16px 0" class="filter-bar"><div class="chip-group"><?php foreach (['' => 'All', 'pending' => 'Pending', 'approved' => 'Approved', 'converted' => 'Ordered', 'rejected' => 'Rejected'] as $k => $l): ?><a class="chip <?= $status === $k ? 'active' : '' ?>" href="<?= e(query_with(['status' => $k ?: null])) ?>"><?= $l ?></a><?php endforeach; ?></div></div>
  <?= data_table([
      'Requisition' => fn($r) => '<a class="link" href="' . e(app_url('/purchase/requisition_view.php?id=' . $r['id'])) . '">' . e($r['pr_number']) . '</a>' . ($r['source'] === 'ai' ? ' <span class="badge badge-orange">AI</span>' : '') . '<div class="cell-sub">' . e(fmt_date($r['created_at'])) . '</div>',
      'For' => fn($r) => e($r['branch']), 'Supplier' => fn($r) => e($r['supplier'] ?? 'To be chosen'), 'Reason' => fn($r) => e($r['reason']), 'Requested by' => fn($r) => e($r['requester'] ?? 'AI agent'),
      '#Value' => fn($r) => format_money($r['total_amount']), 'Status' => fn($r) => status_badge($r['status']) . ($r['po_number'] ? '<div class="cell-sub">' . e($r['po_number']) . '</div>' : ''),
  ], $list, 'No requisitions', 'Raise one, or let the inventory agent propose them.', 'clipboard-list') ?>
</div>
<?php if (can('requisitions.create')) {
    $sup = ['' => 'Choose later'] + db()->query('SELECT id, name FROM suppliers WHERE is_active = 1 ORDER BY name')->fetchAll(PDO::FETCH_KEY_PAIR);
    echo modal('newPr', 'New purchase requisition', '<div class="form-row">' . select_field('Receive at', 'branch_id', branch_options(), current_branch_id() ?? array_key_first(branch_options())) . select_field('Preferred supplier', 'supplier_id', $sup) . field('Needed by', 'needed_by', 'date') . '</div>' . item_rows(8) . field('Reason', 'reason', 'text', '', 'required'), 'create', 'Submit for approval');
}
require __DIR__ . '/../includes/footer.php';
