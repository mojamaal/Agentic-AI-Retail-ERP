<?php
/** Small page-building helpers shared by the module screens. */
require_once __DIR__ . '/bootstrap.php';

/**
 * Handle a POST "action": CSRF, permission, one transaction, audit entry, flash, redirect.
 * $handlers: action => [permission, callable($post): string|array{0:string,1?:string}]
 *            the callable returns the success message (and optionally a URL to go to).
 */
function handle_actions(array $handlers): void
{
    if (!is_post()) return;
    verify_csrf();
    $action = input($_POST, 'action');
    if (!isset($handlers[$action])) return;
    [$perm, $fn] = $handlers[$action];
    require_permission($perm);
    $pdo = db();
    $back = $_SERVER['REQUEST_URI'] ?? app_url('/index.php');
    try {
        $pdo->beginTransaction();
        $r = (array) $fn($_POST);
        $pdo->commit();
        log_activity($action, $r[0]);
        flash('success', $r[0]);
        if (!empty($r[1])) $back = app_url($r[1]);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        if (!$e instanceof RuntimeException || $e instanceof PDOException) error_log("Action $action failed: " . $e->getMessage());
        flash('error', $e instanceof RuntimeException && !$e instanceof PDOException ? $e->getMessage() : 'Could not save that. Check the values and try again.');
    }
    header('Location: ' . $back);
    exit;
}

function need(bool $ok, string $message): void
{
    if (!$ok) throw new RuntimeException($message);
}

/** A one-button form that posts an action. */
function post_button(string $action, array $fields, string $label, string $class = 'btn-secondary btn-sm', string $confirm = ''): string
{
    $h = '<form method="post" class="inline"' . ($confirm ? ' data-confirm="' . e($confirm) . '"' : '') . '>' . csrf_field() . '<input type="hidden" name="action" value="' . e($action) . '">';
    foreach ($fields as $k => $v) $h .= '<input type="hidden" name="' . e($k) . '" value="' . e((string) $v) . '">';
    return $h . '<button type="submit" class="btn ' . $class . '">' . $label . '</button></form>';
}

/**
 * @param array $cols  header label => callable($row): string (already-escaped HTML). Prefix label with "#" for right-aligned numbers.
 */
function data_table(array $cols, array $rows, string $emptyTitle = 'Nothing to show', string $emptyHint = '', string $icon = 'inbox'): string
{
    if (!$rows) return empty_state($icon, $emptyTitle, $emptyHint);
    $h = '<div class="table-wrap"><table class="data-table"><thead><tr>';
    foreach (array_keys($cols) as $c) $h .= str_starts_with($c, '#') ? '<th class="num">' . e(substr($c, 1)) . '</th>' : '<th>' . e($c) . '</th>';
    $h .= '</tr></thead><tbody>';
    foreach ($rows as $r) {
        $h .= '<tr>';
        foreach ($cols as $c => $fn) $h .= '<td' . (str_starts_with($c, '#') ? ' class="num"' : '') . '>' . $fn($r) . '</td>';
        $h .= '</tr>';
    }
    return $h . '</tbody></table></div>';
}

function card(string $title, string $body, string $sub = '', string $actions = ''): string
{
    return '<div class="card flush mb-4"><div class="card-head"><div><h3>' . e($title) . '</h3>' . ($sub ? '<div class="sub">' . e($sub) . '</div>' : '') . '</div>' . ($actions ? '<div class="flex gap-2 flex-wrap">' . $actions . '</div>' : '') . '</div>' . $body . '</div>';
}

function field(string $label, string $name, string $type = 'text', mixed $value = '', string $attrs = ''): string
{
    $c = $type === 'textarea' ? '<textarea class="form-control" name="' . e($name) . '" rows="3" ' . $attrs . '>' . e((string) $value) . '</textarea>'
        : '<input class="form-control" type="' . e($type) . '" name="' . e($name) . '" value="' . e((string) $value) . '" ' . $attrs . '>';
    return '<div class="form-group"><label>' . e($label) . '</label>' . $c . '</div>';
}

