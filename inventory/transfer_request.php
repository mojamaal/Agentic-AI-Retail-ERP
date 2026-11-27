<?php
/** A branch asks another location for stock. No stock moves until approved and dispatched. */
require_once __DIR__ . '/../includes/widgets.php';
require_once __DIR__ . '/../includes/transfers.php';
require_permission('transfers.manage');
$to = require_single_branch();

handle_actions([
    'request' => ['transfers.manage', function ($p) use ($to) {
        $from = input_int($p, 'from_branch_id');
        need(isset(branches_all()[$from]), 'Choose where the stock should come from.');
        $id = request_stock_transfer(db(), $from, $to, posted_items($p), input($p, 'note'));
        return ['Transfer requested. ' . branches_all()[$from]['name'] . ' will approve and dispatch it.', '/inventory/transfer_view.php?id=' . $id];
    }],
]);

$sources = array_filter(branch_options(false, false), fn($id) => $id !== $to, ARRAY_FILTER_USE_KEY);
$pageTitle = 'Request Stock';
require __DIR__ . '/../includes/header.php';
page_header('Request stock', 'Ask another location to send goods to ' . e(branch_scope_label()) . '.', ask_ai('Find products that are short in ' . branch_scope_label() . ' but available elsewhere'), [['Branch transfers', '/inventory/transfers.php'], ['Request', null]]);
?>
<form method="post" class="card" style="max-width:760px">
  <?= csrf_field() ?><input type="hidden" name="action" value="request">
  <?= select_field('Request from', 'from_branch_id', $sources) ?>
  <?= item_rows(8) ?>
  <?= field('Note', 'note', 'text', '', 'maxlength="255" placeholder="Why is it needed?"') ?>
  <div class="form-actions"><button class="btn btn-primary" type="submit"><?= icon('send', 16) ?> Send request</button></div>
</form>
<?php require __DIR__ . '/../includes/footer.php';
