<?php
/**
 * Business tools of the AI copilot — the ONLY way the model can see or change ERP data.
 * Every tool belongs to a specialised agent, declares the permission it needs and is
 * executed with the signed-in user's rights and branch scope.
 *
 *   read tools   run immediately and return real records (+ display blocks for the UI)
 *   action tools are split into prepare() (validate + preview) and run() (execute), so a
 *                change can be shown for approval before it happens and undone afterwards
 */
require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../analytics.php';
require_once __DIR__ . '/../procurement.php';
require_once __DIR__ . '/../transfers.php';
require_once __DIR__ . '/../returns.php';
require_once __DIR__ . '/../accounting.php';

class ToolError extends RuntimeException {}

function ai_agents_catalog(): array
{
    return [
        'inventory'   => ['Inventory Agent', 'Stock and replenishment', 'boxes'],
        'procurement' => ['Procurement Agent', 'Suppliers and purchasing', 'truck'],
        'sales'       => ['Sales Agent', 'Sales analysis', 'trending-up'],
        'pricing'     => ['Pricing Agent', 'Prices and promotions', 'tags'],
        'customer'    => ['Customer Agent', 'Customer insights and service', 'users'],
        'order'       => ['Order Agent', 'Orders and fulfilment', 'package-check'],
        'finance'     => ['Finance Agent', 'Costs and reconciliation', 'wallet'],
        'operations'  => ['Store Operations Agent', 'Branch tasks and operations', 'store'],
        'orchestrator'=> ['Orchestrator', 'Coordinates the agents', 'sparkles'],
    ];
}

// =====================================================================
// Argument helpers
// =====================================================================

function a_str(array $a, string $k, string $d = ''): string { return isset($a[$k]) && is_scalar($a[$k]) ? trim((string) $a[$k]) : $d; }
function a_int(array $a, string $k, int $d = 0): int { return isset($a[$k]) && is_numeric($a[$k]) ? (int) $a[$k] : $d; }
function a_num(array $a, string $k, float $d = 0): float { return isset($a[$k]) && is_numeric($a[$k]) ? (float) $a[$k] : $d; }

/** Find an active branch by name or code ("Kandy", "warehouse", "online"). */
function find_branch(string $q): ?int
{
    $q = strtolower(trim($q));
    if ($q === '' || in_array($q, ['all', 'all branches', 'company', 'everywhere'], true)) return null;
    foreach (branches_all() as $id => $b) if (strtolower($b['code']) === $q || strtolower($b['name']) === $q) return $id;
    foreach (branches_all() as $id => $b) if (str_contains(strtolower($b['name']), $q) || str_contains($q, strtolower(explode(' ', $b['name'])[0]))) return $id;
    foreach (branches_all() as $id => $b) if ($b['type'] === $q || ($q === 'central warehouse' && $b['type'] === 'warehouse')) return $id;
    throw new ToolError('I could not find a location called "' . $q . '". Locations: ' . implode(', ', array_column(branches_all(), 'name')) . '.');
}

/**
 * Branch a read is limited to. Staff tied to one branch only ever see their own
 * ($crossBranch lets stock-availability lookups span locations).
 */
function scope_branch(array $a, string $key = 'branch', bool $crossBranch = false): ?int
{
    $asked = find_branch(a_str($a, $key));
    if (user_has_all_branches()) return $asked ?? current_branch_id();
    if ($crossBranch) return $asked;
    $own = (int) (current_user()['branch_id'] ?? 1);
    if ($asked !== null && $asked !== $own) throw new ToolError('Your account only has access to ' . branch_row($own)['name'] . '.');
    return $own;
}

/** Branch a change is recorded against; must be one the user may work in. */
function action_branch(array $a, string $key = 'branch'): int
{
    $id = find_branch(a_str($a, $key)) ?? current_branch_id() ?? (int) current_user()['branch_id'];
    if (!isset(accessible_branches()[$id])) throw new ToolError('You do not have access to ' . (branch_row($id)['name'] ?? 'that branch') . '.');
    return $id;
}

