<?php
/** AI agents: the daily briefing, proposals awaiting approval, each agent's status and action history. */
require_once __DIR__ . '/includes/widgets.php';
require_once __DIR__ . '/includes/ai/agents.php';
require_permission('ai.use');

handle_actions([
    'run' => ['ai.use', function () { $r = run_agents(true); need((bool) $r, 'The agents are already running.'); return ['Agents finished: ' . array_sum(array_column($r, 'found')) . ' finding(s), ' . array_sum(array_column($r, 'proposed')) . ' new proposal(s).']; }],
    'dismiss' => ['ai.use', function ($p) { $i = rows("SELECT * FROM ai_insights WHERE id = ?", [input_int($p, 'id')])[0] ?? null; need($i && can($i['permission']), 'Not found.'); db()->prepare("UPDATE ai_insights SET status = 'dismissed', updated_at = NOW() WHERE id = ?")->execute([$i['id']]); return ['Dismissed.']; }],
    'assign' => ['ai.use', function ($p) {
        $i = rows("SELECT * FROM ai_insights WHERE id = ?", [input_int($p, 'id')])[0] ?? null; need($i && can($i['permission']), 'Not found.');
        $u = input_int($p, 'user_id'); need((bool) scalar('SELECT COUNT(*) FROM users WHERE id = ? AND is_active = 1', [$u]), 'Choose a person.');
        db()->prepare('UPDATE ai_insights SET assigned_to = ? WHERE id = ?')->execute([$u, $i['id']]);
        db()->prepare("INSERT INTO tasks (branch_id, title, detail, assigned_to, due_date, source, created_by) VALUES (?,?,?,?,CURDATE() + INTERVAL 2 DAY,'ai',?)")->execute([$i['branch_id'] ?: (current_branch_id() ?? 1), $i['title'], $i['detail'], $u, current_user()['id']]);
        return ['Assigned and added to their tasks.'];
    }],
]);

run_agents();
$insights = open_insights(60);
$proposals = array_values(array_filter(rows("SELECT * FROM ai_actions WHERE status = 'proposed' ORDER BY id DESC LIMIT 100"), 'ai_can_decide'));
$mine = can('audit.view') ? '' : ' AND (a.user_id = ' . (int) current_user()['id'] . ' OR a.decided_by = ' . (int) current_user()['id'] . ')';
$history = rows("SELECT a.*, u.full_name AS decider FROM ai_actions a LEFT JOIN users u ON u.id = a.decided_by WHERE a.status <> 'proposed'$mine ORDER BY a.id DESC LIMIT 30");
$runs = array_column(rows('SELECT r.* FROM ai_agent_runs r JOIN (SELECT agent, MAX(id) AS id FROM ai_agent_runs GROUP BY agent) x ON x.id = r.id'), null, 'agent');
$staff = db()->query('SELECT id, full_name FROM users WHERE is_active = 1 ORDER BY full_name')->fetchAll(PDO::FETCH_KEY_PAIR);
$issues = array_filter($insights, fn($i) => $i['kind'] === 'issue'); $opps = array_filter($insights, fn($i) => $i['kind'] === 'opportunity');

$pageTitle = 'AI Agents';
require __DIR__ . '/includes/header.php';
page_header('AI agents', 'They watch the business, raise what needs attention and prepare actions. Nothing consequential happens without approval.', post_button('run', [], icon('refresh-cw', 15) . ' Run agents now', 'btn-secondary') . '<a class="btn btn-primary" href="' . e(app_url('/assistant.php')) . '">' . icon('sparkles', 16) . ' Ask the copilot</a>');

echo '<h3 class="mb-2">Waiting for your approval <span class="badge badge-' . ($proposals ? 'warning' : 'neutral') . '">' . count($proposals) . '</span></h3>';
echo '<div class="grid grid-2 mb-4" id="proposals">';
foreach ($proposals as $p) echo '<div data-proposal="' . (int) $p['id'] . '"></div>';
echo '</div>';
if (!$proposals) echo '<div class="card mb-4">' . empty_state('check-circle-2', 'No proposals waiting', 'Agents will put replenishment and other actions here for approval.') . '</div>';

