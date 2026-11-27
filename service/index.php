<?php
/** Customer service and after-sales: complaints, warranty claims, repairs, enquiries. */
require_once __DIR__ . '/../includes/widgets.php';
require_once __DIR__ . '/../includes/analytics.php';
require_permission('support.view');

handle_actions([
    'create' => ['support.view', function ($p) {
        $sub = input($p, 'subject'); need($sub !== '', 'Enter a subject.');
        $br = current_branch_id() ?? (int) current_user()['branch_id'];
        $inv = input($p, 'invoice_number'); $sale = $inv !== '' ? scalar('SELECT id FROM sales WHERE invoice_number = ?', [$inv]) : null; need($inv === '' || $sale, 'That invoice number was not found.');
        $n = next_document_number(setting('ticket_prefix', 'TKT'), 'support_tickets', 'ticket_number', $br);
        db()->prepare('INSERT INTO support_tickets (ticket_number, branch_id, customer_id, sale_id, type, priority, subject, description, assigned_to, due_date, created_by) VALUES (?,?,?,?,?,?,?,?,?,?,?)')
            ->execute([$n, $br, input_int($p, 'customer_id') ?: null, $sale ?: null, input($p, 'type', 'complaint'), input($p, 'priority', 'normal'), $sub, input($p, 'description') ?: null, input_int($p, 'assigned_to') ?: null, input_date($p, 'due_date', date('Y-m-d', strtotime('+3 days'))), current_user()['id']]);
        return ["Ticket $n opened.", '/service/index.php?id=' . db()->lastInsertId()];
    }],
    'update' => ['support.manage', function ($p) {
        $id = input_int($p, 'id'); $t = rows('SELECT * FROM support_tickets WHERE id = ?', [$id])[0] ?? null; need((bool) $t, 'Ticket not found.');
        $st = input($p, 'status'); need(in_array($st, ['open', 'in_progress', 'waiting', 'resolved', 'closed'], true), 'Choose a status.');
        $res = input($p, 'resolution'); need(!in_array($st, ['resolved', 'closed'], true) || $res !== '', 'Write how it was resolved.');
        db()->prepare("UPDATE support_tickets SET status = ?, priority = ?, assigned_to = ?, resolution = ?, resolved_at = IF(? IN ('resolved','closed'), COALESCE(resolved_at, NOW()), NULL) WHERE id = ?")->execute([$st, input($p, 'priority'), input_int($p, 'assigned_to') ?: null, $res ?: null, $st, $id]);
        return [$t['ticket_number'] . ' updated.'];
    }],
]);

$staff = ['' => 'Unassigned'] + db()->query('SELECT id, full_name FROM users WHERE is_active = 1 ORDER BY full_name')->fetchAll(PDO::FETCH_KEY_PAIR);
$pri = ['low' => 'Low', 'normal' => 'Normal', 'high' => 'High', 'urgent' => 'Urgent']; $types = ['complaint' => 'Complaint', 'warranty' => 'Warranty claim', 'repair' => 'Repair', 'enquiry' => 'Enquiry'];
$id = input_int($_GET, 'id');
$ticket = $id ? (rows('SELECT t.*, c.name AS customer, c.phone, s.invoice_number, u.full_name AS creator FROM support_tickets t LEFT JOIN customers c ON c.id = t.customer_id LEFT JOIN sales s ON s.id = t.sale_id LEFT JOIN users u ON u.id = t.created_by WHERE t.id = ?', [$id])[0] ?? null) : null;

