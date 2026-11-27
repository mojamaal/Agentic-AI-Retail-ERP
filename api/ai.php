<?php
/**
 * Copilot API (JSON, POST, CSRF-protected). Every call runs as the signed-in user.
 * ops: chat, conversations, messages, rename, pin, delete, forget, autonomy,
 *      approve, reject, undo, voice_session, voice_tool, voice_turn
 */
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/ai/agent.php';
require_permission('ai.use');
require_post();
header('Content-Type: application/json');

function out(array $d, int $code = 200): never
{
    http_response_code($code);
    echo json_encode($d, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

$in = json_decode(file_get_contents('php://input'), true);
if (!is_array($in)) out(['ok' => false, 'error' => 'Invalid request.'], 400);
verify_csrf_value($in['csrf_token'] ?? null);
$uid = (int) current_user()['id'];
$op = (string) ($in['op'] ?? '');
$cid = (int) ($in['conversation_id'] ?? 0);
$page = is_array($in['page'] ?? null) ? $in['page'] : [];

/** Basic per-user throttle so a runaway client cannot burn the API quota. */
function throttle(string $bucket, int $perMinute): void
{
    $now = time();
    $_SESSION['ai_rate'][$bucket] = array_filter($_SESSION['ai_rate'][$bucket] ?? [], fn($t) => $t > $now - 60);
    if (count($_SESSION['ai_rate'][$bucket]) >= $perMinute) out(['ok' => false, 'error' => 'Too many requests. Please wait a moment.'], 429);
    $_SESSION['ai_rate'][$bucket][] = $now;
}

try {
    switch ($op) {
        case 'chat':
            throttle('chat', 30);
            $text = trim((string) ($in['message'] ?? ''));
            $att = null;
            if (!empty($in['attachment']['data'])) {
                $a = $in['attachment'];
                $bin = base64_decode((string) $a['data'], true);
                if ($bin === false || strlen($bin) > 4 * 1024 * 1024) out(['ok' => false, 'error' => 'Attach a file up to 4 MB.'], 422);
                $mime = (new finfo(FILEINFO_MIME_TYPE))->buffer($bin);
                if (!in_array($mime, ['application/pdf', 'image/png', 'image/jpeg', 'image/webp', 'text/plain', 'text/csv'], true)) out(['ok' => false, 'error' => 'Only PDF, image or text files can be attached.'], 422);
                $att = ['mime' => $mime, 'data' => base64_encode($bin), 'name' => mb_substr(basename((string) ($a['name'] ?? 'attachment')), 0, 80)];
                if ($text === '') $text = 'Please read the attached file.';
            }
            if ($text === '') out(['ok' => false, 'error' => 'Type a message.'], 422);
            session_write_close();          // don't block the user's other tabs while the model thinks
            set_time_limit(180);
            // The session is closed, so make sure nothing below needs to write to it.
            out(['ok' => true] + ai_chat($cid ?: null, mb_substr($text, 0, 4000), $page, $att));

        case 'conversations':
            $q = trim((string) ($in['q'] ?? ''));
            $params = [$uid]; $where = '';
            if ($q !== '') { $where = ' AND (c.title LIKE ? OR EXISTS (SELECT 1 FROM ai_messages m WHERE m.conversation_id = c.id AND m.content LIKE ?))'; array_push($params, "%$q%", "%$q%"); }
            out(['ok' => true, 'conversations' => array_map(fn($c) => ['id' => (int) $c['id'], 'title' => $c['title'], 'pinned' => (bool) $c['pinned'], 'updated_at' => $c['updated_at']],
                rows("SELECT * FROM ai_conversations c WHERE c.user_id = ? AND c.deleted_at IS NULL$where ORDER BY c.pinned DESC, c.updated_at DESC LIMIT 100", $params))]);

        case 'messages':
            $c = ai_conversation($cid);
            if (!$c) out(['ok' => false, 'error' => 'Chat not found.'], 404);
            out(['ok' => true, 'conversation' => $c, 'messages' => ai_messages($cid)]);

        case 'rename':
        case 'pin':
        case 'delete':
            if (!ai_conversation($cid)) out(['ok' => false, 'error' => 'Chat not found.'], 404);
            if ($op === 'rename') { $t = mb_substr(trim((string) ($in['title'] ?? '')), 0, 120); if ($t === '') out(['ok' => false, 'error' => 'Enter a title.'], 422); db()->prepare('UPDATE ai_conversations SET title = ? WHERE id = ?')->execute([$t, $cid]); }
            elseif ($op === 'pin') db()->prepare('UPDATE ai_conversations SET pinned = ? WHERE id = ?')->execute([empty($in['pinned']) ? 0 : 1, $cid]);
            else db()->prepare('UPDATE ai_conversations SET deleted_at = NOW() WHERE id = ?')->execute([$cid]);
            out(['ok' => true]);

        case 'forget':
            memory_forget($uid);
            log_activity('ai_memory_forget', 'Cleared the AI assistant memory');
            out(['ok' => true, 'message' => 'Memory cleared.']);

        case 'autonomy':
            $l = (string) ($in['level'] ?? '');
            if (!isset(AI_LEVELS[$l])) out(['ok' => false, 'error' => 'Unknown level.'], 422);
            db()->prepare('UPDATE users SET ai_autonomy = ? WHERE id = ?')->execute([$l, $uid]);
            $_SESSION['user']['ai_autonomy'] = $l;
            log_activity('ai_autonomy', 'Set AI autonomy to ' . $l);
            out(['ok' => true, 'effective' => ai_autonomy()]);

        case 'approve': out(['ok' => true, 'action' => ai_execute((int) ($in['action_id'] ?? 0))]);
        case 'reject':  out(['ok' => true, 'action' => ai_reject((int) ($in['action_id'] ?? 0))]);
        case 'undo':    out(['ok' => true, 'action' => ai_undo((int) ($in['action_id'] ?? 0))]);

        // ---------------- Voice (Gemini Live API) ----------------
        case 'voice_session':
            throttle('voice', 8);
            if (!gemini_configured()) out(['ok' => true, 'mode' => 'browser']);
            $token = gemini_live_token();
            $conv = $cid ? ai_conversation($cid) : null;
            $history = $conv ? implode("\n", array_map(fn($m) => ($m['role'] === 'user' ? 'User: ' : 'Assistant: ') . mb_substr($m['content'], 0, 400), array_slice(ai_messages($cid), -8))) : '';
            $system = ai_system_prompt($page, memory_recall($uid, $history ?: 'preferences and recent work'), true) . ($history ? "\nEarlier in this chat:\n$history\n" : '');
            $setup = [
                'model' => 'models/' . GEMINI_LIVE_MODEL,
                'generationConfig' => ['responseModalities' => ['AUDIO'], 'speechConfig' => ['voiceConfig' => ['prebuiltVoiceConfig' => ['voiceName' => GEMINI_LIVE_VOICE]]], 'thinkingConfig' => ['thinkingLevel' => 'minimal']],
                'systemInstruction' => ['parts' => [['text' => $system]]],
                'tools' => [['functionDeclarations' => ai_declarations(ai_tools_for_user())]],
                'inputAudioTranscription' => new stdClass(),
                'outputAudioTranscription' => new stdClass(),
            ];
            out(['ok' => true, 'mode' => 'live', 'url' => 'wss://generativelanguage.googleapis.com/ws/google.ai.generativelanguage.v1beta.GenerativeService.BidiGenerateContentConstrained?access_token=' . rawurlencode($token), 'setup' => $setup]);

        case 'voice_tool':
            throttle('voice_tool', 40);
            $name = (string) ($in['name'] ?? '');
            $conv = $cid ? ai_conversation($cid) : null;
            if (!$conv) $conv = ai_conversation_create('Voice: ' . (trim((string) ($in['heard'] ?? '')) ?: 'conversation'));
            $turn = ['steps' => [], 'blocks' => [], 'actions' => [], 'summaries' => []];
            $result = ai_call_tool($name, is_array($in['args'] ?? null) ? $in['args'] : [], (int) $conv['id'], $turn);
            out(['ok' => true, 'conversation' => $conv, 'response' => (object) $result, 'blocks' => $turn['blocks'], 'steps' => $turn['steps'], 'actions' => array_map('ai_action_view', $turn['actions'])]);

        case 'voice_turn':
            $said = mb_substr(trim((string) ($in['user_text'] ?? '')), 0, 4000);
            $reply = mb_substr(trim((string) ($in['assistant_text'] ?? '')), 0, 8000);
            if ($said === '' && $reply === '') out(['ok' => true]);
            $conv = $cid ? ai_conversation($cid) : null;
            if (!$conv) $conv = ai_conversation_create($said ?: 'Voice conversation');
            $id = (int) $conv['id'];
            if ($said !== '') ai_message_add($id, 'user', $said, ['mode' => 'voice']);
            // Only actions that belong to this user's conversation may be attached to the message.
            $acts = array_values(array_filter(array_map('intval', (array) ($in['actions'] ?? [])), fn($x) => ($a = ai_action($x)) && (int) $a['conversation_id'] === $id));
            $blocks = array_slice(array_filter((array) ($in['blocks'] ?? []), 'is_array'), 0, 8);
            ai_message_add($id, 'assistant', $reply ?: '(voice reply)', ['mode' => 'voice', 'actions' => $acts, 'blocks' => $blocks]);
            if ($said !== '') memory_capture($uid, $id, $said, $reply);
            out(['ok' => true, 'conversation' => ai_conversation($id)]);

        default: out(['ok' => false, 'error' => 'Unknown operation.'], 400);
    }
} catch (ToolError $e) {
    out(['ok' => false, 'error' => $e->getMessage()], 422);
} catch (GeminiException $e) {
    error_log('AI API: ' . $e->getMessage());
    out(['ok' => false, 'error' => $e->getMessage()], 502);
} catch (Throwable $e) {
    error_log('AI API: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
    out(['ok' => false, 'error' => APP_ENV === 'development' ? $e->getMessage() : 'Something went wrong.'], 500);
}
