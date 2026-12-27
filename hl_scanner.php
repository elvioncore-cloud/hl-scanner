<?php
/**
 * Hyperliquid Pro Scanner v12
 * - 34-coin safe liquid watchlist (10x & 5x markets)
 * - NEW: 1D Overextension Guard (blocks longs if 7d move >= +12% or 1D RSI >= 68)
 * - NEW: Mandatory OI expansion (>= +0.35%) on main signals (blocks Flat OI fakeouts)
 * - NEW: Separate Volume-Spike Breakout Radar (flags BIGTIME-style moves early)
 * - Delisting & Max-Leverage Cut early-warning alerts (risk_state.json)
 * - $50,000 max position notional at 10x leverage ($5,000 margin used)
 */

$BOT_TOKEN = getenv('BOT_TOKEN') ?: '';
$CHAT_ID   = getenv('CHAT_ID') ?: '';
$MIN_SCORE = 80;
$OI_FILE   = __DIR__ . '/oi_state.json';
$RISK_FILE = __DIR__ . '/risk_state.json';

$WATCHLIST = [
    // Tier 1: Core 10x+ Majors
    'BTC', 'ETH', 'ZEC', 'SOL', 'HYPE', 'XRP', 'PUMP', 'NEAR', 'ENA',
    'DOGE', 'AAVE', 'kPEPE', 'WLD', 'ADA', 'BNB', 'UNI', 'LINK',
    // Tier 2: Liquid 10x / 5x Mid-Caps
    'ONDO', 'SUI', 'LTC', 'AVAX', 'JUP', 'ARB', 'CRV', 'XMR', 'LIT',
    'STRK', 'TAO', 'MON', 'INJ', 'TRUMP', 'ZRO', 'TRX', 'PAXG'
];

$TARGET_NOTIONAL_USD = 50000;
$LEVERAGE            = 10;
$MIN_24H_VOL_USD     = 800_000;
$MIN_OI_USD          = 5_000_000;
$MAX_SPREAD_PCT      = 0.08;
$RVOL_THRESHOLD      = 1.15;

// 1D Anti-Chase Rules (blocks ZEC-style already-pumped trades)
$MAX_7D_PUMP_PCT_LONG  = 12.0; // Block longs if already up >= 12% in 7 days
$MAX_7D_DUMP_PCT_SHORT = -12.0;
$MAX_1D_RSI_LONG       = 68.0;
$MIN_OI_DELTA_PCT      = 0.35; // Require fresh OI inflow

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
    if (!$token || !$chatId) {
        echo "Missing BOT_TOKEN or CHAT_ID secret.\n";
        return;
    }
    $url = "https://api.telegram.org/bot{$token}/sendMessage";
    $ch  = curl_init($url);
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
    $ema = [];
    $k   = 2 / ($period + 1);
    $sum = 0;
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
        $diff = $closes[$i] - $closes[$i - 1];
        if ($diff >= 0) $gains += $diff; else $losses += abs($diff);
    }
    $avgGain = $gains / $period;
    $avgLoss = $losses / $period;
    for ($i = $period + 1; $i < $count; $i++) {
        $diff = $closes[$i] - $closes[$i - 1];
        $avgGain = (($avgGain * ($period - 1)) + ($diff >= 0 ? $diff : 0.0)) / $period;
        $avgLoss = (($avgLoss * ($period - 1)) + ($diff < 0 ? abs($diff) : 0.0)) / $period;
    }
    if ($avgLoss == 0.0) return 100.0;
    return 100.0 - (100.0 / (1.0 + ($avgGain / $avgLoss)));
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

function getBtcBias(int $nowMs): string {
    $c = hlPost([
        'type' => 'candleSnapshot',
        'req'  => ['coin' => 'BTC', 'interval' => '15m', 'startTime' => $nowMs - 2 * 86400 * 1000, 'endTime' => $nowMs]
    ]);
    if (!$c || count($c) < 55) return 'NEUTRAL';
    $closed = array_slice($c, 0, -1);
    $closes = array_map(fn($x) => (float)$x['c'], $closed);
    $ema20  = lastVal(calcEMA($closes, 20));
    $ema50  = lastVal(calcEMA($closes, 50));
    $last   = lastVal($closes);
    $emaGapPct = $ema50 > 0 ? (abs($ema20 - $ema50) / $ema50) * 100 : 0.0;
    if ($emaGapPct < 0.12) return 'MIXED';
    if ($last > $ema20 && $ema20 > $ema50) return 'BULLISH';
    if ($last < $ema20 && $ema20 < $ema50) return 'BEARISH';
    return 'MIXED';
}

