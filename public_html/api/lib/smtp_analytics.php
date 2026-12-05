<?php
/**
 * Prime X Capital - Server-Side SMTP Email Analytics & Telemetry Store
 *
 * Captures safe delivery metadata (never passwords, OTP digits, or raw email bodies)
 * in /server/storage/smtp_email_analytics.jsonl for restricted admin viewing in /console.
 */

declare(strict_types=1);

if (!function_exists('primex_smtp_analytics_path')) {
    function primex_smtp_analytics_path(): string {
        $storageDir = dirname(__DIR__, 3) . '/server/storage';
        if (!is_dir($storageDir)) {
            @mkdir($storageDir, 0750, true);
        }
        $candidate = $storageDir . '/smtp_email_analytics.jsonl';
        if (is_dir($storageDir) && is_writable($storageDir) && (!file_exists($candidate) || is_writable($candidate))) {
            return $candidate;
        }
        return rtrim(sys_get_temp_dir(), '/\\') . '/primex_smtp_email_analytics.jsonl';
    }
}

if (!function_exists('primex_email_purpose_catalog')) {
    function primex_email_purpose_catalog(): array {
        return [
            'signup_otp'             => 'Sign-Up Verification OTP',
            'verify_email_link'      => 'Email Verification Link',
            'login_otp'              => 'Login Verification Code',
            'security_otp_email'     => 'Email Update Verification',
            'new_device_alert'       => 'New Device Login Alert',
            'security_alert'         => 'Account Security Alert',
            'security_otp_other'     => 'Security Verification OTP',
            'security_otp_password'  => 'Password Reset / Change OTP',
            'reset_password_link'    => 'Password Reset Link',
            'password_changed'       => 'Password Changed Confirmation',
            'security_otp_pin'       => 'Withdrawal PIN Verification',
            'withdrawal_requested'   => 'Withdrawal Confirmation',
            'withdrawal_status'      => 'Withdrawal Status Notification',
            'deposit_requested'      => 'Deposit Request Notification',
            'deposit_status'         => 'Deposit Status Notification',
            'kyc_status'             => 'KYC Verification Status',
            'signal_live'            => 'Live Signal Broadcast',
            'signal_additional_live' => 'Additional Signal Live Alert',
            'support_reply'          => 'Support & User Replies',
            'admin_notification'     => 'Administrator Notification',
            'smtp_test'              => 'Console / Admin SMTP Test',
            'transactional_other'    => 'Automated System Email',
        ];
    }
}

if (!function_exists('primex_normalize_purpose_key')) {
    function primex_normalize_purpose_key(string $rawKey): ?string {
        $k = strtolower(trim($rawKey));
        if ($k === '') {
            return null;
        }
        $aliases = [
            'signup_otp'             => 'signup_otp',
            'signup_code'            => 'signup_otp',
            'register'               => 'signup_otp',
            'verify_email_link'      => 'verify_email_link',
            'verify_email'           => 'verify_email_link',
            'login_otp'              => 'login_otp',
            'login_code'             => 'login_otp',
            'change_email'           => 'security_otp_email',
            'security_otp_email'     => 'security_otp_email',
            'new_device_alert'       => 'new_device_alert',
            'new_device'             => 'new_device_alert',
            'security_alert'         => 'security_alert',
            'security_otp_other'     => 'security_otp_other',
            'change_password'        => 'security_otp_password',
            'forgot_password'        => 'security_otp_password',
            'security_otp_password'  => 'security_otp_password',
            'reset_password_link'    => 'reset_password_link',
            'reset_password'         => 'reset_password_link',
            'password_changed'       => 'password_changed',
            'change_pin'             => 'security_otp_pin',
            'forgot_pin'             => 'security_otp_pin',
            'security_otp_pin'       => 'security_otp_pin',
            'withdrawal_requested'   => 'withdrawal_requested',
            'confirm_withdrawal'     => 'withdrawal_requested',
            'withdrawal_status'      => 'withdrawal_status',
            'deposit_requested'      => 'deposit_requested',
            'deposit_status'         => 'deposit_status',
            'kyc_status'             => 'kyc_status',
            'signal_live'            => 'signal_live',
            'signal_additional_live' => 'signal_additional_live',
            'support_reply'          => 'support_reply',
            'support_ticket'         => 'support_reply',
            'support'                => 'support_reply',
            'admin_notification'     => 'admin_notification',
            'admin'                  => 'admin_notification',
            'smtp_test'              => 'smtp_test',
            'transactional_other'    => 'transactional_other',
            'noreply'                => 'transactional_other',
        ];
        return $aliases[$k] ?? null;
    }
}

