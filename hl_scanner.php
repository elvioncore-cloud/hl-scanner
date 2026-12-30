<?php
/**
 * Hyperliquid Two-Way Early Momentum Scanner v22
 * - Auto-discovers extra safe perps (>= 10x maxLeverage, not delisted, >= $1M vol, >= $3.5M OI)
 * - Excludes delisted / deposit-halted / 5x-trimmed risk coins (PNUT, APEX, FARTCOIN, XPL, MON)
 * - Gentle rate-limit throttling (usleep 180ms) for safe multi-coin scanning
 * - Includes 4-month Macro Event Pre-Alerts (Dec 2026 – Apr 2027, fires 45–75 min before)
 * - 7-Day Relative Strength filter + Early-Move Anti-Climax Gate + Fresh OI check
 * - Dynamic Technical SL (15m Swing Low/High ± 1.2x ATR) + Fixed $450 Risk (1% of $45K, 10x Isolated)
 * - BTC 1W/1D close filter + ±0.75% 24h red/green block + 120-min cooldown + risk_state.json
 */

$BOT_TOKEN        = getenv('BOT_TOKEN') ?: '';
$CHAT_ID          = getenv('CHAT_ID') ?: '';
$OI_FILE          = __DIR__ . '/oi_state.json';
$RISK_FILE        = __DIR__ . '/risk_state.json';
$COOLDOWN_FILE    = __DIR__ . '/cooldown_state.json';
$EVENT_STATE_FILE = __DIR__ . '/event_alerts_sent.json';

// Core trusted watchlist (always checked first)
$CORE_WATCHLIST = [
    'BTC', 'ETH', 'ZEC', 'SOL', 'HYPE', 'XRP', 'PUMP', 'NEAR', 'ENA',
    'DOGE', 'AAVE', 'kPEPE', 'WLD', 'ADA', 'BNB', 'UNI', 'LINK',
    'ONDO', 'SUI', 'LTC', 'AVAX', 'JUP', 'ARB', 'CRV', 'XMR', 'LIT',
    'STRK', 'TAO', 'INJ', 'TRUMP', 'ZRO', 'TRX', 'PAXG'
];

// Exclude delisted / 5x-cut / deposit-halted tokens
$EXCLUDED_COINS = ['PNUT', 'APEX', 'FARTCOIN', 'XPL', 'MON'];

// Auto-add any other safe liquid HL perp (>= 10x leverage, high volume & OI)
$AUTO_DISCOVER_SAFE = true;
$MAX_TOTAL_SCAN     = 50; // Safety cap so GitHub Actions finishes quickly

// Account & Risk Parameters
$ACCOUNT_EQUITY_USD  = 45000;
$RISK_PER_TRADE_USD  = 450;    // 1% max risk per trade
$MAX_NOTIONAL_USD    = 50000;  // Hard notional cap
$LEVERAGE            = 10;     // Isolated 10x (~$5,000 max margin)
$MIN_ASSET_MAX_LEV   = 10;     // Only trade coins with >= 10x allowed leverage (avoids risky 3x/5x trims)
$RR_TARGET           = 1.5;    // 1.5R TP (~+$675 on $450 risk)
$MIN_SL_PCT          = 0.50;
$MAX_SL_PCT          = 2.00;
$SWING_LOOKBACK      = 12;     // Last 12 closed 15m candles (3 hours)
$ATR_BUFFER_MULT     = 1.2;    // Noise cushion beyond swing low/high
$COOLDOWN_MINUTES    = 120;    // Prevent double correlated entries

$MIN_24H_VOL_USD     = 1_000_000; // $1M min 24h volume for liquidity safety
$MIN_OI_USD          = 3_500_000; // $3.5M OI floor so ARB-USDC is scanned
$MAX_SPREAD_PCT      = 0.08;

// Early-Move & Strict Odds Parameters
$MAX_24H_MOVE_PCT    = 6.5;
$BTC_RED_BLOCK_PCT   = -0.75;
$BTC_GREEN_BLOCK_PCT = 0.75;
$MIN_5M_CANDLE_PCT   = 0.25;
$MAX_5M_CANDLE_PCT   = 0.90;
$MIN_5M_RVOL         = 1.50;
$MAX_5M_RVOL         = 3.20;
$MAX_DIST_EMA20_PCT  = 0.85;
$MIN_BOOK_RATIO      = 0.54;
$MIN_OI_DELTA_PCT    = 0.15;
$MAX_FUNDING_LONG    = 0.005;
$MIN_FUNDING_SHORT   = -0.005;

