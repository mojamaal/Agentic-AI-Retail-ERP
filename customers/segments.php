<?php
/** Customer segments built from purchase history, plus retention figures. */
require_once __DIR__ . '/../includes/widgets.php';
require_once __DIR__ . '/../includes/analytics.php';
require_permission(['customers.view', 'marketing.manage']);

$seg = input($_GET, 'segment', 'frequent');
if (!isset(SEGMENTS[$seg])) $seg = 'frequent';
$param = input($_GET, 'param');
if ($seg === 'category' && $param === '') $param = 'Kitchen Appliances';
if ($seg === 'cross_sell' && $param === '') $param = 'Televisions|Audio';
$list = customer_segment($seg, $param ?: null, 500);
$consent = count(array_filter($list, fn($c) => $c['marketing_consent']));
$ret = customer_retention(90);

$pageTitle = 'Customer Segments';
require __DIR__ . '/../includes/header.php';
page_header('Customer segments', 'Groups worked out from what customers actually bought.', ask_ai('Prepare a campaign for the customer segment "' . SEGMENTS[$seg] . '"' . ($param ? " ($param)" : ''), 'Draft a campaign with AI')
    . (can('marketing.manage') ? '<a class="btn btn-primary" href="' . e(app_url('/customers/campaigns.php?segment=' . $seg . '&param=' . urlencode($param) . '#new')) . '">' . icon('megaphone', 16) . ' New campaign</a>' : ''));
echo tab_bar(['list' => ['Customers', 'contact'], 'segments' => ['Segments', 'users-round'], 'campaigns' => ['Campaigns', 'megaphone']], 'segments');
echo '<script>document.querySelectorAll(".subnav-item").forEach((a,i)=>a.href=' . json_encode([app_url('/customers/index.php'), app_url('/customers/segments.php'), app_url('/customers/campaigns.php')]) . '[i]);</script>';
echo '<div class="grid grid-4 mb-4">' . kpi('Active customers (90 days)', number_format($ret['active_customers']), 'users', 'blue', 'Previous 90 days: ' . number_format($ret['previous_active']))
    . kpi('Retention', ($ret['retention_pct'] ?? '—') . '%', 'repeat', 'green', 'Of the previous period came back') . kpi('Repeat purchase rate', ($ret['repeat_rate_pct'] ?? '—') . '%', 'shopping-bag', 'purple', 'Bought more than once') . kpi('Average lifetime value', format_money_short($ret['avg_lifetime_value']), 'gem', 'amber') . '</div>';
?>
<form method="get" class="card tight mb-4 filter-bar">
  <div class="chip-group"><?php foreach (SEGMENTS as $k => $l): ?><a class="chip <?= $seg === $k ? 'active' : '' ?>" href="?segment=<?= $k ?>"><?= e($l) ?></a><?php endforeach; ?></div>
  <?php if (in_array($seg, ['category', 'cross_sell', 'inactive'], true)): ?><div class="range-inputs"><input type="hidden" name="segment" value="<?= e($seg) ?>"><input class="form-control sm" name="param" value="<?= e($param) ?>" placeholder="<?= $seg === 'cross_sell' ? 'Bought|Not bought' : ($seg === 'inactive' ? 'Days (90)' : 'Category or product') ?>"><button class="btn btn-secondary btn-sm">Apply</button></div><?php endif; ?>
</form>
<?= card(count($list) . ' customer(s) — ' . SEGMENTS[$seg], data_table(['Customer' => fn($c) => '<a class="link" href="' . e(app_url('/customers/view.php?id=' . $c['id'])) . '">' . e($c['name']) . '</a>', 'Phone' => fn($c) => e($c['phone']), '#Purchases' => fn($c) => (int) $c['purchases'], '#Spent' => fn($c) => format_money($c['spent']), 'Last purchase' => fn($c) => e(fmt_date($c['last_purchase'])), '#Points' => fn($c) => (int) $c['loyalty_points'], 'Marketing' => fn($c) => $c['marketing_consent'] ? '<span class="badge badge-success">Agreed</span>' : '<span class="badge badge-neutral">No consent</span>'], array_slice($list, 0, 150), 'Nobody matches this segment'), "$consent agreed to marketing messages; only they can be contacted. Showing up to 150.") ?>
<?php require __DIR__ . '/../includes/footer.php';
