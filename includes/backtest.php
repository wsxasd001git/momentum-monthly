<?php
/**
 * Server-side backtest for locked screeners.
 *
 * When a shortcode locks any parameter, the browser does not receive the raw
 * price data. It sends its settings to the server instead, and the server
 * applies the locked values itself, so they cannot be changed from the browser.
 *
 * The computation is a direct port of buildIndexes / buildMatrix /
 * buildPortfolio in assets/js/momentum-app.js and must stay in sync with it:
 * for the same data and settings both produce the same output.
 */

if (!defined('ABSPATH')) {
    exit;
}

// ─────────────────────────────────────────────────────────────────────────────
// Settings: shortcode attributes → initial settings (mirrors MomentumApp state)
// ─────────────────────────────────────────────────────────────────────────────

/** Lock attribute → settings keys it freezes. */
function momentum_month_lock_map() {
    return array(
        'lookback'  => array('lookbackPeriod'),
        'holding'   => array('holdingPeriod'),
        'topn'      => array('topN'),
        'dividends' => array('useDividends'),
        'skip'      => array('skipWeeks'),
        'vol'       => array('useVolFilter', 'maxVol'),
        'riskadj'   => array('useRiskAdj'),
        'return'    => array('useReturnFilter', 'minReturn', 'maxReturn'),
    );
}

/** Same truthiness rule the shortcode template uses to draw a lock. */
function momentum_month_is_locked_attr($val) {
    return !empty($val) && $val !== '0';
}

/** Locks from shortcode attributes: [ 'lookback' => bool, ... ]. */
function momentum_month_locks_from_atts($atts) {
    $locks = array();
    foreach (array_keys(momentum_month_lock_map()) as $name) {
        $key = 'lock_' . $name;
        $locks[$name] = momentum_month_is_locked_attr(isset($atts[$key]) ? $atts[$key] : '0');
    }
    return $locks;
}

/** Mirrors dsBool() in momentum-app.js. */
function momentum_month_ds_bool($raw, $fallback) {
    if ($raw === null || $raw === '' || $raw === false) return $fallback;
    $v = strtolower(trim((string) $raw));
    return in_array($v, array('1', 'true', 'yes', 'on'), true);
}

/** Mirrors dsInt() in momentum-app.js (parseInt semantics + clamping). */
function momentum_month_ds_int($raw, $fallback, $min, $max) {
    if ($raw === null || trim((string) $raw) === '') return $fallback;
    if (!preg_match('/^\s*([+-]?\d+)/', (string) $raw, $m)) return $fallback;
    $n = (int) $m[1];
    return max($min, min($max, $n));
}

/** Initial settings exactly as MomentumApp computes them from data-* attributes. */
function momentum_month_settings_from_atts($atts) {
    $a = function ($k) use ($atts) { return isset($atts[$k]) ? $atts[$k] : ''; };
    return array(
        'lookbackPeriod'  => momentum_month_ds_int($a('lookback'), 13, 1, 24),
        'holdingPeriod'   => momentum_month_ds_int($a('holding'), 4, 1, 6),
        'topN'            => momentum_month_ds_int($a('topn'), 10, 5, 30),
        'skipWeeks'       => momentum_month_ds_bool($a('skip'), true) ? 1 : 0,
        'useDividends'    => momentum_month_ds_bool($a('dividends'), true),
        'useVolFilter'    => momentum_month_ds_bool($a('volfilter'), false),
        'maxVol'          => momentum_month_ds_int($a('maxvol'), 50, 20, 100),
        'useRiskAdj'      => momentum_month_ds_bool($a('riskadj'), false),
        'useReturnFilter' => momentum_month_ds_bool($a('returnfilter'), false),
        'minReturn'       => momentum_month_ds_int($a('minreturn'), 30, -50, 100),
        'maxReturn'       => momentum_month_ds_int($a('maxreturn'), 160, 50, 300),
    );
}

