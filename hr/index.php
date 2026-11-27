<?php
/** People: employees by department, attendance, leave and payroll (with EPF / ETF). */
require_once __DIR__ . '/../includes/widgets.php';
require_once __DIR__ . '/../includes/analytics.php';
require_permission('hr.view');

const DEPARTMENTS = ['Management', 'Sales and marketing', 'Procurement and purchasing', 'Inventory and warehouse', 'Store operations', 'Finance and accounting', 'Customer service'];
$mayPay = can('payroll.manage');

handle_actions([
    'employee' => ['hr.manage', function ($p) {
        $id = input_int($p, 'id'); $name = input($p, 'full_name'); $br = input_int($p, 'branch_id'); $dept = input($p, 'department');
        need($name !== '' && in_array($dept, DEPARTMENTS, true) && isset(branches_all()[$br]), 'Name, department and branch are required.'); assert_branch_access($br);
        $f = [$br, $name, $dept, input($p, 'position') ?: 'Staff', input($p, 'phone') ?: null];
        if ($id) { $e = scalar('SELECT branch_id FROM employees WHERE id = ?', [$id]); need((bool) $e, 'Not found.'); assert_branch_access((int) $e);
            db()->prepare('UPDATE employees SET branch_id=?, full_name=?, department=?, position=?, phone=?, is_active=? WHERE id=?')->execute([...$f, empty($p['is_active']) ? 0 : 1, $id]);
            if (can('payroll.manage')) db()->prepare('UPDATE employees SET basic_salary=?, allowance=? WHERE id=?')->execute([max(0, input_float($p, 'basic_salary')), max(0, input_float($p, 'allowance')), $id]);
            return ["$name updated."]; }
        $no = 'ABC' . sprintf('%03d', 1 + (int) scalar('SELECT COALESCE(MAX(id),0) FROM employees'));
        db()->prepare('INSERT INTO employees (emp_no, branch_id, full_name, department, position, phone, basic_salary, allowance, joined_date) VALUES (?,?,?,?,?,?,?,?,CURDATE())')->execute([$no, ...$f, can('payroll.manage') ? max(0, input_float($p, 'basic_salary')) : 0, can('payroll.manage') ? max(0, input_float($p, 'allowance')) : 0]);
        return ["$name added as $no."];
    }],
    'attendance' => ['hr.manage', function ($p) {
        $date = input_date($p, 'work_date', date('Y-m-d')); need($date <= date('Y-m-d'), 'Attendance cannot be in the future.'); $n = 0;
        foreach ((array) ($p['status'] ?? []) as $eid => $st) {
            if (!in_array($st, ['present', 'late', 'absent', 'leave'], true)) continue;
            $br = scalar('SELECT branch_id FROM employees WHERE id = ?', [(int) $eid]); if (!$br) continue; assert_branch_access((int) $br);
            $in = preg_match('/^\d\d:\d\d$/', $p['in'][$eid] ?? '') ? $p['in'][$eid] : null; $out = preg_match('/^\d\d:\d\d$/', $p['out'][$eid] ?? '') ? $p['out'][$eid] : null;
            db()->prepare('INSERT INTO attendance (employee_id, work_date, check_in, check_out, status) VALUES (?,?,?,?,?) ON DUPLICATE KEY UPDATE check_in=VALUES(check_in), check_out=VALUES(check_out), status=VALUES(status)')->execute([(int) $eid, $date, $in, $out, $st]); $n++;
        }
        need($n > 0, 'Mark at least one person.'); return ["Attendance saved for $n employee(s)."];
    }],
    'leave' => ['hr.view', function ($p) {
        $e = input_int($p, 'employee_id'); $f = input_date($p, 'from_date'); $t = input_date($p, 'to_date'); need($e && $f && $t && $t >= $f, 'Choose the employee and dates.');
        $br = scalar('SELECT branch_id FROM employees WHERE id = ?', [$e]); need((bool) $br, 'Not found.'); assert_branch_access((int) $br);
        db()->prepare('INSERT INTO leave_requests (employee_id, from_date, to_date, type, reason) VALUES (?,?,?,?,?)')->execute([$e, $f, $t, input($p, 'type', 'annual'), input($p, 'reason') ?: null]); return ['Leave request submitted.'];
    }],
    'decide_leave' => ['hr.manage', function ($p) {
        $l = rows("SELECT l.*, e.branch_id FROM leave_requests l JOIN employees e ON e.id = l.employee_id WHERE l.id = ? AND l.status = 'pending'", [input_int($p, 'id')])[0] ?? null; need((bool) $l, 'Already decided.'); assert_branch_access((int) $l['branch_id']);
        $d = input($p, 'decision') === 'approved' ? 'approved' : 'rejected'; db()->prepare('UPDATE leave_requests SET status = ?, decided_by = ? WHERE id = ?')->execute([$d, current_user()['id'], $l['id']]); return ["Leave $d."];
    }],
    'payroll' => ['payroll.manage', function ($p) {
        $period = input($p, 'period'); need((bool) preg_match('/^\d{4}-\d{2}$/', $period) && $period <= date('Y-m'), 'Choose a month up to the current one.'); need(!scalar('SELECT COUNT(*) FROM payroll_runs WHERE period = ?', [$period]), "Payroll for $period already exists.");
        db()->prepare('INSERT INTO payroll_runs (period, created_by) VALUES (?,?)')->execute([$period, current_user()['id']]); $run = (int) db()->lastInsertId(); $g = $n = $er = 0;
        foreach (rows('SELECT * FROM employees WHERE is_active = 1') as $e) {
            $basic = (float) $e['basic_salary']; $allow = (float) $e['allowance']; $days = (int) date('t', strtotime("$period-01"));
            $absent = (int) scalar("SELECT COUNT(*) FROM attendance WHERE employee_id = ? AND status = 'absent' AND DATE_FORMAT(work_date, '%Y-%m') = ?", [$e['id'], $period]);
            $noPay = round($basic / $days * $absent, 2); $earn = $basic - $noPay; $ee = round($earn * 0.08, 2); $emp = round($earn * 0.12, 2); $etf = round($earn * 0.03, 2); $net = round($earn + $allow - $ee, 2);
            db()->prepare('INSERT INTO payslips (run_id, employee_id, basic, allowance, no_pay, epf_employee, epf_employer, etf, net_pay) VALUES (?,?,?,?,?,?,?,?,?)')->execute([$run, $e['id'], $basic, $allow, $noPay, $ee, $emp, $etf, $net]);
            $g += $earn + $allow; $n += $net; $er += $emp + $etf;
        }
        db()->prepare('UPDATE payroll_runs SET total_gross = ?, total_net = ?, total_employer = ? WHERE id = ?')->execute([$g, $n, $er, $run]);
        return ["Draft payroll for $period created. Review it, then mark it paid.", '/hr/index.php?tab=payroll&run=' . $run];
    }],
    'pay_run' => ['payroll.manage', function ($p) { $s = db()->prepare("UPDATE payroll_runs SET status = 'paid', paid_at = CURDATE() WHERE id = ? AND status = 'draft'"); $s->execute([input_int($p, 'id')]); need($s->rowCount() > 0, 'Already paid.'); return ['Payroll marked as paid and posted to the accounts.']; }],
    'delete_run' => ['payroll.manage', function ($p) { $s = db()->prepare("DELETE FROM payroll_runs WHERE id = ? AND status = 'draft'"); $s->execute([input_int($p, 'id')]); need($s->rowCount() > 0, 'Only a draft can be deleted.'); return ['Draft payroll deleted.', '/hr/index.php?tab=payroll']; }],
]);

