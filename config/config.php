<?php
/**
 * Global application configuration (Calimax AI — agentic retail ERP).
 * Not web-accessible directly (blocked by .htaccess in this folder).
 * Secrets live in the project's .env file (git-ignored, web-blocked).
 */

/** Value from .env (or the real environment), else the default. */
function env(string $key, string $default = ''): string
{
    static $file = null;
    if ($file === null) {
        $file = [];
        $path = __DIR__ . '/../.env';
        if (is_file($path)) {
            foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
                if ($line[0] === '#' || !str_contains($line, '=')) continue;
                [$k, $v] = explode('=', $line, 2);
                $file[trim($k)] = trim(trim($v), "\"'");
            }
        }
    }
    $v = $file[$key] ?? getenv($key);
    return ($v === false || $v === null || $v === '') ? $default : (string) $v;
}

date_default_timezone_set('Asia/Colombo');

// ---- Database -------------------------------------------------------------
// This project has its OWN database. Never point it at the original `calipos`.
define('DB_HOST', env('DB_HOST', '127.0.0.1'));
define('DB_NAME', env('DB_NAME', 'calipos-ai'));
define('DB_USER', env('DB_USER', 'root'));
define('DB_PASS', env('DB_PASS', ''));
define('DB_CHARSET', 'utf8mb4');

// ---- App ----------------------------------------------------------------
// Ownership fingerprint (see LICENSE): 6cf0994a11fe60b8
define('APP_NAME', 'Calimax AI');
define('APP_URL', env('APP_URL', 'http://localhost/calipos-ai'));
define('APP_ENV', env('APP_ENV', 'development')); // 'development' | 'production'

// ---- Session / security --------------------------------------------------
define('SESSION_NAME', 'calipos_ai_sid');
define('SESSION_LIFETIME', 60 * 60 * 8); // 8 hours
define('LOGIN_MAX_ATTEMPTS', 5);
define('LOGIN_LOCKOUT_MINUTES', 15);

// ---- AI copilot -----------------------------------------------------------
define('GEMINI_API_KEY', env('GEMINI_API_KEY'));
define('GEMINI_MODEL', env('GEMINI_MODEL', 'gemini-3-flash-preview'));
define('GEMINI_LIVE_MODEL', env('GEMINI_LIVE_MODEL', 'gemini-3.1-flash-live-preview'));
define('GEMINI_LIVE_VOICE', env('GEMINI_LIVE_VOICE', 'Kore'));
define('GEMINI_BASE_URL', rtrim(env('GEMINI_BASE_URL', 'https://generativelanguage.googleapis.com/v1beta'), '/'));
define('TDAI_MEMORY_URL', rtrim(env('TDAI_MEMORY_URL'), '/'));   // TencentDB Agent Memory gateway
define('TDAI_GATEWAY_API_KEY', env('TDAI_GATEWAY_API_KEY'));

// ---- Uploads --------------------------------------------------------------
define('UPLOAD_PRODUCT_DIR', __DIR__ . '/../uploads/products/');
define('UPLOAD_PRODUCT_URL', APP_URL . '/uploads/products/');
define('UPLOAD_EXPENSE_DIR', __DIR__ . '/../uploads/expenses/');
define('UPLOAD_EXPENSE_URL', APP_URL . '/uploads/expenses/');
define('MAX_UPLOAD_BYTES', 2 * 1024 * 1024); // 2MB

// ---- Error reporting --------------------------------------------------
error_reporting(APP_ENV === 'development' ? E_ALL : 0);
ini_set('display_errors', APP_ENV === 'development' ? '1' : '0');
ini_set('log_errors', '1');
