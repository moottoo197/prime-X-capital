<?php
/**
 * Prime X Capital - Reusable Server-Side Hostinger SMTP Mailer
 *
 * Reads configuration strictly from server-side environment variables and
 * admin-protected Supabase `system_settings`. Never exposes credentials or
 * raw SMTP protocol diagnostics to callers or browser responses.
 */

declare(strict_types=1);

require_once __DIR__ . '/smtp_analytics.php';

if (!function_exists('primex_sanitize_mail_header')) {
    function primex_sanitize_mail_header(string $value): string {
        return trim(str_replace(["\r", "\n", "\0"], '', $value));
    }
}

if (!function_exists('primex_app_url')) {
    function primex_app_url(): string {
        $candidates = [];
        if (defined('APP_URL') && is_string(APP_URL)) {
            $candidates[] = APP_URL;
        }
        $envUrl = getenv('APP_URL');
        if ($envUrl !== false && $envUrl !== '') {
            $candidates[] = (string)$envUrl;
        }
        if (!empty($_ENV['APP_URL'])) {
            $candidates[] = (string)$_ENV['APP_URL'];
        }
        foreach ($candidates as $candidate) {
            $trimmed = rtrim(trim($candidate), '/');
            $parts = parse_url($trimmed);
            if (is_array($parts) && !empty($parts['scheme']) && !empty($parts['host'])) {
                $scheme = strtolower((string)$parts['scheme']);
                $host = strtolower((string)$parts['host']);
                $isLoopback = in_array($host, ['localhost', '127.0.0.1', '::1'], true);
                if (in_array($scheme, ['http', 'https'], true) && $host !== '' && !$isLoopback) {
                    return $trimmed;
                }
            }
        }
        return 'https://prime-x-capital.com';
    }
}

if (!function_exists('primex_is_placeholder_secret')) {
    function primex_is_placeholder_secret(string $value): bool {
        $trimmed = trim($value);
        if ($trimmed === '') {
            return true;
        }
        return (bool)preg_match('/^(?:REPLACE_WITH_|replace_with_|YOUR_|your_)/i', $trimmed);
    }
}

if (!function_exists('primex_env_first')) {
    function primex_env_first(array $keys, string $default = ''): string {
        foreach ($keys as $key) {
            $val = getenv($key);
            if ($val === false || $val === '') {
                $val = $_ENV[$key] ?? $_SERVER[$key] ?? '';
            }
            $str = trim((string)$val);
            if ($str !== '' && !primex_is_placeholder_secret($str)) {
                return $str;
            }
        }
        return $default;
    }
}

if (!function_exists('primex_purpose_sender_definitions')) {
    function primex_purpose_sender_definitions(): array {
        return [
            'verification' => [
                'label'       => 'Signup & Email Verification',
                'default'     => 'verification@prime-x-capital.com',
                'description' => 'New account registration & email address verification codes',
            ],
            'security' => [
                'label'       => 'Login & Security Verification',
                'default'     => 'security@prime-x-capital.com',
                'description' => 'Login verification codes, change email, new device & security alerts',
            ],
            'password' => [
                'label'       => 'Forgot & Reset Password',
                'default'     => 'password@prime-x-capital.com',
                'description' => 'Forgot password OTP, reset password links & password change alerts',
            ],
            'withdrawal' => [
                'label'       => 'Withdrawal PIN & Confirmations',
                'default'     => 'withdrawal@prime-x-capital.com',
                'description' => 'Reset/change withdrawal PIN & withdrawal confirmation emails',
            ],
            'notifications' => [
                'label'       => 'Account & Transaction Notifications',
                'default'     => 'notifications@prime-x-capital.com',
                'description' => 'Deposit/withdrawal notifications, KYC updates & live trading signals',
            ],
            'support' => [
                'label'       => 'Customer Support & Replies',
                'default'     => 'support@prime-x-capital.com',
                'description' => 'Customer support tickets and user reply threads',
            ],
            'admin' => [
                'label'       => 'Administrator Notifications',
                'default'     => 'admin@prime-x-capital.com',
                'description' => 'Internal administrator and system governance notifications',
            ],
            'noreply' => [
                'label'       => 'Automated No-Reply Emails',
                'default'     => 'noreply@prime-x-capital.com',
                'description' => 'Automated emails and SMTP diagnostics that do not accept replies',
            ],
        ];
    }
}

if (!function_exists('primex_default_purpose_senders')) {
    function primex_default_purpose_senders(): array {
        $defaults = [];
        foreach (primex_purpose_sender_definitions() as $bucket => $def) {
            $defaults[$bucket] = (string)$def['default'];
        }
        return $defaults;
    }
}

if (!function_exists('primex_purpose_to_sender_bucket')) {
    function primex_purpose_to_sender_bucket(string $purposeKey): string {
        $k = strtolower(trim($purposeKey));
        if (function_exists('primex_normalize_purpose_key')) {
            $norm = primex_normalize_purpose_key($k);
            if ($norm !== null) {
                $k = $norm;
            }
        }
        $map = [
            'signup_otp'             => 'verification',
            'verify_email_link'      => 'verification',
            'login_otp'              => 'security',
            'security_otp_email'     => 'security',
            'new_device_alert'       => 'security',
            'security_alert'         => 'security',
            'security_otp_other'     => 'security',
            'security_otp_password'  => 'password',
            'reset_password_link'    => 'password',
            'password_changed'       => 'password',
            'security_otp_pin'       => 'withdrawal',
            'withdrawal_requested'   => 'withdrawal',
            'deposit_requested'      => 'notifications',
            'deposit_status'         => 'notifications',
            'withdrawal_status'      => 'notifications',
            'kyc_status'             => 'notifications',
            'signal_live'            => 'notifications',
            'signal_additional_live' => 'notifications',
            'support_reply'          => 'support',
            'admin_notification'     => 'admin',
            'smtp_test'              => 'noreply',
            'transactional_other'    => 'noreply',
        ];
        if (isset($map[$k])) {
            return $map[$k];
        }
        $defs = primex_purpose_sender_definitions();
        return isset($defs[$k]) ? $k : 'noreply';
    }
}

if (!function_exists('primex_load_purpose_senders')) {
    function primex_load_purpose_senders(?string $jsonRaw = null): array {
        $senders = primex_default_purpose_senders();
        if (is_string($jsonRaw) && trim($jsonRaw) !== '') {
            $decoded = json_decode($jsonRaw, true);
            if (is_array($decoded)) {
                foreach ($senders as $bucket => $defaultEmail) {
                    if (isset($decoded[$bucket]) && is_string($decoded[$bucket])) {
                        $cand = strtolower(primex_sanitize_mail_header($decoded[$bucket]));
                        if ($cand !== '' && filter_var($cand, FILTER_VALIDATE_EMAIL)) {
                            $senders[$bucket] = $cand;
                        }
                    }
                }
            }
        }
        return $senders;
    }
}

