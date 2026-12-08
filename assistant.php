<?php
/** Full-page copilot: chat history (search, pin, rename, delete), conversation, composer with voice. */
require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/ai/ui.php';
require_permission('ai.use');

$memory = memory_status();
$pageTitle = 'AI Assistant';
$bodyClass = 'assistant-page';
require __DIR__ . '/includes/header.php';
?>
<div class="as-shell" id="asShell">
  <aside class="as-side" aria-label="Chat history">
    <div class="as-side-head">
      <button type="button" class="btn btn-primary as-new" id="asNew"><?= icon('plus', 17) ?> New chat</button>
      <button type="button" class="ai-icon-btn as-side-close" id="asSideClose" aria-label="Hide chat history"><?= icon('panel-left', 18) ?></button>
    </div>
    <label class="as-search"><?= icon('search', 16) ?><input type="search" id="asSearch" placeholder="Search chats" aria-label="Search chats"></label>
    <nav class="as-list" id="asList"><div class="as-list-empty">Loading…</div></nav>
    <div class="as-side-foot">
      <div class="as-mem" title="<?= e($memory['detail']) ?>"><span class="as-mem-dot <?= $memory['active'] ? 'on' : '' ?>"></span><span><?= e($memory['label']) ?><small><?= e($memory['detail']) ?></small></span></div>
      <button type="button" class="as-forget" id="asForget">Forget what it remembers about me</button>
    </div>
  </aside>
  <div class="as-scrim" id="asScrim"></div>
  <section class="as-main" id="asMain">
    <header class="as-top">
      <button type="button" class="ai-icon-btn" id="asSideOpen" aria-label="Show or hide chat history" title="Chat history"><?= icon('panel-left', 18) ?></button>
      <h1 class="as-title" id="asTitle">New chat</h1>
      <?= ai_autonomy_pill() ?>
      <div class="ai-menu">
        <button type="button" class="ai-icon-btn" data-ai-menu aria-haspopup="true" aria-label="Chat options" id="asMenuBtn" disabled><?= icon('more-horizontal', 18) ?></button>
        <div class="ai-menu-list" role="menu" hidden>
          <button type="button" role="menuitem" id="asRename"><?= icon('pencil', 15) ?> Rename</button>
          <button type="button" role="menuitem" id="asPin"><?= icon('pin', 15) ?> Pin / unpin</button>
          <button type="button" role="menuitem" class="danger" id="asDelete"><?= icon('trash-2', 15) ?> Delete</button>
        </div>
      </div>
    </header>
    <div class="ai-thread as-thread" data-ai-thread aria-live="polite"></div>
    <div class="as-composer">
      <?= ai_composer('Ask ' . APP_NAME . ' to find, analyse, reorder, transfer, promote or follow up…') ?>
      <div class="as-disclaimer"><?= e(APP_NAME) ?> shows you every change before it happens (unless you allow it to act), and everything it does is logged. It can make mistakes — check important details.<?= gemini_configured() ? '' : ' <strong>Basic mode:</strong> add a Gemini API key for full conversation and more accurate voice commands.' ?></div>
    </div>
  </section>