/** Parse the shortcode's tickers attribute into an upper-case list. */
function momentum_month_parse_tickers($raw) {
    $out = array();
    foreach (explode(',', (string) $raw) as $t) {
        $t = strtoupper(trim($t));
        if ($t !== '') $out[] = $t;
    }
    return $out;
}

/**
 * Merge settings sent by the browser over the shortcode's initial settings.
 * Unlocked keys are validated and clamped to their slider ranges; locked keys
 * always keep the shortcode value, whatever the browser sent.
 */
function momentum_month_resolve_settings($base, $locked_keys, $client) {
    $ranges = array(
        'lookbackPeriod' => array(1, 24),
        'holdingPeriod'  => array(1, 6),
        'topN'           => array(5, 30),
        'maxVol'         => array(20, 100),
        'minReturn'      => array(-50, 100),
        'maxReturn'      => array(50, 300),
    );
    $bools = array('useDividends', 'useVolFilter', 'useRiskAdj', 'useReturnFilter');

    $s = $base;
    if (!is_array($client)) $client = array();

    foreach ($s as $key => $_) {
        if (in_array($key, $locked_keys, true) || !array_key_exists($key, $client)) continue;
        $v = $client[$key];
        if (isset($ranges[$key])) {
            if (!is_numeric($v)) continue;
            $s[$key] = max($ranges[$key][0], min($ranges[$key][1], (int) $v));
        } elseif (in_array($key, $bools, true)) {
            $s[$key] = ($v === true || $v === 1 || $v === '1' || $v === 'true');
        } elseif ($key === 'skipWeeks') {
            $s[$key] = ($v === true || (is_numeric($v) && (int) $v > 0)) ? 1 : 0;
        }
    }
    return $s;
}

// ─────────────────────────────────────────────────────────────────────────────
// Signed config token: carries the shortcode's settings and locks to the AJAX
// endpoint without trusting the browser to report them honestly.
// ─────────────────────────────────────────────────────────────────────────────

function momentum_month_token_key() {
    return 'momentum_month_lock|' . wp_salt('auth');
}

function momentum_month_make_token($config) {
    $payload = rtrim(strtr(base64_encode(wp_json_encode($config)), '+/', '-_'), '=');
    return $payload . '.' . hash_hmac('sha256', $payload, momentum_month_token_key());
}

/** Returns the config array, or null when the token is missing or forged. */
function momentum_month_verify_token($token) {
    if (!is_string($token) || strpos($token, '.') === false) return null;
    list($payload, $sig) = explode('.', $token, 2);
    $expected = hash_hmac('sha256', $payload, momentum_month_token_key());
    if (!hash_equals($expected, $sig)) return null;
    $json = base64_decode(strtr($payload, '-_', '+/'), true);
    $config = $json !== false ? json_decode($json, true) : null;
    if (!is_array($config) || !isset($config['base'], $config['locked']) || !is_array($config['base'])) return null;
    return $config;
}

/** Config stored in the token for a locked shortcode. */
function momentum_month_locked_config($atts) {
    $locked_keys = array();
    $map = momentum_month_lock_map();
    foreach (momentum_month_locks_from_atts($atts) as $name => $on) {
        if ($on) $locked_keys = array_merge($locked_keys, $map[$name]);
    }
    return array(
        'base'    => momentum_month_settings_from_atts($atts),
        'locked'  => $locked_keys,
        'tickers' => momentum_month_parse_tickers(isset($atts['tickers']) ? $atts['tickers'] : ''),
    );
}

/**
 * Handle one backtest request for a locked screener.
 * Returns [ 'ok' => true, 'data' => ... ] or [ 'ok' => false, 'message' => ... ].
 */