if (!function_exists('primex_infer_email_purpose')) {
    function primex_infer_email_purpose(string $subject, array $meta = []): array {
        $catalog = primex_email_purpose_catalog();
        $explicit = primex_normalize_purpose_key((string)($meta['purpose'] ?? $meta['action'] ?? ''));
        if ($explicit !== null && isset($catalog[$explicit])) {
            return ['key' => $explicit, 'label' => $catalog[$explicit]];
        }

        $s = strtolower(trim($subject));
        $key = 'transactional_other';
        if (strpos($s, 'verify your prime x capital account') !== false || strpos($s, 'sign-up verification') !== false || strpos($s, 'signup verification') !== false) {
            $key = 'signup_otp';
        } elseif (strpos($s, 'confirm your prime x capital email') !== false) {
            $key = 'verify_email_link';
        } elseif (strpos($s, 'your prime x capital login code') !== false) {
            $key = 'login_otp';
        } elseif (strpos($s, 'new device login alert') !== false) {
            $key = 'new_device_alert';
        } elseif (strpos($s, 'important security notification') !== false) {
            $key = 'security_alert';
        } elseif (strpos($s, 'withdrawal pin') !== false || strpos($s, 'confirm your withdrawal pin change') !== false) {
            $key = 'security_otp_pin';
        } elseif (strpos($s, 'password reset verification') !== false || strpos($s, 'login password change') !== false || strpos($s, 'password change verification') !== false) {
            $key = 'security_otp_password';
        } elseif (strpos($s, 'reset your prime x capital password') !== false) {
            $key = 'reset_password_link';
        } elseif (strpos($s, 'password was changed') !== false) {
            $key = 'password_changed';
        } elseif (strpos($s, 'email address update') !== false || strpos($s, 'confirm your email address change') !== false) {
            $key = 'security_otp_email';
        } elseif (strpos($s, 'verification code') !== false) {
            $key = 'security_otp_other';
        } elseif (strpos($s, 'additional signal live') !== false) {
            $key = 'signal_additional_live';
        } elseif (strpos($s, 'live trading signal') !== false) {
            $key = 'signal_live';
        } elseif (strpos($s, 'deposit request received') !== false) {
            $key = 'deposit_requested';
        } elseif (strpos($s, 'deposit confirmed') !== false || strpos($s, 'deposit request update') !== false) {
            $key = 'deposit_status';
        } elseif (strpos($s, 'withdrawal confirmation') !== false || strpos($s, 'withdrawal request received') !== false) {
            $key = 'withdrawal_requested';
        } elseif (strpos($s, 'withdrawal approved') !== false || strpos($s, 'withdrawal request update') !== false) {
            $key = 'withdrawal_status';
        } elseif (strpos($s, 'identity verification') !== false || strpos($s, 'kyc') !== false) {
            $key = 'kyc_status';
        } elseif (strpos($s, 'smtp delivery') !== false) {
            $key = 'smtp_test';
        }

        return ['key' => $key, 'label' => $catalog[$key] ?? 'Automated System Email'];
    }
}

if (!function_exists('primex_sanitize_smtp_subject')) {
    function primex_sanitize_smtp_subject(string $subject): string {
        $clean = trim(str_replace(["\r", "\n", "\0"], ' ', $subject));
        // Never persist 6-digit OTP codes inside telemetry subjects
        $clean = (string)preg_replace('/\(\s*\d{6}\s*\)/', '(******)', $clean);
        $clean = (string)preg_replace('/\bcode\s*[:#-]?\s*\d{6}\b/i', 'code: ******', $clean);
        if (function_exists('mb_strlen') && mb_strlen($clean, 'UTF-8') > 160) {
            return mb_substr($clean, 0, 160, 'UTF-8') . '...';
        }
        return strlen($clean) > 160 ? substr($clean, 0, 160) . '...' : $clean;
    }
}

if (!function_exists('primex_sanitize_smtp_detail')) {
    function primex_sanitize_smtp_detail(string $detail): string {
        $clean = trim(str_replace(["\r", "\n", "\0"], ' ', $detail));
        $clean = (string)preg_replace('/(password|pass|secret|token|auth\s+plain\s+\S+|auth\s+login\s+\S+)/i', '[REDACTED]', $clean);
        if (function_exists('mb_strlen') && mb_strlen($clean, 'UTF-8') > 240) {
            return mb_substr($clean, 0, 240, 'UTF-8') . '...';
        }
        return strlen($clean) > 240 ? substr($clean, 0, 240) . '...' : $clean;
    }
}

