<?php
/**
 * Prime X Capital - Restricted Console Data Purge & Record Manager
 * Used exclusively by /public_html/console.php (never exposed to /api/admin/* UI).
 */

declare(strict_types=1);

if (!function_exists('primex_console_valid_id')) {
    function primex_console_valid_id(string $id): bool {
        return $id !== '' && (bool)preg_match('/^[A-Za-z0-9._:-]{1,128}$/', $id);
    }
}

if (!function_exists('primex_console_is_protected_admin')) {
    function primex_console_is_protected_admin(array $profile): bool {
        $role = strtoupper(trim((string)($profile['role'] ?? 'USER')));
        if (in_array($role, ['SUPER_ADMIN', 'ADMIN', 'FINANCE_MANAGER', 'KYC_MANAGER'], true)) {
            return true;
        }
        $email = strtolower(trim((string)($profile['email'] ?? '')));
        if ($email !== '' && function_exists('primex_is_admin_email') && primex_is_admin_email($email)) {
            return true;
        }
        return false;
    }
}

if (!function_exists('primex_console_is_missing_table_error')) {
    function primex_console_is_missing_table_error(array $res): bool {
        $msg = (string)($res['message'] ?? $res['error'] ?? '');
        if ($msg === '') {
            return false;
        }
        return (bool)preg_match('/(?:relation|table).*does not exist|undefined table|column .* does not exist|schema cache|could not find the table/i', $msg);
    }
}

if (!function_exists('primex_console_delete_all_rows')) {
    function primex_console_delete_all_rows(SupabaseClient $supabase, string $table, string $mode = 'id_any'): array {
        $filter = ['id' => 'neq.00000000-0000-0000-0000-000000000000'];
        if ($mode === 'serial') {
            $filter = ['id' => 'gt.0'];
        } elseif ($mode === 'user_id_any') {
            $filter = ['user_id' => 'neq.00000000-0000-0000-0000-000000000000'];
        } elseif ($mode === 'idempotency') {
            $filter = ['idempotency_key' => 'neq.__never_match__'];
        } elseif ($mode === 'created_at') {
            $filter = ['created_at' => 'gte.1970-01-01T00:00:00Z'];
        }

        $res = $supabase->delete($table, $filter);
        if (!empty($res['success'])) {
            $deleted = is_array($res['data'] ?? null) ? count($res['data']) : 0;
            return ['success' => true, 'deleted' => $deleted, 'skipped' => false, 'error' => null];
        }
        if (primex_console_is_missing_table_error($res)) {
            return ['success' => true, 'deleted' => 0, 'skipped' => true, 'error' => null];
        }

        // Fallback when PostgREST rejects a filter due to column type mismatch
        if ($mode !== 'created_at') {
            $fallback = $supabase->delete($table, ['created_at' => 'gte.1970-01-01']);
            if (!empty($fallback['success'])) {
                $deleted = is_array($fallback['data'] ?? null) ? count($fallback['data']) : 0;
                return ['success' => true, 'deleted' => $deleted, 'skipped' => false, 'error' => null];
            }
        }

        return [
            'success' => false,
            'deleted' => 0,
            'skipped' => false,
            'error' => (string)($res['message'] ?? $res['error'] ?? "Failed clearing {$table}"),
        ];
    }
}

if (!function_exists('primex_console_clear_transient_settings')) {
    function primex_console_clear_transient_settings(SupabaseClient $supabase, ?string $onlyUserId = null, ?string $onlySignalId = null): int {
        $deleted = 0;
        if ($onlySignalId !== null && $onlySignalId !== '') {
            $keys = [
                'signal_exec_snapshot:' . $onlySignalId,
                'SIGNAL_LIVE_BROADCAST_' . substr(preg_replace('/[^A-Za-z0-9._:-]/', '_', $onlySignalId), 0, 100),
            ];
            foreach ($keys as $k) {
                $r = $supabase->delete('system_settings', ['setting_key' => 'eq.' . $k]);
                if (!empty($r['success']) && is_array($r['data'] ?? null)) {
                    $deleted += count($r['data']);
                }
            }
            return $deleted;
        }

        if ($onlyUserId !== null && $onlyUserId !== '') {
            $cleanUid = preg_replace('/[^A-Za-z0-9_-]/', '', $onlyUserId);
            $keys = [
                'ADD_SIG_USER_' . substr($cleanUid !== '' ? $cleanUid : 'unknown', 0, 100),
                'notif_read_state:' . $onlyUserId,
                'USER_ONLINE_' . $onlyUserId,
            ];
            foreach ($keys as $k) {
                $r = $supabase->delete('system_settings', ['setting_key' => 'eq.' . $k]);
                if (!empty($r['success']) && is_array($r['data'] ?? null)) {
                    $deleted += count($r['data']);
                }
            }
            return $deleted;
        }

        $prefixes = [
            'ADD_SIG_USER_%',
            'SIGNAL_LIVE_BROADCAST_%',
            'signal_exec_snapshot:%',
            'notif_read_state:%',
            'USER_ONLINE_%',
            'ADMIN_ONLINE_%',
        ];
        foreach ($prefixes as $pattern) {
            $r = $supabase->delete('system_settings', ['setting_key' => 'like.' . $pattern]);
            if (!empty($r['success']) && is_array($r['data'] ?? null)) {
                $deleted += count($r['data']);
            }
        }
        return $deleted;
    }
}

