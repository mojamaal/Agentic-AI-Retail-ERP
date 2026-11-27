<?php
/**
 * Outbox: the controlled channel for supplier and customer messages. Messages are queued
 * here; staff send them (mail link / SMS gateway) and mark them sent.
 */
require_once __DIR__ . '/includes/widgets.php';
require_once __DIR__ . '/includes/analytics.php';
require_permission(['purchase.manage', 'orders.manage', 'marketing.manage']);

// Each team sees only its own kind of message.
$types = [];
if (can('purchase.manage')) array_push($types, 'purchase_order', 'supplier');
if (can('orders.manage')) $types[] = 'order';
if (can('marketing.manage')) $types[] = 'campaign';
$scope = "(related_type IN ('" . implode("','", $types) . "'))";

handle_actions([
    'sent' => [['purchase.manage', 'orders.manage', 'marketing.manage'], function ($p) use ($scope) { $s = db()->prepare("UPDATE outbox SET status = 'sent', sent_at = NOW() WHERE id = ? AND status = 'queued' AND $scope"); $s->execute([input_int($p, 'id')]); need($s->rowCount() > 0, 'Already handled.'); return ['Marked as sent.']; }],
    'delete' => [['purchase.manage', 'orders.manage', 'marketing.manage'], function ($p) use ($scope) { $s = db()->prepare("DELETE FROM outbox WHERE id = ? AND status = 'queued' AND $scope"); $s->execute([input_int($p, 'id')]); need($s->rowCount() > 0, 'Only queued messages can be deleted.'); return ['Message deleted.']; }],
]);

$f = input($_GET, 'status', 'queued') === 'sent' ? 'sent' : 'queued';
$list = rows("SELECT * FROM outbox WHERE status = ? AND $scope ORDER BY id DESC LIMIT 200", [$f]);
$pageTitle = 'Outbox';
require __DIR__ . '/includes/header.php';
page_header('Outbox', 'Supplier orders, customer notifications and campaigns waiting to be sent. Connect an e-mail/SMS provider to send automatically.');
echo '<div class="chip-group mb-4"><a class="chip ' . ($f === 'queued' ? 'active' : '') . '" href="?status=queued">Queued</a><a class="chip ' . ($f === 'sent' ? 'active' : '') . '" href="?status=sent">Sent</a></div>';
echo card('Messages', data_table(['To' => fn($m) => e($m['recipient']) . '<div class="cell-sub">' . e(strtoupper($m['channel'])) . '</div>', 'Message' => fn($m) => '<details><summary><strong>' . e($m['subject']) . '</strong></summary><div style="white-space:pre-wrap;max-width:640px" class="text-sm mt-2">' . e($m['body']) . '</div></details>', 'Created' => fn($m) => e(fmt_datetime($m['created_at'])),
    '' => fn($m) => $m['status'] !== 'queued' ? e(fmt_datetime($m['sent_at'])) : '<a class="btn btn-secondary btn-sm" href="' . e(($m['channel'] === 'email' ? 'mailto:' . $m['recipient'] . '?subject=' . rawurlencode((string) $m['subject']) . '&body=' . rawurlencode($m['body']) : 'sms:' . preg_replace('/[^0-9+]/', '', $m['recipient']) . '?body=' . rawurlencode($m['body']))) . '">Open to send</a> ' . post_button('sent', ['id' => $m['id']], 'Mark sent', 'btn-primary btn-sm') . ' ' . post_button('delete', ['id' => $m['id']], 'Delete', 'btn-secondary btn-sm', 'Delete this message?')], $list, 'No messages', '', 'send'));
require __DIR__ . '/includes/footer.php';