if (!function_exists('primex_record_smtp_event')) {
    function primex_record_smtp_event(array $event): bool {
        try {
            $path = primex_smtp_analytics_path();
            $recipient = strtolower(trim(str_replace(["\r", "\n", "\0"], '', (string)($event['recipient_email'] ?? ''))));
            $domain = ($recipient !== '' && strpos($recipient, '@') !== false)
                ? substr(strrchr($recipient, '@') ?: '', 1)
                : '';

            $status = strtoupper(trim((string)($event['status'] ?? 'FAILED')));
            if (!in_array($status, ['SENT', 'FAILED'], true)) {
                $status = 'FAILED';
            }

            $meta = is_array($event['meta'] ?? null) ? $event['meta'] : [];
            $subject = (string)($event['subject'] ?? '');
            $purpose = primex_infer_email_purpose($subject, $meta);
            if (!empty($event['purpose_key'])) {
                $norm = primex_normalize_purpose_key((string)$event['purpose_key']);
                if ($norm !== null) {
                    $catalog = primex_email_purpose_catalog();
                    $purpose = ['key' => $norm, 'label' => $catalog[$norm] ?? $purpose['label']];
                }
            }

            $senderRaw = strtolower(trim(str_replace(["\r", "\n", "\0"], '', (string)($event['sender_email'] ?? $meta['sender_email'] ?? ''))));
            $senderBucket = strtolower(trim((string)($event['sender_bucket'] ?? $meta['sender_bucket'] ?? '')));
            $senderBucket = preg_replace('/[^a-z0-9_.-]/', '', $senderBucket);

            $entry = [
                'id'               => 'smtp_' . bin2hex(random_bytes(6)),
                'ts'               => (string)($event['ts'] ?? gmdate('Y-m-d\TH:i:s\Z')),
                'status'           => $status,
                'sender_email'     => substr($senderRaw, 0, 180),
                'sender_bucket'    => substr((string)$senderBucket, 0, 32),
                'recipient_email'  => substr($recipient, 0, 180),
                'recipient_domain' => substr($domain, 0, 100),
                'purpose_key'      => $purpose['key'],
                'purpose_label'    => $purpose['label'],
                'subject_summary'  => primex_sanitize_smtp_subject($subject),
                'transport'        => strtoupper(substr(preg_replace('/[^A-Za-z0-9_.-]/', '_', (string)($event['transport'] ?? 'SMTP')), 0, 32)),
                'stage'            => strtoupper(substr(preg_replace('/[^A-Za-z0-9_.-]/', '_', (string)($event['stage'] ?? ($status === 'SENT' ? 'DELIVERED' : 'UNKNOWN'))), 0, 40)),
                'smtp_code'        => (int)($event['smtp_code'] ?? 0),
                'detail'           => primex_sanitize_smtp_detail((string)($event['detail'] ?? '')),
                'signal_id'        => substr(preg_replace('/[^A-Za-z0-9._:-]/', '', (string)($meta['signal_id'] ?? $event['signal_id'] ?? '')), 0, 128),
                'user_id'          => substr(preg_replace('/[^A-Za-z0-9._:-]/', '', (string)($meta['user_id'] ?? $event['user_id'] ?? '')), 0, 128),
            ];

            $line = json_encode($entry, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            if ($line === false) {
                return false;
            }

            // Cap file at ~6MB by retaining newest 15,000 events
            if (is_file($path) && @filesize($path) > 6291456) {
                $existing = @file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
                if (is_array($existing)) {
                    $tail = array_slice($existing, -15000);
                    @file_put_contents($path, implode(PHP_EOL, $tail) . PHP_EOL, LOCK_EX);
                }
            }

            $ok = @file_put_contents($path, $line . PHP_EOL, FILE_APPEND | LOCK_EX);
            if (is_file($path)) {
                @chmod($path, 0600);
            }
            return $ok !== false;
        } catch (Throwable $e) {
            return false;
        }
    }
}

if (!function_exists('primex_map_legacy_email_log')) {
    function primex_map_legacy_email_log(array $row): ?array {
        $cat = strtoupper(trim((string)($row['category'] ?? '')));
        if ($cat !== 'EMAIL') {
            return null;
        }
        $ev = strtoupper(trim((string)($row['event'] ?? '')));
        $ctx = is_array($row['context'] ?? null) ? $row['context'] : [];
        $email = strtolower(trim((string)($row['actor_email'] ?? $ctx['email'] ?? $ctx['recipient'] ?? '')));

        $status = 'SENT';
        if (strpos($ev, 'FAILED') !== false || strtoupper((string)($row['level'] ?? '')) === 'ERROR') {
            $status = 'FAILED';
        }

        // Skip aggregate broadcast counters or entries with no recipient unless it's a failed SMTP error
        if ($ev === 'SIGNAL_LIVE_EMAIL_BROADCAST') {
            return null;
        }
        if ($email === '' && $status !== 'FAILED') {
            return null;
        }

        $purposeKey = 'transactional_other';
        if (strpos($ev, 'SIGNUP_OTP') !== false) {
            $purposeKey = 'signup_otp';
        } elseif (strpos($ev, 'SECURITY_OTP') !== false) {
            $act = strtolower(trim((string)($ctx['action'] ?? '')));
            $purposeKey = primex_normalize_purpose_key($act) ?? 'security_otp_other';
        } elseif (strpos($ev, 'FORGOT_PASSWORD_OTP') !== false) {
            $purposeKey = 'security_otp_password';
        } elseif (strpos($ev, 'PASSWORD_RESET_EMAIL') !== false) {
            $purposeKey = 'reset_password_link';
        } elseif (strpos($ev, 'PASSWORD_CHANGED_EMAIL') !== false) {
            $purposeKey = 'password_changed';
        } elseif (strpos($ev, 'VERIFICATION_EMAIL') !== false) {
            $purposeKey = 'verify_email_link';
        } elseif (strpos($ev, 'DEPOSIT') !== false) {
            $purposeKey = strpos($ev, 'REQUEST') !== false ? 'deposit_requested' : 'deposit_status';
        } elseif (strpos($ev, 'WITHDRAWAL') !== false) {
            $purposeKey = strpos($ev, 'REQUEST') !== false ? 'withdrawal_requested' : 'withdrawal_status';
        } elseif (strpos($ev, 'KYC') !== false) {
            $purposeKey = 'kyc_status';
        } elseif (strpos($ev, 'ADMIN_TEST_EMAIL') !== false) {
            $purposeKey = 'smtp_test';
        } elseif (strpos($ev, 'SMTP_DELIVERY_FAILED') !== false) {
            $purposeKey = 'transactional_other';
        }

        $catalog = primex_email_purpose_catalog();
        $domain = ($email !== '' && strpos($email, '@') !== false) ? substr(strrchr($email, '@') ?: '', 1) : '';
        $port = (int)($ctx['port'] ?? 0);
        $enc = strtoupper((string)($ctx['encryption'] ?? ''));
        $transport = $port > 0 ? ('SMTP_' . ($enc !== '' ? $enc . '_' : '') . $port) : 'SMTP';

        return [
            'id'               => (string)($row['id'] ?? ('leg_' . substr(md5((string)($row['ts'] ?? '') . $ev . $email), 0, 10))),
            'ts'               => (string)($row['ts'] ?? ''),
            'status'           => $status,
            'sender_email'     => strtolower(trim((string)($ctx['sender_email'] ?? ''))),
            'sender_bucket'    => '',
            'recipient_email'  => $email !== '' ? $email : '(unresolved recipient)',
            'recipient_domain' => $domain !== '' ? $domain : (string)($ctx['recipient_domain'] ?? ''),
            'purpose_key'      => $purposeKey,
            'purpose_label'    => $catalog[$purposeKey] ?? 'Automated System Email',
            'subject_summary'  => (string)($row['message'] ?? $ev),
            'transport'        => $transport,
            'stage'            => strtoupper((string)($ctx['stage'] ?? ($status === 'SENT' ? 'DELIVERED' : 'FAILED'))),
            'smtp_code'        => (int)($ctx['smtp_code'] ?? 0),
            'detail'           => primex_sanitize_smtp_detail((string)($ctx['detail'] ?? ($row['message'] ?? ''))),
            'signal_id'        => '',
            'user_id'          => (string)($row['actor_id'] ?? ''),
            '_legacy'          => true,
        ];
    }
}

if (!function_exists('primex_compute_smtp_analytics')) {
    function primex_compute_smtp_analytics(
        string $range = 'all',
        string $purposeFilter = 'ALL',
        string $statusFilter = 'ALL',
        int $recentLimit = 100
    ): array {
        $catalog = primex_email_purpose_catalog();
        $events = [];

        $path = primex_smtp_analytics_path();
        if (is_file($path) && is_readable($path)) {
            $lines = @file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
            if (is_array($lines)) {
                foreach ($lines as $line) {
                    $row = json_decode($line, true);
                    if (is_array($row)) {
                        $events[] = $row;
                    }
                }
            }
        }

        // Index new-store events for fast deduplication against legacy system_logs.jsonl
        $seenBuckets = [];
        foreach ($events as $ev) {
            $tsVal = strtotime((string)($ev['ts'] ?? '')) ?: 0;
            $bucketTs = (int)floor($tsVal / 5);
            $email = strtolower(trim((string)($ev['recipient_email'] ?? '')));
            $st = strtoupper(trim((string)($ev['status'] ?? '')));
            $pk = (string)($ev['purpose_key'] ?? '');
            for ($d = -1; $d <= 1; $d++) {
                $seenBuckets[$st . '|' . $email . '|' . $pk . '|' . ($bucketTs + $d)] = true;
                $seenBuckets[$st . '|' . $email . '|transactional_other|' . ($bucketTs + $d)] = true;
            }
        }

        // Backfill historical EMAIL entries from system_logs.jsonl without double-counting
        $legacyLogPath = dirname(__DIR__, 3) . '/server/storage/system_logs.jsonl';
        if (is_file($legacyLogPath) && is_readable($legacyLogPath)) {
            $legLines = @file($legacyLogPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
            if (is_array($legLines)) {
                foreach ($legLines as $lLine) {
                    $decoded = json_decode($lLine, true);
                    if (!is_array($decoded)) {
                        continue;
                    }
                    $mapped = primex_map_legacy_email_log($decoded);
                    if ($mapped === null) {
                        continue;
                    }
                    $tsVal = strtotime((string)($mapped['ts'] ?? '')) ?: 0;
                    $bucketTs = (int)floor($tsVal / 5);
                    $st = $mapped['status'];
                    $em = $mapped['recipient_email'];
                    $pk = $mapped['purpose_key'];
                    if (
                        isset($seenBuckets[$st . '|' . $em . '|' . $pk . '|' . $bucketTs]) ||
                        ($em === '(unresolved recipient)' && $st === 'FAILED' && count($events) > 0)
                    ) {
                        // Skip duplicate of exact same event or orphaned SMTP_DELIVERY_FAILED when primary store already recorded it
                        $dupUnresolved = false;
                        if ($em === '(unresolved recipient)' && $st === 'FAILED') {
                            foreach ($events as $ev) {
                                $evTs = strtotime((string)($ev['ts'] ?? '')) ?: 0;
                                if (($ev['status'] ?? '') === 'FAILED' && abs($evTs - $tsVal) <= 5) {
                                    $dupUnresolved = true;
                                    break;
                                }
                            }
                        }
                        if ($dupUnresolved || isset($seenBuckets[$st . '|' . $em . '|' . $pk . '|' . $bucketTs])) {
                            continue;
                        }
                    }
                    $events[] = $mapped;
                }
            }
        }

        // Sort newest-first
        usort($events, static function (array $a, array $b): int {
            $ta = strtotime((string)($a['ts'] ?? '')) ?: 0;
            $tb = strtotime((string)($b['ts'] ?? '')) ?: 0;
            return $tb <=> $ta;
        });

        $nowTs = time();
        $rangeNorm = strtolower(trim($range));
        $cutoffTs = 0;
        if ($rangeNorm === '24h') {
            $cutoffTs = $nowTs - 86400;
        } elseif ($rangeNorm === '7d') {
            $cutoffTs = $nowTs - (7 * 86400);
        } elseif ($rangeNorm === '30d') {
            $cutoffTs = $nowTs - (30 * 86400);
        } else {
            $rangeNorm = 'all';
        }

        $purposeNorm = trim($purposeFilter);
        if ($purposeNorm === '' || strtoupper($purposeNorm) === 'ALL') {
            $purposeNorm = 'ALL';
        }
        $statusNorm = strtoupper(trim($statusFilter));
        if (!in_array($statusNorm, ['ALL', 'SENT', 'FAILED'], true)) {
            $statusNorm = 'ALL';
        }

        // Pre-seed zero-filled UTC Daily (14d), Weekly (10w), and Monthly (12m) buckets
        $dailyBuckets = [];
        for ($d = 13; $d >= 0; $d--) {
            $dayTs = strtotime(gmdate('Y-m-d', $nowTs - ($d * 86400)) . ' 00:00:00 UTC');
            $dKey = gmdate('Y-m-d', $dayTs);
            $dailyBuckets[$dKey] = [
                'key'       => $dKey,
                'label'     => gmdate('M d', $dayTs),
                'sublabel'  => gmdate('D', $dayTs),
                'sent'      => 0,
                'failed'    => 0,
                'users_map' => [],
            ];
        }

        $weeklyBuckets = [];
        $currentMondayTs = strtotime('monday this week 00:00:00 UTC', $nowTs);
        if ($currentMondayTs === false) {
            $currentMondayTs = strtotime(gmdate('Y-m-d', $nowTs) . ' 00:00:00 UTC');
        }
        for ($w = 9; $w >= 0; $w--) {
            $wStart = $currentMondayTs - ($w * 7 * 86400);
            $wKey = gmdate('o-\WW', $wStart);
            $weeklyBuckets[$wKey] = [
                'key'       => $wKey,
                'label'     => gmdate('M d', $wStart),
                'sublabel'  => $wKey,
                'sent'      => 0,
                'failed'    => 0,
                'users_map' => [],
            ];
        }

        $monthlyBuckets = [];
        $curYear = (int)gmdate('Y', $nowTs);
        $curMonth = (int)gmdate('n', $nowTs);
        for ($m = 11; $m >= 0; $m--) {
            $mStart = gmmktime(0, 0, 0, $curMonth - $m, 1, $curYear);
            $mKey = gmdate('Y-m', $mStart);
            $monthlyBuckets[$mKey] = [
                'key'       => $mKey,
                'label'     => gmdate('M y', $mStart),
                'sublabel'  => gmdate('F Y', $mStart),
                'sent'      => 0,
                'failed'    => 0,
                'users_map' => [],
            ];
        }

        $sent24h = 0;
        $failed24h = 0;
        $sent7d = 0;
        $failed7d = 0;
        $sent30d = 0;
        $failed30d = 0;

        $sentCount = 0;
        $failedCount = 0;
        $uniqueSentUsers = [];
        $uniqueFailedUsers = [];
        $uniqueAllUsers = [];
        $liveSignalSent = 0;
        $liveSignalFailed = 0;

        $byPurpose = [];
        $bySender = [];
        $byRecipient = [];
        $failedEmails = [];
        $recentEmails = [];

        foreach ($events as $ev) {
            $evTs = strtotime((string)($ev['ts'] ?? '')) ?: 0;
            $st = strtoupper((string)($ev['status'] ?? 'FAILED')) === 'SENT' ? 'SENT' : 'FAILED';
            $email = strtolower(trim((string)($ev['recipient_email'] ?? '')));
            $validUserEmail = ($email !== '' && strpos($email, '@') !== false && filter_var($email, FILTER_VALIDATE_EMAIL));
            $pk = (string)($ev['purpose_key'] ?? 'transactional_other');
            $pl = (string)($ev['purpose_label'] ?? ($catalog[$pk] ?? 'Automated System Email'));

            if ($evTs >= ($nowTs - 86400)) {
                if ($st === 'SENT') $sent24h++; else $failed24h++;
            }
            if ($evTs >= ($nowTs - 7 * 86400)) {
                if ($st === 'SENT') $sent7d++; else $failed7d++;
            }
            if ($evTs >= ($nowTs - 30 * 86400)) {
                if ($st === 'SENT') $sent30d++; else $failed30d++;
            }

            // Populate Daily / Weekly / Monthly periodic series (respecting selected purpose/status filters)
            if ($evTs > 0 && ($purposeNorm === 'ALL' || $pk === $purposeNorm) && ($statusNorm === 'ALL' || $st === $statusNorm)) {
                $dKey = gmdate('Y-m-d', $evTs);
                if (isset($dailyBuckets[$dKey])) {
                    if ($st === 'SENT') $dailyBuckets[$dKey]['sent']++; else $dailyBuckets[$dKey]['failed']++;
                    if ($validUserEmail) $dailyBuckets[$dKey]['users_map'][$email] = true;
                }
                $wKey = gmdate('o-\WW', $evTs);
                if (isset($weeklyBuckets[$wKey])) {
                    if ($st === 'SENT') $weeklyBuckets[$wKey]['sent']++; else $weeklyBuckets[$wKey]['failed']++;
                    if ($validUserEmail) $weeklyBuckets[$wKey]['users_map'][$email] = true;
                }
                $mKey = gmdate('Y-m', $evTs);
                if (isset($monthlyBuckets[$mKey])) {
                    if ($st === 'SENT') $monthlyBuckets[$mKey]['sent']++; else $monthlyBuckets[$mKey]['failed']++;
                    if ($validUserEmail) $monthlyBuckets[$mKey]['users_map'][$email] = true;
                }
            }

            if ($cutoffTs > 0 && $evTs < $cutoffTs) {
                continue;
            }

            if ($st === 'SENT') {
                $sentCount++;
                if ($validUserEmail) {
                    $uniqueSentUsers[$email] = true;
                    $uniqueAllUsers[$email] = true;
                }
                if (in_array($pk, ['signal_live', 'signal_additional_live'], true)) {
                    $liveSignalSent++;
                }
            } else {
                $failedCount++;
                if ($validUserEmail) {
                    $uniqueFailedUsers[$email] = true;
                    $uniqueAllUsers[$email] = true;
                }
                if (in_array($pk, ['signal_live', 'signal_additional_live'], true)) {
                    $liveSignalFailed++;
                }
            }

            // Per-purpose breakdown (across selected timeframe)
            if (!isset($byPurpose[$pk])) {
                $byPurpose[$pk] = [
                    'purpose_key'   => $pk,
                    'purpose_label' => $pl,
                    'sent'          => 0,
                    'failed'        => 0,
                    'attempted'     => 0,
                    'users_map'     => [],
                    'last_ts'       => (string)($ev['ts'] ?? ''),
                ];
            }
            $byPurpose[$pk]['attempted']++;
            if ($st === 'SENT') $byPurpose[$pk]['sent']++; else $byPurpose[$pk]['failed']++;
            if ($validUserEmail) $byPurpose[$pk]['users_map'][$email] = true;

            // Per-sender email breakdown
            $senderEmail = strtolower(trim((string)($ev['sender_email'] ?? '')));
            if ($senderEmail === '') {
                $senderEmail = 'default-smtp-relay';
            }
            if (!isset($bySender[$senderEmail])) {
                $bySender[$senderEmail] = [
                    'sender_email' => $senderEmail,
                    'sent'         => 0,
                    'failed'       => 0,
                    'attempted'    => 0,
                    'users_map'    => [],
                    'last_ts'      => (string)($ev['ts'] ?? ''),
                ];
            }
            $bySender[$senderEmail]['attempted']++;
            if ($st === 'SENT') $bySender[$senderEmail]['sent']++; else $bySender[$senderEmail]['failed']++;
            if ($validUserEmail) $bySender[$senderEmail]['users_map'][$email] = true;

            // Per-recipient breakdown (valid emails only)
            if ($validUserEmail) {
                if (!isset($byRecipient[$email])) {
                    $byRecipient[$email] = [
                        'email'       => $email,
                        'sent'        => 0,
                        'failed'      => 0,
                        'attempted'   => 0,
                        'purposes'    => [],
                        'last_ts'     => (string)($ev['ts'] ?? ''),
                        'last_status' => $st,
                    ];
                }
                $byRecipient[$email]['attempted']++;
                if ($st === 'SENT') $byRecipient[$email]['sent']++; else $byRecipient[$email]['failed']++;
                $byRecipient[$email]['purposes'][$pl] = ($byRecipient[$email]['purposes'][$pl] ?? 0) + 1;
            }

            // Failed feed
            if ($st === 'FAILED' && ($purposeNorm === 'ALL' || $pk === $purposeNorm) && count($failedEmails) < 100) {
                $failedEmails[] = $ev;
            }

            // Recent filtered log feed
            if (
                ($purposeNorm === 'ALL' || $pk === $purposeNorm) &&
                ($statusNorm === 'ALL' || $st === $statusNorm) &&
                count($recentEmails) < $recentLimit
            ) {
                $recentEmails[] = $ev;
            }
        }

        $totalAttempts = $sentCount + $failedCount;
        $deliveryRatePct = $totalAttempts > 0 ? round(($sentCount / $totalAttempts) * 100, 1) : 100.0;

        $formatSeries = static function (array $buckets): array {
            $out = [];
            foreach ($buckets as $b) {
                $att = $b['sent'] + $b['failed'];
                $out[] = [
                    'key'               => $b['key'],
                    'label'             => $b['label'],
                    'sublabel'          => $b['sublabel'],
                    'sent'              => $b['sent'],
                    'failed'            => $b['failed'],
                    'attempted'         => $att,
                    'unique_users'      => count($b['users_map']),
                    'delivery_rate_pct' => $att > 0 ? round(($b['sent'] / $att) * 100, 1) : 100.0,
                ];
            }
            return $out;
        };

        $purposeList = [];
        foreach ($byPurpose as $row) {
            $att = $row['attempted'];
            $purposeList[] = [
                'purpose_key'       => $row['purpose_key'],
                'purpose_label'     => $row['purpose_label'],
                'sent'              => $row['sent'],
                'failed'            => $row['failed'],
                'attempted'         => $att,
                'unique_users'      => count($row['users_map']),
                'delivery_rate_pct' => $att > 0 ? round(($row['sent'] / $att) * 100, 1) : 0.0,
                'last_ts'           => $row['last_ts'],
            ];
        }
        usort($purposeList, static function (array $a, array $b): int {
            return ($b['attempted'] <=> $a['attempted']) ?: strcmp($a['purpose_label'], $b['purpose_label']);
        });

        $senderList = [];
        foreach ($bySender as $row) {
            $att = $row['attempted'];
            $senderList[] = [
                'sender_email'      => $row['sender_email'],
                'sent'              => $row['sent'],
                'failed'            => $row['failed'],
                'attempted'         => $att,
                'unique_users'      => count($row['users_map']),
                'delivery_rate_pct' => $att > 0 ? round(($row['sent'] / $att) * 100, 1) : 0.0,
                'last_ts'           => $row['last_ts'],
            ];
        }
        usort($senderList, static function (array $a, array $b): int {
            return ($b['attempted'] <=> $a['attempted']) ?: strcmp($a['sender_email'], $b['sender_email']);
        });

        $recipientList = [];
        foreach ($byRecipient as $row) {
            arsort($row['purposes']);
            $purposeLabels = [];
            foreach ($row['purposes'] as $pName => $pCount) {
                $purposeLabels[] = $pName . ($pCount > 1 ? " ({$pCount})" : '');
            }
            $att = $row['attempted'];
            $recipientList[] = [
                'email'             => $row['email'],
                'sent'              => $row['sent'],
                'failed'            => $row['failed'],
                'attempted'         => $att,
                'delivery_rate_pct' => $att > 0 ? round(($row['sent'] / $att) * 100, 1) : 100.0,
                'purposes_summary'  => implode(', ', array_slice($purposeLabels, 0, 4)) . (count($purposeLabels) > 4 ? ' +' . (count($purposeLabels) - 4) . ' more' : ''),
                'last_ts'           => $row['last_ts'],
                'last_status'       => $row['last_status'],
            ];
        }
        usort($recipientList, static function (array $a, array $b): int {
            $cmp = $b['attempted'] <=> $a['attempted'];
            if ($cmp !== 0) return $cmp;
            return strcmp($b['last_ts'], $a['last_ts']);
        });

        return [
            'range'   => $rangeNorm,
            'purpose' => $purposeNorm,
            'status'  => $statusNorm,
            'catalog' => $catalog,
            'totals'  => [
                'sent'                   => $sentCount,
                'failed'                 => $failedCount,
                'attempted'              => $totalAttempts,
                'unique_users_sent'      => count($uniqueSentUsers),
                'unique_users_failed'    => count($uniqueFailedUsers),
                'unique_users_total'     => count($uniqueAllUsers),
                'delivery_rate_pct'      => $deliveryRatePct,
                'sent_24h'               => $sent24h,
                'failed_24h'             => $failed24h,
                'sent_7d'                => $sent7d,
                'failed_7d'              => $failed7d,
                'sent_30d'               => $sent30d,
                'failed_30d'             => $failed30d,
                'live_signal_sent'       => $liveSignalSent,
                'live_signal_failed'     => $liveSignalFailed,
                'total_recipients_count' => count($recipientList),
            ],
            'daily_series'   => $formatSeries($dailyBuckets),
            'weekly_series'  => $formatSeries($weeklyBuckets),
            'monthly_series' => $formatSeries($monthlyBuckets),
            'by_purpose'     => $purposeList,
            'by_sender'      => $senderList,
            'recipients'     => array_slice($recipientList, 0, 500),
            'failed_emails'  => $failedEmails,
            'recent_emails'  => $recentEmails,
        ];
    }
}
