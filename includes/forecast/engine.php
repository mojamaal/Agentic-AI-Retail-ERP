<?php
/**
 * Demand and revenue forecasting (statistical, no external service).
 *
 *  1. Days with no trading are ignored; likely stock-outs are treated as missing, not zero demand.
 *  2. Calendar effects (day of week, month, trend) are fitted on the whole business, where
 *     there is enough data, by ridge regression on log sales.
 *  3. Each series is de-seasonalised and offered to several models. A rolling-origin
 *     back-test picks the best three on older windows; they are averaged. Whether month
 *     effects help is part of that choice.
 *  4. Accuracy and the 80% range are measured on later windows the selection never saw,
 *     and compared with the "average of the last 30 days" rule.
 */

const FC_HORIZON = 90;       // days forecast ahead
const FC_STEP = 14;          // back-test window length
const FC_SELECT = 6;         // back-test windows used to choose models
const FC_HOLDOUT = 4;        // later windows used only to measure accuracy
const FC_Z80 = 1.2816;

/** Gaussian elimination for the small normal-equation systems. */
function fc_solve(array $A, array $b): array
{
    $n = count($b);
    for ($c = 0; $c < $n; $c++) {
        $p = $c;
        for ($r = $c + 1; $r < $n; $r++) if (abs($A[$r][$c]) > abs($A[$p][$c])) $p = $r;
        [$A[$c], $A[$p]] = [$A[$p], $A[$c]];
        [$b[$c], $b[$p]] = [$b[$p], $b[$c]];
        if (abs($A[$c][$c]) < 1e-12) continue;
        for ($r = $c + 1; $r < $n; $r++) {
            $f = $A[$r][$c] / $A[$c][$c];
            if ($f == 0.0) continue;
            for ($k = $c; $k < $n; $k++) $A[$r][$k] -= $f * $A[$c][$k];
            $b[$r] -= $f * $b[$c];
        }
    }
    $x = array_fill(0, $n, 0.0);
    for ($r = $n - 1; $r >= 0; $r--) {
        $s = $b[$r];
        for ($k = $r + 1; $k < $n; $k++) $s -= $A[$r][$k] * $x[$k];
        $x[$r] = abs($A[$r][$r]) < 1e-12 ? 0.0 : $s / $A[$r][$r];
    }
    return $x;
}

/**
 * Day-of-week and month multipliers from business-wide daily totals.
 * @param array $total date => total (trading days only), already limited to the training period
 * @return array{dow: array<int,float>, month: array<int,float>}
 */
function fc_calendar(array $total): array
{
    $none = ['dow' => array_fill(1, 7, 1.0), 'month' => array_fill(1, 12, 1.0)];
    if (count($total) < 56) return $none;
    // features: intercept, trend, 6 weekday dummies, 11 month dummies
    $k = 19;
    $XtX = array_fill(0, $k, array_fill(0, $k, 0.0));
    $Xty = array_fill(0, $k, 0.0);
    $i = 0;
    $n = count($total);
    foreach ($total as $date => $y) {
        $t = strtotime($date);
        $x = [0 => 1.0, 1 => ($i++ - $n / 2) / 365];
        $d = (int) date('N', $t); if ($d > 1) $x[$d] = 1.0;              // 2..7
        $m = (int) date('n', $t); if ($m > 1) $x[6 + $m] = 1.0;          // 8..18
        $v = log($y + 1);
        foreach ($x as $a => $xa) { $Xty[$a] += $xa * $v; foreach ($x as $b => $xb) $XtX[$a][$b] += $xa * $xb; }
    }
    // Ridge: months and trend are shrunk because one year of history cannot pin them down.
    $XtX[1][1] += 2.0;
    for ($a = 2; $a <= 7; $a++) $XtX[$a][$a] += 1.0;
    for ($a = 8; $a < $k; $a++) $XtX[$a][$a] += 6.0;
    $w = fc_solve($XtX, $Xty);
    $dow = [];
    for ($d = 1; $d <= 7; $d++) $dow[$d] = exp($d > 1 ? $w[$d] : 0);
    $month = [];
    for ($m = 1; $m <= 12; $m++) $month[$m] = exp($m > 1 ? $w[6 + $m] : 0);
    $avg = fn(array $a) => array_sum($a) / count($a);
    $ad = $avg($dow); $am = $avg($month);
    return ['dow' => array_map(fn($v) => $v / $ad, $dow), 'month' => array_map(fn($v) => $v / $am, $month)];
}

/** @param string $mode 'season' = weekday x month, 'week' = weekday only, 'none' = no adjustment */
function fc_factor(array $cal, string $date, string $mode = 'season'): float
{
    if ($mode === 'none') return 1.0;
    static $stamp = [];
    [$d, $m] = $stamp[$date] ??= [(int) date('N', strtotime($date)), (int) date('n', strtotime($date))];
    return max(0.2, $cal['dow'][$d] * ($mode === 'season' ? $cal['month'][$m] : 1.0));
}

