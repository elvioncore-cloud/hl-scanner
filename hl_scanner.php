<?php
/**
 * Hyperliquid Pro A+ Technical, OI Delta, RVOL & Delisting Guard Scanner v11
 * - 34-coin liquid watchlist (10x & 5x markets from live Hyperliquid rankings)
 * - Automatic isDelisted & Max-Leverage Cut early-warning alerts (risk_state.json)
 * - Balanced A+ threshold (Score >= 75/100) for 1-3 quality setups/day
 * - BTC 15m EMA separation guard (>= 0.12%) blocks sideways chop fakeouts
 * - $50,000 max position notional at 10x leverage ($5,000 margin used)
 * - Dynamic chart-based TP1 (easy fill before 24h High/Low), TP2 & Swing SL
 * - Wilder's smoothed RSI, closed 15m & 1h candles (exempts PAXG from BTC bias)
 * - Tuned liquidity pre-filter ($800K Vol / $5M OI) so 10x majors aren't skipped
 */

$BOT_TOKEN = getenv('BOT_TOKEN') ?: '';
$CHAT_ID   = getenv('CHAT_ID') ?: '';
$MIN_SCORE = 75; // Balanced threshold for 1-3 clean setups/day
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

$TARGET_NOTIONAL_USD = 50000;     // Max position value with leverage
$LEVERAGE            = 10;        // 10x leverage -> ~$5,000 margin required
$MIN_24H_VOL_USD     = 800_000;   // $800K ($8L) — keeps BNB, UNI, LINK, SUI, LTC, ZRO
$MIN_OI_USD          = 5_000_000; // $5M ($50L) — blocks thin micro-caps
$MAX_SPREAD_PCT      = 0.08;
$RVOL_THRESHOLD      = 1.05;      // 1.05x avg 15m volume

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
    $res = curl_exec($ch);
    curl_close($ch);
    echo "TG_RES: {$res}\n";
}

function checkCoinSafety(string $coin, array $metaCtx): array {
    $markPx = (float)($metaCtx['markPx'] ?? 0);
    $prevPx = (float)($metaCtx['prevDayPx'] ?? $markPx);
    if ($prevPx > 0) {
        $chg24h = (($markPx - $prevPx) / $prevPx) * 100;
        if (abs($chg24h) >= 12.0) {
            return ['safe' => false, 'reason' => sprintf('Extreme 24h move (%+.1f%%) — unusual activity', $chg24h)];
        }
    }
    $oraclePx = (float)($metaCtx['oraclePx'] ?? $markPx);
    if ($oraclePx > 0) {
        $basisPct = abs((($markPx - $oraclePx) / $oraclePx) * 100);
        if ($basisPct >= 0.5) {
            return ['safe' => false, 'reason' => sprintf('Abnormal Mark/Oracle gap (%.2f%%) — do not trade', $basisPct)];
        }
    }
    return ['safe' => true, 'reason' => ''];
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

// Wilder's Smoothed RSI (matches TradingView & Hyperliquid)
function calcRSI(array $closes, int $period = 14): float {
    $count = count($closes);
    if ($count <= $period) return 50.0;
    $gains = 0.0;
    $losses = 0.0;
    for ($i = 1; $i <= $period; $i++) {
        $diff = $closes[$i] - $closes[$i - 1];
        if ($diff >= 0) $gains += $diff; else $losses += abs($diff);
    }
    $avgGain = $gains / $period;
    $avgLoss = $losses / $period;
    for ($i = $period + 1; $i < $count; $i++) {
        $diff = $closes[$i] - $closes[$i - 1];
        $gain = $diff >= 0 ? $diff : 0.0;
        $loss = $diff < 0 ? abs($diff) : 0.0;
        $avgGain = (($avgGain * ($period - 1)) + $gain) / $period;
        $avgLoss = (($avgLoss * ($period - 1)) + $loss) / $period;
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
        'req'  => [
            'coin'      => 'BTC',
            'interval'  => '15m',
            'startTime' => $nowMs - 2 * 86400 * 1000,
            'endTime'   => $nowMs
        ]
    ]);
    if (!$c || count($c) < 55) return 'NEUTRAL';
    $closed = array_slice($c, 0, -1);
    $closes = array_map(fn($x) => (float)$x['c'], $closed);
    $ema20  = lastVal(calcEMA($closes, 20));
    $ema50  = lastVal(calcEMA($closes, 50));
    $last   = lastVal($closes);

    // Chop Guard: require >= 0.12% EMA20/EMA50 separation before calling trend
    $emaGapPct = $ema50 > 0 ? (abs($ema20 - $ema50) / $ema50) * 100 : 0.0;
    if ($emaGapPct < 0.12) return 'MIXED';

    if ($last > $ema20 && $ema20 > $ema50) return 'BULLISH';
    if ($last < $ema20 && $ema20 < $ema50) return 'BEARISH';
    return 'MIXED';
}