function get1DFilter(string $coin, int $nowMs): array {
    $c1d = hlPost([
        'type' => 'candleSnapshot',
        'req'  => ['coin' => $coin, 'interval' => '1d', 'startTime' => $nowMs - 45 * 86400 * 1000, 'endTime' => $nowMs]
    ]);
    if (!$c1d || count($c1d) < 22) {
        return ['ok' => false, 'chg7d' => 0.0, 'rsi1d' => 50.0, 'aboveEma20' => true];
    }
    $closed1d = array_slice($c1d, 0, -1);
    $closes1d = array_map(fn($x) => (float)$x['c'], $closed1d);
    $last1d   = lastVal($closes1d);
    $idx7d    = max(0, count($closes1d) - 8);
    $chg7d    = $closes1d[$idx7d] > 0 ? (($last1d - $closes1d[$idx7d]) / $closes1d[$idx7d]) * 100 : 0.0;
    $rsi1d    = calcRSI($closes1d, 14);
    $ema20_1d = lastVal(calcEMA($closes1d, 20));
    return [
        'ok'         => true,
        'chg7d'      => $chg7d,
        'rsi1d'      => $rsi1d,
        'aboveEma20' => ($last1d >= $ema20_1d)
    ];
}

function analyzeCoin(
    string $coin, array $metaCtx, float $targetNotional, int $leverage,
    string $btcBias, int $minScore, float $rvolThreshold,
    float $max7dLong, float $max7dShort, float $max1dRsiLong, float $minOiDelta,
    int $nowMs, ?float $prevOiUsd
): ?array {
    $c15  = hlPost(['type' => 'candleSnapshot', 'req' => ['coin' => $coin, 'interval' => '15m', 'startTime' => $nowMs - 3 * 86400 * 1000, 'endTime' => $nowMs]]);
    $c1h  = hlPost(['type' => 'candleSnapshot', 'req' => ['coin' => $coin, 'interval' => '1h', 'startTime' => $nowMs - 10 * 86400 * 1000, 'endTime' => $nowMs]]);
    $book = hlPost(['type' => 'l2Book', 'coin' => $coin]);
    if (!$c15 || count($c15) < 60 || !$c1h || count($c1h) < 60 || !$book) return null;

    $closed15 = array_slice($c15, 0, -1);
    $closed1h = array_slice($c1h, 0, -1);
    $closes15 = array_map(fn($x) => (float)$x['c'], $closed15);
    $vols15   = array_map(fn($x) => (float)($x['v'] ?? 0), $closed15);
    $closes1h = array_map(fn($x) => (float)$x['c'], $closed1h);

    $lastCandle = $closed15[count($closed15) - 1];
    $lastOpen   = (float)$lastCandle['o'];
    $lastClose  = (float)$lastCandle['c'];
    $lastVol    = (float)($lastCandle['v'] ?? 0);
    $candlePct  = $lastOpen > 0 ? (($lastClose - $lastOpen) / $lastOpen) * 100 : 0.0;
    $isGreen    = $lastClose >= $lastOpen;

    $prev20Vols = array_slice($vols15, -21, 20);
    $avgVol20   = count($prev20Vols) ? array_sum($prev20Vols) / count($prev20Vols) : 0.0;
    $rvol       = $avgVol20 > 0 ? $lastVol / $avgVol20 : 1.0;

    $last96  = array_slice($closed15, -96);
    $high24h = max(array_map(fn($x) => (float)$x['h'], $last96));
    $low24h  = min(array_map(fn($x) => (float)$x['l'], $last96));
    $last12  = array_slice($closed15, -12);
    $swingHi = max(array_map(fn($x) => (float)$x['h'], $last12));
    $swingLo = min(array_map(fn($x) => (float)$x['l'], $last12));

    $nearHigh = $high24h > 0 && (($high24h - $lastClose) / $high24h) <= 0.005;
    $nearLow  = $low24h > 0 && (($lastClose - $low24h) / $low24h) <= 0.005;

    $ema20_15 = lastVal(calcEMA($closes15, 20));
    $ema50_15 = lastVal(calcEMA($closes15, 50));
    $ema20_1h = lastVal(calcEMA($closes1h, 20));
    $ema50_1h = lastVal(calcEMA($closes1h, 50));
    $rsi15    = calcRSI($closes15, 14);
    $atr15    = calcATR($closed15, 14);

    $ema12 = calcEMA($closes15, 12);
    $ema26 = calcEMA($closes15, 26);
    $macdLine = [];
    for ($i = 0; $i < count($closes15); $i++) $macdLine[$i] = $ema12[$i] - $ema26[$i];
    $macdHist = lastVal($macdLine) - lastVal(calcEMA($macdLine, 9));

    $bids = array_slice($book['levels'][0] ?? [], 0, 10);
    $asks = array_slice($book['levels'][1] ?? [], 0, 10);
    $bidUsd = 0.0; $askUsd = 0.0;
    foreach ($bids as $b) $bidUsd += (float)$b['px'] * (float)$b['sz'];
    foreach ($asks as $a) $askUsd += (float)$a['px'] * (float)$a['sz'];
    $bestBid   = (float)($bids[0]['px'] ?? $lastClose);
    $bestAsk   = (float)($asks[0]['px'] ?? $lastClose);
    $spreadPct = $bestBid > 0 ? (($bestAsk - $bestBid) / $bestBid) * 100 : 0.0;
    $obRatio   = ($bidUsd + $askUsd) > 0 ? $bidUsd / ($bidUsd + $askUsd) : 0.5;

    $markPx   = (float)($metaCtx['markPx'] ?? $lastClose);
    $oiUsd    = (float)($metaCtx['openInterest'] ?? 0) * $markPx;
    $dayVol   = (float)($metaCtx['dayNtlVlm'] ?? 0);
    $funding  = (float)($metaCtx['funding'] ?? 0) * 100;
    $oiDeltaPct = ($prevOiUsd !== null && $prevOiUsd > 0) ? (($oiUsd - $prevOiUsd) / $prevOiUsd) * 100 : null;

    // 1D Overextension check
    $d1 = get1DFilter($coin, $nowMs);
    $longOverextended  = $d1['ok'] && ($d1['chg7d'] >= $max7dLong || $d1['rsi1d'] >= $max1dRsiLong || !$d1['aboveEma20']);
    $shortOverextended = $d1['ok'] && ($d1['chg7d'] <= $max7dShort);

    // Optional BIGTIME-style breakout radar (separate informational alert)
    $isBreakoutSpike = ($rvol >= 3.0 && abs($candlePct) >= 3.0);

    $longScore = 0; $shortScore = 0; $factors = [];

    if ($ema20_1h > $ema50_1h && $lastClose > $ema20_1h) {
        $longScore += 20; $factors[] = '✅ 1H Bullish (Price > EMA20 > EMA50)';
    } elseif ($ema20_1h < $ema50_1h && $lastClose < $ema20_1h) {
        $shortScore += 20; $factors[] = '🔴 1H Bearish (Price < EMA20 < EMA50)';
    }

    if ($lastClose > $ema20_15 && $ema20_15 > $ema50_15 && $isGreen) {
        $longScore += 20; $factors[] = '✅ 15m Closed Green &amp; > EMA20 > EMA50';
    } elseif ($lastClose < $ema20_15 && $ema20_15 < $ema50_15 && !$isGreen) {
        $shortScore += 20; $factors[] = '🔴 15m Closed Red &amp; < EMA20 < EMA50';
    }

    if ($rsi15 >= 40 && $rsi15 <= 64 && $macdHist > 0) {
        $longScore += 15; $factors[] = sprintf('✅ Bullish Momentum (RSI %.1f, MACD+)', $rsi15);
    } elseif ($rsi15 >= 36 && $rsi15 <= 60 && $macdHist < 0) {
        $shortScore += 15; $factors[] = sprintf('🔴 Bearish Momentum (RSI %.1f, MACD-)', $rsi15);
    }

    if ($rvol >= $rvolThreshold) {
        if ($isGreen) $longScore += 15; else $shortScore += 15;
        $factors[] = sprintf('🔥 Volume Confirmation (%.2fx)', $rvol);
    }

    if ($oiDeltaPct !== null) {
        if ($oiDeltaPct >= $minOiDelta && $isGreen) {
            $longScore += 10; $factors[] = sprintf('📈 Fresh Longs (OI %+.2f%%)', $oiDeltaPct);
        } elseif ($oiDeltaPct >= $minOiDelta && !$isGreen) {
            $shortScore += 10; $factors[] = sprintf('📉 Fresh Shorts (OI %+.2f%%)', $oiDeltaPct);
        } else {
            $factors[] = sprintf('⚠️ Flat OI (%+.2f%%)', $oiDeltaPct);
        }
    }

    if ($obRatio >= 0.56) {
        $longScore += 10; $factors[] = sprintf('🟢 Bid Wall (%.0f%% bids)', $obRatio * 100);
    } elseif ($obRatio <= 0.44) {
        $shortScore += 10; $factors[] = sprintf('🔴 Ask Wall (%.0f%% asks)', (1 - $obRatio) * 100);
    }

    if ($funding < 0) {
        $longScore += 10; $factors[] = sprintf('💰 Negative Funding (%.4f%%/hr)', $funding);
    }

    $factors[] = sprintf('📅 1D Check: 7d %+.1f%% | 1D RSI %.1f', $d1['chg7d'], $d1['rsi1d']);

    $btcOkLong  = ($coin === 'PAXG') || ($btcBias === 'BULLISH');
    $btcOkShort = ($coin === 'PAXG') || ($btcBias === 'BEARISH');
    $oiOk       = ($oiDeltaPct !== null && $oiDeltaPct >= $minOiDelta);

    $canLong  = (!$longOverextended && $oiOk && $lastClose > $ema20_15 && $isGreen && $btcOkLong && $macdHist > 0 && $rsi15 <= 64 && $rvol >= $rvolThreshold && !$nearHigh);
    $canShort = (!$shortOverextended && $oiOk && $lastClose < $ema20_15 && !$isGreen && $btcOkShort && $macdHist < 0 && $rsi15 >= 36 && $rvol >= $rvolThreshold && !$nearLow);

    $signal = 'WAIT';
    $score  = max($longScore, $shortScore);
    if ($canLong && $longScore >= $shortScore + 20 && $longScore >= $minScore) {
        $signal = 'A+ SAFE LONG';
    } elseif ($canShort && $shortScore >= $longScore + 20 && $shortScore >= $minScore) {
        $signal = 'A+ SAFE SHORT';
    }

    $isLong = str_contains($signal, 'LONG');
    $entry  = $isLong ? $bestBid : $bestAsk;
    $margin = $targetNotional / $leverage;
    $qty    = ($entry >= 1000) ? round($targetNotional / $entry, 4) : (($entry >= 10) ? round($targetNotional / $entry, 2) : floor($targetNotional / $entry));

    if ($isLong) {
        $rawTp1 = $entry + max($atr15 * 1.5, $entry * 0.015);
        $tp1    = ($high24h > $entry * 1.008) ? min($rawTp1, $high24h * 0.997) : $rawTp1;
        $tp2    = max($high24h, $entry * 1.032);
        $sl     = $entry - max($entry * 0.012, min($entry - $swingLo * 0.998, $entry * 0.025));
    } else {
        $rawTp1 = $entry - max($atr15 * 1.5, $entry * 0.015);
        $tp1    = ($low24h < $entry * 0.992) ? max($rawTp1, $low24h * 1.003) : $rawTp1;
        $tp2    = min($low24h, $entry * 0.968);
        $sl     = $entry + max($entry * 0.012, min($swingHi * 1.002 - $entry, $entry * 0.025));
    }

    $tp1Pct = abs(($tp1 - $entry) / $entry) * 100;
    $tp2Pct = abs(($tp2 - $entry) / $entry) * 100;
    $slPct  = abs(($sl - $entry) / $entry) * 100;

    return compact(
        'coin', 'signal', 'score', 'longScore', 'shortScore', 'isBreakoutSpike', 'candlePct',
        'markPx', 'oiUsd', 'oiDeltaPct', 'rvol', 'dayVol', 'funding', 'spreadPct',
        'entry', 'qty', 'tp1', 'tp2', 'sl', 'tp1Pct', 'tp2Pct', 'slPct',
        'targetNotional', 'leverage', 'margin', 'btcBias', 'factors'
    );
}

