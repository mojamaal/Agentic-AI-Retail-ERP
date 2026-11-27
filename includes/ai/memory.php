<?php
/**
 * Long-term memory of the copilot.
 *
 * Primary: TencentDB Agent Memory gateway (github.com/TencentCloud/TencentDB-Agent-Memory),
 * a local service that distils conversations into layered memories and recalls what is
 * relevant to a new question:
 *     GET  /health
 *     POST /recall      { query, session_key }                       -> { context, memory_count }
 *     POST /capture     { user_content, assistant_content, session_key, session_id }
 *     POST /session/end { session_key }
 * Configure TDAI_MEMORY_URL (and TDAI_GATEWAY_API_KEY) in .env — see memory-gateway/README.txt.
 *
 * Always on: a small built-in memory (table ai_memory) holding what the user asked to be
 * remembered and recent turns; it carries the feature when the gateway is off.
 * Memory is private per staff member and never grants access to data.
 */
require_once __DIR__ . '/../../config/db.php';

function memory_session_key(int $userId): string
{
    // "Forget" starts a new key, so earlier gateway memories are never recalled again.
    $s = db()->prepare('SELECT setting_value FROM settings WHERE setting_key = ?');
    $s->execute(["ai_memory_epoch_$userId"]);
    return 'calimax-ai-user-' . $userId . '-' . (int) $s->fetchColumn();
}

/** @return array|null decoded body, null when the gateway is off or failing (memory is best-effort). */
function memory_gateway(string $path, ?array $body, int $timeout = 4): ?array
{
    static $down = false;
    if (TDAI_MEMORY_URL === '' || $down) return null;
    $headers = ['Content-Type: application/json'];
    if (TDAI_GATEWAY_API_KEY !== '') $headers[] = 'Authorization: Bearer ' . TDAI_GATEWAY_API_KEY;
    $ch = curl_init(TDAI_MEMORY_URL . $path);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $headers, CURLOPT_TIMEOUT => $timeout, CURLOPT_CONNECTTIMEOUT_MS => 700]);
    if ($body !== null) { curl_setopt($ch, CURLOPT_POST, true); curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body, JSON_UNESCAPED_UNICODE)); }
    $raw = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($raw === false || $code >= 400) { if ($raw === false) $down = true; error_log("TencentDB memory $path failed (HTTP $code)"); return null; }
    return json_decode((string) $raw, true) ?: [];
}

/** ['active' => bool, 'label' => string, 'detail' => string] for the UI. */
function memory_status(): array
{
    if (TDAI_MEMORY_URL !== '') {
        $h = memory_gateway('/health', null, 2);
        if ($h && in_array($h['status'] ?? '', ['ok', 'degraded'], true)) return ['active' => true, 'label' => 'TencentDB Agent Memory', 'detail' => $h['status'] === 'ok' ? 'Gateway connected' : 'Gateway connected (keyword recall only)'];
        return ['active' => false, 'label' => 'Built-in memory', 'detail' => 'TencentDB gateway is not running'];
    }
    return ['active' => false, 'label' => 'Built-in memory', 'detail' => 'TencentDB gateway not configured'];
}

/** What the copilot should remember for this question. */
function memory_recall(int $userId, string $query): string
{
    $parts = [];
    $r = memory_gateway('/recall', ['query' => mb_substr($query, 0, 1000), 'session_key' => memory_session_key($userId)]);
    $fromGateway = trim((string) ($r['context'] ?? ''));
    if ($fromGateway !== '') $parts[] = $fromGateway;
    $f = db()->prepare("SELECT content FROM ai_memory WHERE user_id = ? AND kind = 'fact' ORDER BY id DESC LIMIT 12");
    $f->execute([$userId]);
    if ($facts = $f->fetchAll(PDO::FETCH_COLUMN)) $parts[] = "Things this user asked you to remember:\n- " . implode("\n- ", array_reverse($facts));
    if ($fromGateway === '') {   // gateway off, or nothing distilled yet
        // Local recall: earlier turns sharing words with the question.
        $words = array_slice(array_values(array_filter(array_unique(preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($query))), fn($w) => mb_strlen($w) >= 4)), 0, 6);
        if ($words) {
            $s = db()->prepare("SELECT content FROM ai_memory WHERE user_id = ? AND kind = 'turn' AND (" . implode(' OR ', array_fill(0, count($words), 'content LIKE ?')) . ') ORDER BY id DESC LIMIT 4');
            $s->execute([$userId, ...array_map(fn($w) => "%$w%", $words)]);
            if ($t = $s->fetchAll(PDO::FETCH_COLUMN)) $parts[] = "Related earlier conversations (figures may be out of date — re-check with tools):\n- " . implode("\n- ", $t);
        }
    }
    return implode("\n\n", $parts);
}

function memory_remember(int $userId, string $fact): int
{
    db()->prepare("INSERT INTO ai_memory (user_id, kind, content) VALUES (?, 'fact', ?)")->execute([$userId, mb_substr(trim($fact), 0, 600)]);
    $id = (int) db()->lastInsertId();
    memory_gateway('/capture', ['user_content' => 'Please remember this: ' . $fact, 'assistant_content' => 'Understood, I will remember it.', 'session_key' => memory_session_key($userId)], 5);
    return $id;
}

/** Store a finished turn locally and in the gateway. */
function memory_capture(int $userId, int $conversationId, string $userText, string $assistantText): void
{
    try {
        $short = fn(string $s, int $n) => mb_substr(trim(preg_replace('/\s+/', ' ', $s)), 0, $n);
        db()->prepare("INSERT INTO ai_memory (user_id, kind, content) VALUES (?, 'turn', ?)")
            ->execute([$userId, 'Asked: "' . $short($userText, 280) . '" — answered: "' . $short($assistantText, 450) . '" (' . date('j M Y') . ')']);
        db()->prepare("DELETE FROM ai_memory WHERE user_id = ? AND kind = 'turn' AND id < (SELECT id FROM (SELECT id FROM ai_memory WHERE user_id = ? AND kind = 'turn' ORDER BY id DESC LIMIT 1 OFFSET 300) x)")->execute([$userId, $userId]);
        memory_gateway('/capture', ['user_content' => mb_substr($userText, 0, 4000), 'assistant_content' => mb_substr($assistantText, 0, 6000), 'session_key' => memory_session_key($userId), 'session_id' => 'conversation-' . $conversationId], 6);
    } catch (Throwable $e) {
        error_log('memory_capture: ' . $e->getMessage());
    }
}

function memory_forget(int $userId): void
{
    db()->prepare('DELETE FROM ai_memory WHERE user_id = ?')->execute([$userId]);
    memory_gateway('/session/end', ['session_key' => memory_session_key($userId)]);
    db()->prepare("INSERT INTO settings (setting_key, setting_value) VALUES (?, '1') ON DUPLICATE KEY UPDATE setting_value = setting_value + 1")->execute(["ai_memory_epoch_$userId"]);
}
