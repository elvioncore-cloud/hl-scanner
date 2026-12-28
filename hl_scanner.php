<?php
/**
 * Hyperliquid Two-Way Early Momentum Scanner v18 (LONG & SHORT)
 * - NEW: BTC Weekly (1w) & Daily (1d) closed-candle regime filter for alts
 * - Two-way: catches early 5m bull ignition AND bear breakdowns
 * - Estimated Isolated 10x Liquidation Price + 15m ATR Noise Warning
 * - Funding-rate squeeze guard & OI Delta tracking (Fresh Money vs Covering)
 * - Exact $500 Scalp Math: $50K notional (10x / $5K margin), TP +1.05%, SL -0.70%
 * - 34-coin safe watchlist ($3.5M OI floor so ARB is scanned) + risk_state.json
 * - 1-Alert-Per-Scan cap: sends ONLY the single strongest scored setup per run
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
$MIN_OI_USD          = 3_500_000; // $3.5M floor so ARB-USDC is scanned
$MAX_SPREAD_PCT      = 0.08;

// Two-Way Early Momentum Parameters
$MAX_24H_MOVE_PCT    = 6.5;    // Skip already-exhausted moves (> ±6.5% today)
$MIN_5M_CANDLE_PCT   = 0.25;   // Minimum body push on last closed 5m candle
$MIN_5M_RVOL         = 1.50;   // Fresh volume stepping in on 5m
$MIN_BOOK_RATIO      = 0.54;   // >= 54% Bids for LONG, >= 54% Asks for SHORT
$MAX_FUNDING_LONG    = 0.005;  // %/hr — skip overly crowded longs (squeeze risk)
$MIN_FUNDING_SHORT   = -0.005; // %/hr — skip overly crowded shorts (squeeze risk)
$TP_PCT              = 1.05;   // ~$500 net profit on $50K notional
$SL_PCT              = 0.70;   // ~$350 max loss on $50K notional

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
        'req'  => [
            'coin'      => 'BTC',
            'interval'  => $interval,
            'startTime' => $nowMs - $lookbackDays * 86400 * 1000,
            'endTime'   => $nowMs
        ]
    ]);
    if (!$c || count($c) < 3) return 'NEUTRAL';
    $closed = array_slice($c, 0, -1); // strictly closed candle
    $last   = $closed[count($closed) - 1];
    $closes = array_map(fn($x) => (float)$x['c'], $closed);
    $close  = (float)$last['c'];
    $open   = (float)$last['o'];
    $ema20  = lastVal(calcEMA($closes, min(20, count($closes))));

    if ($close > $open && $close >= $ema20) return 'BULLISH';
    if ($close < $open && $close <= $ema20) return 'BEARISH';
    return 'MIXED';
}

// ====== SINGLE SCAN RUN ======
$nowMs       = (int)(microtime(true) * 1000);
$btcRegime   = getBtcRegime($nowMs);
$btcDaily    = getBtcCloseBias('1d', 45, $nowMs);   // Last closed Daily (5:30 AM IST)
$btcWeekly   = getBtcCloseBias('1w', 180, $nowMs);  // Last closed Weekly (Mon 5:30 AM IST)

$prevOiState = file_exists($OI_FILE) ? (json_decode(file_get_contents($OI_FILE), true) ?: []) : [];
$newOiState  = [];
$prevRisk    = file_exists($RISK_FILE) ? (json_decode(file_get_contents($RISK_FILE), true) ?: []) : [];
$newRisk     = [];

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

// Higher-timeframe hard blocks for altcoins (PAXG & BTC exempt)
$blockAltLong  = ($btcWeekly === 'BEARISH' && $btcDaily === 'BEARISH');
$blockAltShort = ($btcWeekly === 'BULLISH' && $btcDaily === 'BULLISH');

$bestSetup = null;
foreach ($WATCHLIST as $coin) {
    if (!isset($ctxMap[$coin]) || !empty($newRisk[$coin]['isDelisted'])) continue;
    $ctx     = $ctxMap[$coin];
    $markPx  = (float)($ctx['markPx'] ?? 0);
    $prevPx  = (float)($ctx['prevDayPx'] ?? $markPx);
    $oiUsd   = (float)($ctx['openInterest'] ?? 0) * $markPx;
    $dayVol  = (float)($ctx['dayNtlVlm'] ?? 0);
    $funding = (float)($ctx['funding'] ?? 0) * 100; // % per hour
    $chg24h  = $prevPx > 0 ? (($markPx - $prevPx) / $prevPx) * 100 : 0.0;

    if ((($coin !== 'PAXG') && $dayVol < $MIN_24H_VOL_USD) || $oiUsd < $MIN_OI_USD) continue;
    $newOiState[$coin] = $oiUsd;
    if (abs($chg24h) >= $MAX_24H_MOVE_PCT) continue;

    $c5   = hlPost(['type' => 'candleSnapshot', 'req' => ['coin' => $coin, 'interval' => '5m',  'startTime' => $nowMs - 8 * 3600 * 1000, 'endTime' => $nowMs]]);
    $c15  = hlPost(['type' => 'candleSnapshot', 'req' => ['coin' => $coin, 'interval' => '15m', 'startTime' => $nowMs - 2 * 86400 * 1000, 'endTime' => $nowMs]]);
    $book = hlPost(['type' => 'l2Book', 'coin' => $coin]);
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

    // 15m trend, RSI & ATR Volatility check
    $closed15 = array_slice($c15, 0, -1);
    $closes15 = array_map(fn($x) => (float)$x['c'], $closed15);
    $ema20_15 = lastVal(calcEMA($closes15, 20));
    $rsi15    = calcRSI($closes15, 14);
    $last15   = lastVal($closes15);
    $atr15    = calcATR($closed15, 14);
    $atrPct   = $last15 > 0 ? ($atr15 / $last15) * 100 : 0.0;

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
    $oiNote     = $oiDeltaPct >= 0.20 ? 'Fresh Money (OI ↑)' : ($oiDeltaPct <= -0.20 ? 'Covering/Flush (OI ↓)' : 'Flat OI');

    $exemptHtf = ($coin === 'PAXG' || $coin === 'BTC');

    // LONG Early Ignition
    $isBull = (
        ($exemptHtf || ($btcRegime === 'BULLISH' && !$blockAltLong))
        && $pct5m >= $MIN_5M_CANDLE_PCT
        && $closePos >= 0.70
        && $rvol5m >= $MIN_5M_RVOL
        && $bidRatio >= $MIN_BOOK_RATIO
        && $last15 >= $ema20_15
        && $rsi15 >= 46 && $rsi15 <= 66
        && $funding <= $MAX_FUNDING_LONG
    );

    // SHORT Early Breakdown
    $isBear = (
        ($exemptHtf || ($btcRegime === 'BEARISH' && !$blockAltShort))
        && $pct5m <= -$MIN_5M_CANDLE_PCT
        && $closePos <= 0.30
        && $rvol5m >= $MIN_5M_RVOL
        && $askRatio >= $MIN_BOOK_RATIO
        && $last15 <= $ema20_15
        && $rsi15 >= 34 && $rsi15 <= 54
        && $funding >= $MIN_FUNDING_SHORT
    );

    if (!$isBull && !$isBear) {
        usleep(120000);
        continue;
    }

    $side     = $isBull ? 'LONG' : 'SHORT';
    $emoji    = $isBull ? '🚀' : '🔻';
    $bookSide = $isBull ? ('Bids ' . sprintf('%.0f%%', $bidRatio * 100)) : ('Asks ' . sprintf('%.0f%%', $askRatio * 100));
    $score    = ($rvol5m * 20) + (($isBull ? $bidRatio : $askRatio) * 30) + ($oiDeltaPct * 10);

    // Bonus/penalty note for BTC 1W/1D alignment
    $htfNote = "BTC 1W: <b>{$btcWeekly}</b> | 1D: <b>{$btcDaily}</b>";
    if ($isBull && $btcWeekly === 'BEARISH') $htfNote .= " (⚠️ Counter-Weekly — size cautiously)";
    if ($isBear && $btcWeekly === 'BULLISH') $htfNote .= " (⚠️ Counter-Weekly — size cautiously)";

    $entry = $isBull ? $bestBid : $bestAsk;
    $qty   = ($entry >= 1000) ? round($TARGET_NOTIONAL_USD / $entry, 4) : (($entry >= 10) ? round($TARGET_NOTIONAL_USD / $entry, 2) : floor($TARGET_NOTIONAL_USD / $entry));
    $tp    = $isBull ? $entry * (1 + $TP_PCT / 100) : $entry * (1 - $TP_PCT / 100);
    $sl    = $isBull ? $entry * (1 - $SL_PCT / 100) : $entry * (1 + $SL_PCT / 100);

    // Estimated Isolated Liquidation Price (~9.5% buffer for 10x after maint. margin)
    $liqDistPct = (100 / $LEVERAGE) - 0.5;
    $liqPx      = $isBull ? $entry * (1 - $liqDistPct / 100) : $entry * (1 + $liqDistPct / 100);

    // 15m ATR Noise Warning
    $atrNote = ($atrPct > $SL_PCT)
        ? "⚠️ <b>High Volatility:</b> 15m ATR (" . sprintf('%.2f%%', $atrPct) . ") &gt; SL ({$SL_PCT}%) — risk of wick-out"
        : "✅ Normal Volatility (15m ATR: " . sprintf('%.2f%%', $atrPct) . ")";

    $msg  = "{$emoji} <b>{$coin}-USDC — EARLY {$side} MOMENTUM</b>\n";
    $msg .= "BTC 15m: <b>{$btcRegime}</b> | 24h: <b>" . sprintf('%+.2f%%', $chg24h) . "</b>\n";
    $msg .= "{$htfNote}\n\n";
    $msg .= "• Entry (ALO, Isolated {$LEVERAGE}x): <code>$" . fmtPrice($entry) . "</code>\n";
    $msg .= "• Qty: <b>{$qty}</b> (Max \$50K / ~\$5K Margin)\n";
    $msg .= "• <b>TP (+{$TP_PCT}% ≈ +\$500):</b> <code>$" . fmtPrice($tp) . "</code>\n";
    $msg .= "• <b>SL (-{$SL_PCT}% ≈ -\$350):</b> <code>$" . fmtPrice($sl) . "</code>\n";
    $msg .= "• Est. Liq. Price (~{$liqDistPct}%): <code>$" . fmtPrice($liqPx) . "</code>\n\n";
    $msg .= "• 5m Push: <b>" . sprintf('%+.2f%%', $pct5m) . "</b> | RVOL: <b>" . sprintf('%.2fx', $rvol5m) . "</b>\n";
    $msg .= "• Book: <b>{$bookSide}</b> | OI: <b>" . sprintf('%+.2f%%', $oiDeltaPct) . "</b> ({$oiNote})\n";
    $msg .= "• Funding: <b>" . sprintf('%+.4f%%/hr', $funding) . "</b> | RSI 15m: <b>" . sprintf('%.1f', $rsi15) . "</b>\n";
    $msg .= "• {$atrNote}";

    if (!$bestSetup || $score > $bestSetup['score']) {
        $bestSetup = ['coin' => $coin, 'score' => $score, 'msg' => $msg];
    }
    usleep(120000);
}

file_put_contents($OI_FILE, json_encode($newOiState, JSON_PRETTY_PRINT));

if ($bestSetup) {
    sendTelegram($BOT_TOKEN, $CHAT_ID, $bestSetup['msg']);
} else {
    sendTelegram($BOT_TOKEN, $CHAT_ID, "ℹ️ <b>Two-Way Scan (v18)</b>\nBTC 15m: <b>{$btcRegime}</b> | 1W: <b>{$btcWeekly}</b> | 1D: <b>{$btcDaily}</b>\nNo clean early LONG or SHORT ignition right now.");
}