/** Every model combined with every way of treating the calendar: name => [model, mode]. */
function fc_candidates(): array
{
    $out = [];
    foreach (fc_models() as $name => $model) {
        $out["$name, seasonal"] = [$model, 'season'];
        $out["$name, weekly pattern"] = [$model, 'week'];
    }
    $out['Last 30 days, flat'] = [fn(array $z, int $h) => array_fill(0, $h, $z ? array_sum(array_slice($z, -30)) / min(30, count($z)) : 0.0), 'none'];
    return $out;
}

/** Level models on a de-seasonalised series (gaps already removed). Each returns the daily level for days 1..$h. */
function fc_models(): array
{
    $mean = fn(array $z) => $z ? array_sum($z) / count($z) : 0.0;
    $flat = fn(float $v, int $h) => array_fill(0, $h, max(0.0, $v));
    $ses = function (float $alpha) use ($flat, $mean) {
        return function (array $z, int $h) use ($alpha, $flat, $mean) {
            $l = $mean(array_slice($z, 0, 28));
            foreach ($z as $v) $l += $alpha * ($v - $l);
            return $flat($l, $h);
        };
    };
    return [
        'Moving average (4 weeks)'  => fn(array $z, int $h) => $flat($mean(array_slice($z, -28)), $h),
        'Moving average (12 weeks)' => fn(array $z, int $h) => $flat($mean(array_slice($z, -84)), $h),
        'Long-run average'          => fn(array $z, int $h) => $flat($mean($z), $h),
        'Smoothing (slow)'          => $ses(0.02),
        'Smoothing (medium)'        => $ses(0.05),
        'Smoothing (fast)'          => $ses(0.12),
        'Damped trend'              => function (array $z, int $h) use ($mean) {
            $a = 0.08; $beta = 0.02; $phi = 0.97;
            $l = $mean(array_slice($z, 0, 28)); $tr = 0.0;
            foreach ($z as $v) { $prev = $l; $l = $a * $v + (1 - $a) * ($l + $phi * $tr); $tr = $beta * ($l - $prev) + (1 - $beta) * $phi * $tr; }
            $out = []; $acc = 0.0;
            for ($i = 1; $i <= $h; $i++) { $acc += $phi ** $i; $out[] = max(0.0, $l + $acc * $tr); }
            return $out;
        },
        'Intermittent demand (TSB)' => function (array $z, int $h) use ($flat) {
            // Teunter-Syntetos-Babai: probability of a sale x size of a sale.
            $nz = array_values(array_filter($z, fn($v) => $v > 0));
            if (!$nz) return $flat(0.0, $h);
            $p = count($nz) / count($z); $size = array_sum($nz) / count($nz);
            foreach ($z as $v) { $p += 0.05 * (($v > 0 ? 1 : 0) - $p); if ($v > 0) $size += 0.05 * ($v - $size); }
            return $flat($p * $size, $h);
        },
    ];
}

/**
 * Remove stretches that look like stock-outs: a run of zeros that would be very unlikely
 * (p < 0.2%) at the item's normal rate and was followed by sales again — or, at the end of
 * the series, only when there is nothing on the shelf now.
 * @return array date => units, with censored days removed
 */
function fc_uncensor(array $series, bool $emptyNow): array
{
    $vals = array_values($series); $dates = array_keys($series); $n = count($vals);
    $nonzeroDays = count(array_filter($vals));
    if (!$n || !$nonzeroDays) return $series;
    $rate = array_sum($vals) / $n;
    if ($rate < 0.15) return $series;
    $need = (int) ceil(-log(0.002) / $rate);
    $need = max(5, $need);
    for ($i = 0; $i < $n; $i++) {
        if ($vals[$i] > 0) continue;
        $j = $i;
        while ($j < $n && $vals[$j] <= 0) $j++;
        $trailing = $j === $n;
        if ($j - $i >= ($trailing && $emptyNow ? 3 : $need) && (!$trailing || $emptyNow)) {
            for ($x = $i; $x < $j; $x++) unset($series[$dates[$x]]);
        }
        $i = $j;
    }
    return $series;
}

/**
 * Forecast one series.
 * @param array $series    date => value for every trading day
 * @param array $cals      training-end-date => calendar factors (one per back-test origin, plus 'full')
 * @param array $origins   back-test origin dates, oldest first
 * @param bool  $emptyNow  nothing on hand today (affects stock-out detection)
 */