function momentum_month_backtest_request($data, $token, $client_settings) {
    $config = momentum_month_verify_token($token);
    if (!$config) {
        return array('ok' => false, 'message' => 'Не удалось проверить настройки скринера. Обновите страницу.');
    }
    if (!is_array($data) || empty($data['prices'])) {
        return array('ok' => false, 'message' => 'Excel файл не настроен или не содержит данных.');
    }

    $settings = momentum_month_resolve_settings($config['base'], $config['locked'], $client_settings);
    $tickers  = isset($config['tickers']) && is_array($config['tickers']) ? $config['tickers'] : array();

    $idx = momentum_month_bt_build_indexes($data['prices'], isset($data['dividends']) ? $data['dividends'] : null, $tickers);
    if (!$idx) {
        return array('ok' => false, 'message' => 'Ошибка инициализации данных.');
    }
    if ($idx['m'] === 0 && $tickers) {
        return array('ok' => false, 'message' => 'Ни один из тикеров, указанных в атрибуте tickers, не найден в таблице. Проверьте написание тикеров.');
    }

    $matrix = momentum_month_bt_build_matrix($idx, $settings);
    $result = momentum_month_bt_build_portfolio($idx, $matrix, $settings);

    return array('ok' => true, 'data' => array(
        'stats'    => array('n' => $idx['n'], 'm' => $idx['m'], 'activeTickers' => $idx['activeTickers']),
        'settings' => $settings,
        'result'   => $result,
    ));
}

// ─────────────────────────────────────────────────────────────────────────────
// Computation (port of momentum-app.js). Missing prices are null (NaN in JS).
// ─────────────────────────────────────────────────────────────────────────────

/** JS Number.prototype.toFixed: correctly rounded, exact ties go away from zero. */
function momentum_month_bt_fixed($x, $digits) {
    $x = (float) $x;
    if ($x == 0.0) $x = 0.0; // JS prints -0 as "0.00"
    // sprintf is correctly rounded but breaks exact ties to even, while JS
    // rounds them up. An exact tie at `d` digits means x·2^(d+1) is an odd
    // integer (scaling by a power of two is exact, unlike scaling by 10^d).
    $q = abs($x) * pow(2, $digits + 1);
    if ($q < 9.0e15 && $q == floor($q) && fmod($q, 2.0) == 1.0) {
        $n = ($q * pow(5, $digits) + 1) / 2; // the larger candidate, as in JS
        return ($x < 0 ? '-' : '') . sprintf('%.' . $digits . 'f', $n / pow(10, $digits));
    }
    return sprintf('%.' . $digits . 'f', $x);
}

/** Excel serial (or date string) → Unix time in seconds, like parseExcelDate(). */
function momentum_month_bt_excel_time($val) {
    if (is_int($val) || is_float($val)) {
        return round(($val - 25569) * 86400000) / 1000;
    }
    $t = strtotime((string) $val . ' UTC');
    return $t === false ? 0 : $t;
}

function momentum_month_bt_format_date($ts) {
    return gmdate('Y-m-d', (int) floor($ts));
}

function momentum_month_bt_positive($v) {
    return ($v !== null && !is_bool($v) && is_numeric($v) && (float) $v > 0) ? (float) $v : null;
}