</div>
<script>
document.addEventListener('DOMContentLoaded', () => {
  const $ = (id) => document.getElementById(id), UI = CalimaxUI, esc = UI.esc, api = CalimaxAI.api;
  const params = new URLSearchParams(location.search);
  let convs = [], current = null;
  const chat = CalimaxAI.Chat({
    root: $('asMain'), thread: document.querySelector('.as-thread'), form: document.querySelector('#asMain [data-ai-form]'),
    onConversation: (c, isNew) => {
      current = c;
      $('asTitle').textContent = c ? c.title : 'New chat';
      $('asMenuBtn').disabled = !c;
      history.replaceState(null, '', c ? '?c=' + c.id : location.pathname);
      try { sessionStorage.setItem('cx_ai_dock', JSON.stringify({ open: false, conv: c ? c.id : null })); } catch (e) { /* ignore */ }
      if (isNew || (c && !convs.some((x) => x.id === +c.id))) loadList(); else paint();
    },
  });
  // History grouped by recency: Pinned / Today / Yesterday / Previous 7 days / Previous 30 days / Older
  function group(c) {
    if (c.pinned) return 'Pinned';
    const days = Math.floor((new Date(new Date().toDateString()) - new Date(new Date(c.updated_at.replace(' ', 'T')).toDateString())) / 864e5);
    return days <= 0 ? 'Today' : days === 1 ? 'Yesterday' : days < 7 ? 'Previous 7 days' : days < 30 ? 'Previous 30 days' : 'Older';
  }
  function paint() {
    let html = '', g = '';
    convs.forEach((c) => {
      const next = group(c);
      if (next !== g) { g = next; html += '<div class="as-group">' + g + '</div>'; }
      html += '<a href="?c=' + c.id + '" class="as-item' + (current && +current.id === c.id ? ' active' : '') + '" data-id="' + c.id + '" title="' + esc(c.title) + '"><span>' + esc(c.title) + '</span></a>';
    });
    $('asList').innerHTML = html || '<div class="as-list-empty">' + ($('asSearch').value ? 'No chats match.' : 'Your conversations will appear here.') + '</div>';
  }
  async function loadList() { const r = await api('conversations', { q: $('asSearch').value.trim() }); if (r.ok) { convs = r.conversations; paint(); } }
  let timer; $('asSearch').addEventListener('input', () => { clearTimeout(timer); timer = setTimeout(loadList, 220); });
  const mobile = () => window.innerWidth < 900;
  const side = (on) => { $('asShell').classList.toggle(mobile() ? 'side-open' : 'side-collapsed', mobile() ? on : !on); if (!mobile()) localStorage.setItem('cx_as_side', on ? '1' : '0'); };
  $('asList').addEventListener('click', (e) => { const a = e.target.closest('.as-item'); if (!a) return; e.preventDefault(); chat.load(+a.dataset.id); if (mobile()) side(false); });
  $('asNew').addEventListener('click', () => { chat.reset(); paint(); if (mobile()) side(false); chat.focus(); });
  $('asSideOpen').addEventListener('click', () => side(mobile() ? true : $('asShell').classList.contains('side-collapsed')));
  $('asSideClose').addEventListener('click', () => side(false));
  $('asScrim').addEventListener('click', () => side(false));
  if (localStorage.getItem('cx_as_side') === '0' && !mobile()) $('asShell').classList.add('side-collapsed');
  const act = async (op, body, ok) => { const r = await api(op, Object.assign({ conversation_id: current && current.id }, body)); if (r.ok) ok(r); else UI.toast(r.error, 'error'); };
  $('asRename').addEventListener('click', () => { const t = current && prompt('Rename chat', current.title); if (t && t.trim()) act('rename', { title: t.trim() }, () => { current.title = t.trim(); $('asTitle').textContent = current.title; loadList(); }); });
  $('asPin').addEventListener('click', () => { const c = current && convs.find((x) => x.id === +current.id); if (c) act('pin', { pinned: !c.pinned }, loadList); });
  $('asDelete').addEventListener('click', () => { if (current && confirm('Delete this chat? Anything the copilot already did stays done and stays in the audit log.')) act('delete', {}, () => { chat.reset(); loadList(); UI.toast('Chat deleted.'); }); });
  $('asForget').addEventListener('click', () => { if (confirm('Clear what the copilot remembers about you? Your chat history stays.')) act('forget', {}, (r) => UI.toast(r.message)); });
  loadList();
  if (+params.get('c')) chat.load(+params.get('c')); else chat.reset();
  if (params.get('ask')) chat.ask(params.get('ask'));
});
</script>
<?php require __DIR__ . '/includes/footer.php'; ?>