// ====== SCHEDULED HIGH-IMPACT EVENT ALERTS (DEC 2026 - APR 2027, UTC) ======
$MACRO_EVENTS = [
    ['title' => 'US FOMC Meeting Minutes (Dec)',      'utc' => '2026-12-30 19:00:00'],
    ['title' => 'HBAR Major Token Unlock',            'utc' => '2026-12-31 00:00:00'],
    ['title' => 'US Initial Jobless Claims',          'utc' => '2026-12-31 13:30:00'],
    ['title' => 'US CPI Inflation (Dec 2026)',        'utc' => '2027-01-13 13:30:00'],
    ['title' => 'FOMC Rate Decision & Presser',       'utc' => '2027-01-27 19:00:00'],
    ['title' => 'US Jobs Report (NFP - Jan 2027)',    'utc' => '2027-02-05 13:30:00'],
    ['title' => 'US CPI Inflation (Jan 2027)',        'utc' => '2027-02-11 13:30:00'],
    ['title' => 'US CPI Inflation (Feb 2027)',        'utc' => '2027-03-10 13:30:00'],
    ['title' => 'FOMC Rate Decision & Presser',       'utc' => '2027-03-17 18:00:00'],
    ['title' => 'US CPI Inflation (Mar 2027)',        'utc' => '2027-04-13 12:30:00'],
    ['title' => 'FOMC Rate Decision & Presser',       'utc' => '2027-04-28 18:00:00'],
];

function hlPost(array $payload): ?array {
    $ch = curl_init('https://api.hyperliquid.xyz/info');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
        CURLOPT_POSTFIELDS     => json_encode($payload),
        CURLOPT_TIMEOUT        => 15,
    ]);
    $res = curl_exec($ch);
    curl_close($ch);
    if (!$res) return null;
    $json = json_decode($res, true);
    return is_array($json) ? $json : null;
}

function sendTelegram(string $token, string $chatId, string $html): void {
    if (!$token || !$chatId) return;
    $ch = curl_init("https://api.telegram.org/bot{$token}/sendMessage");
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => [
            'chat_id'                  => $chatId,
            'text'                     => $html,
            'parse_mode'               => 'HTML',
            'disable_web_page_preview' => true,
        ],
        CURLOPT_TIMEOUT => 15,
    ]);
    curl_exec($ch);
    curl_close($ch);
}

function calcEMA(array $values, int $period): array {
    $ema = []; $k = 2 / ($period + 1); $sum = 0;
    foreach ($values as $i => $v) {
        if ($i < $period) {
            $sum += $v;
            $ema[$i] = ($i === $period - 1) ? $sum / $period : $v;
        } else {
            $ema[$i] = ($v - $ema[$i - 1]) * $k + $ema[$i - 1];
        }
    }
    return $ema;
}

function lastVal(array $arr): float {
    return (float)($arr[count($arr) - 1] ?? 0.0);
}

function calcRSI(array $closes, int $period = 14): float {
    $count = count($closes);
    if ($count <= $period) return 50.0;
    $gains = 0.0; $losses = 0.0;
    for ($i = 1; $i <= $period; $i++) {
        $d = $closes[$i] - $closes[$i - 1];
        if ($d >= 0) $gains += $d; else $losses += abs($d);
    }
    $ag = $gains / $period; $al = $losses / $period;
    for ($i = $period + 1; $i < $count; $i++) {
        $d  = $closes[$i] - $closes[$i - 1];
        $ag = (($ag * ($period - 1)) + ($d >= 0 ? $d : 0.0)) / $period;
        $al = (($al * ($period - 1)) + ($d < 0 ? abs($d) : 0.0)) / $period;
    }
    return $al == 0.0 ? 100.0 : 100.0 - (100.0 / (1.0 + ($ag / $al)));
}

function calcATR(array $candles, int $period = 14): float {
    $trs = [];
    for ($i = 1; $i < count($candles); $i++) {
        $h = (float)$candles[$i]['h'];
        $l = (float)$candles[$i]['l'];
        $prevC = (float)$candles[$i - 1]['c'];
        $trs[] = max($h - $l, abs($h - $prevC), abs($l - $prevC));
    }
    $slice = array_slice($trs, -$period);
    return count($slice) ? array_sum($slice) / count($slice) : 0.0;
}

