<?php
/** Marketing campaigns: drafted (by staff or AI), approved, then queued to consenting customers only. */
require_once __DIR__ . '/../includes/widgets.php';
require_once __DIR__ . '/../includes/analytics.php';
require_permission('marketing.manage');

handle_actions([
    'create' => ['marketing.manage', function ($p) {
        $name = input($p, 'name'); $msg = input($p, 'message'); $seg = input($p, 'segment'); $param = input($p, 'segment_param') ?: null; $ch = input($p, 'channel') === 'email' ? 'email' : 'sms';
        need($name !== '' && $msg !== '' && isset(SEGMENTS[$seg]), 'Name, audience and message are required.');
        $n = count(array_filter(customer_segment($seg, $param, 2000), fn($c) => $c['marketing_consent'] && ($ch === 'email' ? $c['email'] : $c['phone'])));
        db()->prepare('INSERT INTO campaigns (name, segment, segment_param, channel, subject, message, audience_count, created_by) VALUES (?,?,?,?,?,?,?,?)')->execute([$name, $seg, $param, $ch, input($p, 'subject') ?: null, $msg, $n, current_user()['id']]);
        return ["Campaign “{$name}” saved as a draft for $n customer(s)."];
    }],
    'send' => ['marketing.manage', function ($p) {
        $c = rows('SELECT * FROM campaigns WHERE id = ? FOR UPDATE', [input_int($p, 'id')])[0] ?? null;
        need($c && $c['status'] === 'draft', 'This campaign was already handled.');
        $aud = array_filter(customer_segment($c['segment'], $c['segment_param'], 2000), fn($x) => $x['marketing_consent'] && ($c['channel'] === 'email' ? $x['email'] : $x['phone']));
        need((bool) $aud, 'No consenting customers match this audience.');
        foreach ($aud as $x) queue_message($c['channel'], $c['channel'] === 'email' ? $x['email'] : $x['phone'], $c['subject'] ?: $c['name'], str_replace('{name}', explode(' ', $x['name'])[0], $c['message']), 'campaign', (int) $c['id']);
        db()->prepare("UPDATE campaigns SET status = 'sent', approved_by = ?, sent_at = NOW(), audience_count = ? WHERE id = ?")->execute([current_user()['id'], count($aud), $c['id']]);
        return ['Campaign approved: ' . count($aud) . ' message(s) queued in the outbox.', '/outbox.php'];
    }],
    'delete' => ['marketing.manage', function ($p) { db()->prepare("DELETE FROM campaigns WHERE id = ? AND status = 'draft'")->execute([input_int($p, 'id')]); return ['Draft deleted.']; }],
]);

$list = rows('SELECT c.*, u.full_name AS creator FROM campaigns c LEFT JOIN users u ON u.id = c.created_by ORDER BY (c.status = "draft") DESC, c.id DESC');
$pageTitle = 'Campaigns';
require __DIR__ . '/../includes/header.php';
page_header('Campaigns', 'Messages go only to customers who agreed to marketing, and only after you approve them.', ask_ai('Which customer segment should we target this month, and draft the message?', 'Plan with AI') . '<button class="btn btn-primary" type="button" data-modal-open="#campModal">' . icon('plus', 16) . ' New campaign</button>');
echo tab_bar(['list' => ['Customers', 'contact'], 'segments' => ['Segments', 'users-round'], 'campaigns' => ['Campaigns', 'megaphone']], 'campaigns');
echo '<script>document.querySelectorAll(".subnav-item").forEach((a,i)=>a.href=' . json_encode([app_url('/customers/index.php'), app_url('/customers/segments.php'), app_url('/customers/campaigns.php')]) . '[i]);</script>';
echo card('Campaigns', data_table(['Campaign' => fn($c) => '<strong>' . e($c['name']) . '</strong>' . ($c['source'] === 'ai' ? ' <span class="badge badge-orange">AI</span>' : '') . '<div class="cell-sub">' . e($c['message']) . '</div>', 'Audience' => fn($c) => e(SEGMENTS[$c['segment']] ?? $c['segment']) . ($c['segment_param'] ? '<div class="cell-sub">' . e($c['segment_param']) . '</div>' : ''), 'Channel' => fn($c) => e(strtoupper($c['channel'])), '#Customers' => fn($c) => (int) $c['audience_count'], 'Status' => fn($c) => status_badge($c['status']) . ($c['sent_at'] ? '<div class="cell-sub">' . e(fmt_datetime($c['sent_at'])) . '</div>' : ''),
    '' => fn($c) => $c['status'] === 'draft' ? post_button('send', ['id' => $c['id']], 'Approve &amp; send', 'btn-primary btn-sm', 'Queue this message to ' . $c['audience_count'] . ' customers?') . ' ' . post_button('delete', ['id' => $c['id']], 'Delete', 'btn-secondary btn-sm', 'Delete this draft?') : ''], $list, 'No campaigns yet', '', 'megaphone'));
$seg = input($_GET, 'segment', 'frequent');
echo modal('campModal', 'New campaign', field('Name', 'name', 'text', '', 'required') . '<div class="form-row">' . select_field('Audience', 'segment', SEGMENTS, $seg) . field('Category / "Bought|Not bought" / days', 'segment_param', 'text', input($_GET, 'param')) . select_field('Channel', 'channel', ['sms' => 'SMS', 'email' => 'E-mail']) . '</div>' . field('E-mail subject', 'subject') . field('Message ({name} = first name)', 'message', 'textarea', '', 'required maxlength="1000"'), 'create', 'Save draft');
echo '<script>if(location.hash==="#new")document.getElementById("campModal").hidden=false;</script>';
require __DIR__ . '/../includes/footer.php';