function momentum_month_bt_build_indexes($prices_raw, $dividends_raw, $allowed_tickers) {
    if (empty($prices_raw)) return null;
    $prices_raw = array_values($prices_raw);

    $tickers = array();
    foreach (array_keys($prices_raw[0]) as $k) {
        if ((string) $k !== 'Time') $tickers[] = (string) $k;
    }
    if (!empty($allowed_tickers)) {
        $allow = array_flip(array_map('strtoupper', $allowed_tickers));
        $tickers = array_values(array_filter($tickers, function ($t) use ($allow) {
            return isset($allow[strtoupper($t)]);
        }));
    }

    $n = count($prices_raw);
    $m = count($tickers);
    $dividends_raw = is_array($dividends_raw) ? array_values($dividends_raw) : null;
    $has_divs = !empty($dividends_raw);

    $dates = array();
    for ($i = 0; $i < $n; $i++) {
        $dates[$i] = momentum_month_bt_excel_time(isset($prices_raw[$i]['Time']) ? $prices_raw[$i]['Time'] : null);
    }

    $prices_by = $run_by = $psum_by = $psumsq_by = $dprefix_by = array();

    foreach ($tickers as $ticker) {
        $prices = array();
        for ($i = 0; $i < $n; $i++) {
            $prices[$i] = momentum_month_bt_positive(isset($prices_raw[$i][$ticker]) ? $prices_raw[$i][$ticker] : null);
        }
        $prices_by[$ticker] = $prices;

        $run = array();
        $run[0] = $prices[0] === null ? 0 : 1;
        for ($i = 1; $i < $n; $i++) {
            $run[$i] = $prices[$i] === null ? 0 : min($run[$i - 1] + 1, 65535);
        }
        $run_by[$ticker] = $run;

        $psum  = array(0 => 0.0);
        $psums = array(0 => 0.0);
        for ($i = 1; $i < $n; $i++) {
            $p0 = $prices[$i - 1];
            $p1 = $prices[$i];
            if ($p0 !== null && $p1 !== null && $p0 > 0) {
                $r = ($p1 - $p0) / $p0;
                $psum[$i]  = $psum[$i - 1] + $r;
                $psums[$i] = $psums[$i - 1] + $r * $r;
            } else {
                $psum[$i]  = $psum[$i - 1];
                $psums[$i] = $psums[$i - 1];
            }
        }
        $psum_by[$ticker]   = $psum;
        $psumsq_by[$ticker] = $psums;

        $dprefix = array_fill(0, $n + 1, 0.0);
        if ($dividends_raw !== null) {
            $dlen = count($dividends_raw);
            for ($i = 0; $i < $n && $i < $dlen; $i++) {
                $row = $dividends_raw[$i];
                $v = (is_array($row) && isset($row[$ticker]) && is_numeric($row[$ticker])) ? (float) $row[$ticker] : 0.0;
                $dprefix[$i + 1] = $dprefix[$i] + $v;
            }
            for ($i = $dlen; $i < $n; $i++) {
                $dprefix[$i + 1] = $dprefix[$i];
            }
        }
        $dprefix_by[$ticker] = $dprefix;
    }

    $last_row = $prices_raw[$n - 1];
    $active = 0;
    foreach ($tickers as $t) {
        if (momentum_month_bt_positive(isset($last_row[$t]) ? $last_row[$t] : null) !== null) $active++;
    }

    return array(
        'n' => $n, 'm' => $m, 'tickers' => $tickers, 'hasDivs' => $has_divs, 'dates' => $dates,
        'pricesBy' => $prices_by, 'runBy' => $run_by, 'pSumBy' => $psum_by, 'pSumSqBy' => $psumsq_by,
        'dPrefixBy' => $dprefix_by, 'activeTickers' => $active,
    );
}

function momentum_month_bt_calc_vol($idx, $ticker, $start, $end) {
    $count = $end - $start;
    if ($count < 2) return 0.0;
    $sum_r  = $idx['pSumBy'][$ticker][$end]   - $idx['pSumBy'][$ticker][$start];
    $sum_r2 = $idx['pSumSqBy'][$ticker][$end] - $idx['pSumSqBy'][$ticker][$start];
    $mean   = $sum_r / $count;
    return sqrt(max(0.0, $sum_r2 / $count - $mean * $mean)) * 100;
}

function momentum_month_bt_div_sum($idx, $ticker, $from, $to) {
    $f = max(0, $from);
    $t = min($to, $idx['n'] - 1);
    if ($f > $t) return 0.0;
    return $idx['dPrefixBy'][$ticker][$t + 1] - $idx['dPrefixBy'][$ticker][$f];
}