if (!function_exists('primex_resolve_sender_for_purpose')) {
    function primex_resolve_sender_for_purpose(array $config, array $meta = [], string $subject = ''): array {
        $purposeKey = 'transactional_other';
        if (function_exists('primex_infer_email_purpose')) {
            $inferred = primex_infer_email_purpose($subject, $meta);
            $purposeKey = (string)($inferred['key'] ?? 'transactional_other');
        } elseif (!empty($meta['purpose'])) {
            $purposeKey = strtolower(trim((string)$meta['purpose']));
        }
        $bucket = primex_purpose_to_sender_bucket($purposeKey);
        if (!empty($meta['sender_bucket'])) {
            $explicitBucket = strtolower(trim((string)$meta['sender_bucket']));
            $defs = primex_purpose_sender_definitions();
            if (isset($defs[$explicitBucket])) {
                $bucket = $explicitBucket;
            }
        }

        // Single Default Email Mode: overrides all purpose-specific aliases across every service
        if (!empty($config['single_default_enabled'])) {
            $singleDefault = strtolower(primex_sanitize_mail_header((string)($config['single_default_email'] ?? '')));
            if (!filter_var($singleDefault, FILTER_VALIDATE_EMAIL)) {
                $singleDefault = strtolower(primex_sanitize_mail_header((string)($config['from'] ?? $config['user'] ?? '')));
            }
            if (filter_var($singleDefault, FILTER_VALIDATE_EMAIL)) {
                return [
                    'email'          => $singleDefault,
                    'bucket'         => $bucket,
                    'purpose_key'    => $purposeKey,
                    'single_default' => true,
                ];
            }
        }

        if (!empty($meta['sender_email'])) {
            $overrideSender = strtolower(primex_sanitize_mail_header((string)$meta['sender_email']));
            if (filter_var($overrideSender, FILTER_VALIDATE_EMAIL)) {
                return [
                    'email'       => $overrideSender,
                    'bucket'      => $bucket,
                    'purpose_key' => $purposeKey,
                ];
            }
        }

        $purposeSenders = is_array($config['purpose_senders'] ?? null)
            ? $config['purpose_senders']
            : primex_default_purpose_senders();
        $candidate = strtolower(primex_sanitize_mail_header((string)($purposeSenders[$bucket] ?? '')));
        if ($candidate !== '' && filter_var($candidate, FILTER_VALIDATE_EMAIL)) {
            return [
                'email'       => $candidate,
                'bucket'      => $bucket,
                'purpose_key' => $purposeKey,
            ];
        }

        $fallbackFrom = strtolower(primex_sanitize_mail_header((string)($config['from'] ?? $config['user'] ?? '')));
        if (!filter_var($fallbackFrom, FILTER_VALIDATE_EMAIL)) {
            $fallbackFrom = primex_default_purpose_senders()[$bucket] ?? 'noreply@prime-x-capital.com';
        }
        return [
            'email'       => $fallbackFrom,
            'bucket'      => $bucket,
            'purpose_key' => $purposeKey,
        ];
    }
}

if (!function_exists('primex_load_smtp_config')) {
    function primex_load_smtp_config(?SupabaseClient $supabase = null): array {
        $portRaw = primex_env_first(['SMTP_PORT'], '465');
        $port = max(1, min(65535, (int)$portRaw));
        $defaultEnc = ($port === 587) ? 'tls' : 'ssl';
        $encRaw = strtolower(primex_env_first(['SMTP_ENCRYPTION'], $defaultEnc));
        if (!in_array($encRaw, ['ssl', 'tls', 'starttls', 'none'], true)) {
            $encRaw = $defaultEnc;
        }
        if ($encRaw === 'starttls') {
            $encRaw = 'tls';
        }

        $user = primex_env_first(['SMTP_USERNAME', 'SMTP_USER'], '');
        $pass = primex_env_first(['SMTP_PASSWORD', 'SMTP_PASS'], '');
        $from = primex_env_first(['MAIL_FROM_ADDRESS', 'SMTP_FROM'], $user);
        $fromName = primex_env_first(['MAIL_FROM_NAME', 'SMTP_FROM_NAME'], 'Prime X Capital');

        $singleDefEnabledRaw = strtolower(primex_env_first(['SMTP_SINGLE_DEFAULT_ENABLED'], '0'));
        $singleDefEnabled = in_array($singleDefEnabledRaw, ['1', 'true', 'yes', 'on'], true);
        $singleDefEmail = strtolower(primex_sanitize_mail_header(primex_env_first(['SMTP_SINGLE_DEFAULT_EMAIL'], '')));
        if ($singleDefEmail !== '' && !filter_var($singleDefEmail, FILTER_VALIDATE_EMAIL)) {
            $singleDefEmail = '';
        }

        $config = [
            'host'                   => primex_env_first(['SMTP_HOST'], 'smtp.hostinger.com'),
            'port'                   => $port,
            'encryption'             => $encRaw,
            'user'                   => $user,
            'pass'                   => $pass,
            'from'                   => $from,
            'from_name'              => $fromName,
            'purpose_senders'        => primex_default_purpose_senders(),
            'single_default_enabled' => $singleDefEnabled,
            'single_default_email'   => $singleDefEmail,
        ];

        if ($supabase === null && function_exists('getSupabaseClient')) {
            $supabase = getSupabaseClient();
        }

        if ($supabase && $supabase->isConfigured()) {
            $res = $supabase->select('system_settings', [
                'setting_key' => 'in.(SMTP_HOST,SMTP_PORT,SMTP_ENCRYPTION,SMTP_USER,SMTP_USERNAME,SMTP_PASS,SMTP_PASSWORD,SMTP_FROM,MAIL_FROM_ADDRESS,SMTP_FROM_NAME,MAIL_FROM_NAME,SMTP_PURPOSE_SENDERS,SMTP_SINGLE_DEFAULT_ENABLED,SMTP_SINGLE_DEFAULT_EMAIL)'
            ]);
            if (!empty($res['success']) && is_array($res['data'])) {
                $map = [];
                foreach ($res['data'] as $row) {
                    $k = strtoupper(trim((string)($row['setting_key'] ?? '')));
                    if ($k !== '') {
                        $map[$k] = (string)($row['setting_value'] ?? '');
                    }
                }
                if (!empty($map['SMTP_HOST']) && !primex_is_placeholder_secret($map['SMTP_HOST'])) {
                    $config['host'] = trim($map['SMTP_HOST']);
                }
                if (!empty($map['SMTP_PORT']) && is_numeric($map['SMTP_PORT'])) {
                    $config['port'] = max(1, min(65535, (int)$map['SMTP_PORT']));
                }
                if (isset($map['SMTP_ENCRYPTION']) && trim($map['SMTP_ENCRYPTION']) !== '') {
                    $enc = strtolower(trim($map['SMTP_ENCRYPTION']));
                    if ($enc === 'starttls') {
                        $enc = 'tls';
                    }
                    if (in_array($enc, ['tls', 'ssl', 'none'], true)) {
                        $config['encryption'] = $enc;
                    }
                }
                $dbUser = trim((string)($map['SMTP_USERNAME'] ?? $map['SMTP_USER'] ?? ''));
                if ($dbUser !== '' && !primex_is_placeholder_secret($dbUser)) {
                    $config['user'] = $dbUser;
                }
                $dbPass = (string)($map['SMTP_PASSWORD'] ?? $map['SMTP_PASS'] ?? '');
                if ($dbPass !== '' && !primex_is_placeholder_secret($dbPass)) {
                    $config['pass'] = $dbPass;
                }
                $dbFrom = trim((string)($map['MAIL_FROM_ADDRESS'] ?? $map['SMTP_FROM'] ?? ''));
                if ($dbFrom !== '' && !primex_is_placeholder_secret($dbFrom)) {
                    $config['from'] = $dbFrom;
                }
                $dbFromName = trim((string)($map['MAIL_FROM_NAME'] ?? $map['SMTP_FROM_NAME'] ?? ''));
                if ($dbFromName !== '') {
                    $config['from_name'] = $dbFromName;
                }
                if (isset($map['SMTP_PURPOSE_SENDERS'])) {
                    $config['purpose_senders'] = primex_load_purpose_senders((string)$map['SMTP_PURPOSE_SENDERS']);
                }
                if (isset($map['SMTP_SINGLE_DEFAULT_ENABLED'])) {
                    $rawFlag = strtolower(trim((string)$map['SMTP_SINGLE_DEFAULT_ENABLED']));
                    $config['single_default_enabled'] = in_array($rawFlag, ['1', 'true', 'yes', 'on'], true);
                }
                if (isset($map['SMTP_SINGLE_DEFAULT_EMAIL'])) {
                    $candSingle = strtolower(primex_sanitize_mail_header((string)$map['SMTP_SINGLE_DEFAULT_EMAIL']));
                    $config['single_default_email'] = ($candSingle !== '' && filter_var($candSingle, FILTER_VALIDATE_EMAIL)) ? $candSingle : '';
                }
            }
        }

        if ($config['from'] === '' && filter_var($config['user'], FILTER_VALIDATE_EMAIL)) {
            $config['from'] = $config['user'];
        }
        if ($config['single_default_enabled'] && $config['single_default_email'] === '' && filter_var($config['from'], FILTER_VALIDATE_EMAIL)) {
            $config['single_default_email'] = strtolower($config['from']);
        }
        if ($config['port'] === 465 && $config['encryption'] === 'tls') {
            $config['encryption'] = 'ssl';
        } elseif ($config['port'] === 587 && $config['encryption'] === 'ssl') {
            $config['encryption'] = 'tls';
        }

        return $config;
    }
}

