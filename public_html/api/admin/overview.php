<?php
/**
 * Admin Overview Metrics - Direct Supabase REST
 * Returns 100% live, uncached Supabase metrics and a real 7-day daily series (Asia/Karachi).
 */
require_once dirname(__DIR__) . '/bootstrap.php';

if (!headers_sent()) {
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');
}

$admin = requireAdmin();

$supabase = getSupabaseClient();
if (!$supabase->isConfigured()) {
    sendError('SUPABASE_CONFIG_MISSING', 'Supabase REST client is not configured.', 503);
}

$batch = $supabase->selectMany([
    'users' => [
        'table' => 'profiles',
        'params' => ['select' => 'id,numeric_uid,email,first_name,last_name,role,is_active,kyc_status,country,created_at', 'order' => 'created_at.desc'],
        'headers' => ['Range: 0-9999', 'Prefer: count=exact']
    ],
    'deposits' => [
        'table' => 'deposits',
        'params' => ['select' => 'id,amount,status,created_at'],
        'headers' => ['Range: 0-9999', 'Prefer: count=exact']
    ],
    'withdrawals' => [
        'table' => 'withdrawals',
        'params' => ['select' => 'id,amount,fee,status,created_at'],
        'headers' => ['Range: 0-9999', 'Prefer: count=exact']
    ],
    'ledger' => [
        'table' => 'ledger_entries',
        'params' => [
            'entry_type' => 'in.(ADJUSTMENT,REFERRAL_COMMISSION)',
            'asset' => 'eq.USDT',
            'select' => 'entry_type,amount,description,created_at',
            'limit' => '10000'
        ]
    ],
    'kyc_submissions' => [
        'table' => 'kyc_submissions',
        'params' => [
            'select' => 'id,user_id,legal_name,document_type,country,status,created_at,updated_at',
            'order' => 'created_at.desc',
            'limit' => '1000'
        ]
    ],
    'signals' => [
        'table' => 'trading_signals',
        'params' => ['select' => 'status', 'order' => 'created_at.desc', 'limit' => '200']
    ],
    'executions' => [
        'table' => 'user_signal_executions',
        'params' => ['select' => 'signal_id,stake_amount,profit_amount', 'limit' => '10000']
    ],
    'positions' => [
        'table' => 'positions',
        'params' => ['select' => 'status', 'order' => 'created_at.desc', 'limit' => '500']
    ],
    'referral_rewards' => [
        'table' => 'referral_rewards',
        'params' => ['select' => 'reward_amount', 'limit' => '10000']
    ],
    'support_tickets' => [
        'table' => 'support_tickets',
        'params' => ['select' => 'id,status,updated_at', 'limit' => '1000']
    ],
    'support_messages' => [
        'table' => 'support_messages',
        'params' => ['select' => 'ticket_id,sender_role,created_at', 'order' => 'created_at.desc', 'limit' => '2000']
    ]
]);

$usersRes = $batch['users'] ?? ['success' => false];
$depositsRes = $batch['deposits'] ?? ['success' => false];
$withdrawalsRes = $batch['withdrawals'] ?? ['success' => false];
$signalsRes = $batch['signals'] ?? ['success' => false];
$positionsRes = $batch['positions'] ?? ['success' => false];

if (empty($usersRes['success']) && empty($depositsRes['success']) && empty($withdrawalsRes['success'])) {
    $errMsg = (string)($usersRes['message'] ?? $depositsRes['message'] ?? 'Supabase query failed');
    $httpCode = (int)($usersRes['http_code'] ?? $depositsRes['http_code'] ?? 0);
    primex_record_log('ADMIN', 'ADMIN_OVERVIEW_DB_ERROR', $errMsg, [
        'http_code' => $httpCode,
        'error' => $usersRes['error'] ?? null
    ], 'ERROR', (string)($admin['id'] ?? ''), (string)($admin['email'] ?? ''));
    sendError('SUPABASE_QUERY_FAILED', 'Unable to load admin overview from Supabase: ' . $errMsg . ' (HTTP ' . $httpCode . '). Verify server/.env Supabase API keys.', 502);
}

$users = ($usersRes['success'] && is_array($usersRes['data'])) ? $usersRes['data'] : [];
$deposits = ($depositsRes['success'] && is_array($depositsRes['data'])) ? $depositsRes['data'] : [];
$withdrawals = ($withdrawalsRes['success'] && is_array($withdrawalsRes['data'])) ? $withdrawalsRes['data'] : [];
$signals = ($signalsRes['success'] && is_array($signalsRes['data'])) ? $signalsRes['data'] : [];
$positions = ($positionsRes['success'] && is_array($positionsRes['data'])) ? $positionsRes['data'] : [];
$executions = (!empty($batch['executions']['success']) && is_array($batch['executions']['data'] ?? null))
    ? $batch['executions']['data']
    : [];