function fc_fit(array $series, array $cals, array $origins, array $future, bool $emptyNow = false, float $minError = 0.0): array
{
    $series = fc_uncensor($series, $emptyNow);
    $candidates = fc_candidates();
    $dates = array_keys($series);
    $errors = [];      // candidate => [window => forecast - actual]
    $actuals = [];
    $baseline = [];
    foreach ($origins as $w => $origin) {
        $before = []; $test = [];
        $cal = $cals[$origin];
        foreach ($dates as $d) {
            if ($d < $origin) $before[$d] = $series[$d];
            elseif (count($test) < FC_STEP) $test[$d] = $series[$d];
        }
        if (count($before) < 56 || count($test) < FC_STEP - 4) continue;
        $actual = array_sum($test);
        $actuals[$w] = $actual;
        $last = array_slice($before, -30);
        $baseline[$w] = array_sum($last) / max(1, count($last)) * count($test) - $actual;
        $z = [];
        foreach (['season', 'week', 'none'] as $mode) foreach ($before as $d => $v) $z[$mode][] = $v / fc_factor($cal, $d, $mode);
        foreach ($candidates as $name => [$model, $mode]) {
            $level = $model($z[$mode], count($test));
            $f = 0.0; $i = 0;
            foreach ($test as $d => $_) $f += $level[$i++] * fc_factor($cal, $d, $mode);
            $errors[$name][$w] = $f - $actual;
        }
    }
    $windows = array_keys($actuals);
    $holdout = array_slice($windows, -FC_HOLDOUT);
    $select = array_slice($windows, 0, max(1, count($windows) - count($holdout)));
    $score = [];
    foreach ($errors as $name => $e) { $sum = 0; foreach ($select as $w) $sum += abs($e[$w] ?? 0); $score[$name] = $sum / max(1, count($select)); }
    asort($score);
    $best = array_slice(array_keys($score), 0, 3) ?: ['Last 30 days, flat'];
    $combined = function (int $w) use ($errors, $best) { $e = 0.0; foreach ($best as $m) $e += ($errors[$m][$w] ?? 0) / count($best); return $e; };

    // Out-of-sample accuracy of the chosen combination.
    $absErr = $absBase = $sumActual = $bias = 0.0;
    foreach ($holdout as $w) { $e = $combined($w); $absErr += abs($e); $absBase += abs($baseline[$w]); $sumActual += $actuals[$w]; $bias += $e; }

    $cal = $cals['full'];
    $h = count($future);
    $daily = array_fill(0, $h, 0.0);
    foreach ($best as $name) {
        [$model, $mode] = $candidates[$name];
        $z = []; foreach ($series as $d => $v) $z[] = $v / fc_factor($cal, $d, $mode);
        $level = $model($z, $h);
        foreach ($future as $i => $d) $daily[$i] += $level[$i] * fc_factor($cal, $d, $mode) / count($best);
    }

    // Spread from back-test errors. The winners look better on the windows that chose them than
    // they will in future, so the typical error of all candidates sets a floor; so does Poisson noise.
    $mean = array_sum(array_slice($daily, 0, FC_STEP)) / FC_STEP;
    $typical = $score ? array_sum(array_slice($score, 0, (int) ceil(count($score) / 2))) / ceil(count($score) / 2) * 1.25 : 0.0;
    $spread = function (array $ws, float $level) use ($combined, $typical, $minError) {
        $square = 0.0; foreach ($ws as $w) $square += $combined($w) ** 2;
        // $minError: smallest believable error of a 14-day total, as a share of that total.
        return max(max($ws ? sqrt($square / count($ws)) : 0.0, $typical, $minError * $level * FC_STEP) / sqrt(FC_STEP), sqrt(max($level, 0.0)));
    };
    $sigma = $spread($windows, $mean);
    // Coverage is judged the way it is used: each later window against the spread known before it.
    $covered = 0;
    foreach ($holdout as $w) {
        if (abs($combined($w)) <= FC_Z80 * $spread(array_filter($windows, fn($x) => $x < $w), $actuals[$w] / FC_STEP) * sqrt(FC_STEP)) $covered++;
    }

    return ['daily' => $daily, 'sigma' => $sigma, 'model' => preg_replace('/,.*$/', '', $best[0]) . ' (blend of ' . count($best) . ')',
        'abs_err' => $absErr, 'abs_base' => $absBase, 'actual' => $sumActual, 'bias' => $bias, 'covered' => $covered, 'windows' => count($holdout)];
}

/** Standard normal CDF and density. */
function fc_phi(float $x): float
{
    $t = 1 / (1 + 0.2316419 * abs($x));
    $d = 0.3989423 * exp(-$x * $x / 2);
    $p = $d * $t * (0.3193815 + $t * (-0.3565638 + $t * (1.781478 + $t * (-1.821256 + $t * 1.330274))));
    return $x > 0 ? 1 - $p : $p;
}
function fc_pdf(float $x): float { return 0.3989423 * exp(-$x * $x / 2); }

/** Inverse normal for service levels between 50% and 99.9%. */
function fc_zscore(float $p): float
{
    $lo = 0.0; $hi = 4.0;
    for ($i = 0; $i < 40; $i++) { $m = ($lo + $hi) / 2; if (fc_phi($m) < $p) $lo = $m; else $hi = $m; }
    return ($lo + $hi) / 2;
}