function fmtPrice(float $p): string {
    if ($p >= 1) return number_format($p, 4, '.', '');
    if ($p >= 0.01) return number_format($p, 5, '.', '');
    return number_format($p, 7, '.', '');
}

function getBtcRegime(int $nowMs): string {
    $c = hlPost(['type' => 'candleSnapshot', 'req' => ['coin' => 'BTC', 'interval' => '15m', 'startTime' => $nowMs - 2 * 86400 * 1000, 'endTime' => $nowMs]]);
    if (!$c || count($c) < 55) return 'NEUTRAL';
    $closed = array_slice($c, 0, -1);
    $closes = array_map(fn($x) => (float)$x['c'], $closed);
    $e20    = lastVal(calcEMA($closes, 20));
    $last   = lastVal($closes);
    if ($e20 <= 0) return 'NEUTRAL';
    $diffPct = (($last - $e20) / $e20) * 100;
    if ($diffPct >= 0.05) return 'BULLISH';
    if ($diffPct <= -0.05) return 'BEARISH';
    return 'NEUTRAL';
}

function getBtcCloseBias(string $interval, int $lookbackDays, int $nowMs): string {
    $c = hlPost([
        'type' => 'candleSnapshot',
        'req'  => ['coin' => 'BTC', 'interval' => $interval, 'startTime' => $nowMs - $lookbackDays * 86400 * 1000, 'endTime' => $nowMs]
    ]);
    if (!$c || count($c) < 3) return 'NEUTRAL';
    $closed = array_slice($c, 0, -1);
    $last   = $closed[count($closed) - 1];
    $closes = array_map(fn($x) => (float)$x['c'], $closed);
    $close  = (float)$last['c'];
    $open   = (float)$last['o'];
    $ema20  = lastVal(calcEMA($closes, min(20, count($closes))));
    if ($close > $open && $close >= $ema20) return 'BULLISH';
    if ($close < $open && $close <= $ema20) return 'BEARISH';
    return 'MIXED';
}

function calc7dChangePct(string $coin, int $nowMs): ?float {
    $c = hlPost([
        'type' => 'candleSnapshot',
        'req'  => ['coin' => $coin, 'interval' => '1d', 'startTime' => $nowMs - 10 * 86400 * 1000, 'endTime' => $nowMs]
    ]);
    if (!$c || count($c) < 8) return null;
    $closed = array_slice($c, 0, -1);
    if (count($closed) < 7) return null;
    $oldClose = (float)$closed[count($closed) - 7]['c'];
    $newClose = (float)$closed[count($closed) - 1]['c'];
    return $oldClose > 0 ? (($newClose - $oldClose) / $oldClose) * 100 : null;
}

// ====== 1. CHECK SCHEDULED MACRO EVENTS (45–75 MIN BEFORE) ======
$sentEvents = file_exists($EVENT_STATE_FILE) ? (json_decode(file_get_contents($EVENT_STATE_FILE), true) ?: []) : [];
$nowSec     = time();
foreach ($MACRO_EVENTS as $ev) {
    $evKey = md5($ev['title'] . $ev['utc']);
    if (!empty($sentEvents[$evKey])) continue;
    $evTs     = strtotime($ev['utc'] . ' UTC');
    $minsAway = ($evTs - $nowSec) / 60;
    if ($minsAway >= 45 && $minsAway <= 75) {
        $istTime   = gmdate('d M, h:i A', $evTs + 19800) . ' IST';
        $alertHtml = "⏰ <b>EVENT IN ~" . round($minsAway) . " MIN: {$ev['title']}</b>\n"
                   . "Time: <b>{$istTime}</b>\n"
                   . "⚠️ <i>Consider staying flat or tightening SL on 10x Isolated scalps during news volatility.</i>";
        sendTelegram($BOT_TOKEN, $CHAT_ID, $alertHtml);
        $sentEvents[$evKey] = $nowSec;
        file_put_contents($EVENT_STATE_FILE, json_encode($sentEvents, JSON_PRETTY_PRINT));
    }
}

// ====== 2. FETCH UNIVERSE & BUILD SAFE WATCHLIST ======
$nowMs       = (int)(microtime(true) * 1000);
$btcRegime   = getBtcRegime($nowMs);
$btcDaily    = getBtcCloseBias('1d', 45, $nowMs);
$btcWeekly   = getBtcCloseBias('1w', 180, $nowMs);

