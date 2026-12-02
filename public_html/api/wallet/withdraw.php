<?php
/**
 * User Withdrawal Request - Direct Supabase REST
 */
require_once dirname(__DIR__) . '/bootstrap.php';
require_once dirname(__DIR__) . '/lib/auth_tokens.php';
require_once dirname(__DIR__) . '/lib/mailer.php';
require_once dirname(__DIR__) . '/lib/email_templates.php';
require_once dirname(__DIR__) . '/lib/withdrawal_policy.php';

$user = requireAuth();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    sendError('METHOD_NOT_ALLOWED', 'POST method required', 405);
}

$input = getJsonBody();
$amount = round((float)($input['amount'] ?? 0), 2);
$asset = strtoupper(trim($input['asset'] ?? 'USDT'));
$network = strtoupper(trim($input['network'] ?? 'TRC20'));
$destination = trim($input['destination_address'] ?? $input['destination'] ?? '');
$withdrawalPin = trim($input['withdrawal_pin'] ?? $input['fund_password'] ?? $input['pin'] ?? '');

if ($amount < 3) {
    sendError('MIN_WITHDRAWAL', 'Minimum withdrawal amount is 3 USDT');
}

if (empty($destination)) {
    sendError('MISSING_DESTINATION', 'Destination blockchain address is required');
}

if (empty($withdrawalPin) || !preg_match('/^\d{6}$/', $withdrawalPin)) {
    sendError('INVALID_PIN', 'A 6-digit fund withdrawal PIN is required to authorize withdrawals');
}

$supabase = getSupabaseClient();
if (!$supabase->isConfigured()) {
    sendError('SUPABASE_CONFIG_MISSING', 'Supabase REST client is not configured.', 503);
}

// Check PIN (fail closed if profile query fails)
checkWithdrawalPinRateLimit((string)$user['id']);
$profRes = $supabase->select('profiles', ['id' => "eq.{$user['id']}", 'limit' => '1']);
if (!$profRes['success'] || empty($profRes['data'][0])) {
    sendError('PROFILE_LOOKUP_FAILED', 'Unable to verify withdrawal PIN right now. Please try again.', 502);
}
$prof = $profRes['data'][0];
$profEmail = strtolower(trim((string)($prof['email'] ?? ($user['email'] ?? ''))));

$storedPin = (string)($prof['withdrawal_pin'] ?? '');
$storedHash = (string)($prof['withdrawal_pin_hash'] ?? '');
if ($storedHash === '') {
    $storedHash = primex_get_user_pin_hash((string)$user['id'], $profEmail);
}

$pinMatches = false;
if ($storedHash !== '' && password_verify($withdrawalPin, $storedHash)) {
    $pinMatches = true;
} elseif ($storedPin !== '' && hash_equals($storedPin, $withdrawalPin)) {
    $pinMatches = true;
} elseif ($storedPin === '' && $storedHash === '') {
    $newPinHash = password_hash($withdrawalPin, PASSWORD_BCRYPT);
    primex_save_user_pin_hash((string)$user['id'], $newPinHash, $profEmail);
    $initPinRes = $supabase->update('profiles', [
        'withdrawal_pin' => null,
        'withdrawal_pin_hash' => $newPinHash,
        'updated_at' => gmdate('Y-m-d H:i:s')
    ], ['id' => "eq.{$user['id']}"]);
    if (empty($initPinRes['success'])) {
        $errMsg = strtolower((string)($initPinRes['message'] ?? ''));
        if (strpos($errMsg, 'withdrawal_pin') === false) {
            sendError('PIN_UPDATE_FAILED', 'Unable to initialize withdrawal PIN. Please try again.', 502);
        }
    }
    $pinMatches = true;
}

if (!$pinMatches) {
    recordWithdrawalPinFailure((string)$user['id']);
    sendError('INVALID_PIN', 'Incorrect 6-digit fund withdrawal PIN');
}

clearWithdrawalPinFailures((string)$user['id']);
if ($storedPin !== '') {
    $migratedHash = password_hash($withdrawalPin, PASSWORD_BCRYPT);
    primex_save_user_pin_hash((string)$user['id'], $migratedHash, $profEmail);
    @$supabase->update('profiles', [
        'withdrawal_pin' => null,
        'withdrawal_pin_hash' => $migratedHash,
        'updated_at' => gmdate('Y-m-d H:i:s')
    ], ['id' => "eq.{$user['id']}"]);
} elseif ($storedHash !== '') {
    primex_save_user_pin_hash((string)$user['id'], $storedHash, $profEmail);
}