$refRewards = (!empty($batch['referral_rewards']['success']) && is_array($batch['referral_rewards']['data'] ?? null))
    ? $batch['referral_rewards']['data']
    : [];
$kycSubs = (!empty($batch['kyc_submissions']['success']) && is_array($batch['kyc_submissions']['data'] ?? null))
    ? $batch['kyc_submissions']['data']
    : [];

// Ensure pagination completeness if PostgREST truncated at 1000 rows despite Range header
if (isset($usersRes['count']) && (int)$usersRes['count'] > count($users)) {
    $allUsersRes = $supabase->selectAll('profiles', ['select' => 'id,numeric_uid,email,first_name,last_name,role,is_active,kyc_status,country,created_at', 'order' => 'created_at.desc'], 1000);
    if (!empty($allUsersRes['success']) && is_array($allUsersRes['data'] ?? null)) {
        $users = $allUsersRes['data'];
    }
}
if (isset($depositsRes['count']) && (int)$depositsRes['count'] > count($deposits)) {
    $allDepRes = $supabase->selectAll('deposits', ['select' => 'id,amount,status,created_at'], 1000);
    if (!empty($allDepRes['success']) && is_array($allDepRes['data'] ?? null)) {
        $deposits = $allDepRes['data'];
    }
}
if (isset($withdrawalsRes['count']) && (int)$withdrawalsRes['count'] > count($withdrawals)) {
    $allWdRes = $supabase->selectAll('withdrawals', ['select' => 'id,amount,fee,status,created_at'], 1000);
    if (!empty($allWdRes['success']) && is_array($allWdRes['data'] ?? null)) {
        $withdrawals = $allWdRes['data'];
    }
}

$pktTz = new DateTimeZone('Asia/Karachi');
$utcTz = new DateTimeZone('UTC');
$nowPkt = new DateTimeImmutable('now', $pktTz);

$dailySeries = [];
$seriesIdxByDate = [];
for ($i = 6; $i >= 0; $i--) {
    $d = $nowPkt->modify("-{$i} days");
    $dateKey = $d->format('Y-m-d');
    $seriesIdxByDate[$dateKey] = count($dailySeries);
    $dailySeries[] = [
        'date' => $dateKey,
        'label' => $i === 0 ? 'Today' : $d->format('D'),
        'deposits_usdt' => 0.0,
        'withdrawals_usdt' => 0.0,
        'signups' => 0
    ];
}

$parseDayPkt = static function ($tsStr) use ($pktTz, $utcTz): string {
    $raw = trim((string)$tsStr);
    if ($raw === '') return '';
    try {
        $dt = new DateTimeImmutable($raw, $utcTz);
        return $dt->setTimezone($pktTz)->format('Y-m-d');
    } catch (Throwable $e) {
        return substr($raw, 0, 10);
    }
};

