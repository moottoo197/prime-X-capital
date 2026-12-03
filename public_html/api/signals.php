<?php
/**
 * User Trading Signals & Scheduling - Direct Supabase REST
 * Daily sessions in Pakistan Time (PKT):
 *   - Slot #1 (First Signal): 06:00 PM PKT (18:00, 1.67%)
 *   - Slot #2 (Second Signal): 08:00 PM PKT (20:00, 1.67%)
 *   - Slot #3 (Additional Signal): 09:30 PM PKT (21:30, $4.00 fixed USDT, separate from 30-day 2x plan)
 * Each session is valid for 15 minutes (or admin-configured duration).
 */
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/lib/signal_lifecycle.php';
require_once __DIR__ . '/lib/wallet_breakdown.php';
require_once __DIR__ . '/lib/signal_broadcast.php';
require_once __DIR__ . '/lib/additional_signals.php';

$supabase = getSupabaseClient();
if (!$supabase->isConfigured()) {
    sendError('SUPABASE_CONFIG_MISSING', 'Supabase REST client is not configured.', 503);
}

alphavest_archive_expired_signals($supabase);
try { $supabase->rpc('alphavest_cleanup_signals'); } catch (Throwable $e) {}

$user = getCurrentUser();
$userId = $user ? $user['id'] : null;

$walletBreakdown = $userId ? primex_compute_wallet_breakdown($supabase, (string)$userId) : [];
$totalBalance = (float)($walletBreakdown['total_assets_usdt'] ?? 0.0);
$spotBalance = (float)($walletBreakdown['spot_total_usdt'] ?? 0.0);
$futureBalance = (float)($walletBreakdown['future_total_usdt'] ?? 0.0);
$transferableSpot = (float)($walletBreakdown['transferable_spot_usdt'] ?? 0.0);
$referralBonus = (float)($walletBreakdown['referral_bonus_usdt'] ?? 0.0);
$depositBalance = (float)($walletBreakdown['deposit_balance_usdt'] ?? 0.0);
$depositBonus = (float)($walletBreakdown['deposit_bonus_usdt'] ?? 0.0);
$totalDeposited = (float)($walletBreakdown['funded_deposit_principal_usdt'] ?? 0.0);

$minReq = 100.0;
// Future balance is used for Trade & Signals. Referral bonus cannot be transferred to Future.
$eligibleCapital = round(max($totalDeposited, $depositBalance + $depositBonus), 2);
$isAdminOrVip = $user && in_array(strtoupper($user['role'] ?? ''), ['ADMIN', 'SUPER_ADMIN', 'VIP', 'FINANCE_MANAGER', 'KYC_MANAGER'], true);
$isEligible = ($futureBalance >= $minReq && $eligibleCapital >= $minReq) || $isAdminOrVip;
$requiresFutureTransfer = (!$isAdminOrVip && $futureBalance < $minReq && $transferableSpot >= $minReq);

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    sendError('METHOD_NOT_ALLOWED', 'GET method required', 405);
}

$timezoneName = 'Asia/Karachi';
$tz = new DateTimeZone('Asia/Karachi');
$now = new DateTime('now', $tz);
$nowTs = $now->getTimestamp();
$today = $now->format('Y-m-d');
$minute = ((int)$now->format('H') * 60) + (int)$now->format('i');
$activeSlot = null;
if ($minute >= 18 * 60) $activeSlot = 1;
if ($minute >= 20 * 60) $activeSlot = 2;
if ($minute >= (21 * 60 + 30)) $activeSlot = 3;

$allSignals = primex_ensure_daily_and_additional_signals($supabase, false);
primex_promote_due_signals($supabase, $allSignals);
foreach ($allSignals as &$dailyDisplaySignal) {
    $sid = (string)($dailyDisplaySignal['id'] ?? '');
    $dSlot = (int)($dailyDisplaySignal['daily_slot'] ?? 0);
    if (in_array($dSlot, [1, 2], true) && strpos($sid, 'sig_test_') !== 0) {
        $dailyDisplaySignal['profit_percentage'] = 1.67;
    } elseif (($dSlot === 3 || strpos($sid, 'sig_add_') === 0) && strpos($sid, 'sig_test_') !== 0) {
        $dailyDisplaySignal['profit_percentage'] = 0;
        $dailyDisplaySignal['reward_usdt'] = 4.00;
        $dailyDisplaySignal['is_additional'] = true;
    }
}
unset($dailyDisplaySignal);