function analyzeCoin(
    string $coin,
    array $metaCtx,
    float $targetNotional,
    int $leverage,
    string $btcBias,
    int $minScore,
    float $rvolThreshold,
    int $nowMs,
    ?float $prevOiUsd
): ?array {
    $c15  = hlPost(['type' => 'candleSnapshot', 'req' => ['coin' => $coin, 'interval' => '15m', 'startTime' => $nowMs - 3 * 86400 * 1000, 'endTime' => $nowMs]]);
    $c1h  = hlPost(['type' => 'candleSnapshot', 'req' => ['coin' => $coin, 'interval' => '1h', 'startTime' => $nowMs - 10 * 86400 * 1000, 'endTime' => $nowMs]]);
    $book = hlPost(['type' => 'l2Book', 'coin' => $coin]);

    if (!$c15 || count($c15) < 60 || !$c1h || count($c1h) < 60 || !$book) return null;

    // Closed candles only (prevents mid-candle fakeouts)
    $closed15 = array_slice($c15, 0, -1);
    $closed1h = array_slice($c1h, 0, -1);

    $closes15 = array_map(fn($x) => (float)$x['c'], $closed15);
    $vols15   = array_map(fn($x) => (float)($x['v'] ?? 0), $closed15);
    $closes1h = array_map(fn($x) => (float)$x['c'], $closed1h);

    $lastCandle = $closed15[count($closed15) - 1];
    $lastOpen   = (float)$lastCandle['o'];
    $lastClose  = (float)$lastCandle['c'];
    $lastVol    = (float)($lastCandle['v'] ?? 0);
    $isGreen    = $lastClose >= $lastOpen;

    // Relative Volume (RVOL) vs previous 20 closed 15m candles
    $prev20Vols = array_slice($vols15, -21, 20);
    $avgVol20   = count($prev20Vols) ? array_sum($prev20Vols) / count($prev20Vols) : 0.0;
    $rvol       = $avgVol20 > 0 ? $lastVol / $avgVol20 : 1.0;

    // 24h High / Low (96 closed 15m candles) + Recent 15m Swing Low/High (12 candles = 3h)
    $last96   = array_slice($closed15, -96);
    $high24h  = max(array_map(fn($x) => (float)$x['h'], $last96));
    $low24h   = min(array_map(fn($x) => (float)$x['l'], $last96));
    $last12   = array_slice($closed15, -12);
    $swingHi  = max(array_map(fn($x) => (float)$x['h'], $last12));
    $swingLo  = min(array_map(fn($x) => (float)$x['l'], $last12));

    $nearHigh = $high24h > 0 && (($high24h - $lastClose) / $high24h) <= 0.005;
    $nearLow  = $low24h > 0 && (($lastClose - $low24h) / $low24h) <= 0.005;

    $ema20_15 = lastVal(calcEMA($closes15, 20));
    $ema50_15 = lastVal(calcEMA($closes15, 50));
    $ema20_1h = lastVal(calcEMA($closes1h, 20));
    $ema50_1h = lastVal(calcEMA($closes1h, 50));

    $rsi15 = calcRSI($closes15, 14);
    $rsi1h = calcRSI($closes1h, 14);
    $atr15 = calcATR($closed15, 14);

    $ema12 = calcEMA($closes15, 12);
    $ema26 = calcEMA($closes15, 26);
    $macdLine = [];
    for ($i = 0; $i < count($closes15); $i++) $macdLine[$i] = $ema12[$i] - $ema26[$i];
    $signalLine = calcEMA($macdLine, 9);
    $macdHist   = lastVal($macdLine) - lastVal($signalLine);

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
    $oraclePx = (float)($metaCtx['oraclePx'] ?? $lastClose);
    $oiUsd    = (float)($metaCtx['openInterest'] ?? 0) * $markPx;
    $dayVol   = (float)($metaCtx['dayNtlVlm'] ?? 0);
    $funding  = (float)($metaCtx['funding'] ?? 0) * 100;
    $basisPct = $oraclePx > 0 ? (($markPx - $oraclePx) / $oraclePx) * 100 : 0.0;

    $oiDeltaPct = ($prevOiUsd !== null && $prevOiUsd > 0)
        ? (($oiUsd - $prevOiUsd) / $prevOiUsd) * 100
        : null;

    $longScore = 0; $shortScore = 0; $factors = [];

    // 1. 1H Trend (Closed)
    if ($ema20_1h > $ema50_1h && $lastClose > $ema20_1h) {
        $longScore += 20; $factors[] = '✅ 1H Bullish (Price > EMA20 > EMA50)';
    } elseif ($ema20_1h < $ema50_1h && $lastClose < $ema20_1h) {
        $shortScore += 20; $factors[] = '🔴 1H Bearish (Price < EMA20 < EMA50)';
    } else {
        $factors[] = '⚪ 1H Mixed/Pullback';
    }

    // 2. Closed 15m Structure
    if ($lastClose > $ema20_15 && $ema20_15 > $ema50_15 && $isGreen) {
        $longScore += 20; $factors[] = '✅ 15m Closed Green &amp; > EMA20 > EMA50';
    } elseif ($lastClose < $ema20_15 && $ema20_15 < $ema50_15 && !$isGreen) {
        $shortScore += 20; $factors[] = '🔴 15m Closed Red &amp; < EMA20 < EMA50';
    } else {
        $factors[] = '⚠️ 15m Candle/EMA Not Aligned';
    }

    // 3. Momentum (Wilder's RSI + MACD)
    if ($rsi15 >= 40 && $rsi15 <= 65 && $macdHist > 0) {
        $longScore += 15; $factors[] = sprintf('✅ Bullish Momentum (RSI %.1f, MACD+)', $rsi15);
    } elseif ($rsi15 >= 35 && $rsi15 <= 60 && $macdHist < 0) {
        $shortScore += 15; $factors[] = sprintf('🔴 Bearish Momentum (RSI %.1f, MACD-)', $rsi15);
    } else {
        $factors[] = sprintf('⚪ Neutral RSI (15m: %.1f | 1h: %.1f)', $rsi15, $rsi1h);
    }

    // 4. Relative Volume (RVOL >= 1.05x)
    if ($rvol >= $rvolThreshold) {
        if ($isGreen) $longScore += 15; else $shortScore += 15;
        $factors[] = sprintf('🔥 Volume Confirmation (%.2fx avg 15m vol)', $rvol);
    } else {
        $factors[] = sprintf('⚪ Low/Avg 15m Volume (%.2fx)', $rvol);
    }

    // 5. Open Interest Delta
    if ($oiDeltaPct !== null) {
        if ($oiDeltaPct >= 0.4 && $isGreen) {
            $longScore += 10; $factors[] = sprintf('📈 Fresh Longs (OI %+.2f%%)', $oiDeltaPct);
        } elseif ($oiDeltaPct >= 0.4 && !$isGreen) {
            $shortScore += 10; $factors[] = sprintf('📉 Fresh Shorts (OI %+.2f%%)', $oiDeltaPct);
        } elseif ($oiDeltaPct <= -0.4) {
            $factors[] = sprintf('⚠️ Covering/Flush (OI %+.2f%%)', $oiDeltaPct);
        } else {
            $factors[] = sprintf('ℹ️ Flat OI (%+.2f%%)', $oiDeltaPct);
        }
    }

    // 6. Order Book Wall & Funding (neutral calm funding)
    if ($obRatio >= 0.56) {
        $longScore += 10; $factors[] = sprintf('🟢 Strong Bid Wall (%.0f%% bids)', $obRatio * 100);
    } elseif ($obRatio <= 0.44) {
        $shortScore += 10; $factors[] = sprintf('🔴 Strong Ask Wall (%.0f%% asks)', (1 - $obRatio) * 100);
    }

    if ($funding < 0) {
        $longScore += 10; $factors[] = sprintf('💰 Negative Funding (%.4f%%/hr)', $funding);
    } elseif ($funding > 0.005) {
        $shortScore += 10; $factors[] = sprintf('⚠️ High Funding (%.4f%%/hr)', $funding);
    } else {
        $factors[] = sprintf('ℹ️ Calm Funding (%.4f%%/hr)', $funding);
    }

    // Confirmation Gate
    $btcOkLong  = ($coin === 'PAXG') || ($btcBias === 'BULLISH');
    $btcOkShort = ($coin === 'PAXG') || ($btcBias === 'BEARISH');

    $canLong  = ($lastClose > $ema20_15 && $isGreen && $btcOkLong && $macdHist > 0 && $rsi15 <= 65 && $rvol >= $rvolThreshold && !$nearHigh);
    $canShort = ($lastClose < $ema20_15 && !$isGreen && $btcOkShort && $macdHist < 0 && $rsi15 >= 35 && $rvol >= $rvolThreshold && !$nearLow);

    $signal = 'WAIT';
    $score  = max($longScore, $shortScore);
    if ($canLong && $longScore >= $shortScore + 20 && $longScore >= $minScore) {
        $signal = ($longScore >= 85) ? 'A+ STRONG LONG' : 'LONG SETUP';
    } elseif ($canShort && $shortScore >= $longScore + 20 && $shortScore >= $minScore) {
        $signal = ($shortScore >= 85) ? 'A+ STRONG SHORT' : 'SHORT SETUP';
    }

    $isLong = str_contains($signal, 'LONG');
    $entry  = $isLong ? $bestBid : $bestAsk;
    $margin = $targetNotional / $leverage;

    if ($entry >= 1000) {
        $qty = round($targetNotional / $entry, 4);
    } elseif ($entry >= 10) {
        $qty = round($targetNotional / $entry, 2);
    } else {
        $qty = floor($targetNotional / $entry);
    }

    // Chart-Based Targets (TP1 = Easy/Nearest target, TP2 = 24h High/Low extension)
    if ($isLong) {
        $rawTp1 = $entry + max($atr15 * 1.5, $entry * 0.015);
        $tp1    = ($high24h > $entry * 1.008) ? min($rawTp1, $high24h * 0.997) : $rawTp1;
        $tp2    = max($high24h, $entry * 1.032);
        $slDist = max($entry * 0.012, min($entry - $swingLo * 0.998, $entry * 0.025));
        $sl     = $entry - $slDist;
    } else {
        $rawTp1 = $entry - max($atr15 * 1.5, $entry * 0.015);
        $tp1    = ($low24h < $entry * 0.992) ? max($rawTp1, $low24h * 1.003) : $rawTp1;
        $tp2    = min($low24h, $entry * 0.968);
        $slDist = max($entry * 0.012, min($swingHi * 1.002 - $entry, $entry * 0.025));
        $sl     = $entry + $slDist;
    }

    $tp1Pct = abs(($tp1 - $entry) / $entry) * 100;
    $tp2Pct = abs(($tp2 - $entry) / $entry) * 100;
    $slPct  = abs(($sl - $entry) / $entry) * 100;

    return compact(
        'coin', 'signal', 'score', 'longScore', 'shortScore',
        'markPx', 'oiUsd', 'oiDeltaPct', 'rvol', 'dayVol',
        'funding', 'basisPct', 'spreadPct', 'entry', 'qty',
        'tp1', 'tp2', 'sl', 'tp1Pct', 'tp2Pct', 'slPct',
        'targetNotional', 'leverage', 'margin', 'btcBias', 'factors'
    );
}

