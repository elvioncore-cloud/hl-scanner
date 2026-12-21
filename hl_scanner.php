<?php
/**
 * Free Hyperliquid Pro Technical & OI Scanner (GitHub Actions - Single Run)
 * Reads BOT_TOKEN and CHAT_ID from GitHub Repository Secrets.
 */

$BOT_TOKEN = getenv('BOT_TOKEN') ?: '';
$CHAT_ID   = getenv('CHAT_ID') ?: '';
$MIN_SCORE = 65; // Minimum confluence score (0-100) to send an alert

$WATCHLIST = [
    'DOGE', 'ENA', 'ADA', 'ARB', 'XLM', 'ALGO', 'kPEPE', 'kBONK', 'WIF', 'SEI',
    'POL', 'OP', 'STRK', 'TRX', 'HBAR', 'ONDO', 'PYTH', 'IMX', 'AERO', 'JUP',
    'FARTCOIN', 'kSHIB', 'XRP', 'CRV', 'ZK'
];


$ACCOUNT_USDC = 29979;
$RISK_PCT     = 0.015; // 1.5% risk per trade suggestion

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

function calcRSI(array $closes, int $period = 14): float {
    $count = count($closes);
    if ($count <= $period) return 50.0;
    $gains = 0.0; $losses = 0.0;
    for ($i = $count - $period; $i < $count; $i++) {
        $diff = $closes[$i] - $closes[$i - 1];
        if ($diff >= 0) $gains += $diff; else $losses += abs($diff);
    }
    $avgGain = $gains / $period;
    $avgLoss = $losses / $period;
    if ($avgLoss == 0) return 100.0;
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

function analyzeCoin(string $coin, array $metaCtx, float $accountUsdc, float $riskPct): ?array {
    $nowMs = (int)(microtime(true) * 1000);
    $c15  = hlPost(['type' => 'candleSnapshot', 'req' => ['coin' => $coin, 'interval' => '15m', 'startTime' => $nowMs - 3 * 86400 * 1000, 'endTime' => $nowMs]]);
    $c1h  = hlPost(['type' => 'candleSnapshot', 'req' => ['coin' => $coin, 'interval' => '1h', 'startTime' => $nowMs - 10 * 86400 * 1000, 'endTime' => $nowMs]]);
    $book = hlPost(['type' => 'l2Book', 'coin' => $coin]);

    if (!$c15 || count($c15) < 60 || !$c1h || count($c1h) < 60 || !$book) return null;

    $closes15 = array_map(fn($x) => (float)$x['c'], $c15);
    $vols15   = array_map(fn($x) => (float)$x['v'], $c15);
    $closes1h = array_map(fn($x) => (float)$x['c'], $c1h);

    $lastClose = end($closes15);
    $ema20_15  = end(calcEMA($closes15, 20));
    $ema50_15  = end(calcEMA($closes15, 50));
    $ema20_1h  = end(calcEMA($closes1h, 20));
    $ema50_1h  = end(calcEMA($closes1h, 50));

    $rsi15 = calcRSI($closes15, 14);
    $rsi1h = calcRSI($closes1h, 14);
    $atr15 = calcATR($c15, 14);

    $ema12 = calcEMA($closes15, 12);
    $ema26 = calcEMA($closes15, 26);
    $macdLine = [];
    for ($i = 0; $i < count($closes15); $i++) $macdLine[$i] = $ema12[$i] - $ema26[$i];
    $signalLine = calcEMA($macdLine, 9);
    $macdHist   = end($macdLine) - end($signalLine);

    $prevVols = array_slice($vols15, -21, 20);
    $avgVol   = array_sum($prevVols) / max(1, count($prevVols));
    $volRatio = $avgVol > 0 ? end($vols15) / $avgVol : 1.0;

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

    $longScore = 0; $shortScore = 0; $factors = [];

    if ($ema20_1h > $ema50_1h && $lastClose > $ema20_1h) {
        $longScore += 25; $factors[] = '✅ 1H Trend Bullish (EMA20 > EMA50)';
    } elseif ($ema20_1h < $ema50_1h && $lastClose < $ema20_1h) {
        $shortScore += 25; $factors[] = '🔴 1H Trend Bearish (EMA20 < EMA50)';
    } else {
        $factors[] = '⚪ 1H Trend Mixed/Ranging';
    }

    if ($ema20_15 > $ema50_15) {
        $longScore += 20; $factors[] = '✅ 15m EMA20 > EMA50';
    } else {
        $shortScore += 20; $factors[] = '🔴 15m EMA20 < EMA50';
    }

    if ($rsi15 >= 32 && $rsi15 <= 58 && $macdHist > 0) {
        $longScore += 20; $factors[] = sprintf('✅ Bullish Momentum (RSI %.1f, MACD+)', $rsi15);
    } elseif ($rsi15 < 32) {
        $longScore += 15; $factors[] = sprintf('⚡ Oversold Bounce Zone (RSI %.1f)', $rsi15);
    } elseif ($rsi15 >= 42 && $rsi15 <= 68 && $macdHist < 0) {
        $shortScore += 20; $factors[] = sprintf('🔴 Bearish Momentum (RSI %.1f, MACD-)', $rsi15);
    } elseif ($rsi15 > 70) {
        $shortScore += 15; $factors[] = sprintf('⚠️ Overbought Zone (RSI %.1f)', $rsi15);
    } else {
        $factors[] = sprintf('⚪ Neutral RSI (15m: %.1f | 1h: %.1f)', $rsi15, $rsi1h);
    }

    if ($obRatio >= 0.58) {
        $longScore += 12; $factors[] = sprintf('🟢 Strong Bid Wall (%.0f%% bids)', $obRatio * 100);
    } elseif ($obRatio <= 0.42) {
        $shortScore += 12; $factors[] = sprintf('🔴 Strong Ask Wall (%.0f%% asks)', (1 - $obRatio) * 100);
    }
    if ($volRatio >= 1.3) {
        if ($lastClose >= $ema20_15) $longScore += 8; else $shortScore += 8;
        $factors[] = sprintf('📊 Volume Spike: %.2fx avg', $volRatio);
    }

    if ($funding < 0) {
        $longScore += 15; $factors[] = sprintf('💰 Negative Funding (%.4f%%/hr)', $funding);
    } elseif ($funding > 0.005) {
        $shortScore += 15; $factors[] = sprintf('⚠️ High Funding (%.4f%%/hr)', $funding);
    } else {
        $longScore += 5; $factors[] = sprintf('ℹ️ Calm Funding (%.4f%%/hr)', $funding);
    }

    $signal = 'WAIT';
    $score  = max($longScore, $shortScore);
    if ($longScore >= $shortScore + 15 && $longScore >= 55) {
        $signal = ($longScore >= 75) ? 'STRONG LONG' : 'LONG BIAS';
    } elseif ($shortScore >= $longScore + 15 && $shortScore >= 55) {
        $signal = ($shortScore >= 75) ? 'STRONG SHORT' : 'SHORT BIAS';
    }

    $isLong = str_contains($signal, 'LONG');
    $entry  = $isLong ? $bestBid : $bestAsk;
    $slDist = max($atr15 * 1.5, $entry * 0.008);
    $sl     = $isLong ? $entry - $slDist : $entry + $slDist;
    $tp1    = $isLong ? $entry + ($slDist * 1.5) : $entry - ($slDist * 1.5);
    $tp2    = $isLong ? $entry + ($slDist * 2.5) : $entry - ($slDist * 2.5);

    $riskUsd     = $accountUsdc * $riskPct;
    $slPct       = $entry > 0 ? ($slDist / $entry) : 0.01;
    $posNotional = min($riskUsd / max($slPct, 0.001), $accountUsdc * 1.8);

    return compact('coin', 'signal', 'score', 'longScore', 'shortScore', 'markPx', 'oiUsd', 'dayVol', 'funding', 'basisPct', 'spreadPct', 'entry', 'sl', 'tp1', 'tp2', 'posNotional', 'factors');
}

function formatAlert(array $r): string {
    $emoji = str_contains($r['signal'], 'LONG') ? '🟢' : (str_contains($r['signal'], 'SHORT') ? '🔴' : '⚪');
    $oiM   = number_format($r['oiUsd'] / 1e6, 2);
    $volM  = number_format($r['dayVol'] / 1e6, 2);
    $msg  = "{$emoji} <b>{$r['coin']}-USDC — {$r['signal']}</b> (Score: {$r['score']}/100)\n";
    $msg .= "Long: {$r['longScore']} | Short: {$r['shortScore']}\n\n";
    $msg .= "• Mark: <code>$" . fmtPrice($r['markPx']) . "</code> (Basis: " . sprintf('%+.3f%%', $r['basisPct']) . ")\n";
    $msg .= "• OI: <b>\${$oiM}M</b> | 24h Vol: <b>\${$volM}M</b>\n";
    $msg .= "• Spread: " . sprintf('%.3f%%', $r['spreadPct']) . " | Funding: " . sprintf('%+.4f%%/hr', $r['funding']) . "\n\n";
    if ($r['signal'] !== 'WAIT') {
        $msg .= "<b>Manual ALO Plan:</b>\n";
        $msg .= "• Entry: <code>$" . fmtPrice($r['entry']) . "</code>\n";
        $msg .= "• SL: <code>$" . fmtPrice($r['sl']) . "</code>\n";
        $msg .= "• TP1: <code>$" . fmtPrice($r['tp1']) . "</code> | TP2: <code>$" . fmtPrice($r['tp2']) . "</code>\n";
        $msg .= "• Safe Size: <b>\$" . number_format($r['posNotional'], 0) . "</b>\n\n";
    }
    return $msg . "<b>Factors:</b>\n• " . implode("\n• ", $r['factors']);
}

// ====== SINGLE SCAN RUN ======
$metaAndCtx = hlPost(['type' => 'metaAndAssetCtxs']);
if (!$metaAndCtx || !isset($metaAndCtx[0]['universe'], $metaAndCtx[1])) {
    echo "Failed to fetch Hyperliquid meta.\n";
    exit(1);
}

$ctxMap = [];
foreach ($metaAndCtx[0]['universe'] as $idx => $u) {
    $ctxMap[$u['name']] = $metaAndCtx[1][$idx] ?? [];
}

$alertsSent = 0;
foreach ($WATCHLIST as $coin) {
    if (!isset($ctxMap[$coin])) continue;
    $analysis = analyzeCoin($coin, $ctxMap[$coin], $ACCOUNT_USDC, $RISK_PCT);
    if (!$analysis || $analysis['dayVol'] < 1000000) continue;

    echo "{$coin}: {$analysis['signal']} (Score {$analysis['score']})\n";
    if ($analysis['signal'] !== 'WAIT' && $analysis['score'] >= $MIN_SCORE) {
        sendTelegram($BOT_TOKEN, $CHAT_ID, formatAlert($analysis));
        $alertsSent++;
    }
    usleep(250000);
}
echo "Scan complete. Alerts sent: {$alertsSent}\n";
if ($alertsSent === 0) {
    sendTelegram($BOT_TOKEN, $CHAT_ID, "ℹ️ <b>Scan Complete</b>\nNo coins hit Score ≥ {$MIN_SCORE} right now. Next scan in ~15 min.");
}