function period_args(array $a, int $defaultDays = 30): array
{
    $valid = fn($d) => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $d) && strtotime((string) $d) !== false;
    $to = $valid($a['to'] ?? '') ? $a['to'] : date('Y-m-d');
    $from = $valid($a['from'] ?? '') ? $a['from'] : date('Y-m-d', strtotime("$to -" . ($defaultDays - 1) . ' days'));
    return $from <= $to ? [$from, $to] : [$to, $from];
}

/** Products matching free text (SKU, barcode or all words of the name). */
function search_variants(string $q, int $limit = 8): array
{
    $q = trim($q);
    if ($q === '') return [];
    $sel = 'SELECT v.id AS variant_id, p.id AS product_id, ' . VNAME . ' AS product, v.sku, v.barcode, v.price, v.cost_price, v.stock_qty, v.reorder_level FROM product_variants v JOIN products p ON p.id = v.product_id WHERE v.is_active = 1 AND p.is_active = 1';
    $exact = rows("$sel AND (v.sku = ? OR v.barcode = ?)", [$q, $q]);
    if ($exact) return $exact;
    $words = array_values(array_filter(preg_split('/\s+/', preg_replace('/[^\p{L}\p{N}\s\-]+/u', ' ', $q))));
    if (!$words) return [];
    $words = array_map(fn($w) => mb_strlen($w) > 3 ? preg_replace('/(es|s)$/i', '', $w) : $w, array_slice($words, 0, 6));
    $cond = implode(' AND ', array_fill(0, count($words), "CONCAT_WS(' ', p.name, v.variant_label, p.brand, v.sku) LIKE ?"));
    return rows("$sel AND $cond ORDER BY (p.name LIKE ?) DESC, p.name LIMIT " . (int) $limit, [...array_map(fn($w) => "%$w%", $words), '%' . $q . '%']);
}

function find_variant(string $q): array
{
    $m = search_variants($q);
    if (!$m) throw new ToolError('No product matches "' . $q . '".');
    if (count($m) > 1) {
        foreach ($m as $x) if (strcasecmp($x['product'], $q) === 0) return $x;
        throw new ToolError('Several products match "' . $q . '": ' . implode('; ', array_map(fn($x) => $x['product'] . ' [' . $x['sku'] . ']', $m)) . '. Which one?');
    }
    return $m[0];
}

function find_one(string $table, string $nameCol, string $q, string $what): array
{
    $r = rows("SELECT * FROM `$table` WHERE `$nameCol` = ? LIMIT 1", [$q]) ?: rows("SELECT * FROM `$table` WHERE `$nameCol` LIKE ? ORDER BY `$nameCol` LIMIT 6", ["%$q%"]);
    if ($q === '' || !$r) throw new ToolError("No $what matches \"$q\".");
    if (count($r) > 1) throw new ToolError("Several {$what}s match \"$q\": " . implode(', ', array_column($r, $nameCol)) . '. Which one?');
    return $r[0];
}

function item_lines(array $a): array
{
    $items = $a['items'] ?? [];
    if (!is_array($items) || !$items) throw new ToolError('List the products and quantities.');
    $out = [];
    foreach ($items as $it) {
        $it = (array) $it;
        $v = find_variant((string) ($it['product'] ?? ''));
        $q = (int) ($it['quantity'] ?? 0);
        if ($q <= 0 || $q > 100000) throw new ToolError('Give a sensible quantity for ' . $v['product'] . '.');
        $out[] = ['variant_id' => (int) $v['variant_id'], 'qty' => $q, 'name' => $v['product']];
    }
    return $out;
}

function strip_cost(array $rows): array
{
    if (can('products.view_cost')) return $rows;
    return array_map(fn($r) => array_diff_key($r, array_flip(['cost', 'cost_price', 'buy_price', 'stock_value', 'margin_pct', 'margin_after_pct', 'gross_profit', 'max_discount_pct', 'unit_cost'])), $rows);
}