// ====== SINGLE SCAN RUN ======
$nowMs   = (int)(microtime(true) * 1000);
$btcBias = getBtcBias($nowMs);
$prevOiState  = file_exists($OI_FILE) ? (json_decode(file_get_contents($OI_FILE), true) ?: []) : [];
$newOiState   = [];
$prevRisk     = file_exists($RISK_FILE) ? (json_decode(file_get_contents($RISK_FILE), true) ?: []) : [];
$newRiskState = [];

$metaAndCtx = hlPost(['type' => 'metaAndAssetCtxs']);
if (!$metaAndCtx || !isset($metaAndCtx[0]['universe'], $metaAndCtx[1])) exit(1);

$ctxMap = [];
foreach ($metaAndCtx[0]['universe'] as $idx => $u) {
    $ctxMap[$u['name']] = $metaAndCtx[1][$idx] ?? [];
    $name = $u['name'] ?? '';
    if (!in_array($name, $WATCHLIST, true)) continue;
    $isDelisted  = !empty($u['isDelisted']);
    $maxLeverage = (int)($u['maxLeverage'] ?? 0);
    $newRiskState[$name] = ['maxLeverage' => $maxLeverage, 'isDelisted' => $isDelisted];
    if ($isDelisted && empty($prevRisk[$name]['isDelisted'])) {
        sendTelegram($BOT_TOKEN, $CHAT_ID, "🚨 <b>DELISTED: {$name}-USDC</b>\nCheck open positions immediately!");
    }
    if (isset($prevRisk[$name]['maxLeverage']) && $maxLeverage < (int)$prevRisk[$name]['maxLeverage']) {
        sendTelegram($BOT_TOKEN, $CHAT_ID, "⚠️ <b>LEVERAGE CUT: {$name}-USDC</b>\n{$prevRisk[$name]['maxLeverage']}x → {$maxLeverage}x");
    }
}
file_put_contents($RISK_FILE, json_encode($newRiskState, JSON_PRETTY_PRINT));

