<?php
/**
 * AlphaVest signal lifecycle helpers.
 * Expired signal records are archived to trading_signal_history before removal
 * from the live trading_signals table. This helper is intentionally idempotent:
 * the database scheduler remains the primary path, and this request-time fallback
 * only handles records still left in the live table after their expiry time.
 */
if (!function_exists('alphavest_archive_expired_signals')) {
    function alphavest_archive_expired_signals($supabase): int {
        if (!$supabase || !method_exists($supabase, 'select')) return 0;

        $nowUtc = gmdate('Y-m-d H:i:sP');
        $expiredRes = $supabase->select('trading_signals', [
            'status' => 'in.(PUBLISHED,ACTIVE,SCHEDULED)',
            'expires_at' => 'lte.' . $nowUtc,
            'select' => '*',
            'order' => 'expires_at.asc',
            'limit' => '500'
        ]);
        if (!$expiredRes['success'] || !is_array($expiredRes['data'])) return 0;

        $archived = 0;
        foreach ($expiredRes['data'] as $signal) {
            $signalId = trim((string)($signal['id'] ?? ''));
            if ($signalId === '') continue;

            // Snapshot user_signal_executions before deleting from trading_signals so
            // foreign key ON DELETE CASCADE never erases historical confirmation metrics.
            try {
                $execSnapRes = $supabase->selectAll('user_signal_executions', [
                    'signal_id' => 'eq.' . $signalId,
                    'select' => '*',
                    'order' => 'executed_at.asc'
                ], 2000);
                if (!empty($execSnapRes['success']) && !empty($execSnapRes['data']) && is_array($execSnapRes['data'])) {
                    $supabase->upsert('system_settings', [[
                        'setting_key' => 'signal_exec_snapshot:' . $signalId,
                        'setting_value' => json_encode($execSnapRes['data'], JSON_UNESCAPED_SLASHES),
                        'description' => 'Archived execution snapshot for ' . $signalId,
                        'updated_at' => gmdate('Y-m-d H:i:s')
                    ]], 'setting_key');
                }
            } catch (Throwable $e) {}

            // If the archive already contains this signal, simply remove the live
            // copy. This makes retries safe after a partially completed operation.
            $historyExisting = $supabase->select('trading_signal_history', [
                'id' => 'eq.' . $signalId,
                'select' => 'id',
                'limit' => '1'
            ]);
            if ($historyExisting['success'] && !empty($historyExisting['data'][0])) {
                $del = $supabase->delete('trading_signals', ['id' => 'eq.' . $signalId]);
                if ($del['success']) $archived++;
                continue;
            }

            $historyPayload = $signal;
            $historyPayload['status'] = 'EXPIRED';
            $historyPayload['archived_at'] = gmdate('Y-m-d H:i:sP');

            // Prefer the complete original row. If an older history schema does not
            // have archived_at, retry with the exact live-signal columns only.
            $historyWrite = $supabase->upsert('trading_signal_history', [$historyPayload], 'id');
            if (!$historyWrite['success']) {
                unset($historyPayload['archived_at']);
                $historyWrite = $supabase->upsert('trading_signal_history', [$historyPayload], 'id');
            }
            if (!$historyWrite['success']) {
                $historyPayload = [];
                foreach ([
                    'id','symbol','direction','entry_price_min','entry_price_max',
                    'target_price_1','target_price_2','stop_loss','status',
                    'duration_minutes','daily_slot','profit_percentage',
                    'timezone_label','scheduled_at','published_at','expires_at','created_at'
                ] as $column) {
                    if (array_key_exists($column, $signal)) $historyPayload[$column] = $signal[$column];
                }
                $historyPayload['status'] = 'EXPIRED';
                $historyWrite = $supabase->upsert('trading_signal_history', [$historyPayload], 'id');
            }

            if ($historyWrite['success']) {
                $del = $supabase->delete('trading_signals', ['id' => 'eq.' . $signalId]);
                if ($del['success']) {
                    $archived++;
                    continue;
                }
            }

            // Even if archival is temporarily unavailable, mark the signal expired
            // so it can never reappear in the live list. The next request retries
            // archival while the record remains outside the active UI.
            $supabase->update('trading_signals', ['status' => 'EXPIRED'], ['id' => 'eq.' . $signalId]);
        }

        return $archived;
    }
}

