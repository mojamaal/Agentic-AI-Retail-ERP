/* Calimax AI copilot — chat (dock + full page), approvals, attachments and voice commands. */
(function () {
  'use strict';
  const C = window.AI;
  if (!C) return;
  const UI = window.CalimaxUI, esc = UI.esc, icons = UI.refreshIcons;
  const $ = (s, r) => (r || document).querySelector(s);
  const icon = (n, s) => '<i data-lucide="' + n + '" style="width:' + (s || 16) + 'px;height:' + (s || 16) + 'px"></i>';

  async function api(op, body) {
    try {
      const r = await fetch(C.api, { method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json' }, body: JSON.stringify(Object.assign({ op, csrf_token: window.APP.csrf }, body || {})) });
      const d = await r.json().catch(() => null);
      return d || { ok: false, error: 'The server did not respond properly (HTTP ' + r.status + ').' };
    } catch (e) { return { ok: false, error: 'Network problem. Check your connection and try again.' }; }
  }
  const pageContext = () => ({ title: document.title.split(' · ')[0], path: location.pathname + location.search });

  // ---------------------------------------------------------------- rendering
  /** Minimal safe Markdown: everything is escaped first. */
  function md(src) {
    const inline = (s) => esc(s)
      .replace(/\*\*(.+?)\*\*/g, '<strong>$1</strong>').replace(/`([^`]+)`/g, '<code>$1</code>')
      .replace(/(^|\s)_([^_]+)_(?=\s|$|[.,])/g, '$1<em>$2</em>');
    let html = '', list = null, table = [];
    const closeList = () => { if (list) { html += '</' + list + '>'; list = null; } };
    const flushTable = () => {
      if (!table.length) return;
      const rows = table.filter((r) => !/^\|?[\s:|-]+\|?$/.test(r)).map((r) => r.replace(/^\||\|$/g, '').split('|'));
      html += '<div class="ai-table-wrap"><table>' + rows.map((r, i) => '<tr>' + r.map((c) => (i ? '<td>' : '<th>') + inline(c.trim()) + (i ? '</td>' : '</th>')).join('') + '</tr>').join('') + '</table></div>';
      table = [];
    };
    String(src || '').split(/\r?\n/).forEach((line) => {
      if (/^\s*\|.*\|\s*$/.test(line)) { closeList(); table.push(line.trim()); return; }
      flushTable();
      let m;
      if ((m = line.match(/^\s*[-*•]\s+(.*)/))) { if (list !== 'ul') { closeList(); html += '<ul>'; list = 'ul'; } html += '<li>' + inline(m[1]) + '</li>'; }
      else if ((m = line.match(/^\s*\d+[.)]\s+(.*)/))) { if (list !== 'ol') { closeList(); html += '<ol>'; list = 'ol'; } html += '<li>' + inline(m[1]) + '</li>'; }
      else if ((m = line.match(/^#{1,4}\s+(.*)/))) { closeList(); html += '<h4>' + inline(m[1]) + '</h4>'; }
      else { closeList(); if (line.trim()) html += '<p>' + inline(line) + '</p>'; }
    });
    closeList(); flushTable();
    return html;
  }

  function fmt(v, f) {
    if (v === null || v === undefined || v === '') return '—';
    if (f === 'money') return UI.money(v);
    if (f === 'int') return Number(v).toLocaleString();
    if (f === 'pct') return Number(v).toLocaleString() + '%';
    if (f === 'date') { const d = new Date(String(v).replace(' ', 'T')); return isNaN(d) ? v : d.toLocaleDateString('en-GB', { day: 'numeric', month: 'short', year: 'numeric' }); }
    return v;
  }
  const shortNum = (v) => Math.abs(v) >= 1e6 ? (v / 1e6).toFixed(1) + 'M' : Math.abs(v) >= 1e3 ? (v / 1e3).toFixed(0) + 'K' : String(Math.round(v));

  function chart(b) {
    const vals = b.values, n = vals.length, max = Math.max(1, ...vals);
    if (!n) return '';
    if (n <= 8) { // labelled horizontal bars
      return '<figure class="ai-card ai-chart"><figcaption>' + esc(b.title) + '</figcaption>' + vals.map((v, i) =>
        '<div class="ai-bar-row"><span class="ai-bar-label" title="' + esc(b.labels[i]) + '">' + esc(b.labels[i]) + '</span><span class="ai-bar-track"><span style="width:' + Math.max(1, v / max * 100) + '%"></span></span><b>' + esc(b.format === 'money' ? 'Rs. ' + shortNum(v) : shortNum(v)) + '</b></div>').join('') + '</figure>';
    }
    const W = 600, H = 150, bw = W / n;
    return '<figure class="ai-card ai-chart"><figcaption>' + esc(b.title) + ' <span>peak ' + esc((b.format === 'money' ? 'Rs. ' : '') + shortNum(max)) + '</span></figcaption><svg viewBox="0 0 ' + W + ' ' + H + '" preserveAspectRatio="none" role="img" aria-label="' + esc(b.title) + '">'
      + vals.map((v, i) => { const h = Math.max(1, v / max * (H - 4)); return '<rect x="' + (i * bw + bw * 0.15) + '" y="' + (H - h) + '" width="' + (bw * 0.7) + '" height="' + h + '" rx="2"><title>' + esc(b.labels[i] + ': ' + fmt(v, b.format)) + '</title></rect>'; }).join('')
      + '</svg><div class="ai-axis"><span>' + esc(b.labels[0]) + '</span><span>' + esc(b.labels[n - 1]) + '</span></div></figure>';
  }

  function block(b) {
    if (b.type === 'stats') return '<div class="ai-stats">' + b.items.map((i) => '<div><span>' + esc(i.label) + '</span><strong>' + esc(i.value) + '</strong></div>').join('') + '</div>';
    if (b.type === 'chart') return chart(b);
    if (b.type !== 'table' || !b.rows || !b.rows.length) return '';
    const num = (f) => ['money', 'int', 'pct'].includes(f) ? ' class="num"' : '';
    const el = document.createElement('div');
    el.innerHTML = '<div class="ai-card ai-result"><div class="ai-card-head"><strong>' + esc(b.title) + '</strong><span class="ai-card-tools"><button type="button" data-ai-csv title="Download CSV">' + icon('download', 14) + ' CSV</button>' + (b.link ? '<a href="' + esc(b.link) + '">' + icon('external-link', 14) + ' Open</a>' : '') + '</span></div><div class="ai-table-wrap"><table><thead><tr>'
      + b.columns.map((c) => '<th' + num(c.format) + '>' + esc(c.label) + '</th>').join('') + '</tr></thead><tbody>'
      + b.rows.map((r, i) => '<tr' + (i >= 6 ? ' class="ai-more" hidden' : '') + '>' + b.columns.map((c) => '<td' + num(c.format) + '>' + esc(fmt(r[c.key], c.format)) + '</td>').join('') + '</tr>').join('')
      + '</tbody></table></div>' + (b.rows.length > 6 ? '<button type="button" class="ai-showmore" data-ai-more>Show all ' + b.rows.length + ' rows</button>' : '') + '</div>';
    el.firstChild.dataset.csv = [b.columns.map((c) => c.label)].concat(b.rows.map((r) => b.columns.map((c) => r[c.key]))).map((r) => r.map((v) => { let s = String(v ?? ''); if (/^[=+\-@\t\r]/.test(s) && isNaN(s)) s = "'" + s; return '"' + s.replace(/"/g, '""') + '"'; }).join(',')).join('\r\n');
    return el.innerHTML;
  }

  function actionCard(a) {
    const state = { proposed: ['Waiting for approval', 'warn'], executed: ['Done', 'ok'], rejected: ['Rejected', 'muted'], failed: ['Failed', 'bad'], undone: ['Undone', 'muted'], running: ['Working…', 'warn'] }[a.status] || [a.status, 'muted'];
    return '<div class="ai-card ai-action is-' + a.status + '" data-action-id="' + a.id + '"><div class="ai-card-head"><span class="ai-agent-tag">' + icon('bot', 13) + ' ' + esc(a.agent) + '</span><span class="ai-state ' + state[1] + '">' + state[0] + '</span></div>'
      + '<strong class="ai-action-title">' + esc(a.title) + '</strong><div class="ai-action-preview">' + md(a.preview) + '</div>'
      + (a.message ? '<div class="ai-action-msg">' + esc(a.message) + (a.link ? ' <a href="' + esc(a.link) + '">Open ' + icon('arrow-right', 13) + '</a>' : '') + '</div>' : '')
      + (a.can_decide ? '<div class="ai-action-btns"><button type="button" class="ai-btn primary" data-decide="approve">' + icon('check', 15) + ' Approve</button><button type="button" class="ai-btn" data-decide="reject">Reject</button>' + (a.risk === 'high' ? '<span class="ai-risk">High impact</span>' : '') + '</div>' : '')
      + (a.status === 'proposed' && !a.can_decide ? '<div class="ai-action-msg">Needs someone with approval rights.</div>' : '')
      + (a.can_undo ? '<div class="ai-action-btns"><button type="button" class="ai-btn" data-decide="undo">' + icon('undo-2', 14) + ' Undo</button></div>' : '') + '</div>';
  }

  function message(m) {
    if (m.role === 'user') return '<div class="ai-msg user">' + (m.mode === 'voice' ? icon('mic', 13) + ' ' : '') + '<span>' + esc(m.content) + '</span></div>';
    const agents = [...new Set((m.steps || []).map((s) => s.agent))];
    return '<div class="ai-msg bot"><span class="ai-msg-icon">' + icon('sparkles', 15) + '</span><div class="ai-msg-body">'
      + (agents.length ? '<div class="ai-steps">' + agents.map((a) => '<span>' + icon('check', 11) + ' ' + esc(a) + '</span>').join('') + '</div>' : '')
      + '<div class="ai-text">' + md(m.content) + '</div>' + (m.blocks || []).map(block).join('') + (m.actions || []).map(actionCard).join('')
      + (m.mode === 'basic' ? '<div class="ai-mode">Basic mode · live ERP data, no language model</div>' : '') + '</div></div>';
  }

  // Card buttons work wherever a card is rendered (dock, assistant page, agents page).
  document.addEventListener('click', async (e) => {
    const d = e.target.closest('[data-decide]');
    if (d) {
      const card = d.closest('[data-action-id]');
      card.querySelectorAll('button').forEach((b) => { b.disabled = true; });
      const r = await api(d.dataset.decide, { action_id: +card.dataset.actionId });
      if (r.ok) { card.outerHTML = actionCard(r.action); icons(); UI.toast(r.action.message || 'Done', r.action.status === 'failed' ? 'error' : 'success'); }
      else { card.querySelectorAll('button').forEach((b) => { b.disabled = false; }); UI.toast(r.error, 'error'); }
      return;
    }
    const more = e.target.closest('[data-ai-more]');
    if (more) { more.parentElement.querySelectorAll('.ai-more').forEach((r) => { r.hidden = false; }); more.remove(); }
    const csv = e.target.closest('[data-ai-csv]');
    if (csv) {
      const card = csv.closest('.ai-result'), a = document.createElement('a');
      a.href = URL.createObjectURL(new Blob(['﻿' + card.dataset.csv], { type: 'text/csv' }));
      a.download = card.querySelector('strong').textContent.replace(/[^\w]+/g, '-').slice(0, 60) + '.csv';
      a.click(); URL.revokeObjectURL(a.href);
    }
    const menuBtn = e.target.closest('[data-ai-menu]');
    document.querySelectorAll('.ai-menu-list').forEach((l) => { if (!menuBtn || l !== menuBtn.parentElement.querySelector('.ai-menu-list')) l.hidden = true; });
    if (menuBtn) { const l = menuBtn.parentElement.querySelector('.ai-menu-list'); l.hidden = !l.hidden; menuBtn.setAttribute('aria-expanded', String(!l.hidden)); }
    const lvl = e.target.closest('[data-ai-autonomy]');
    if (lvl && !lvl.disabled) {
      const r = await api('autonomy', { level: lvl.dataset.aiAutonomy });
      if (!r.ok) return UI.toast(r.error, 'error');
      document.querySelectorAll('[data-ai-autonomy-label]').forEach((x) => { x.textContent = C.autonomyLabels[r.effective]; });
      document.querySelectorAll('[data-ai-autonomy]').forEach((x) => x.setAttribute('aria-checked', String(x.dataset.aiAutonomy === r.effective)));
      UI.toast('The copilot now ' + C.autonomyLabels[r.effective].toLowerCase() + '.');
    }
  });

  // ---------------------------------------------------------------- chat controller
  function Chat(opts) {
    const thread = opts.thread, form = opts.form, input = $('[data-ai-input]', form), fileInput = $('[data-ai-file]', form), chip = opts.root.querySelector('[data-ai-attachment]');
    let conv = null, busy = false, attachment = null, voice = null, loadSeq = 0;
    const scroll = () => { thread.scrollTop = thread.scrollHeight; };
    function add(html) { const w = thread.querySelector('.ai-welcome'); if (w) w.remove(); thread.insertAdjacentHTML('beforeend', html); icons(); scroll(); return thread.lastElementChild; }
    function welcome() {
      thread.innerHTML = '<div class="ai-welcome"><span class="ai-hero">' + icon('sparkles', 34) + '</span><h2>' + esc(C.greeting + ', ' + C.firstName) + '</h2><p>Ask me about sales, stock, purchasing, orders, customers or money — in plain English. I show you exactly what I’ll do, and you approve it.</p><div class="ai-suggestions">'
        + C.suggestions.map((s) => '<button type="button" data-ai-suggest>' + esc(s) + '</button>').join('') + '</div></div>';
      icons();
    }
    function setConv(c, isNew) { conv = c; if (opts.onConversation) opts.onConversation(c, isNew); }
    async function load(id) {
      stopVoice();
      const seq = ++loadSeq;
      const r = await api('messages', { conversation_id: id });
      if (seq !== loadSeq) return;
      if (!r.ok) { reset(); return; }
      thread.innerHTML = r.messages.map(message).join('');
      if (!r.messages.length) welcome();
      setConv(r.conversation); icons(); scroll();
    }
    function reset() { loadSeq++; stopVoice(); setConv(null); welcome(); setAttachment(null); }
    function setAttachment(a) { attachment = a; chip.hidden = !a; chip.innerHTML = a ? icon('file-text', 14) + ' ' + esc(a.name) + ' <button type="button" aria-label="Remove attachment">&times;</button>' : ''; icons(); }
    async function ask(text) {
      text = (text || '').trim();
      if (busy || (!text && !attachment)) return;
      busy = true; form.classList.add('busy'); loadSeq++;
      if (opts.onActivity) opts.onActivity();
      const mine = attachment; setAttachment(null); input.value = ''; grow();
      add(message({ role: 'user', content: (text || 'Please read the attached file.') + (mine ? '\n📎 ' + mine.name : '') }));
      const typing = add('<div class="ai-msg bot ai-typing"><span class="ai-msg-icon">' + icon('sparkles', 15) + '</span><div class="ai-dots" aria-label="Thinking"><i></i><i></i><i></i></div></div>');
      const r = await api('chat', { message: text, conversation_id: conv ? conv.id : 0, page: pageContext(), attachment: mine });
      typing.remove(); busy = false; form.classList.remove('busy');
      if (!r.ok) { add('<div class="ai-msg bot"><span class="ai-msg-icon">' + icon('alert-circle', 15) + '</span><div class="ai-msg-body"><div class="ai-text ai-error">' + esc(r.error) + '</div></div></div>'); input.value = text; grow(); return; }
      setConv(r.conversation, r.is_new);
      const el = add(message(r.message));
      thread.scrollTop = Math.max(0, el.offsetTop - 12);
      return r.message.content;
    }
    function grow() { input.style.height = 'auto'; input.style.height = Math.min(140, input.scrollHeight) + 'px'; }
    input.addEventListener('input', grow);
    input.addEventListener('keydown', (e) => { if (e.key === 'Enter' && !e.shiftKey && !e.isComposing) { e.preventDefault(); ask(input.value); } });
    form.addEventListener('submit', (e) => { e.preventDefault(); ask(input.value); });
    thread.addEventListener('click', (e) => { const s = e.target.closest('[data-ai-suggest]'); if (s) ask(s.textContent); });
    $('[data-ai-attach]', form).addEventListener('click', () => fileInput.click());
    fileInput.addEventListener('change', () => {
      const f = fileInput.files[0]; fileInput.value = '';
      if (!f) return;
      if (f.size > 4 * 1024 * 1024) return UI.toast('Attach a file up to 4 MB.', 'error');
      const rd = new FileReader();
      rd.onload = () => { setAttachment({ name: f.name, data: String(rd.result).split(',')[1] }); input.focus(); };
      rd.readAsDataURL(f);
    });
    chip.addEventListener('click', (e) => { if (e.target.closest('button')) setAttachment(null); });
    // ---- voice command: record, turn into text, send like a typed message. Replies are always text.
    const micBtn = $('[data-ai-voice]', form);
    function stopVoice() { if (voice) voice.cancel(); }
    function startVoice() {
      if (busy) return UI.toast('Wait for the reply to finish first.', 'error');
      if (opts.onActivity) opts.onActivity();
      const bar = add('<div class="ai-voice" data-state="starting"><span class="ai-orb"></span><span data-voice-status role="status">Starting the microphone…</span><button type="button" class="ai-btn" data-voice-done disabled>' + icon('check', 15) + ' Done</button><button type="button" class="ai-btn" data-voice-cancel>Cancel</button></div>');
      const done = bar.querySelector('[data-voice-done]');
      const close = () => { bar.remove(); voice = null; micBtn.classList.remove('live'); };
      done.addEventListener('click', () => { if (voice) voice.done(); });
      bar.querySelector('[data-voice-cancel]').addEventListener('click', stopVoice);
      voice = VoiceCommand({
        state: (state, text) => {
          bar.dataset.state = state;
          bar.querySelector('[data-voice-status]').textContent = text;
          done.disabled = state !== 'listening';
          micBtn.classList.toggle('live', state === 'listening');
          if (state === 'listening') done.focus({ preventScroll: true });
          else bar.style.setProperty('--level', 0);
        },
        level: (v) => bar.style.setProperty('--level', Math.min(1, v * 4).toFixed(2)),
        text: (words) => { close(); if (busy) { input.value = words; grow(); } else ask(words); },
        end: (why) => { close(); if (why) UI.toast(why, 'error'); if (!thread.children.length) welcome(); },
      });
    }
    micBtn.addEventListener('click', () => { if (voice) voice.done(); else startVoice(); });
    // Space bar works like “Done” when you are not typing.
    document.addEventListener('keydown', (e) => {
      if (!voice || e.code !== 'Space' || e.repeat || /^(INPUT|TEXTAREA|SELECT|BUTTON|A)$/.test(e.target.tagName) || !form.offsetParent) return;
      e.preventDefault();
      voice.done();
    });
    return { ask, load, reset, current: () => conv, focus: () => input.focus() };
  }

  // ---------------------------------------------------------------- voice command
  const MAX_SECONDS = 60;

  /** 16 kHz mono WAV, base64 encoded. */
  function wav(chunks) {
    const n = chunks.reduce((a, c) => a + c.length, 0), bytes = new Uint8Array(44 + n * 2), v = new DataView(bytes.buffer);
    const tag = (at, t) => { for (let i = 0; i < t.length; i++) bytes[at + i] = t.charCodeAt(i); };
    tag(0, 'RIFF'); v.setUint32(4, 36 + n * 2, true); tag(8, 'WAVEfmt '); v.setUint32(16, 16, true); v.setUint16(20, 1, true); v.setUint16(22, 1, true);
    v.setUint32(24, 16000, true); v.setUint32(28, 32000, true); v.setUint16(32, 2, true); v.setUint16(34, 16, true); tag(36, 'data'); v.setUint32(40, n * 2, true);
    let at = 44;
    chunks.forEach((c) => c.forEach((x) => { v.setInt16(at, x, true); at += 2; }));
    let bin = '';
    for (let i = 0; i < bytes.length; i += 0x8000) bin += String.fromCharCode.apply(null, bytes.subarray(i, i + 0x8000));
    return btoa(bin);
  }

  /**
   * One spoken command. The microphone is open only until “Done”; background noise cannot end it.
   * The server turns the recording into text; without an API key the browser's recognition is used.
   */
  function VoiceCommand(h) {
    let ctx = null, stream = null, node = null, recog = null, limit = null, words = '', listening = false, closed = false;
    const chunks = [];
    const WORKLET = 'class P extends AudioWorkletProcessor{constructor(){super();this.b=[];this.n=0}process(i){const c=i[0][0];if(c){this.b.push(c.slice(0));this.n+=c.length;if(this.n>=sampleRate/10){const o=new Float32Array(this.n);let k=0;for(const x of this.b){o.set(x,k);k+=x.length}this.port.postMessage(o,[o.buffer]);this.b=[];this.n=0}}return true}}registerProcessor("cx-pcm",P)';

    function release() {
      clearTimeout(limit);
      if (node) { node.port.onmessage = null; node.disconnect(); node = null; }
      if (stream) { stream.getTracks().forEach((t) => t.stop()); stream = null; }
      if (ctx) { ctx.close().catch(() => {}); ctx = null; }
      if (recog) { recog.onend = null; recog.onerror = null; recog.onresult = null; try { recog.abort(); } catch (e) { /* ignore */ } recog = null; }
    }
    function end(why) { if (closed) return; closed = true; release(); h.end(why || ''); }
    function deliver(text) { if (closed) return; closed = true; release(); h.text(text); }
    function ready(hint) {
      listening = true;
      limit = setTimeout(done, MAX_SECONDS * 1000);
      h.state('listening', hint);
    }

    async function record() {
      if (!navigator.mediaDevices) return end('The microphone is only available on https or localhost.');
      try {
        const s = await navigator.mediaDevices.getUserMedia({ audio: { channelCount: 1, noiseSuppression: true, autoGainControl: true } });
        if (closed) return s.getTracks().forEach((t) => t.stop());
        stream = s;
        ctx = new (window.AudioContext || window.webkitAudioContext)();
        const url = URL.createObjectURL(new Blob([WORKLET], { type: 'application/javascript' }));
        await ctx.audioWorklet.addModule(url); URL.revokeObjectURL(url);
      } catch (e) { return end('Microphone access was blocked. Allow it in the browser and try again.'); }
      if (closed) return;
      node = new AudioWorkletNode(ctx, 'cx-pcm');
      const rate = ctx.sampleRate;
      node.port.onmessage = (e) => {
        const f = e.data, ratio = rate / 16000, n = Math.floor(f.length / ratio), pcm = new Int16Array(n);
        let sum = 0;
        for (let i = 0; i < n; i++) { const a = Math.floor(i * ratio), b = Math.max(a + 1, Math.floor((i + 1) * ratio)); let s = 0; for (let j = a; j < b && j < f.length; j++) s += f[j]; s = Math.max(-1, Math.min(1, s / (b - a))); sum += s * s; pcm[i] = s * 0x7fff; }
        chunks.push(pcm);
        if (listening) h.level(Math.sqrt(sum / Math.max(1, n)));
      };
      ctx.createMediaStreamSource(stream).connect(node);
      ready('Listening… press “Done” when you finish');
    }

    async function transcribe() {
      const audio = wav(chunks);
      release();
      const r = await api('transcribe', { audio });
      if (closed) return;
      if (!r.ok) return end(r.error);
      if (!r.text) return end('I did not catch anything. Press the microphone to try again.');
      deliver(r.text);
    }

    function dictate() {
      const SR = window.SpeechRecognition || window.webkitSpeechRecognition;
      if (!SR) return end('Voice needs a Gemini API key, or a browser with speech recognition (Chrome or Edge).');
      const start = () => {
        const before = words;
        recog = new SR(); recog.lang = 'en-GB'; recog.continuous = true; recog.interimResults = true;
        recog.onresult = (e) => { words = (before + ' ' + Array.from(e.results).map((r) => r[0].transcript).join('')).trim(); if (listening) h.state('listening', 'Heard: ' + words); };
        recog.onerror = (e) => { if (e.error !== 'no-speech' && e.error !== 'aborted') end(e.error === 'not-allowed' ? 'Microphone access was blocked.' : 'Voice recognition failed (' + e.error + ').'); };
        // Browsers stop on silence: carry on listening until the button is pressed.
        recog.onend = () => { if (closed) return; if (listening) start(); else if (words) deliver(words); else end('I did not catch anything. Press the microphone to try again.'); };
        recog.start();
      };
      ready('Listening… press “Done” when you finish');
      start();
    }

    function done() {
      if (!listening) return;
      listening = false;
      clearTimeout(limit);
      h.state('writing', 'Writing down what you said…');
      if (recog) recog.stop();
      else setTimeout(() => { if (!closed) transcribe(); }, 350);   // keep recording a moment so the last word is not clipped
    }

    if (C.serverVoice) record(); else dictate();
    return { done, cancel: () => end('') };
  }

  window.CalimaxAI = { api, Chat, actionCard, md };

  // ---------------------------------------------------------------- dock (every page except the full assistant)
  const dock = document.getElementById('aiDock');
  if (dock) {
    const panel = $('#aiPanel'), KEY = 'cx_ai_dock';
    let state = {}; try { state = JSON.parse(sessionStorage.getItem(KEY)) || {}; } catch (e) { /* ignore */ }
    const save = () => { try { sessionStorage.setItem(KEY, JSON.stringify(state)); } catch (e) { /* ignore */ } };
    const open = (on) => { panel.hidden = !on; dock.classList.toggle('open', on); state.open = on; save(); };
    const chat = Chat({ root: dock, thread: $('[data-ai-thread]', dock), form: $('[data-ai-form]', dock), onActivity: () => open(true),
      onConversation: (c) => { state.conv = c ? c.id : null; save(); $('[data-ai-expand]', dock).href = C.assistant + (c ? '?c=' + c.id : ''); } });
    let loaded = false;
    const ensure = () => { if (loaded) return; loaded = true; if (state.conv) chat.load(state.conv); else chat.reset(); };
    $('[data-ai-input]', dock).addEventListener('focus', () => { ensure(); open(true); });
    $('[data-ai-close]', dock).addEventListener('click', () => open(false));
    $('[data-ai-new]', dock).addEventListener('click', () => { chat.reset(); chat.focus(); });
    document.addEventListener('keydown', (e) => {
      if (e.key === 'Escape' && !panel.hidden) { open(false); document.activeElement.blur(); }
      if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'k') { e.preventDefault(); ensure(); open(true); chat.focus(); }
    });
    document.addEventListener('click', (e) => {
      const p = e.target.closest('[data-ai-ask]');
      if (p) { e.preventDefault(); ensure(); open(true); chat.ask(p.dataset.aiAsk); }
    });
    if (state.open) { ensure(); open(true); }
    // A narrow screen keeps the composer short.
    if (window.innerWidth < 640) $('[data-ai-input]', dock).placeholder = 'Ask ' + C.name + '…';
  }
})();
