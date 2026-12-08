<?php
/**
 * Runs the forecasting engine over the ERP's data, stores the results, and answers
 * "how much will we sell" questions. Recomputed once a day (or on demand).
 *
 * Keys: "p:<variant>" units for the whole business · "r:<branch>" revenue per location (0 = all).
 * Location-level product demand is the business forecast split by each location's recent share,
 * which is far steadier than modelling thin per-shop series.
 */
require_once __DIR__ . '/../functions.php';
require_once __DIR__ . '/engine.php';

/** Last complete day that has trading data. Days after it are unknown, not zero. */
function fc_asof(): ?string
{
    static $d = false;
    if ($d === false) {
        $s = db()->query('SELECT DATE(MAX(sale_date)) FROM sales WHERE status IN ' . SALE_COUNTED . ' AND sale_date < CURDATE()');
        $d = $s->fetchColumn() ?: null;
    }
    return $d;
}

function fc_meta(): ?array
{
    $s = db()->query("SELECT setting_value FROM settings WHERE setting_key = 'forecast_meta'");
    $m = json_decode((string) $s->fetchColumn(), true);
    return is_array($m) ? $m : null;
}

/** Make sure forecasts exist for the current data. */
function fc_ensure(bool $force = false): ?array
{
    $asof = fc_asof();
    if (!$asof) return null;
    $meta = fc_meta();
    if (!$force && $meta && $meta['asof'] === $asof && strtotime($meta['at']) > time() - 86400) return $meta;
    if (db()->inTransaction()) return $meta;   // never recompute inside someone else's transaction
    $lock = db()->query("SELECT GET_LOCK('calimax_forecast', 30)")->fetchColumn();
    if (!$lock) return $meta;
    try {
        $meta = fc_meta();
        if (!$force && $meta && $meta['asof'] === $asof && strtotime($meta['at']) > time() - 86400) return $meta;
        return fc_run($asof);
    } finally {
        db()->query("SELECT RELEASE_LOCK('calimax_forecast')");
    }
}

