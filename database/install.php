<?php
/**
 * One-command installer for the Calimax AI database (`calipos-ai`).
 *
 *   php database/install.php            create database + schema (+ demo data if empty)
 *   php database/install.php --fresh    DROP `calipos-ai` and rebuild it with demo data
 *
 * Refuses to touch any database other than the one named for this project.
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); die('CLI only.'); }
require_once __DIR__ . '/../config/config.php';

if (strtolower(DB_NAME) === 'calipos') { fwrite(STDERR, "Refusing to run: DB_NAME points at the original CaliPOS database.\n"); exit(1); }
if (!preg_match('/^[A-Za-z0-9_-]+$/', DB_NAME)) { fwrite(STDERR, "Invalid DB_NAME.\n"); exit(1); }

$root = new PDO('mysql:host=' . DB_HOST . ';charset=utf8mb4', DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
if (in_array('--fresh', $argv, true)) { $root->exec('DROP DATABASE IF EXISTS `' . DB_NAME . '`'); echo "Dropped " . DB_NAME . "\n"; }
$root->exec('CREATE DATABASE IF NOT EXISTS `' . DB_NAME . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
$root->exec('USE `' . DB_NAME . '`');

$has = $root->query("SHOW TABLES LIKE 'users'")->fetch();
if (!$has) {
    $sql = file_get_contents(__DIR__ . '/schema.sql');
    $sql = preg_replace('/^(CREATE DATABASE|USE)\b.*?;\s*$/mi', '', $sql);   // the target database is chosen above
    $sql = preg_replace('/^\s*--.*$/m', '', $sql);
    foreach (preg_split('/;\s*[\r\n]+/', $sql) as $stmt) { if (trim($stmt) !== '') $root->exec($stmt); }
    echo "Base schema imported into " . DB_NAME . "\n";
}
$php = escapeshellarg(PHP_BINARY);
passthru("$php " . escapeshellarg(__DIR__ . '/migrate.php'), $rc);
if ($rc !== 0) exit($rc);
if (!(int) $root->query('SELECT COUNT(*) FROM products')->fetchColumn()) {
    passthru("$php " . escapeshellarg(__DIR__ . '/seed_demo.php'), $rc);
}
exit($rc);