$alertsSent = 0;
foreach ($WATCHLIST as $coin) {
    if (!isset($ctxMap[$coin]) || !empty($newRiskState[$coin]['isDelisted'])) continue;
    $ctx    = $ctxMap[$coin];
    $markPx = (float)($ctx['markPx'] ?? 0);
    $oiUsd  = (float)($ctx['openInterest'] ?? 0) * $markPx;
    $dayVol = (float)($ctx['dayNtlVlm'] ?? 0);

    if ((($coin !== 'PAXG') && $dayVol < $MIN_24H_VOL_USD) || $oiUsd < $MIN_OI_USD) continue;

    $prevOi = isset($prevOiState[$coin]) ? (float)$prevOiState[$coin] : null;
    $a = analyzeCoin(
        $coin, $ctx, $TARGET_NOTIONAL_USD, $LEVERAGE, $btcBias, $MIN_SCORE,
        $RVOL_THRESHOLD, $MAX_7D_PUMP_PCT_LONG, $MAX_7D_DUMP_PCT_SHORT,
        $MAX_1D_RSI_LONG, $MIN_OI_DELTA_PCT, $nowMs, $prevOi
    );
    if (!$a) continue;
    $newOiState[$coin] = $a['oiUsd'];
    if ($a['spreadPct'] > $MAX_SPREAD_PCT) continue;

    // Separate Volume-Spike Radar (informational only)
    if ($a['isBreakoutSpike']) {
        sendTelegram(
            $BOT_TOKEN, $CHAT_ID,
            "⚡ <b>BREAKOUT RADAR: {$coin}-USDC</b>\n15m Move: <b>" . sprintf('%+.2f%%', $a['candlePct']) . "</b> | RVOL: <b>" . sprintf('%.2fx', $a['rvol']) . "</b>\n<i>(Manual momentum check — NOT a \$50K A+ signal)</i>"
        );
    }

    if ($a['signal'] !== 'WAIT' && $a['score'] >= $MIN_SCORE) {
        $emoji = str_contains($a['signal'], 'LONG') ? '🟢' : '🔴';
        $msg  = "{$emoji} <b>{$coin}-USDC — {$a['signal']}</b> ({$a['score']}/100)\n";
        $msg .= "BTC 15m: <b>{$a['btcBias']}</b> | Entry: <code>$" . fmtPrice($a['entry']) . "</code> | Qty: <b>{$a['qty']}</b>\n";
        $msg .= "• <b>TP1:</b> <code>$" . fmtPrice($a['tp1']) . "</code> (" . sprintf('+%.2f%%', $a['tp1Pct']) . ")\n";
        $msg .= "• <b>TP2:</b> <code>$" . fmtPrice($a['tp2']) . "</code> (" . sprintf('+%.2f%%', $a['tp2Pct']) . ")\n";
        $msg .= "• <b>SL:</b> <code>$" . fmtPrice($a['sl']) . "</code> (" . sprintf('-%.2f%%', $a['slPct']) . ")\n\n";
        $msg .= "<b>Factors:</b>\n• " . implode("\n• ", $a['factors']);
        sendTelegram($BOT_TOKEN, $CHAT_ID, $msg);
        $alertsSent++;
    }
    usleep(250000);
}

file_put_contents($OI_FILE, json_encode($newOiState, JSON_PRETTY_PRINT));
if ($alertsSent === 0) {
    sendTelegram($BOT_TOKEN, $CHAT_ID, "ℹ️ <b>Scan Complete (v12)</b>\nBTC 15m: <b>{$btcBias}</b>\nNo safe A+ setups (1D + OI checked).");
}