function momentum_month_bt_build_matrix($idx, $s) {
    $n = $idx['n'];
    $lb = $s['lookbackPeriod'];
    $skip = $s['skipWeeks'];
    $start_min = $lb + $skip;
    $matrix = array_fill(0, $n, null);

    for ($i = $start_min; $i < $n; $i++) {
        $scores = array();
        foreach ($idx['tickers'] as $ti => $ticker) {
            $prices = $idx['pricesBy'][$ticker];
            $cur_p = $prices[$i];
            if ($cur_p === null) continue;

            $past_idx = $i - $lb - $skip;
            if ($past_idx < 0) continue;
            $past_p = $prices[$past_idx];
            if ($past_p === null) continue;

            $vol_start   = max(0, $past_idx);
            $window_size = $i - $vol_start + 1;
            if ($idx['runBy'][$ticker][$i] < $window_size) continue;

            $vol = momentum_month_bt_calc_vol($idx, $ticker, $vol_start, $i);
            if ($s['useVolFilter'] && $vol > $s['maxVol']) continue;

            $price_return = ($cur_p - $past_p) / $past_p;
            $total_return = $price_return;
            if ($s['useDividends'] && $idx['hasDivs']) {
                $div_start = $past_idx + 1;
                $div_end   = $skip > 0 ? $i - $skip : $i;
                $total_return = $price_return + momentum_month_bt_div_sum($idx, $ticker, $div_start, $div_end) / $past_p;
            }

            $momentum = $total_return;
            if ($s['useRiskAdj'] && $vol > 0) {
                $momentum = ($total_return * 100) / $vol;
            }

            $scores[] = array('ticker' => $ticker, 'momentum' => $momentum, 'price' => $cur_p,
                              'vol' => $vol, 'rawRet' => $total_return, 'ord' => $ti);
        }
        // Stable descending sort, like Array.prototype.sort in JS.
        usort($scores, function ($a, $b) {
            if ($a['momentum'] == $b['momentum']) return $a['ord'] - $b['ord'];
            return $a['momentum'] < $b['momentum'] ? 1 : -1;
        });
        $matrix[$i] = $scores;
    }
    return $matrix;
}

function momentum_month_bt_filter_return($scores, $min_ret, $max_ret) {
    return array_values(array_filter($scores, function ($sc) use ($min_ret, $max_ret) {
        $rp = $sc['rawRet'] * 100;
        return $rp >= $min_ret && $rp <= $max_ret;
    }));
}