function formatAlert(array $r): string {
    $emoji  = str_contains($r['signal'], 'LONG') ? '🟢' : '🔴';
    $oiM    = number_format($r['oiUsd'] / 1e6, 2);
    $oiStr  = $r['oiDeltaPct'] !== null ? sprintf(' (%+.2f%%)', $r['oiDeltaPct']) : '';
    $volM   = number_format($r['dayVol'] / 1e6, 2);
    $qtyFmt = ($r['qty'] < 10)
        ? rtrim(rtrim(number_format($r['qty'], 4, '.', ''), '0'), '.')
        : (($r['qty'] < 1000) ? number_format($r['qty'], 2, '.', '') : number_format($r['qty'], 0));

    $tp1Profit = number_format($r['targetNotional'] * ($r['tp1Pct'] / 100), 0);
    $tp2Profit = number_format($r['targetNotional'] * ($r['tp2Pct'] / 100), 0);
    $slLoss    = number_format($r['targetNotional'] * ($r['slPct'] / 100), 0);

    $msg  = "{$emoji} <b>{$r['coin']}-USDC — {$r['signal']}</b> (Score: {$r['score']}/100)\n";
    $msg .= "BTC 15m: <b>{$r['btcBias']}</b> | Long: {$r['longScore']} | Short: {$r['shortScore']}\n\n";
    $msg .= "• Mark: <code>$" . fmtPrice($r['markPx']) . "</code> (Basis: " . sprintf('%+.3f%%', $r['basisPct']) . ")\n";
    $msg .= "• OI: <b>\${$oiM}M</b>{$oiStr} | RVOL: <b>" . sprintf('%.2fx', $r['rvol']) . "</b>\n";
    $msg .= "• 24h Vol: <b>\${$volM}M</b> | Spread: " . sprintf('%.3f%%', $r['spreadPct']) . "\n";
    $msg .= "• Funding: " . sprintf('%+.4f%%/hr', $r['funding']) . "\n\n";
    $msg .= "<b>{$r['leverage']}x ALO Plan (Max \$" . number_format($r['targetNotional'], 0) . " Notional):</b>\n";
    $msg .= "• Margin Used: <b>~\$" . number_format($r['margin'], 0) . " USDC</b>\n";
    $msg .= "• Entry: <code>$" . fmtPrice($r['entry']) . "</code> | Qty: <b>{$qtyFmt} {$r['coin']}</b>\n";
    $msg .= "• <b>TP1 (Easy):</b> <code>$" . fmtPrice($r['tp1']) . "</code> (" . sprintf('+%.2f%%', $r['tp1Pct']) . " / ~+\${$tp1Profit})\n";
    $msg .= "• <b>TP2 (24h Ext):</b> <code>$" . fmtPrice($r['tp2']) . "</code> (" . sprintf('+%.2f%%', $r['tp2Pct']) . " / ~+\${$tp2Profit})\n";
    $msg .= "• <b>Swing SL:</b> <code>$" . fmtPrice($r['sl']) . "</code> (" . sprintf('-%.2f%%', $r['slPct']) . " / ~-\${$slLoss})\n\n";
    return $msg . "<b>Factors:</b>\n• " . implode("\n• ", $r['factors']);
}