/** @param array $options value => label */
function select_field(string $label, string $name, array $options, mixed $selected = '', string $attrs = ''): string
{
    $h = '<div class="form-group"><label>' . e($label) . '</label><select class="form-control" name="' . e($name) . '" ' . $attrs . '>';
    foreach ($options as $v => $l) $h .= '<option value="' . e((string) $v) . '"' . ((string) $v === (string) $selected ? ' selected' : '') . '>' . e((string) $l) . '</option>';
    return $h . '</select></div>';
}

function modal(string $id, string $title, string $fields, string $action, string $submit = 'Save', array $hidden = []): string
{
    $h = '<div class="modal-overlay" id="' . e($id) . '" hidden><div class="modal-card"><div class="modal-header"><h3>' . e($title) . '</h3><button type="button" class="icon-btn" data-modal-close aria-label="Close">' . icon('x', 16) . '</button></div>'
        . '<form method="post">' . csrf_field() . '<input type="hidden" name="action" value="' . e($action) . '">';
    foreach ($hidden as $k => $v) $h .= '<input type="hidden" name="' . e($k) . '" value="' . e((string) $v) . '">';
    return $h . $fields . '<div class="form-actions"><button type="button" class="btn btn-secondary" data-modal-close>Cancel</button><button type="submit" class="btn btn-primary">' . e($submit) . '</button></div></form></div></div>';
}

/** @param array $tabs key => [label, icon] */
function tab_bar(array $tabs, string $current, string $param = 'tab'): string
{
    $h = '<nav class="subnav" aria-label="Section">';
    foreach ($tabs as $k => [$label, $ic]) $h .= '<a class="subnav-item' . ($k === $current ? ' active' : '') . '" href="?' . e($param) . '=' . e($k) . '">' . icon($ic, 15) . '<span>' . e($label) . '</span></a>';
    return $h . '</nav>';
}

function ask_ai(string $prompt, string $label = 'Ask AI'): string
{
    return can('ai.use') ? '<button type="button" class="btn btn-secondary" data-ai-ask="' . e($prompt) . '">' . icon('sparkles', 15) . ' ' . e($label) . '</button>' : '';
}

function branch_options(bool $storesOnly = false, bool $accessibleOnly = true): array
{
    $o = [];
    foreach ($accessibleOnly ? accessible_branches() : branches_all() as $id => $b) { if ($b['type'] === 'online' || ($storesOnly && $b['type'] !== 'store')) continue; $o[$id] = $b['name']; }
    return $o;
}

/** Product options "Name (variant) — SKU" for simple selects. */
function variant_options(): array
{
    return db()->query("SELECT v.id, CONCAT(p.name, IF(v.variant_label IS NULL,'',CONCAT(' (',v.variant_label,')')), ' — ', v.sku) FROM product_variants v JOIN products p ON p.id = v.product_id WHERE v.is_active = 1 AND p.status = 'active' ORDER BY p.name, v.id")->fetchAll(PDO::FETCH_KEY_PAIR);
}

/** Repeating product + quantity rows for small order forms. */
function item_rows(int $n = 5): string
{
    $opts = '<option value="">Choose a product…</option>';
    foreach (variant_options() as $id => $label) $opts .= '<option value="' . (int) $id . '">' . e($label) . '</option>';
    $h = '';
    for ($i = 0; $i < $n; $i++) $h .= '<div class="form-row item-row"' . ($i > 1 ? ' hidden' : '') . '><div class="form-group" style="flex:3"><select class="form-control" name="item_variant[]">' . $opts . '</select></div><div class="form-group" style="flex:1"><input class="form-control" type="number" min="1" name="item_qty[]" placeholder="Qty"></div></div>';
    return $h . '<button type="button" class="btn-ghost btn-sm mb-3" onclick="const r=this.parentElement.querySelector(\'.item-row[hidden]\'); if(r) r.hidden=false; else this.hidden=true;">' . icon('plus', 14) . ' Add another product</button>';
}

function posted_items(array $post): array
{
    $out = [];
    foreach ((array) ($post['item_variant'] ?? []) as $i => $v) { $q = (int) ($post['item_qty'][$i] ?? 0); if ((int) $v && $q > 0) $out[] = ['variant_id' => (int) $v, 'qty' => $q]; }
    return $out;
}