function momentum_month_bt_build_portfolio($idx, $matrix, $s) {
    $n        = $idx['n'];
    $dates    = $idx['dates'];
    $hold     = $s['holdingPeriod'];
    $top_n    = $s['topN'];
    $use_retf = $s['useReturnFilter'];
    $use_div  = $s['useDividends'] && $idx['hasDivs'];
    $start    = $s['lookbackPeriod'] + $s['skipWeeks'];
    $fx       = 'momentum_month_bt_fixed';

    if ($start >= $n - $hold) {
        return array('error' => 'Недостаточно данных для расчёта. Попробуйте уменьшить период расчёта momentum (в месяцах).');
    }

    $pvs = array();
    $trades = array();
    $cash = 100000.0;

    for ($i = $start; $i < $n - $hold; $i += $hold) {
        $all = $matrix[$i];
        if (empty($all)) continue;
        if ($use_retf) $all = momentum_month_bt_filter_return($all, $s['minReturn'], $s['maxReturn']);

        $selected = array_slice($all, 0, $top_n);
        $cnt = count($selected);
        if ($cnt === 0) continue;

        $period_return = 0.0;
        $details = array();
        foreach ($selected as $stock) {
            $buy  = $stock['price'];
            $sell = $idx['pricesBy'][$stock['ticker']][$i + $hold];
            if ($sell === null) continue;

            $pr_ret = ($sell - $buy) / $buy;
            $st_ret = $use_div
                ? $pr_ret + momentum_month_bt_div_sum($idx, $stock['ticker'], $i + 1, $i + $hold) / $buy
                : $pr_ret;

            $period_return += $st_ret / $cnt;
            $details[] = array(
                'ticker'    => $stock['ticker'],
                'momentum'  => $stock['momentum'],
                'buyPrice'  => $fx($buy, 2),
                'sellPrice' => $fx($sell, 2),
                'return'    => $fx($st_ret * 100, 2),
                'weight'    => $fx(100 / $cnt, 1),
            );
        }

        $cash *= (1 + $period_return);
        $pvs[] = array('date' => momentum_month_bt_format_date($dates[$i]), 'value' => $cash, 'return' => $period_return * 100);
        $trades[] = array(
            'date'        => momentum_month_bt_format_date($dates[$i]),
            'sellDate'    => momentum_month_bt_format_date($dates[$i + $hold]),
            'totalReturn' => $fx($period_return * 100, 2),
            'stockCount'  => $cnt,
            'stocks'      => $details,
        );
    }

    if (empty($pvs)) {
        return array('error' => 'Недостаточно данных для расчёта');
    }

    $last = $n - 1;
    $recs = null;
    if ($last >= $start && !empty($matrix[$last])) {
        $rec_scores = $matrix[$last];
        if ($use_retf) $rec_scores = momentum_month_bt_filter_return($rec_scores, $s['minReturn'], $s['maxReturn']);
        $sel = array_slice($rec_scores, 0, $top_n);
        $stocks = array();
        foreach ($sel as $ri => $sc) {
            $stocks[] = array(
                'ticker'     => $sc['ticker'],
                'price'      => $fx($sc['price'], 2),
                'momentum'   => $fx($sc['momentum'] * 100, 2),
                'rawReturn'  => $fx($sc['rawRet'] * 100, 2),
                'volatility' => $fx($sc['vol'], 2),
                'weight'     => $fx(100 / $top_n, 1),
                'rank'       => $ri + 1,
            );
        }
        $recs = array(
            'date'          => momentum_month_bt_format_date($dates[$last]),
            'portfolioSize' => count($sel),
            'stocks'        => $stocks,
        );
    }

    $total_return  = (($cash - 100000) / 100000) * 100;
    $first_ts      = strtotime($pvs[0]['date'] . ' 00:00:00 UTC');
    $last_ts       = strtotime($pvs[count($pvs) - 1]['date'] . ' 00:00:00 UTC');
    $total_years   = (($last_ts - $first_ts) * 1000) / (1000 * 60 * 60 * 24 * 365.25);
    $annual_return = $total_years > 0 ? (pow($cash / 100000, 1 / $total_years) - 1) * 100 : 0.0;

    $periods = count($pvs);
    $per_year = 12 / $hold;
    $sum = 0.0;
    foreach ($pvs as $v) $sum += $v['return'];
    $avg = $sum / $periods;
    $sq = 0.0;
    foreach ($pvs as $v) $sq += ($v['return'] - $avg) * ($v['return'] - $avg);
    $volatility = sqrt($sq / $periods);

    $annual_avg = $avg * $per_year;
    $annual_vol = $volatility * sqrt($per_year);
    $sharpe = $annual_vol > 0 ? $annual_avg / $annual_vol : 0.0;

    $dsq = 0.0;
    foreach ($pvs as $v) {
        if ($v['return'] < $avg) $dsq += ($v['return'] - $avg) * ($v['return'] - $avg);
    }
    $down_vol = sqrt($dsq / $periods);
    $annual_dvol = $down_vol * sqrt($per_year);
    $sortino = $annual_dvol > 0 ? $annual_avg / $annual_dvol : $sharpe;

    $peak = $pvs[0]['value'];
    $max_dd = 0.0;
    foreach ($pvs as $v) {
        if ($v['value'] > $peak) $peak = $v['value'];
        $dd = (($v['value'] - $peak) / $peak) * 100;
        if ($dd < $max_dd) $max_dd = $dd;
    }

    return array(
        'portfolioValues'        => $pvs,
        'detailedTrades'         => $trades,
        'currentRecommendations' => $recs,
        'metrics' => array(
            'totalReturn'  => $fx($total_return, 2),
            'annualReturn' => $fx($annual_return, 2),
            'avgReturn'    => $fx($avg, 2),
            'volatility'   => $fx($volatility, 2),
            'sharpeRatio'  => $fx($sharpe, 2),
            'sortinoRatio' => $fx($sortino, 2),
            'maxDrawdown'  => $fx($max_dd, 2),
            'trades'       => count($trades),
            'years'        => $fx($total_years, 1),
        ),
        'tipMetrics' => array('sharpeRatio' => $sharpe, 'sortinoRatio' => $sortino,
                              'maxDrawdown' => $max_dd, 'annualReturn' => $annual_return),
    );
}