// ====== SINGLE SCAN RUN ======
$nowMs   = (int)(microtime(true) * 1000);
$btcBias = getBtcBias($nowMs);
echo "BTC 15m Bias: {$btcBias}\n";

$prevOiState  = file_exists($OI_FILE) ? (json_decode(file_get_contents($OI_FILE), true) ?: []) : [];
$newOiState   = [];
$prevRisk     = file_exists($RISK_FILE) ? (json_decode(file_get_contents($RISK_FILE), true) ?: []) : [];
$newRiskState = [];

$metaAndCtx = hlPost(['type' => 'metaAndAssetCtxs']);
if (!$metaAndCtx || !isset($metaAndCtx[0]['universe'], $metaAndCtx[1])) {
    echo "Failed to fetch Hyperliquid meta.\n";
    exit(1);
}

$ctxMap = [];
foreach ($metaAndCtx[0]['universe'] as $idx => $u) {
    $ctxMap[$u['name']] = $metaAndCtx[1][$idx] ?? [];
}

// ====== DELISTING & MAX-LEVERAGE CUT GUARD (Runs on all 34 coins) ======
foreach ($metaAndCtx[0]['universe'] as $u) {
    $name = $u['name'] ?? '';
    if (!in_array($name, $WATCHLIST, true)) continue;

    $isDelisted  = !empty($u['isDelisted']);
    $maxLeverage = (int)($u['maxLeverage'] ?? 0);

    $newRiskState[$name] = [
        'maxLeverage' => $maxLeverage,
        'isDelisted'  => $isDelisted,
    ];

    if ($isDelisted && empty($prevRisk[$name]['isDelisted'])) {
        sendTelegram(
            $BOT_TOKEN,
            $CHAT_ID,
            "🚨 <b>DELISTED ALERT: {$name}-USDC</b>\nHyperliquid flagged this perp as <b>isDelisted = true</b>.\nCheck your open positions and resting orders immediately!"
        );
    }

    if (isset($prevRisk[$name]['maxLeverage']) && $maxLeverage < (int)$prevRisk[$name]['maxLeverage']) {
        $oldLev = (int)$prevRisk[$name]['maxLeverage'];
        sendTelegram(
            $BOT_TOKEN,
            $CHAT_ID,
            "⚠️ <b>LEVERAGE CUT WARNING: {$name}-USDC</b>\nMax leverage dropped from <b>{$oldLev}x → {$maxLeverage}x</b>.\nHyperliquid often cuts leverage before a delisting vote—review any long-term position!"
        );
    }
}
file_put_contents($RISK_FILE, json_encode($newRiskState, JSON_PRETTY_PRINT));

