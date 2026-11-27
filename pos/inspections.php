<?php
/** Returned goods held out of saleable stock until someone decides what they are. */
require_once __DIR__ . '/../includes/widgets.php';
require_once __DIR__ . '/../includes/analytics.php';
require_permission(['returns.approve', 'inventory.adjust']);

const DISPOSITIONS = ['pending' => 'Awaiting inspection', 'sellable' => 'Sellable', 'damaged' => 'Damaged', 'defective' => 'Defective', 'supplier_return' => 'Return to supplier'];

handle_actions([
    'inspect' => [['returns.approve', 'inventory.adjust'], function ($p) {
        $r = rows('SELECT * FROM return_inspections WHERE id = ? FOR UPDATE', [input_int($p, 'id')])[0] ?? null; need((bool) $r, 'Not found.'); assert_branch_access((int) $r['branch_id']);
        $d = input($p, 'disposition'); need(isset(DISPOSITIONS[$d]) && $d !== 'pending', 'Choose an outcome.'); need($r['disposition'] !== 'sellable', 'Already back on sale.');
        if ($d === 'sellable') {
            need((int) scalar('SELECT damaged_qty FROM branch_stock WHERE variant_id = ? AND branch_id = ?', [$r['variant_id'], $r['branch_id']]) >= (int) $r['quantity'], 'The held stock is no longer there.');
            apply_stock_change(db(), (int) $r['variant_id'], -(int) $r['quantity'], 'adjustment', 'inspection', (int) $r['id'], 'Passed inspection', 'damaged', (int) $r['branch_id']);
            apply_stock_change(db(), (int) $r['variant_id'], (int) $r['quantity'], 'adjustment', 'inspection', (int) $r['id'], 'Passed inspection', 'saleable', (int) $r['branch_id']);
        }
        db()->prepare('UPDATE return_inspections SET disposition = ?, note = ?, inspected_by = ?, inspected_at = NOW() WHERE id = ?')->execute([$d, input($p, 'note') ?: null, current_user()['id'], $r['id']]);
        return [variant_name((int) $r['variant_id']) . ' marked as ' . strtolower(DISPOSITIONS[$d]) . '.'];
    }],
]);

$f = input($_GET, 'status', 'pending');
$where = isset(DISPOSITIONS[$f]) ? 'i.disposition = ' . db()->quote($f) : '1=1';
$list = rows("SELECT i.*, " . VNAME . " AS product, v.sku, b.name AS branch, r.return_number, r.id AS rid, u.full_name AS inspector FROM return_inspections i JOIN product_variants v ON v.id = i.variant_id JOIN products p ON p.id = v.product_id JOIN branches b ON b.id = i.branch_id LEFT JOIN sale_returns r ON r.id = i.return_id LEFT JOIN users u ON u.id = i.inspected_by WHERE $where" . branch_and('i') . ' ORDER BY i.id DESC LIMIT 200');

$pageTitle = 'Returns Inspection';
require __DIR__ . '/../includes/header.php';
page_header('Returns inspection', 'Returned items stay out of saleable stock until inspected.', '<a class="btn btn-secondary" href="' . e(app_url('/pos/returns.php')) . '">Returns</a>');
echo '<div class="chip-group mb-4">'; foreach (DISPOSITIONS + ['all' => 'All'] as $k => $l) echo '<a class="chip ' . ($f === $k ? 'active' : '') . '" href="?status=' . $k . '">' . e($l) . '</a>'; echo '</div>';
echo card('Items', data_table(['Product' => fn($r) => e($r['product']) . '<div class="cell-sub mono">' . e($r['sku']) . '</div>', 'Return' => fn($r) => $r['rid'] ? '<a class="link" href="' . e(app_url('/pos/return_view.php?id=' . $r['rid'])) . '">' . e($r['return_number']) . '</a>' : '—', 'Location' => fn($r) => e($r['branch']), '#Qty' => fn($r) => (int) $r['quantity'], 'Outcome' => fn($r) => e(DISPOSITIONS[$r['disposition']] ?? $r['disposition']) . ($r['inspector'] ? '<div class="cell-sub">' . e($r['inspector']) . ($r['note'] ? ' · ' . e($r['note']) : '') . '</div>' : ''),
    'Decide' => function ($r) { if ($r['disposition'] === 'sellable') return ''; $h = '<form method="post" class="flex gap-2">' . csrf_field() . '<input type="hidden" name="action" value="inspect"><input type="hidden" name="id" value="' . (int) $r['id'] . '"><select class="form-control sm" name="disposition">'; foreach (DISPOSITIONS as $k => $l) if ($k !== 'pending') $h .= '<option value="' . $k . '">' . e($l) . '</option>'; return $h . '</select><input class="form-control sm" name="note" placeholder="Note"><button class="btn btn-primary btn-sm">Save</button></form>'; }], $list, 'Nothing to inspect', '', 'check-circle-2'), 'Damaged or defective goods can then be written off under Stock adjustments, or sent back from Purchasing → Returns to supplier.');
require __DIR__ . '/../includes/footer.php';
