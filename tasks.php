<?php
require_once __DIR__ . '/includes/widgets.php';
require_once __DIR__ . '/includes/analytics.php';
require_permission('ai.use');

$me = (int) current_user()['id'];
$seeAll = can('dashboard.view');
handle_actions([
    'create' => ['ai.use', function ($p) use ($me, $seeAll) {
        $t = input($p, 'title'); need($t !== '', 'Enter the task.');
        $who = $seeAll ? (input_int($p, 'assigned_to') ?: null) : $me;
        db()->prepare('INSERT INTO tasks (branch_id, title, detail, assigned_to, due_date, created_by) VALUES (?,?,?,?,?,?)')->execute([current_branch_id() ?? (int) current_user()['branch_id'], $t, input($p, 'detail') ?: null, $who, input_date($p, 'due_date'), $me]);
        return ['Task added.'];
    }],
    'done' => ['ai.use', function ($p) use ($me, $seeAll) {
        $s = db()->prepare("UPDATE tasks SET status = 'done', done_at = NOW() WHERE id = ? AND status = 'open'" . ($seeAll ? '' : " AND (assigned_to = $me OR created_by = $me)")); $s->execute([input_int($p, 'id')]); need($s->rowCount() > 0, 'You cannot complete that task.'); return ['Task completed.'];
    }],
]);

$f = input($_GET, 'status', 'open') === 'done' ? 'done' : 'open';
$list = rows("SELECT t.*, u.full_name AS assignee, b.name AS branch FROM tasks t LEFT JOIN users u ON u.id = t.assigned_to JOIN branches b ON b.id = t.branch_id WHERE t.status = ?" . ($seeAll ? branch_and('t') : " AND (t.assigned_to = $me OR t.created_by = $me)") . ' ORDER BY t.due_date IS NULL, t.due_date, t.id DESC LIMIT 200', [$f]);
$pageTitle = 'Tasks';
require __DIR__ . '/includes/header.php';
page_header('Tasks', $seeAll ? 'Follow-ups across the business, including those created by the agents.' : 'Your follow-ups.', '<button class="btn btn-primary" type="button" data-modal-open="#taskModal">' . icon('plus', 16) . ' New task</button>');
echo '<div class="chip-group mb-4"><a class="chip ' . ($f === 'open' ? 'active' : '') . '" href="?status=open">Open</a><a class="chip ' . ($f === 'done' ? 'active' : '') . '" href="?status=done">Done</a></div>';
echo card('Tasks', data_table(['Task' => fn($t) => '<strong>' . e($t['title']) . '</strong>' . (str_starts_with($t['source'], 'a') ? ' <span class="badge badge-orange">AI</span>' : '') . '<div class="cell-sub">' . e($t['detail']) . '</div>', 'Branch' => fn($t) => e($t['branch']), 'Assigned to' => fn($t) => e($t['assignee'] ?? 'Unassigned'), 'Due' => fn($t) => '<span class="' . ($t['status'] === 'open' && $t['due_date'] && $t['due_date'] < date('Y-m-d') ? 'text-error fw-700' : '') . '">' . e(fmt_date($t['due_date'])) . '</span>', '' => fn($t) => $t['status'] === 'open' ? post_button('done', ['id' => $t['id']], icon('check', 14) . ' Done', 'btn-secondary btn-sm') : e(fmt_datetime($t['done_at']))], $list, 'No tasks', '', 'list-todo'));
$staff = ['' => 'Unassigned'] + db()->query('SELECT id, full_name FROM users WHERE is_active = 1 ORDER BY full_name')->fetchAll(PDO::FETCH_KEY_PAIR);
echo modal('taskModal', 'New task', field('Task', 'title', 'text', '', 'required maxlength="190"') . field('Details', 'detail', 'textarea') . '<div class="form-row">' . ($seeAll ? select_field('Assign to', 'assigned_to', $staff) : '') . field('Due', 'due_date', 'date') . '</div>', 'create', 'Add task');
require __DIR__ . '/includes/footer.php';