$renderInsight = function (array $i) use ($staff) {
    $cat = ai_agents_catalog()[$i['agent']] ?? [$i['agent'], '', 'bot'];
    return '<div class="brief-item ' . ($i['kind'] === 'opportunity' ? 'opportunity' : e($i['severity'])) . '"><div class="ai-agent-tag">' . icon($cat[2], 13) . ' ' . e($cat[0]) . '</div><strong>' . e($i['title']) . '</strong><p>' . e($i['detail']) . ($i['assignee'] ? ' <em>Assigned to ' . e($i['assignee']) . '.</em>' : '') . '</p><div class="brief-actions">'
        . ($i['prompt'] ? '<button type="button" data-ai-ask="' . e($i['prompt']) . '">Ask copilot</button>' : '') . ($i['link'] ? '<a href="' . e(app_url($i['link'])) . '">Open</a>' : '') . '<button type="button" data-modal-open="#as' . (int) $i['id'] . '">Assign</button>' . post_button('dismiss', ['id' => $i['id']], 'Dismiss', 'btn-ghost btn-sm') . '</div></div>'
        . modal('as' . (int) $i['id'], 'Assign: ' . $i['title'], select_field('Assign to', 'user_id', $staff, $i['assigned_to']), 'assign', 'Assign', ['id' => $i['id']]);
};
echo '<h3 class="mb-2">Issues requiring attention <span class="badge badge-neutral">' . count($issues) . '</span></h3><div class="brief-list mb-4">' . implode('', array_map($renderInsight, $issues)) . '</div>';
if (!$issues) echo '<div class="card mb-4">' . empty_state('shield-check', 'All clear', '') . '</div>';
if ($opps) echo '<h3 class="mb-2">Opportunities <span class="badge badge-neutral">' . count($opps) . '</span></h3><div class="brief-list mb-4">' . implode('', array_map($renderInsight, $opps)) . '</div>';

echo '<h3 class="mb-2">The agent team</h3><div class="agent-grid mb-4">';
foreach (ai_agents_catalog() as $k => [$n, $d, $ic]) {
    $r = $runs[$k] ?? null; $tools = count(array_filter(ai_tools(), fn($t) => $t['agent'] === $k));
    echo '<div class="card"><div class="flex items-center gap-2 mb-2"><span class="icon-tile sm purple">' . icon($ic, 16) . '</span><strong>' . e($n) . '</strong></div><div class="text-muted text-sm">' . e($d) . '</div><div class="text-sm mt-2">' . $tools . ' tools' . ($r ? ' · ' . (int) $r['found'] . ' finding(s) · ' . e(date('j M H:i', strtotime($r['created_at']))) . ($r['error'] ? ' <span class="badge badge-error" title="' . e($r['error']) . '">error</span>' : '') : ($k === 'orchestrator' ? ' · coordinates requests' : '')) . '</div></div>';
}
echo '</div>';
echo card('Action history', data_table(['When' => fn($a) => e(fmt_datetime($a['decided_at'] ?? $a['created_at'])), 'Agent' => fn($a) => e(ai_agents_catalog()[$a['agent']][0] ?? $a['agent']), 'Action' => fn($a) => e($a['title']) . '<div class="cell-sub">' . e(json_decode((string) $a['result'], true)['message'] ?? '') . '</div>', 'Risk' => fn($a) => e(ucfirst($a['risk'])), 'Status' => fn($a) => status_badge($a['status']), 'By' => fn($a) => e($a['decider'] ?? '—')], $history, 'No AI actions yet'), 'Everything the AI does is also written to the audit log');
$views = array_map(fn($p) => ai_action_view((int) $p['id']), $proposals);
?>
<script>
document.addEventListener('DOMContentLoaded', () => {
  <?= json_encode($views, JSON_HEX_TAG | JSON_HEX_AMP) ?>.forEach((a) => { const el = document.querySelector('[data-proposal="' + a.id + '"]'); if (el) el.innerHTML = CalimaxAI.actionCard(a); });
  CalimaxUI.refreshIcons();
});
</script>
<?php require __DIR__ . '/includes/footer.php';