if (!function_exists('alphavest_pkt_datetime')) {
    function alphavest_pkt_datetime($value): string {
        $raw = trim((string)$value);
        if ($raw === '') return '';
        try {
            $dt = new DateTime($raw);
            $dt->setTimezone(new DateTimeZone('Asia/Karachi'));
            return $dt->format('d M Y, h:i A') . ' PKT';
        } catch (Throwable $e) {
            return $raw;
        }
    }
}

if (!function_exists('primex_ensure_daily_and_additional_signals')) {
    /**
     * Ensures Daily Slot #1 (6:00 PM PKT), Daily Slot #2 (8:00 PM PKT), and
     * Additional Signal Slot #3 (9:30 PM PKT, sig_add_YYYYMMDD_3, $4 fixed)
     * exist in trading_signals for today's active cycle (or tomorrow's cycle once
     * today's 9:30 PM session window finishes). Only persists valid DB columns.
     */
    function primex_ensure_daily_and_additional_signals($supabase, bool $useShortCooldown = false): array {
        if (!$supabase || !method_exists($supabase, 'select') || !$supabase->isConfigured()) {
            return [];
        }

        $tz = new DateTimeZone('Asia/Karachi');
        $utcTz = new DateTimeZone('UTC');
        $now = new DateTime('now', $tz);
        $nowTs = $now->getTimestamp();
        $today = $now->format('Y-m-d');
        $tomorrowDate = (clone $now)->modify('+1 day')->format('Y-m-d');

        // Allow notifications polling to skip full ensure round-trips within 30s
        // EXCEPT during the 3 minutes around 18:00, 20:00, and 21:30 PKT slot openings.
        if ($useShortCooldown) {
            $hm = ((int)$now->format('H') * 60) + (int)$now->format('i');
            $nearBoundary = (abs($hm - 18 * 60) <= 3) || (abs($hm - 20 * 60) <= 3) || (abs($hm - (21 * 60 + 30)) <= 3);
            if (!$nearBoundary) {
                $stampFile = rtrim(sys_get_temp_dir(), '/\\') . '/primex_sig_ensure_ts.txt';
                $lastRun = @is_file($stampFile) ? (int)@file_get_contents($stampFile) : 0;
                if ($lastRun > 0 && (time() - $lastRun) < 30) {
                    $quickRes = $supabase->select('trading_signals', [
                        'select' => '*',
                        'order' => 'created_at.desc',
                        'limit' => '500'
                    ]);
                    return ($quickRes['success'] && is_array($quickRes['data'])) ? $quickRes['data'] : [];
                }
            }
        }

        $sigRes = $supabase->select('trading_signals', [
            'select' => '*',
            'order' => 'created_at.desc',
            'limit' => '500'
        ]);
        $allSignals = ($sigRes['success'] && is_array($sigRes['data'])) ? $sigRes['data'] : [];

        // Also inspect latest archived history rows so templates preserve admin pair/duration preferences
        $templatesBySlot = [1 => null, 2 => null, 3 => null];
        foreach ($allSignals as $existingSignal) {
            $existingId = trim((string)($existingSignal['id'] ?? ''));
            if (strpos($existingId, 'sig_test_') === 0) continue;
            $slot = (int)($existingSignal['daily_slot'] ?? 0);
            if (in_array($slot, [1, 2, 3], true) && $templatesBySlot[$slot] === null) {
                $templatesBySlot[$slot] = $existingSignal;
            }
        }
        if ($templatesBySlot[1] === null || $templatesBySlot[2] === null || $templatesBySlot[3] === null) {
            $histRes = $supabase->select('trading_signal_history', [
                'daily_slot' => 'in.(1,2,3)',
                'select' => 'id,symbol,direction,entry_price_min,entry_price_max,target_price_1,target_price_2,stop_loss,duration_minutes,daily_slot,profit_percentage',
                'order' => 'expires_at.desc',
                'limit' => '30'
            ]);
            if (!empty($histRes['success']) && is_array($histRes['data'])) {
                foreach ($histRes['data'] as $histRow) {
                    $hid = trim((string)($histRow['id'] ?? ''));
                    if (strpos($hid, 'sig_test_') === 0) continue;
                    $hSlot = (int)($histRow['daily_slot'] ?? 0);
                    if (in_array($hSlot, [1, 2, 3], true) && $templatesBySlot[$hSlot] === null) {
                        $templatesBySlot[$hSlot] = $histRow;
                    }
                }
            }
        }

        $todaySlot3End = (clone $now);
        $todaySlot3End->setTime(21, 30, 0);
        $slot3TemplateDuration = $templatesBySlot[3] ? max(1, (int)($templatesBySlot[3]['duration_minutes'] ?? 15)) : 15;
        $todaySlot3End->modify('+' . $slot3TemplateDuration . ' minutes');
        $dailyCycleFinished = $nowTs >= $todaySlot3End->getTimestamp();
        $ensureDate = $dailyCycleFinished ? $tomorrowDate : $today;

        $slotSchedules = [
            1 => ['hour' => 18, 'minute' => 0,  'prefix' => 'sig_daily_', 'pct' => 1.67],
            2 => ['hour' => 20, 'minute' => 0,  'prefix' => 'sig_daily_', 'pct' => 1.67],
            3 => ['hour' => 21, 'minute' => 30, 'prefix' => 'sig_add_',   'pct' => 0.0],
        ];

        foreach ($slotSchedules as $ensureSlot => $cfg) {
            $sessionStart = new DateTime($ensureDate . sprintf(' %02d:%02d:00', $cfg['hour'], $cfg['minute']), $tz);
            $canonicalId = $cfg['prefix'] . $sessionStart->format('Ymd') . '_' . $ensureSlot;
            $foundForDay = false;
            $foundIndex = null;

            foreach ($allSignals as $idx => $existingSignal) {
                $existingId = (string)($existingSignal['id'] ?? '');
                if ($existingId === $canonicalId) {
                    $foundForDay = true;
                    $foundIndex = $idx;
                    break;
                }
            }

            if (!$foundForDay) {
                foreach ($allSignals as $idx => $existingSignal) {
                    $existingId = (string)($existingSignal['id'] ?? '');
                    if (strpos($existingId, 'sig_test_') === 0) continue;
                    if ((int)($existingSignal['daily_slot'] ?? 0) !== $ensureSlot) continue;
                    $candidate = (string)($existingSignal['scheduled_at'] ?? $existingSignal['published_at'] ?? '');
                    if ($candidate === '') continue;
                    try {
                        $candidateUtc = new DateTime($candidate, $utcTz);
                        $candidateUtc->setTimezone($tz);
                        if ($candidateUtc->format('Y-m-d') === $sessionStart->format('Y-m-d')) {
                            $foundForDay = true;
                            $foundIndex = $idx;
                            break;
                        }
                    } catch (Throwable $e) {}
                }
            }

            $template = $templatesBySlot[$ensureSlot] ?? ($templatesBySlot[1] ?? $templatesBySlot[2]);
            if ($template === null) {
                $template = [
                    'symbol' => $ensureSlot === 3 ? 'ETH/USDT' : 'BTC/USDT',
                    'direction' => 'BUY',
                    'entry_price_min' => 0,
                    'entry_price_max' => 0,
                    'target_price_1' => 0,
                    'target_price_2' => 0,
                    'stop_loss' => 0,
                    'profit_percentage' => $cfg['pct'],
                    'duration_minutes' => 15,
                ];
            }

            $templateDuration = max(1, (int)($template['duration_minutes'] ?? 15));
            $sessionEnd = (clone $sessionStart)->modify('+' . $templateDuration . ' minutes');
            $isLiveNow = ($ensureDate === $today && $nowTs >= $sessionStart->getTimestamp() && $nowTs < $sessionEnd->getTimestamp());

            // Do not re-create an already finished session on the current calendar day
            if (!$foundForDay && $ensureDate === $today && $nowTs >= $sessionEnd->getTimestamp()) {
                continue;
            }

            if (!$foundForDay) {
                $utcStart = (clone $sessionStart)->setTimezone($utcTz);
                $utcEnd = (clone $sessionEnd)->setTimezone($utcTz);
                $payload = [
                    'id' => $canonicalId,
                    'symbol' => (string)($template['symbol'] ?? ($ensureSlot === 3 ? 'ETH/USDT' : 'BTC/USDT')),
                    'direction' => (string)($template['direction'] ?? 'BUY'),
                    'entry_price_min' => (float)($template['entry_price_min'] ?? 0),
                    'entry_price_max' => (float)($template['entry_price_max'] ?? 0),
                    'target_price_1' => (float)($template['target_price_1'] ?? 0),
                    'target_price_2' => (float)($template['target_price_2'] ?? 0),
                    'stop_loss' => (float)($template['stop_loss'] ?? 0),
                    'status' => $isLiveNow ? 'PUBLISHED' : 'SCHEDULED',
                    'duration_minutes' => $templateDuration,
                    'daily_slot' => $ensureSlot,
                    'profit_percentage' => $cfg['pct'],
                    'timezone_label' => 'GLOBAL — ALL COUNTRIES (PKT)',
                    'scheduled_at' => $utcStart->format('Y-m-d H:i:sP'),
                    'published_at' => $utcStart->format('Y-m-d H:i:sP'),
                    'expires_at' => $utcEnd->format('Y-m-d H:i:sP'),
                    'created_at' => gmdate('Y-m-d H:i:s')
                ];
                $createDaily = $supabase->upsert('trading_signals', [$payload], 'id');
                if (empty($createDaily['success'])) {
                    $corePayload = $payload;
                    unset($corePayload['timezone_label'], $corePayload['scheduled_at']);
                    $createDaily = $supabase->upsert('trading_signals', [$corePayload], 'id');
                }
                if (!empty($createDaily['success'])) {
                    $savedRow = !empty($createDaily['data'][0]) && is_array($createDaily['data'][0]) ? $createDaily['data'][0] : $payload;
                    $allSignals[] = $savedRow;
                }
            } else {
                $existing = $allSignals[$foundIndex] ?? null;
                if ($existing && $ensureDate === $today) {
                    $existingStatus = strtoupper((string)($existing['status'] ?? ''));
                    $storedStart = (string)($existing['scheduled_at'] ?? $existing['published_at'] ?? '');
                    $storedStartMismatch = false;
                    if ($storedStart !== '') {
                        try {
                            $storedStartDt = new DateTime($storedStart, $utcTz);
                            $storedStartMismatch = abs($storedStartDt->getTimestamp() - $sessionStart->getTimestamp()) > 60;
                        } catch (Throwable $e) {
                            $storedStartMismatch = true;
                        }
                    }
                    $storedExpires = (string)($existing['expires_at'] ?? '');
                    $storedExpired = false;
                    if ($storedExpires !== '') {
                        try { $storedExpired = (new DateTime($storedExpires, $utcTz))->getTimestamp() <= $nowTs; } catch (Throwable $e) {}
                    }
                    $withinOrBeforeSession = $nowTs < $sessionEnd->getTimestamp();
                    if ($withinOrBeforeSession && ($storedStartMismatch || $existingStatus === 'EXPIRED' || $storedExpired || $existingStatus === 'CANCELLED')) {
                        $utcStart = (clone $sessionStart)->setTimezone($utcTz);
                        $utcEnd = (clone $sessionEnd)->setTimezone($utcTz);
                        $repair = [
                            'status' => $isLiveNow ? 'PUBLISHED' : 'SCHEDULED',
                            'duration_minutes' => $templateDuration,
                            'profit_percentage' => $cfg['pct'],
                            'scheduled_at' => $utcStart->format('Y-m-d H:i:sP'),
                            'published_at' => $utcStart->format('Y-m-d H:i:sP'),
                            'expires_at' => $utcEnd->format('Y-m-d H:i:sP'),
                            'timezone_label' => 'GLOBAL — ALL COUNTRIES (PKT)'
                        ];
                        $repairRes = $supabase->update('trading_signals', $repair, ['id' => 'eq.' . (string)$existing['id']]);
                        if (!empty($repairRes['success'])) {
                            $allSignals[$foundIndex] = array_merge($existing, $repair);
                        }
                    } elseif ($isLiveNow && $existingStatus === 'SCHEDULED') {
                        $supabase->update('trading_signals', ['status' => 'PUBLISHED'], ['id' => 'eq.' . (string)$existing['id']]);
                        $allSignals[$foundIndex]['status'] = 'PUBLISHED';
                    }
                }
            }
        }

        if ($useShortCooldown) {
            @file_put_contents(rtrim(sys_get_temp_dir(), '/\\') . '/primex_sig_ensure_ts.txt', (string)time(), LOCK_EX);
        }

        return $allSignals;
    }
}