if (!function_exists('primex_html_to_plain_text')) {
    function primex_html_to_plain_text(string $html): string {
        $text = preg_replace('/<\s*br\s*\/?>/i', "\n", $html);
        $text = preg_replace('/<\/(?:p|div|h1|h2|h3|h4|tr|li)>/i', "\n", (string)$text);
        $text = strip_tags((string)$text);
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace("/\n{3,}/", "\n\n", (string)$text);
        return trim((string)$text);
    }
}

if (!function_exists('primex_smtp_read')) {
    function primex_smtp_read($socket): array {
        $response = '';
        $code = 0;
        while (!feof($socket)) {
            $line = @fgets($socket, 1024);
            if ($line === false) {
                break;
            }
            $response .= $line;
            if (preg_match('/^(\d{3})([ -])/', $line, $m)) {
                $code = (int)$m[1];
                if ($m[2] === ' ') {
                    break;
                }
            } else {
                break;
            }
        }
        return ['code' => $code, 'raw' => trim($response)];
    }
}

if (!function_exists('primex_smtp_cmd')) {
    function primex_smtp_cmd($socket, string $command, array $expectedCodes): array {
        if (@fwrite($socket, $command . "\r\n") === false) {
            return ['ok' => false, 'code' => 0, 'raw' => 'Failed writing SMTP command'];
        }
        $reply = primex_smtp_read($socket);
        return [
            'ok'   => in_array($reply['code'], $expectedCodes, true),
            'code' => $reply['code'],
            'raw'  => $reply['raw'],
        ];
    }
}

if (!function_exists('primex_log_smtp_error')) {
    function primex_log_smtp_error(string $stage, string $detail, array $meta = []): void {
        $safeMeta = array_merge($meta, ['stage' => $stage, 'detail' => $detail]);
        if (function_exists('primex_record_log')) {
            primex_record_log('EMAIL', 'SMTP_DELIVERY_FAILED', 'Transactional email dispatch failed', $safeMeta, 'ERROR');
        }
        error_log('[PrimeX Mailer] ' . $stage . ': ' . $detail);
    }
}