$executedMap = [];
$userExecutions = [];
$userSignalProfitTotal = 0.0;
$executedSignalItems = [];
if ($userId) {
    $executionBatch = $supabase->selectMany([
        'executions' => [
            'table' => 'user_signal_executions',
            'params' => ['user_id' => "eq.{$userId}", 'order' => 'executed_at.desc', 'limit' => '500']
        ],
        'ledger' => [
            'table' => 'ledger_entries',
            'params' => ['user_id' => "eq.{$userId}", 'entry_type' => 'eq.TRADE_PNL', 'order' => 'created_at.desc', 'limit' => '500']
        ]
    ]);
    $exRes = $executionBatch['executions'] ?? ['success'=>false];
    if ($exRes['success'] && is_array($exRes['data'])) {
        foreach ($exRes['data'] as $ex) {
            if (!empty($ex['signal_id'])) {
                $executionSignalId = (string)$ex['signal_id'];
                if (strpos($executionSignalId, 'sig_test_') === 0) continue;
                $executedMap[$executionSignalId] = $ex;
                $executedSignalItems[] = [
                    'signal_id' => $executionSignalId,
                    'executed_at' => (string)($ex['executed_at'] ?? $ex['created_at'] ?? ''),
                ];
                $userExecutions[] = $ex;
            }
        }
    }
    $ledgerRes = $executionBatch['ledger'] ?? ['success'=>false];
    if ($ledgerRes['success'] && is_array($ledgerRes['data'])) {
        foreach ($ledgerRes['data'] as $entry) {
            $userSignalProfitTotal += max(0.0, (float)($entry['amount'] ?? 0));
            $ref = (string)($entry['reference_id'] ?? '');
            $desc = (string)($entry['description'] ?? '');
            if (strpos($ref, 'sig_exec_') === 0 && preg_match('/signal\s+([^\s)]+)/i', $desc, $m)) {
                $signalRef = $m[1];
                if (strpos($signalRef, 'sig_test_') === 0) continue;
                if (!isset($executedMap[$signalRef])) {
                    $marker = ['signal_id'=>$signalRef,'profit_amount'=>(float)($entry['amount'] ?? 0),'executed_at'=>$entry['created_at'] ?? null];
                    $executedMap[$signalRef] = $marker;
                    $executedSignalItems[] = [
                        'signal_id' => $signalRef,
                        'executed_at' => (string)($entry['created_at'] ?? ''),
                    ];
                    $userExecutions[] = $marker;
                }
            }
        }
    }
}

$additionalStatus = $userId
    ? primex_get_additional_signal_status($supabase, (string)$userId, $executedSignalItems)
    : primex_summarize_additional_signal_record(['grants' => [], 'usages' => []], []);
$additionalRemaining = (int)($additionalStatus['remaining'] ?? 0);
$additionalCanToday = !empty($additionalStatus['can_use_today']);

$tzLabel = $now->format('T');
if ($tzLabel === 'GMT') $tzLabel = 'UTC';
$liveSignals = [];
$liveDailyCount = 0;