// ====== MAIN TECHNICAL SCAN LOOP ======
$alertsSent = 0;
foreach ($WATCHLIST as $coin) {
    if (!isset($ctxMap[$coin])) continue;
    if (!empty($newRiskState[$coin]['isDelisted'])) continue;

    $ctx    = $ctxMap[$coin];
    $markPx = (float)($ctx['markPx'] ?? 0);
    $oiUsd  = (float)($ctx['openInterest'] ?? 0) * $markPx;
    $dayVol = (float)($ctx['dayNtlVlm'] ?? 0);

    // Pre-filter liquidity before calling candle APIs (exempt PAXG gold from 24h vol floor)
    $volTooLow = ($coin !== 'PAXG') && ($dayVol < $MIN_24H_VOL_USD);
    if ($volTooLow || $oiUsd < $MIN_OI_USD) {
        echo "{$coin}: SKIPPED (Vol: \$" . number_format($dayVol / 1e6, 2) . "M | OI: \$" . number_format($oiUsd / 1e6, 2) . "M)\n";
        continue;
    }

    $prevOi   = isset($prevOiState[$coin]) ? (float)$prevOiState[$coin] : null;
    $analysis = analyzeCoin($coin, $ctx, $TARGET_NOTIONAL_USD, $LEVERAGE, $btcBias, $MIN_SCORE, $RVOL_THRESHOLD, $nowMs, $prevOi);
    if (!$analysis) continue;

    $newOiState[$coin] = $analysis['oiUsd'];
    if ($analysis['spreadPct'] > $MAX_SPREAD_PCT) continue;

    echo "{$coin}: {$analysis['signal']} (L:{$analysis['longScore']} S:{$analysis['shortScore']} RVOL:" . sprintf('%.2f', $analysis['rvol']) . ")\n";
    if ($analysis['signal'] !== 'WAIT' && $analysis['score'] >= $MIN_SCORE) {
        $safety = checkCoinSafety($coin, $ctx);
        if (!$safety['safe']) {
            echo "{$coin} BLOCKED: {$safety['reason']}\n";
            sendTelegram($BOT_TOKEN, $CHAT_ID, "⚠️ <b>{$coin}-USDC BLOCKED</b>\n{$safety['reason']}");
            continue;
        }
        sendTelegram($BOT_TOKEN, $CHAT_ID, formatAlert($analysis));
        $alertsSent++;
    }
    usleep(250000);
}

file_put_contents($OI_FILE, json_encode($newOiState, JSON_PRETTY_PRINT));

echo "Scan complete. Alerts sent: {$alertsSent}\n";
if ($alertsSent === 0) {
    sendTelegram($BOT_TOKEN, $CHAT_ID, "ℹ️ <b>Scan Complete</b>\nBTC 15m: <b>{$btcBias}</b>\nNo clean setups hit Score ≥ {$MIN_SCORE} right now.");
}
