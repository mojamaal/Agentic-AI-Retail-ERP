<?php
/**
 * Gemini API client: generateContent with function calling (text copilot) and
 * short-lived tokens for the Live API (voice). The API key stays on the server.
 */
require_once __DIR__ . '/../../config/config.php';

class GeminiException extends RuntimeException
{
    public function __construct(string $message, public int $httpStatus = 0) { parent::__construct($message); }
}

function gemini_configured(): bool
{
    return GEMINI_API_KEY !== '';
}

function gemini_http(string $url, string $json, int $timeout): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'x-goog-api-key: ' . GEMINI_API_KEY],
        CURLOPT_POSTFIELDS => $json, CURLOPT_TIMEOUT => $timeout, CURLOPT_CONNECTTIMEOUT => 10]);
    // XAMPP on Windows often ships without a CA bundle configured; use the system store.
    if (PHP_OS_FAMILY === 'Windows' && !ini_get('curl.cainfo') && defined('CURLSSLOPT_NATIVE_CA')) curl_setopt($ch, CURLOPT_SSL_OPTIONS, CURLSSLOPT_NATIVE_CA);
    $raw = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    return [$raw, $code, $err];
}

/**
 * One generateContent call, retrying transient failures. Returns the response as objects so
 * the model's parts (including thoughtSignature) can be sent back exactly as received.
 */
function gemini_generate(array $payload, int $timeout = 60): object
{
    if (!gemini_configured()) throw new GeminiException('The Gemini API key is not configured.');
    $url = GEMINI_BASE_URL . '/models/' . rawurlencode(GEMINI_MODEL) . ':generateContent';
    $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    for ($attempt = 1; ; $attempt++) {
        [$raw, $code, $err] = gemini_http($url, $json, $timeout);
        if ($raw !== false && $code < 400) {
            $d = json_decode((string) $raw);
            if (is_object($d)) return $d;
            $e = new GeminiException('Gemini returned an unreadable response.');
        } else {
            $msg = $raw === false ? 'Could not reach Gemini: ' . $err : (json_decode((string) $raw)->error->message ?? "HTTP $code");
            $e = new GeminiException($msg, $raw === false ? 0 : $code);
        }
        $retryable = $e->httpStatus === 0 || $e->httpStatus === 429 || $e->httpStatus >= 500;
        if (!$retryable || $attempt >= 3) throw $e;
        usleep((int) (($attempt * 1.5) * 1_000_000));
    }
}

/** Single-use token that lets the browser open one Live API (voice) session. */
function gemini_live_token(): string
{
    if (!gemini_configured()) throw new GeminiException('The Gemini API key is not configured.');
    $url = preg_replace('#/v1(beta|alpha)?$#', '', GEMINI_BASE_URL) . '/v1beta/auth_tokens';
    [$raw, $code, $err] = gemini_http($url, json_encode(['uses' => 1, 'expireTime' => gmdate('Y-m-d\TH:i:s\Z', time() + 1800), 'newSessionExpireTime' => gmdate('Y-m-d\TH:i:s\Z', time() + 90)]), 20);
    $d = $raw ? json_decode((string) $raw, true) : null;
    if ($raw === false || $code >= 400 || empty($d['name'])) throw new GeminiException('Could not start a voice session: ' . ($d['error']['message'] ?? ($err ?: "HTTP $code")), $code);
    return $d['name'];
}