foreach ($allSignals as $s) {
    $sigId = trim((string)($s['id'] ?? ''));
    if ($sigId === '') continue;
    $isTesting = strpos($sigId, 'sig_test_') === 0
        || filter_var($s['is_testing'] ?? false, FILTER_VALIDATE_BOOLEAN)
        || filter_var($s['no_profit'] ?? false, FILTER_VALIDATE_BOOLEAN);
    if (!$isTesting && isset($executedMap[$sigId])) continue;
    $status = strtoupper((string)($s['status'] ?? 'PUBLISHED'));
    if (!in_array($status, ['PUBLISHED', 'ACTIVE', 'SCHEDULED'], true)) continue;
    $slot = (int)($s['daily_slot'] ?? 0);
    $isAdditional = (!$isTesting) && ($slot === 3 || strpos($sigId, 'sig_add_') === 0);

    // Additional Signals are unlocked by $300+ deposit or referral tiers, capped at 1 per PKT day
    if ($isAdditional && ($additionalRemaining <= 0 || !$additionalCanToday) && !$isAdminOrVip) {
        continue;
    }

    if (in_array($slot, [1, 2, 3], true) && !$isTesting) {
        $hour = $slot === 3 ? 21 : ($slot === 2 ? 20 : 18);
        $minSlot = $slot === 3 ? 30 : 0;
        $sessionStart = new DateTime($today . sprintf(' %02d:%02d:00', $hour, $minSlot), $tz);
        $storedStart = (string)($s['scheduled_at'] ?? $s['published_at'] ?? '');
        if ($storedStart !== '') {
            try {
                $storedStartDt = new DateTime($storedStart, new DateTimeZone('UTC'));
                if (abs($storedStartDt->getTimestamp() - $sessionStart->getTimestamp()) > 60) continue;
                $published = $storedStartDt;
            } catch (Throwable $e) {
                continue;
            }
        } elseif (strpos($sigId, 'sig_daily_' . str_replace('-', '', $today) . '_') !== 0 && strpos($sigId, 'sig_add_' . str_replace('-', '', $today) . '_') !== 0) {
            continue;
        } else {
            $published = clone $sessionStart;
        }
        try {
            $expires = !empty($s['expires_at'])
                ? new DateTime((string)$s['expires_at'], new DateTimeZone('UTC'))
                : (clone $published)->modify('+' . max(1, (int)($s['duration_minutes'] ?? 15)) . ' minutes');
        } catch (Throwable $e) {
            $expires = (clone $published)->modify('+' . max(1, (int)($s['duration_minutes'] ?? 15)) . ' minutes');
        }
        if ($nowTs < $published->getTimestamp() || $nowTs >= $expires->getTimestamp()) continue;
        $activeSlot = $slot;
        $timeLeft = max(0, $expires->getTimestamp() - $nowTs);
        if ($isAdditional) {
            $label = 'Additional Signal';
            $schedule = 'LIVE';
        } else {
            $label = 'Daily Signal #' . $slot;
            $schedule = 'LIVE';
        }
    } else {
        $rawStart = (string)($s['published_at'] ?? $s['scheduled_at'] ?? '');
        if ($rawStart === '') continue;
        try { $published = new DateTime($rawStart, new DateTimeZone('UTC')); } catch (Throwable $e) { continue; }
        try { $expires = !empty($s['expires_at']) ? new DateTime((string)$s['expires_at'], new DateTimeZone('UTC')) : (clone $published)->modify('+15 minutes'); } catch (Throwable $e) { $expires = (clone $published)->modify('+15 minutes'); }
        if ($nowTs < $published->getTimestamp() || $nowTs >= $expires->getTimestamp()) continue;
        $timeLeft = max(0, $expires->getTimestamp() - $nowTs);
        $label = $isTesting ? 'Testing Signal • No Profit' : 'Manual Signal';
        $schedule = $published->setTimezone($tz)->format('Y-m-d h:i A T');
    }

    if (!$isAdditional && !$isTesting) {
        $liveDailyCount++;
    }

    $canExec = $isAdditional ? ($additionalRemaining > 0 && $additionalCanToday && !$isTesting) : ($isEligible && !$isTesting);
    $liveSignals[] = array_merge($s, [
        'status' => 'PUBLISHED',
        'is_live' => true,
        'is_expired' => false,
        'is_scheduled' => false,
        'is_executed' => false,
        'user_executed' => false,
        'has_used' => false,
        'can_execute' => $canExec,
        'visible_to_user' => true,
        'is_testing' => $isTesting,
        'no_profit' => $isTesting,
        'is_additional' => $isAdditional,
        'reward_usdt' => $isAdditional ? 4.00 : 0.0,
        'profit_percentage' => ($isTesting || $isAdditional) ? 0 : (float)($s['profit_percentage'] ?? 1.67),
        'time_left_seconds' => $timeLeft,
        'time_until_start_seconds' => 0,
        'published_at' => $published->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
        'expires_at' => $expires->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
        'schedule_time' => $schedule,
        'slot_label' => $label,
        'timezone_label' => 'PKT'
    ]);
}

if (!empty($allSignals)) {
    primex_schedule_signal_live_broadcast($supabase, $allSignals);
}

sendSuccess([
    'signals' => $liveSignals,
    'eligible' => $isEligible,
    'is_eligible' => $isEligible,
    'requires_future_transfer' => $requiresFutureTransfer,
    'min_deposit_required' => $minReq,
    'user_balance' => $totalBalance,
    'future_balance_usdt' => $futureBalance,
    'spot_balance_usdt' => $spotBalance,
    'transferable_spot_usdt' => $transferableSpot,
    'referral_bonus_usdt' => $referralBonus,
    'user_deposited' => $totalDeposited,
    'today_signals_count' => $liveDailyCount,
    'daily_limit' => 2,
    'additional_signals' => $additionalStatus,
    'user_executions' => $userExecutions,
    'signal_profit_total' => round($userSignalProfitTotal, 2),
    'runtime_mode' => 'LIVE',
    'schedule' => [
        'duration_minutes' => !empty($liveSignals[0]['duration_minutes']) ? (int)$liveSignals[0]['duration_minutes'] : 15,
        'active_slot' => $activeSlot,
        'date' => $today
    ]
], 'Active quantitative trading signals loaded');