$tab = input($_GET, 'tab', 'employees');
$tabs = ['employees' => ['Employees', 'users'], 'attendance' => ['Attendance', 'calendar-check'], 'leave' => ['Leave', 'plane'], 'roster' => ['Shift roster', 'calendar-range']];
if ($mayPay) $tabs['payroll'] = ['Payroll', 'banknote'];
if (!isset($tabs[$tab])) $tab = 'employees';
$emps = rows('SELECT e.*, b.name AS branch FROM employees e JOIN branches b ON b.id = e.branch_id WHERE 1=1' . branch_and('e') . ' ORDER BY e.is_active DESC, b.is_main DESC, b.name, e.full_name');
$empOpts = array_column(array_filter($emps, fn($e) => $e['is_active']), 'full_name', 'id');

$pageTitle = 'People & Payroll';
require __DIR__ . '/../includes/header.php';
page_header('People & payroll', 'Staff, attendance, leave, shifts and monthly pay.', ask_ai('Which branches have insufficient staff scheduled for this weekend?') . (can('hr.manage') && $tab === 'employees' ? '<button class="btn btn-primary" type="button" data-modal-open="#empNew">' . icon('user-plus', 16) . ' Add employee</button>' : ''));
echo tab_bar($tabs, $tab);
echo '<script>document.querySelectorAll(".subnav-item").forEach(a=>{if(a.href.includes("tab=roster"))a.href=' . json_encode(app_url('/hr/roster.php')) . '});</script>';