if (!function_exists('primex_console_clear_bound_addresses')) {
    function primex_console_clear_bound_addresses(?string $onlyUserId = null, array $preserveIds = []): void {
        $file = dirname(__DIR__, 3) . '/server/storage/bound_addresses.json';
        if (!is_file($file)) {
            return;
        }
        $raw = @file_get_contents($file);
        $decoded = ($raw !== false && $raw !== '') ? json_decode($raw, true) : null;
        if (!is_array($decoded)) {
            $decoded = [];
        }

        if ($onlyUserId !== null && $onlyUserId !== '') {
            unset($decoded[$onlyUserId]);
        } else {
            $preserveLookup = array_flip($preserveIds);
            $next = [];
            foreach ($decoded as $uid => $addrs) {
                if (isset($preserveLookup[(string)$uid])) {
                    $next[$uid] = $addrs;
                }
            }
            $decoded = $next;
        }

        $json = json_encode($decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        if ($json !== false) {
            @file_put_contents($file, $json, LOCK_EX);
        }
    }
}

if (!function_exists('primex_console_clear_signal_caches')) {
    function primex_console_clear_signal_caches(?string $onlySignalId = null): void {
        $dir = dirname(__DIR__, 3) . '/server/storage/signal_broadcasts';
        if (!is_dir($dir)) {
            return;
        }
        if ($onlySignalId !== null && $onlySignalId !== '') {
            $safe = preg_replace('/[^A-Za-z0-9._:-]/', '_', $onlySignalId);
            $candidates = [
                $dir . '/' . $safe . '.json',
                $dir . '/' . sha1($onlySignalId) . '.json',
            ];
            foreach ($candidates as $path) {
                if (is_file($path)) {
                    @unlink($path);
                }
            }
            return;
        }

        $files = @glob($dir . '/*.json');
        if (is_array($files)) {
            foreach ($files as $f) {
                if (is_file($f)) {
                    @unlink($f);
                }
            }
        }
    }
}

if (!function_exists('primex_console_sync_user_kyc_status')) {
    function primex_console_sync_user_kyc_status(SupabaseClient $supabase, string $userId): string {
        if (!primex_console_valid_id($userId)) {
            return 'NOT_SUBMITTED';
        }
        $rem = $supabase->select('kyc_submissions', [
            'user_id' => 'eq.' . $userId,
            'select' => 'id,status,created_at',
            'order' => 'created_at.desc',
            'limit' => '1',
        ]);
        $nextStatus = 'NOT_SUBMITTED';
        if (!empty($rem['success']) && !empty($rem['data'][0]['status'])) {
            $nextStatus = strtoupper(trim((string)$rem['data'][0]['status']));
        }
        $supabase->update('profiles', [
            'kyc_status' => $nextStatus,
            'updated_at' => gmdate('Y-m-d H:i:s'),
        ], ['id' => 'eq.' . $userId]);

        return $nextStatus;
    }
}

if (!function_exists('primex_console_zero_user_wallets')) {
    function primex_console_zero_user_wallets(SupabaseClient $supabase, string $userId): int {
        $now = gmdate('Y-m-d H:i:s');
        $res = $supabase->update('wallet_balances', [
            'balance' => 0.0,
            'available_balance' => 0.0,
            'reserved_balance' => 0.0,
            'promotional_balance' => 0.0,
            'updated_at' => $now,
        ], ['user_id' => 'eq.' . $userId]);
        if (!empty($res['success']) && is_array($res['data'] ?? null)) {
            return count($res['data']);
        }
        return 0;
    }
}

if (!function_exists('primex_console_clear_user_data')) {
    function primex_console_clear_user_data(SupabaseClient $supabase, string $userId, bool $deleteProfileAndAuth = false, string $actorId = ''): array {
        if (!primex_console_valid_id($userId)) {
            return ['success' => false, 'error' => 'Invalid user ID format.'];
        }
        if ($deleteProfileAndAuth && $actorId !== '' && $userId === $actorId) {
            return ['success' => false, 'error' => 'Cannot delete the currently authenticated administrator account.'];
        }

        $profRes = $supabase->select('profiles', ['id' => 'eq.' . $userId, 'limit' => '1']);
        $profile = (!empty($profRes['success']) && !empty($profRes['data'][0])) ? $profRes['data'][0] : null;
        if ($profile === null) {
            return ['success' => false, 'error' => 'User account not found.'];
        }
        if ($deleteProfileAndAuth && primex_console_is_protected_admin($profile)) {
            return ['success' => false, 'error' => 'Administrator accounts are protected from deletion on /console.'];
        }

        $warnings = [];
        $deletedCounts = [];

        // Delete support messages tied to the user's tickets first
        $ticketsRes = $supabase->selectAll('support_tickets', [
            'user_id' => 'eq.' . $userId,
            'select' => 'id',
        ], 1000);
        if (!empty($ticketsRes['success']) && is_array($ticketsRes['data'] ?? null)) {
            foreach ($ticketsRes['data'] as $tRow) {
                $tid = (string)($tRow['id'] ?? '');
                if ($tid !== '') {
                    $supabase->delete('support_messages', ['ticket_id' => 'eq.' . $tid]);
                }
            }
        }
        $supabase->delete('support_messages', ['sender_id' => 'eq.' . $userId]);

        $deleteTargets = [
            ['table' => 'user_signal_executions', 'params' => ['user_id' => 'eq.' . $userId]],
            ['table' => 'ledger_entries', 'params' => ['user_id' => 'eq.' . $userId]],
            ['table' => 'deposits', 'params' => ['user_id' => 'eq.' . $userId]],
            ['table' => 'withdrawals', 'params' => ['user_id' => 'eq.' . $userId]],
            ['table' => 'kyc_submissions', 'params' => ['user_id' => 'eq.' . $userId]],
            ['table' => 'user_notifications', 'params' => ['user_id' => 'eq.' . $userId]],
            ['table' => 'support_tickets', 'params' => ['user_id' => 'eq.' . $userId]],
            ['table' => 'referrals', 'params' => ['referrer_id' => 'eq.' . $userId]],
            ['table' => 'referrals', 'params' => ['referred_id' => 'eq.' . $userId]],
            ['table' => 'referral_rewards', 'params' => ['referrer_id' => 'eq.' . $userId]],
            ['table' => 'referral_rewards', 'params' => ['referred_id' => 'eq.' . $userId]],
            ['table' => 'email_verification_tokens', 'params' => ['user_id' => 'eq.' . $userId]],
            ['table' => 'password_reset_tokens', 'params' => ['user_id' => 'eq.' . $userId]],
            ['table' => 'security_rate_limits', 'params' => ['user_id' => 'eq.' . $userId]],
            ['table' => 'idempotency_keys', 'params' => ['user_id' => 'eq.' . $userId]],
            ['table' => 'approval_requests', 'params' => ['user_id' => 'eq.' . $userId]],
            ['table' => 'internal_transfers', 'params' => ['user_id' => 'eq.' . $userId]],
            ['table' => 'internal_transfers', 'params' => ['from_user_id' => 'eq.' . $userId]],
            ['table' => 'internal_transfers', 'params' => ['to_user_id' => 'eq.' . $userId]],
            ['table' => 'positions', 'params' => ['user_id' => 'eq.' . $userId]],
            ['table' => 'orders', 'params' => ['user_id' => 'eq.' . $userId]],
            ['table' => 'copy_trades', 'params' => ['user_id' => 'eq.' . $userId]],
        ];

        if ($deleteProfileAndAuth) {
            $deleteTargets[] = ['table' => 'wallet_balances', 'params' => ['user_id' => 'eq.' . $userId]];
            $deleteTargets[] = ['table' => 'user_settings', 'params' => ['user_id' => 'eq.' . $userId]];
            $deleteTargets[] = ['table' => 'user_sessions', 'params' => ['user_id' => 'eq.' . $userId]];
        }

        foreach ($deleteTargets as $spec) {
            $r = $supabase->delete($spec['table'], $spec['params']);
            if (!empty($r['success'])) {
                $cnt = is_array($r['data'] ?? null) ? count($r['data']) : 0;
                $deletedCounts[$spec['table']] = ($deletedCounts[$spec['table']] ?? 0) + $cnt;
            } elseif (!primex_console_is_missing_table_error($r)) {
                $warnings[] = $spec['table'];
            }
        }

        primex_console_clear_transient_settings($supabase, $userId);
        primex_console_clear_bound_addresses($userId);

        if ($deleteProfileAndAuth) {
            $authDel = $supabase->authAdminDeleteUser($userId);
            if (empty($authDel['success']) && (int)($authDel['http_code'] ?? 0) !== 404) {
                $warnings[] = 'supabase_auth';
            }
            $profDel = $supabase->delete('profiles', ['id' => 'eq.' . $userId]);
            if (empty($profDel['success'])) {
                return ['success' => false, 'error' => 'Failed deleting user profile: ' . (string)($profDel['message'] ?? 'Database error')];
            }
            if (function_exists('primex_delete_sessions_by_user')) {
                primex_delete_sessions_by_user($userId);
            }
        } else {
            primex_console_zero_user_wallets($supabase, $userId);
            if (!primex_console_is_protected_admin($profile)) {
                $supabase->update('profiles', [
                    'kyc_status' => 'NOT_SUBMITTED',
                    'updated_at' => gmdate('Y-m-d H:i:s'),
                ], ['id' => 'eq.' . $userId]);
            }
        }

        return [
            'success' => true,
            'email' => (string)($profile['email'] ?? ''),
            'deleted_counts' => $deletedCounts,
            'warnings' => array_values(array_unique($warnings)),
        ];
    }
}

if (!function_exists('primex_console_clear_user_category')) {
    function primex_console_clear_user_category(SupabaseClient $supabase, string $userId, string $category): array {
        if (!primex_console_valid_id($userId)) {
            return ['success' => false, 'error' => 'Invalid user ID format.'];
        }
        $deleted = 0;

        if ($category === 'deposits') {
            $depRowsRes = $supabase->selectAll('deposits', ['user_id' => 'eq.' . $userId, 'select' => 'id'], 1000);
            $r = $supabase->delete('deposits', ['user_id' => 'eq.' . $userId]);
            if (empty($r['success'])) {
                return ['success' => false, 'error' => (string)($r['message'] ?? 'Failed to clear user deposits.')];
            }
            $deleted = is_array($r['data'] ?? null) ? count($r['data']) : 0;
            $supabase->delete('ledger_entries', ['user_id' => 'eq.' . $userId, 'entry_type' => 'eq.DEPOSIT']);
            $supabase->delete('ledger_entries', ['user_id' => 'eq.' . $userId, 'description' => 'like.[DEPOSIT]*']);
            if (!empty($depRowsRes['success']) && is_array($depRowsRes['data'] ?? null)) {
                foreach ($depRowsRes['data'] as $dr) {
                    $did = trim((string)($dr['id'] ?? ''));
                    if ($did !== '') {
                        $supabase->delete('ledger_entries', ['reference_id' => 'eq.' . $did]);
                    }
                }
            }
        } elseif ($category === 'withdrawals') {
            $wdRowsRes = $supabase->selectAll('withdrawals', ['user_id' => 'eq.' . $userId, 'select' => 'id'], 1000);
            $r = $supabase->delete('withdrawals', ['user_id' => 'eq.' . $userId]);
            if (empty($r['success'])) {
                return ['success' => false, 'error' => (string)($r['message'] ?? 'Failed to clear user withdrawals.')];
            }
            $deleted = is_array($r['data'] ?? null) ? count($r['data']) : 0;
            $supabase->delete('ledger_entries', ['user_id' => 'eq.' . $userId, 'entry_type' => 'in.(WITHDRAWAL,REFUND)']);
            if (!empty($wdRowsRes['success']) && is_array($wdRowsRes['data'] ?? null)) {
                foreach ($wdRowsRes['data'] as $wr) {
                    $wid = trim((string)($wr['id'] ?? ''));
                    if ($wid !== '') {
                        $supabase->delete('ledger_entries', ['reference_id' => 'eq.' . $wid]);
                    }
                }
            }
        } elseif ($category === 'kyc') {
            $r = $supabase->delete('kyc_submissions', ['user_id' => 'eq.' . $userId]);
            if (empty($r['success'])) {
                return ['success' => false, 'error' => (string)($r['message'] ?? 'Failed to clear user KYC submissions.')];
            }
            $deleted = is_array($r['data'] ?? null) ? count($r['data']) : 0;
            $profRes = $supabase->select('profiles', ['id' => 'eq.' . $userId, 'limit' => '1']);
            $prof = (!empty($profRes['success']) && !empty($profRes['data'][0])) ? $profRes['data'][0] : [];
            if (!primex_console_is_protected_admin($prof)) {
                $supabase->update('profiles', [
                    'kyc_status' => 'NOT_SUBMITTED',
                    'updated_at' => gmdate('Y-m-d H:i:s'),
                ], ['id' => 'eq.' . $userId]);
            }
        } elseif ($category === 'wallets_ledger') {
            $r = $supabase->delete('ledger_entries', ['user_id' => 'eq.' . $userId]);
            $deleted = (!empty($r['success']) && is_array($r['data'] ?? null)) ? count($r['data']) : 0;
            $deleted += primex_console_zero_user_wallets($supabase, $userId);
        } elseif ($category === 'support') {
            $tickets = $supabase->selectAll('support_tickets', ['user_id' => 'eq.' . $userId, 'select' => 'id'], 1000);
            if (!empty($tickets['success']) && is_array($tickets['data'] ?? null)) {
                foreach ($tickets['data'] as $t) {
                    $tid = (string)($t['id'] ?? '');
                    if ($tid !== '') {
                        $mRes = $supabase->delete('support_messages', ['ticket_id' => 'eq.' . $tid]);
                        if (!empty($mRes['success']) && is_array($mRes['data'] ?? null)) {
                            $deleted += count($mRes['data']);
                        }
                    }
                }
            }
            $tRes = $supabase->delete('support_tickets', ['user_id' => 'eq.' . $userId]);
            $deleted += (!empty($tRes['success']) && is_array($tRes['data'] ?? null)) ? count($tRes['data']) : 0;
        } elseif ($category === 'notifications_executions') {
            $nRes = $supabase->delete('user_notifications', ['user_id' => 'eq.' . $userId]);
            $eRes = $supabase->delete('user_signal_executions', ['user_id' => 'eq.' . $userId]);
            $deleted += (!empty($nRes['success']) && is_array($nRes['data'] ?? null)) ? count($nRes['data']) : 0;
            $deleted += (!empty($eRes['success']) && is_array($eRes['data'] ?? null)) ? count($eRes['data']) : 0;
        } else {
            return ['success' => false, 'error' => 'Unsupported user category.'];
        }

        return ['success' => true, 'deleted' => $deleted];
    }
}

if (!function_exists('primex_console_purge_category')) {
    function primex_console_purge_category(SupabaseClient $supabase, string $category, string $actorId): array {
        $profilesRes = $supabase->selectAll('profiles', ['select' => 'id,email,role'], 5000);
        $profiles = (!empty($profilesRes['success']) && is_array($profilesRes['data'] ?? null)) ? $profilesRes['data'] : [];
        $protectedIds = [];
        $nonAdminIds = [];
        foreach ($profiles as $p) {
            $uid = (string)($p['id'] ?? '');
            if ($uid === '') {
                continue;
            }
            if ($uid === $actorId || primex_console_is_protected_admin($p)) {
                $protectedIds[] = $uid;
            } else {
                $nonAdminIds[] = $uid;
            }
        }
        $protectedIds = array_values(array_unique($protectedIds));

        if ($category === 'entire_admin_panel') {
            $tables = [
                ['user_signal_executions', 'id_any'],
                ['ledger_entries', 'serial'],
                ['deposits', 'id_any'],
                ['withdrawals', 'id_any'],
                ['kyc_submissions', 'id_any'],
                ['user_notifications', 'id_any'],
                ['support_messages', 'id_any'],
                ['support_tickets', 'id_any'],
                ['referrals', 'id_any'],
                ['referral_rewards', 'id_any'],
                ['trading_signals', 'id_any'],
                ['trading_signal_history', 'id_any'],
                ['admin_audit_logs', 'serial'],
                ['email_verification_tokens', 'id_any'],
                ['password_reset_tokens', 'id_any'],
                ['internal_transfers', 'id_any'],
                ['orders', 'id_any'],
                ['positions', 'id_any'],
                ['copy_trades', 'id_any'],
                ['security_rate_limits', 'id_any'],
                ['idempotency_keys', 'idempotency'],
                ['approval_requests', 'id_any'],
                ['marketing_claims', 'id_any'],
            ];
            $totalRows = 0;
            $errors = [];
            foreach ($tables as [$tName, $tMode]) {
                $r = primex_console_delete_all_rows($supabase, $tName, $tMode);
                $totalRows += (int)$r['deleted'];
                if (empty($r['success']) && !empty($r['error'])) {
                    $errors[] = $tName . ': ' . $r['error'];
                }
            }

            // Delete all non-admin users cleanly (wallets, settings, sessions, Auth, profiles)
            $deletedUsers = 0;
            foreach ($nonAdminIds as $uid) {
                $supabase->delete('wallet_balances', ['user_id' => 'eq.' . $uid]);
                $supabase->delete('user_settings', ['user_id' => 'eq.' . $uid]);
                $supabase->delete('user_sessions', ['user_id' => 'eq.' . $uid]);
                $supabase->authAdminDeleteUser($uid);
                $pDel = $supabase->delete('profiles', ['id' => 'eq.' . $uid]);
                if (!empty($pDel['success'])) {
                    $deletedUsers++;
                }
                if (function_exists('primex_delete_sessions_by_user')) {
                    primex_delete_sessions_by_user($uid);
                }
            }

            primex_console_clear_transient_settings($supabase);
            primex_console_clear_bound_addresses(null, $protectedIds);
            primex_console_clear_signal_caches();
            if (function_exists('primex_clear_file_logs')) {
                primex_clear_file_logs();
            }

            return [
                'success' => empty($errors),
                'summary' => "Full admin panel reset completed: {$deletedUsers} non-admin user(s) and {$totalRows} database records cleared. Admin accounts, SMTP settings, and deposit configuration were preserved.",
                'error' => empty($errors) ? null : implode('; ', $errors),
            ];
        }

        if ($category === 'all_users') {
            $deletedUsers = 0;
            $errors = [];
            foreach ($nonAdminIds as $uid) {
                $res = primex_console_clear_user_data($supabase, $uid, true, $actorId);
                if (!empty($res['success'])) {
                    $deletedUsers++;
                } else {
                    $errors[] = $uid . ': ' . (string)($res['error'] ?? 'Failed');
                }
            }
            return [
                'success' => empty($errors),
                'summary' => "Deleted {$deletedUsers} non-admin user account(s) along with all their associated deposits, withdrawals, KYC records, wallets, and activity.",
                'error' => empty($errors) ? null : implode('; ', array_slice($errors, 0, 5)),
            ];
        }

        if ($category === 'all_deposits') {
            $r = primex_console_delete_all_rows($supabase, 'deposits', 'id_any');
            $supabase->delete('ledger_entries', ['entry_type' => 'eq.DEPOSIT']);
            $supabase->delete('ledger_entries', ['description' => 'like.[DEPOSIT]*']);
            return [
                'success' => (bool)$r['success'],
                'summary' => "Cleared {$r['deleted']} deposit record(s) and matching deposit ledger entries from the platform.",
                'error' => $r['error'],
            ];
        }

        if ($category === 'all_withdrawals') {
            $r = primex_console_delete_all_rows($supabase, 'withdrawals', 'id_any');
            $supabase->delete('ledger_entries', ['entry_type' => 'in.(WITHDRAWAL,REFUND)']);
            return [
                'success' => (bool)$r['success'],
                'summary' => "Cleared {$r['deleted']} withdrawal record(s) and matching withdrawal ledger entries from the platform.",
                'error' => $r['error'],
            ];
        }

        if ($category === 'all_kyc') {
            $r = primex_console_delete_all_rows($supabase, 'kyc_submissions', 'id_any');
            foreach ($nonAdminIds as $uid) {
                $supabase->update('profiles', [
                    'kyc_status' => 'NOT_SUBMITTED',
                    'updated_at' => gmdate('Y-m-d H:i:s'),
                ], ['id' => 'eq.' . $uid]);
            }
            return [
                'success' => (bool)$r['success'],
                'summary' => "Cleared {$r['deleted']} KYC submission(s) and reset non-admin user KYC statuses to NOT_SUBMITTED.",
                'error' => $r['error'],
            ];
        }

        if ($category === 'all_signals') {
            $r1 = primex_console_delete_all_rows($supabase, 'user_signal_executions', 'id_any');
            $r2 = primex_console_delete_all_rows($supabase, 'trading_signals', 'id_any');
            $r3 = primex_console_delete_all_rows($supabase, 'trading_signal_history', 'id_any');
            primex_console_clear_transient_settings($supabase, null, null);
            primex_console_clear_signal_caches();
            $total = (int)$r1['deleted'] + (int)$r2['deleted'] + (int)$r3['deleted'];
            return [
                'success' => (bool)($r1['success'] && $r2['success'] && $r3['success']),
                'summary' => "Cleared {$total} live signal, archived history, and user signal execution record(s).",
                'error' => $r2['error'] ?? $r3['error'] ?? $r1['error'] ?? null,
            ];
        }

        if ($category === 'all_support') {
            $r1 = primex_console_delete_all_rows($supabase, 'support_messages', 'id_any');
            $r2 = primex_console_delete_all_rows($supabase, 'support_tickets', 'id_any');
            return [
                'success' => (bool)($r1['success'] && $r2['success']),
                'summary' => "Cleared {$r2['deleted']} support ticket(s) and {$r1['deleted']} chat message(s).",
                'error' => $r2['error'] ?? $r1['error'] ?? null,
            ];
        }

        if ($category === 'all_wallets_ledger') {
            $r1 = primex_console_delete_all_rows($supabase, 'ledger_entries', 'serial');
            $zeroed = 0;
            foreach ($nonAdminIds as $uid) {
                $zeroed += primex_console_zero_user_wallets($supabase, $uid);
            }
            return [
                'success' => (bool)$r1['success'],
                'summary' => "Cleared {$r1['deleted']} ledger entry(ies) and reset {$zeroed} non-admin wallet balance record(s) to $0.00.",
                'error' => $r1['error'],
            ];
        }

        if ($category === 'all_notifications_logs') {
            $r1 = primex_console_delete_all_rows($supabase, 'user_notifications', 'id_any');
            $r2 = primex_console_delete_all_rows($supabase, 'admin_audit_logs', 'serial');
            $supabase->delete('system_settings', ['setting_key' => 'like.notif_read_state:%']);
            if (function_exists('primex_clear_file_logs')) {
                primex_clear_file_logs();
            }
            return [
                'success' => (bool)($r1['success'] && $r2['success']),
                'summary' => "Cleared {$r1['deleted']} user notification(s), {$r2['deleted']} admin audit log(s), and server log files.",
                'error' => $r1['error'] ?? $r2['error'] ?? null,
            ];
        }

        return ['success' => false, 'summary' => '', 'error' => 'Unsupported purge category.'];
    }
}

if (!function_exists('primex_console_delete_single_record')) {
    function primex_console_delete_single_record(SupabaseClient $supabase, string $type, string $recordId): array {
        if ($type === 'ledger') {
            if (!ctype_digit($recordId) || (int)$recordId <= 0) {
                return ['success' => false, 'error' => 'Invalid numeric ledger ID.'];
            }
            $r = $supabase->delete('ledger_entries', ['id' => 'eq.' . (int)$recordId]);
            if (empty($r['success'])) {
                return ['success' => false, 'error' => (string)($r['message'] ?? 'Failed to delete ledger entry.')];
            }
            return ['success' => true, 'summary' => "Deleted ledger entry #{$recordId}."];
        }

        if (!primex_console_valid_id($recordId)) {
            return ['success' => false, 'error' => 'Invalid record ID format.'];
        }

        if ($type === 'deposit') {
            $r = $supabase->delete('deposits', ['id' => 'eq.' . $recordId]);
            if (empty($r['success'])) {
                return ['success' => false, 'error' => (string)($r['message'] ?? 'Failed to delete deposit record.')];
            }
            $supabase->delete('ledger_entries', ['reference_id' => 'eq.' . $recordId]);
            return ['success' => true, 'summary' => "Deleted deposit record {$recordId} and its ledger reference."];
        }

        if ($type === 'withdrawal') {
            $r = $supabase->delete('withdrawals', ['id' => 'eq.' . $recordId]);
            if (empty($r['success'])) {
                return ['success' => false, 'error' => (string)($r['message'] ?? 'Failed to delete withdrawal record.')];
            }
            $supabase->delete('ledger_entries', ['reference_id' => 'eq.' . $recordId]);
            return ['success' => true, 'summary' => "Deleted withdrawal record {$recordId} and its ledger reference."];
        }

        if ($type === 'kyc') {
            $existing = $supabase->select('kyc_submissions', ['id' => 'eq.' . $recordId, 'limit' => '1']);
            $targetUserId = (!empty($existing['success']) && !empty($existing['data'][0]['user_id']))
                ? (string)$existing['data'][0]['user_id']
                : '';
            $r = $supabase->delete('kyc_submissions', ['id' => 'eq.' . $recordId]);
            if (empty($r['success'])) {
                return ['success' => false, 'error' => (string)($r['message'] ?? 'Failed to delete KYC submission.')];
            }
            if ($targetUserId !== '') {
                primex_console_sync_user_kyc_status($supabase, $targetUserId);
            }
            return ['success' => true, 'summary' => "Deleted KYC submission {$recordId}."];
        }

        if ($type === 'signal') {
            $supabase->delete('user_signal_executions', ['signal_id' => 'eq.' . $recordId]);
            $r1 = $supabase->delete('trading_signals', ['id' => 'eq.' . $recordId]);
            $r2 = $supabase->delete('trading_signal_history', ['id' => 'eq.' . $recordId]);
            primex_console_clear_transient_settings($supabase, null, $recordId);
            primex_console_clear_signal_caches($recordId);
            if (empty($r1['success']) && (empty($r2['success']) && !primex_console_is_missing_table_error($r2))) {
                return ['success' => false, 'error' => (string)($r1['message'] ?? $r2['message'] ?? 'Failed to delete signal record.')];
            }
            return ['success' => true, 'summary' => "Deleted signal record {$recordId}."];
        }

        if ($type === 'support_ticket') {
            $supabase->delete('support_messages', ['ticket_id' => 'eq.' . $recordId]);
            $r = $supabase->delete('support_tickets', ['id' => 'eq.' . $recordId]);
            if (empty($r['success'])) {
                return ['success' => false, 'error' => (string)($r['message'] ?? 'Failed to delete support ticket.')];
            }
            return ['success' => true, 'summary' => "Deleted support ticket {$recordId} and its messages."];
        }

        return ['success' => false, 'error' => 'Unsupported record type.'];
    }
}

if (!function_exists('primex_console_load_data_browser')) {
    function primex_console_load_data_browser(SupabaseClient $supabase, string $activeTab, string $inspectUserId = '', string $userQuery = ''): array {
        $empty = [
            'counts' => [
                'total_users' => 0,
                'non_admin_users' => 0,
                'admin_users' => 0,
                'deposits' => 0,
                'withdrawals' => 0,
                'kyc' => 0,
                'signals' => 0,
                'support_tickets' => 0,
                'ledger_entries' => 0,
                'notifications' => 0,
            ],
            'users' => [],
            'deposits' => [],
            'withdrawals' => [],
            'kyc' => [],
            'signals' => [],
            'support' => [],
            'inspected' => null,
            'error' => null,
        ];
        if (!$supabase->isConfigured()) {
            $empty['error'] = 'Supabase REST backend is not configured.';
            return $empty;
        }

        $batch = $supabase->selectMany([
            'profiles' => ['table' => 'profiles', 'params' => ['select' => 'id,email,first_name,last_name,role,is_active,kyc_status,created_at', 'order' => 'created_at.desc', 'limit' => '1000']],
            'wallets' => ['table' => 'wallet_balances', 'params' => ['select' => 'user_id,wallet_type,asset,balance,available_balance', 'limit' => '5000']],
            'deposits' => ['table' => 'deposits', 'params' => ['select' => 'id,user_id,asset,network,amount,status,tx_hash,created_at', 'order' => 'created_at.desc', 'limit' => '2000']],
            'withdrawals' => ['table' => 'withdrawals', 'params' => ['select' => 'id,user_id,asset,network,amount,net_amount,status,destination_address,created_at', 'order' => 'created_at.desc', 'limit' => '2000']],
            'kyc' => ['table' => 'kyc_submissions', 'params' => ['select' => 'id,user_id,legal_name,country,document_type,status,created_at', 'order' => 'created_at.desc', 'limit' => '2000']],
            'signals' => ['table' => 'trading_signals', 'params' => ['select' => 'id,symbol,direction,status,profit_percentage,published_at,expires_at,created_at', 'order' => 'created_at.desc', 'limit' => '1000']],
            'signal_history' => ['table' => 'trading_signal_history', 'params' => ['select' => 'id,symbol,direction,status,profit_percentage,published_at,expires_at,created_at', 'order' => 'created_at.desc', 'limit' => '1000']],
            'support' => ['table' => 'support_tickets', 'params' => ['select' => 'id,user_id,subject,priority,status,created_at,updated_at', 'order' => 'created_at.desc', 'limit' => '2000']],
            'ledger_head' => ['table' => 'ledger_entries', 'params' => ['select' => 'id', 'limit' => '5000']],
            'notif_head' => ['table' => 'user_notifications', 'params' => ['select' => 'id', 'limit' => '5000']],
        ]);

        $rows = static function (array $res): array {
            return (!empty($res['success']) && is_array($res['data'] ?? null)) ? $res['data'] : [];
        };

        $profiles = $rows($batch['profiles'] ?? []);
        $wallets = $rows($batch['wallets'] ?? []);
        $deposits = $rows($batch['deposits'] ?? []);
        $withdrawals = $rows($batch['withdrawals'] ?? []);
        $kyc = $rows($batch['kyc'] ?? []);
        $signalsLive = $rows($batch['signals'] ?? []);
        $signalsHist = $rows($batch['signal_history'] ?? []);
        $support = $rows($batch['support'] ?? []);
        $ledgerHead = $rows($batch['ledger_head'] ?? []);
        $notifHead = $rows($batch['notif_head'] ?? []);

        $emailMap = [];
        $walletSumMap = [];
        foreach ($wallets as $w) {
            $uid = (string)($w['user_id'] ?? '');
            if ($uid !== '') {
                $walletSumMap[$uid] = ($walletSumMap[$uid] ?? 0.0) + max(0.0, (float)($w['balance'] ?? $w['available_balance'] ?? 0));
            }
        }
        $depCountMap = [];
        foreach ($deposits as $d) {
            $uid = (string)($d['user_id'] ?? '');
            if ($uid !== '') $depCountMap[$uid] = ($depCountMap[$uid] ?? 0) + 1;
        }
        $wdCountMap = [];
        foreach ($withdrawals as $w) {
            $uid = (string)($w['user_id'] ?? '');
            if ($uid !== '') $wdCountMap[$uid] = ($wdCountMap[$uid] ?? 0) + 1;
        }
        $kycCountMap = [];
        foreach ($kyc as $k) {
            $uid = (string)($k['user_id'] ?? '');
            if ($uid !== '') $kycCountMap[$uid] = ($kycCountMap[$uid] ?? 0) + 1;
        }

        $nonAdminUsers = 0;
        $adminUsers = 0;
        $usersOut = [];
        $qLower = strtolower(trim($userQuery));
        foreach ($profiles as $p) {
            $uid = (string)($p['id'] ?? '');
            $email = (string)($p['email'] ?? '');
            $emailMap[$uid] = $email;
            $isAdmin = primex_console_is_protected_admin($p);
            if ($isAdmin) {
                $adminUsers++;
            } else {
                $nonAdminUsers++;
            }

            $fullName = trim((string)($p['first_name'] ?? '') . ' ' . (string)($p['last_name'] ?? ''));
            if ($qLower !== '') {
                $haystack = strtolower($email . ' ' . $uid . ' ' . $fullName . ' ' . (string)($p['role'] ?? ''));
                if (strpos($haystack, $qLower) === false) {
                    continue;
                }
            }
            $p['full_name'] = $fullName;
            $p['is_protected_admin'] = $isAdmin;
            $p['wallet_total'] = round($walletSumMap[$uid] ?? 0.0, 2);
            $p['deposit_count'] = $depCountMap[$uid] ?? 0;
            $p['withdrawal_count'] = $wdCountMap[$uid] ?? 0;
            $p['kyc_count'] = $kycCountMap[$uid] ?? 0;
            $usersOut[] = $p;
        }

        // Merge signals (live + archived history deduplicated by id)
        $signalsById = [];
        foreach ($signalsLive as $s) {
            $sid = (string)($s['id'] ?? '');
            if ($sid !== '') {
                $s['_source'] = 'LIVE';
                $signalsById[$sid] = $s;
            }
        }
        foreach ($signalsHist as $s) {
            $sid = (string)($s['id'] ?? '');
            if ($sid !== '' && !isset($signalsById[$sid])) {
                $s['_source'] = 'HISTORY';
                $signalsById[$sid] = $s;
            }
        }
        $mergedSignals = array_values($signalsById);

        $attachEmail = static function (array $list, array $map, int $limit = 150): array {
            $out = [];
            foreach (array_slice($list, 0, $limit) as $row) {
                $uid = (string)($row['user_id'] ?? '');
                $row['user_email'] = $map[$uid] ?? ($uid !== '' ? $uid : 'Unknown');
                $out[] = $row;
            }
            return $out;
        };

        $inspected = null;
        if ($inspectUserId !== '' && primex_console_valid_id($inspectUserId)) {
            $targetProfile = null;
            foreach ($profiles as $p) {
                if ((string)($p['id'] ?? '') === $inspectUserId) {
                    $targetProfile = $p;
                    break;
                }
            }
            if ($targetProfile !== null) {
                $uBatch = $supabase->selectMany([
                    'wallets' => ['table' => 'wallet_balances', 'params' => ['user_id' => 'eq.' . $inspectUserId, 'order' => 'wallet_type.asc', 'limit' => '50']],
                    'deposits' => ['table' => 'deposits', 'params' => ['user_id' => 'eq.' . $inspectUserId, 'order' => 'created_at.desc', 'limit' => '200']],
                    'withdrawals' => ['table' => 'withdrawals', 'params' => ['user_id' => 'eq.' . $inspectUserId, 'order' => 'created_at.desc', 'limit' => '200']],
                    'kyc' => ['table' => 'kyc_submissions', 'params' => ['user_id' => 'eq.' . $inspectUserId, 'order' => 'created_at.desc', 'limit' => '50']],
                    'support' => ['table' => 'support_tickets', 'params' => ['user_id' => 'eq.' . $inspectUserId, 'order' => 'created_at.desc', 'limit' => '100']],
                    'ledger' => ['table' => 'ledger_entries', 'params' => ['user_id' => 'eq.' . $inspectUserId, 'order' => 'created_at.desc', 'limit' => '200']],
                    'executions' => ['table' => 'user_signal_executions', 'params' => ['user_id' => 'eq.' . $inspectUserId, 'order' => 'created_at.desc', 'limit' => '100']],
                    'notifications' => ['table' => 'user_notifications', 'params' => ['user_id' => 'eq.' . $inspectUserId, 'order' => 'created_at.desc', 'limit' => '100']],
                ]);
                $uWallets = $rows($uBatch['wallets'] ?? []);
                $uTotalBal = 0.0;
                foreach ($uWallets as $uw) {
                    $uTotalBal += max(0.0, (float)($uw['balance'] ?? $uw['available_balance'] ?? 0));
                }
                $targetProfile['is_protected_admin'] = primex_console_is_protected_admin($targetProfile);
                $targetProfile['wallet_total'] = round($uTotalBal, 2);
                $inspected = [
                    'profile' => $targetProfile,
                    'wallets' => $uWallets,
                    'deposits' => $rows($uBatch['deposits'] ?? []),
                    'withdrawals' => $rows($uBatch['withdrawals'] ?? []),
                    'kyc' => $rows($uBatch['kyc'] ?? []),
                    'support' => $rows($uBatch['support'] ?? []),
                    'ledger' => $rows($uBatch['ledger'] ?? []),
                    'executions' => $rows($uBatch['executions'] ?? []),
                    'notifications' => $rows($uBatch['notifications'] ?? []),
                ];
            }
        }

        return [
            'counts' => [
                'total_users' => count($profiles),
                'non_admin_users' => $nonAdminUsers,
                'admin_users' => $adminUsers,
                'deposits' => count($deposits),
                'withdrawals' => count($withdrawals),
                'kyc' => count($kyc),
                'signals' => count($mergedSignals),
                'support_tickets' => count($support),
                'ledger_entries' => count($ledgerHead),
                'notifications' => count($notifHead),
            ],
            'users' => array_slice($usersOut, 0, 200),
            'deposits' => $attachEmail($deposits, $emailMap, 150),
            'withdrawals' => $attachEmail($withdrawals, $emailMap, 150),
            'kyc' => $attachEmail($kyc, $emailMap, 150),
            'signals' => array_slice($mergedSignals, 0, 150),
            'support' => $attachEmail($support, $emailMap, 150),
            'inspected' => $inspected,
            'error' => null,
        ];
    }
}