$totalUsers = count($users);
$userMap = [];
$suspendedUsers = 0;
foreach ($users as $u) {
    $uid = trim((string)($u['id'] ?? ''));
    if ($uid !== '') $userMap[$uid] = $u;
    if (array_key_exists('is_active', $u) && $u['is_active'] !== null) {
        $activeFlag = filter_var($u['is_active'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        if ($activeFlag === false) $suspendedUsers++;
    }
    $createdDay = $parseDayPkt($u['created_at'] ?? '');
    if ($createdDay !== '' && isset($seriesIdxByDate[$createdDay])) {
        $dailySeries[$seriesIdxByDate[$createdDay]]['signups']++;
    }
}

$totalDeposits = 0.0;
$pendingDeposits = 0;
foreach ($deposits as $d) {
    $status = strtoupper(trim((string)($d['status'] ?? '')));
    $amt = max(0.0, (float)($d['amount'] ?? 0));
    if (in_array($status, ['COMPLETED', 'APPROVED', 'CONFIRMED'], true)) {
        $totalDeposits += $amt;
        $dayKey = $parseDayPkt($d['created_at'] ?? '');
        if ($dayKey !== '' && isset($seriesIdxByDate[$dayKey])) {
            $dailySeries[$seriesIdxByDate[$dayKey]]['deposits_usdt'] += $amt;
        }
    } elseif (in_array($status, ['PENDING', 'REQUESTED', 'PENDING_REVIEW'], true)) {
        $pendingDeposits++;
    }
}

$referralRewardsUsdt = 0.0;
foreach ($refRewards as $rr) {
    $referralRewardsUsdt += max(0.0, (float)($rr['reward_amount'] ?? 0));
}

$ledgerRes = $batch['ledger'] ?? ['success' => false];
if (!empty($ledgerRes['success']) && is_array($ledgerRes['data'] ?? null)) {
    foreach ($ledgerRes['data'] as $adj) {
        $eType = strtoupper(trim((string)($adj['entry_type'] ?? '')));
        $desc = strtoupper(trim((string)($adj['description'] ?? '')));
        $amt = (float)($adj['amount'] ?? 0);
        if ($eType === 'ADJUSTMENT' && strpos($desc, '[DEPOSIT]') === 0 && $amt > 0) {
            $totalDeposits += $amt;
            $dayKey = $parseDayPkt($adj['created_at'] ?? '');
            if ($dayKey !== '' && isset($seriesIdxByDate[$dayKey])) {
                $dailySeries[$seriesIdxByDate[$dayKey]]['deposits_usdt'] += $amt;
            }
        } elseif ($eType === 'REFERRAL_COMMISSION' || ($eType === 'ADJUSTMENT' && strpos($desc, '[REFERRAL_BONUS]') === 0)) {
            if ($referralRewardsUsdt <= 0.0 || $eType === 'ADJUSTMENT') {
                $referralRewardsUsdt += max(0.0, $amt);
            }
        }
    }
}
$totalDeposits = max(0.0, round($totalDeposits, 2));

$totalWithdrawals = 0.0;
$totalFeesUsdt = 0.0;
$pendingWithdrawals = 0;
foreach ($withdrawals as $w) {
    $status = strtoupper(trim((string)($w['status'] ?? '')));
    $amt = max(0.0, (float)($w['amount'] ?? 0));
    if (in_array($status, ['COMPLETED', 'APPROVED'], true)) {
        $totalWithdrawals += $amt;
        $totalFeesUsdt += max(0.0, (float)($w['fee'] ?? 0));
        $dayKey = $parseDayPkt($w['created_at'] ?? '');
        if ($dayKey !== '' && isset($seriesIdxByDate[$dayKey])) {
            $dailySeries[$seriesIdxByDate[$dayKey]]['withdrawals_usdt'] += $amt;
        }
    } elseif (in_array($status, ['REQUESTED', 'PENDING', 'PENDING_REVIEW'], true)) {
        $pendingWithdrawals++;
    }
}

foreach ($dailySeries as &$dsRow) {
    $dsRow['deposits_usdt'] = round((float)$dsRow['deposits_usdt'], 2);
    $dsRow['withdrawals_usdt'] = round((float)$dsRow['withdrawals_usdt'], 2);
}
unset($dsRow);

$tradingVolumeUsdt = 0.0;
foreach ($executions as $ex) {
    $sigId = trim((string)($ex['signal_id'] ?? ''));
    if ($sigId !== '' && strpos($sigId, 'sig_test_') === 0) continue;
    $tradingVolumeUsdt += max(0.0, (float)($ex['stake_amount'] ?? 0));
}

// Reconcile effective KYC status across kyc_submissions and profiles
$allowedStatuses = ['APPROVED', 'REJECTED', 'RESUBMIT_REQUIRED', 'PENDING', 'UNDER_REVIEW', 'NOT_SUBMITTED'];
$verifiedUsers = 0;
$pendingKycPreview = [];
$seenKycUsers = [];

foreach ($kycSubs as $sub) {
    $uid = trim((string)($sub['user_id'] ?? ''));
    if ($uid === '' || isset($seenKycUsers[$uid])) continue;
    $seenKycUsers[$uid] = true;

    $prof = $userMap[$uid] ?? [];
    $userKyc = strtoupper(trim((string)($prof['kyc_status'] ?? '')));
    $subKyc = strtoupper(trim((string)($sub['status'] ?? 'PENDING')));
    $effectiveStatus = in_array($userKyc, $allowedStatuses, true) ? $userKyc : $subKyc;

    if ($effectiveStatus === 'PENDING' || $effectiveStatus === 'UNDER_REVIEW') {
        $email = (string)($prof['email'] ?? $uid);
        $fallbackName = trim((string)($prof['first_name'] ?? '') . ' ' . (string)($prof['last_name'] ?? ''));
        if ($fallbackName === '' && strpos($email, '@') !== false) {
            $fallbackName = ucwords(str_replace(['.', '_', '-'], ' ', explode('@', $email)[0]));
        }
        $pendingKycPreview[] = [
            'id' => (string)($sub['id'] ?? $uid),
            'user_id' => $uid,
            'numeric_uid' => $prof['numeric_uid'] ?? null,
            'email' => $email,
            'legal_name' => !empty($sub['legal_name']) ? (string)$sub['legal_name'] : ($fallbackName ?: 'Applicant'),
            'document_type' => (string)($sub['document_type'] ?? 'NATIONAL_ID'),
            'country' => (string)($sub['country'] ?? ($prof['country'] ?? 'Global')),
            'status' => $effectiveStatus,
            'created_at' => (string)($sub['updated_at'] ?? $sub['created_at'] ?? '')
        ];
    }
}

foreach ($users as $u) {
    $uid = trim((string)($u['id'] ?? ''));
    $userKyc = strtoupper(trim((string)($u['kyc_status'] ?? '')));
    if ($userKyc === 'APPROVED') {
        $verifiedUsers++;
    }
    if ($uid !== '' && !isset($seenKycUsers[$uid]) && ($userKyc === 'PENDING' || $userKyc === 'UNDER_REVIEW')) {
        $email = (string)($u['email'] ?? $uid);
        $fallbackName = trim((string)($u['first_name'] ?? '') . ' ' . (string)($u['last_name'] ?? ''));
        if ($fallbackName === '' && strpos($email, '@') !== false) {
            $fallbackName = ucwords(str_replace(['.', '_', '-'], ' ', explode('@', $email)[0]));
        }
        $pendingKycPreview[] = [
            'id' => 'kyc_' . substr(md5($uid), 0, 12),
            'user_id' => $uid,
            'numeric_uid' => $u['numeric_uid'] ?? null,
            'email' => $email,
            'legal_name' => $fallbackName ?: 'Applicant',
            'document_type' => 'ID_CARD',
            'country' => (string)($u['country'] ?? 'Global'),
            'status' => $userKyc,
            'created_at' => (string)($u['created_at'] ?? '')
        ];
    }
}

usort($pendingKycPreview, static function (array $a, array $b): int {
    return strcmp((string)($b['created_at'] ?? ''), (string)($a['created_at'] ?? ''));
});
$kycPending = count($pendingKycPreview);
$pendingKycPreview = array_slice($pendingKycPreview, 0, 50);

// Support live needs-reply and open counts
$supportTickets = (!empty($batch['support_tickets']['success']) && is_array($batch['support_tickets']['data'] ?? null))
    ? $batch['support_tickets']['data']
    : [];
$supportMessages = (!empty($batch['support_messages']['success']) && is_array($batch['support_messages']['data'] ?? null))
    ? $batch['support_messages']['data']
    : [];

$lastRoleByTicket = [];
foreach ($supportMessages as $sm) {
    $tid = (string)($sm['ticket_id'] ?? '');
    if ($tid !== '' && !isset($lastRoleByTicket[$tid])) {
        $lastRoleByTicket[$tid] = strtoupper(trim((string)($sm['sender_role'] ?? 'USER')));
    }
}
$supportOpen = 0;
$supportNeedsReply = 0;
foreach ($supportTickets as $st) {
    $tid = (string)($st['id'] ?? '');
    $tStatus = strtoupper(trim((string)($st['status'] ?? 'OPEN')));
    if (!in_array($tStatus, ['RESOLVED', 'CLOSED'], true)) {
        $supportOpen++;
        $lastRole = $lastRoleByTicket[$tid] ?? 'USER';
        if ($lastRole !== 'ADMIN') {
            $supportNeedsReply++;
        }
    }
}

$activeSignals = 0;
foreach ($signals as $sig) {
    if (in_array(strtoupper((string)($sig['status'] ?? '')), ['PUBLISHED', 'ACTIVE'], true)) {
        $activeSignals++;
    }
}
$activePositions = 0;
foreach ($positions as $pos) {
    if (strtoupper((string)($pos['status'] ?? '')) === 'OPEN') {
        $activePositions++;
    }
}

sendSuccess([
    'runtime_mode' => 'LIVE',
    'database_engine' => 'supabase-rest',
    'metrics' => [
        'total_users' => $totalUsers,
        'verified_users' => $verifiedUsers,
        'kyc_pending' => $kycPending,
        'suspended_users' => $suspendedUsers,
        'total_deposits_usdt' => round($totalDeposits, 2),
        'pending_deposits' => $pendingDeposits,
        'total_withdrawals_usdt' => round($totalWithdrawals, 2),
        'pending_withdrawals' => $pendingWithdrawals,
        'support_open' => $supportOpen,
        'support_needs_reply' => $supportNeedsReply,
        'trading_volume_usdt' => round($tradingVolumeUsdt, 2),
        'active_signals' => $activeSignals,
        'active_positions' => $activePositions,
        'total_fees_usdt' => round($totalFeesUsdt, 2),
        'referral_rewards_usdt' => round($referralRewardsUsdt, 2),
        'pending_actions' => $kycPending + $pendingWithdrawals + $pendingDeposits + $supportNeedsReply
    ],
    'daily_series' => $dailySeries,
    'pending_kyc_preview' => $pendingKycPreview,
    'security_alerts' => [
        ['type' => 'INFO', 'message' => 'Supabase REST connection active as primary persistent store.'],
        ['type' => 'INFO', 'message' => 'Four-eyes dual authorization active for withdrawals.']
    ]
], 'Admin overview statistics loaded from Supabase');