$prevOiState = file_exists($OI_FILE) ? (json_decode(file_get_contents($OI_FILE), true) ?: []) : [];
$newOiState  = [];
$prevRisk    = file_exists($RISK_FILE) ? (json_decode(file_get_contents($RISK_FILE), true) ?: []) : [];
$newRisk     = [];
$cooldown    = file_exists($COOLDOWN_FILE) ? (json_decode(file_get_contents($COOLDOWN_FILE), true) ?: []) : [];
$lastAlertTs = (int)($cooldown['last_alert_ts'] ?? 0);
$inCooldown  = ($lastAlertTs > 0 && ($nowSec - $lastAlertTs) < ($COOLDOWN_MINUTES * 60));

$metaAndCtx = hlPost(['type' => 'metaAndAssetCtxs']);
if (!$metaAndCtx || !isset($metaAndCtx[0]['universe'], $metaAndCtx[1])) exit(1);

$ctxMap       = [];
$extraSafe    = [];
$finalWatch   = $CORE_WATCHLIST;

foreach ($metaAndCtx[0]['universe'] as $idx => $u) {
    $name = $u['name'] ?? '';
    $ctx  = $metaAndCtx[1][$idx] ?? [];
    $ctxMap[$name] = $ctx;

    $isDelisted  = !empty($u['isDelisted']);
    $maxLeverage = (int)($u['maxLeverage'] ?? 0);
    $markPx      = (float)($ctx['markPx'] ?? 0);
    $oiUsd       = (float)($ctx['openInterest'] ?? 0) * $markPx;
    $dayVol      = (float)($ctx['dayNtlVlm'] ?? 0);

    // Track risk changes for core + active coins
    if (in_array($name, $CORE_WATCHLIST, true)) {
        $newRisk[$name] = ['maxLeverage' => $maxLeverage, 'isDelisted' => $isDelisted];
        if ($isDelisted && empty($prevRisk[$name]['isDelisted'])) {
            sendTelegram($BOT_TOKEN, $CHAT_ID, "🚨 <b>DELISTED: {$name}-USDC</b>");
        }
        if (isset($prevRisk[$name]['maxLeverage']) && $maxLeverage < (int)$prevRisk[$name]['maxLeverage']) {
            sendTelegram($BOT_TOKEN, $CHAT_ID, "⚠️ <b>LEVERAGE CUT: {$name}-USDC</b> ({$prevRisk[$name]['maxLeverage']}x → {$maxLeverage}x)");
        }
    }

    // Auto-discover safe extra coins with high liquidity & >= 10x leverage
    if (
        $AUTO_DISCOVER_SAFE
        && !$isDelisted
        && $maxLeverage >= $MIN_ASSET_MAX_LEV
        && !in_array($name, $CORE_WATCHLIST, true)
        && !in_array($name, $EXCLUDED_COINS, true)
        && $dayVol >= $MIN_24H_VOL_USD
        && $oiUsd >= $MIN_OI_USD
    ) {
        $extraSafe[$name] = $dayVol;
    }
}
file_put_contents($RISK_FILE, json_encode($newRisk, JSON_PRETTY_PRINT));

// Sort extra safe coins by highest 24h volume first & cap total scan size
if (!empty($extraSafe)) {
    arsort($extraSafe);
    foreach (array_keys($extraSafe) as $extraCoin) {
        if (count($finalWatch) >= $MAX_TOTAL_SCAN) break;
        $finalWatch[] = $extraCoin;
    }
}

// Live BTC 24h change
$btcMark   = (float)($ctxMap['BTC']['markPx'] ?? 0);
$btcPrev   = (float)($ctxMap['BTC']['prevDayPx'] ?? $btcMark);
$btcChg24h = $btcPrev > 0 ? (($btcMark - $btcPrev) / $btcPrev) * 100 : 0.0;

$blockAltLong  = ($btcWeekly === 'BEARISH' && $btcDaily === 'BEARISH') || ($btcChg24h <= $BTC_RED_BLOCK_PCT);
$blockAltShort = ($btcWeekly === 'BULLISH' && $btcDaily === 'BULLISH') || ($btcChg24h >= $BTC_GREEN_BLOCK_PCT);