// ---- Display blocks (rendered by the chat UI) -------------------------

/** @param array $cols key => label, or key => [label, format: money|int|pct|date] */
function b_table(string $title, array $rows, array $cols, ?string $link = null): array
{
    $columns = [];
    foreach ($cols as $k => $c) {
        if (!can('products.view_cost') && in_array($k, ['cost', 'cost_price', 'buy_price', 'stock_value', 'margin_pct', 'margin_after_pct', 'gross_profit'], true)) continue;
        $columns[] = ['key' => $k, 'label' => is_array($c) ? $c[0] : $c, 'format' => is_array($c) ? $c[1] : null];
    }
    $keys = array_column($columns, 'key');
    return ['type' => 'table', 'title' => $title, 'columns' => $columns, 'rows' => array_map(fn($r) => array_intersect_key($r, array_flip($keys)), array_slice($rows, 0, 60)), 'link' => $link ? app_url($link) : null];
}

function b_chart(string $title, array $labels, array $values, string $format = 'money'): array
{
    return ['type' => 'chart', 'title' => $title, 'labels' => array_values($labels), 'values' => array_map('floatval', array_values($values)), 'format' => $format];
}

function b_stats(array $items): array { return ['type' => 'stats', 'items' => array_map(fn($k, $v) => ['label' => $k, 'value' => $v], array_keys($items), array_values($items))]; }

function res(mixed $data, string $summary, array $blocks = []): array { return ['data' => $data, 'summary' => $summary, 'blocks' => $blocks]; }

function money(float|int|string|null $n): string { return format_money($n); }

function list_names(array $rows, string $key, callable $detail, int $n = 6): string
{
    return implode("\n", array_map(fn($r) => '- **' . $r[$key] . '**: ' . $detail($r), array_slice($rows, 0, $n))) . (count($rows) > $n ? "\n- …and " . (count($rows) - $n) . ' more' : '');
}

// =====================================================================
// Registry
// =====================================================================

/** @return array<string,array> all tools */
function ai_tools(): array
{
    static $tools = null;
    if ($tools !== null) return $tools;
    $tools = [];
    require __DIR__ . '/tools_read.php';
    require __DIR__ . '/tools_actions.php';
    return $tools;
}

/** Tools the signed-in user is allowed to use. */
function ai_tools_for_user(): array
{
    return array_filter(ai_tools(), fn($t) => can_any((array) $t['perm']));
}

/** Gemini function declarations (JSON-schema style parameters). */
function ai_declarations(array $tools): array
{
    $out = [];
    foreach ($tools as $name => $t) {
        $d = ['name' => $name, 'description' => $t['desc']];
        if ($t['params']) {
            $props = [];
            $required = [];
            foreach ($t['params'] as $k => $p) {
                [$type, $desc] = $p;
                if (str_ends_with($k, '!')) { $k = substr($k, 0, -1); $required[] = $k; }
                if ($type === 'items') $s = ['type' => 'ARRAY', 'items' => ['type' => 'OBJECT', 'properties' => ['product' => ['type' => 'STRING', 'description' => 'Product name or SKU'], 'quantity' => ['type' => 'INTEGER'], 'condition' => ['type' => 'STRING']], 'required' => ['product', 'quantity']]];
                elseif ($type === 'list') $s = ['type' => 'ARRAY', 'items' => ['type' => 'STRING']];
                elseif (str_starts_with($type, 'enum:')) $s = ['type' => 'STRING', 'enum' => explode('|', substr($type, 5))];
                else $s = ['type' => strtoupper($type)];
                $s['description'] = $desc;
                $props[$k] = $s;
            }
            $d['parameters'] = ['type' => 'OBJECT', 'properties' => $props] + ($required ? ['required' => $required] : []);
        }
        $out[] = $d;
    }
    return $out;
}