$empForm = fn(array $e = []) => field('Full name', 'full_name', 'text', $e['full_name'] ?? '', 'required') . '<div class="form-row">' . select_field('Department', 'department', array_combine(DEPARTMENTS, DEPARTMENTS), $e['department'] ?? 'Store operations') . select_field('Branch', 'branch_id', branch_options(), $e['branch_id'] ?? 1) . '</div><div class="form-row">' . field('Position', 'position', 'text', $e['position'] ?? '') . field('Phone', 'phone', 'text', $e['phone'] ?? '') . '</div>'
    . (can('payroll.manage') ? '<div class="form-row">' . field('Basic salary', 'basic_salary', 'number', $e['basic_salary'] ?? '', 'step="0.01" min="0"') . field('Allowance', 'allowance', 'number', $e['allowance'] ?? '', 'step="0.01" min="0"') . '</div>' : '') . ($e ? '<label class="check mb-3"><input type="checkbox" name="is_active" value="1" ' . ($e['is_active'] ? 'checked' : '') . '> Currently employed</label>' : '');

if ($tab === 'employees') {
    $cols = ['Employee' => fn($e) => '<strong>' . e($e['full_name']) . '</strong><div class="cell-sub">' . e($e['emp_no']) . ' · ' . e($e['position']) . '</div>', 'Department' => fn($e) => e($e['department']), 'Branch' => fn($e) => e($e['branch']), 'Phone' => fn($e) => e($e['phone']),
        'Present (30 days)' => fn($e) => (int) scalar("SELECT COUNT(*) FROM attendance WHERE employee_id = ? AND status IN ('present','late') AND work_date >= CURDATE() - INTERVAL 30 DAY", [$e['id']])];
    if ($mayPay) $cols['#Basic salary'] = fn($e) => format_money($e['basic_salary']);
    $cols['Status'] = fn($e) => status_badge($e['is_active'] ? 'active' : 'inactive');
    if (can('hr.manage')) $cols[''] = fn($e) => '<button class="btn btn-secondary btn-sm" data-modal-open="#emp' . (int) $e['id'] . '">Edit</button>' . modal('emp' . (int) $e['id'], 'Edit employee', $empForm($e), 'employee', 'Save', ['id' => $e['id']]);
    echo card('Employees', data_table($cols, $emps, 'No employees'), count($emps) . ' people');
    echo modal('empNew', 'Add employee', $empForm(), 'employee', 'Add');
} elseif ($tab === 'attendance') {
    $date = input_date($_GET, 'date', date('Y-m-d'));
    $att = array_column(rows('SELECT * FROM attendance WHERE work_date = ?', [$date]), null, 'employee_id');
    $rostered = array_column(rows('SELECT employee_id, CONCAT(TIME_FORMAT(start_time, "%H:%i"), "–", TIME_FORMAT(end_time, "%H:%i")) AS s FROM roster WHERE work_date = ?', [$date]), 's', 'employee_id');
    echo '<form method="get" class="card tight mb-4 filter-bar"><input type="hidden" name="tab" value="attendance"><div class="range-inputs">Date <input class="form-control sm" type="date" name="date" value="' . e($date) . '" onchange="this.form.submit()"></div></form>';
    echo '<form method="post">' . csrf_field() . '<input type="hidden" name="action" value="attendance"><input type="hidden" name="work_date" value="' . e($date) . '">' . card('Attendance · ' . fmt_date($date), data_table(['Employee' => fn($e) => e($e['full_name']) . '<div class="cell-sub">' . e($e['branch']) . '</div>', 'Rostered' => fn($e) => e($rostered[$e['id']] ?? '—'),
        'Status' => function ($e) use ($att) { $c = $att[$e['id']]['status'] ?? ''; $h = '<select class="form-control sm" name="status[' . (int) $e['id'] . ']"' . (can('hr.manage') ? '' : ' disabled') . '>'; foreach (['' => 'Not marked', 'present' => 'Present', 'late' => 'Late', 'absent' => 'Absent', 'leave' => 'On leave'] as $k => $l) $h .= '<option value="' . $k . '"' . ($c === $k ? ' selected' : '') . '>' . $l . '</option>'; return $h . '</select>'; },
        'In' => fn($e) => '<input class="form-control sm" type="time" name="in[' . (int) $e['id'] . ']" value="' . e(substr($att[$e['id']]['check_in'] ?? '', 0, 5)) . '">', 'Out' => fn($e) => '<input class="form-control sm" type="time" name="out[' . (int) $e['id'] . ']" value="' . e(substr($att[$e['id']]['check_out'] ?? '', 0, 5)) . '">'], array_values(array_filter($emps, fn($e) => $e['is_active']))), '', can('hr.manage') ? '<button class="btn btn-primary btn-sm">Save attendance</button>' : '') . '</form>';
} elseif ($tab === 'leave') {
    $list = rows('SELECT l.*, e.full_name, b.name AS branch FROM leave_requests l JOIN employees e ON e.id = l.employee_id JOIN branches b ON b.id = e.branch_id WHERE 1=1' . branch_and('e') . " ORDER BY (l.status = 'pending') DESC, l.from_date DESC LIMIT 100");
    echo card('Leave requests', data_table(['Employee' => fn($l) => e($l['full_name']) . '<div class="cell-sub">' . e($l['branch']) . '</div>', 'Type' => fn($l) => e(ucfirst($l['type'])), 'Dates' => fn($l) => e(fmt_date($l['from_date']) . ' – ' . fmt_date($l['to_date'])), 'Reason' => fn($l) => e($l['reason']), 'Status' => fn($l) => status_badge($l['status']), '' => fn($l) => $l['status'] === 'pending' && can('hr.manage') ? post_button('decide_leave', ['id' => $l['id'], 'decision' => 'approved'], 'Approve', 'btn-success btn-sm') . ' ' . post_button('decide_leave', ['id' => $l['id'], 'decision' => 'rejected'], 'Reject', 'btn-secondary btn-sm') : ''], $list, 'No leave requests'), '', '<button class="btn btn-primary btn-sm" data-modal-open="#leaveModal">New request</button>');
    echo modal('leaveModal', 'Leave request', select_field('Employee', 'employee_id', $empOpts) . '<div class="form-row">' . field('From', 'from_date', 'date', '', 'required') . field('To', 'to_date', 'date', '', 'required') . select_field('Type', 'type', ['annual' => 'Annual', 'casual' => 'Casual', 'medical' => 'Medical', 'unpaid' => 'Unpaid']) . '</div>' . field('Reason', 'reason'), 'leave', 'Submit');
} elseif ($tab === 'payroll' && $mayPay) {
    $run = input_int($_GET, 'run');
    $runs = rows('SELECT * FROM payroll_runs ORDER BY period DESC');
    echo card('Payroll runs', data_table(['Month' => fn($r) => '<a class="link" href="?tab=payroll&run=' . (int) $r['id'] . '">' . e(date('F Y', strtotime($r['period'] . '-01'))) . '</a>', '#Gross' => fn($r) => format_money($r['total_gross']), '#Net pay' => fn($r) => format_money($r['total_net']), '#Employer EPF + ETF' => fn($r) => format_money($r['total_employer']), 'Status' => fn($r) => status_badge($r['status']), '' => fn($r) => $r['status'] === 'draft' ? post_button('pay_run', ['id' => $r['id']], 'Mark paid', 'btn-primary btn-sm', 'Mark this payroll as paid?') . ' ' . post_button('delete_run', ['id' => $r['id']], 'Delete', 'btn-secondary btn-sm', 'Delete this draft?') : ''], $runs, 'No payroll yet'), 'EPF 8% employee + 12% employer, ETF 3%. Unpaid absences are deducted. Confirm rates and PAYE with your accountant.', '<button class="btn btn-primary btn-sm" data-modal-open="#payModal">Run payroll</button>');
    if ($run) echo card('Payslips', data_table(['Employee' => fn($s) => e($s['full_name']), '#Basic' => fn($s) => format_money($s['basic']), '#Allowance' => fn($s) => format_money($s['allowance']), '#No pay' => fn($s) => format_money($s['no_pay']), '#EPF 8%' => fn($s) => format_money($s['epf_employee']), '#EPF 12%' => fn($s) => format_money($s['epf_employer']), '#ETF 3%' => fn($s) => format_money($s['etf']), '#Net pay' => fn($s) => '<strong>' . format_money($s['net_pay']) . '</strong>'], rows('SELECT s.*, e.full_name FROM payslips s JOIN employees e ON e.id = s.employee_id WHERE s.run_id = ? ORDER BY e.full_name', [$run])), '', '<button class="btn btn-secondary btn-sm no-print" onclick="window.print()">Print</button>');
    echo modal('payModal', 'Run payroll', field('Month', 'period', 'month', date('Y-m', strtotime('first day of last month')), 'required'), 'payroll', 'Create draft');
}
require __DIR__ . '/../includes/footer.php';
