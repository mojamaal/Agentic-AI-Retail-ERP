<?php
/**
 * Run the background agents. Schedule every 30 minutes with Windows Task Scheduler:
 *   C:\xampp\php\php.exe C:\xampp\htdocs\calipos-ai\cron\agents.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); die('CLI only.'); }
require_once __DIR__ . '/../includes/ai/agents.php';

foreach (run_agents(true) as $agent => $r) {
    echo str_pad($agent, 14), "found {$r['found']}, proposed {$r['proposed']}", $r['error'] ? "  ERROR: {$r['error']}" : '', PHP_EOL;
}