function fc_run(string $asof): array
{
    $t0 = microtime(true);
    $pdo = db();
    $from = date('Y-m-d', strtotime("$asof -540 days"));
    $end = date('Y-m-d', strtotime("$asof +1 day"));

    $unit = $pdo->prepare('SELECT si.variant_id, s.branch_id, DATE(s.sale_date) AS d, SUM(si.quantity - si.returned_qty) AS q FROM sale_items si JOIN sales s ON s.id = si.sale_id
        WHERE s.status IN ' . SALE_COUNTED . ' AND s.sale_date >= ? AND s.sale_date < ? GROUP BY si.variant_id, s.branch_id, d');
    $unit->execute([$from, $end]);
    $rev = $pdo->prepare('SELECT branch_id, DATE(sale_date) AS d, SUM(total_amount) AS v FROM sales WHERE status IN ' . SALE_COUNTED . ' AND sale_date >= ? AND sale_date < ? GROUP BY branch_id, d');
    $rev->execute([$from, $end]);

    $trading = []; $revenue = [];
    foreach ($rev->fetchAll() as $r) {
        $revenue[(int) $r['branch_id']][$r['d']] = (float) $r['v'];
        $revenue[0][$r['d']] = ($revenue[0][$r['d']] ?? 0) + (float) $r['v'];
        $trading[$r['d']] = true;
    }
    ksort($trading);
    $days = array_keys($trading);
    $sold = []; $byBranch = []; $totalUnits = array_fill_keys($days, 0.0);
    $recent = date('Y-m-d', strtotime("$asof -90 days"));
    foreach ($unit->fetchAll() as $r) {
        $v = (int) $r['variant_id']; $q = (float) $r['q'];
        $sold[$v][$r['d']] = ($sold[$v][$r['d']] ?? 0) + $q;
        $totalUnits[$r['d']] += $q;
        if ($r['d'] >= $recent) $byBranch[$v][(int) $r['branch_id']] = ($byBranch[$v][(int) $r['branch_id']] ?? 0) + $q;
    }

    // Back-test origins and the calendar fitted on only the data before each one.
    $origins = [];
    for ($w = FC_SELECT + FC_HOLDOUT; $w >= 1; $w--) $origins[] = date('Y-m-d', strtotime("$asof -" . ($w * FC_STEP - 1) . ' days'));
    $cals = ['full' => fc_calendar($totalUnits)];
    $revCals = ['full' => fc_calendar($revenue[0] ?? [])];
    foreach ($origins as $o) {
        $cals[$o] = fc_calendar(array_filter($totalUnits, fn($d) => $d < $o, ARRAY_FILTER_USE_KEY));
        $revCals[$o] = fc_calendar(array_filter($revenue[0] ?? [], fn($d) => $d < $o, ARRAY_FILTER_USE_KEY));
    }
    $future = [];
    for ($i = 1; $i <= FC_HORIZON; $i++) $future[] = date('Y-m-d', strtotime("$asof +$i days"));

    $stock = $pdo->query('SELECT id, stock_qty FROM product_variants')->fetchAll(PDO::FETCH_KEY_PAIR);
    $first = [];
    foreach ($pdo->query('SELECT v.id, DATE(LEAST(v.created_at, p.created_at)) FROM product_variants v JOIN products p ON p.id = v.product_id')->fetchAll(PDO::FETCH_KEY_PAIR) as $v => $d) $first[$v] = $d;

    $pdo->beginTransaction();
    $pdo->exec('DELETE FROM forecasts');
    $ins = $pdo->prepare('INSERT INTO forecasts (skey, daily, sigma, model, shares, wape, base_wape) VALUES (?,?,?,?,?,?,?)');
    $zero = ['err' => 0, 'base' => 0, 'actual' => 0, 'bias' => 0, 'covered' => 0, 'windows' => 0];
    $totals = ['p' => $zero, 'r' => $zero];
    $save = function (string $key, array $f, ?array $shares) use ($ins, &$totals) {
        $ins->execute([$key, json_encode(array_map(fn($x) => round($x, 4), $f['daily'])), $f['sigma'], $f['model'], $shares ? json_encode($shares) : null,
            $f['actual'] > 0 ? round($f['abs_err'] / $f['actual'] * 100, 1) : null, $f['actual'] > 0 ? round($f['abs_base'] / $f['actual'] * 100, 1) : null]);
        $g = $key[0];
        if ($key === 'r:0') return;   // do not count the business total twice
        $totals[$g]['err'] += $f['abs_err']; $totals[$g]['base'] += $f['abs_base']; $totals[$g]['actual'] += $f['actual'];
        $totals[$g]['bias'] += $f['bias']; $totals[$g]['covered'] += $f['covered']; $totals[$g]['windows'] += $f['windows'];
    };

    foreach ($sold as $v => $map) {
        // A product's history starts at its first sale, so new items are not diluted with zeros.
        $start = min(array_keys($map));
        $series = [];
        foreach ($days as $d) if ($d >= $start) $series[$d] = $map[$d] ?? 0.0;
        $f = fc_fit($series, $cals, $origins, $future, (int) ($stock[$v] ?? 0) <= 0);
        $sum = array_sum($byBranch[$v] ?? []);
        $shares = [];
        foreach ($byBranch[$v] ?? [] as $b => $q) $shares[$b] = round($q / $sum, 4);
        $save("p:$v", $f, $shares);
    }
    foreach ($revenue as $b => $map) {
        $start = min(array_keys($map));
        $series = [];
        foreach ($days as $d) if ($d >= $start) $series[$d] = $map[$d] ?? 0.0;
        $save("r:$b", fc_fit($series, $revCals, $origins, $future, false, 0.16), null);   // revenue swings with a few big-ticket sales
    }

    $pct = fn(float $a, float $b) => $b > 0 ? round($a / $b * 100, 1) : null;
    $meta = ['asof' => $asof, 'at' => date('Y-m-d H:i:s'), 'history_days' => count($days), 'series' => count($sold) + count($revenue), 'seconds' => round(microtime(true) - $t0, 1)];
    foreach (['p' => 'products', 'r' => 'revenue'] as $g => $name) {
        $x = $totals[$g];
        $meta[$name] = ['wape' => $pct($x['err'], $x['actual']), 'baseline_wape' => $pct($x['base'], $x['actual']), 'bias' => $pct($x['bias'], $x['actual']), 'coverage80' => $pct($x['covered'], $x['windows'])];
    }
    $pdo->prepare("INSERT INTO settings (setting_key, setting_value) VALUES ('forecast_meta', ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)")->execute([json_encode($meta)]);
    $pdo->commit();
    fc_rows(true);
    return $meta;
}

/** All stored forecasts, keyed. */
function fc_rows(bool $reload = false): array
{
    static $rows = null;
    if ($reload) $rows = null;
    if ($rows === null) {
        $rows = [];
        foreach (db()->query('SELECT * FROM forecasts') as $r) {
            $r['daily'] = json_decode($r['daily'], true);
            $r['shares'] = $r['shares'] ? json_decode($r['shares'], true) : [];
            $rows[$r['skey']] = $r;
        }
    }
    return $rows;
}

/** Index of tomorrow inside the stored daily forecast (which starts the day after "as of"). */
function fc_offset(): int
{
    $m = fc_meta();
    if (!$m) return 0;
    return max(0, min(FC_HORIZON - 31, (int) round((strtotime(date('Y-m-d')) - strtotime($m['asof'])) / 86400) - 1));
}

/**
 * Expected demand for a product over the next $days days.
 * @return array{units: float, sigma: float, daily: float[], low: float, high: float, model: string, wape: ?float}|null
 */
function fc_demand(int $variantId, ?int $branch = null, int $days = 14): ?array
{
    $r = fc_rows()["p:$variantId"] ?? null;
    if (!$r) return null;
    $share = $branch === null ? 1.0 : (float) ($r['shares'][$branch] ?? 0);
    $daily = array_map(fn($v) => $v * $share, array_slice($r['daily'], fc_offset(), max(1, $days)));
    $units = array_sum($daily);
    $sigma = max((float) $r['sigma'] * sqrt(count($daily)) * sqrt($share), sqrt($units));
    return ['units' => $units, 'sigma' => $sigma, 'daily' => $daily, 'low' => max(0, $units - FC_Z80 * $sigma), 'high' => $units + FC_Z80 * $sigma, 'model' => $r['model'], 'wape' => $r['wape'] === null ? null : (float) $r['wape']];
}

/** Expected revenue for a location (0 = whole business). */
function fc_revenue(int $branch = 0, int $days = 30): ?array
{
    $r = fc_rows()["r:$branch"] ?? null;
    if (!$r) return null;
    $daily = array_slice($r['daily'], fc_offset(), max(1, $days));
    $total = array_sum($daily);
    // Forecast errors on neighbouring days are related, so the range grows faster than for units.
    $sigma = (float) $r['sigma'] * sqrt(count($daily) * min(count($daily), FC_STEP) / FC_STEP * 1.0);
    $dates = [];
    for ($i = 1; $i <= count($daily); $i++) $dates[] = date('Y-m-d', strtotime('+' . ($i - 1) . ' days', strtotime(date('Y-m-d'))));
    return ['total' => $total, 'low' => max(0, $total - FC_Z80 * $sigma), 'high' => $total + FC_Z80 * $sigma, 'daily' => $daily, 'dates' => $dates, 'sigma_day' => (float) $r['sigma'], 'model' => $r['model'],
        'wape' => $r['wape'] === null ? null : (float) $r['wape'], 'baseline_wape' => $r['base_wape'] === null ? null : (float) $r['base_wape']];
}

/** Average expected daily demand over the next two weeks, per variant, for a location or the business. */
function fc_daily_rates(?int $branch = null): array
{
    $out = [];
    foreach (fc_rows() as $key => $r) {
        if ($key[0] !== 'p') continue;
        $share = $branch === null ? 1.0 : (float) ($r['shares'][$branch] ?? 0);
        $out[(int) substr($key, 2)] = array_sum(array_slice($r['daily'], fc_offset(), 14)) / 14 * $share;
    }
    return $out;
}
