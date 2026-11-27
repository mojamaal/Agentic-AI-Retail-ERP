<?php
/** Weekly shift roster with minimum-staffing warnings. */
require_once __DIR__ . '/../includes/widgets.php';
require_once __DIR__ . '/../includes/analytics.php';
require_permission('hr.view');

handle_actions([
    'save' => ['hr.manage', function ($p) {
        $start = input_date($p, 'week'); need((bool) $start, 'Invalid week.'); $n = 0;
        foreach ((array) ($p['emp'] ?? []) as $eid) {
            $eid = (int) $eid; $br = scalar('SELECT branch_id FROM employees WHERE id = ?', [$eid]); if (!$br) continue; assert_branch_access((int) $br);
            for ($d = 0; $d < 7; $d++) {
                $date = date('Y-m-d', strtotime("$start +$d days"));
                if (!empty($p['on'][$eid][$date])) { $s = db()->prepare('INSERT IGNORE INTO roster (employee_id, branch_id, work_date) VALUES (?,?,?)'); $s->execute([$eid, $br, $date]); $n += $s->rowCount(); }
                else { $s = db()->prepare('DELETE FROM roster WHERE employee_id = ? AND work_date = ?'); $s->execute([$eid, $date]); $n += $s->rowCount(); }
            }
        }
        return [$n ? "Roster updated ($n change(s))." : 'No changes.'];
    }],
]);

$week = input_date($_GET, 'week', date('Y-m-d', strtotime('monday this week')));
$week = date('Y-m-d', strtotime('monday this week', strtotime($week)));
$days = array_map(fn($d) => date('Y-m-d', strtotime("$week +$d days")), range(0, 6));
$emps = rows('SELECT e.*, b.name AS branch FROM employees e JOIN branches b ON b.id = e.branch_id WHERE e.is_active = 1' . branch_and('e') . ' ORDER BY b.is_main DESC, b.name, e.position, e.full_name');
$on = []; foreach (rows('SELECT employee_id, work_date FROM roster WHERE work_date BETWEEN ? AND ?', [$days[0], $days[6]]) as $r) $on[$r['employee_id']][$r['work_date']] = 1;
$leave = []; foreach (rows("SELECT * FROM leave_requests WHERE status = 'approved' AND to_date >= ? AND from_date <= ?", [$days[0], $days[6]]) as $l) foreach ($days as $d) if ($d >= $l['from_date'] && $d <= $l['to_date']) $leave[$l['employee_id']][$d] = 1;
$gaps = staffing_gaps(max($days[0], date('Y-m-d')), max($days[6], date('Y-m-d')), current_branch_id());

$pageTitle = 'Shift Roster';
require __DIR__ . '/../includes/header.php';
page_header('Shift roster', 'Week of ' . e(fmt_date($week)), ask_ai('Check staffing from ' . $days[0] . ' to ' . $days[6] . ' and propose shifts to fill any gaps', 'Fill gaps with AI') . '<a class="btn btn-secondary" href="' . e(app_url('/hr/index.php')) . '">Employees</a>');
echo '<div class="flex gap-2 mb-4"><a class="btn btn-secondary btn-sm" href="?week=' . date('Y-m-d', strtotime("$week -7 days")) . '">' . icon('chevron-left', 14) . ' Previous</a><a class="btn btn-secondary btn-sm" href="?">This week</a><a class="btn btn-secondary btn-sm" href="?week=' . date('Y-m-d', strtotime("$week +7 days")) . '">Next ' . icon('chevron-right', 14) . '</a></div>';
if ($gaps) echo '<div class="alert alert-warning">' . icon('users', 18) . '<span><strong>Understaffed:</strong> ' . e(implode(' · ', array_map(fn($g) => "{$g['branch']} {$g['day']} " . date('j M', strtotime($g['date'])) . " ({$g['scheduled']}/{$g['required']})", $gaps))) . '</span></div>';
$cols = ['Employee' => fn($e) => '<input type="hidden" name="emp[]" value="' . (int) $e['id'] . '"><strong>' . e($e['full_name']) . '</strong><div class="cell-sub">' . e($e['branch']) . ' · ' . e($e['position']) . '</div>'];
foreach ($days as $d) $cols[date('D j', strtotime($d))] = fn($e) => isset($leave[$e['id']][$d]) ? '<span class="badge badge-info">Leave</span>' : '<input type="checkbox" aria-label="Rostered" name="on[' . (int) $e['id'] . '][' . $d . ']" value="1"' . (isset($on[$e['id']][$d]) ? ' checked' : '') . (can('hr.manage') ? '' : ' disabled') . ' style="width:18px;height:18px;accent-color:var(--orange)">';
echo '<form method="post">' . csrf_field() . '<input type="hidden" name="action" value="save"><input type="hidden" name="week" value="' . e($week) . '">' . card('Who works when', data_table($cols, $emps, 'No employees'), 'Ticked = 09:00–18:00 shift', can('hr.manage') ? '<button class="btn btn-primary btn-sm">Save roster</button>' : '') . '</form>';
require __DIR__ . '/../includes/footer.php';
