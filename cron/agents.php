<?php
/**
 * Run the background agents. Schedule every 30 minutes with Windows Task Scheduler:
 *   C:\xampp\php\php.exe C:\xampp\htdocs\calipos-ai\cron\agents.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); die('CLI only.'); }
require_once __DIR__ . '/../includes/ai/agents.php';

$f = fc_ensure(true);
if ($f) echo "forecasts      {$f['series']} series, product error {$f['products']['wape']}% (simple average {$f['products']['baseline_wape']}%)", PHP_EOL;
foreach (run_agents(true) as $agent => $r) {
    echo str_pad($agent, 14), "found {$r['found']}, proposed {$r['proposed']}", $r['error'] ? "  ERROR: {$r['error']}" : '', PHP_EOL;
}
