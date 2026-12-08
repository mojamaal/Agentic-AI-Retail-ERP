<?php
/** Copilot markup shared by the dock (every page) and the full assistant page. */
require_once __DIR__ . '/agent.php';

function ai_autonomy_labels(): array
{
    return ['ask' => ['Asks before acting', 'Ask me first', 'Shows a preview of every change to approve'],
        'safe' => ['Does safe tasks itself', 'Do safe tasks automatically', 'Drafts, tickets, tasks and notes — with Undo'],
        'trusted' => ['Does routine tasks itself', 'Also do routine tasks', 'Requisitions, transfers and promotion drafts — with Undo. Money, prices and messages always ask.']];
}

/** The "AGENT · Asks before acting" pill with its menu. */
function ai_autonomy_pill(): string
{
    $cur = ai_autonomy(); $max = AI_LEVELS[setting('ai_autonomy_max', 'trusted')] ?? 2;
    $h = '<div class="ai-menu ai-autonomy"><button type="button" class="ai-agent-btn" data-ai-menu aria-haspopup="true" aria-expanded="false"><span class="ai-pill">AGENT</span><span data-ai-autonomy-label>' . e(ai_autonomy_labels()[$cur][0]) . '</span>' . icon('chevron-down', 15) . '</button><div class="ai-menu-list ai-scope" role="menu" hidden><div class="ai-eyebrow">When I ask it to do something</div>';
    foreach (ai_autonomy_labels() as $k => $l) $h .= '<button type="button" role="menuitemradio" data-ai-autonomy="' . $k . '" aria-checked="' . ($k === $cur ? 'true' : 'false') . '"' . (AI_LEVELS[$k] > $max ? ' disabled' : '') . '><strong>' . e($l[1]) . '</strong><span>' . e($l[2]) . '</span></button>';
    return $h . '</div></div>';
}

/** Composer: attach, text, microphone (voice command), send. */
function ai_composer(string $placeholder): string
{
    return '<form class="ai-composer" data-ai-form autocomplete="off">'
        . '<span class="ai-composer-icon" aria-hidden="true">' . icon('sparkles', 19) . '</span>'
        . '<textarea data-ai-input rows="1" maxlength="4000" placeholder="' . e($placeholder) . '" aria-label="Message the copilot"></textarea>'
        . '<input type="file" data-ai-file accept=".pdf,.png,.jpg,.jpeg,.webp,.txt,.csv" hidden>'
        . '<button type="button" class="ai-tool-btn" data-ai-attach title="Attach a document or image" aria-label="Attach file">' . icon('paperclip', 18) . '</button>'
        . '<button type="button" class="ai-tool-btn" data-ai-voice title="Speak a command" aria-label="Speak a command">' . icon('mic', 19) . '</button>'
        . '<button type="submit" class="ai-send" aria-label="Send">' . icon('arrow-up', 20) . '</button></form>'
        . '<div class="ai-attachment" data-ai-attachment hidden></div>';
}

/** Client configuration + suggestions for the signed-in user. */
function ai_client_config(): array
{
    $u = current_user();
    $s = [];
    if (can('inventory.view') || can('reports.view')) $s[] = 'Which products are selling well but at risk of running out in the next 7 days?';
    if (can('reports.view')) $s[] = 'Compare our stores this month — which is under-performing and why?';
    if (can('finance.view')) $s[] = 'Which supplier invoices are due in the next 7 days?';
    if (can('promotions.manage')) $s[] = 'Find slow-moving products we could promote without going below our minimum margin';
    if (can('orders.view')) $s[] = 'Which orders are awaiting picking and due tomorrow?';
    if (can('pos.access')) $s[] = 'What is the warranty and return policy for the Smart Blender?';
    if (can('purchase.manage')) $s[] = 'Which purchase orders are overdue?';
    if (can('customers.view')) $s[] = 'Which frequent customers have not bought from us in 90 days?';
    if (can('inventory.view')) $s[] = 'Which products are running low?';
    $hour = (int) date('G');
    return ['api' => app_url('/api/ai.php'), 'assistant' => app_url('/assistant.php'), 'name' => APP_NAME, 'firstName' => explode(' ', $u['full_name'])[0],
        'greeting' => $hour < 12 ? 'Good morning' : ($hour < 17 ? 'Good afternoon' : 'Good evening'), 'suggestions' => array_slice($s, 0, 4), 'autonomyLabels' => array_map(fn($l) => $l[0], ai_autonomy_labels()), 'serverVoice' => gemini_configured()];
}

/** The floating dock at the bottom centre of every page. */
function ai_dock(): void
{ ?>
<div class="ai-dock no-print" id="aiDock">
  <section class="ai-panel" id="aiPanel" aria-label="<?= e(APP_NAME) ?> copilot" hidden>
    <header class="ai-panel-head">
      <span class="ai-avatar"><?= icon('sparkles', 20) ?></span>
      <div class="ai-panel-title"><strong><?= e(APP_NAME) ?></strong><?= ai_autonomy_pill() ?></div>
      <button type="button" class="ai-icon-btn" data-ai-new title="New chat" aria-label="New chat"><?= icon('plus', 19) ?></button>
      <a class="ai-icon-btn" data-ai-expand href="<?= e(app_url('/assistant.php')) ?>" title="Open full screen" aria-label="Open full screen"><?= icon('maximize-2', 17) ?></a>
      <button type="button" class="ai-icon-btn" data-ai-close title="Minimise" aria-label="Minimise"><?= icon('chevron-down', 19) ?></button>
    </header>
    <div class="ai-thread" data-ai-thread aria-live="polite"></div>
  </section>
  <div class="ai-composer-wrap"><?= ai_composer('Ask ' . APP_NAME . ' about sales, stock, orders or money…') ?></div>
</div>
<?php }