$pageTitle = $ticket ? $ticket['ticket_number'] : 'Customer Service';
require __DIR__ . '/../includes/header.php';
if ($ticket) {
    page_header($ticket['ticket_number'], e($ticket['subject']) . ' · ' . status_badge($ticket['status']), ask_ai('Summarise ticket ' . $ticket['ticket_number'] . ' (' . $ticket['subject'] . ') and suggest the next step, checking the warranty and return policy'), [['Customer service', '/service/index.php'], [$ticket['ticket_number'], null]]);
    $items = $ticket['sale_id'] ? rows('SELECT ' . VNAME . ' AS product, si.quantity, p.warranty_months, s.sale_date FROM sale_items si JOIN sales s ON s.id = si.sale_id JOIN product_variants v ON v.id = si.variant_id JOIN products p ON p.id = v.product_id WHERE s.id = ?', [$ticket['sale_id']]) : [];
    echo '<div class="layout-2-1"><div><div class="card mb-4"><h4 class="mb-2">Details</h4><p>' . nl2br(e($ticket['description'])) . '</p><dl class="desc-list"><dt>Type</dt><dd>' . e($types[$ticket['type']] ?? $ticket['type']) . '</dd><dt>Customer</dt><dd>' . ($ticket['customer_id'] ? '<a class="link" href="' . e(app_url('/customers/view.php?id=' . $ticket['customer_id'])) . '">' . e($ticket['customer']) . '</a> · ' . e($ticket['phone']) : '—') . '</dd><dt>Invoice</dt><dd>' . ($ticket['invoice_number'] ? '<a class="link" href="' . e(app_url('/pos/sale_view.php?id=' . $ticket['sale_id'])) . '">' . e($ticket['invoice_number']) . '</a>' . (can('returns.create') ? ' · <a class="link" href="' . e(app_url('/pos/return_form.php?sale_id=' . $ticket['sale_id'])) . '">Start return / exchange</a>' : '') : '—') . '</dd><dt>Due</dt><dd>' . e(fmt_date($ticket['due_date'])) . '</dd><dt>Opened by</dt><dd>' . e($ticket['creator']) . ' · ' . e(fmt_datetime($ticket['created_at'])) . '</dd></dl></div>';
    if ($items) echo card('Items on the sale', data_table(['Product' => fn($i) => e($i['product']), '#Qty' => fn($i) => (int) $i['quantity'], 'Warranty' => fn($i) => $i['warranty_months'] ? (($u = date('Y-m-d', strtotime($i['sale_date'] . ' +' . $i['warranty_months'] . ' months'))) >= date('Y-m-d') ? '<span class="badge badge-success">Until ' . e(fmt_date($u)) . '</span>' : '<span class="badge badge-neutral">Expired</span>') : 'None'], $items));
    echo '</div>';
    if (can('support.manage')) echo '<form method="post" class="card">' . csrf_field() . '<input type="hidden" name="action" value="update"><input type="hidden" name="id" value="' . $id . '"><h4 class="mb-2">Work on it</h4>' . select_field('Status', 'status', ['open' => 'Open', 'in_progress' => 'In progress', 'waiting' => 'Waiting', 'resolved' => 'Resolved', 'closed' => 'Closed'], $ticket['status']) . select_field('Priority', 'priority', $pri, $ticket['priority']) . select_field('Assigned to', 'assigned_to', $staff, $ticket['assigned_to']) . field('Resolution / notes', 'resolution', 'textarea', $ticket['resolution']) . '<button class="btn btn-primary btn-block">Save</button></form>';
    echo '</div>';
} else {
    $f = input($_GET, 'status', 'open');
    $where = ['open' => "t.status IN ('open','in_progress','waiting')", 'overdue' => "t.status IN ('open','in_progress','waiting') AND t.due_date < CURDATE()", 'resolved' => "t.status IN ('resolved','closed')", 'all' => '1=1'][$f] ?? '1=1';
    $list = rows("SELECT t.*, c.name AS customer, u.full_name AS assignee FROM support_tickets t LEFT JOIN customers c ON c.id = t.customer_id LEFT JOIN users u ON u.id = t.assigned_to WHERE $where" . branch_and('t') . " ORDER BY FIELD(t.priority,'urgent','high','normal','low'), t.due_date LIMIT 200");
    page_header('Customer service', 'Complaints, warranty claims, repairs and enquiries.', ask_ai('Which service tickets need attention first?') . '<button class="btn btn-primary" type="button" data-modal-open="#tkModal">' . icon('plus', 16) . ' New ticket</button>');
    echo '<div class="chip-group mb-4">'; foreach (['open' => 'Open', 'overdue' => 'Overdue', 'resolved' => 'Resolved', 'all' => 'All'] as $k => $l) echo '<a class="chip ' . ($f === $k ? 'active' : '') . '" href="?status=' . $k . '">' . $l . '</a>'; echo '</div>';
    echo card('Tickets', data_table(['Ticket' => fn($t) => '<a class="link" href="?id=' . (int) $t['id'] . '">' . e($t['ticket_number']) . '</a><div class="cell-sub">' . e($types[$t['type']] ?? $t['type']) . '</div>', 'Subject' => fn($t) => e($t['subject']), 'Customer' => fn($t) => e($t['customer'] ?? '—'), 'Priority' => fn($t) => '<span class="badge badge-' . (['urgent' => 'error', 'high' => 'warning'][$t['priority']] ?? 'neutral') . '">' . e($pri[$t['priority']] ?? $t['priority']) . '</span>', 'Assigned' => fn($t) => e($t['assignee'] ?? '—'), 'Due' => fn($t) => '<span class="' . ($t['due_date'] < date('Y-m-d') && !in_array($t['status'], ['resolved', 'closed']) ? 'text-error fw-700' : '') . '">' . e(fmt_date($t['due_date'])) . '</span>', 'Status' => fn($t) => status_badge($t['status'])], $list, 'No tickets', '', 'life-buoy'));
    $custs = ['' => 'Not linked'] + db()->query("SELECT id, CONCAT(name, ' — ', COALESCE(phone,'')) FROM customers WHERE is_active = 1 ORDER BY name LIMIT 1000")->fetchAll(PDO::FETCH_KEY_PAIR);
    echo modal('tkModal', 'New service ticket', field('Subject', 'subject', 'text', '', 'required maxlength="190"') . '<div class="form-row">' . select_field('Type', 'type', $types) . select_field('Priority', 'priority', $pri, 'normal') . field('Due', 'due_date', 'date', date('Y-m-d', strtotime('+3 days'))) . '</div>' . select_field('Customer', 'customer_id', $custs) . '<div class="form-row">' . field('Invoice number (optional)', 'invoice_number') . select_field('Assign to', 'assigned_to', $staff) . '</div>' . field('Details', 'description', 'textarea'), 'create', 'Open ticket');
}
require __DIR__ . '/../includes/footer.php';
