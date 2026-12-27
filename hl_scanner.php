<?php
/**
 * Hyperliquid Quick Scalp Scanner v14 ($500 Target on $50,000 Notional)
 * - Early pullback/reclaim entries near 15m EMA20 (no late breakout chasing)
 * - Sweet-spot RVOL (1.30x to 2.20x): skips flat chop & late spike candles
 * - 1-Alert-Per-Scan cap: sends ONLY the single strongest RVOL setup per run
 * - Intraday Extension Guard: blocks LONG if already up >= +4.0% in 24h
 * - Exact Scalp Math: TP +1.05% (~+$500 net) | Tight SL -0.70% (~-$350)
 * - Keeps 34-coin safe 10x/5x watchlist & risk_state.json delisting guard
 */

$BOT_TOKEN = getenv('BOT_TOKEN') ?: '';
$CHAT_ID   = getenv('CHAT_ID') ?: '';
$OI_FILE   = __DIR__ . '/oi_state.json';
$RISK_FILE = __DIR__ . '/risk_state.json';

$WATCHLIST = [
    'BTC', 'ETH', 'ZEC', 'SOL', 'HYPE', 'XRP', 'PUMP', 'NEAR', 'ENA',
    'DOGE', 'AAVE', 'kPEPE', 'WLD', 'ADA', 'BNB', 'UNI', 'LINK',
    'ONDO', 'SUI', 'LTC', 'AVAX', 'JUP', 'ARB', 'CRV', 'XMR', 'LIT',
    'STRK', 'TAO', 'MON', 'INJ', 'TRUMP', 'ZRO', 'TRX', 'PAXG'
];

$TARGET_NOTIONAL_USD = 50000;
$LEVERAGE            = 10;
$MIN_24H_VOL_USD     = 800_000;
$MIN_OI_USD          = 5_000_000;
$MAX_SPREAD_PCT      = 0.08;

// Anti-chase & anti-chop scalp parameters
$MAX_24H_PUMP_LONG   = 4.0;   // Skip longs already up >= +4% today
$MAX_EMA_DIST_PCT    = 0.35;  // Must be within 0.35% of 15m EMA20 (pullback entry)
$MIN_RVOL            = 1.30;  // Skip dead chop (e.g., LINK 1.02x)
$MAX_RVOL            = 2.20;  // Skip exhausted spike candles (>2.2x)
$TP_PCT              = 1.05;  // ~$500 net profit on $50K notional
$SL_PCT              = 0.70;  // ~$350 max loss on $50K notional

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

function fmtPrice(float $p): string {
    if ($p >= 1) return number_format($p, 4, '.', '');
    if ($p >= 0.01) return number_format($p, 5, '.', '');
    return number_format($p, 7, '.', '');
}

function getBtcBias(int $nowMs): string {
    $c = hlPost(['type' => 'candleSnapshot', 'req' => ['coin' => 'BTC', 'interval' => '15m', 'startTime' => $nowMs - 2 * 86400 * 1000, 'endTime' => $nowMs]]);
    if (!$c || count($c) < 55) return 'MIXED';
    $closed = array_slice($c, 0, -1);
    $closes = array_map(fn($x) => (float)$x['c'], $closed);
    $e20 = lastVal(calcEMA($closes, 20));
    $e50 = lastVal(calcEMA($closes, 50));
    $last = lastVal($closes);
    if ($e50 > 0 && (abs($e20 - $e50) / $e50) * 100 < 0.08) return 'MIXED';
    return ($last > $e20 && $e20 > $e50) ? 'BULLISH' : (($last < $e20 && $e20 < $e50) ? 'BEARISH' : 'MIXED');
}

// ====== RUN ======
$nowMs    = (int)(microtime(true) * 1000);
$btcBias  = getBtcBias($nowMs);
$prevRisk = file_exists($RISK_FILE) ? (json_decode(file_get_contents($RISK_FILE), true) ?: []) : [];
$newRisk  = [];

$metaAndCtx = hlPost(['type' => 'metaAndAssetCtxs']);
if (!$metaAndCtx || !isset($metaAndCtx[0]['universe'], $metaAndCtx[1])) exit(1);