if (!function_exists('primex_send_smtp_single_attempt')) {
    function primex_send_smtp_single_attempt(
        string $toClean,
        string $subjectClean,
        string $htmlBody,
        ?string $textBody,
        string $host,
        int $port,
        string $enc,
        string $user,
        string $pass,
        string $from,
        string $fromName,
        ?string $replyTo = null
    ): array {
        $safeFail = static function (string $stage, string $internalDetail, int $code = 0) use ($host, $port, $enc): array {
            primex_log_smtp_error($stage, $internalDetail, [
                'host' => $host,
                'port' => $port,
                'encryption' => $enc,
                'smtp_code' => $code,
            ]);
            return [
                'success'   => false,
                'stage'     => $stage,
                'code'      => $code,
                'transport' => 'SMTP_' . strtoupper($enc) . '_' . $port,
                'detail'    => $internalDetail,
                'message'   => 'Email delivery is currently unavailable. Please try again later.',
                'error'     => 'Email delivery failed.',
            ];
        };

        $ctx = stream_context_create([
            'ssl' => [
                'verify_peer'       => true,
                'verify_peer_name'  => true,
                'allow_self_signed' => false,
                'peer_name'         => $host,
                'SNI_enabled'       => true,
            ]
        ]);

        // Resolve IPv4 FIRST so cold IPv6 socket attempts never burn 15s waiting on unreachable AAAA routes
        $errno = 0;
        $errstr = '';
        $socket = false;
        $ipv4 = @gethostbyname($host);
        if (is_string($ipv4) && $ipv4 !== '' && $ipv4 !== $host && filter_var($ipv4, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            $v4Transport = ($enc === 'ssl') ? "ssl://{$ipv4}:{$port}" : "tcp://{$ipv4}:{$port}";
            $socket = @stream_socket_client($v4Transport, $errno, $errstr, 8, STREAM_CLIENT_CONNECT, $ctx);
        }
        if (!$socket) {
            $transport = ($enc === 'ssl') ? "ssl://{$host}:{$port}" : "tcp://{$host}:{$port}";
            $errno2 = 0;
            $errstr2 = '';
            $socket = @stream_socket_client($transport, $errno2, $errstr2, 8, STREAM_CLIENT_CONNECT, $ctx);
            if (!$socket && $errstr2 !== '') {
                $errno = $errno2;
                $errstr = $errstr2;
            }
        }
        if (!$socket) {
            return $safeFail('CONNECT', "Socket connection error ({$errno}): {$errstr}");
        }
        stream_set_timeout($socket, 12);

        $closeAndFail = static function (string $stage, string $detail, int $code = 0) use ($socket, $safeFail): array {
            @fwrite($socket, "QUIT\r\n");
            @fclose($socket);
            return $safeFail($stage, $detail, $code);
        };

        $greet = primex_smtp_read($socket);
        if ($greet['code'] !== 220) {
            return $closeAndFail('GREETING', $greet['raw'] ?: 'No SMTP greeting received', $greet['code']);
        }

        $appHost = parse_url(primex_app_url(), PHP_URL_HOST) ?: '';
        $ehloHost = preg_replace('/[^A-Za-z0-9.\-]/', '', (string)($appHost ?: ($_SERVER['HTTP_HOST'] ?? 'prime-x-capital.com'))) ?: 'prime-x-capital.com';
        $ehlo = primex_smtp_cmd($socket, "EHLO {$ehloHost}", [250]);
        if (!$ehlo['ok']) {
            $helo = primex_smtp_cmd($socket, "HELO {$ehloHost}", [250]);
            if (!$helo['ok']) {
                return $closeAndFail('EHLO', $ehlo['raw'] ?: $helo['raw'], $ehlo['code']);
            }
        }

        if ($enc === 'tls') {
            $starttls = primex_smtp_cmd($socket, 'STARTTLS', [220]);
            if (!$starttls['ok']) {
                return $closeAndFail('STARTTLS', $starttls['raw'], $starttls['code']);
            }
            $cryptoMethod = defined('STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT')
                ? (STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | (defined('STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT') ? STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT : 0))
                : STREAM_CRYPTO_METHOD_TLS_CLIENT;
            if (!@stream_socket_enable_crypto($socket, true, $cryptoMethod)) {
                return $closeAndFail('TLS_HANDSHAKE', 'TLS crypto negotiation failed');
            }
            $ehlo2 = primex_smtp_cmd($socket, "EHLO {$ehloHost}", [250]);
            if (!$ehlo2['ok']) {
                return $closeAndFail('POST_TLS_EHLO', $ehlo2['raw'], $ehlo2['code']);
            }
        }

        $auth = primex_smtp_cmd($socket, 'AUTH LOGIN', [334]);
        if ($auth['ok']) {
            $uRes = primex_smtp_cmd($socket, base64_encode($user), [334]);
            if (!$uRes['ok']) {
                return $closeAndFail('AUTH_USER', $uRes['raw'], $uRes['code']);
            }
            $pRes = primex_smtp_cmd($socket, base64_encode($pass), [235]);
            if (!$pRes['ok']) {
                return $closeAndFail('AUTH_PASS', $pRes['raw'], $pRes['code']);
            }
        } else {
            $plain = base64_encode("\0" . $user . "\0" . $pass);
            $pAuth = primex_smtp_cmd($socket, 'AUTH PLAIN ' . $plain, [235]);
            if (!$pAuth['ok']) {
                return $closeAndFail('AUTH_PLAIN', $pAuth['raw'] ?: $auth['raw'], $pAuth['code']);
            }
        }

        $headerFrom = $from;
        $mailFrom = primex_smtp_cmd($socket, "MAIL FROM:<{$from}>", [250]);
        if (!$mailFrom['ok'] && strcasecmp($from, $user) !== 0 && filter_var($user, FILTER_VALIDATE_EMAIL)) {
            primex_smtp_cmd($socket, 'RSET', [250]);
            $mailFrom = primex_smtp_cmd($socket, "MAIL FROM:<{$user}>", [250]);
            if ($mailFrom['ok'] && ($replyTo === null || !filter_var($replyTo, FILTER_VALIDATE_EMAIL))) {
                $replyTo = $from;
            }
        }
        if (!$mailFrom['ok']) {
            return $closeAndFail('MAIL_FROM', $mailFrom['raw'], $mailFrom['code']);
        }

        $rcptTo = primex_smtp_cmd($socket, "RCPT TO:<{$toClean}>", [250, 251]);
        if (!$rcptTo['ok']) {
            return $closeAndFail('RCPT_TO', $rcptTo['raw'], $rcptTo['code']);
        }

        $dataCmd = primex_smtp_cmd($socket, 'DATA', [354]);
        if (!$dataCmd['ok']) {
            return $closeAndFail('DATA', $dataCmd['raw'], $dataCmd['code']);
        }

        $plainText = ($textBody !== null && trim($textBody) !== '')
            ? trim($textBody)
            : primex_html_to_plain_text($htmlBody);

        $encodedFromName = '=?UTF-8?B?' . base64_encode($fromName) . '?=';
        $encodedSubject  = '=?UTF-8?B?' . base64_encode($subjectClean) . '?=';
        $messageId = '<' . bin2hex(random_bytes(12)) . '@' . $ehloHost . '>';
        $boundary = 'b1_' . bin2hex(random_bytes(16));
        $effectiveReplyTo = ($replyTo !== null && filter_var($replyTo, FILTER_VALIDATE_EMAIL)) ? $replyTo : $headerFrom;

        $headers = [
            'Date: ' . gmdate('D, d M Y H:i:s +0000'),
            "From: {$encodedFromName} <{$headerFrom}>",
            "To: <{$toClean}>",
            "Reply-To: <{$effectiveReplyTo}>",
            "Subject: {$encodedSubject}",
            "Message-ID: {$messageId}",
            'MIME-Version: 1.0',
            "Content-Type: multipart/alternative; boundary=\"{$boundary}\"",
        ];

        $textEncoded = rtrim(chunk_split(base64_encode($plainText)));
        $htmlEncoded = rtrim(chunk_split(base64_encode($htmlBody)));

        $mimeParts = [
            "--{$boundary}",
            'Content-Type: text/plain; charset=UTF-8',
            'Content-Transfer-Encoding: base64',
            '',
            $textEncoded,
            '',
            "--{$boundary}",
            'Content-Type: text/html; charset=UTF-8',
            'Content-Transfer-Encoding: base64',
            '',
            $htmlEncoded,
            '',
            "--{$boundary}--",
        ];

        $rawMessage = implode("\r\n", $headers) . "\r\n\r\n" . implode("\r\n", $mimeParts) . "\r\n.";
        $rawMessage = preg_replace('/\r\n\.(?=\r\n)/', "\r\n..", $rawMessage);

        $sent = primex_smtp_cmd($socket, (string)$rawMessage, [250]);
        if (!$sent['ok']) {
            return $closeAndFail('SEND_BODY', $sent['raw'], $sent['code']);
        }

        @fwrite($socket, "QUIT\r\n");
        @fclose($socket);

        return [
            'success'   => true,
            'transport' => 'SMTP_' . strtoupper($enc) . '_' . $port,
            'stage'     => 'DELIVERED',
            'code'      => 250,
            'detail'    => 'SMTP 250 OK',
            'message'   => 'Email sent successfully.',
        ];
    }
}

if (!function_exists('primex_send_local_mail_fallback')) {
    function primex_send_local_mail_fallback(
        string $toClean,
        string $subjectClean,
        string $htmlBody,
        ?string $textBody,
        string $from,
        string $fromName
    ): array {
        if (!function_exists('mail')) {
            return ['success' => false, 'stage' => 'LOCAL_MAIL_UNAVAILABLE', 'code' => 0];
        }
        if (!filter_var($toClean, FILTER_VALIDATE_EMAIL) || !filter_var($from, FILTER_VALIDATE_EMAIL)) {
            return ['success' => false, 'stage' => 'LOCAL_MAIL_INVALID_ADDR', 'code' => 0];
        }
        $safeFrom = primex_sanitize_mail_header($from);
        $safeName = primex_sanitize_mail_header($fromName !== '' ? $fromName : 'Prime X Capital');
        $safeSubject = '=?UTF-8?B?' . base64_encode(primex_sanitize_mail_header($subjectClean)) . '?=';
        $encodedFromName = '=?UTF-8?B?' . base64_encode($safeName) . '?=';
        $plainText = ($textBody !== null && trim($textBody) !== '')
            ? trim($textBody)
            : primex_html_to_plain_text($htmlBody);
        $boundary = 'b1_' . bin2hex(random_bytes(16));
        $ehloHost = preg_replace('/[^A-Za-z0-9.\-]/', '', (string)(parse_url(primex_app_url(), PHP_URL_HOST) ?: 'prime-x-capital.com')) ?: 'prime-x-capital.com';
        $messageId = '<' . bin2hex(random_bytes(12)) . '@' . $ehloHost . '>';

        $headers = implode("\r\n", [
            "From: {$encodedFromName} <{$safeFrom}>",
            "Reply-To: <{$safeFrom}>",
            "Message-ID: {$messageId}",
            'MIME-Version: 1.0',
            "Content-Type: multipart/alternative; boundary=\"{$boundary}\"",
        ]);
        $body = implode("\r\n", [
            "--{$boundary}",
            'Content-Type: text/plain; charset=UTF-8',
            'Content-Transfer-Encoding: base64',
            '',
            rtrim(chunk_split(base64_encode($plainText))),
            '',
            "--{$boundary}",
            'Content-Type: text/html; charset=UTF-8',
            'Content-Transfer-Encoding: base64',
            '',
            rtrim(chunk_split(base64_encode($htmlBody))),
            '',
            "--{$boundary}--",
        ]);

        $extraParams = preg_match('/^[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}$/', $safeFrom)
            ? ('-f' . $safeFrom)
            : '';
        $ok = $extraParams !== ''
            ? @mail($toClean, $safeSubject, $body, $headers, $extraParams)
            : @mail($toClean, $safeSubject, $body, $headers);
        if ($ok) {
            return [
                'success'   => true,
                'transport' => 'LOCAL_MAIL',
                'stage'     => 'DELIVERED',
                'code'      => 0,
                'detail'    => 'Delivered via local MTA mail()',
                'message'   => 'Email sent successfully.',
            ];
        }
        return [
            'success'   => false,
            'transport' => 'LOCAL_MAIL',
            'stage'     => 'LOCAL_MAIL_FAILED',
            'code'      => 0,
            'detail'    => 'PHP mail() returned false',
        ];
    }
}

if (!function_exists('primex_send_smtp_email')) {
    /**
     * Send a secure HTML + plain-text email over Hostinger SMTP (SSL 465 or STARTTLS 587)
     * with a sanitized local MTA fallback if SMTP is temporarily unreachable.
     * Never exposes credentials or raw SMTP socket responses in the return array.
     */
    function primex_send_smtp_email(
        string $to,
        string $subject,
        string $htmlBody,
        ?array $overrideConfig = null,
        ?string $textBody = null,
        array $meta = []
    ): array {
        $toClean = primex_sanitize_mail_header($to);
        $subjectClean = primex_sanitize_mail_header($subject);

        $resolvedSenderEmail = '';
        $resolvedSenderBucket = '';
        $recordOutcome = static function (array $outcome) use ($toClean, $subjectClean, $meta, &$resolvedSenderEmail, &$resolvedSenderBucket): array {
            if (empty($meta['skip_analytics']) && function_exists('primex_record_smtp_event')) {
                primex_record_smtp_event([
                    'status'          => !empty($outcome['success']) ? 'SENT' : 'FAILED',
                    'sender_email'    => $resolvedSenderEmail !== '' ? $resolvedSenderEmail : (string)($meta['sender_email'] ?? ''),
                    'sender_bucket'   => $resolvedSenderBucket !== '' ? $resolvedSenderBucket : (string)($meta['sender_bucket'] ?? ''),
                    'recipient_email' => $toClean,
                    'subject'         => $subjectClean,
                    'transport'       => (string)($outcome['transport'] ?? 'SMTP'),
                    'stage'           => (string)($outcome['stage'] ?? (!empty($outcome['success']) ? 'DELIVERED' : 'UNKNOWN')),
                    'smtp_code'       => (int)($outcome['code'] ?? 0),
                    'detail'          => (string)($outcome['detail'] ?? ($outcome['message'] ?? '')),
                    'meta'            => $meta,
                ]);
            }
            unset($outcome['detail']);
            return $outcome;
        };

        if (!filter_var($toClean, FILTER_VALIDATE_EMAIL)) {
            return $recordOutcome([
                'success'   => false,
                'transport' => 'VALIDATION',
                'stage'     => 'VALIDATION',
                'code'      => 0,
                'detail'    => 'Invalid recipient email address',
                'message'   => 'Invalid recipient email address.',
                'error'     => 'Invalid recipient email address.',
            ]);
        }

        $cfg = $overrideConfig ?? primex_load_smtp_config();
        $host = primex_sanitize_mail_header((string)($cfg['host'] ?? ''));
        $port = (int)($cfg['port'] ?? 465);
        $enc  = strtolower(trim((string)($cfg['encryption'] ?? 'ssl')));
        $user = primex_sanitize_mail_header((string)($cfg['user'] ?? ''));
        $pass = (string)($cfg['pass'] ?? '');
        $senderResolved = primex_resolve_sender_for_purpose($cfg, $meta, $subjectClean);
        $from = primex_sanitize_mail_header((string)$senderResolved['email']);
        $resolvedSenderEmail = $from;
        $resolvedSenderBucket = (string)$senderResolved['bucket'];
        $fromName = primex_sanitize_mail_header((string)($cfg['from_name'] ?? 'Prime X Capital'));

        $configFail = static function (string $stage, string $internalDetail) use ($host, $port, $enc, $recordOutcome): array {
            primex_log_smtp_error($stage, $internalDetail, [
                'host' => $host,
                'port' => $port,
                'encryption' => $enc,
                'smtp_code' => 0,
            ]);
            return $recordOutcome([
                'success'   => false,
                'transport' => 'CONFIG',
                'stage'     => $stage,
                'code'      => 0,
                'detail'    => $internalDetail,
                'message'   => 'Email delivery is currently unavailable. Please try again later.',
                'error'     => 'Email delivery failed.',
            ]);
        };

        if ($host === '' || !preg_match('/^[A-Za-z0-9.\-]+$/', $host)) {
            return $configFail('CONFIG_HOST', 'SMTP host is empty or invalid');
        }
        if ($port < 1 || $port > 65535) {
            return $configFail('CONFIG_PORT', 'SMTP port out of range');
        }
        if (!in_array($enc, ['ssl', 'tls', 'none'], true)) {
            return $configFail('CONFIG_ENC', 'Unsupported SMTP encryption mode');
        }
        if ($from === '' || !filter_var($from, FILTER_VALIDATE_EMAIL)) {
            if (filter_var($user, FILTER_VALIDATE_EMAIL)) {
                $from = $user;
            } else {
                $appHost = parse_url(primex_app_url(), PHP_URL_HOST) ?: 'prime-x-capital.com';
                $fallbackDomain = preg_replace('/^www\./i', '', preg_replace('/[^A-Za-z0-9.\-]/', '', (string)$appHost)) ?: 'prime-x-capital.com';
                $localTry = primex_send_local_mail_fallback($toClean, $subjectClean, $htmlBody, $textBody, 'no-reply@' . $fallbackDomain, $fromName);
                if (!empty($localTry['success'])) {
                    return $recordOutcome($localTry);
                }
                return $configFail('CONFIG_FROM', 'Sender email address is missing or invalid');
            }
        }
        if ($user === '' || primex_is_placeholder_secret($pass)) {
            $localTry = primex_send_local_mail_fallback($toClean, $subjectClean, $htmlBody, $textBody, $from, $fromName);
            if (!empty($localTry['success'])) {
                return $recordOutcome($localTry);
            }
            return $configFail('CONFIG_AUTH', 'SMTP mailbox username or password is not configured');
        }

        $activePort = $port;
        $activeEnc = $enc;
        $res = primex_send_smtp_single_attempt($toClean, $subjectClean, $htmlBody, $textBody, $host, $activePort, $activeEnc, $user, $pass, $from, $fromName);
        if (!empty($res['success'])) {
            return $recordOutcome($res);
        }

        $stage = (string)($res['stage'] ?? '');
        // Automatic Hostinger transport fallback between SSL 465 and STARTTLS 587
        if (in_array($stage, ['CONNECT', 'GREETING', 'EHLO', 'STARTTLS', 'TLS_HANDSHAKE', 'POST_TLS_EHLO'], true)) {
            if ($port === 465 && $enc === 'ssl') {
                $activePort = 587;
                $activeEnc = 'tls';
                $res = primex_send_smtp_single_attempt($toClean, $subjectClean, $htmlBody, $textBody, $host, $activePort, $activeEnc, $user, $pass, $from, $fromName);
            } elseif ($port === 587 && $enc === 'tls') {
                $activePort = 465;
                $activeEnc = 'ssl';
                $res = primex_send_smtp_single_attempt($toClean, $subjectClean, $htmlBody, $textBody, $host, $activePort, $activeEnc, $user, $pass, $from, $fromName);
            }
            if (!empty($res['success'])) {
                return $recordOutcome($res);
            }
            $stage = (string)($res['stage'] ?? $stage);
        }

        // If custom From address differs from authenticated SMTP mailbox and SMTP rejects MAIL FROM,
        // retry using the authenticated mailbox address as sender while keeping Reply-To intact.
        if (in_array($stage, ['MAIL_FROM', 'SEND_BODY'], true) && strcasecmp($from, $user) !== 0 && filter_var($user, FILTER_VALIDATE_EMAIL)) {
            $res2 = primex_send_smtp_single_attempt($toClean, $subjectClean, $htmlBody, $textBody, $host, $activePort, $activeEnc, $user, $pass, $user, $fromName, $from);
            if (!empty($res2['success'])) {
                return $recordOutcome($res2);
            }
            $res = $res2;
            $stage = (string)($res['stage'] ?? $stage);
        }

        if ($overrideConfig === null && in_array($stage, ['CONNECT', 'GREETING', 'EHLO', 'STARTTLS', 'TLS_HANDSHAKE', 'POST_TLS_EHLO'], true)) {
            $localTry = primex_send_local_mail_fallback($toClean, $subjectClean, $htmlBody, $textBody, $from, $fromName);
            if (!empty($localTry['success'])) {
                return $recordOutcome($localTry);
            }
        }

        return $recordOutcome([
            'success'   => false,
            'transport' => (string)($res['transport'] ?? ('SMTP_' . strtoupper($activeEnc) . '_' . $activePort)),
            'stage'     => (string)($res['stage'] ?? 'UNKNOWN'),
            'code'      => (int)($res['code'] ?? 0),
            'detail'    => (string)($res['detail'] ?? 'SMTP delivery failed'),
            'message'   => (string)($res['message'] ?? 'Email delivery is currently unavailable. Please try again later.'),
            'error'     => (string)($res['error'] ?? 'Email delivery failed.'),
        ]);
    }
}

if (!function_exists('primex_send_templated_email')) {
    function primex_send_templated_email(string $to, array $template, ?array $overrideConfig = null, array $meta = []): array {
        $subject = (string)($template['subject'] ?? 'Prime X Capital Notification');
        $html = (string)($template['html'] ?? '');
        $text = isset($template['text']) ? (string)$template['text'] : null;
        return primex_send_smtp_email($to, $subject, $html, $overrideConfig, $text, $meta);
    }
}

if (!function_exists('primex_open_authenticated_smtp_session')) {
    function primex_open_authenticated_smtp_session(string $host, int $port, string $enc, string $user, string $pass): array {
        $ctx = stream_context_create([
            'ssl' => [
                'verify_peer'       => true,
                'verify_peer_name'  => true,
                'allow_self_signed' => false,
                'peer_name'         => $host,
                'SNI_enabled'       => true,
            ]
        ]);
        $errno = 0;
        $errstr = '';
        $socket = false;
        $ipv4 = @gethostbyname($host);
        if (is_string($ipv4) && $ipv4 !== '' && $ipv4 !== $host && filter_var($ipv4, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            $v4Uri = ($enc === 'ssl') ? "ssl://{$ipv4}:{$port}" : "tcp://{$ipv4}:{$port}";
            $socket = @stream_socket_client($v4Uri, $errno, $errstr, 8, STREAM_CLIENT_CONNECT, $ctx);
        }
        if (!$socket) {
            $transportUri = ($enc === 'ssl') ? "ssl://{$host}:{$port}" : "tcp://{$host}:{$port}";
            $errno2 = 0;
            $errstr2 = '';
            $socket = @stream_socket_client($transportUri, $errno2, $errstr2, 8, STREAM_CLIENT_CONNECT, $ctx);
            if (!$socket && $errstr2 !== '') {
                $errno = $errno2;
                $errstr = $errstr2;
            }
        }
        if (!$socket) {
            return ['ok' => false, 'stage' => 'CONNECT', 'code' => 0, 'detail' => "Socket connection error ({$errno}): {$errstr}"];
        }
        stream_set_timeout($socket, 12);

        $closeFail = static function (string $stage, string $detail, int $code = 0) use ($socket): array {
            @fwrite($socket, "QUIT\r\n");
            @fclose($socket);
            return ['ok' => false, 'stage' => $stage, 'code' => $code, 'detail' => $detail];
        };

        $greet = primex_smtp_read($socket);
        if ($greet['code'] !== 220) {
            return $closeFail('GREETING', $greet['raw'] ?: 'No SMTP greeting', $greet['code']);
        }

        $appHost = parse_url(primex_app_url(), PHP_URL_HOST) ?: '';
        $ehloHost = preg_replace('/[^A-Za-z0-9.\-]/', '', (string)($appHost ?: ($_SERVER['HTTP_HOST'] ?? 'prime-x-capital.com'))) ?: 'prime-x-capital.com';
        $ehlo = primex_smtp_cmd($socket, "EHLO {$ehloHost}", [250]);
        if (!$ehlo['ok']) {
            $helo = primex_smtp_cmd($socket, "HELO {$ehloHost}", [250]);
            if (!$helo['ok']) {
                return $closeFail('EHLO', $ehlo['raw'] ?: $helo['raw'], $ehlo['code']);
            }
        }

        if ($enc === 'tls') {
            $starttls = primex_smtp_cmd($socket, 'STARTTLS', [220]);
            if (!$starttls['ok']) {
                return $closeFail('STARTTLS', $starttls['raw'], $starttls['code']);
            }
            $cryptoMethod = defined('STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT')
                ? (STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | (defined('STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT') ? STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT : 0))
                : STREAM_CRYPTO_METHOD_TLS_CLIENT;
            if (!@stream_socket_enable_crypto($socket, true, $cryptoMethod)) {
                return $closeFail('TLS_HANDSHAKE', 'TLS crypto negotiation failed');
            }
            $ehlo2 = primex_smtp_cmd($socket, "EHLO {$ehloHost}", [250]);
            if (!$ehlo2['ok']) {
                return $closeFail('POST_TLS_EHLO', $ehlo2['raw'], $ehlo2['code']);
            }
        }

        $auth = primex_smtp_cmd($socket, 'AUTH LOGIN', [334]);
        if ($auth['ok']) {
            $uRes = primex_smtp_cmd($socket, base64_encode($user), [334]);
            if (!$uRes['ok']) {
                return $closeFail('AUTH_USER', $uRes['raw'], $uRes['code']);
            }
            $pRes = primex_smtp_cmd($socket, base64_encode($pass), [235]);
            if (!$pRes['ok']) {
                return $closeFail('AUTH_PASS', $pRes['raw'], $pRes['code']);
            }
        } else {
            $plain = base64_encode("\0" . $user . "\0" . $pass);
            $pAuth = primex_smtp_cmd($socket, 'AUTH PLAIN ' . $plain, [235]);
            if (!$pAuth['ok']) {
                return $closeFail('AUTH_PLAIN', $pAuth['raw'] ?: $auth['raw'], $pAuth['code']);
            }
        }

        return [
            'ok'        => true,
            'socket'    => $socket,
            'ehlo_host' => $ehloHost,
            'transport' => 'SMTP_' . strtoupper($enc) . '_' . $port,
        ];
    }
}

if (!function_exists('primex_send_smtp_batch')) {
    /**
     * Efficiently dispatch a batch of individualized emails over reused authenticated
     * SMTP sessions (cycling sockets every $chunkSize recipients) with automatic
     * 465<->587 fallback, single-attempt recovery, and full SMTP analytics logging.
     */
    function primex_send_smtp_batch(array $messages, ?array $overrideConfig = null, int $chunkSize = 20): array {
        $cfg = $overrideConfig ?? primex_load_smtp_config();
        $host = primex_sanitize_mail_header((string)($cfg['host'] ?? ''));
        $port = (int)($cfg['port'] ?? 465);
        $enc  = strtolower(trim((string)($cfg['encryption'] ?? 'ssl')));
        $user = primex_sanitize_mail_header((string)($cfg['user'] ?? ''));
        $pass = (string)($cfg['pass'] ?? '');
        $from = primex_sanitize_mail_header((string)($cfg['from'] ?? ''));
        $fromName = primex_sanitize_mail_header((string)($cfg['from_name'] ?? 'Prime X Capital'));
        if ($from === '' && filter_var($user, FILTER_VALIDATE_EMAIL)) {
            $from = $user;
        }

        $sentCount = 0;
        $failedCount = 0;
        $sentRecipients = [];
        $failedRecipients = [];

        $canReuseSmtp = (
            $host !== '' &&
            preg_match('/^[A-Za-z0-9.\-]+$/', $host) &&
            $port >= 1 && $port <= 65535 &&
            in_array($enc, ['ssl', 'tls', 'none'], true) &&
            $user !== '' &&
            !primex_is_placeholder_secret($pass) &&
            filter_var($from, FILTER_VALIDATE_EMAIL)
        );

        if (!$canReuseSmtp) {
            foreach ($messages as $item) {
                $to = (string)($item['to'] ?? '');
                $subj = (string)($item['subject'] ?? 'Prime X Capital Notification');
                $html = (string)($item['html'] ?? '');
                $text = isset($item['text']) ? (string)$item['text'] : null;
                $meta = is_array($item['meta'] ?? null) ? $item['meta'] : [];
                $r = primex_send_smtp_email($to, $subj, $html, $cfg, $text, $meta);
                if (!empty($r['success'])) {
                    $sentCount++;
                    $sentRecipients[] = strtolower(trim($to));
                } else {
                    $failedCount++;
                    $failedRecipients[] = ['email' => strtolower(trim($to)), 'stage' => $r['stage'] ?? 'UNKNOWN', 'code' => (int)($r['code'] ?? 0)];
                }
            }
            return [
                'sent' => $sentCount,
                'failed' => $failedCount,
                'sent_recipients' => $sentRecipients,
                'failed_recipients' => $failedRecipients,
            ];
        }

        $openSessionWithFallback = static function () use ($host, &$port, &$enc, $user, $pass): array {
            $sess = primex_open_authenticated_smtp_session($host, $port, $enc, $user, $pass);
            if (!empty($sess['ok'])) {
                return $sess;
            }
            $stage = (string)($sess['stage'] ?? '');
            if (in_array($stage, ['CONNECT', 'GREETING', 'EHLO', 'STARTTLS', 'TLS_HANDSHAKE', 'POST_TLS_EHLO'], true)) {
                if ($port === 465 && $enc === 'ssl') {
                    $sess2 = primex_open_authenticated_smtp_session($host, 587, 'tls', $user, $pass);
                    if (!empty($sess2['ok'])) {
                        $port = 587;
                        $enc = 'tls';
                        return $sess2;
                    }
                } elseif ($port === 587 && $enc === 'tls') {
                    $sess2 = primex_open_authenticated_smtp_session($host, 465, 'ssl', $user, $pass);
                    if (!empty($sess2['ok'])) {
                        $port = 465;
                        $enc = 'ssl';
                        return $sess2;
                    }
                }
            }
            return $sess;
        };

        $chunks = array_chunk($messages, max(1, min(40, $chunkSize)));
        foreach ($chunks as $chunk) {
            $session = $openSessionWithFallback();
            if (empty($session['ok'])) {
                // Fall back to standard single-send helper per message in this chunk (handles MAIL_FROM & local mail fallback)
                foreach ($chunk as $item) {
                    $to = (string)($item['to'] ?? '');
                    $subj = (string)($item['subject'] ?? 'Prime X Capital Notification');
                    $html = (string)($item['html'] ?? '');
                    $text = isset($item['text']) ? (string)$item['text'] : null;
                    $meta = is_array($item['meta'] ?? null) ? $item['meta'] : [];
                    $r = primex_send_smtp_email($to, $subj, $html, $cfg, $text, $meta);
                    if (!empty($r['success'])) {
                        $sentCount++;
                        $sentRecipients[] = strtolower(trim($to));
                    } else {
                        $failedCount++;
                        $failedRecipients[] = ['email' => strtolower(trim($to)), 'stage' => $r['stage'] ?? 'UNKNOWN', 'code' => (int)($r['code'] ?? 0)];
                    }
                }
                continue;
            }

            $socket = $session['socket'];
            $ehloHost = $session['ehlo_host'];
            $transportLabel = $session['transport'];
            $forceUserEnvelope = false;

            foreach ($chunk as $idx => $item) {
                $toClean = primex_sanitize_mail_header((string)($item['to'] ?? ''));
                $subjectClean = primex_sanitize_mail_header((string)($item['subject'] ?? 'Prime X Capital Notification'));
                $htmlBody = (string)($item['html'] ?? '');
                $textBody = isset($item['text']) ? (string)$item['text'] : null;
                $meta = is_array($item['meta'] ?? null) ? $item['meta'] : [];

                $resolvedItemSender = primex_resolve_sender_for_purpose($cfg, $meta, $subjectClean);
                $itemSender = primex_sanitize_mail_header((string)$resolvedItemSender['email']);
                $itemBucket = (string)$resolvedItemSender['bucket'];
                $envelopeSender = ($forceUserEnvelope && filter_var($user, FILTER_VALIDATE_EMAIL)) ? $user : $itemSender;

                if (!filter_var($toClean, FILTER_VALIDATE_EMAIL)) {
                    $failedCount++;
                    $failedRecipients[] = ['email' => strtolower($toClean), 'stage' => 'VALIDATION', 'code' => 0];
                    if (function_exists('primex_record_smtp_event')) {
                        primex_record_smtp_event([
                            'status' => 'FAILED', 'sender_email' => $itemSender, 'sender_bucket' => $itemBucket,
                            'recipient_email' => $toClean, 'subject' => $subjectClean,
                            'transport' => 'VALIDATION', 'stage' => 'VALIDATION', 'smtp_code' => 0,
                            'detail' => 'Invalid recipient email address', 'meta' => $meta,
                        ]);
                    }
                    continue;
                }

                if ($idx > 0 && is_resource($socket)) {
                    $rset = primex_smtp_cmd($socket, 'RSET', [250]);
                    if (!$rset['ok']) {
                        @fclose($socket);
                        $reopen = $openSessionWithFallback();
                        if (!empty($reopen['ok'])) {
                            $socket = $reopen['socket'];
                            $ehloHost = $reopen['ehlo_host'];
                            $transportLabel = $reopen['transport'];
                        } else {
                            $socket = null;
                        }
                    }
                }

                if (!is_resource($socket)) {
                    $fallbackRes = primex_send_smtp_email($toClean, $subjectClean, $htmlBody, $cfg, $textBody, $meta);
                    if (!empty($fallbackRes['success'])) {
                        $sentCount++;
                        $sentRecipients[] = strtolower($toClean);
                    } else {
                        $failedCount++;
                        $failedRecipients[] = ['email' => strtolower($toClean), 'stage' => $fallbackRes['stage'] ?? 'UNKNOWN', 'code' => (int)($fallbackRes['code'] ?? 0)];
                    }
                    continue;
                }

                $mailFrom = primex_smtp_cmd($socket, "MAIL FROM:<{$envelopeSender}>", [250]);
                if (!$mailFrom['ok'] && strcasecmp($envelopeSender, $user) !== 0 && filter_var($user, FILTER_VALIDATE_EMAIL)) {
                    primex_smtp_cmd($socket, 'RSET', [250]);
                    $forceUserEnvelope = true;
                    $envelopeSender = $user;
                    $mailFrom = primex_smtp_cmd($socket, "MAIL FROM:<{$envelopeSender}>", [250]);
                }
                if (!$mailFrom['ok']) {
                    @fwrite($socket, "QUIT\r\n");
                    @fclose($socket);
                    $socket = null;
                    $fallbackRes = primex_send_smtp_email($toClean, $subjectClean, $htmlBody, $cfg, $textBody, $meta);
                    if (!empty($fallbackRes['success'])) {
                        $sentCount++;
                        $sentRecipients[] = strtolower($toClean);
                    } else {
                        $failedCount++;
                        $failedRecipients[] = ['email' => strtolower($toClean), 'stage' => $fallbackRes['stage'] ?? 'MAIL_FROM', 'code' => (int)($fallbackRes['code'] ?? 0)];
                    }
                    continue;
                }

                $rcptTo = primex_smtp_cmd($socket, "RCPT TO:<{$toClean}>", [250, 251]);
                if (!$rcptTo['ok']) {
                    primex_log_smtp_error('RCPT_TO', $rcptTo['raw'], ['host' => $host, 'port' => $port, 'encryption' => $enc, 'smtp_code' => $rcptTo['code']]);
                    $failedCount++;
                    $failedRecipients[] = ['email' => strtolower($toClean), 'stage' => 'RCPT_TO', 'code' => (int)$rcptTo['code']];
                    if (function_exists('primex_record_smtp_event')) {
                        primex_record_smtp_event([
                            'status' => 'FAILED', 'sender_email' => $itemSender, 'sender_bucket' => $itemBucket,
                            'recipient_email' => $toClean, 'subject' => $subjectClean,
                            'transport' => $transportLabel, 'stage' => 'RCPT_TO', 'smtp_code' => (int)$rcptTo['code'],
                            'detail' => $rcptTo['raw'], 'meta' => $meta,
                        ]);
                    }
                    continue;
                }

                $dataCmd = primex_smtp_cmd($socket, 'DATA', [354]);
                if (!$dataCmd['ok']) {
                    @fwrite($socket, "QUIT\r\n");
                    @fclose($socket);
                    $socket = null;
                    $fallbackRes = primex_send_smtp_email($toClean, $subjectClean, $htmlBody, $cfg, $textBody, $meta);
                    if (!empty($fallbackRes['success'])) {
                        $sentCount++;
                        $sentRecipients[] = strtolower($toClean);
                    } else {
                        $failedCount++;
                        $failedRecipients[] = ['email' => strtolower($toClean), 'stage' => $fallbackRes['stage'] ?? 'DATA', 'code' => (int)($fallbackRes['code'] ?? 0)];
                    }
                    continue;
                }

                $plainText = ($textBody !== null && trim($textBody) !== '')
                    ? trim($textBody)
                    : primex_html_to_plain_text($htmlBody);
                $encodedFromName = '=?UTF-8?B?' . base64_encode($fromName) . '?=';
                $encodedSubject  = '=?UTF-8?B?' . base64_encode($subjectClean) . '?=';
                $messageId = '<' . bin2hex(random_bytes(12)) . '@' . $ehloHost . '>';
                $boundary = 'b1_' . bin2hex(random_bytes(16));
                $headerFrom = $itemSender;
                $effectiveReplyTo = filter_var($itemSender, FILTER_VALIDATE_EMAIL) ? $itemSender : $envelopeSender;

                $headers = [
                    'Date: ' . gmdate('D, d M Y H:i:s +0000'),
                    "From: {$encodedFromName} <{$headerFrom}>",
                    "To: <{$toClean}>",
                    "Reply-To: <{$effectiveReplyTo}>",
                    "Subject: {$encodedSubject}",
                    "Message-ID: {$messageId}",
                    'MIME-Version: 1.0',
                    "Content-Type: multipart/alternative; boundary=\"{$boundary}\"",
                ];
                $mimeParts = [
                    "--{$boundary}",
                    'Content-Type: text/plain; charset=UTF-8',
                    'Content-Transfer-Encoding: base64',
                    '',
                    rtrim(chunk_split(base64_encode($plainText))),
                    '',
                    "--{$boundary}",
                    'Content-Type: text/html; charset=UTF-8',
                    'Content-Transfer-Encoding: base64',
                    '',
                    rtrim(chunk_split(base64_encode($htmlBody))),
                    '',
                    "--{$boundary}--",
                ];
                $rawMessage = implode("\r\n", $headers) . "\r\n\r\n" . implode("\r\n", $mimeParts) . "\r\n.";
                $rawMessage = preg_replace('/\r\n\.(?=\r\n)/', "\r\n..", $rawMessage);

                $sent = primex_smtp_cmd($socket, (string)$rawMessage, [250]);
                if ($sent['ok']) {
                    $sentCount++;
                    $sentRecipients[] = strtolower($toClean);
                    if (function_exists('primex_record_smtp_event')) {
                        primex_record_smtp_event([
                            'status' => 'SENT', 'sender_email' => $itemSender, 'sender_bucket' => $itemBucket,
                            'recipient_email' => $toClean, 'subject' => $subjectClean,
                            'transport' => $transportLabel, 'stage' => 'DELIVERED', 'smtp_code' => 250,
                            'detail' => 'SMTP 250 OK', 'meta' => $meta,
                        ]);
                    }
                } else {
                    @fwrite($socket, "QUIT\r\n");
                    @fclose($socket);
                    $socket = null;
                    // Fallback to single-send if From: alias header was rejected during DATA
                    $fallbackRes = primex_send_smtp_email($toClean, $subjectClean, $htmlBody, $cfg, $textBody, $meta);
                    if (!empty($fallbackRes['success'])) {
                        $sentCount++;
                        $sentRecipients[] = strtolower($toClean);
                    } else {
                        $failedCount++;
                        $failedRecipients[] = ['email' => strtolower($toClean), 'stage' => $fallbackRes['stage'] ?? 'SEND_BODY', 'code' => (int)($fallbackRes['code'] ?? $sent['code'])];
                    }
                }
            }

            if (is_resource($socket)) {
                @fwrite($socket, "QUIT\r\n");
                @fclose($socket);
            }
        }

        return [
            'sent'              => $sentCount,
            'failed'            => $failedCount,
            'sent_recipients'   => $sentRecipients,
            'failed_recipients' => $failedRecipients,
        ];
    }
}