$idempotencyKey = trim((string)($input['idempotency_key'] ?? ($_SERVER['HTTP_X_IDEMPOTENCY_KEY'] ?? '')));
if ($idempotencyKey === '') {
    sendError('IDEMPOTENCY_KEY_REQUIRED', 'Please submit the withdrawal once using the current button.');
}

// Compute withdrawal fee strictly server-side from user deposit/bonus/30-day policy
$policy = primex_compute_withdrawal_policy($supabase, (string)$user['id'], $amount);
$fee = round((float)($policy['fee_amount'] ?? 0.0), 2);
$withId = 'with_' . bin2hex(random_bytes(8));

$rpc = $supabase->rpc('submit_withdrawal_once', [
    'p_user_id' => (string)$user['id'],
    'p_idempotency_key' => $idempotencyKey,
    'p_withdrawal_id' => $withId,
    'p_asset' => $asset,
    'p_network' => $network,
    'p_destination' => $destination,
    'p_amount' => $amount,
    'p_fee' => $fee
]);

if (!$rpc['success']) {
    $msg = (string)($rpc['message'] ?? $rpc['error'] ?? 'Withdrawal processing failed.');
    if (stripos($msg, 'INSUFFICIENT_FUNDS') !== false) {
        sendError('INSUFFICIENT_FUNDS', 'Insufficient available balance in Funding Wallet.', 400);
    }
    sendError('WITHDRAWAL_SUBMIT_FAILED', $msg, 502);
}

$result = $rpc['data'];
if (is_array($result) && isset($result[0]) && is_array($result[0])) $result = $result[0];
if (!is_array($result)) $result = [];
if (($result['success'] ?? false) === false) {
    sendError((string)($result['error_code'] ?? 'WITHDRAWAL_SUBMIT_FAILED'), (string)($result['message'] ?? 'Withdrawal request failed.'), 400);
}

$alreadyProcessed = !empty($result['already_processed']);
$finalWithdrawalId = (string)($result['withdrawal_id'] ?? $withId);
$finalAmount = (float)($result['amount'] ?? $amount);
$finalFee = (float)($result['fee'] ?? $fee);
$finalNet = (float)($result['net_amount'] ?? max(0, $amount - $fee));

if (!$alreadyProcessed) {
    if (!empty($policy['is_early_withdrawal'])) {
        try {
            $supabase->update('withdrawals', [
                'early_deduction' => $finalFee,
                'is_early_withdrawal' => true
            ], ['id' => 'eq.' . $finalWithdrawalId]);
        } catch (Throwable $e) {}
    }

    $recipientEmail = trim((string)($prof['email'] ?? $user['email'] ?? ''));
    if ($recipientEmail !== '' && filter_var($recipientEmail, FILTER_VALIDATE_EMAIL)) {
        try {
            $recipientName = trim((string)($prof['first_name'] ?? $user['first_name'] ?? ''));
            $tpl = primex_email_template_withdrawal_requested(
                $recipientName,
                $finalAmount,
                $finalFee,
                $finalNet,
                $asset,
                $network,
                $destination,
                $finalWithdrawalId,
                gmdate('Y-m-d H:i:s') . ' UTC',
                primex_app_url() . '/?view=wallet'
            );
            $mailRes = primex_send_templated_email($recipientEmail, $tpl, null, ['purpose' => 'withdrawal_requested', 'user_id' => (string)$user['id']]);
            if (empty($mailRes['success'])) {
                primex_record_log('EMAIL', 'WITHDRAWAL_REQUEST_MAIL_FAILED', (string)($mailRes['message'] ?? 'Mail delivery failed'), [
                    'withdrawal_id' => $finalWithdrawalId
                ], 'WARN', (string)$user['id'], $recipientEmail);
            }
        } catch (Throwable $mailErr) {
            primex_record_log('EMAIL', 'WITHDRAWAL_REQUEST_MAIL_EXCEPTION', $mailErr->getMessage(), [
                'withdrawal_id' => $finalWithdrawalId
            ], 'WARN', (string)$user['id'], $recipientEmail);
        }
    }
}

sendSuccess([
    'withdrawal_id' => $finalWithdrawalId,
    'amount' => $finalAmount,
    'fee' => $finalFee,
    'fee_percentage' => (float)($policy['fee_percentage'] ?? 0.0),
    'fee_mode' => (string)($policy['fee_mode'] ?? 'TIERED_5_PER_100'),
    'is_early_withdrawal' => !empty($policy['is_early_withdrawal']),
    'net_amount' => $finalNet,
    'status' => $result['status'] ?? 'REQUESTED',
    'new_balance' => (float)($result['new_balance'] ?? 0),
    'already_processed' => $alreadyProcessed
], $alreadyProcessed ? 'This withdrawal request was already submitted once.' : 'Withdrawal request submitted for compliance verification');