$ctxMap = [];
foreach ($metaAndCtx[0]['universe'] as $idx => $u) {
    $ctxMap[$u['name']] = $metaAndCtx[1][$idx] ?? [];
    $name = $u['name'] ?? '';
    if (!in_array($name, $WATCHLIST, true)) continue;
    $isDelisted  = !empty($u['isDelisted']);
    $maxLeverage = (int)($u['maxLeverage'] ?? 0);
    $newRisk[$name] = ['maxLeverage' => $maxLeverage, 'isDelisted' => $isDelisted];
    if ($isDelisted && empty($prevRisk[$name]['isDelisted'])) {
        sendTelegram($BOT_TOKEN, $CHAT_ID, "🚨 <b>DELISTED: {$name}-USDC</b>");
    }
    if (isset($prevRisk[$name]['maxLeverage']) && $maxLeverage < (int)$prevRisk[$name]['maxLeverage']) {
        sendTelegram($BOT_TOKEN, $CHAT_ID, "⚠️ <b>LEVERAGE CUT: {$name}-USDC</b> ({$prevRisk[$name]['maxLeverage']}x → {$maxLeverage}x)");
    }
}
file_put_contents($RISK_FILE, json_encode($newRisk, JSON_PRETTY_PRINT));

$bestSetup = null;
foreach ($WATCHLIST as $coin) {
    if (!isset($ctxMap[$coin]) || !empty($newRisk[$coin]['isDelisted'])) continue;
    $ctx    = $ctxMap[$coin];
    $markPx = (float)($ctx['markPx'] ?? 0);
    $prevPx = (float)($ctx['prevDayPx'] ?? $markPx);
    $oiUsd  = (float)($ctx['openInterest'] ?? 0) * $markPx;
    $dayVol = (float)($ctx['dayNtlVlm'] ?? 0);
    $chg24h = $prevPx > 0 ? (($markPx - $prevPx) / $prevPx) * 100 : 0.0;

    if ((($coin !== 'PAXG') && $dayVol < $MIN_24H_VOL_USD) || $oiUsd < $MIN_OI_USD) continue;

    // Fetch 15m (trend/EMA pullback) + 5m (early trigger)
    $c15  = hlPost(['type' => 'candleSnapshot', 'req' => ['coin' => $coin, 'interval' => '15m', 'startTime' => $nowMs - 2 * 86400 * 1000, 'endTime' => $nowMs]]);
    $c5   = hlPost(['type' => 'candleSnapshot', 'req' => ['coin' => $coin, 'interval' => '5m',  'startTime' => $nowMs - 8 * 3600 * 1000,  'endTime' => $nowMs]]);
    $book = hlPost(['type' => 'l2Book', 'coin' => $coin]);
    if (!$c15 || count($c15) < 55 || !$c5 || count($c5) < 20 || !$book) continue;

    $closed15 = array_slice($c15, 0, -1);
    $closes15 = array_map(fn($x) => (float)$x['c'], $closed15);
    $vols15   = array_map(fn($x) => (float)($x['v'] ?? 0), $closed15);
    $ema20_15 = lastVal(calcEMA($closes15, 20));
    $ema50_15 = lastVal(calcEMA($closes15, 50));
    $rsi15    = calcRSI($closes15, 14);
    $last15   = lastVal($closes15);

    $prev20V = array_slice($vols15, -21, 20);
    $avgVol  = count($prev20V) ? array_sum($prev20V) / count($prev20V) : 0.0;
    $rvol    = $avgVol > 0 ? ($vols15[count($vols15) - 1] / $avgVol) : 1.0;

    // 5m early reclaim check (last closed 5m candle)
    $closed5   = array_slice($c5, 0, -1);
    $last5     = $closed5[count($closed5) - 1];
    $green5m   = (float)$last5['c'] > (float)$last5['o'];
    $red5m     = (float)$last5['c'] < (float)$last5['o'];
    $emaDist   = $ema20_15 > 0 ? (($last15 - $ema20_15) / $ema20_15) * 100 : 99.0;

    $bestBid   = (float)($book['levels'][0][0]['px'] ?? $markPx);
    $bestAsk   = (float)($book['levels'][1][0]['px'] ?? $markPx);
    $spreadPct = $bestBid > 0 ? (($bestAsk - $bestBid) / $bestBid) * 100 : 0.0;
    if ($spreadPct > $MAX_SPREAD_PCT) continue;

    // Pullback LONG
    $isPullbackLong = (
        ($coin === 'PAXG' || $btcBias === 'BULLISH')
        && $ema20_15 > $ema50_15
        && $emaDist >= -0.25 && $emaDist <= $MAX_EMA_DIST_PCT
        && $chg24h < $MAX_24H_PUMP_LONG
        && $rsi15 >= 42 && $rsi15 <= 58
        && $rvol >= $MIN_RVOL && $rvol <= $MAX_RVOL
        && $green5m
    );

    // Pullback SHORT
    $isPullbackShort = (
        ($coin === 'PAXG' || $btcBias === 'BEARISH')
        && $ema20_15 < $ema50_15
        && $emaDist <= 0.25 && $emaDist >= -$MAX_EMA_DIST_PCT
        && $chg24h > -$MAX_24H_PUMP_LONG
        && $rsi15 >= 42 && $rsi15 <= 58
        && $rvol >= $MIN_RVOL && $rvol <= $MAX_RVOL
        && $red5m
    );

    if (!$isPullbackLong && !$isPullbackShort) {
        usleep(150000);
        continue;
    }

    $side  = $isPullbackLong ? 'LONG' : 'SHORT';
    $emoji = $isPullbackLong ? '🟢' : '🔴';
    $entry = $isPullbackLong ? $bestBid : $bestAsk;
    $qty   = ($entry >= 1000) ? round($TARGET_NOTIONAL_USD / $entry, 4) : (($entry >= 10) ? round($TARGET_NOTIONAL_USD / $entry, 2) : floor($TARGET_NOTIONAL_USD / $entry));
    $tp    = $isPullbackLong ? $entry * (1 + $TP_PCT / 100) : $entry * (1 - $TP_PCT / 100);
    $sl    = $isPullbackLong ? $entry * (1 - $SL_PCT / 100) : $entry * (1 + $SL_PCT / 100);

    $msg  = "{$emoji} <b>{$coin}-USDC — BEST SCALP {$side}</b>\n";
    $msg .= "BTC 15m: <b>{$btcBias}</b> | 24h Move: <b>" . sprintf('%+.2f%%', $chg24h) . "</b>\n\n";
    $msg .= "• Entry (ALO): <code>$" . fmtPrice($entry) . "</code> | Qty: <b>{$qty}</b>\n";
    $msg .= "• <b>TP (+{$TP_PCT}% ≈ +\$500):</b> <code>$" . fmtPrice($tp) . "</code>\n";
    $msg .= "• <b>SL (-{$SL_PCT}% ≈ -\$350):</b> <code>$" . fmtPrice($sl) . "</code>\n\n";
    $msg .= "• Dist from 15m EMA20: <b>" . sprintf('%+.2f%%', $emaDist) . "</b>\n";
    $msg .= "• RSI 15m: <b>" . sprintf('%.1f', $rsi15) . "</b> | RVOL: <b>" . sprintf('%.2fx', $rvol) . "</b>\n";
    $msg .= "• 5m Trigger: <b>" . ($isPullbackLong ? 'Green Reclaim' : 'Red Reject') . "</b>";

    // Keep only the single highest-RVOL setup across the entire scan
    if (!$bestSetup || $rvol > $bestSetup['rvol']) {
        $bestSetup = ['coin' => $coin, 'rvol' => $rvol, 'msg' => $msg];
    }
    usleep(150000);
}

if ($bestSetup) {
    sendTelegram($BOT_TOKEN, $CHAT_ID, $bestSetup['msg']);
} else {
    sendTelegram($BOT_TOKEN, $CHAT_ID, "ℹ️ <b>Scalp Scan (v14)</b>\nBTC 15m: <b>{$btcBias}</b>\nNo clean high-RVOL pullback entries right now.");
}