if ($inCooldown) {
    $minsLeft = (int)ceil((($COOLDOWN_MINUTES * 60) - ($nowSec - $lastAlertTs)) / 60);
    sendTelegram($BOT_TOKEN, $CHAT_ID, "ℹ️ <b>Strict Scan (v22)</b>\nScanning <b>" . count($finalWatch) . "</b> safe coins\nBTC: <b>{$btcRegime}</b> (" . sprintf('%+.2f%%', $btcChg24h) . " 24h) | 1W: <b>{$btcWeekly}</b> | 1D: <b>{$btcDaily}</b>\nStatus: Cooldown active ({$minsLeft}m left)");
    exit(0);
}

// ====== 3. SCAN ALL SAFE TOKENS SLOWLY ======
$bestSetup = null;
foreach ($finalWatch as $coin) {
    if (!isset($ctxMap[$coin]) || in_array($coin, $EXCLUDED_COINS, true)) continue;
    if (!empty($newRisk[$coin]['isDelisted'])) continue;

    $ctx     = $ctxMap[$coin];
    $markPx  = (float)($ctx['markPx'] ?? 0);
    $prevPx  = (float)($ctx['prevDayPx'] ?? $markPx);
    $oiUsd   = (float)($ctx['openInterest'] ?? 0) * $markPx;
    $dayVol  = (float)($ctx['dayNtlVlm'] ?? 0);
    $funding = (float)($ctx['funding'] ?? 0) * 100;
    $chg24h  = $prevPx > 0 ? (($markPx - $prevPx) / $prevPx) * 100 : 0.0;

    if ((($coin !== 'PAXG') && $dayVol < $MIN_24H_VOL_USD) || $oiUsd < $MIN_OI_USD) continue;
    $newOiState[$coin] = $oiUsd;
    if (abs($chg24h) >= $MAX_24H_MOVE_PCT) continue;

    $c5   = hlPost(['type' => 'candleSnapshot', 'req' => ['coin' => $coin, 'interval' => '5m',  'startTime' => $nowMs - 8 * 3600 * 1000, 'endTime' => $nowMs]]);
    $c15  = hlPost(['type' => 'candleSnapshot', 'req' => ['coin' => $coin, 'interval' => '15m', 'startTime' => $nowMs - 2 * 86400 * 1000, 'endTime' => $nowMs]]);
    $book = hlPost(['type' => 'l2Book', 'coin' => $coin]);
    usleep(180000); // Slow, polite pacing for API stability

    if (!$c5 || count($c5) < 25 || !$c15 || count($c15) < 35 || !$book) continue;

    // 5m closed ignition candle
    $closed5  = array_slice($c5, 0, -1);
    $last5    = $closed5[count($closed5) - 1];
    $o5 = (float)$last5['o']; $c5p = (float)$last5['c'];
    $h5 = (float)$last5['h']; $l5  = (float)$last5['l'];
    $v5 = (float)($last5['v'] ?? 0);
    $pct5m    = $o5 > 0 ? (($c5p - $o5) / $o5) * 100 : 0.0;
    $range5m  = $h5 - $l5;
    $closePos = $range5m > 0 ? (($c5p - $l5) / $range5m) : 0.5;

    $vols5  = array_map(fn($x) => (float)($x['v'] ?? 0), array_slice($closed5, -21, 20));
    $avgV5  = count($vols5) ? array_sum($vols5) / count($vols5) : 0.0;
    $rvol5m = $avgV5 > 0 ? $v5 / $avgV5 : 1.0;

    // 15m trend, RSI, EMA20 distance, ATR & Swing High/Low
    $closed15   = array_slice($c15, 0, -1);
    $closes15   = array_map(fn($x) => (float)$x['c'], $closed15);
    $ema20_15   = lastVal(calcEMA($closes15, 20));
    $rsi15      = calcRSI($closes15, 14);
    $last15     = lastVal($closes15);
    $distEmaPct = $ema20_15 > 0 ? (abs($last15 - $ema20_15) / $ema20_15) * 100 : 99.0;
    $atr15      = calcATR($closed15, 14);
    $atrPct     = $last15 > 0 ? ($atr15 / $last15) * 100 : 0.0;

    $swingSlice = array_slice($closed15, -$SWING_LOOKBACK);
    $swingLow   = min(array_map(fn($x) => (float)$x['l'], $swingSlice));
    $swingHigh  = max(array_map(fn($x) => (float)$x['h'], $swingSlice));

    // Order book depth
    $bids = array_slice($book['levels'][0] ?? [], 0, 10);
    $asks = array_slice($book['levels'][1] ?? [], 0, 10);
    $bidUsd = 0.0; $askUsd = 0.0;
    foreach ($bids as $b) $bidUsd += (float)$b['px'] * (float)$b['sz'];
    foreach ($asks as $a) $askUsd += (float)$a['px'] * (float)$a['sz'];
    $bestBid   = (float)($bids[0]['px'] ?? $markPx);
    $bestAsk   = (float)($asks[0]['px'] ?? $markPx);
    $spreadPct = $bestBid > 0 ? (($bestAsk - $bestBid) / $bestBid) * 100 : 0.0;
    $bidRatio  = ($bidUsd + $askUsd) > 0 ? $bidUsd / ($bidUsd + $askUsd) : 0.5;
    $askRatio  = 1.0 - $bidRatio;
    if ($spreadPct > $MAX_SPREAD_PCT) continue;

    // OI Delta
    $prevOi     = isset($prevOiState[$coin]) ? (float)$prevOiState[$coin] : null;
    $oiDeltaPct = ($prevOi !== null && $prevOi > 0) ? (($oiUsd - $prevOi) / $prevOi) * 100 : 0.0;

    $exemptHtf = ($coin === 'PAXG' || $coin === 'BTC');

    $isBull = (
        ($exemptHtf || ($btcRegime === 'BULLISH' && !$blockAltLong))
        && $chg24h >= 0.0
        && $pct5m >= $MIN_5M_CANDLE_PCT && $pct5m <= $MAX_5M_CANDLE_PCT
        && $closePos >= 0.70
        && $rvol5m >= $MIN_5M_RVOL && $rvol5m <= $MAX_5M_RVOL
        && $distEmaPct <= $MAX_DIST_EMA20_PCT
        && $bidRatio >= $MIN_BOOK_RATIO
        && $last15 >= $ema20_15
        && $rsi15 >= 46 && $rsi15 <= 64
        && $oiDeltaPct >= $MIN_OI_DELTA_PCT
        && $funding <= $MAX_FUNDING_LONG
    );

    $isBear = (
        ($exemptHtf || ($btcRegime === 'BEARISH' && !$blockAltShort))
        && $chg24h <= 0.0
        && $pct5m <= -$MIN_5M_CANDLE_PCT && $pct5m >= -$MAX_5M_CANDLE_PCT
        && $closePos <= 0.30
        && $rvol5m >= $MIN_5M_RVOL && $rvol5m <= $MAX_5M_RVOL
        && $distEmaPct <= $MAX_DIST_EMA20_PCT
        && $askRatio >= $MIN_BOOK_RATIO
        && $last15 <= $ema20_15
        && $rsi15 >= 36 && $rsi15 <= 54
        && $oiDeltaPct >= $MIN_OI_DELTA_PCT
        && $funding >= $MIN_FUNDING_SHORT
    );

    if (!$isBull && !$isBear) continue;

    // 7-Day Relative Strength Check
    $chg7d = calc7dChangePct($coin, $nowMs);
    if ($chg7d === null) continue;
    if ($isBull && $chg7d < 0.0) continue;
    if ($isBear && $chg7d > 0.0) continue;

    // Dynamic Structural SL
    $entry     = $isBull ? $bestBid : $bestAsk;
    $atrBuffer = $atr15 * $ATR_BUFFER_MULT;
    $sl        = $isBull ? ($swingLow - $atrBuffer) : ($swingHigh + $atrBuffer);
    $slPct     = $entry > 0 ? (abs($entry - $sl) / $entry) * 100 : 0.0;
    if ($slPct < $MIN_SL_PCT || $slPct > $MAX_SL_PCT) continue;

    // Risk-based position sizing (fixed $450 risk, capped at $50K notional)
    $notional        = min($MAX_NOTIONAL_USD, $RISK_PER_TRADE_USD / ($slPct / 100));
    $margin          = $notional / $LEVERAGE;
    $actualRiskUsd   = $notional * ($slPct / 100);
    $tpPct           = $slPct * $RR_TARGET;
    $targetProfitUsd = $actualRiskUsd * $RR_TARGET;

    $qty = ($entry >= 1000) ? round($notional / $entry, 4) : (($entry >= 10) ? round($notional / $entry, 2) : floor($notional / $entry));
    $tp  = $isBull ? $entry * (1 + $tpPct / 100) : $entry * (1 - $tpPct / 100);
    $liqDistPct = (100 / $LEVERAGE) - 0.5;
    $liqPx      = $isBull ? $entry * (1 - $liqDistPct / 100) : $entry * (1 + $liqDistPct / 100);

    $side     = $isBull ? 'LONG' : 'SHORT';
    $emoji    = $isBull ? '🚀' : '🔻';
    $bookSide = $isBull ? ('Bids ' . sprintf('%.0f%%', $bidRatio * 100)) : ('Asks ' . sprintf('%.0f%%', $askRatio * 100));
    $score    = ($rvol5m * 20) + (($isBull ? $bidRatio : $askRatio) * 30) + ($oiDeltaPct * 15) + (abs($chg7d) * 2);

    $msg  = "{$emoji} <b>{$coin}-USDC — EARLY HIGH-ODDS {$side} (v22)</b>\n";
    $msg .= "BTC: <b>{$btcRegime}</b> (" . sprintf('%+.2f%%', $btcChg24h) . " 24h) | 1W: <b>{$btcWeekly}</b> | 1D: <b>{$btcDaily}</b>\n";
    $msg .= "Coin: <b>" . sprintf('%+.2f%%', $chg24h) . " (24h)</b> | <b>" . sprintf('%+.2f%%', $chg7d) . " (7d)</b>\n\n";
    $msg .= "• Entry (ALO, Isolated {$LEVERAGE}x): <code>$" . fmtPrice($entry) . "</code>\n";
    $msg .= "• Qty: <b>{$qty}</b> (Notional: \$" . number_format($notional, 0) . " | Margin: ~\$" . number_format($margin, 0) . ")\n";
    $msg .= "• <b>TP (+{$RR_TARGET}R / " . sprintf('%.2f%%', $tpPct) . " ≈ +\$" . number_format($targetProfitUsd, 0) . "):</b> <code>$" . fmtPrice($tp) . "</code>\n";
    $msg .= "• <b>SL (Structure - " . sprintf('%.2f%%', $slPct) . " ≈ -\$" . number_format($actualRiskUsd, 0) . "):</b> <code>$" . fmtPrice($sl) . "</code>\n";
    $msg .= "• Est. Liq. Price (~{$liqDistPct}%): <code>$" . fmtPrice($liqPx) . "</code>\n\n";
    $msg .= "• 5m Push: <b>" . sprintf('%+.2f%%', $pct5m) . "</b> | RVOL: <b>" . sprintf('%.2fx', $rvol5m) . "</b> | EMA20 Dist: <b>" . sprintf('%.2f%%', $distEmaPct) . "</b>\n";
    $msg .= "• Book: <b>{$bookSide}</b> | OI: <b>" . sprintf('%+.2f%%', $oiDeltaPct) . "</b> (Fresh Inflow)\n";
    $msg .= "• Funding: <b>" . sprintf('%+.4f%%/hr', $funding) . "</b> | RSI 15m: <b>" . sprintf('%.1f', $rsi15) . "</b>\n";
    $msg .= "• 15m ATR: <b>" . sprintf('%.2f%%', $atrPct) . "</b> | Swing " . ($isBull ? 'Low' : 'High') . ": <code>$" . fmtPrice($isBull ? $swingLow : $swingHigh) . "</code>";

    if (!$bestSetup || $score > $bestSetup['score']) {
        $bestSetup = ['coin' => $coin, 'score' => $score, 'msg' => $msg];
    }
}

file_put_contents($OI_FILE, json_encode($newOiState, JSON_PRETTY_PRINT));

if ($bestSetup) {
    file_put_contents($COOLDOWN_FILE, json_encode(['last_alert_ts' => $nowSec, 'coin' => $bestSetup['coin']], JSON_PRETTY_PRINT));
    sendTelegram($BOT_TOKEN, $CHAT_ID, $bestSetup['msg']);
} else {
    $status = $blockAltLong ? 'ALT LONGs BLOCKED (BTC Red)' : ($blockAltShort ? 'ALT SHORTs BLOCKED (BTC Green)' : 'Waiting for early 7d-aligned ignition');
    sendTelegram($BOT_TOKEN, $CHAT_ID, "ℹ️ <b>Strict Scan (v22)</b>\nScanning <b>" . count($finalWatch) . "</b> safe coins\nBTC: <b>{$btcRegime}</b> (" . sprintf('%+.2f%%', $btcChg24h) . " 24h) | 1W: <b>{$btcWeekly}</b> | 1D: <b>{$btcDaily}</b>\nStatus: {$status}");
}
