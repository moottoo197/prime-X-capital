<?php
/**
 * PRIME X CAPITAL - Restricted Platform Control Console (/console)
 * Strictly inaccessible to standard users and never linked from the user dashboard or admin panel UI.
 */

declare(strict_types=1);

define('PRIMEX_LOGS_WEB_ENTRY', true);

require_once __DIR__ . '/api/bootstrap.php';
require_once __DIR__ . '/api/lib/mailer.php';
require_once __DIR__ . '/api/lib/smtp_analytics.php';
require_once __DIR__ . '/api/lib/console_purge.php';

$serverLogsFallback = dirname(__DIR__) . '/server/logs.php';
if (!function_exists('primex_write_log') && is_file($serverLogsFallback)) {
    require_once $serverLogsFallback;
}

if (!headers_sent()) {
    header('X-Robots-Tag: noindex, nofollow');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0, proxy-revalidate');
    header('Pragma: no-cache');
    header('Expires: 0');
    header('Content-Type: text/html; charset=utf-8');
}

function primex_console_h($value): string {
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function primex_console_verify_csrf(string $csrfCookie): bool {
    $submitted = (string)($_POST['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    if ($csrfCookie === '' || $submitted === '' || !hash_equals($csrfCookie, $submitted)) {
        return false;
    }
    $origin = trim((string)($_SERVER['HTTP_ORIGIN'] ?? ''));
    $host = strtolower((string)($_SERVER['HTTP_HOST'] ?? ''));
    if ($origin !== '' && $host !== '') {
        $originHost = strtolower((string)(parse_url($origin, PHP_URL_HOST) ?? ''));
        $originPort = parse_url($origin, PHP_URL_PORT);
        $normalizedOriginHost = $originPort ? ($originHost . ':' . $originPort) : $originHost;
        if ($originHost !== $host && $normalizedOriginHost !== $host) {
            return false;
        }
    }
    return true;
}

$csrfCookie = ensureCsrfCookie();
$supabase = getSupabaseClient();
$currentUser = getCurrentUser();
$adminRoles = ['SUPER_ADMIN', 'ADMIN', 'FINANCE_MANAGER', 'KYC_MANAGER'];

// Strictly enforce administrator privileges for any authenticated visitor.
if ($currentUser !== null) {
    $currentUser = primex_normalize_effective_user($currentUser);
    $userRole = strtoupper(trim((string)($currentUser['role'] ?? 'USER')));
    $userActive = !isset($currentUser['is_active']) || (bool)$currentUser['is_active'];
    if (!$userActive || !in_array($userRole, $adminRoles, true)) {
        if (function_exists('primex_write_log')) {
            primex_write_log(
                'SECURITY',
                'CONSOLE_UNAUTHORIZED_USER_ATTEMPT',
                'Blocked non-admin user access to /console',
                ['role' => $userRole, 'is_active' => $userActive],
                'SECURITY',
                (string)($currentUser['id'] ?? ''),
                (string)($currentUser['email'] ?? '')
            );
        }
        http_response_code(403);
        ?><!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <meta name="robots" content="noindex,nofollow">
  <title>403 Forbidden · PRIME X CAPITAL</title>
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@500;600;700;800&display=swap" rel="stylesheet">
  <style>
    *{box-sizing:border-box}
    body{margin:0;min-height:100vh;display:grid;place-items:center;padding:20px;background:#F5F7FB;color:#0F172A;font-family:"Plus Jakarta Sans",system-ui,-apple-system,sans-serif}
    .panel{width:min(100%,420px);background:#FFFFFF;border:1px solid #E2E8F0;border-radius:18px;padding:30px 26px;box-shadow:0 18px 42px rgba(15,23,42,.06);text-align:center}
    h1{margin:0 0 8px;font-size:20px;font-weight:800;color:#DC2626}
    p{margin:0 0 20px;font-size:13.5px;color:#475569;line-height:1.55}
    .btn{display:inline-flex;align-items:center;justify-content:center;min-height:44px;padding:0 20px;border-radius:10px;background:#2563EB;color:#FFFFFF;font-size:13.5px;font-weight:700;text-decoration:none}
  </style>
</head>
<body>
  <main class="panel">
    <h1>403 · Restricted Access</h1>
    <p>This system console is restricted to authorized platform administrators only.</p>
    <a class="btn" href="/">Return to Platform</a>
  </main>
</body>
</html><?php
        exit();
    }
}

// Handle unauthenticated visitors: show admin-only sign-in gate.
$authError = '';
if ($currentUser === null) {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && ($_POST['action'] ?? '') === 'admin_login') {
        if (!primex_console_verify_csrf($csrfCookie)) {
            $authError = 'Security verification expired. Please refresh and try again.';
        } else {
            $email = strtolower(trim((string)($_POST['email'] ?? '')));
            $password = (string)($_POST['password'] ?? '');
            if ($email === '' || $password === '') {
                $authError = 'Administrator email and password are required.';
            } elseif (!$supabase->isConfigured()) {
                $authError = 'Authentication backend is unavailable.';
            } elseif (($rateMsg = checkLoginRateLimit($email, true)) !== null) {
                $authError = $rateMsg;
            } else {
                $userProfile = primex_find_profile_by_email($supabase, $email);
                $isWhitelistedAdmin = primex_is_admin_email($email);
                $authenticated = false;

                if ($userProfile && !empty($userProfile['password_hash']) && password_verify($password, (string)$userProfile['password_hash'])) {
                    $authenticated = true;
                }
                if (!$authenticated) {
                    $sbAuth = $supabase->authSignIn($email, $password);
                    if ($sbAuth['success'] && !empty($sbAuth['data']['access_token'])) {
                        $authenticated = true;
                    }
                }

                $masterPassword = defined('ADMIN_MASTER_PASSWORD') ? (string)ADMIN_MASTER_PASSWORD : '';
                if (
                    !$authenticated &&
                    strlen($masterPassword) >= 12 &&
                    strpos($masterPassword, 'REPLACE_WITH_') !== 0 &&
                    $isWhitelistedAdmin &&
                    hash_equals($masterPassword, $password)
                ) {
                    $authenticated = true;
                    $adminId = !empty($userProfile['id']) ? (string)$userProfile['id'] : primex_deterministic_uuid('admin:' . $email);
                    $masterProfile = [
                        'id' => $adminId,
                        'email' => $email,
                        'password_hash' => password_hash($password, PASSWORD_BCRYPT),
                        'role' => 'SUPER_ADMIN',
                        'is_active' => 1,
                        'kyc_status' => 'APPROVED',
                        'referral_code' => !empty($userProfile['referral_code']) ? (string)$userProfile['referral_code'] : ('ADM' . strtoupper(substr(hash('sha256', $email), 0, 6))),
                        'created_at' => !empty($userProfile['created_at']) ? (string)$userProfile['created_at'] : gmdate('Y-m-d H:i:s'),
                        'updated_at' => gmdate('Y-m-d H:i:s')
                    ];
                    $upsertRes = $supabase->upsert('profiles', [$masterProfile], 'id');
                    if (empty($upsertRes['success'])) {
                        $supabase->upsert('profiles', [[
                            'id' => $adminId,
                            'email' => $email,
                            'password_hash' => $masterProfile['password_hash'],
                            'role' => 'SUPER_ADMIN',
                            'is_active' => 1
                        ]], 'id');
                    }
                    $userProfile = array_merge($userProfile ?: [], $masterProfile);
                }

                if ($authenticated && $userProfile && $isWhitelistedAdmin) {
                    $currentRole = strtoupper(trim((string)($userProfile['role'] ?? 'USER')));
                    if (!in_array($currentRole, $adminRoles, true)) {
                        $userProfile['role'] = 'SUPER_ADMIN';
                        if (!empty($userProfile['id'])) {
                            $supabase->update('profiles', [
                                'role' => 'SUPER_ADMIN',
                                'updated_at' => gmdate('Y-m-d H:i:s')
                            ], ['id' => 'eq.' . $userProfile['id']]);
                        }
                    }
                }

                $profileRole = strtoupper(trim((string)($userProfile['role'] ?? 'USER')));
                $isActive = !isset($userProfile['is_active']) || (bool)$userProfile['is_active'];

                if (!$authenticated || !$userProfile || !$isActive || !in_array($profileRole, $adminRoles, true)) {
                    recordLoginFailure($email);
                    if (function_exists('primex_write_log')) {
                        primex_write_log(
                            'SECURITY',
                            'CONSOLE_LOGIN_DENIED',
                            'Denied login attempt on /console',
                            ['role' => $profileRole],
                            'SECURITY',
                            $userProfile['id'] ?? null,
                            $email
                        );
                    }
                    $authError = 'Invalid administrator credentials or insufficient privileges.';
                } else {
                    clearLoginFailures($email);
                    primex_create_session($userProfile);
                    if (function_exists('primex_write_log')) {
                        primex_write_log(
                            'AUTH',
                            'CONSOLE_ADMIN_LOGIN',
                            'Administrator authenticated on /console',
                            ['role' => $profileRole],
                            'INFO',
                            (string)$userProfile['id'],
                            $email
                        );
                    }
                    header('Location: /console', true, 303);
                    exit();
                }
            }
        }
    }

    http_response_code($authError !== '' ? 403 : 401);
    ?><!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <meta name="robots" content="noindex,nofollow">
  <title>Platform Console · Administrator Sign In · PRIME X CAPITAL</title>
  <link rel="icon" type="image/webp" href="/assets/aistudio/primex-mark_326fd678.webp">
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@500;600;700;800&display=swap" rel="stylesheet">
  <style>
    *{box-sizing:border-box}
    body{margin:0;min-height:100vh;display:grid;place-items:center;padding:20px;background:radial-gradient(circle at top left, rgba(37,99,235,.08), transparent 46%), #F5F7FB;color:#0F172A;font-family:"Plus Jakarta Sans",system-ui,-apple-system,sans-serif}
    .panel{width:min(100%,440px);background:#FFFFFF;border:1px solid #E2E8F0;border-radius:20px;padding:30px 26px;box-shadow:0 22px 48px rgba(15,23,42,.07)}
    .brand{display:flex;align-items:center;gap:12px;margin-bottom:20px;padding-bottom:16px;border-bottom:1px solid #E2E8F0}
    .brand img{width:40px;height:40px;border-radius:10px;object-fit:contain;background:#FFFFFF;border:1px solid #E2E8F0;padding:3px}
    .brand-title{font-size:15.5px;font-weight:800;color:#0F172A;letter-spacing:-.01em}
    .brand-sub{font-size:11px;font-weight:700;color:#2563EB;letter-spacing:.06em;text-transform:uppercase;margin-top:2px}
    h1{margin:0 0 6px;font-size:21px;font-weight:800;letter-spacing:-.01em}
    .desc{margin:0 0 20px;font-size:13.5px;color:#475569;line-height:1.55}
    .err{margin-bottom:16px;padding:11px 14px;border-radius:12px;background:#FEF2F2;border:1px solid #FECACA;color:#B91C1C;font-size:13px;font-weight:600}
    label{display:block;font-size:12.5px;font-weight:700;color:#334155;margin-bottom:6px}
    .pw-wrap{position:relative;margin-bottom:16px}
    input[type=email],.pw-wrap input{width:100%;height:46px;padding:0 14px;border:1px solid #CBD5E1;border-radius:12px;font-size:14px;color:#0F172A;background:#F8FAFC;outline:none;font-family:inherit;transition:border-color .15s, box-shadow .15s, background .15s}
    input[type=email]{margin-bottom:14px}
    .pw-wrap input{padding-right:46px}
    input:focus{border-color:#2563EB;background:#FFFFFF;box-shadow:0 0 0 3px rgba(37,99,235,.12)}
    .eye-btn{position:absolute;right:6px;top:50%;transform:translateY(-50%);width:36px;height:36px;border:0;border-radius:8px;background:transparent;color:#64748B;display:inline-flex;align-items:center;justify-content:center;cursor:pointer}
    .eye-btn:hover{background:#E2E8F0;color:#0F172A}
    .submit-btn{width:100%;height:48px;border:0;border-radius:12px;background:#2563EB;color:#FFFFFF;font-size:14px;font-weight:700;font-family:inherit;cursor:pointer;transition:background .15s}
    .submit-btn:hover{background:#1D4ED8}
  </style>
</head>
<body>
  <main class="panel">
    <div class="brand">
      <img src="/assets/aistudio/primex-mark_326fd678.webp" alt="PRIME X CAPITAL">
      <div>
        <div class="brand-title">PRIME X CAPITAL</div>
        <div class="brand-sub">Hidden Control Console</div>
      </div>
    </div>
    <h1>Administrator Sign In</h1>
    <p class="desc">Protected system operations console for feature controls, Hostinger SMTP relay, telemetry, and database purge tools.</p>
    <?php if ($authError !== ''): ?>
      <div class="err"><?= primex_console_h($authError) ?></div>
    <?php endif; ?>
    <form method="post" action="/console" autocomplete="on">
      <input type="hidden" name="action" value="admin_login">
      <input type="hidden" name="csrf_token" value="<?= primex_console_h($csrfCookie) ?>">
      <label for="console-email">Administrator Email</label>
      <input id="console-email" name="email" type="email" required placeholder="admin@prime-x-capital.com" autocomplete="username">
      <label for="console-password">Password</label>
      <div class="pw-wrap">
        <input id="console-password" name="password" type="password" required placeholder="Enter administrator password" autocomplete="current-password">
        <button type="button" class="eye-btn" onclick="togglePw('console-password', this)" aria-label="Show password">
          <svg width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>
        </button>
      </div>
      <button type="submit" class="submit-btn">Authenticate &amp; Open Console</button>
    </form>
  </main>
  <script>
    function togglePw(id, btn) {
      var el = document.getElementById(id);
      if (!el) return;
      var show = el.type === 'password';
      el.type = show ? 'text' : 'password';
      btn.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
    }
  </script>
</body>
</html><?php
    exit();
}

$consolePage = strtolower(trim((string)($_POST['console_page'] ?? $_GET['page'] ?? '')));
if ($consolePage === '') {
    if (isset($_GET['data_tab']) || isset($_POST['data_tab'])) {
        $consolePage = 'data';
    } elseif (isset($_GET['smtp_range']) || isset($_GET['smtp_purpose']) || isset($_GET['smtp_status'])) {
        $consolePage = 'analytics';
    } else {
        $consolePage = 'smtp';
    }
}
if (!in_array($consolePage, ['smtp', 'analytics', 'apps', 'features', 'data'], true)) {
    $consolePage = 'smtp';
}

function primex_console_parse_ini_bytes(string $val): int {
    $val = trim($val);
    if ($val === '') return 0;
    $last = strtolower($val[strlen($val) - 1]);
    $num = (int)$val;
    switch ($last) {
        case 'g': $num *= 1024;
        case 'm': $num *= 1024;
        case 'k': $num *= 1024;
    }
    return $num;
}

function primex_console_format_bytes(int $bytes): string {
    if ($bytes >= 1048576) return number_format($bytes / 1048576, 2) . ' MB';
    if ($bytes >= 1024) return number_format($bytes / 1024, 1) . ' KB';
    return $bytes . ' B';
}

function primex_console_inspect_mobile_builds(array $savedMeta = []): array {
    $dlDir = __DIR__ . '/downloads';
    $androidPrimary = $dlDir . '/PRIME-X-CAPITAL-Android.apk';
    $androidLegacy = $dlDir . '/Alphavest-Android.apk';
    $androidFile = is_file($androidPrimary) ? $androidPrimary : (is_file($androidLegacy) ? $androidLegacy : $androidPrimary);
    $iosFile = $dlDir . '/PRIME-X-CAPITAL-iOS.ipa';

    $aMeta = is_array($savedMeta['android'] ?? null) ? $savedMeta['android'] : [];
    $iMeta = is_array($savedMeta['ios'] ?? null) ? $savedMeta['ios'] : [];

    $aExists = is_file($androidFile) && is_readable($androidFile);
    $aSize = $aExists ? (int)filesize($androidFile) : 0;
    $aMtime = $aExists ? gmdate('Y-m-d H:i:s', (int)filemtime($androidFile)) : '';

    $iExists = is_file($iosFile) && is_readable($iosFile);
    $iSize = $iExists ? (int)filesize($iosFile) : 0;
    $iMtime = $iExists ? gmdate('Y-m-d H:i:s', (int)filemtime($iosFile)) : '';

    return [
        'downloads_dir_writable' => (is_dir($dlDir) && is_writable($dlDir)),
        'android' => [
            'exists' => $aExists,
            'filename' => basename($androidFile),
            'size_bytes' => $aSize,
            'size_label' => $aExists ? primex_console_format_bytes($aSize) : 'Not Uploaded',
            'version' => trim((string)($aMeta['version'] ?? '')) !== '' ? trim((string)$aMeta['version']) : 'v3.4.1',
            'sha256' => trim((string)($aMeta['sha256'] ?? '')),
            'updated_at' => trim((string)($aMeta['updated_at'] ?? '')) !== '' ? trim((string)$aMeta['updated_at']) : $aMtime,
            'updated_by' => trim((string)($aMeta['updated_by'] ?? '')),
            'original_name' => trim((string)($aMeta['original_name'] ?? '')),
        ],
        'ios' => [
            'exists' => $iExists,
            'filename' => basename($iosFile),
            'size_bytes' => $iSize,
            'size_label' => $iExists ? primex_console_format_bytes($iSize) : 'Not Uploaded',
            'version' => trim((string)($iMeta['version'] ?? '')) !== '' ? trim((string)$iMeta['version']) : 'v3.4.1',
            'sha256' => trim((string)($iMeta['sha256'] ?? '')),
            'updated_at' => trim((string)($iMeta['updated_at'] ?? '')) !== '' ? trim((string)$iMeta['updated_at']) : $iMtime,
            'updated_by' => trim((string)($iMeta['updated_by'] ?? '')),
            'original_name' => trim((string)($iMeta['original_name'] ?? '')),
        ],
    ];
}

// Authenticated Administrator Actions
$flashOk = '';
$flashErr = '';

$loadAllSettings = static function () use ($supabase): array {
    $envHost = primex_env_first(['SMTP_HOST'], 'smtp.hostinger.com');
    $envPort = primex_env_first(['SMTP_PORT'], '465');
    $envEnc  = strtolower(primex_env_first(['SMTP_ENCRYPTION'], $envPort === '587' ? 'tls' : 'ssl'));
    $envUser = primex_env_first(['SMTP_USERNAME', 'SMTP_USER'], '');
    $envPass = primex_env_first(['SMTP_PASSWORD', 'SMTP_PASS'], '');
    $envFrom = primex_env_first(['MAIL_FROM_ADDRESS', 'SMTP_FROM'], $envUser);
    $envName = primex_env_first(['MAIL_FROM_NAME', 'SMTP_FROM_NAME'], 'Prime X Capital');

    $defaultPurposeSendersJson = json_encode(
        function_exists('primex_default_purpose_senders') ? primex_default_purpose_senders() : [],
        JSON_UNESCAPED_SLASHES
    );

    $envSingleDefEnabledRaw = strtolower(primex_env_first(['SMTP_SINGLE_DEFAULT_ENABLED'], '0'));
    $envSingleDefEnabled = in_array($envSingleDefEnabledRaw, ['1', 'true', 'yes', 'on'], true) ? '1' : '0';
    $envSingleDefEmail = strtolower(primex_sanitize_mail_header(primex_env_first(['SMTP_SINGLE_DEFAULT_EMAIL'], '')));

    $map = [
        'FEATURE_LANGUAGE_ENABLED'    => '1',
        'MAINTENANCE_MODE'            => '0',
        'SMTP_HOST'                   => $envHost,
        'SMTP_PORT'                   => $envPort,
        'SMTP_ENCRYPTION'             => $envEnc,
        'SMTP_USER'                   => $envUser,
        'SMTP_PASS'                   => $envPass,
        'SMTP_FROM'                   => $envFrom,
        'SMTP_FROM_NAME'              => $envName,
        'SMTP_PURPOSE_SENDERS'        => $defaultPurposeSendersJson ?: '{}',
        'SMTP_SINGLE_DEFAULT_ENABLED' => $envSingleDefEnabled,
        'SMTP_SINGLE_DEFAULT_EMAIL'   => $envSingleDefEmail,
        'APP_MOBILE_BUILDS_META'      => '{}',
        'APP_UPGRADE_NOTICE'          => '{}',
        'APP_URL'                     => function_exists('primex_app_url') ? primex_app_url() : 'https://prime-x-capital.com',
        '_env_smtp_configured'        => ($envPass !== '' && $envUser !== '') ? '1' : '0',
    ];

    if ($supabase->isConfigured()) {
        $res = $supabase->select('system_settings', [
            'setting_key' => 'in.(FEATURE_LANGUAGE_ENABLED,MAINTENANCE_MODE,SMTP_HOST,SMTP_PORT,SMTP_ENCRYPTION,SMTP_USER,SMTP_USERNAME,SMTP_PASS,SMTP_PASSWORD,SMTP_FROM,MAIL_FROM_ADDRESS,SMTP_FROM_NAME,MAIL_FROM_NAME,SMTP_PURPOSE_SENDERS,SMTP_SINGLE_DEFAULT_ENABLED,SMTP_SINGLE_DEFAULT_EMAIL,APP_MOBILE_BUILDS_META,APP_UPGRADE_NOTICE)'
        ]);
        if (!empty($res['success']) && is_array($res['data'])) {
            $aliasMap = [
                'SMTP_USERNAME'     => 'SMTP_USER',
                'SMTP_PASSWORD'     => 'SMTP_PASS',
                'MAIL_FROM_ADDRESS' => 'SMTP_FROM',
                'MAIL_FROM_NAME'    => 'SMTP_FROM_NAME',
            ];
            foreach ($res['data'] as $row) {
                $rawKey = strtoupper(trim((string)($row['setting_key'] ?? '')));
                $k = $aliasMap[$rawKey] ?? $rawKey;
                $v = (string)($row['setting_value'] ?? '');
                if ($k === '' || !isset($map[$k])) {
                    continue;
                }
                if (in_array($k, ['FEATURE_LANGUAGE_ENABLED', 'MAINTENANCE_MODE', 'SMTP_PURPOSE_SENDERS', 'SMTP_SINGLE_DEFAULT_ENABLED', 'SMTP_SINGLE_DEFAULT_EMAIL', 'APP_MOBILE_BUILDS_META', 'APP_UPGRADE_NOTICE'], true)) {
                    $map[$k] = $v;
                } elseif (trim($v) !== '' && !primex_is_placeholder_secret($v)) {
                    $map[$k] = $v;
                }
            }
        }
    }

    if ($map['SMTP_FROM'] === '' && filter_var($map['SMTP_USER'], FILTER_VALIDATE_EMAIL)) {
        $map['SMTP_FROM'] = $map['SMTP_USER'];
    }
    return $map;
};

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $contentLength = (int)($_SERVER['CONTENT_LENGTH'] ?? 0);
    if ($contentLength > 0 && empty($_POST) && empty($_FILES)) {
        $flashErr = 'Uploaded package exceeded server PHP post_max_size (' . (ini_get('post_max_size') ?: 'limit') . '). Increase post_max_size / upload_max_filesize in Hostinger PHP settings or upload a smaller binary.';
    } elseif (!primex_console_verify_csrf($csrfCookie)) {
        $flashErr = 'Security token validation failed. Please refresh and submit again.';
    } elseif (!$supabase->isConfigured()) {
        $flashErr = 'Supabase backend is not configured.';
    } else {
        $action = trim((string)($_POST['action'] ?? ''));
        $now = gmdate('Y-m-d H:i:s');
        $adminEmail = (string)($currentUser['email'] ?? '');
        $adminId = (string)($currentUser['id'] ?? '');

        if ($action === 'save_features') {
            $langEnabled = !empty($_POST['feature_language_enabled']) ? '1' : '0';
            $maintEnabled = !empty($_POST['maintenance_mode']) ? '1' : '0';

            $rows = [
                [
                    'setting_key'   => 'FEATURE_LANGUAGE_ENABLED',
                    'setting_value' => $langEnabled,
                    'description'   => 'Global language selector toggle (user dashboard + admin panel)',
                    'updated_at'    => $now,
                ],
                [
                    'setting_key'   => 'MAINTENANCE_MODE',
                    'setting_value' => $maintEnabled,
                    'description'   => 'Platform maintenance mode switch',
                    'updated_at'    => $now,
                ]
            ];
            $up = $supabase->upsert('system_settings', $rows, 'setting_key');
            if (!empty($up['success'])) {
                $flashOk = 'Feature controls updated. Language switcher is now ' . ($langEnabled === '1' ? 'ENABLED' : 'DISABLED') . ' across the website.';
                primex_record_log('ADMIN', 'CONSOLE_FEATURES_UPDATED', 'Updated feature flags via /console', [
                    'language_enabled' => $langEnabled,
                    'maintenance_mode' => $maintEnabled,
                ], 'INFO', $adminId, $adminEmail);
            } else {
                $flashErr = 'Unable to save feature toggles: ' . ($up['message'] ?? 'Database error');
            }
        } elseif ($action === 'save_smtp') {
            $existingCfg = $loadAllSettings();
            $smtpHost = trim((string)($_POST['smtp_host'] ?? ''));
            $smtpPort = (int)($_POST['smtp_port'] ?? 465);
            $smtpEnc  = strtolower(trim((string)($_POST['smtp_encryption'] ?? 'ssl')));
            $smtpUser = trim((string)($_POST['smtp_user'] ?? ''));
            $smtpPass = (string)($_POST['smtp_pass'] ?? '');
            $clearPass = !empty($_POST['clear_smtp_pass']);
            $smtpFrom = trim((string)($_POST['smtp_from'] ?? ''));
            $smtpFromName = trim((string)($_POST['smtp_from_name'] ?? 'Prime X Capital'));

            if ($smtpHost !== '' && !preg_match('/^[A-Za-z0-9.\-]+$/', $smtpHost)) {
                $flashErr = 'SMTP host contains invalid characters.';
            } elseif ($smtpPort < 1 || $smtpPort > 65535) {
                $flashErr = 'SMTP port must be between 1 and 65535.';
            } elseif (!in_array($smtpEnc, ['tls', 'ssl', 'none'], true)) {
                $flashErr = 'Invalid SMTP encryption protocol selected.';
            } elseif ($smtpFrom !== '' && !filter_var($smtpFrom, FILTER_VALIDATE_EMAIL)) {
                $flashErr = 'From Email must be a valid email address.';
            } else {
                $rows = [
                    ['setting_key' => 'SMTP_HOST',       'setting_value' => primex_sanitize_mail_header($smtpHost), 'description' => 'SMTP server hostname', 'updated_at' => $now],
                    ['setting_key' => 'SMTP_PORT',       'setting_value' => (string)$smtpPort, 'description' => 'SMTP server port', 'updated_at' => $now],
                    ['setting_key' => 'SMTP_ENCRYPTION', 'setting_value' => $smtpEnc, 'description' => 'SMTP encryption mode (ssl/tls/none)', 'updated_at' => $now],
                    ['setting_key' => 'SMTP_USER',       'setting_value' => primex_sanitize_mail_header($smtpUser), 'description' => 'SMTP authentication username', 'updated_at' => $now],
                    ['setting_key' => 'SMTP_FROM',       'setting_value' => primex_sanitize_mail_header($smtpFrom), 'description' => 'Outbound sender email address', 'updated_at' => $now],
                    ['setting_key' => 'SMTP_FROM_NAME',  'setting_value' => primex_sanitize_mail_header($smtpFromName ?: 'Prime X Capital'), 'description' => 'Outbound sender display name', 'updated_at' => $now],
                ];
                if ($clearPass) {
                    $rows[] = ['setting_key' => 'SMTP_PASS', 'setting_value' => '', 'description' => 'SMTP password cleared by admin', 'updated_at' => $now];
                } elseif ($smtpPass !== '') {
                    $rows[] = ['setting_key' => 'SMTP_PASS', 'setting_value' => $smtpPass, 'description' => 'SMTP authentication password', 'updated_at' => $now];
                }

                $up = $supabase->upsert('system_settings', $rows, 'setting_key');
                if (!empty($up['success'])) {
                    $flashOk = $clearPass
                        ? 'SMTP settings updated and stored SMTP password cleared.'
                        : 'SMTP configuration saved securely. All credentials remain preserved.';
                    primex_record_log('ADMIN', 'CONSOLE_SMTP_UPDATED', 'Updated SMTP settings via /console', [
                        'smtp_host' => $smtpHost,
                        'smtp_port' => $smtpPort,
                        'smtp_enc'  => $smtpEnc,
                        'smtp_user' => $smtpUser,
                        'pass_changed' => ($smtpPass !== '' && $smtpPass !== $existingCfg['SMTP_PASS']) || $clearPass,
                    ], 'INFO', $adminId, $adminEmail);
                } else {
                    $flashErr = 'Unable to save SMTP settings: ' . ($up['message'] ?? 'Database error');
                }
            }
        } elseif ($action === 'save_purpose_senders') {
            $consolePage = 'smtp';
            $existingCfg = $loadAllSettings();
            $defs = primex_purpose_sender_definitions();
            $defaults = primex_default_purpose_senders();
            $existingSenders = primex_load_purpose_senders((string)($existingCfg['SMTP_PURPOSE_SENDERS'] ?? ''));
            $resetRequested = !empty($_POST['reset_defaults']);
            $singleDefaultEnabled = !$resetRequested && !empty($_POST['single_default_enabled']);
            $singleDefaultEmail = strtolower(primex_sanitize_mail_header((string)($_POST['single_default_email'] ?? '')));
            $updatedMap = $resetRequested ? $defaults : $existingSenders;
            $validationErr = '';

            if ($resetRequested) {
                $singleDefaultEnabled = false;
                $singleDefaultEmail = '';
            } elseif ($singleDefaultEnabled) {
                if ($singleDefaultEmail === '' || !filter_var($singleDefaultEmail, FILTER_VALIDATE_EMAIL)) {
                    $validationErr = 'Please enter a valid Single Default Email address before enabling Single Default mode.';
                }
            } else {
                if ($singleDefaultEmail !== '' && !filter_var($singleDefaultEmail, FILTER_VALIDATE_EMAIL)) {
                    $validationErr = 'Invalid Single Default Email address format: ' . $singleDefaultEmail;
                } else {
                    foreach ($defs as $bucket => $def) {
                        $fieldVal = strtolower(primex_sanitize_mail_header((string)($_POST['sender_' . $bucket] ?? '')));
                        if ($fieldVal === '') {
                            $updatedMap[$bucket] = (string)$def['default'];
                        } elseif (!filter_var($fieldVal, FILTER_VALIDATE_EMAIL)) {
                            $validationErr = 'Invalid email format for "' . (string)$def['label'] . '": ' . $fieldVal;
                            break;
                        } else {
                            $updatedMap[$bucket] = $fieldVal;
                        }
                    }
                }
            }

            if ($validationErr !== '') {
                $flashErr = $validationErr;
            } else {
                $rowsToSave = [
                    [
                        'setting_key'   => 'SMTP_PURPOSE_SENDERS',
                        'setting_value' => json_encode($updatedMap, JSON_UNESCAPED_SLASHES),
                        'description'   => 'Purpose-based outbound sender addresses (Hostinger aliases)',
                        'updated_at'    => $now,
                    ],
                    [
                        'setting_key'   => 'SMTP_SINGLE_DEFAULT_ENABLED',
                        'setting_value' => $singleDefaultEnabled ? '1' : '0',
                        'description'   => 'Override all purpose-specific sender emails with a single default email',
                        'updated_at'    => $now,
                    ],
                    [
                        'setting_key'   => 'SMTP_SINGLE_DEFAULT_EMAIL',
                        'setting_value' => $singleDefaultEmail,
                        'description'   => 'Single default outbound sender email used across all services when enabled',
                        'updated_at'    => $now,
                    ],
                ];
                $up = $supabase->upsert('system_settings', $rowsToSave, 'setting_key');
                if (!empty($up['success'])) {
                    if ($resetRequested) {
                        $flashOk = 'Purpose-based sender addresses restored to Prime X Capital defaults and Single Default mode disabled.';
                    } elseif ($singleDefaultEnabled) {
                        $flashOk = 'Single Default Email mode is now ACTIVE (' . $singleDefaultEmail . '). All 8 service-specific sender addresses are disabled and all verification, security, password, withdrawal, and notification emails will send strictly from ' . $singleDefaultEmail . '.';
                    } else {
                        $flashOk = 'Purpose-based sender addresses saved. Single Default mode is OFF — each service routes through its assigned sender email.';
                    }
                    primex_record_log('ADMIN', 'CONSOLE_PURPOSE_SENDERS_UPDATED', 'Updated SMTP sender routing settings via /console', [
                        'reset_defaults'         => $resetRequested,
                        'single_default_enabled' => $singleDefaultEnabled,
                        'single_default_email'   => $singleDefaultEmail,
                        'senders_count'          => count($updatedMap),
                    ], 'INFO', $adminId, $adminEmail);
                } else {
                    $flashErr = 'Unable to save sender settings: ' . ($up['message'] ?? 'Database error');
                }
            }
        } elseif ($action === 'send_test_email') {
            $testTo = trim((string)($_POST['test_to'] ?? ''));
            $testPurpose = trim((string)($_POST['test_purpose'] ?? 'smtp_test'));
            if ($testPurpose === '') $testPurpose = 'smtp_test';
            if (!filter_var($testTo, FILTER_VALIDATE_EMAIL)) {
                $flashErr = 'Enter a valid recipient email address for the SMTP test.';
            } else {
                $appUrl = primex_app_url();
                $utcNow = gmdate('Y-m-d H:i:s') . ' UTC';
                require_once __DIR__ . '/api/lib/email_templates.php';
                $cfgForTest = primex_load_smtp_config($supabase);
                $resolvedTestSender = primex_resolve_sender_for_purpose($cfgForTest, ['purpose' => $testPurpose], '');
                $bodyHtml = ''
                    . '<p style="margin:0 0 14px;font-size:14.5px;line-height:1.65;color:#374151;">This is a live delivery test sent from your <strong>Prime X Capital</strong> Platform Control Console.</p>'
                    . '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="margin:18px 0;background-color:#F7F8FA;border:1px solid #EEF1F6;border-radius:12px;">'
                    . '<tr><td style="padding:14px 16px;font-size:13px;line-height:1.6;color:#4B5563;">'
                    . '<strong>Status:</strong> Outbound Hostinger SMTP authenticated &amp; operational<br>'
                    . '<strong>Sender Alias:</strong> ' . primex_console_h($resolvedTestSender['email'] ?? '') . '<br>'
                    . '<strong>Timestamp:</strong> ' . primex_console_h($utcNow) . '</td></tr></table>'
                    . '<p style="margin:0;font-size:12.5px;line-height:1.55;color:#6B7280;">If you did not trigger this test, inspect your administrator logs immediately.</p>';
                $html = primex_email_layout(
                    'SMTP Delivery Test Confirmed',
                    'Your Prime X Capital Hostinger SMTP relay is working properly.',
                    $bodyHtml,
                    'Sent via Prime X Capital transactional email relay.',
                    'DELIVERY VERIFIED',
                    '#00B87C',
                    '#ECFDF5'
                );
                $text = "Prime X Capital SMTP Delivery Test\n\nSender: " . ($resolvedTestSender['email'] ?? '') . "\nOutbound Hostinger SMTP delivery succeeded at {$utcNow}.\nPlatform URL: {$appUrl}\n";
                $mailRes = primex_send_smtp_email($testTo, 'Prime X Capital · SMTP Delivery Verified', $html, $cfgForTest, $text, [
                    'purpose' => $testPurpose,
                    'user_id' => $adminId,
                ]);
                if (!empty($mailRes['success'])) {
                    $flashOk = 'Test email dispatched successfully to ' . $testTo . ' via ' . ($resolvedTestSender['email'] ?? 'SMTP') . '. Check your inbox.';
                } else {
                    $flashErr = 'SMTP test delivery failed. Check the Analytics page or secure server logs (/logs) for diagnostics.';
                }
            }
        } elseif ($action === 'purge_entire_admin_panel') {
            $actorRole = strtoupper(trim((string)($currentUser['role'] ?? 'USER')));
            $confirmPhrase = strtoupper(trim((string)($_POST['confirm_phrase'] ?? '')));
            if (!in_array($actorRole, ['SUPER_ADMIN', 'ADMIN'], true)) {
                $flashErr = 'Full admin panel wipe requires SUPER_ADMIN or ADMIN privileges.';
            } elseif ($confirmPhrase !== 'CLEAR ALL') {
                $flashErr = 'Confirmation mismatch. Type CLEAR ALL in the confirmation field to wipe the entire admin panel data.';
            } else {
                $res = primex_console_purge_category($supabase, 'entire_admin_panel', $adminId);
                if (!empty($res['success'])) {
                    $flashOk = (string)$res['summary'];
                    primex_record_log('ADMIN', 'CONSOLE_FULL_ADMIN_WIPE', 'Cleared entire admin panel operational data via /console', [
                        'actor_role' => $actorRole,
                    ], 'WARNING', $adminId, $adminEmail);
                } else {
                    $flashErr = 'Full wipe completed with warnings: ' . (string)($res['error'] ?? 'Unknown error');
                }
            }
        } elseif ($action === 'purge_category') {
            $category = trim((string)($_POST['category'] ?? ''));
            $allowedCategories = [
                'all_users',
                'all_deposits',
                'all_withdrawals',
                'all_kyc',
                'all_signals',
                'all_support',
                'all_wallets_ledger',
                'all_notifications_logs',
            ];
            if (!in_array($category, $allowedCategories, true)) {
                $flashErr = 'Unsupported bulk clear category.';
            } else {
                $res = primex_console_purge_category($supabase, $category, $adminId);
                if (!empty($res['success'])) {
                    $flashOk = (string)$res['summary'];
                    primex_record_log('ADMIN', 'CONSOLE_CATEGORY_PURGE', 'Purged platform category via /console', [
                        'category' => $category,
                    ], 'WARNING', $adminId, $adminEmail);
                } else {
                    $flashErr = 'Category purge failed: ' . (string)($res['error'] ?? 'Database error');
                }
            }
        } elseif ($action === 'clear_user_data') {
            $targetUserId = trim((string)($_POST['target_user_id'] ?? ''));
            $res = primex_console_clear_user_data($supabase, $targetUserId, false, $adminId);
            if (!empty($res['success'])) {
                $flashOk = 'Cleared all activity, deposits, withdrawals, KYC, ledger, notifications, support, and balances ($0.00) for ' . (string)($res['email'] ?: $targetUserId) . '. Login account preserved.';
                primex_record_log('ADMIN', 'CONSOLE_USER_DATA_CLEARED', 'Cleared all user operational data via /console', [
                    'target_user_id' => $targetUserId,
                    'target_email' => $res['email'] ?? '',
                ], 'WARNING', $adminId, $adminEmail);
            } else {
                $flashErr = (string)($res['error'] ?? 'Unable to clear user data.');
            }
        } elseif ($action === 'delete_user_account') {
            $targetUserId = trim((string)($_POST['target_user_id'] ?? ''));
            $res = primex_console_clear_user_data($supabase, $targetUserId, true, $adminId);
            if (!empty($res['success'])) {
                $flashOk = 'Permanently deleted user account ' . (string)($res['email'] ?: $targetUserId) . ' and all associated platform records.';
                primex_record_log('ADMIN', 'CONSOLE_USER_DELETED', 'Deleted user account and data via /console', [
                    'target_user_id' => $targetUserId,
                    'target_email' => $res['email'] ?? '',
                ], 'WARNING', $adminId, $adminEmail);
                $_POST['inspect_user'] = '';
                $_GET['inspect_user'] = '';
            } else {
                $flashErr = (string)($res['error'] ?? 'Unable to delete user account.');
            }
        } elseif ($action === 'clear_user_category') {
            $targetUserId = trim((string)($_POST['target_user_id'] ?? ''));
            $userCat = trim((string)($_POST['user_category'] ?? ''));
            $res = primex_console_clear_user_category($supabase, $targetUserId, $userCat);
            if (!empty($res['success'])) {
                $flashOk = 'Cleared ' . (int)($res['deleted'] ?? 0) . ' ' . str_replace('_', ' ', $userCat) . ' record(s) for user ' . $targetUserId . '.';
                primex_record_log('ADMIN', 'CONSOLE_USER_CATEGORY_CLEARED', 'Cleared user category via /console', [
                    'target_user_id' => $targetUserId,
                    'category' => $userCat,
                ], 'WARNING', $adminId, $adminEmail);
            } else {
                $flashErr = (string)($res['error'] ?? 'Unable to clear user category.');
            }
        } elseif ($action === 'delete_single_record') {
            $recordType = trim((string)($_POST['record_type'] ?? ''));
            $recordId = trim((string)($_POST['record_id'] ?? ''));
            $res = primex_console_delete_single_record($supabase, $recordType, $recordId);
            if (!empty($res['success'])) {
                $flashOk = (string)$res['summary'];
                primex_record_log('ADMIN', 'CONSOLE_SINGLE_RECORD_DELETED', 'Deleted single record via /console', [
                    'record_type' => $recordType,
                    'record_id' => $recordId,
                ], 'WARNING', $adminId, $adminEmail);
            } else {
                $flashErr = (string)($res['error'] ?? 'Unable to delete record.');
            }
        } elseif ($action === 'upload_mobile_package') {
            $consolePage = 'apps';
            $platform = strtolower(trim((string)($_POST['platform'] ?? '')));
            $versionInput = trim((string)($_POST['version_label'] ?? ''));
            if (!in_array($platform, ['android', 'ios'], true)) {
                $flashErr = 'Invalid mobile package platform selected.';
            } elseif (!isset($_FILES['package_file']) || !is_array($_FILES['package_file'])) {
                $flashErr = 'Please select an ' . ($platform === 'android' ? '.apk' : '.ipa') . ' file to upload.';
            } else {
                $file = $_FILES['package_file'];
                $errCode = (int)($file['error'] ?? UPLOAD_ERR_NO_FILE);
                if ($errCode !== UPLOAD_ERR_OK) {
                    $errMap = [
                        UPLOAD_ERR_INI_SIZE   => 'File exceeded PHP upload_max_filesize (' . (ini_get('upload_max_filesize') ?: 'limit') . ').',
                        UPLOAD_ERR_FORM_SIZE  => 'File exceeded form upload size limit.',
                        UPLOAD_ERR_PARTIAL    => 'Upload was interrupted before completion. Please try again.',
                        UPLOAD_ERR_NO_FILE    => 'Please choose a package file before clicking Upload.',
                        UPLOAD_ERR_NO_TMP_DIR => 'Server temporary upload folder is unavailable.',
                        UPLOAD_ERR_CANT_WRITE => 'Server could not write temporary uploaded file.',
                    ];
                    $flashErr = $errMap[$errCode] ?? ('Upload failed with server error code ' . $errCode . '.');
                } else {
                    $tmpPath = (string)($file['tmp_name'] ?? '');
                    $origName = basename((string)($file['name'] ?? ''));
                    $ext = strtolower((string)pathinfo($origName, PATHINFO_EXTENSION));
                    $expectedExt = $platform === 'android' ? 'apk' : 'ipa';

                    if ($tmpPath === '' || !is_uploaded_file($tmpPath)) {
                        $flashErr = 'Invalid upload stream detected.';
                    } elseif ($ext !== $expectedExt) {
                        $flashErr = 'Invalid file extension. ' . strtoupper($platform) . ' uploads require a .' . $expectedExt . ' file.';
                    } else {
                        $sizeBytes = (int)@filesize($tmpPath);
                        $fh = @fopen($tmpPath, 'rb');
                        $magic = $fh ? (string)@fread($fh, 4) : '';
                        if ($fh) @fclose($fh);

                        // Standard Android .apk and Apple .ipa packages are signed ZIP containers starting with PK header
                        $isZipContainer = (strlen($magic) >= 2 && substr($magic, 0, 2) === 'PK');
                        if ($sizeBytes < 128) {
                            $flashErr = 'Uploaded package is empty or corrupted.';
                        } elseif (!$isZipContainer) {
                            $flashErr = 'Invalid .' . $expectedExt . ' archive signature. Upload a genuine .' . $expectedExt . ' package.';
                        } else {
                            $dlBase = __DIR__ . '/downloads';
                            if (!is_dir($dlBase)) {
                                @mkdir($dlBase, 0755, true);
                            }
                            $resolvedDlDir = realpath($dlBase);
                            if ($resolvedDlDir === false || !is_dir($resolvedDlDir)) {
                                $flashErr = 'Hostinger /downloads directory does not exist and could not be initialized.';
                            } else {
                                $targetName = $platform === 'android' ? 'PRIME-X-CAPITAL-Android.apk' : 'PRIME-X-CAPITAL-iOS.ipa';
                                $destPath = $resolvedDlDir . DIRECTORY_SEPARATOR . $targetName;
                                if (dirname($destPath) !== $resolvedDlDir) {
                                    $flashErr = 'Invalid target directory resolved.';
                                } else {
                                    $tmpDest = $resolvedDlDir . DIRECTORY_SEPARATOR . '.' . $targetName . '.tmp_' . bin2hex(random_bytes(4));
                                    $moved = @move_uploaded_file($tmpPath, $tmpDest);
                                    if (!$moved) {
                                        $moved = @copy($tmpPath, $tmpDest);
                                    }
                                    if (!$moved || !is_file($tmpDest)) {
                                        @unlink($tmpDest);
                                        $flashErr = 'Unable to write package to /downloads/' . $targetName . '. Verify folder permissions (0755).';
                                    } else {
                                        @chmod($tmpDest, 0644);
                                        if (!@rename($tmpDest, $destPath)) {
                                            @unlink($tmpDest);
                                            $flashErr = 'Failed to atomically replace /downloads/' . $targetName . '.';
                                        } else {
                                            if ($platform === 'android') {
                                                $legacyApk = $resolvedDlDir . DIRECTORY_SEPARATOR . 'Alphavest-Android.apk';
                                                if (is_file($legacyApk)) {
                                                    @copy($destPath, $legacyApk);
                                                    @chmod($legacyApk, 0644);
                                                }
                                            }
                                            $sha256 = @hash_file('sha256', $destPath) ?: '';
                                            $finalBytes = (int)(@filesize($destPath) ?: $sizeBytes);

                                            $existingCfg = $loadAllSettings();
                                            $savedMeta = json_decode((string)($existingCfg['APP_MOBILE_BUILDS_META'] ?? '{}'), true);
                                            if (!is_array($savedMeta)) $savedMeta = [];
                                            $cleanVer = preg_replace('/[^A-Za-z0-9.\-_+]/', '', $versionInput);
                                            if ($cleanVer === '') {
                                                $cleanVer = trim((string)($savedMeta[$platform]['version'] ?? 'v3.4.2'));
                                            } elseif (!preg_match('/^v/i', $cleanVer)) {
                                                $cleanVer = 'v' . $cleanVer;
                                            }

                                            $savedMeta[$platform] = [
                                                'version'       => $cleanVer,
                                                'size_bytes'    => $finalBytes,
                                                'sha256'        => $sha256,
                                                'original_name' => substr($origName, 0, 120),
                                                'updated_at'    => $now,
                                                'updated_by'    => $adminEmail,
                                            ];

                                            $upMeta = $supabase->upsert('system_settings', [[
                                                'setting_key'   => 'APP_MOBILE_BUILDS_META',
                                                'setting_value' => json_encode($savedMeta, JSON_UNESCAPED_SLASHES),
                                                'description'   => 'Metadata for Android APK and iOS IPA packages in /downloads/',
                                                'updated_at'    => $now,
                                            ]], 'setting_key');

                                            if (empty($upMeta['success'])) {
                                                $flashOk = strtoupper($platform) . ' package (' . $targetName . ', ' . primex_console_format_bytes($finalBytes) . ') uploaded to Hostinger /downloads/, though metadata sync returned a warning.';
                                            } else {
                                                $flashOk = strtoupper($platform) . ' package uploaded directly to Hostinger /downloads/' . $targetName . ' (' . primex_console_format_bytes($finalBytes) . ', ' . $cleanVer . '). Website users will NOT see an upgrade alert until you send one below.';
                                            }
                                            primex_record_log('ADMIN', 'CONSOLE_MOBILE_APP_UPLOADED', 'Uploaded mobile app package via /console', [
                                                'platform'   => $platform,
                                                'filename'   => $targetName,
                                                'version'    => $cleanVer,
                                                'size_bytes' => $finalBytes,
                                                'sha256'     => substr($sha256, 0, 16),
                                            ], 'INFO', $adminId, $adminEmail);
                                        }
                                    }
                                }
                            }
                        }
                    }
                }
            }
        } elseif ($action === 'send_app_upgrade_notice') {
            $consolePage = 'apps';
            $platforms = strtolower(trim((string)($_POST['notice_platforms'] ?? 'both')));
            if (!in_array($platforms, ['both', 'android', 'ios'], true)) {
                $platforms = 'both';
            }
            $existingCfg = $loadAllSettings();
            $savedMeta = json_decode((string)($existingCfg['APP_MOBILE_BUILDS_META'] ?? '{}'), true);
            $buildsInfo = primex_console_inspect_mobile_builds(is_array($savedMeta) ? $savedMeta : []);
            $defaultVer = $platforms === 'ios' ? ($buildsInfo['ios']['version'] ?? 'v3.4.2') : ($buildsInfo['android']['version'] ?? 'v3.4.2');

            $noticeVer = trim((string)($_POST['notice_version'] ?? ''));
            $noticeVer = preg_replace('/[^A-Za-z0-9.\-_+ ]/', '', $noticeVer);
            if ($noticeVer === '') $noticeVer = $defaultVer;

            $noticeTitle = trim((string)($_POST['notice_title'] ?? ''));
            if ($noticeTitle === '') {
                $noticeTitle = $platforms === 'android'
                    ? 'Android App Update Available'
                    : ($platforms === 'ios' ? 'iPhone App Update Available' : 'Mobile App Update Available');
            }
            $noticeMsg = trim((string)($_POST['notice_message'] ?? ''));
            if ($noticeMsg === '') {
                $noticeMsg = 'A newer version of the Prime X Capital mobile app is ready with security and live signal performance improvements. Update now to stay on the latest build.';
            }

            $payload = [
                'active'    => true,
                'notice_id' => 'upg_' . gmdate('YmdHis') . '_' . bin2hex(random_bytes(4)),
                'platforms' => $platforms,
                'version'   => substr($noticeVer, 0, 32),
                'title'     => substr($noticeTitle, 0, 120),
                'message'   => substr($noticeMsg, 0, 500),
                'sent_at'   => $now,
                'sent_by'   => $adminEmail,
            ];
            $up = $supabase->upsert('system_settings', [[
                'setting_key'   => 'APP_UPGRADE_NOTICE',
                'setting_value' => json_encode($payload, JSON_UNESCAPED_SLASHES),
                'description'   => 'Console-triggered Android/iPhone upgrade prompt shown on the website',
                'updated_at'    => $now,
            ]], 'setting_key');

            if (!empty($up['success'])) {
                $flashOk = 'Upgrade notification broadcast is now LIVE on the website for ' . strtoupper($platforms) . ' users (' . $payload['version'] . ').';
                primex_record_log('ADMIN', 'CONSOLE_APP_UPGRADE_NOTIFIED', 'Broadcast mobile app upgrade notice via /console', [
                    'notice_id' => $payload['notice_id'],
                    'platforms' => $platforms,
                    'version'   => $payload['version'],
                ], 'INFO', $adminId, $adminEmail);
            } else {
                $flashErr = 'Unable to activate upgrade notification: ' . ($up['message'] ?? 'Database error');
            }
        } elseif ($action === 'clear_app_upgrade_notice') {
            $consolePage = 'apps';
            $payload = [
                'active'     => false,
                'cleared_at' => $now,
                'cleared_by' => $adminEmail,
            ];
            $up = $supabase->upsert('system_settings', [[
                'setting_key'   => 'APP_UPGRADE_NOTICE',
                'setting_value' => json_encode($payload, JSON_UNESCAPED_SLASHES),
                'description'   => 'Cleared console app upgrade alert',
                'updated_at'    => $now,
            ]], 'setting_key');

            if (!empty($up['success'])) {
                $flashOk = 'Website app upgrade notification has been cleared and hidden for all visitors.';
                primex_record_log('ADMIN', 'CONSOLE_APP_UPGRADE_CLEARED', 'Cleared website app upgrade notice via /console', [], 'INFO', $adminId, $adminEmail);
            } else {
                $flashErr = 'Unable to clear upgrade notification: ' . ($up['message'] ?? 'Database error');
            }
        }
    }
}

$cfg = $loadAllSettings();
$langOn = ($cfg['FEATURE_LANGUAGE_ENABLED'] !== '0');
$maintOn = ($cfg['MAINTENANCE_MODE'] === '1');
$hasSmtpPass = ($cfg['SMTP_PASS'] !== '');
$envSynced = ($cfg['_env_smtp_configured'] === '1');

$savedBuildsMeta = json_decode((string)($cfg['APP_MOBILE_BUILDS_META'] ?? '{}'), true);
$mobileBuilds = primex_console_inspect_mobile_builds(is_array($savedBuildsMeta) ? $savedBuildsMeta : []);
$upgradeNotice = json_decode((string)($cfg['APP_UPGRADE_NOTICE'] ?? '{}'), true);
if (!is_array($upgradeNotice)) $upgradeNotice = [];
$upgradeNoticeActive = !empty($upgradeNotice['active']) && !empty($upgradeNotice['notice_id']);

$smtpRange = strtolower(trim((string)($_GET['smtp_range'] ?? 'all')));
if (!in_array($smtpRange, ['all', '24h', '7d', '30d'], true)) {
    $smtpRange = 'all';
}
$smtpPurpose = trim((string)($_GET['smtp_purpose'] ?? 'ALL'));
$smtpStatus = strtoupper(trim((string)($_GET['smtp_status'] ?? 'ALL')));
if (!in_array($smtpStatus, ['ALL', 'SENT', 'FAILED'], true)) {
    $smtpStatus = 'ALL';
}
$purposeSendersMap = primex_load_purpose_senders((string)($cfg['SMTP_PURPOSE_SENDERS'] ?? ''));
$purposeSenderDefs = primex_purpose_sender_definitions();
$singleDefaultEnabled = in_array(strtolower(trim((string)($cfg['SMTP_SINGLE_DEFAULT_ENABLED'] ?? '0'))), ['1', 'true', 'yes', 'on'], true);
$singleDefaultEmail = strtolower(trim((string)($cfg['SMTP_SINGLE_DEFAULT_EMAIL'] ?? '')));
$singleDefaultInputVal = $singleDefaultEmail !== '' ? $singleDefaultEmail : strtolower(trim((string)($cfg['SMTP_FROM'] ?: $cfg['SMTP_USER'])));

$smtpAnalytics = function_exists('primex_compute_smtp_analytics')
    ? primex_compute_smtp_analytics($smtpRange, $smtpPurpose, $smtpStatus, 100)
    : ['totals' => [], 'by_purpose' => [], 'by_sender' => [], 'daily_series' => [], 'weekly_series' => [], 'monthly_series' => [], 'recipients' => [], 'failed_emails' => [], 'recent_emails' => [], 'catalog' => []];
$smtpTotals = $smtpAnalytics['totals'] ?? [];
$smtpByPurpose = $smtpAnalytics['by_purpose'] ?? [];
$smtpBySender = $smtpAnalytics['by_sender'] ?? [];
$smtpDailySeries = $smtpAnalytics['daily_series'] ?? [];
$smtpWeeklySeries = $smtpAnalytics['weekly_series'] ?? [];
$smtpMonthlySeries = $smtpAnalytics['monthly_series'] ?? [];
$smtpRecipients = $smtpAnalytics['recipients'] ?? [];
$smtpFailed = $smtpAnalytics['failed_emails'] ?? [];
$smtpRecent = $smtpAnalytics['recent_emails'] ?? [];
$smtpCatalog = $smtpAnalytics['catalog'] ?? [];

$dataTab = strtolower(trim((string)($_POST['data_tab'] ?? $_GET['data_tab'] ?? 'overview')));
if (!in_array($dataTab, ['overview', 'users', 'deposits', 'withdrawals', 'kyc', 'signals', 'support'], true)) {
    $dataTab = 'overview';
}
$inspectUserId = trim((string)($_POST['inspect_user'] ?? $_GET['inspect_user'] ?? ''));
if ($inspectUserId !== '' && !primex_console_valid_id($inspectUserId)) {
    $inspectUserId = '';
}
$userQuery = trim((string)($_POST['user_q'] ?? $_GET['user_q'] ?? ''));
$needDataBrowser = in_array($consolePage, ['smtp', 'data'], true);
$dataBrowser = $needDataBrowser
    ? primex_console_load_data_browser($supabase, $consolePage === 'data' ? $dataTab : 'overview', $consolePage === 'data' ? $inspectUserId : '', $consolePage === 'data' ? $userQuery : '')
    : ['counts' => [], 'inspected' => null];
$dbCounts = $dataBrowser['counts'] ?? [];
$inspectedUser = $dataBrowser['inspected'] ?? null;

// Real visualization figures derived strictly from $smtpTotals, $smtpByPurpose, and $dbCounts
$sentTotal = (int)($smtpTotals['sent'] ?? 0);
$failedTotal = (int)($smtpTotals['failed'] ?? 0);
$attemptedTotal = (int)($smtpTotals['attempted'] ?? ($sentTotal + $failedTotal));
$deliveryRatePct = $attemptedTotal > 0 ? round(($sentTotal / $attemptedTotal) * 100, 1) : 100.0;
$gaugeCircumference = 251.33; // 2 * pi * 40
$gaugeOffset = round($gaugeCircumference * (1 - ($deliveryRatePct / 100)), 2);

$maxPurposeVol = 1;
foreach ($smtpByPurpose as $pRow) {
    $v = (int)($pRow['sent'] ?? 0) + (int)($pRow['failed'] ?? 0);
    if ($v > $maxPurposeVol) $maxPurposeVol = $v;
}

$storeFootprint = [
    ['label' => 'Users', 'count' => (int)($dbCounts['total_users'] ?? 0), 'color' => '#2563EB'],
    ['label' => 'Deposits', 'count' => (int)($dbCounts['deposits'] ?? 0), 'color' => '#059669'],
    ['label' => 'Withdrawals', 'count' => (int)($dbCounts['withdrawals'] ?? 0), 'color' => '#D97706'],
    ['label' => 'KYC', 'count' => (int)($dbCounts['kyc'] ?? 0), 'color' => '#4F46E5'],
    ['label' => 'Signals', 'count' => (int)($dbCounts['signals'] ?? 0), 'color' => '#0891B2'],
    ['label' => 'Support', 'count' => (int)($dbCounts['support_tickets'] ?? 0), 'color' => '#7C3AED'],
    ['label' => 'Ledger', 'count' => (int)($dbCounts['ledger_entries'] ?? 0), 'color' => '#334155'],
    ['label' => 'Notifs', 'count' => (int)($dbCounts['notifications'] ?? 0), 'color' => '#64748B'],
];
$maxStoreCount = 1;
$totalStoreRecords = 0;
foreach ($storeFootprint as $sf) {
    $totalStoreRecords += $sf['count'];
    if ($sf['count'] > $maxStoreCount) $maxStoreCount = $sf['count'];
}
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <meta name="robots" content="noindex,nofollow">
  <title>Platform Control Console · PRIME X CAPITAL</title>
  <link rel="icon" type="image/webp" href="/assets/aistudio/primex-mark_326fd678.webp">
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=JetBrains+Mono:wght@500;600;700&family=Plus+Jakarta+Sans:wght@500;600;700;800&display=swap" rel="stylesheet">
  <style>
    :root{
      --bg:#F5F7FB;
      --card:#FFFFFF;
      --surface:#F8FAFC;
      --border:#E2E8F0;
      --border-strong:#CBD5E1;
      --text:#0F172A;
      --text-sec:#334155;
      --muted:#64748B;
      --accent:#2563EB;
      --accent-hover:#1D4ED8;
      --accent-soft:#EFF6FF;
      --emerald:#059669;
      --emerald-soft:#ECFDF5;
      --red:#DC2626;
      --red-soft:#FEF2F2;
      --amber:#D97706;
      --amber-soft:#FFFBEB;
      --radius:16px;
    }
    *{box-sizing:border-box}
    html,body{
      margin:0;padding:0;max-width:100%;overflow-x:hidden;
      background:var(--bg);color:var(--text);
      font-family:"Plus Jakarta Sans",system-ui,-apple-system,sans-serif;
      line-height:1.48;-webkit-font-smoothing:antialiased;
    }
    .mono,.num-cell{font-family:"JetBrains Mono",ui-monospace,SFMono-Regular,Menlo,monospace;font-variant-numeric:tabular-nums}

    /* Compact Sticky Topbar (<= 15% mobile height) */
    .topbar{
      position:sticky;top:0;z-index:40;
      background:rgba(255,255,255,.94);backdrop-filter:blur(12px);
      border-bottom:1px solid var(--border);
    }
    .topbar-inner{
      max-width:1280px;margin:0 auto;padding:10px 18px;
      display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;
    }
    .brand{display:flex;align-items:center;gap:11px;min-width:0}
    .brand-logo{
      width:36px;height:36px;border-radius:10px;object-fit:contain;
      border:1px solid var(--border);padding:3px;background:#FFF;flex-shrink:0;
    }
    .brand h1{margin:0;font-size:15.5px;font-weight:800;letter-spacing:-.01em;color:var(--text)}
    .brand-meta{font-size:11.5px;font-weight:600;color:var(--muted);white-space:nowrap;overflow:hidden;text-overflow:ellipsis;max-width:460px}
    .top-actions{display:flex;align-items:center;gap:8px;flex-wrap:wrap}

    .btn{
      display:inline-flex;align-items:center;justify-content:center;gap:6px;
      min-height:40px;padding:0 14px;border-radius:10px;
      font-size:13px;font-weight:700;font-family:inherit;text-decoration:none;cursor:pointer;
      border:1px solid var(--border-strong);background:#FFFFFF;color:var(--text);
      transition:background .15s, border-color .15s, transform .12s;
    }
    .btn:hover{background:var(--surface);border-color:#94A3B8}
    .btn:active{transform:translateY(1px)}
    .btn-primary{background:var(--accent);border-color:var(--accent);color:#FFFFFF}
    .btn-primary:hover{background:var(--accent-hover);border-color:var(--accent-hover)}
    .btn-soft{background:var(--accent-soft);border-color:#BFDBFE;color:var(--accent)}
    .btn-soft:hover{background:#DBEAFE}
    .btn-danger{background:var(--red);border-color:var(--red);color:#FFFFFF}
    .btn-danger:hover{background:#B91C1C;border-color:#B91C1C}
    .btn-danger-outline{background:#FFF5F5;border-color:#FECACA;color:#B91C1C}
    .btn-danger-outline:hover{background:#FEE2E2;border-color:#FCA5A5}
    .btn-sm{min-height:36px;padding:0 12px;font-size:12.5px}
    .btn-xs{min-height:34px;padding:0 10px;border-radius:8px;font-size:11.5px;font-weight:700}

    .wrap{max-width:1280px;margin:0 auto;padding:20px 18px 52px}

    /* Section Header & Status Tags */
    .sec-head{
      display:flex;align-items:flex-end;justify-content:space-between;gap:14px;flex-wrap:wrap;
      margin:28px 0 14px;
    }
    .sec-head h2{margin:0 0 3px;font-size:18px;font-weight:800;letter-spacing:-.015em;color:var(--text)}
    .sec-head p{margin:0;font-size:12.5px;color:var(--muted);line-height:1.45}

    .status-dot{display:inline-flex;align-items:center;gap:6px;font-size:11.5px;font-weight:800;letter-spacing:.02em;white-space:nowrap}
    .status-dot i{width:7px;height:7px;border-radius:50%;display:inline-block}
    .st-ok{color:var(--emerald)} .st-ok i{background:var(--emerald)}
    .st-err{color:var(--red)} .st-err i{background:var(--red)}
    .st-warn{color:var(--amber)} .st-warn i{background:var(--amber)}
    .st-blue{color:var(--accent)} .st-blue i{background:var(--accent)}

    .alert{
      padding:13px 16px;border-radius:12px;margin-bottom:18px;
      font-size:13.5px;font-weight:600;border:1px solid transparent;
      display:flex;align-items:center;gap:10px;
    }
    .alert-ok{background:var(--emerald-soft);border-color:#A7F3D0;color:#065F46}
    .alert-err{background:var(--red-soft);border-color:#FECACA;color:#991B1B}

    /* Overview Cards */
    .status-strip{
      display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:14px;margin-bottom:18px;
    }
    .stat-card{
      background:var(--card);border:1px solid var(--border);border-radius:var(--radius);
      padding:16px 18px;display:flex;align-items:flex-start;justify-content:space-between;gap:12px;
      animation:fadeSlideUp .36s cubic-bezier(.16,1,.3,1) both;
    }
    .stat-k{font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.06em;color:var(--muted)}
    .stat-v{font-size:16px;font-weight:800;color:var(--text);margin-top:5px}
    .stat-sub{font-size:12px;color:var(--muted);margin-top:3px;word-break:break-word}

    /* Main Configuration Grid */
    .config-grid{
      display:grid;grid-template-columns:minmax(0,.9fr) minmax(0,1.25fr);gap:18px;align-items:start;
    }
    .card{
      background:var(--card);border:1px solid var(--border);border-radius:18px;padding:20px;
      animation:fadeSlideUp .4s cubic-bezier(.16,1,.3,1) both;
    }
    .card-head{
      display:flex;align-items:flex-start;justify-content:space-between;gap:12px;flex-wrap:wrap;
      padding-bottom:14px;margin-bottom:16px;border-bottom:1px solid var(--border);
    }
    .card h3{margin:0 0 3px;font-size:16px;font-weight:800;letter-spacing:-.01em;color:var(--text)}
    .card-sub{margin:0;font-size:12.5px;color:var(--muted);line-height:1.45}

    /* Toggle Rows */
    .toggle-row{
      display:flex;align-items:center;justify-content:space-between;gap:14px;
      padding:14px 15px;background:var(--surface);border:1px solid var(--border);
      border-radius:12px;margin-bottom:12px;cursor:pointer;transition:border-color .15s;
    }
    .toggle-row:hover{border-color:#94A3B8}
    .toggle-title{font-size:13.5px;font-weight:700;color:var(--text)}
    .toggle-desc{font-size:12px;color:var(--muted);margin-top:3px;line-height:1.45}
    .switch{position:relative;display:inline-flex;width:48px;height:26px;flex-shrink:0}
    .switch input{opacity:0;width:0;height:0;position:absolute}
    .track{position:absolute;inset:0;background:#CBD5E1;border-radius:999px;transition:background .18s}
    .track::after{content:"";position:absolute;top:3px;left:3px;width:20px;height:20px;border-radius:50%;background:#FFF;box-shadow:0 1px 3px rgba(15,23,42,.24);transition:transform .18s}
    .switch input:checked + .track{background:var(--accent)}
    .switch input:checked + .track::after{transform:translateX(22px)}

    /* Form Controls */
    .form-grid{display:grid;grid-template-columns:1fr 1fr;gap:12px}
    .field{margin-bottom:13px}
    .field label{display:flex;align-items:center;justify-content:space-between;gap:8px;font-size:12.5px;font-weight:700;color:var(--text-sec);margin-bottom:5px}
    .field-hint{font-size:11px;font-weight:600;color:var(--muted)}
    .field input,.field select{
      width:100%;min-height:44px;padding:8px 12px;
      border:1px solid var(--border-strong);border-radius:11px;
      font-size:13.5px;font-family:inherit;color:var(--text);background:var(--surface);outline:none;
      transition:border-color .15s, box-shadow .15s, background .15s;
    }
    .field input:focus,.field select:focus{border-color:var(--accent);background:#FFF;box-shadow:0 0 0 3px rgba(37,99,235,.10)}
    .pw-field-wrap{position:relative}
    .pw-field-wrap input{padding-right:86px}
    .pw-toggle-btn{
      position:absolute;right:6px;top:50%;transform:translateY(-50%);
      height:32px;padding:0 10px;border-radius:8px;border:1px solid var(--border);
      background:#FFFFFF;color:var(--text-sec);font-size:11.5px;font-weight:700;
      display:inline-flex;align-items:center;gap:5px;cursor:pointer;font-family:inherit;
    }
    .pw-toggle-btn:hover{background:var(--accent-soft);color:var(--accent);border-color:#BFDBFE}
    .preset-bar{
      display:flex;align-items:center;justify-content:space-between;gap:10px;flex-wrap:wrap;
      padding:10px 13px;border-radius:11px;background:var(--accent-soft);border:1px solid #DBEAFE;margin-bottom:15px;
    }
    .preset-label{font-size:12px;font-weight:700;color:#1E40AF}
    .preset-actions{display:flex;gap:8px;flex-wrap:wrap}
    .preset-btn{
      min-height:32px;padding:0 11px;border-radius:8px;border:1px solid #BFDBFE;
      background:#FFF;color:var(--accent);font-size:11.5px;font-weight:700;cursor:pointer;font-family:inherit;
    }
    .preset-btn:hover{background:var(--accent);color:#FFF}
    .clear-pw-label{display:inline-flex;align-items:center;gap:7px;margin-top:7px;font-size:12px;font-weight:600;color:var(--muted);cursor:pointer}
    .clear-pw-label input{width:auto;min-height:0;accent-color:var(--red)}
    .test-box{margin-top:18px;padding:16px;border-radius:14px;background:var(--surface);border:1px solid var(--border)}
    .inline-row{display:flex;gap:10px;flex-wrap:wrap;align-items:center}
    .inline-row input{
      flex:1 1 220px;min-height:44px;padding:8px 12px;border:1px solid var(--border-strong);
      border-radius:11px;font-size:13.5px;font-family:inherit;background:#FFF;outline:none;
    }

    /* Filter Bar */
    .filter-bar{
      display:flex;align-items:center;gap:8px;flex-wrap:wrap;
      background:#FFFFFF;border:1px solid var(--border);border-radius:12px;padding:7px 9px;
    }
    .filter-bar select,.filter-bar input[type=text]{
      min-height:38px;padding:5px 10px;border-radius:9px;
      border:1px solid var(--border-strong);background:var(--surface);
      font-size:12.5px;font-weight:600;font-family:inherit;color:var(--text);outline:none;
    }
    .filter-bar select:focus,.filter-bar input[type=text]:focus{border-color:var(--accent);background:#FFF}

    /* KPI Row & Visual Telemetry Charts */
    .kpi-grid{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:14px;margin-bottom:16px}
    .kpi-card{
      background:var(--card);border:1px solid var(--border);border-radius:var(--radius);
      padding:16px 18px;animation:fadeSlideUp .38s cubic-bezier(.16,1,.3,1) both;
    }
    .kpi-num{font-size:26px;font-weight:800;letter-spacing:-.025em;color:var(--text);margin:7px 0 4px;line-height:1.1}
    .kpi-meta{font-size:12px;color:var(--muted);line-height:1.4}

    .viz-split{display:grid;grid-template-columns:minmax(0,.8fr) minmax(0,1.2fr);gap:16px;margin-bottom:16px}
    .gauge-wrap{display:flex;align-items:center;gap:18px;flex-wrap:wrap}
    .gauge-ring{position:relative;width:116px;height:116px;flex-shrink:0}
    .gauge-svg{transform:rotate(-90deg)}
    .gauge-progress{transition:stroke-dashoffset .85s cubic-bezier(.16,1,.3,1)}
    .gauge-center{
      position:absolute;inset:0;display:flex;flex-direction:column;align-items:center;justify-content:center;
      text-align:center;
    }
    .gauge-pct{font-size:20px;font-weight:800;color:var(--text);line-height:1}
    .gauge-lbl{font-size:10px;font-weight:700;color:var(--muted);text-transform:uppercase;margin-top:3px}

    .purpose-bars{display:flex;flex-direction:column;gap:10px}
    .pbar-row{display:flex;flex-direction:column;gap:4px}
    .pbar-head{display:flex;align-items:center;justify-content:space-between;gap:8px;font-size:12px;font-weight:700;color:var(--text-sec)}
    .pbar-track{height:8px;border-radius:999px;background:#F1F5F9;overflow:hidden;display:flex}
    .pbar-sent{background:var(--emerald);height:100%;animation:barGrowX .55s cubic-bezier(.16,1,.3,1) both}
    .pbar-fail{background:var(--red);height:100%;animation:barGrowX .55s cubic-bezier(.16,1,.3,1) both}

    /* Tables */
    .analytics-grid{display:grid;grid-template-columns:minmax(0,1.05fr) minmax(0,.95fr);gap:16px;margin-bottom:16px}
    .tbl-wrap{width:100%;overflow-x:auto;-webkit-overflow-scrolling:touch}
    table.data-tbl{width:100%;border-collapse:collapse;font-size:12.5px}
    table.data-tbl th{
      text-align:left;padding:10px 10px;border-bottom:1px solid var(--border);
      font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.05em;color:var(--muted);
      background:var(--surface);white-space:nowrap;
    }
    table.data-tbl td{padding:11px 10px;border-bottom:1px solid #F1F5F9;vertical-align:middle;color:var(--text-sec)}
    table.data-tbl tr:last-child td{border-bottom:0}
    table.data-tbl tr:hover td{background:#FAFBFD}
    .num-cell{font-weight:700;color:var(--text);white-space:nowrap}
    .bar-track{width:62px;height:6px;border-radius:999px;background:#E2E8F0;overflow:hidden;display:inline-block;vertical-align:middle;margin-right:6px}
    .bar-fill{height:100%;border-radius:999px;background:var(--accent)}
    .empty-state{padding:26px 16px;text-align:center;color:var(--muted);font-size:13px;background:var(--surface);border:1px dashed var(--border-strong);border-radius:12px}

    /* Data Control Center */
    .tab-nav{
      display:flex;align-items:center;gap:6px;overflow-x:auto;-webkit-overflow-scrolling:touch;
      margin-bottom:16px;padding:6px;background:#FFFFFF;border:1px solid var(--border);border-radius:14px;
    }
    .tab-btn{
      display:inline-flex;align-items:center;gap:6px;min-height:38px;padding:0 13px;border-radius:10px;
      font-size:12.5px;font-weight:700;color:var(--text-sec);text-decoration:none;white-space:nowrap;flex-shrink:0;
      transition:background .15s, color .15s;
    }
    .tab-btn:hover{background:var(--surface);color:var(--text)}
    .tab-btn.active{background:var(--accent);color:#FFFFFF}
    .tab-count{
      display:inline-flex;align-items:center;justify-content:center;min-width:20px;height:20px;padding:0 6px;
      border-radius:999px;font-size:11px;font-weight:800;background:rgba(15,23,42,.08);color:inherit;
    }
    .tab-btn.active .tab-count{background:rgba(255,255,255,.22);color:#FFF}

    .footprint-card{
      background:var(--card);border:1px solid var(--border);border-radius:18px;padding:18px 20px;margin-bottom:16px;
    }
    .footprint-bars{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:12px;margin-top:12px}
    .fp-item{background:var(--surface);border:1px solid var(--border);border-radius:12px;padding:11px 12px}
    .fp-top{display:flex;align-items:center;justify-content:space-between;font-size:12px;font-weight:700;color:var(--text-sec)}
    .fp-bar-bg{height:6px;border-radius:999px;background:#E2E8F0;overflow:hidden;margin-top:8px}
    .fp-bar-fill{height:100%;border-radius:999px;animation:barGrowX .55s cubic-bezier(.16,1,.3,1) both}

    .danger-hero{
      background:linear-gradient(135deg,#FFF5F5 0%,#FFFFFF 68%);
      border:1px solid #FECACA;border-radius:18px;padding:20px;margin-bottom:16px;
    }
    .danger-hero-row{display:flex;align-items:flex-end;justify-content:space-between;gap:16px;flex-wrap:wrap}
    .danger-confirm-form{display:flex;align-items:center;gap:10px;flex-wrap:wrap}
    .danger-confirm-form input[type=text]{
      min-height:44px;padding:8px 13px;border-radius:11px;border:1px solid #FCA5A5;
      background:#FFFFFF;font-size:13px;font-weight:700;color:#991B1B;width:220px;outline:none;font-family:inherit;
    }
    .danger-confirm-form input[type=text]:focus{border-color:var(--red);box-shadow:0 0 0 3px rgba(220,38,38,.12)}

    .purge-grid{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:14px;margin-bottom:18px}
    .purge-tile{
      background:var(--card);border:1px solid var(--border);border-radius:16px;padding:16px;
      display:flex;flex-direction:column;justify-content:space-between;gap:12px;
    }
    .purge-tile h3{margin:0 0 4px;font-size:14px;font-weight:800;color:var(--text)}
    .purge-tile p{margin:0;font-size:12px;color:var(--muted);line-height:1.45}
    .purge-tile-foot{display:flex;align-items:center;justify-content:space-between;gap:10px;padding-top:10px;border-top:1px solid var(--border)}
    .purge-count{font-size:20px;font-weight:800;color:var(--text)}

    .inspector-box{
      background:var(--card);border:1px solid #BFDBFE;border-radius:18px;padding:20px;margin-bottom:18px;
    }
    .inspector-head{
      display:flex;align-items:flex-start;justify-content:space-between;gap:14px;flex-wrap:wrap;
      padding-bottom:15px;margin-bottom:15px;border-bottom:1px solid var(--border);
    }
    .sub-panel-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:14px;margin-top:14px}
    .sub-panel{background:var(--surface);border:1px solid var(--border);border-radius:14px;padding:14px}
    .sub-panel-head{display:flex;align-items:center;justify-content:space-between;gap:10px;flex-wrap:wrap;margin-bottom:10px}
    .sub-panel-head h4{margin:0;font-size:13.5px;font-weight:800;color:var(--text)}
    .inline-form{display:inline-flex;align-items:center;margin:0}

    .table-search{
      min-height:36px;padding:0 11px;border:1px solid var(--border-strong);border-radius:9px;
      font-size:12.5px;font-family:inherit;background:var(--surface);color:var(--text);outline:none;width:220px;
    }
    .table-search:focus{border-color:var(--accent);background:#FFF}

    /* Sub-page Navigation Bar */
    .console-subnav{
      display:flex;align-items:center;gap:8px;overflow-x:auto;-webkit-overflow-scrolling:touch;
      padding:8px 10px;margin:0 0 18px;background:var(--card);border:1px solid var(--border);border-radius:16px;
    }
    .subnav-pill{
      display:inline-flex;align-items:center;gap:8px;min-height:40px;padding:0 15px;border-radius:11px;
      font-size:13px;font-weight:700;color:var(--text-sec);text-decoration:none;white-space:nowrap;flex-shrink:0;
      border:1px solid transparent;transition:all .15s ease;
    }
    .subnav-pill:hover{background:var(--surface);color:var(--text);border-color:var(--border)}
    .subnav-pill.active{background:var(--accent);color:#FFFFFF;border-color:var(--accent);box-shadow:0 6px 16px rgba(37,99,235,.18)}
    .subnav-badge{
      display:inline-flex;align-items:center;justify-content:center;padding:2px 7px;border-radius:999px;
      font-size:10.5px;font-weight:800;background:rgba(15,23,42,.08);color:inherit;
    }
    .subnav-pill.active .subnav-badge{background:rgba(255,255,255,.22);color:#FFFFFF}

    /* Module Launcher Grid on Default SMTP View */
    .module-dir-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:16px;margin-top:20px}
    .module-tile{
      background:var(--card);border:1px solid var(--border);border-radius:18px;padding:20px;
      display:flex;flex-direction:column;justify-content:space-between;gap:14px;
      transition:border-color .16s ease, box-shadow .16s ease, transform .16s ease;
      animation:fadeSlideUp .38s cubic-bezier(.16,1,.3,1) both;
    }
    .module-tile:hover{border-color:#93C5FD;box-shadow:0 12px 28px rgba(15,23,42,.06);transform:translateY(-1px)}
    .module-tile-top{display:flex;align-items:flex-start;justify-content:space-between;gap:12px}
    .module-icon{
      width:42px;height:42px;border-radius:12px;display:inline-flex;align-items:center;justify-content:center;
      background:var(--accent-soft);color:var(--accent);font-size:18px;font-weight:800;flex-shrink:0;
    }
    .module-tile h3{margin:0 0 4px;font-size:15.5px;font-weight:800;color:var(--text)}
    .module-tile p{margin:0;font-size:12.5px;color:var(--muted);line-height:1.5}
    .module-tile-foot{display:flex;align-items:center;justify-content:space-between;gap:10px;padding-top:12px;border-top:1px solid var(--border);flex-wrap:wrap}

    /* Mobile Packages (APK / IPA) & App Upgrade Broadcast */
    .pkg-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:18px;margin-bottom:18px}
    .pkg-card{background:var(--card);border:1px solid var(--border);border-radius:18px;padding:20px;animation:fadeSlideUp .38s cubic-bezier(.16,1,.3,1) both}
    .pkg-meta-grid{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:10px;margin:14px 0}
    .pkg-meta-box{background:var(--surface);border:1px solid var(--border);border-radius:11px;padding:10px 11px}
    .pkg-meta-k{font-size:10.5px;font-weight:700;text-transform:uppercase;letter-spacing:.05em;color:var(--muted)}
    .pkg-meta-v{font-size:13px;font-weight:800;color:var(--text);margin-top:3px;word-break:break-all}
    .file-drop-input{
      width:100%;padding:12px;border:1.5px dashed var(--border-strong);border-radius:12px;
      background:var(--surface);font-size:13px;font-family:inherit;color:var(--text-sec);cursor:pointer;
    }
    .file-drop-input:hover{border-color:var(--accent);background:#FFFFFF}
    .upgrade-hero{
      background:linear-gradient(135deg,#EFF6FF 0%,#FFFFFF 68%);
      border:1px solid #BFDBFE;border-radius:18px;padding:22px;margin-bottom:18px;
    }
    .upgrade-active-box{
      background:linear-gradient(135deg,#ECFDF5 0%,#FFFFFF 68%);
      border:1px solid #A7F3D0;border-radius:14px;padding:15px 17px;margin-bottom:16px;
      display:flex;align-items:center;justify-content:space-between;gap:14px;flex-wrap:wrap;
    }

    /* Purpose Sender Grid & Report Charts */
    .single-default-banner{
      background:var(--surface);border:1.5px solid var(--border-strong);border-radius:14px;
      padding:15px 16px;margin-bottom:16px;transition:border-color .18s, background .18s, box-shadow .18s;
    }
    .single-default-banner.is-active{
      background:linear-gradient(135deg,#ECFDF5 0%,#FFFFFF 72%);
      border-color:#6EE7B7;box-shadow:0 8px 20px rgba(5,150,105,.08);
    }
    .single-default-head{
      display:flex;align-items:center;justify-content:space-between;gap:14px;flex-wrap:wrap;
    }
    .single-default-row{
      display:flex;align-items:center;gap:10px;flex-wrap:wrap;margin-top:12px;padding-top:12px;border-top:1px solid rgba(15,23,42,.08);
    }
    .single-default-row input{
      flex:1 1 240px;min-height:42px;padding:8px 12px;border:1px solid var(--border-strong);border-radius:10px;
      font-size:13.5px;font-family:"JetBrains Mono",monospace;color:var(--text);background:#FFF;outline:none;
    }
    .single-default-row input:focus{border-color:var(--emerald);box-shadow:0 0 0 3px rgba(5,150,105,.12)}
    .sender-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:12px;margin-bottom:16px}
    .sender-item{background:var(--surface);border:1px solid var(--border);border-radius:12px;padding:12px 14px;transition:border-color .15s, opacity .18s, background .18s}
    .sender-item:hover{border-color:#93C5FD}
    .sender-item.is-disabled{opacity:.56;background:#F1F5F9;border-color:#E2E8F0}
    .sender-item.is-disabled:hover{border-color:#E2E8F0}
    .sender-item label{display:flex;align-items:center;justify-content:space-between;gap:8px;font-size:12.5px;font-weight:800;color:var(--text);margin-bottom:4px}
    .sender-desc{font-size:11.5px;color:var(--muted);margin:0 0 8px;line-height:1.4}
    .sender-item input{width:100%;min-height:40px;padding:7px 11px;border:1px solid var(--border-strong);border-radius:9px;font-size:13px;font-family:"JetBrains Mono",monospace;color:var(--text);background:#FFF;outline:none}
    .sender-item input:focus{border-color:var(--accent);box-shadow:0 0 0 3px rgba(37,99,235,.10)}
    .sender-item input:disabled{background:#E2E8F0;color:#64748B;cursor:not-allowed;border-color:#CBD5E1}

    .period-tabs{display:inline-flex;align-items:center;gap:4px;padding:4px;background:var(--surface);border:1px solid var(--border);border-radius:11px}
    .period-tab{min-height:34px;padding:0 13px;border:0;border-radius:8px;background:transparent;color:var(--text-sec);font-size:12.5px;font-weight:700;font-family:inherit;cursor:pointer;transition:all .15s}
    .period-tab:hover{color:var(--text);background:rgba(255,255,255,.65)}
    .period-tab.active{background:var(--accent);color:#FFFFFF;box-shadow:0 3px 10px rgba(37,99,235,.22)}
    .period-panel{display:none}
    .period-panel.active{display:block;animation:fadeSlideUp .28s cubic-bezier(.16,1,.3,1) both}
    .chart-wrap{width:100%;overflow-x:auto;-webkit-overflow-scrolling:touch;margin-bottom:14px}
    .svg-col{transform-box:fill-box;transform-origin:bottom center;animation:barGrowY .55s cubic-bezier(.16,1,.3,1) both;transition:opacity .15s}
    .svg-col:hover{opacity:.82}
    .chart-hover-bar{display:flex;align-items:center;justify-content:space-between;gap:10px;flex-wrap:wrap;padding:9px 12px;border-radius:10px;background:var(--surface);border:1px solid var(--border);margin-bottom:12px;font-size:12px;color:var(--text-sec)}

    @keyframes fadeSlideUp{
      from{opacity:0;transform:translateY(8px)}
      to{opacity:1;transform:translateY(0)}
    }
    @keyframes barGrowX{
      from{width:0}
    }
    @keyframes barGrowY{
      from{transform:scaleY(0)}
      to{transform:scaleY(1)}
    }
    @media (prefers-reduced-motion:reduce){
      .stat-card,.card,.kpi-card,.pbar-sent,.pbar-fail,.fp-bar-fill,.module-tile,.pkg-card,.svg-col,.period-panel{animation:none!important;transition:none!important}
      .gauge-progress{transition:none!important}
    }

    @media (max-width:1024px){
      .config-grid,.analytics-grid,.viz-split,.sub-panel-grid,.pkg-grid,.module-dir-grid,.sender-grid{grid-template-columns:1fr}
      .kpi-grid,.purge-grid,.footprint-bars{grid-template-columns:repeat(2,minmax(0,1fr))}
    }
    @media (max-width:760px){
      .topbar-inner{padding:10px 14px}
      .top-actions{width:100%;overflow-x:auto;flex-wrap:nowrap;-webkit-overflow-scrolling:touch;padding-bottom:2px}
      .top-actions .btn{flex-shrink:0;min-height:40px}
      .wrap{padding:14px 12px 40px}
      .status-strip,.form-grid,.pkg-meta-grid{grid-template-columns:1fr}
      .kpi-grid,.purge-grid,.footprint-bars{grid-template-columns:1fr 1fr;gap:10px}
      .card,.danger-hero,.footprint-card,.inspector-box,.pkg-card,.module-tile,.upgrade-hero{padding:15px}
      .filter-bar{width:100%}
      .filter-bar select,.filter-bar input[type=text],.filter-bar button,.filter-bar a{width:100%}
      .danger-confirm-form{width:100%}
      .danger-confirm-form input[type=text],.danger-confirm-form button{width:100%}
      .table-search{width:100%}

      /* Responsive Card Table Mode on Mobile */
      table.data-tbl thead{display:none}
      table.data-tbl,table.data-tbl tbody,table.data-tbl tr,table.data-tbl td{display:block;width:100%}
      table.data-tbl tr{
        padding:12px 10px;border-bottom:1px solid var(--border);
      }
      table.data-tbl td{
        padding:4px 0;border:none;white-space:normal!important;
        display:flex;align-items:flex-start;justify-content:space-between;gap:10px;text-align:right;
      }
      table.data-tbl td::before{
        content:attr(data-label);
        font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.04em;color:var(--muted);
        text-align:left;flex-shrink:0;
      }
      table.data-tbl td:last-child{justify-content:flex-end;padding-top:8px}
    }
    @media (max-width:480px){
      .kpi-grid,.purge-grid,.footprint-bars{grid-template-columns:1fr}
    }
  </style>
</head>
<body>
  <header class="topbar">
    <div class="topbar-inner">
      <div class="brand">
        <img class="brand-logo" src="/assets/aistudio/primex-mark_326fd678.webp" alt="PRIME X CAPITAL">
        <div style="min-width:0;">
          <h1>Platform Control Console</h1>
          <div class="brand-meta"><?= primex_console_h($currentUser['email'] ?? 'Administrator') ?> &middot; Hidden Operations (/console)</div>
        </div>
      </div>
      <div class="top-actions">
        <a class="btn" href="/logs">Logs</a>
        <a class="btn btn-primary" href="/?view=admin">Admin Panel</a>
        <a class="btn" href="/">Website</a>
      </div>
    </div>
  </header>

  <main class="wrap">
    <nav class="console-subnav" aria-label="Console Module Pages">
      <a class="subnav-pill <?= $consolePage === 'smtp' ? 'active' : '' ?>" href="/console?page=smtp">
        <span>SMTP Configuration</span>
        <span class="subnav-badge"><?= $hasSmtpPass ? 'Ready' : 'Setup' ?></span>
      </a>
      <a class="subnav-pill <?= $consolePage === 'analytics' ? 'active' : '' ?>" href="/console?page=analytics">
        <span>SMTP Analytics</span>
        <span class="subnav-badge mono"><?= number_format($sentTotal) ?></span>
      </a>
      <a class="subnav-pill <?= $consolePage === 'apps' ? 'active' : '' ?>" href="/console?page=apps">
        <span>Mobile Apps (APK / IPA)</span>
        <span class="subnav-badge"><?= $upgradeNoticeActive ? 'Alert Live' : 'Packages' ?></span>
      </a>
      <a class="subnav-pill <?= $consolePage === 'features' ? 'active' : '' ?>" href="/console?page=features">
        <span>Feature Controls</span>
        <span class="subnav-badge"><?= $langOn ? 'Lang ON' : 'Lang OFF' ?></span>
      </a>
      <a class="subnav-pill <?= $consolePage === 'data' ? 'active' : '' ?>" href="/console?page=data">
        <span>Data Control Center</span>
        <?php if ($needDataBrowser): ?>
          <span class="subnav-badge mono"><?= number_format($totalStoreRecords) ?></span>
        <?php endif; ?>
      </a>
    </nav>

    <?php if ($flashOk !== ''): ?>
      <div class="alert alert-ok" role="status"><span>&#10003;</span><span><?= primex_console_h($flashOk) ?></span></div>
    <?php endif; ?>
    <?php if ($flashErr !== ''): ?>
      <div class="alert alert-err" role="alert"><span>&#9888;</span><span><?= primex_console_h($flashErr) ?></span></div>
    <?php endif; ?>

    <!-- Overview Strip -->
    <section class="status-strip" aria-label="Console status summary">
      <div class="stat-card">
        <div>
          <div class="stat-k">SMTP Relay</div>
          <div class="stat-v"><?= primex_console_h($cfg['SMTP_HOST'] ?: 'Not configured') ?></div>
          <div class="stat-sub">Port <?= primex_console_h($cfg['SMTP_PORT'] ?: '465') ?> &middot; <?= strtoupper(primex_console_h($cfg['SMTP_ENCRYPTION'] ?: 'ssl')) ?></div>
        </div>
        <span class="status-dot <?= $hasSmtpPass ? 'st-ok' : 'st-err' ?>"><i></i><?= $hasSmtpPass ? 'Ready' : 'No Key' ?></span>
      </div>

      <div class="stat-card">
        <div>
          <div class="stat-k">Mobile App Packages</div>
          <div class="stat-v">APK <?= primex_console_h($mobileBuilds['android']['version']) ?> &middot; IPA <?= primex_console_h($mobileBuilds['ios']['version']) ?></div>
          <div class="stat-sub">Website Upgrade Alert: <?= $upgradeNoticeActive ? 'ACTIVE' : 'Standby (Silent)' ?></div>
        </div>
        <span class="status-dot <?= $upgradeNoticeActive ? 'st-ok' : 'st-blue' ?>"><i></i><?= $upgradeNoticeActive ? 'Notifying' : 'Synced' ?></span>
      </div>

      <div class="stat-card">
        <div>
          <div class="stat-k">Platform Modules</div>
          <div class="stat-v">Language: <?= $langOn ? 'ON' : 'OFF' ?></div>
          <div class="stat-sub">Maintenance Mode: <?= $maintOn ? 'ACTIVE' : 'Normal Live' ?></div>
        </div>
        <span class="status-dot <?= $maintOn ? 'st-warn' : 'st-ok' ?>"><i></i><?= $maintOn ? 'Maint' : 'Live' ?></span>
      </div>
    </section>

    <?php if ($consolePage === 'smtp'): ?>
      <!-- Default View: Hostinger SMTP Configuration Right at the Top -->
      <section class="card" aria-label="Hostinger SMTP Configuration">
        <div class="card-head">
          <div>
            <h3>Hostinger SMTP Configuration</h3>
            <p class="card-sub">Configure outbound transactional email credentials for registration OTPs, withdrawal PINs, and live trading signal alerts.</p>
          </div>
          <span class="status-dot <?= $hasSmtpPass ? 'st-ok' : 'st-err' ?>"><i></i><?= $hasSmtpPass ? 'Active' : 'Missing Password' ?></span>
        </div>

        <div class="preset-bar">
          <span class="preset-label">Hostinger Quick Presets</span>
          <div class="preset-actions">
            <button type="button" class="preset-btn" onclick="applySmtpPreset('ssl', 465)">SSL &middot; Port 465</button>
            <button type="button" class="preset-btn" onclick="applySmtpPreset('tls', 587)">STARTTLS &middot; Port 587</button>
          </div>
        </div>

        <form method="post" action="/console?page=smtp" autocomplete="off">
          <input type="hidden" name="console_page" value="smtp">
          <input type="hidden" name="action" value="save_smtp">
          <input type="hidden" name="csrf_token" value="<?= primex_console_h($csrfCookie) ?>">

          <div class="form-grid">
            <div class="field">
              <label for="smtp-host">SMTP Host</label>
              <input id="smtp-host" name="smtp_host" type="text" value="<?= primex_console_h($cfg['SMTP_HOST']) ?>" placeholder="smtp.hostinger.com">
            </div>
            <div class="field">
              <label for="smtp-port">SMTP Port</label>
              <input id="smtp-port" name="smtp_port" type="number" min="1" max="65535" value="<?= primex_console_h($cfg['SMTP_PORT'] ?: '465') ?>" placeholder="465">
            </div>
          </div>

          <div class="form-grid">
            <div class="field">
              <label for="smtp-enc">Encryption</label>
              <select id="smtp-enc" name="smtp_encryption" onchange="syncPortWithEncryption(this.value)">
                <option value="ssl" <?= $cfg['SMTP_ENCRYPTION'] === 'ssl' ? 'selected' : '' ?>>SSL / TLS (Port 465 · Recommended)</option>
                <option value="tls" <?= $cfg['SMTP_ENCRYPTION'] === 'tls' ? 'selected' : '' ?>>STARTTLS (Port 587 · Fallback)</option>
                <option value="none" <?= $cfg['SMTP_ENCRYPTION'] === 'none' ? 'selected' : '' ?>>None (Unencrypted)</option>
              </select>
            </div>
            <div class="field">
              <label for="smtp-user">SMTP Username</label>
              <input id="smtp-user" name="smtp_user" type="text" value="<?= primex_console_h($cfg['SMTP_USER']) ?>" placeholder="no-reply@prime-x-capital.com" autocomplete="off">
            </div>
          </div>

          <div class="field">
            <label for="smtp-pass">
              <span>SMTP Password</span>
              <span class="field-hint"><?= $hasSmtpPass ? 'Saved &amp; preserved on save' : 'Not set yet' ?></span>
            </label>
            <div class="pw-field-wrap">
              <input id="smtp-pass" name="smtp_pass" type="password" value="<?= primex_console_h($cfg['SMTP_PASS']) ?>" placeholder="Enter Hostinger mailbox password" autocomplete="off" spellcheck="false">
              <button type="button" id="btn-toggle-smtp-pass" class="pw-toggle-btn" onclick="toggleSmtpPassword()" aria-label="Show SMTP password" aria-pressed="false">
                <svg id="icon-eye-open" width="15" height="15" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>
                <svg id="icon-eye-closed" width="15" height="15" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" style="display:none;"><path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19m-6.72-1.07a3 3 0 1 1-4.24-4.24"/><line x1="1" y1="1" x2="23" y2="23"/></svg>
                <span id="txt-toggle-smtp-pass">Show</span>
              </button>
            </div>
            <?php if ($hasSmtpPass): ?>
              <label class="clear-pw-label">
                <input type="checkbox" name="clear_smtp_pass" value="1">
                <span>Clear stored SMTP password on next save</span>
              </label>
            <?php endif; ?>
          </div>

          <div class="form-grid">
            <div class="field">
              <label for="smtp-from">From Email Address</label>
              <input id="smtp-from" name="smtp_from" type="email" value="<?= primex_console_h($cfg['SMTP_FROM']) ?>" placeholder="no-reply@prime-x-capital.com">
            </div>
            <div class="field">
              <label for="smtp-from-name">From Display Name</label>
              <input id="smtp-from-name" name="smtp_from_name" type="text" value="<?= primex_console_h($cfg['SMTP_FROM_NAME']) ?>" placeholder="Prime X Capital">
            </div>
          </div>

          <button type="submit" class="btn btn-primary" style="width:100%;">Save SMTP Configuration</button>
        </form>

        <div class="test-box">
          <form method="post" action="/console?page=smtp">
            <input type="hidden" name="console_page" value="smtp">
            <input type="hidden" name="action" value="send_test_email">
            <input type="hidden" name="csrf_token" value="<?= primex_console_h($csrfCookie) ?>">
            <label for="test-to" style="display:block;font-size:12.5px;font-weight:700;color:var(--text);margin-bottom:4px;">Send Delivery Test Email</label>
            <p style="margin:0 0 10px;font-size:12px;color:var(--muted);">Verifies live Hostinger SMTP authentication, alias routing, and branded template rendering.</p>
            <div class="inline-row">
              <input id="test-to" name="test_to" type="email" required value="<?= primex_console_h($currentUser['email'] ?? '') ?>" placeholder="recipient@domain.com">
              <select name="test_purpose" aria-label="Sender Purpose Alias" style="min-height:44px;padding:8px 12px;border:1px solid var(--border-strong);border-radius:11px;font-size:13px;font-family:inherit;background:#FFF;color:var(--text);">
                <?php $sdNote = $singleDefaultEnabled ? ('Single Default: ' . ($singleDefaultEmail ?: $cfg['SMTP_FROM'])) : ''; ?>
                <option value="smtp_test">No-Reply Test (<?= primex_console_h($sdNote ?: ($purposeSendersMap['noreply'] ?? 'noreply@prime-x-capital.com')) ?>)</option>
                <option value="signup_otp">Verification (<?= primex_console_h($sdNote ?: ($purposeSendersMap['verification'] ?? 'verification@prime-x-capital.com')) ?>)</option>
                <option value="login_otp">Security / Login (<?= primex_console_h($sdNote ?: ($purposeSendersMap['security'] ?? 'security@prime-x-capital.com')) ?>)</option>
                <option value="forgot_password">Password Reset (<?= primex_console_h($sdNote ?: ($purposeSendersMap['password'] ?? 'password@prime-x-capital.com')) ?>)</option>
                <option value="forgot_pin">Withdrawal / PIN (<?= primex_console_h($sdNote ?: ($purposeSendersMap['withdrawal'] ?? 'withdrawal@prime-x-capital.com')) ?>)</option>
                <option value="deposit_status">Notifications (<?= primex_console_h($sdNote ?: ($purposeSendersMap['notifications'] ?? 'notifications@prime-x-capital.com')) ?>)</option>
                <option value="support_reply">Support (<?= primex_console_h($sdNote ?: ($purposeSendersMap['support'] ?? 'support@prime-x-capital.com')) ?>)</option>
                <option value="admin_notification">Admin Alerts (<?= primex_console_h($sdNote ?: ($purposeSendersMap['admin'] ?? 'admin@prime-x-capital.com')) ?>)</option>
              </select>
              <button type="submit" class="btn btn-soft">Send Test Email</button>
            </div>
          </form>
        </div>
      </section>

      <!-- Purpose-Based Sender Addresses (Hostinger Aliases) & Single Default Override -->
      <section class="card" style="margin-top:18px;" aria-label="Purpose-Based Sender Addresses">
        <div class="card-head">
          <div>
            <h3>Sender Routing &amp; Single Default Email</h3>
            <p class="card-sub">Use one single default email for every service, or configure dedicated Hostinger alias addresses per category below.</p>
          </div>
          <span id="sender-mode-badge" class="status-dot <?= $singleDefaultEnabled ? 'st-ok' : 'st-blue' ?>"><i></i><?= $singleDefaultEnabled ? 'Single Default Active' : '8 Email Categories' ?></span>
        </div>

        <form method="post" action="/console?page=smtp" autocomplete="off">
          <input type="hidden" name="console_page" value="smtp">
          <input type="hidden" name="action" value="save_purpose_senders">
          <input type="hidden" name="csrf_token" value="<?= primex_console_h($csrfCookie) ?>">

          <div id="single-default-banner" class="single-default-banner <?= $singleDefaultEnabled ? 'is-active' : '' ?>">
            <div class="single-default-head">
              <div style="min-width:0;flex:1 1 260px;">
                <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
                  <strong style="font-size:13.5px;color:var(--text);">Use Single Default Email for All Services</strong>
                  <span id="single-default-state-pill" class="mono" style="font-size:10.5px;font-weight:800;padding:2px 8px;border-radius:999px;<?= $singleDefaultEnabled ? 'background:#D1FAE5;color:#065F46;' : 'background:#E2E8F0;color:#475569;' ?>">
                    <?= $singleDefaultEnabled ? 'ACTIVE · OTHERS DISABLED' : 'OFF' ?>
                  </span>
                </div>
                <p style="margin:4px 0 0;font-size:12px;color:var(--muted);line-height:1.45;">
                  When enabled, all 8 service-specific emails below are disabled and only this single default email is used for verification, login, password reset, withdrawal PIN, notifications, support, and admin emails.
                </p>
              </div>
              <label class="switch" aria-label="Toggle Single Default Email for All Services">
                <input id="toggle-single-default" type="checkbox" name="single_default_enabled" value="1" <?= $singleDefaultEnabled ? 'checked' : '' ?> onchange="syncSingleDefaultMode(this.checked)">
                <span class="track"></span>
              </label>
            </div>

            <div class="single-default-row">
              <label for="single-default-email" style="font-size:12px;font-weight:800;color:var(--text-sec);white-space:nowrap;">Default Sender Email:</label>
              <input id="single-default-email" name="single_default_email" type="email" <?= $singleDefaultEnabled ? 'required' : '' ?> value="<?= primex_console_h($singleDefaultInputVal) ?>" placeholder="no-reply@prime-x-capital.com">
              <button type="submit" class="btn btn-primary btn-sm">Apply Default Mode</button>
            </div>
          </div>

          <div class="sender-grid" id="purpose-sender-grid">
            <?php foreach ($purposeSenderDefs as $sBucket => $sDef):
              $curSender = $purposeSendersMap[$sBucket] ?? $sDef['default'];
            ?>
              <div class="sender-item <?= $singleDefaultEnabled ? 'is-disabled' : '' ?>">
                <label for="sender-<?= primex_console_h($sBucket) ?>">
                  <span><?= primex_console_h($sDef['label']) ?></span>
                  <span class="mono sender-bucket-tag" data-bucket="<?= primex_console_h(strtoupper($sBucket)) ?>" style="font-size:10.5px;color:<?= $singleDefaultEnabled ? 'var(--muted)' : 'var(--accent)' ?>;">
                    <?= $singleDefaultEnabled ? 'DISABLED' : primex_console_h(strtoupper($sBucket)) ?>
                  </span>
                </label>
                <p class="sender-desc"><?= primex_console_h($sDef['description']) ?></p>
                <input class="sender-purpose-input" id="sender-<?= primex_console_h($sBucket) ?>" name="sender_<?= primex_console_h($sBucket) ?>" type="email" required <?= $singleDefaultEnabled ? 'disabled' : '' ?> value="<?= primex_console_h($curSender) ?>" placeholder="<?= primex_console_h($sDef['default']) ?>">
              </div>
            <?php endforeach; ?>
          </div>

          <div style="display:flex;gap:10px;flex-wrap:wrap;align-items:center;">
            <button type="submit" class="btn btn-primary" style="flex:1 1 240px;">Save Sender Configuration</button>
            <button type="submit" name="reset_defaults" value="1" class="btn" onclick="return confirm('Disable Single Default mode and reset all 8 purpose-based sender addresses back to Prime X Capital defaults?');">Reset to Defaults</button>
          </div>
        </form>
      </section>

      <!-- Module Directory: Click Button to Open Dedicated Page -->
      <div class="sec-head" style="margin-top:26px;">
        <div>
          <h2>Console Module Pages</h2>
          <p>Open any dedicated tool page below for SMTP analytics, Hostinger APK/IPA uploads, feature flags, or database reset controls.</p>
        </div>
      </div>

      <section class="module-dir-grid" aria-label="Console Dedicated Pages">
        <article class="module-tile">
          <div class="module-tile-top">
            <div>
              <h3>SMTP Email Analytics &amp; Telemetry</h3>
              <p>Inspect delivery rate gauge, purpose breakdown, unique recipients reached, live signal email counts, and SMTP failures.</p>
            </div>
            <div class="module-icon">&#9993;</div>
          </div>
          <div class="module-tile-foot">
            <span class="mono" style="font-size:12px;font-weight:700;color:var(--text-sec);"><?= number_format($sentTotal) ?> Sent &middot; <?= number_format($failedTotal) ?> Failed</span>
            <a class="btn btn-primary btn-sm" href="/console?page=analytics">Open SMTP Analytics &rarr;</a>
          </div>
        </article>

        <article class="module-tile">
          <div class="module-tile-top">
            <div>
              <h3>Mobile Apps (APK / IPA) &amp; Upgrade Alerts</h3>
              <p>Upload Android APK and iPhone IPA binaries directly to Hostinger /downloads/ and send controlled website upgrade prompts.</p>
            </div>
            <div class="module-icon">&#128241;</div>
          </div>
          <div class="module-tile-foot">
            <span class="mono" style="font-size:12px;font-weight:700;color:var(--text-sec);">Android <?= primex_console_h($mobileBuilds['android']['version']) ?> &middot; iOS <?= primex_console_h($mobileBuilds['ios']['version']) ?></span>
            <a class="btn btn-primary btn-sm" href="/console?page=apps">Open Mobile Apps Page &rarr;</a>
          </div>
        </article>

        <article class="module-tile">
          <div class="module-tile-top">
            <div>
              <h3>Admin Panel &amp; User Data Control Center</h3>
              <p>Inspect individual user accounts, clear single deposits/withdrawals/KYC records, or reset operational admin tables.</p>
            </div>
            <div class="module-icon">&#128451;</div>
          </div>
          <div class="module-tile-foot">
            <span class="mono" style="font-size:12px;font-weight:700;color:var(--text-sec);"><?= number_format($totalStoreRecords) ?> Total Rows &middot; <?= number_format((int)($dbCounts['total_users'] ?? 0)) ?> Users</span>
            <a class="btn btn-primary btn-sm" href="/console?page=data">Open Data Control &rarr;</a>
          </div>
        </article>

        <article class="module-tile">
          <div class="module-tile-top">
            <div>
              <h3>Website Feature Controls</h3>
              <p>Enable or disable global UI modules including Website Language Switcher and Platform Maintenance Mode.</p>
            </div>
            <div class="module-icon">&#9881;</div>
          </div>
          <div class="module-tile-foot">
            <span class="mono" style="font-size:12px;font-weight:700;color:var(--text-sec);">Lang: <?= $langOn ? 'ON' : 'OFF' ?> &middot; Maint: <?= $maintOn ? 'ACTIVE' : 'LIVE' ?></span>
            <a class="btn btn-primary btn-sm" href="/console?page=features">Open Feature Controls &rarr;</a>
          </div>
        </article>
      </section>
    <?php endif; ?>

    <?php if ($consolePage === 'features'): ?>
      <!-- Dedicated Page: Website Feature Controls -->
      <div class="sec-head" style="margin-top:8px;">
        <div>
          <h2>Website Feature Controls</h2>
          <p>Toggle global UI modules across both User Dashboard and Admin Panel.</p>
        </div>
        <a class="btn btn-sm" href="/console?page=smtp">&larr; Back to SMTP Home</a>
      </div>

      <section class="card">
        <div class="card-head">
          <div>
            <h3>Global Feature Flags</h3>
            <p class="card-sub">Changes take effect immediately via /api/system/config.php.</p>
          </div>
          <span class="status-dot <?= $langOn ? 'st-ok' : 'st-err' ?>"><i></i>Lang <?= $langOn ? 'ON' : 'OFF' ?></span>
        </div>

        <form method="post" action="/console?page=features">
          <input type="hidden" name="console_page" value="features">
          <input type="hidden" name="action" value="save_features">
          <input type="hidden" name="csrf_token" value="<?= primex_console_h($csrfCookie) ?>">

          <label class="toggle-row" for="toggle-lang">
            <div>
              <div class="toggle-title">Website Language Switcher</div>
              <div class="toggle-desc">When turned OFF, all language selectors and translation buttons are hidden across User Dashboard, Landing, Auth, and Admin Panel.</div>
            </div>
            <span class="switch">
              <input id="toggle-lang" type="checkbox" name="feature_language_enabled" value="1" <?= $langOn ? 'checked' : '' ?>>
              <span class="track"></span>
            </span>
          </label>

          <label class="toggle-row" for="toggle-maint">
            <div>
              <div class="toggle-title">Maintenance Mode</div>
              <div class="toggle-desc">Broadcasts platform maintenance status flag via system configuration API.</div>
            </div>
            <span class="switch">
              <input id="toggle-maint" type="checkbox" name="maintenance_mode" value="1" <?= $maintOn ? 'checked' : '' ?>>
              <span class="track"></span>
            </span>
          </label>

          <button type="submit" class="btn btn-primary" style="width:100%;margin-top:6px;">Save Feature Controls</button>
        </form>
      </section>
    <?php endif; ?>

    <?php if ($consolePage === 'apps'): ?>
      <!-- Dedicated Page: Mobile Apps (APK / IPA) & Controlled Upgrade Notifications -->
      <div class="sec-head" style="margin-top:8px;">
        <div>
          <h2>Mobile App Packages (APK / IPA) &amp; Upgrade Broadcast</h2>
          <p>Upload Android (.apk) and iPhone (.ipa) builds directly into Hostinger <span class="mono">/public_html/downloads/</span>. Website users only see an upgrade prompt when you manually send a notification below.</p>
        </div>
        <a class="btn btn-sm" href="/console?page=smtp">&larr; Back to SMTP Home</a>
      </div>

      <div class="alert" style="background:#EFF6FF;border-color:#BFDBFE;color:#1E3A8A;">
        <span>&#8505;</span>
        <span>
          <strong>Silent File Replacement:</strong> Uploading a new APK or IPA immediately updates the download link on the website without interrupting users.
          Server PHP limits: <span class="mono">upload_max_filesize = <?= primex_console_h(ini_get('upload_max_filesize') ?: 'unknown') ?></span>,
          <span class="mono">post_max_size = <?= primex_console_h(ini_get('post_max_size') ?: 'unknown') ?></span>
          (<?= $mobileBuilds['downloads_dir_writable'] ? 'Hostinger /downloads/ writable' : 'Check /downloads/ write permissions' ?>).
        </span>
      </div>

      <div class="pkg-grid">
        <!-- Android APK Upload Card -->
        <section class="pkg-card">
          <div class="card-head">
            <div>
              <h3>Android Application (.apk)</h3>
              <p class="card-sub">Target path: <span class="mono">/downloads/PRIME-X-CAPITAL-Android.apk</span></p>
            </div>
            <span class="status-dot <?= $mobileBuilds['android']['exists'] ? 'st-ok' : 'st-warn' ?>"><i></i><?= $mobileBuilds['android']['exists'] ? 'Hosted Ready' : 'Missing' ?></span>
          </div>

          <div class="pkg-meta-grid">
            <div class="pkg-meta-box">
              <div class="pkg-meta-k">Version</div>
              <div class="pkg-meta-v mono"><?= primex_console_h($mobileBuilds['android']['version']) ?></div>
            </div>
            <div class="pkg-meta-box">
              <div class="pkg-meta-k">File Size</div>
              <div class="pkg-meta-v mono"><?= primex_console_h($mobileBuilds['android']['size_label']) ?></div>
            </div>
            <div class="pkg-meta-box">
              <div class="pkg-meta-k">Updated (UTC)</div>
              <div class="pkg-meta-v mono" style="font-size:11.5px;"><?= primex_console_h(substr((string)($mobileBuilds['android']['updated_at'] ?: '—'), 0, 16)) ?></div>
            </div>
          </div>

          <form method="post" action="/console?page=apps" enctype="multipart/form-data">
            <input type="hidden" name="console_page" value="apps">
            <input type="hidden" name="action" value="upload_mobile_package">
            <input type="hidden" name="platform" value="android">
            <input type="hidden" name="csrf_token" value="<?= primex_console_h($csrfCookie) ?>">

            <div class="field">
              <label for="apk-version">Android Build Version</label>
              <input id="apk-version" name="version_label" type="text" value="<?= primex_console_h($mobileBuilds['android']['version']) ?>" placeholder="v3.5.0">
            </div>

            <div class="field">
              <label for="apk-file">Select Signed Android .apk File</label>
              <input id="apk-file" class="file-drop-input" name="package_file" type="file" accept=".apk,application/vnd.android.package-archive" required>
            </div>

            <div style="display:flex;gap:10px;flex-wrap:wrap;align-items:center;">
              <button type="submit" class="btn btn-primary" style="flex:1 1 200px;">Upload Android APK to Hostinger</button>
              <a class="btn btn-soft" href="/api/app/download.php?platform=android" target="_blank" rel="noopener">Test Download</a>
            </div>
          </form>
        </section>

        <!-- iOS IPA Upload Card -->
        <section class="pkg-card">
          <div class="card-head">
            <div>
              <h3>iPhone / iOS Application (.ipa)</h3>
              <p class="card-sub">Target path: <span class="mono">/downloads/PRIME-X-CAPITAL-iOS.ipa</span></p>
            </div>
            <span class="status-dot <?= $mobileBuilds['ios']['exists'] ? 'st-ok' : 'st-warn' ?>"><i></i><?= $mobileBuilds['ios']['exists'] ? 'Hosted Ready' : 'Missing' ?></span>
          </div>

          <div class="pkg-meta-grid">
            <div class="pkg-meta-box">
              <div class="pkg-meta-k">Version</div>
              <div class="pkg-meta-v mono"><?= primex_console_h($mobileBuilds['ios']['version']) ?></div>
            </div>
            <div class="pkg-meta-box">
              <div class="pkg-meta-k">File Size</div>
              <div class="pkg-meta-v mono"><?= primex_console_h($mobileBuilds['ios']['size_label']) ?></div>
            </div>
            <div class="pkg-meta-box">
              <div class="pkg-meta-k">Updated (UTC)</div>
              <div class="pkg-meta-v mono" style="font-size:11.5px;"><?= primex_console_h(substr((string)($mobileBuilds['ios']['updated_at'] ?: '—'), 0, 16)) ?></div>
            </div>
          </div>

          <form method="post" action="/console?page=apps" enctype="multipart/form-data">
            <input type="hidden" name="console_page" value="apps">
            <input type="hidden" name="action" value="upload_mobile_package">
            <input type="hidden" name="platform" value="ios">
            <input type="hidden" name="csrf_token" value="<?= primex_console_h($csrfCookie) ?>">

            <div class="field">
              <label for="ipa-version">iOS Build Version</label>
              <input id="ipa-version" name="version_label" type="text" value="<?= primex_console_h($mobileBuilds['ios']['version']) ?>" placeholder="v3.5.0">
            </div>

            <div class="field">
              <label for="ipa-file">Select Universal iPhone .ipa File</label>
              <input id="ipa-file" class="file-drop-input" name="package_file" type="file" accept=".ipa,application/octet-stream" required>
            </div>

            <div style="display:flex;gap:10px;flex-wrap:wrap;align-items:center;">
              <button type="submit" class="btn btn-primary" style="flex:1 1 200px;">Upload iPhone IPA to Hostinger</button>
              <a class="btn btn-soft" href="/api/app/download.php?platform=ios" target="_blank" rel="noopener">Test Download</a>
            </div>
          </form>
        </section>
      </div>

      <!-- Website App Upgrade Notification Control -->
      <section class="upgrade-hero" aria-label="Website App Upgrade Notification Control">
        <div class="card-head" style="border-bottom-color:#DBEAFE;">
          <div>
            <h3>Website App Upgrade Notification Broadcast</h3>
            <p class="card-sub">When you send a notification here, visitors on the website see the Android / iPhone app upgrade modal with direct download links.</p>
          </div>
          <span class="status-dot <?= $upgradeNoticeActive ? 'st-ok' : 'st-blue' ?>"><i></i><?= $upgradeNoticeActive ? 'ACTIVE ON WEBSITE' : 'INACTIVE (NO PROMPT)' ?></span>
        </div>

        <?php if ($upgradeNoticeActive): ?>
          <div class="upgrade-active-box">
            <div>
              <div style="font-size:13.5px;font-weight:800;color:#065F46;">
                Live Broadcast: <?= primex_console_h($upgradeNotice['title'] ?? 'App Upgrade Available') ?> (<?= primex_console_h($upgradeNotice['version'] ?? '') ?>)
              </div>
              <div style="font-size:12px;color:#047857;margin-top:3px;">
                Platforms: <strong><?= strtoupper(primex_console_h($upgradeNotice['platforms'] ?? 'both')) ?></strong> &middot;
                Sent <?= primex_console_h(substr((string)($upgradeNotice['sent_at'] ?? ''), 0, 16)) ?> UTC by <?= primex_console_h($upgradeNotice['sent_by'] ?? '') ?>
              </div>
              <div style="font-size:12.5px;color:#064E3B;margin-top:4px;"><?= primex_console_h($upgradeNotice['message'] ?? '') ?></div>
            </div>
            <form method="post" action="/console?page=apps" onsubmit="return confirm('Hide and clear the active app upgrade notification across the website?');">
              <input type="hidden" name="console_page" value="apps">
              <input type="hidden" name="action" value="clear_app_upgrade_notice">
              <input type="hidden" name="csrf_token" value="<?= primex_console_h($csrfCookie) ?>">
              <button type="submit" class="btn btn-danger-outline btn-sm">Clear Active Notification</button>
            </form>
          </div>
        <?php endif; ?>

        <form method="post" action="/console?page=apps">
          <input type="hidden" name="console_page" value="apps">
          <input type="hidden" name="action" value="send_app_upgrade_notice">
          <input type="hidden" name="csrf_token" value="<?= primex_console_h($csrfCookie) ?>">

          <div class="form-grid">
            <div class="field">
              <label for="upg-platforms">Target Mobile Platforms</label>
              <select id="upg-platforms" name="notice_platforms">
                <option value="both" <?= (($upgradeNotice['platforms'] ?? 'both') === 'both') ? 'selected' : '' ?>>Both Android (.apk) &amp; iPhone (.ipa)</option>
                <option value="android" <?= (($upgradeNotice['platforms'] ?? '') === 'android') ? 'selected' : '' ?>>Android App (.apk) Only</option>
                <option value="ios" <?= (($upgradeNotice['platforms'] ?? '') === 'ios') ? 'selected' : '' ?>>iPhone / iOS App (.ipa) Only</option>
              </select>
            </div>
            <div class="field">
              <label for="upg-version">Version Label</label>
              <input id="upg-version" name="notice_version" type="text" value="<?= primex_console_h($upgradeNotice['version'] ?? $mobileBuilds['android']['version']) ?>" placeholder="v3.5.0">
            </div>
          </div>

          <div class="field">
            <label for="upg-title">Upgrade Alert Headline</label>
            <input id="upg-title" name="notice_title" type="text" value="<?= primex_console_h($upgradeNotice['title'] ?? 'New Prime X Capital App Update Available') ?>" placeholder="New Prime X Capital App Update Available">
          </div>

          <div class="field">
            <label for="upg-msg">Upgrade Notes Shown to Website Users</label>
            <input id="upg-msg" name="notice_message" type="text" value="<?= primex_console_h($upgradeNotice['message'] ?? 'An upgraded Android & iPhone package has been released with faster live signal alerts and enhanced security. Update now for the best experience.') ?>" placeholder="Describe what was improved in this release...">
          </div>

          <button type="submit" class="btn btn-primary" style="width:100%;">Send App Upgrade Notification to Website</button>
        </form>
      </section>
    <?php endif; ?>

    <?php if ($consolePage === 'analytics'): ?>
    <!-- SMTP Email Analytics & Delivery Telemetry -->
    <section id="smtp-analytics" aria-label="SMTP Email Analytics">
      <div class="sec-head" style="margin-top:8px;">
        <div>
          <h2>SMTP Email Analytics &amp; Delivery Telemetry</h2>
          <p>Live tracking of emails delivered, unique users reached, purpose breakdown, live signal dispatches, and failed delivery diagnostics.</p>
        </div>
        <form class="filter-bar" method="get" action="/console">
          <input type="hidden" name="page" value="analytics">
          <select name="smtp_range" aria-label="Timeframe">
            <option value="all" <?= $smtpRange === 'all' ? 'selected' : '' ?>>All Time</option>
            <option value="24h" <?= $smtpRange === '24h' ? 'selected' : '' ?>>Last 24 Hours</option>
            <option value="7d" <?= $smtpRange === '7d' ? 'selected' : '' ?>>Last 7 Days</option>
            <option value="30d" <?= $smtpRange === '30d' ? 'selected' : '' ?>>Last 30 Days</option>
          </select>
          <select name="smtp_purpose" aria-label="Email Purpose">
            <option value="ALL" <?= $smtpPurpose === 'ALL' ? 'selected' : '' ?>>All Purposes</option>
            <?php foreach ($smtpCatalog as $pKey => $pLabel): ?>
              <option value="<?= primex_console_h($pKey) ?>" <?= $smtpPurpose === $pKey ? 'selected' : '' ?>><?= primex_console_h($pLabel) ?></option>
            <?php endforeach; ?>
          </select>
          <select name="smtp_status" aria-label="Delivery Status">
            <option value="ALL" <?= $smtpStatus === 'ALL' ? 'selected' : '' ?>>Sent &amp; Failed</option>
            <option value="SENT" <?= $smtpStatus === 'SENT' ? 'selected' : '' ?>>Sent Only</option>
            <option value="FAILED" <?= $smtpStatus === 'FAILED' ? 'selected' : '' ?>>Failed Only</option>
          </select>
          <button type="submit" class="btn btn-primary btn-sm">Apply</button>
          <a href="/console?page=analytics" class="btn btn-sm">Reset</a>
        </form>
      </div>

      <!-- Analytics KPI Row -->
      <div class="kpi-grid">
        <div class="kpi-card">
          <div style="display:flex;align-items:center;justify-content:space-between;gap:8px;">
            <span class="stat-k">Emails Sent</span>
            <span class="status-dot st-ok"><i></i>Delivered</span>
          </div>
          <div class="kpi-num"><?= number_format($sentTotal) ?></div>
          <div class="kpi-meta">
            24h: <strong><?= number_format((int)($smtpTotals['sent_24h'] ?? 0)) ?></strong> &middot;
            7d: <strong><?= number_format((int)($smtpTotals['sent_7d'] ?? 0)) ?></strong> &middot;
            30d: <strong><?= number_format((int)($smtpTotals['sent_30d'] ?? 0)) ?></strong> &middot;
            Signals: <strong><?= number_format((int)($smtpTotals['live_signal_sent'] ?? 0)) ?></strong>
          </div>
        </div>

        <div class="kpi-card">
          <div style="display:flex;align-items:center;justify-content:space-between;gap:8px;">
            <span class="stat-k">Unique Users Reached</span>
            <span class="status-dot st-blue"><i></i>Recipients</span>
          </div>
          <div class="kpi-num"><?= number_format((int)($smtpTotals['unique_users_sent'] ?? 0)) ?></div>
          <div class="kpi-meta">
            Attempted addresses: <strong><?= number_format((int)($smtpTotals['unique_users_total'] ?? 0)) ?></strong>
          </div>
        </div>

        <div class="kpi-card">
          <div style="display:flex;align-items:center;justify-content:space-between;gap:8px;">
            <span class="stat-k">Failed Emails</span>
            <span class="status-dot <?= $failedTotal > 0 ? 'st-err' : 'st-ok' ?>"><i></i><?= $failedTotal > 0 ? 'Attention' : 'Clean' ?></span>
          </div>
          <div class="kpi-num" style="color:<?= $failedTotal > 0 ? 'var(--red)' : 'var(--text)' ?>;"><?= number_format($failedTotal) ?></div>
          <div class="kpi-meta">
            24h: <strong><?= number_format((int)($smtpTotals['failed_24h'] ?? 0)) ?></strong> &middot;
            7d: <strong><?= number_format((int)($smtpTotals['failed_7d'] ?? 0)) ?></strong> &middot;
            30d: <strong><?= number_format((int)($smtpTotals['failed_30d'] ?? 0)) ?></strong>
          </div>
        </div>

        <div class="kpi-card">
          <div style="display:flex;align-items:center;justify-content:space-between;gap:8px;">
            <span class="stat-k">Delivery Rate</span>
            <span class="mono" style="font-size:11px;font-weight:700;color:var(--accent);"><?= number_format($attemptedTotal) ?> Total</span>
          </div>
          <div class="kpi-num"><?= primex_console_h(number_format($deliveryRatePct, 1)) ?>%</div>
          <div class="kpi-meta">Success ratio across all recorded SMTP dispatches</div>
        </div>
      </div>

      <!-- Visual Charts Row: Radial Delivery Gauge + Purpose Volume Stacked Bars -->
      <div class="viz-split">
        <section class="card">
          <div class="card-head">
            <div>
              <h3>Delivery Success Gauge</h3>
              <p class="card-sub">Live relay health across selected period</p>
            </div>
            <span class="mono" style="font-size:11.5px;font-weight:700;color:var(--muted);"><?= number_format($attemptedTotal) ?> Attempts</span>
          </div>
          <div class="gauge-wrap">
            <div class="gauge-ring">
              <svg class="gauge-svg" width="116" height="116" viewBox="0 0 100 100" role="img" aria-label="SMTP Delivery Rate <?= number_format($deliveryRatePct, 1) ?> percent">
                <circle cx="50" cy="50" r="40" fill="none" stroke="#E2E8F0" stroke-width="10" />
                <circle class="gauge-progress" cx="50" cy="50" r="40" fill="none" stroke="<?= $deliveryRatePct >= 90 ? '#059669' : ($deliveryRatePct >= 70 ? '#D97706' : '#DC2626') ?>" stroke-width="10" stroke-linecap="round" stroke-dasharray="<?= $gaugeCircumference ?>" stroke-dashoffset="<?= $gaugeOffset ?>" />
              </svg>
              <div class="gauge-center">
                <span class="gauge-pct mono"><?= number_format($deliveryRatePct, 1) ?>%</span>
                <span class="gauge-lbl">Success</span>
              </div>
            </div>
            <div style="flex:1;min-width:160px;display:flex;flex-direction:column;gap:8px;font-size:12.5px;">
              <div style="display:flex;justify-content:space-between;border-bottom:1px solid var(--border);padding-bottom:6px;">
                <span style="color:var(--text-sec);font-weight:600;">Delivered</span>
                <strong class="mono" style="color:var(--emerald);"><?= number_format($sentTotal) ?></strong>
              </div>
              <div style="display:flex;justify-content:space-between;border-bottom:1px solid var(--border);padding-bottom:6px;">
                <span style="color:var(--text-sec);font-weight:600;">Failed</span>
                <strong class="mono" style="color:<?= $failedTotal > 0 ? 'var(--red)' : 'var(--muted)' ?>;"><?= number_format($failedTotal) ?></strong>
              </div>
              <div style="display:flex;justify-content:space-between;">
                <span style="color:var(--text-sec);font-weight:600;">Live Signal Emails</span>
                <strong class="mono" style="color:var(--accent);"><?= number_format((int)($smtpTotals['live_signal_sent'] ?? 0)) ?></strong>
              </div>
            </div>
          </div>
        </section>

        <section class="card">
          <div class="card-head">
            <div>
              <h3>Dispatch Volume by Purpose</h3>
              <p class="card-sub">Sent (green) vs. failed (red) email comparison across categories</p>
            </div>
            <span class="mono" style="font-size:11.5px;font-weight:700;color:var(--muted);"><?= count($smtpByPurpose) ?> Categories</span>
          </div>
          <?php if (empty($smtpByPurpose)): ?>
            <div class="empty-state">No outbound email events recorded yet for this timeframe.</div>
          <?php else: ?>
            <div class="purpose-bars">
              <?php foreach (array_slice($smtpByPurpose, 0, 6) as $pRow):
                $pSent = (int)($pRow['sent'] ?? 0);
                $pFail = (int)($pRow['failed'] ?? 0);
                $pTot = $pSent + $pFail;
                $sentW = $maxPurposeVol > 0 ? round(($pSent / $maxPurposeVol) * 100, 1) : 0;
                $failW = $maxPurposeVol > 0 ? round(($pFail / $maxPurposeVol) * 100, 1) : 0;
              ?>
                <div class="pbar-row">
                  <div class="pbar-head">
                    <span><?= primex_console_h($pRow['purpose_label'] ?? $pRow['purpose_key']) ?></span>
                    <span class="mono">
                      <span style="color:var(--emerald);"><?= number_format($pSent) ?> sent</span>
                      <?php if ($pFail > 0): ?> &middot; <span style="color:var(--red);"><?= number_format($pFail) ?> fail</span><?php endif; ?>
                      &middot; <?= number_format((int)($pRow['unique_users'] ?? 0)) ?> users
                    </span>
                  </div>
                  <div class="pbar-track" title="<?= primex_console_h($pTot . ' total') ?>">
                    <?php if ($sentW > 0): ?><div class="pbar-sent" style="width:<?= $sentW ?>%;"></div><?php endif; ?>
                    <?php if ($failW > 0): ?><div class="pbar-fail" style="width:<?= $failW ?>%;"></div><?php endif; ?>
                  </div>
                </div>
              <?php endforeach; ?>
            </div>
          <?php endif; ?>
        </section>
      </div>

      <!-- Daily / Weekly / Monthly SMTP Delivery Reports -->
      <section class="card" style="margin-bottom:16px;" aria-label="Daily Weekly Monthly SMTP Reports">
        <div class="card-head">
          <div>
            <h3>Daily, Weekly &amp; Monthly SMTP Reports</h3>
            <p class="card-sub">Interactive time-series telemetry showing sent emails, failed deliveries, unique users, and delivery rate across periods.</p>
          </div>
          <div style="display:flex;align-items:center;gap:12px;flex-wrap:wrap;">
            <div class="period-tabs" role="tablist" aria-label="SMTP Report Period">
              <button type="button" class="period-tab active" data-period="daily" onclick="switchSmtpReportPeriod('daily')">Daily (14d)</button>
              <button type="button" class="period-tab" data-period="weekly" onclick="switchSmtpReportPeriod('weekly')">Weekly (10w)</button>
              <button type="button" class="period-tab" data-period="monthly" onclick="switchSmtpReportPeriod('monthly')">Monthly (12m)</button>
            </div>
          </div>
        </div>

        <div class="chart-hover-bar" id="smtp-chart-inspector">
          <span style="font-weight:700;">Hover or tap any bar below to inspect period metrics</span>
          <span class="mono" style="font-size:11.5px;color:var(--muted);">
            <span style="color:var(--emerald);font-weight:800;">&#9632; Sent</span> &nbsp;
            <span style="color:var(--red);font-weight:800;">&#9632; Failed</span>
          </span>
        </div>

        <?php
          $reportPeriods = [
              'daily'   => ['title' => 'Daily Report (Last 14 UTC Days)', 'rows' => $smtpDailySeries],
              'weekly'  => ['title' => 'Weekly Report (Last 10 Weeks)', 'rows' => $smtpWeeklySeries],
              'monthly' => ['title' => 'Monthly Report (Last 12 Months)', 'rows' => $smtpMonthlySeries],
          ];
          foreach ($reportPeriods as $pId => $pInfo):
            $seriesRows = $pInfo['rows'];
            $maxSeriesVal = 1;
            foreach ($seriesRows as $sr) {
                $tVal = (int)($sr['sent'] ?? 0) + (int)($sr['failed'] ?? 0);
                if ($tVal > $maxSeriesVal) $maxSeriesVal = $tVal;
            }
            $svgW = 760;
            $svgH = 210;
            $padL = 32;
            $padR = 16;
            $padT = 22;
            $padB = 34;
            $plotW = $svgW - $padL - $padR;
            $plotH = $svgH - $padT - $padB;
            $nCols = max(1, count($seriesRows));
            $slotW = $plotW / $nCols;
            $barW = max(16, min(36, $slotW * 0.56));
        ?>
          <div class="period-panel <?= $pId === 'daily' ? 'active' : '' ?>" id="smtp-period-<?= primex_console_h($pId) ?>">
            <div class="chart-wrap">
              <svg viewBox="0 0 <?= $svgW ?> <?= $svgH ?>" width="100%" height="210" style="min-width:520px;" role="img" aria-label="<?= primex_console_h($pInfo['title']) ?>">
                <?php foreach ([0.25, 0.5, 0.75, 1.0] as $gridRatio):
                  $gy = round($padT + $plotH * $gridRatio, 1);
                ?>
                  <line x1="<?= $padL ?>" y1="<?= $gy ?>" x2="<?= $svgW - $padR ?>" y2="<?= $gy ?>" stroke="#EEF2F6" stroke-width="1" stroke-dasharray="3 3" />
                <?php endforeach; ?>
                <?php foreach ($seriesRows as $idx => $sr):
                  $sCnt = (int)($sr['sent'] ?? 0);
                  $fCnt = (int)($sr['failed'] ?? 0);
                  $totCnt = $sCnt + $fCnt;
                  $uCnt = (int)($sr['unique_users'] ?? 0);
                  $rateVal = (float)($sr['delivery_rate_pct'] ?? 100.0);
                  $xCenter = $padL + ($slotW * $idx) + ($slotW / 2);
                  $xLeft = round($xCenter - ($barW / 2), 1);
                  $totH = $maxSeriesVal > 0 ? round(($totCnt / $maxSeriesVal) * ($plotH - 10), 1) : 0;
                  $fH = ($totCnt > 0 && $fCnt > 0) ? max(3, round(($fCnt / $totCnt) * $totH, 1)) : 0;
                  $sH = max(0, $totH - $fH);
                  $yBase = $padT + $plotH;
                  $ySent = round($yBase - $sH, 1);
                  $yFail = round($ySent - $fH, 1);
                  $delay = number_format($idx * 0.025, 3);
                  $lblFull = (string)($sr['full_label'] ?? $sr['label'] ?? '');
                ?>
                  <g tabindex="0"
                     onmouseenter="inspectSmtpPeriodBar(this)"
                     onfocus="inspectSmtpPeriodBar(this)"
                     data-period-label="<?= primex_console_h($lblFull) ?>"
                     data-sent="<?= $sCnt ?>"
                     data-failed="<?= $fCnt ?>"
                     data-users="<?= $uCnt ?>"
                     data-rate="<?= primex_console_h(number_format($rateVal, 1)) ?>">
                    <title><?= primex_console_h($lblFull . ': ' . $sCnt . ' sent, ' . $fCnt . ' failed, ' . $uCnt . ' users (' . number_format($rateVal, 1) . '%)') ?></title>
                    <?php if ($sH > 0): ?>
                      <rect class="svg-col" x="<?= $xLeft ?>" y="<?= $ySent ?>" width="<?= round($barW, 1) ?>" height="<?= $sH ?>" rx="4" fill="#059669" style="animation-delay:<?= $delay ?>s" />
                    <?php endif; ?>
                    <?php if ($fH > 0): ?>
                      <rect class="svg-col" x="<?= $xLeft ?>" y="<?= $yFail ?>" width="<?= round($barW, 1) ?>" height="<?= $fH ?>" rx="4" fill="#DC2626" style="animation-delay:<?= $delay ?>s" />
                    <?php endif; ?>
                    <?php if ($totCnt === 0): ?>
                      <rect x="<?= $xLeft ?>" y="<?= $yBase - 2 ?>" width="<?= round($barW, 1) ?>" height="2" rx="1" fill="#E2E8F0" />
                    <?php else: ?>
                      <text x="<?= round($xCenter, 1) ?>" y="<?= max(12, $yFail - 5) ?>" text-anchor="middle" font-size="10" font-weight="700" fill="#334155"><?= $totCnt ?></text>
                    <?php endif; ?>
                    <text x="<?= round($xCenter, 1) ?>" y="<?= $svgH - 10 ?>" text-anchor="middle" font-size="10" font-weight="600" fill="#64748B"><?= primex_console_h($sr['label'] ?? '') ?></text>
                  </g>
                <?php endforeach; ?>
              </svg>
            </div>

            <div class="tbl-wrap" style="max-height:280px;overflow-y:auto;">
              <table class="data-tbl">
                <thead>
                  <tr><th><?= primex_console_h($pInfo['title']) ?></th><th>Sent</th><th>Failed</th><th>Unique Users</th><th>Delivery Rate</th></tr>
                </thead>
                <tbody>
                  <?php foreach (array_reverse($seriesRows) as $sr):
                    $srSent = (int)($sr['sent'] ?? 0);
                    $srFail = (int)($sr['failed'] ?? 0);
                    $srUsers = (int)($sr['unique_users'] ?? 0);
                    $srRate = (float)($sr['delivery_rate_pct'] ?? 100.0);
                  ?>
                    <tr>
                      <td data-label="Period" style="font-weight:700;color:var(--text);"><?= primex_console_h($sr['full_label'] ?? $sr['label'] ?? '') ?></td>
                      <td data-label="Sent" class="num-cell" style="color:var(--emerald);"><?= number_format($srSent) ?></td>
                      <td data-label="Failed" class="num-cell" style="color:<?= $srFail > 0 ? 'var(--red)' : 'var(--muted)' ?>;"><?= number_format($srFail) ?></td>
                      <td data-label="Unique Users" class="num-cell"><?= number_format($srUsers) ?></td>
                      <td data-label="Delivery Rate" class="num-cell">
                        <span class="bar-track"><span class="bar-fill" style="width:<?= max(0, min(100, (int)round($srRate))) ?>%;background:<?= $srRate >= 90 ? 'var(--emerald)' : ($srRate >= 70 ? 'var(--amber)' : 'var(--red)') ?>;"></span></span>
                        <?= primex_console_h(number_format($srRate, 1)) ?>%
                      </td>
                    </tr>
                  <?php endforeach; ?>
                </tbody>
              </table>
            </div>
          </div>
        <?php endforeach; ?>
      </section>

      <!-- Sender Address Telemetry -->
      <?php if (!empty($smtpBySender)): ?>
        <section class="card" style="margin-bottom:16px;">
          <div class="card-head">
            <div>
              <h3>Delivery Breakdown by Sender Email</h3>
              <p class="card-sub">Sent vs. failed counts across configured purpose sender addresses.</p>
            </div>
            <span class="mono" style="font-size:11.5px;font-weight:700;color:var(--accent);"><?= count($smtpBySender) ?> Senders</span>
          </div>
          <div class="tbl-wrap">
            <table class="data-tbl">
              <thead>
                <tr><th>Sender Address</th><th>Sent</th><th>Failed</th><th>Users</th><th>Delivery Rate</th><th>Last Used (UTC)</th></tr>
              </thead>
              <tbody>
                <?php foreach ($smtpBySender as $sRow):
                  $sRate = (float)($sRow['delivery_rate_pct'] ?? 100.0);
                ?>
                  <tr>
                    <td data-label="Sender" class="mono" style="font-weight:700;color:var(--text);"><?= primex_console_h($sRow['sender_email'] ?? '') ?></td>
                    <td data-label="Sent" class="num-cell" style="color:var(--emerald);"><?= number_format((int)($sRow['sent'] ?? 0)) ?></td>
                    <td data-label="Failed" class="num-cell" style="color:<?= ((int)($sRow['failed'] ?? 0) > 0) ? 'var(--red)' : 'var(--muted)' ?>;"><?= number_format((int)($sRow['failed'] ?? 0)) ?></td>
                    <td data-label="Users" class="num-cell"><?= number_format((int)($sRow['unique_users'] ?? 0)) ?></td>
                    <td data-label="Rate" class="num-cell"><?= primex_console_h(number_format($sRate, 1)) ?>%</td>
                    <td data-label="Last Used" class="mono" style="white-space:nowrap;"><?= primex_console_h(substr((string)($sRow['last_ts'] ?? ''), 0, 19)) ?></td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        </section>
      <?php endif; ?>

      <!-- Purpose Table & Searchable Per-User Recipients Report -->
      <div class="analytics-grid">
        <section class="card">
          <div class="card-head">
            <div>
              <h3>Emails by Purpose</h3>
              <p class="card-sub">Click any purpose to filter detailed delivery records.</p>
            </div>
            <span class="mono" style="font-size:11.5px;font-weight:700;color:var(--accent);"><?= count($smtpByPurpose) ?> Rows</span>
          </div>
          <?php if (empty($smtpByPurpose)): ?>
            <div class="empty-state">No outbound email events recorded yet for this timeframe.</div>
          <?php else: ?>
            <div class="tbl-wrap">
              <table class="data-tbl">
                <thead>
                  <tr><th>Purpose</th><th>Sent</th><th>Failed</th><th>Users</th><th>Rate</th></tr>
                </thead>
                <tbody>
                  <?php foreach ($smtpByPurpose as $pRow): ?>
                    <?php $ratePct = (float)($pRow['delivery_rate_pct'] ?? 0); ?>
                    <tr>
                      <td data-label="Purpose">
                        <a href="/console?page=analytics&amp;smtp_range=<?= urlencode($smtpRange) ?>&amp;smtp_purpose=<?= urlencode((string)$pRow['purpose_key']) ?>" style="color:var(--text);font-weight:700;text-decoration:none;">
                          <?= primex_console_h($pRow['purpose_label'] ?? $pRow['purpose_key']) ?>
                        </a>
                        <div class="mono" style="font-size:11px;color:var(--muted);">Last: <?= primex_console_h(substr((string)($pRow['last_ts'] ?? ''), 0, 19)) ?> UTC</div>
                      </td>
                      <td data-label="Sent" class="num-cell" style="color:var(--emerald);"><?= number_format((int)($pRow['sent'] ?? 0)) ?></td>
                      <td data-label="Failed" class="num-cell" style="color:<?= ((int)($pRow['failed'] ?? 0) > 0) ? 'var(--red)' : 'var(--muted)' ?>;"><?= number_format((int)($pRow['failed'] ?? 0)) ?></td>
                      <td data-label="Users" class="num-cell"><?= number_format((int)($pRow['unique_users'] ?? 0)) ?></td>
                      <td data-label="Rate" class="num-cell">
                        <span class="bar-track"><span class="bar-fill" style="width:<?= max(0, min(100, (int)round($ratePct))) ?>%;"></span></span>
                        <?= primex_console_h(number_format($ratePct, 1)) ?>%
                      </td>
                    </tr>
                  <?php endforeach; ?>
                </tbody>
              </table>
            </div>
          <?php endif; ?>
        </section>

        <section class="card">
          <div class="card-head">
            <div>
              <h3>Per-User Email Delivery Report</h3>
              <p class="card-sub">Delivered vs. failed emails, delivery rate, and purposes per recipient (<?= number_format((int)($smtpTotals['total_recipients_count'] ?? count($smtpRecipients))) ?> tracked).</p>
            </div>
            <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
              <input type="search" class="table-search" placeholder="Search user email or purpose..." oninput="filterConsoleTable('smtp-recipients-tbl', this.value)">
              <span class="mono" style="font-size:11.5px;font-weight:700;color:var(--accent);"><?= count($smtpRecipients) ?> Shown</span>
            </div>
          </div>
          <?php if (empty($smtpRecipients)): ?>
            <div class="empty-state">No recipient delivery records yet for this timeframe.</div>
          <?php else: ?>
            <div class="tbl-wrap" style="max-height:420px;overflow-y:auto;">
              <table class="data-tbl" id="smtp-recipients-tbl">
                <thead>
                  <tr><th>User Email</th><th>Sent</th><th>Failed</th><th>Rate</th><th>Purposes</th></tr>
                </thead>
                <tbody>
                  <?php foreach ($smtpRecipients as $rRow):
                    $uRatePct = (float)($rRow['delivery_rate_pct'] ?? 100.0);
                  ?>
                    <tr>
                      <td data-label="User Email">
                        <div style="font-weight:700;color:var(--text);word-break:break-all;"><?= primex_console_h($rRow['email'] ?? '') ?></div>
                        <div class="mono" style="font-size:11px;color:var(--muted);"><?= primex_console_h(substr((string)($rRow['last_ts'] ?? ''), 0, 19)) ?> UTC</div>
                      </td>
                      <td data-label="Sent" class="num-cell" style="color:var(--emerald);"><?= number_format((int)($rRow['sent'] ?? 0)) ?></td>
                      <td data-label="Failed" class="num-cell" style="color:<?= ((int)($rRow['failed'] ?? 0) > 0) ? 'var(--red)' : 'var(--muted)' ?>;"><?= number_format((int)($rRow['failed'] ?? 0)) ?></td>
                      <td data-label="Rate" class="num-cell"><?= primex_console_h(number_format($uRatePct, 1)) ?>%</td>
                      <td data-label="Purposes" style="font-size:11.5px;color:var(--text-sec);"><?= primex_console_h($rRow['purposes_summary'] ?? '') ?></td>
                    </tr>
                  <?php endforeach; ?>
                </tbody>
              </table>
            </div>
          <?php endif; ?>
        </section>
      </div>

      <!-- Failed Emails Diagnostics Card -->
      <section class="card" style="margin-bottom:16px;">
        <div class="card-head">
          <div>
            <h3>Failed Email Deliveries</h3>
            <p class="card-sub">Exact failure stage, SMTP response code, sender alias, recipient, and purpose for unsuccessful dispatches.</p>
          </div>
          <span class="status-dot <?= count($smtpFailed) > 0 ? 'st-err' : 'st-ok' ?>"><i></i><?= count($smtpFailed) ?> Failed</span>
        </div>
        <?php if (empty($smtpFailed)): ?>
          <div class="empty-state">No failed email deliveries recorded in this filter window.</div>
        <?php else: ?>
          <div class="tbl-wrap" style="max-height:360px;overflow-y:auto;">
            <table class="data-tbl">
              <thead>
                <tr><th>Time (UTC)</th><th>Recipient</th><th>Sender</th><th>Purpose</th><th>Stage / Code</th><th>Diagnostic Reason</th></tr>
              </thead>
              <tbody>
                <?php foreach ($smtpFailed as $fRow): ?>
                  <tr>
                    <td data-label="Time (UTC)" class="mono" style="white-space:nowrap;"><?= primex_console_h(substr((string)($fRow['ts'] ?? ''), 0, 19)) ?></td>
                    <td data-label="Recipient" style="font-weight:700;color:var(--text);word-break:break-all;"><?= primex_console_h($fRow['recipient_email'] ?? '') ?></td>
                    <td data-label="Sender" class="mono" style="font-size:11.5px;color:var(--muted);"><?= primex_console_h($fRow['sender_email'] ?: 'default') ?></td>
                    <td data-label="Purpose" style="font-weight:700;color:var(--amber);"><?= primex_console_h($fRow['purpose_label'] ?? 'Other') ?></td>
                    <td data-label="Stage / Code" class="mono" style="white-space:nowrap;color:var(--red);font-weight:700;">
                      <?= primex_console_h($fRow['stage'] ?? 'FAILED') ?><?= !empty($fRow['smtp_code']) ? (' · ' . (int)$fRow['smtp_code']) : '' ?>
                    </td>
                    <td data-label="Reason" style="font-size:12px;color:var(--text-sec);"><?= primex_console_h($fRow['detail'] ?? 'Delivery failed') ?></td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        <?php endif; ?>
      </section>

      <!-- Recent Outbound Email Feed -->
      <section class="card">
        <div class="card-head">
          <div>
            <h3>Recent Outbound Email Activity</h3>
            <p class="card-sub">Latest 100 individual email dispatch records (verification codes are masked automatically).</p>
          </div>
          <div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap;">
            <input type="search" class="table-search" placeholder="Filter email feed..." oninput="filterConsoleTable('smtp-feed-tbl', this.value)">
            <span class="mono" style="font-size:11.5px;font-weight:700;color:var(--muted);"><?= count($smtpRecent) ?> Shown</span>
          </div>
        </div>
        <?php if (empty($smtpRecent)): ?>
          <div class="empty-state">No matching outbound email activity found.</div>
        <?php else: ?>
          <div class="tbl-wrap" style="max-height:420px;overflow-y:auto;">
            <table class="data-tbl" id="smtp-feed-tbl">
              <thead>
                <tr><th>Time (UTC)</th><th>Status</th><th>Sender</th><th>Recipient</th><th>Purpose</th><th>Subject / Reference</th></tr>
              </thead>
              <tbody>
                <?php foreach ($smtpRecent as $eRow): ?>
                  <?php $isSent = strtoupper((string)($eRow['status'] ?? '')) === 'SENT'; ?>
                  <tr>
                    <td data-label="Time (UTC)" class="mono" style="white-space:nowrap;"><?= primex_console_h(substr((string)($eRow['ts'] ?? ''), 0, 19)) ?></td>
                    <td data-label="Status">
                      <span class="status-dot <?= $isSent ? 'st-ok' : 'st-err' ?>"><i></i><?= $isSent ? 'SENT' : 'FAILED' ?></span>
                    </td>
                    <td data-label="Sender" class="mono" style="font-size:11.5px;color:var(--muted);"><?= primex_console_h($eRow['sender_email'] ?: 'default') ?></td>
                    <td data-label="Recipient" style="font-weight:600;color:var(--text);word-break:break-all;"><?= primex_console_h($eRow['recipient_email'] ?? '') ?></td>
                    <td data-label="Purpose" style="white-space:nowrap;font-weight:600;color:var(--text);"><?= primex_console_h($eRow['purpose_label'] ?? '') ?></td>
                    <td data-label="Subject" style="font-size:12px;color:var(--text-sec);">
                      <?= primex_console_h($eRow['subject_summary'] ?? '') ?>
                      <?php if (!empty($eRow['signal_id'])): ?>
                        <span class="mono" style="color:var(--accent);margin-left:4px;">[<?= primex_console_h($eRow['signal_id']) ?>]</span>
                      <?php endif; ?>
                    </td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        <?php endif; ?>
      </section>
    </section>
    <?php endif; ?>

    <?php if ($consolePage === 'data'): ?>
    <!-- Admin Panel & User Data Control Center (/console only) -->
    <section id="data-control" aria-label="Admin Panel and User Data Control">
      <div class="sec-head" style="margin-top:8px;">
        <div>
          <h2>Admin Panel &amp; User Data Control Center</h2>
          <p>Console-exclusive controls to reset the entire admin panel, clear categories, wipe all data for a single user, or remove individual records.</p>
        </div>
        <span class="status-dot st-err"><i></i>Console Exclusive &middot; Hidden From Admin UI</span>
      </div>

      <!-- Platform Data Footprint Visual Graph -->
      <section class="footprint-card" aria-label="Live Supabase Record Footprint">
        <div style="display:flex;align-items:center;justify-content:space-between;gap:10px;flex-wrap:wrap;">
          <div>
            <h3 style="margin:0;font-size:14.5px;font-weight:800;">Live Platform Data Footprint</h3>
            <p style="margin:2px 0 0;font-size:12px;color:var(--muted);">Real record distribution across Supabase operational tables</p>
          </div>
          <span class="mono" style="font-size:12px;font-weight:700;color:var(--text);"><?= number_format($totalStoreRecords) ?> Total Rows</span>
        </div>
        <div class="footprint-bars">
          <?php foreach ($storeFootprint as $sf):
            $wPct = $maxStoreCount > 0 ? round(($sf['count'] / $maxStoreCount) * 100, 1) : 0;
          ?>
            <div class="fp-item">
              <div class="fp-top">
                <span><?= primex_console_h($sf['label']) ?></span>
                <span class="mono" style="color:var(--text);"><?= number_format($sf['count']) ?></span>
              </div>
              <div class="fp-bar-bg">
                <div class="fp-bar-fill" style="width:<?= $wPct ?>%;background:<?= primex_console_h($sf['color']) ?>;"></div>
              </div>
            </div>
          <?php endforeach; ?>
        </div>
      </section>

      <!-- Category Tab Navigation -->
      <nav class="tab-nav" aria-label="Data Control Tabs">
        <?php
          $tabDefs = [
              'overview'    => ['Overview &amp; Bulk Clear', null],
              'users'       => ['Users &amp; Inspector', (int)($dbCounts['total_users'] ?? 0)],
              'deposits'    => ['Deposits', (int)($dbCounts['deposits'] ?? 0)],
              'withdrawals' => ['Withdrawals', (int)($dbCounts['withdrawals'] ?? 0)],
              'kyc'         => ['KYC', (int)($dbCounts['kyc'] ?? 0)],
              'signals'     => ['Signals', (int)($dbCounts['signals'] ?? 0)],
              'support'     => ['Support Chats', (int)($dbCounts['support_tickets'] ?? 0)],
          ];
          foreach ($tabDefs as $tKey => [$tLabel, $tCount]):
              $tHref = '/console?page=data&data_tab=' . urlencode($tKey)
                  . ($userQuery !== '' ? '&user_q=' . urlencode($userQuery) : '')
                  . ($inspectUserId !== '' && $tKey === 'users' ? '&inspect_user=' . urlencode($inspectUserId) : '');
        ?>
          <a class="tab-btn <?= $dataTab === $tKey ? 'active' : '' ?>" href="<?= primex_console_h($tHref) ?>">
            <span><?= $tLabel ?></span>
            <?php if ($tCount !== null): ?>
              <span class="tab-count mono"><?= number_format($tCount) ?></span>
            <?php endif; ?>
          </a>
        <?php endforeach; ?>
      </nav>

      <?php if ($dataTab === 'overview'): ?>
        <!-- Master Full Admin Panel Data Reset -->
        <div class="danger-hero">
          <div class="danger-hero-row">
            <div style="max-width:600px;">
              <div class="status-dot st-err" style="margin-bottom:6px;"><i></i>Master Reset</div>
              <h3 style="margin:0 0 6px;font-size:17px;font-weight:800;color:#991B1B;">Clear Entire Admin Panel Data</h3>
              <p style="margin:0;font-size:13px;color:#7F1D1D;line-height:1.55;">
                Permanently removes <strong>all non-admin users, deposits, withdrawals, KYC submissions, trading signals &amp; history, ledger entries, wallet balances, support tickets/messages, referrals, notifications, and audit logs</strong>. Administrator accounts, Hostinger SMTP settings, feature toggles, and deposit wallet addresses remain intact.
              </p>
            </div>
            <form class="danger-confirm-form" method="post" action="/console?page=data#data-control" onsubmit="return confirm('CRITICAL: Permanently wipe ALL operational admin panel data and non-admin user accounts? This cannot be undone.');">
              <input type="hidden" name="action" value="purge_entire_admin_panel">
              <input type="hidden" name="csrf_token" value="<?= primex_console_h($csrfCookie) ?>">
              <input type="hidden" name="data_tab" value="overview">
              <input type="text" name="confirm_phrase" required placeholder="Type CLEAR ALL to confirm" autocomplete="off">
              <button type="submit" class="btn btn-danger">Wipe Entire Admin Panel</button>
            </form>
          </div>
        </div>

        <!-- Category Bulk Clear Grid -->
        <div class="purge-grid">
          <?php
            $bulkCards = [
                [
                    'cat' => 'all_users',
                    'title' => 'All Non-Admin Users',
                    'desc' => 'Deletes every non-admin user account along with their deposits, withdrawals, KYC, wallets, and activity. Admins preserved (' . (int)($dbCounts['admin_users'] ?? 0) . ').',
                    'count' => (int)($dbCounts['non_admin_users'] ?? 0),
                    'btn' => 'Clear All Users',
                    'confirm' => 'Delete ALL non-admin user accounts and all of their platform data?',
                ],
                [
                    'cat' => 'all_deposits',
                    'title' => 'All Deposits',
                    'desc' => 'Removes every deposit request and linked deposit ledger entry across the entire admin panel.',
                    'count' => (int)($dbCounts['deposits'] ?? 0),
                    'btn' => 'Clear All Deposits',
                    'confirm' => 'Delete ALL deposit records across the platform?',
                ],
                [
                    'cat' => 'all_withdrawals',
                    'title' => 'All Withdrawals',
                    'desc' => 'Removes every withdrawal request, payout log, and linked ledger reference across all users.',
                    'count' => (int)($dbCounts['withdrawals'] ?? 0),
                    'btn' => 'Clear All Withdrawals',
                    'confirm' => 'Delete ALL withdrawal records across the platform?',
                ],
                [
                    'cat' => 'all_kyc',
                    'title' => 'All KYC Submissions',
                    'desc' => 'Deletes all KYC verification records and resets non-admin user KYC statuses to NOT_SUBMITTED.',
                    'count' => (int)($dbCounts['kyc'] ?? 0),
                    'btn' => 'Clear All KYC',
                    'confirm' => 'Delete ALL KYC submissions and reset user KYC statuses?',
                ],
                [
                    'cat' => 'all_signals',
                    'title' => 'All Signals & Executions',
                    'desc' => 'Clears live trading signals, archived signal history, execution snapshots, and broadcast markers.',
                    'count' => (int)($dbCounts['signals'] ?? 0),
                    'btn' => 'Clear All Signals',
                    'confirm' => 'Delete ALL live signals, archived signal history, and executions?',
                ],
                [
                    'cat' => 'all_support',
                    'title' => 'All Support Chats',
                    'desc' => 'Deletes every support ticket thread and customer/admin chat message across the platform.',
                    'count' => (int)($dbCounts['support_tickets'] ?? 0),
                    'btn' => 'Clear All Support',
                    'confirm' => 'Delete ALL support tickets and chat messages?',
                ],
                [
                    'cat' => 'all_wallets_ledger',
                    'title' => 'All Ledger & Balances',
                    'desc' => 'Deletes all ledger entries and resets every non-admin user wallet balance to $0.00.',
                    'count' => (int)($dbCounts['ledger_entries'] ?? 0),
                    'btn' => 'Reset Balances & Ledger',
                    'confirm' => 'Delete ALL ledger entries and zero all non-admin user wallet balances?',
                ],
                [
                    'cat' => 'all_notifications_logs',
                    'title' => 'All Notifications & Logs',
                    'desc' => 'Clears user notifications, read-state markers, admin audit logs, and server log files.',
                    'count' => (int)($dbCounts['notifications'] ?? 0),
                    'btn' => 'Clear Notifications & Logs',
                    'confirm' => 'Delete ALL user notifications, audit logs, and server logs?',
                ],
            ];
            foreach ($bulkCards as $bc):
          ?>
            <div class="purge-tile">
              <div>
                <h3><?= primex_console_h($bc['title']) ?></h3>
                <p><?= primex_console_h($bc['desc']) ?></p>
              </div>
              <div class="purge-tile-foot">
                <span class="purge-count mono"><?= number_format($bc['count']) ?></span>
                <form class="inline-form" method="post" action="/console?page=data#data-control" onsubmit="return confirm(<?= primex_console_h(json_encode($bc['confirm'], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT)) ?>);">
                  <input type="hidden" name="action" value="purge_category">
                  <input type="hidden" name="category" value="<?= primex_console_h($bc['cat']) ?>">
                  <input type="hidden" name="csrf_token" value="<?= primex_console_h($csrfCookie) ?>">
                  <input type="hidden" name="data_tab" value="overview">
                  <button type="submit" class="btn btn-danger-outline btn-xs"><?= primex_console_h($bc['btn']) ?></button>
                </form>
              </div>
            </div>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>

      <?php if ($dataTab === 'users'): ?>
        <?php if ($inspectedUser !== null): ?>
          <?php
            $ipProf = $inspectedUser['profile'];
            $ipId = (string)($ipProf['id'] ?? '');
            $ipEmail = (string)($ipProf['email'] ?? $ipId);
            $ipProtected = !empty($ipProf['is_protected_admin']);
            $ipWallets = $inspectedUser['wallets'] ?? [];
            $ipDeposits = $inspectedUser['deposits'] ?? [];
            $ipWithdrawals = $inspectedUser['withdrawals'] ?? [];
            $ipKyc = $inspectedUser['kyc'] ?? [];
            $ipSupport = $inspectedUser['support'] ?? [];
            $ipLedger = $inspectedUser['ledger'] ?? [];
            $ipExecs = $inspectedUser['executions'] ?? [];
            $ipNotifs = $inspectedUser['notifications'] ?? [];
          ?>
          <section class="inspector-box" aria-label="Single User Data Inspector">
            <div class="inspector-head">
              <div>
                <div style="display:flex;align-items:center;gap:12px;flex-wrap:wrap;margin-bottom:4px;">
                  <span class="status-dot st-blue"><i></i><?= primex_console_h($ipProf['role'] ?? 'USER') ?></span>
                  <span class="status-dot <?= ($ipProf['kyc_status'] ?? '') === 'APPROVED' ? 'st-ok' : 'st-warn' ?>"><i></i>KYC: <?= primex_console_h($ipProf['kyc_status'] ?? 'NOT_SUBMITTED') ?></span>
                  <?php if ($ipProtected): ?>
                    <span class="status-dot st-ok"><i></i>Protected Admin</span>
                  <?php endif; ?>
                </div>
                <h3 style="margin:0;font-size:17px;font-weight:800;color:var(--text);word-break:break-all;"><?= primex_console_h($ipEmail) ?></h3>
                <div class="mono" style="font-size:11.5px;color:var(--muted);margin-top:3px;">
                  UID: <?= primex_console_h($ipId) ?> &middot; Total Balance: $<?= number_format((float)($ipProf['wallet_total'] ?? 0), 2) ?>
                </div>
              </div>
              <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
                <form class="inline-form" method="post" action="/console?page=data#data-control" onsubmit="return confirm(<?= primex_console_h(json_encode('Clear ALL deposits, withdrawals, KYC, ledger, notifications, support, executions, and reset balances to $0.00 for ' . $ipEmail . '? Their login account stays active.', JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT)) ?>);">
                  <input type="hidden" name="action" value="clear_user_data">
                  <input type="hidden" name="target_user_id" value="<?= primex_console_h($ipId) ?>">
                  <input type="hidden" name="csrf_token" value="<?= primex_console_h($csrfCookie) ?>">
                  <input type="hidden" name="data_tab" value="users">
                  <input type="hidden" name="inspect_user" value="<?= primex_console_h($ipId) ?>">
                  <input type="hidden" name="user_q" value="<?= primex_console_h($userQuery) ?>">
                  <button type="submit" class="btn btn-danger-outline btn-sm">Clear Entire Data of User</button>
                </form>

                <?php if (!$ipProtected): ?>
                  <form class="inline-form" method="post" action="/console?page=data#data-control" onsubmit="return confirm(<?= primex_console_h(json_encode('PERMANENTLY DELETE user account ' . $ipEmail . ' AND all associated data? This cannot be undone.', JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT)) ?>);">
                    <input type="hidden" name="action" value="delete_user_account">
                    <input type="hidden" name="target_user_id" value="<?= primex_console_h($ipId) ?>">
                    <input type="hidden" name="csrf_token" value="<?= primex_console_h($csrfCookie) ?>">
                    <input type="hidden" name="data_tab" value="users">
                    <input type="hidden" name="user_q" value="<?= primex_console_h($userQuery) ?>">
                    <button type="submit" class="btn btn-danger btn-sm">Delete User &amp; All Data</button>
                  </form>
                <?php endif; ?>

                <a class="btn btn-sm" href="/console?page=data&amp;data_tab=users<?= $userQuery !== '' ? '&amp;user_q=' . urlencode($userQuery) : '' ?>">Close Inspector</a>
              </div>
            </div>

            <div class="sub-panel-grid">
              <!-- User Deposits -->
              <div class="sub-panel">
                <div class="sub-panel-head">
                  <h4>User Deposits (<?= count($ipDeposits) ?>)</h4>
                  <?php if (!empty($ipDeposits)): ?>
                    <form class="inline-form" method="post" action="/console?page=data#data-control" onsubmit="return confirm('Delete ALL deposits for this user?');">
                      <input type="hidden" name="action" value="clear_user_category">
                      <input type="hidden" name="target_user_id" value="<?= primex_console_h($ipId) ?>">
                      <input type="hidden" name="user_category" value="deposits">
                      <input type="hidden" name="csrf_token" value="<?= primex_console_h($csrfCookie) ?>">
                      <input type="hidden" name="data_tab" value="users">
                      <input type="hidden" name="inspect_user" value="<?= primex_console_h($ipId) ?>">
                      <input type="hidden" name="user_q" value="<?= primex_console_h($userQuery) ?>">
                      <button type="submit" class="btn btn-danger-outline btn-xs">Clear All User Deposits</button>
                    </form>
                  <?php endif; ?>
                </div>
                <?php if (empty($ipDeposits)): ?>
                  <div class="empty-state" style="padding:14px;">No deposits for this user.</div>
                <?php else: ?>
                  <div class="tbl-wrap" style="max-height:240px;overflow-y:auto;">
                    <table class="data-tbl">
                      <thead><tr><th>Amount</th><th>Status</th><th>Date</th><th>Action</th></tr></thead>
                      <tbody>
                        <?php foreach ($ipDeposits as $ud): ?>
                          <tr>
                            <td data-label="Amount" class="num-cell"><?= number_format((float)($ud['amount'] ?? 0), 2) ?> <?= primex_console_h($ud['asset'] ?? 'USDT') ?></td>
                            <td data-label="Status"><span class="status-dot st-blue"><i></i><?= primex_console_h($ud['status'] ?? '') ?></span></td>
                            <td data-label="Date" class="mono"><?= primex_console_h(substr((string)($ud['created_at'] ?? ''), 0, 16)) ?></td>
                            <td data-label="Action">
                              <form class="inline-form" method="post" action="/console?page=data#data-control" onsubmit="return confirm('Delete this single deposit record?');">
                                <input type="hidden" name="action" value="delete_single_record">
                                <input type="hidden" name="record_type" value="deposit">
                                <input type="hidden" name="record_id" value="<?= primex_console_h($ud['id'] ?? '') ?>">
                                <input type="hidden" name="csrf_token" value="<?= primex_console_h($csrfCookie) ?>">
                                <input type="hidden" name="data_tab" value="users">
                                <input type="hidden" name="inspect_user" value="<?= primex_console_h($ipId) ?>">
                                <input type="hidden" name="user_q" value="<?= primex_console_h($userQuery) ?>">
                                <button type="submit" class="btn btn-danger-outline btn-xs">Delete</button>
                              </form>
                            </td>
                          </tr>
                        <?php endforeach; ?>
                      </tbody>
                    </table>
                  </div>
                <?php endif; ?>
              </div>

              <!-- User Withdrawals -->
              <div class="sub-panel">
                <div class="sub-panel-head">
                  <h4>User Withdrawals (<?= count($ipWithdrawals) ?>)</h4>
                  <?php if (!empty($ipWithdrawals)): ?>
                    <form class="inline-form" method="post" action="/console?page=data#data-control" onsubmit="return confirm('Delete ALL withdrawals for this user?');">
                      <input type="hidden" name="action" value="clear_user_category">
                      <input type="hidden" name="target_user_id" value="<?= primex_console_h($ipId) ?>">
                      <input type="hidden" name="user_category" value="withdrawals">
                      <input type="hidden" name="csrf_token" value="<?= primex_console_h($csrfCookie) ?>">
                      <input type="hidden" name="data_tab" value="users">
                      <input type="hidden" name="inspect_user" value="<?= primex_console_h($ipId) ?>">
                      <input type="hidden" name="user_q" value="<?= primex_console_h($userQuery) ?>">
                      <button type="submit" class="btn btn-danger-outline btn-xs">Clear All User Withdrawals</button>
                    </form>
                  <?php endif; ?>
                </div>
                <?php if (empty($ipWithdrawals)): ?>
                  <div class="empty-state" style="padding:14px;">No withdrawals for this user.</div>
                <?php else: ?>
                  <div class="tbl-wrap" style="max-height:240px;overflow-y:auto;">
                    <table class="data-tbl">
                      <thead><tr><th>Amount</th><th>Status</th><th>Date</th><th>Action</th></tr></thead>
                      <tbody>
                        <?php foreach ($ipWithdrawals as $uw): ?>
                          <tr>
                            <td data-label="Amount" class="num-cell"><?= number_format((float)($uw['amount'] ?? 0), 2) ?> <?= primex_console_h($uw['asset'] ?? 'USDT') ?></td>
                            <td data-label="Status"><span class="status-dot st-warn"><i></i><?= primex_console_h($uw['status'] ?? '') ?></span></td>
                            <td data-label="Date" class="mono"><?= primex_console_h(substr((string)($uw['created_at'] ?? ''), 0, 16)) ?></td>
                            <td data-label="Action">
                              <form class="inline-form" method="post" action="/console?page=data#data-control" onsubmit="return confirm('Delete this single withdrawal record?');">
                                <input type="hidden" name="action" value="delete_single_record">
                                <input type="hidden" name="record_type" value="withdrawal">
                                <input type="hidden" name="record_id" value="<?= primex_console_h($uw['id'] ?? '') ?>">
                                <input type="hidden" name="csrf_token" value="<?= primex_console_h($csrfCookie) ?>">
                                <input type="hidden" name="data_tab" value="users">
                                <input type="hidden" name="inspect_user" value="<?= primex_console_h($ipId) ?>">
                                <input type="hidden" name="user_q" value="<?= primex_console_h($userQuery) ?>">
                                <button type="submit" class="btn btn-danger-outline btn-xs">Delete</button>
                              </form>
                            </td>
                          </tr>
                        <?php endforeach; ?>
                      </tbody>
                    </table>
                  </div>
                <?php endif; ?>
              </div>

              <!-- User KYC Submissions -->
              <div class="sub-panel">
                <div class="sub-panel-head">
                  <h4>User KYC Submissions (<?= count($ipKyc) ?>)</h4>
                  <?php if (!empty($ipKyc)): ?>
                    <form class="inline-form" method="post" action="/console?page=data#data-control" onsubmit="return confirm('Delete ALL KYC submissions for this user and reset KYC status?');">
                      <input type="hidden" name="action" value="clear_user_category">
                      <input type="hidden" name="target_user_id" value="<?= primex_console_h($ipId) ?>">
                      <input type="hidden" name="user_category" value="kyc">
                      <input type="hidden" name="csrf_token" value="<?= primex_console_h($csrfCookie) ?>">
                      <input type="hidden" name="data_tab" value="users">
                      <input type="hidden" name="inspect_user" value="<?= primex_console_h($ipId) ?>">
                      <input type="hidden" name="user_q" value="<?= primex_console_h($userQuery) ?>">
                      <button type="submit" class="btn btn-danger-outline btn-xs">Clear User KYC</button>
                    </form>
                  <?php endif; ?>
                </div>
                <?php if (empty($ipKyc)): ?>
                  <div class="empty-state" style="padding:14px;">No KYC submissions for this user.</div>
                <?php else: ?>
                  <div class="tbl-wrap" style="max-height:240px;overflow-y:auto;">
                    <table class="data-tbl">
                      <thead><tr><th>Legal Name</th><th>Doc Type</th><th>Status</th><th>Action</th></tr></thead>
                      <tbody>
                        <?php foreach ($ipKyc as $uk): ?>
                          <tr>
                            <td data-label="Legal Name" style="font-weight:700;color:var(--text);"><?= primex_console_h($uk['legal_name'] ?? '') ?></td>
                            <td data-label="Doc Type"><?= primex_console_h($uk['document_type'] ?? '') ?></td>
                            <td data-label="Status"><span class="status-dot st-blue"><i></i><?= primex_console_h($uk['status'] ?? '') ?></span></td>
                            <td data-label="Action">
                              <form class="inline-form" method="post" action="/console?page=data#data-control" onsubmit="return confirm('Delete this single KYC submission?');">
                                <input type="hidden" name="action" value="delete_single_record">
                                <input type="hidden" name="record_type" value="kyc">
                                <input type="hidden" name="record_id" value="<?= primex_console_h($uk['id'] ?? '') ?>">
                                <input type="hidden" name="csrf_token" value="<?= primex_console_h($csrfCookie) ?>">
                                <input type="hidden" name="data_tab" value="users">
                                <input type="hidden" name="inspect_user" value="<?= primex_console_h($ipId) ?>">
                                <input type="hidden" name="user_q" value="<?= primex_console_h($userQuery) ?>">
                                <button type="submit" class="btn btn-danger-outline btn-xs">Delete</button>
                              </form>
                            </td>
                          </tr>
                        <?php endforeach; ?>
                      </tbody>
                    </table>
                  </div>
                <?php endif; ?>
              </div>

              <!-- User Wallets & Ledger -->
              <div class="sub-panel">
                <div class="sub-panel-head">
                  <h4>Wallets &amp; Ledger (<?= count($ipLedger) ?> entries)</h4>
                  <form class="inline-form" method="post" action="/console?page=data#data-control" onsubmit="return confirm('Delete all ledger entries and reset this user\'s wallets to $0.00?');">
                    <input type="hidden" name="action" value="clear_user_category">
                    <input type="hidden" name="target_user_id" value="<?= primex_console_h($ipId) ?>">
                    <input type="hidden" name="user_category" value="wallets_ledger">
                    <input type="hidden" name="csrf_token" value="<?= primex_console_h($csrfCookie) ?>">
                    <input type="hidden" name="data_tab" value="users">
                    <input type="hidden" name="inspect_user" value="<?= primex_console_h($ipId) ?>">
                    <input type="hidden" name="user_q" value="<?= primex_console_h($userQuery) ?>">
                    <button type="submit" class="btn btn-danger-outline btn-xs">Reset Wallets &amp; Ledger</button>
                  </form>
                </div>
                <?php if (!empty($ipWallets)): ?>
                  <div style="display:flex;gap:12px;flex-wrap:wrap;margin-bottom:10px;font-size:12px;font-weight:700;color:var(--accent);">
                    <?php foreach ($ipWallets as $uwRow): ?>
                      <span class="mono"><?= primex_console_h(strtoupper((string)($uwRow['wallet_type'] ?? ''))) ?>: $<?= number_format((float)($uwRow['balance'] ?? 0), 2) ?></span>
                    <?php endforeach; ?>
                  </div>
                <?php endif; ?>
                <?php if (empty($ipLedger)): ?>
                  <div class="empty-state" style="padding:14px;">No ledger entries for this user.</div>
                <?php else: ?>
                  <div class="tbl-wrap" style="max-height:200px;overflow-y:auto;">
                    <table class="data-tbl">
                      <thead><tr><th>Type</th><th>Amount</th><th>Date</th><th>Action</th></tr></thead>
                      <tbody>
                        <?php foreach (array_slice($ipLedger, 0, 50) as $ul): ?>
                          <tr>
                            <td data-label="Type" style="font-weight:700;color:var(--text);"><?= primex_console_h($ul['entry_type'] ?? '') ?></td>
                            <td data-label="Amount" class="num-cell"><?= number_format((float)($ul['amount'] ?? 0), 2) ?> <?= primex_console_h($ul['asset'] ?? 'USDT') ?></td>
                            <td data-label="Date" class="mono"><?= primex_console_h(substr((string)($ul['created_at'] ?? ''), 0, 16)) ?></td>
                            <td data-label="Action">
                              <form class="inline-form" method="post" action="/console?page=data#data-control" onsubmit="return confirm('Delete this single ledger entry?');">
                                <input type="hidden" name="action" value="delete_single_record">
                                <input type="hidden" name="record_type" value="ledger">
                                <input type="hidden" name="record_id" value="<?= primex_console_h((string)($ul['id'] ?? '')) ?>">
                                <input type="hidden" name="csrf_token" value="<?= primex_console_h($csrfCookie) ?>">
                                <input type="hidden" name="data_tab" value="users">
                                <input type="hidden" name="inspect_user" value="<?= primex_console_h($ipId) ?>">
                                <input type="hidden" name="user_q" value="<?= primex_console_h($userQuery) ?>">
                                <button type="submit" class="btn btn-danger-outline btn-xs">Delete</button>
                              </form>
                            </td>
                          </tr>
                        <?php endforeach; ?>
                      </tbody>
                    </table>
                  </div>
                <?php endif; ?>
              </div>

              <!-- User Support Tickets -->
              <div class="sub-panel">
                <div class="sub-panel-head">
                  <h4>Support Tickets (<?= count($ipSupport) ?>)</h4>
                  <?php if (!empty($ipSupport)): ?>
                    <form class="inline-form" method="post" action="/console?page=data#data-control" onsubmit="return confirm('Delete ALL support chats for this user?');">
                      <input type="hidden" name="action" value="clear_user_category">
                      <input type="hidden" name="target_user_id" value="<?= primex_console_h($ipId) ?>">
                      <input type="hidden" name="user_category" value="support">
                      <input type="hidden" name="csrf_token" value="<?= primex_console_h($csrfCookie) ?>">
                      <input type="hidden" name="data_tab" value="users">
                      <input type="hidden" name="inspect_user" value="<?= primex_console_h($ipId) ?>">
                      <input type="hidden" name="user_q" value="<?= primex_console_h($userQuery) ?>">
                      <button type="submit" class="btn btn-danger-outline btn-xs">Clear User Support</button>
                    </form>
                  <?php endif; ?>
                </div>
                <?php if (empty($ipSupport)): ?>
                  <div class="empty-state" style="padding:14px;">No support tickets for this user.</div>
                <?php else: ?>
                  <div class="tbl-wrap" style="max-height:200px;overflow-y:auto;">
                    <table class="data-tbl">
                      <thead><tr><th>Subject</th><th>Status</th><th>Action</th></tr></thead>
                      <tbody>
                        <?php foreach ($ipSupport as $ust): ?>
                          <tr>
                            <td data-label="Subject" style="font-weight:700;color:var(--text);"><?= primex_console_h($ust['subject'] ?? 'Support Ticket') ?></td>
                            <td data-label="Status"><span class="status-dot st-blue"><i></i><?= primex_console_h($ust['status'] ?? '') ?></span></td>
                            <td data-label="Action">
                              <form class="inline-form" method="post" action="/console?page=data#data-control" onsubmit="return confirm('Delete this single support ticket and all messages?');">
                                <input type="hidden" name="action" value="delete_single_record">
                                <input type="hidden" name="record_type" value="support_ticket">
                                <input type="hidden" name="record_id" value="<?= primex_console_h($ust['id'] ?? '') ?>">
                                <input type="hidden" name="csrf_token" value="<?= primex_console_h($csrfCookie) ?>">
                                <input type="hidden" name="data_tab" value="users">
                                <input type="hidden" name="inspect_user" value="<?= primex_console_h($ipId) ?>">
                                <input type="hidden" name="user_q" value="<?= primex_console_h($userQuery) ?>">
                                <button type="submit" class="btn btn-danger-outline btn-xs">Delete</button>
                              </form>
                            </td>
                          </tr>
                        <?php endforeach; ?>
                      </tbody>
                    </table>
                  </div>
                <?php endif; ?>
              </div>

              <!-- User Notifications & Signal Executions -->
              <div class="sub-panel">
                <div class="sub-panel-head">
                  <h4>Notifications (<?= count($ipNotifs) ?>) &amp; Executions (<?= count($ipExecs) ?>)</h4>
                  <?php if (!empty($ipNotifs) || !empty($ipExecs)): ?>
                    <form class="inline-form" method="post" action="/console?page=data#data-control" onsubmit="return confirm('Delete ALL notifications and signal execution records for this user?');">
                      <input type="hidden" name="action" value="clear_user_category">
                      <input type="hidden" name="target_user_id" value="<?= primex_console_h($ipId) ?>">
                      <input type="hidden" name="user_category" value="notifications_executions">
                      <input type="hidden" name="csrf_token" value="<?= primex_console_h($csrfCookie) ?>">
                      <input type="hidden" name="data_tab" value="users">
                      <input type="hidden" name="inspect_user" value="<?= primex_console_h($ipId) ?>">
                      <input type="hidden" name="user_q" value="<?= primex_console_h($userQuery) ?>">
                      <button type="submit" class="btn btn-danger-outline btn-xs">Clear Notifs &amp; Executions</button>
                    </form>
                  <?php endif; ?>
                </div>
                <p style="margin:0;font-size:12.5px;color:var(--muted);">
                  User has <strong><?= count($ipNotifs) ?></strong> notification(s) and <strong><?= count($ipExecs) ?></strong> signal execution confirmation(s). Use the button above to clear both, or click <strong>Clear Entire Data of User</strong> to reset everything at once.
                </p>
              </div>
            </div>
          </section>
        <?php endif; ?>

        <!-- Users Directory & Search -->
        <section class="card">
          <div class="card-head">
            <div>
              <h3>Users Directory &amp; Single-User Data Wipe</h3>
              <p class="card-sub">Search any user to inspect individual records, wipe all their data in one click, or permanently delete their account.</p>
            </div>
            <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
              <form class="filter-bar" method="get" action="/console?page=data#data-control" style="padding:5px 8px;">
                <input type="hidden" name="data_tab" value="users">
                <input type="text" name="user_q" value="<?= primex_console_h($userQuery) ?>" placeholder="Search email, name, UID...">
                <button type="submit" class="btn btn-primary btn-sm">Search</button>
                <?php if ($userQuery !== ''): ?>
                  <a href="/console?data_tab=users#data-control" class="btn btn-sm">Clear</a>
                <?php endif; ?>
              </form>
              <form class="inline-form" method="post" action="/console?page=data#data-control" onsubmit="return confirm('Delete ALL non-admin user accounts and all of their platform data?');">
                <input type="hidden" name="action" value="purge_category">
                <input type="hidden" name="category" value="all_users">
                <input type="hidden" name="csrf_token" value="<?= primex_console_h($csrfCookie) ?>">
                <input type="hidden" name="data_tab" value="users">
                <button type="submit" class="btn btn-danger btn-sm">Delete All Non-Admin Users</button>
              </form>
            </div>
          </div>
          <?php $uList = $dataBrowser['users'] ?? []; ?>
          <?php if (empty($uList)): ?>
            <div class="empty-state">No users found matching your query.</div>
          <?php else: ?>
            <div class="tbl-wrap" style="max-height:540px;overflow-y:auto;">
              <table class="data-tbl">
                <thead>
                  <tr><th>User Email / Name</th><th>Role</th><th>KYC</th><th>Balance</th><th>Activity</th><th>Actions</th></tr>
                </thead>
                <tbody>
                  <?php foreach ($uList as $uRow): ?>
                    <?php
                      $uid = (string)($uRow['id'] ?? '');
                      $uEmail = (string)($uRow['email'] ?? $uid);
                      $uProt = !empty($uRow['is_protected_admin']);
                    ?>
                    <tr>
                      <td data-label="User">
                        <div style="font-weight:700;color:var(--text);word-break:break-all;"><?= primex_console_h($uEmail) ?></div>
                        <div class="mono" style="font-size:11px;color:var(--muted);"><?= primex_console_h($uRow['full_name'] ?: $uid) ?></div>
                      </td>
                      <td data-label="Role">
                        <span class="status-dot <?= $uProt ? 'st-ok' : 'st-blue' ?>"><i></i><?= primex_console_h($uRow['role'] ?? 'USER') ?></span>
                      </td>
                      <td data-label="KYC">
                        <span class="status-dot <?= ($uRow['kyc_status'] ?? '') === 'APPROVED' ? 'st-ok' : 'st-warn' ?>"><i></i><?= primex_console_h($uRow['kyc_status'] ?? 'NOT_SUBMITTED') ?></span>
                      </td>
                      <td data-label="Balance" class="num-cell">$<?= number_format((float)($uRow['wallet_total'] ?? 0), 2) ?></td>
                      <td data-label="Activity" style="font-size:11.5px;white-space:nowrap;">
                        Dep: <strong><?= (int)($uRow['deposit_count'] ?? 0) ?></strong> &middot;
                        WD: <strong><?= (int)($uRow['withdrawal_count'] ?? 0) ?></strong> &middot;
                        KYC: <strong><?= (int)($uRow['kyc_count'] ?? 0) ?></strong>
                      </td>
                      <td data-label="Actions" style="white-space:nowrap;">
                        <a class="btn btn-soft btn-xs" href="/console?page=data&amp;data_tab=users&amp;inspect_user=<?= urlencode($uid) ?><?= $userQuery !== '' ? '&amp;user_q=' . urlencode($userQuery) : '' ?>">Inspect</a>
                        <form class="inline-form" method="post" action="/console?page=data#data-control" onsubmit="return confirm(<?= primex_console_h(json_encode('Clear ALL operational data (deposits, withdrawals, KYC, ledger, support, balances) for ' . $uEmail . '?', JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT)) ?>);">
                          <input type="hidden" name="action" value="clear_user_data">
                          <input type="hidden" name="target_user_id" value="<?= primex_console_h($uid) ?>">
                          <input type="hidden" name="csrf_token" value="<?= primex_console_h($csrfCookie) ?>">
                          <input type="hidden" name="data_tab" value="users">
                          <input type="hidden" name="user_q" value="<?= primex_console_h($userQuery) ?>">
                          <button type="submit" class="btn btn-danger-outline btn-xs">Clear Data</button>
                        </form>
                        <?php if (!$uProt): ?>
                          <form class="inline-form" method="post" action="/console?page=data#data-control" onsubmit="return confirm(<?= primex_console_h(json_encode('PERMANENTLY DELETE user ' . $uEmail . ' and all their records?', JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT)) ?>);">
                            <input type="hidden" name="action" value="delete_user_account">
                            <input type="hidden" name="target_user_id" value="<?= primex_console_h($uid) ?>">
                            <input type="hidden" name="csrf_token" value="<?= primex_console_h($csrfCookie) ?>">
                            <input type="hidden" name="data_tab" value="users">
                            <input type="hidden" name="user_q" value="<?= primex_console_h($userQuery) ?>">
                            <button type="submit" class="btn btn-danger btn-xs">Delete User</button>
                          </form>
                        <?php endif; ?>
                      </td>
                    </tr>
                  <?php endforeach; ?>
                </tbody>
              </table>
            </div>
          <?php endif; ?>
        </section>
      <?php endif; ?>

      <?php if ($dataTab === 'deposits'): ?>
        <section class="card">
          <div class="card-head">
            <div>
              <h3>Deposits &middot; One-by-One &amp; Bulk Clear</h3>
              <p class="card-sub">Delete any single deposit entry or wipe all deposit records across the platform.</p>
            </div>
            <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
              <input type="search" class="table-search" placeholder="Filter deposits..." oninput="filterConsoleTable('console-deposits-tbl', this.value)">
              <form class="inline-form" method="post" action="/console?page=data#data-control" onsubmit="return confirm('Delete ALL deposit records across the entire platform?');">
                <input type="hidden" name="action" value="purge_category">
                <input type="hidden" name="category" value="all_deposits">
                <input type="hidden" name="csrf_token" value="<?= primex_console_h($csrfCookie) ?>">
                <input type="hidden" name="data_tab" value="deposits">
                <button type="submit" class="btn btn-danger btn-sm">Clear All Deposits</button>
              </form>
            </div>
          </div>
          <?php $dList = $dataBrowser['deposits'] ?? []; ?>
          <?php if (empty($dList)): ?>
            <div class="empty-state">No deposit records currently stored.</div>
          <?php else: ?>
            <div class="tbl-wrap" style="max-height:540px;overflow-y:auto;">
              <table class="data-tbl" id="console-deposits-tbl">
                <thead>
                  <tr><th>User</th><th>Asset / Network</th><th>Amount</th><th>Status</th><th>TX Hash / ID</th><th>Created (UTC)</th><th>Action</th></tr>
                </thead>
                <tbody>
                  <?php foreach ($dList as $dRow): ?>
                    <tr>
                      <td data-label="User" style="font-weight:700;color:var(--text);word-break:break-all;"><?= primex_console_h($dRow['user_email'] ?? '') ?></td>
                      <td data-label="Network"><?= primex_console_h(($dRow['asset'] ?? 'USDT') . ' · ' . ($dRow['network'] ?? '')) ?></td>
                      <td data-label="Amount" class="num-cell"><?= number_format((float)($dRow['amount'] ?? 0), 2) ?></td>
                      <td data-label="Status"><span class="status-dot st-blue"><i></i><?= primex_console_h($dRow['status'] ?? '') ?></span></td>
                      <td data-label="TX / ID" class="mono"><?= primex_console_h(substr((string)($dRow['tx_hash'] ?: $dRow['id'] ?? ''), 0, 26)) ?></td>
                      <td data-label="Created" class="mono" style="white-space:nowrap;"><?= primex_console_h(substr((string)($dRow['created_at'] ?? ''), 0, 19)) ?></td>
                      <td data-label="Action">
                        <form class="inline-form" method="post" action="/console?page=data#data-control" onsubmit="return confirm('Delete this single deposit record?');">
                          <input type="hidden" name="action" value="delete_single_record">
                          <input type="hidden" name="record_type" value="deposit">
                          <input type="hidden" name="record_id" value="<?= primex_console_h($dRow['id'] ?? '') ?>">
                          <input type="hidden" name="csrf_token" value="<?= primex_console_h($csrfCookie) ?>">
                          <input type="hidden" name="data_tab" value="deposits">
                          <button type="submit" class="btn btn-danger-outline btn-xs">Delete</button>
                        </form>
                      </td>
                    </tr>
                  <?php endforeach; ?>
                </tbody>
              </table>
            </div>
          <?php endif; ?>
        </section>
      <?php endif; ?>

      <?php if ($dataTab === 'withdrawals'): ?>
        <section class="card">
          <div class="card-head">
            <div>
              <h3>Withdrawals &middot; One-by-One &amp; Bulk Clear</h3>
              <p class="card-sub">Delete any single withdrawal entry or clear all withdrawal records across the platform.</p>
            </div>
            <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
              <input type="search" class="table-search" placeholder="Filter withdrawals..." oninput="filterConsoleTable('console-withdrawals-tbl', this.value)">
              <form class="inline-form" method="post" action="/console?page=data#data-control" onsubmit="return confirm('Delete ALL withdrawal records across the entire platform?');">
                <input type="hidden" name="action" value="purge_category">
                <input type="hidden" name="category" value="all_withdrawals">
                <input type="hidden" name="csrf_token" value="<?= primex_console_h($csrfCookie) ?>">
                <input type="hidden" name="data_tab" value="withdrawals">
                <button type="submit" class="btn btn-danger btn-sm">Clear All Withdrawals</button>
              </form>
            </div>
          </div>
          <?php $wList = $dataBrowser['withdrawals'] ?? []; ?>
          <?php if (empty($wList)): ?>
            <div class="empty-state">No withdrawal records currently stored.</div>
          <?php else: ?>
            <div class="tbl-wrap" style="max-height:540px;overflow-y:auto;">
              <table class="data-tbl" id="console-withdrawals-tbl">
                <thead>
                  <tr><th>User</th><th>Asset / Network</th><th>Amount</th><th>Status</th><th>Destination</th><th>Created (UTC)</th><th>Action</th></tr>
                </thead>
                <tbody>
                  <?php foreach ($wList as $wRow): ?>
                    <tr>
                      <td data-label="User" style="font-weight:700;color:var(--text);word-break:break-all;"><?= primex_console_h($wRow['user_email'] ?? '') ?></td>
                      <td data-label="Network"><?= primex_console_h(($wRow['asset'] ?? 'USDT') . ' · ' . ($wRow['network'] ?? '')) ?></td>
                      <td data-label="Amount" class="num-cell"><?= number_format((float)($wRow['amount'] ?? 0), 2) ?></td>
                      <td data-label="Status"><span class="status-dot st-warn"><i></i><?= primex_console_h($wRow['status'] ?? '') ?></span></td>
                      <td data-label="Destination" class="mono"><?= primex_console_h(substr((string)($wRow['destination_address'] ?? ''), 0, 24)) ?></td>
                      <td data-label="Created" class="mono" style="white-space:nowrap;"><?= primex_console_h(substr((string)($wRow['created_at'] ?? ''), 0, 19)) ?></td>
                      <td data-label="Action">
                        <form class="inline-form" method="post" action="/console?page=data#data-control" onsubmit="return confirm('Delete this single withdrawal record?');">
                          <input type="hidden" name="action" value="delete_single_record">
                          <input type="hidden" name="record_type" value="withdrawal">
                          <input type="hidden" name="record_id" value="<?= primex_console_h($wRow['id'] ?? '') ?>">
                          <input type="hidden" name="csrf_token" value="<?= primex_console_h($csrfCookie) ?>">
                          <input type="hidden" name="data_tab" value="withdrawals">
                          <button type="submit" class="btn btn-danger-outline btn-xs">Delete</button>
                        </form>
                      </td>
                    </tr>
                  <?php endforeach; ?>
                </tbody>
              </table>
            </div>
          <?php endif; ?>
        </section>
      <?php endif; ?>

      <?php if ($dataTab === 'kyc'): ?>
        <section class="card">
          <div class="card-head">
            <div>
              <h3>KYC Submissions &middot; One-by-One &amp; Bulk Clear</h3>
              <p class="card-sub">Delete any single KYC verification record (auto-syncing that user's KYC status) or clear all KYC records.</p>
            </div>
            <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
              <input type="search" class="table-search" placeholder="Filter KYC records..." oninput="filterConsoleTable('console-kyc-tbl', this.value)">
              <form class="inline-form" method="post" action="/console?page=data#data-control" onsubmit="return confirm('Delete ALL KYC submissions and reset non-admin user KYC statuses?');">
                <input type="hidden" name="action" value="purge_category">
                <input type="hidden" name="category" value="all_kyc">
                <input type="hidden" name="csrf_token" value="<?= primex_console_h($csrfCookie) ?>">
                <input type="hidden" name="data_tab" value="kyc">
                <button type="submit" class="btn btn-danger btn-sm">Clear All KYC</button>
              </form>
            </div>
          </div>
          <?php $kList = $dataBrowser['kyc'] ?? []; ?>
          <?php if (empty($kList)): ?>
            <div class="empty-state">No KYC submissions currently stored.</div>
          <?php else: ?>
            <div class="tbl-wrap" style="max-height:540px;overflow-y:auto;">
              <table class="data-tbl" id="console-kyc-tbl">
                <thead>
                  <tr><th>User</th><th>Legal Name</th><th>Country / Doc</th><th>Status</th><th>Created (UTC)</th><th>Action</th></tr>
                </thead>
                <tbody>
                  <?php foreach ($kList as $kRow): ?>
                    <tr>
                      <td data-label="User" style="font-weight:700;color:var(--text);word-break:break-all;"><?= primex_console_h($kRow['user_email'] ?? '') ?></td>
                      <td data-label="Legal Name"><?= primex_console_h($kRow['legal_name'] ?? '') ?></td>
                      <td data-label="Document"><?= primex_console_h(($kRow['country'] ?? '') . ' · ' . ($kRow['document_type'] ?? '')) ?></td>
                      <td data-label="Status"><span class="status-dot st-blue"><i></i><?= primex_console_h($kRow['status'] ?? '') ?></span></td>
                      <td data-label="Created" class="mono" style="white-space:nowrap;"><?= primex_console_h(substr((string)($kRow['created_at'] ?? ''), 0, 19)) ?></td>
                      <td data-label="Action">
                        <form class="inline-form" method="post" action="/console?page=data#data-control" onsubmit="return confirm('Delete this single KYC submission?');">
                          <input type="hidden" name="action" value="delete_single_record">
                          <input type="hidden" name="record_type" value="kyc">
                          <input type="hidden" name="record_id" value="<?= primex_console_h($kRow['id'] ?? '') ?>">
                          <input type="hidden" name="csrf_token" value="<?= primex_console_h($csrfCookie) ?>">
                          <input type="hidden" name="data_tab" value="kyc">
                          <button type="submit" class="btn btn-danger-outline btn-xs">Delete</button>
                        </form>
                      </td>
                    </tr>
                  <?php endforeach; ?>
                </tbody>
              </table>
            </div>
          <?php endif; ?>
        </section>
      <?php endif; ?>

      <?php if ($dataTab === 'signals'): ?>
        <section class="card">
          <div class="card-head">
            <div>
              <h3>Trading Signals &amp; History &middot; One-by-One &amp; Bulk Clear</h3>
              <p class="card-sub">Delete any single live or archived signal (plus its executions &amp; snapshots) or clear all signals.</p>
            </div>
            <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
              <input type="search" class="table-search" placeholder="Filter signals..." oninput="filterConsoleTable('console-signals-tbl', this.value)">
              <form class="inline-form" method="post" action="/console?page=data#data-control" onsubmit="return confirm('Delete ALL trading signals, archived history, and user signal executions?');">
                <input type="hidden" name="action" value="purge_category">
                <input type="hidden" name="category" value="all_signals">
                <input type="hidden" name="csrf_token" value="<?= primex_console_h($csrfCookie) ?>">
                <input type="hidden" name="data_tab" value="signals">
                <button type="submit" class="btn btn-danger btn-sm">Clear All Signals</button>
              </form>
            </div>
          </div>
          <?php $sList = $dataBrowser['signals'] ?? []; ?>
          <?php if (empty($sList)): ?>
            <div class="empty-state">No live or archived signals currently stored.</div>
          <?php else: ?>
            <div class="tbl-wrap" style="max-height:540px;overflow-y:auto;">
              <table class="data-tbl" id="console-signals-tbl">
                <thead>
                  <tr><th>Signal ID</th><th>Symbol / Side</th><th>ROI %</th><th>Status</th><th>Source</th><th>Created (UTC)</th><th>Action</th></tr>
                </thead>
                <tbody>
                  <?php foreach ($sList as $sRow): ?>
                    <tr>
                      <td data-label="Signal ID" class="mono"><?= primex_console_h($sRow['id'] ?? '') ?></td>
                      <td data-label="Pair / Side" style="font-weight:700;color:var(--text);"><?= primex_console_h(($sRow['symbol'] ?? '') . ' · ' . ($sRow['direction'] ?? '')) ?></td>
                      <td data-label="ROI %" class="num-cell"><?= number_format((float)($sRow['profit_percentage'] ?? 0), 2) ?>%</td>
                      <td data-label="Status"><span class="status-dot st-blue"><i></i><?= primex_console_h($sRow['status'] ?? '') ?></span></td>
                      <td data-label="Source"><span class="status-dot st-warn"><i></i><?= primex_console_h($sRow['_source'] ?? 'LIVE') ?></span></td>
                      <td data-label="Created" class="mono" style="white-space:nowrap;"><?= primex_console_h(substr((string)($sRow['created_at'] ?? ''), 0, 19)) ?></td>
                      <td data-label="Action">
                        <form class="inline-form" method="post" action="/console?page=data#data-control" onsubmit="return confirm('Delete this signal and all associated execution records?');">
                          <input type="hidden" name="action" value="delete_single_record">
                          <input type="hidden" name="record_type" value="signal">
                          <input type="hidden" name="record_id" value="<?= primex_console_h($sRow['id'] ?? '') ?>">
                          <input type="hidden" name="csrf_token" value="<?= primex_console_h($csrfCookie) ?>">
                          <input type="hidden" name="data_tab" value="signals">
                          <button type="submit" class="btn btn-danger-outline btn-xs">Delete</button>
                        </form>
                      </td>
                    </tr>
                  <?php endforeach; ?>
                </tbody>
              </table>
            </div>
          <?php endif; ?>
        </section>
      <?php endif; ?>

      <?php if ($dataTab === 'support'): ?>
        <section class="card">
          <div class="card-head">
            <div>
              <h3>Support Chats &amp; Tickets &middot; One-by-One &amp; Bulk Clear</h3>
              <p class="card-sub">Delete any individual support conversation or clear every support ticket and message.</p>
            </div>
            <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
              <input type="search" class="table-search" placeholder="Filter tickets..." oninput="filterConsoleTable('console-support-tbl', this.value)">
              <form class="inline-form" method="post" action="/console?page=data#data-control" onsubmit="return confirm('Delete ALL support tickets and chat messages across the platform?');">
                <input type="hidden" name="action" value="purge_category">
                <input type="hidden" name="category" value="all_support">
                <input type="hidden" name="csrf_token" value="<?= primex_console_h($csrfCookie) ?>">
                <input type="hidden" name="data_tab" value="support">
                <button type="submit" class="btn btn-danger btn-sm">Clear All Support</button>
              </form>
            </div>
          </div>
          <?php $stList = $dataBrowser['support'] ?? []; ?>
          <?php if (empty($stList)): ?>
            <div class="empty-state">No support tickets currently stored.</div>
          <?php else: ?>
            <div class="tbl-wrap" style="max-height:540px;overflow-y:auto;">
              <table class="data-tbl" id="console-support-tbl">
                <thead>
                  <tr><th>User</th><th>Subject</th><th>Priority</th><th>Status</th><th>Updated (UTC)</th><th>Action</th></tr>
                </thead>
                <tbody>
                  <?php foreach ($stList as $stRow): ?>
                    <tr>
                      <td data-label="User" style="font-weight:700;color:var(--text);word-break:break-all;"><?= primex_console_h($stRow['user_email'] ?? '') ?></td>
                      <td data-label="Subject"><?= primex_console_h($stRow['subject'] ?? '') ?></td>
                      <td data-label="Priority"><?= primex_console_h($stRow['priority'] ?? 'MEDIUM') ?></td>
                      <td data-label="Status"><span class="status-dot st-blue"><i></i><?= primex_console_h($stRow['status'] ?? '') ?></span></td>
                      <td data-label="Updated" class="mono" style="white-space:nowrap;"><?= primex_console_h(substr((string)($stRow['updated_at'] ?: $stRow['created_at'] ?? ''), 0, 19)) ?></td>
                      <td data-label="Action">
                        <form class="inline-form" method="post" action="/console?page=data#data-control" onsubmit="return confirm('Delete this single support ticket and its messages?');">
                          <input type="hidden" name="action" value="delete_single_record">
                          <input type="hidden" name="record_type" value="support_ticket">
                          <input type="hidden" name="record_id" value="<?= primex_console_h($stRow['id'] ?? '') ?>">
                          <input type="hidden" name="csrf_token" value="<?= primex_console_h($csrfCookie) ?>">
                          <input type="hidden" name="data_tab" value="support">
                          <button type="submit" class="btn btn-danger-outline btn-xs">Delete</button>
                        </form>
                      </td>
                    </tr>
                  <?php endforeach; ?>
                </tbody>
              </table>
            </div>
          <?php endif; ?>
        </section>
      <?php endif; ?>
    </section>
    <?php endif; ?>
  </main>

  <script>
    function toggleSmtpPassword() {
      var input = document.getElementById('smtp-pass');
      var btn = document.getElementById('btn-toggle-smtp-pass');
      var txt = document.getElementById('txt-toggle-smtp-pass');
      var eyeOpen = document.getElementById('icon-eye-open');
      var eyeClosed = document.getElementById('icon-eye-closed');
      if (!input || !btn) return;
      var show = input.type === 'password';
      input.type = show ? 'text' : 'password';
      btn.setAttribute('aria-pressed', show ? 'true' : 'false');
      btn.setAttribute('aria-label', show ? 'Hide SMTP password' : 'Show SMTP password');
      if (txt) txt.textContent = show ? 'Hide' : 'Show';
      if (eyeOpen) eyeOpen.style.display = show ? 'none' : 'inline';
      if (eyeClosed) eyeClosed.style.display = show ? 'inline' : 'none';
    }

    function applySmtpPreset(enc, port) {
      var hostEl = document.getElementById('smtp-host');
      var encEl = document.getElementById('smtp-enc');
      var portEl = document.getElementById('smtp-port');
      if (hostEl && !hostEl.value.trim()) hostEl.value = 'smtp.hostinger.com';
      if (encEl) encEl.value = enc;
      if (portEl) portEl.value = String(port);
    }

    function syncPortWithEncryption(enc) {
      var portEl = document.getElementById('smtp-port');
      if (!portEl) return;
      if (enc === 'ssl' && (portEl.value === '587' || !portEl.value)) portEl.value = '465';
      if (enc === 'tls' && (portEl.value === '465' || !portEl.value)) portEl.value = '587';
    }

    function filterConsoleTable(tableId, q) {
      var tbl = document.getElementById(tableId);
      if (!tbl) return;
      var needle = String(q || '').toLowerCase().trim();
      var rows = tbl.querySelectorAll('tbody tr');
      for (var i = 0; i < rows.length; i++) {
        var txt = (rows[i].textContent || '').toLowerCase();
        rows[i].style.display = (!needle || txt.indexOf(needle) !== -1) ? '' : 'none';
      }
    }

    function switchSmtpReportPeriod(period) {
      var tabs = document.querySelectorAll('.period-tab[data-period]');
      for (var i = 0; i < tabs.length; i++) {
        var isMatch = tabs[i].getAttribute('data-period') === period;
        tabs[i].classList.toggle('active', isMatch);
      }
      var panels = document.querySelectorAll('.period-panel');
      for (var j = 0; j < panels.length; j++) {
        panels[j].classList.toggle('active', panels[j].id === ('smtp-period-' + period));
      }
    }

    function inspectSmtpPeriodBar(gEl) {
      var box = document.getElementById('smtp-chart-inspector');
      if (!box || !gEl) return;
      var label = gEl.getAttribute('data-period-label') || '';
      var sent = gEl.getAttribute('data-sent') || '0';
      var failed = gEl.getAttribute('data-failed') || '0';
      var users = gEl.getAttribute('data-users') || '0';
      var rate = gEl.getAttribute('data-rate') || '100.0';
      while (box.firstChild) box.removeChild(box.firstChild);

      var left = document.createElement('span');
      left.style.fontWeight = '800';
      left.style.color = '#0F172A';
      left.textContent = label + ' — ';

      var sentSpan = document.createElement('span');
      sentSpan.className = 'mono';
      sentSpan.style.color = '#059669';
      sentSpan.textContent = sent + ' sent';

      var sep1 = document.createTextNode(' · ');
      var failSpan = document.createElement('span');
      failSpan.className = 'mono';
      failSpan.style.color = Number(failed) > 0 ? '#DC2626' : '#64748B';
      failSpan.textContent = failed + ' failed';

      var sep2 = document.createTextNode(' · ' + users + ' unique users');
      left.appendChild(sentSpan);
      left.appendChild(sep1);
      left.appendChild(failSpan);
      left.appendChild(sep2);

      var right = document.createElement('span');
      right.className = 'mono';
      right.style.fontWeight = '700';
      right.style.color = '#2563EB';
      right.textContent = 'Delivery Rate: ' + rate + '%';

      box.appendChild(left);
      box.appendChild(right);
    }

    function syncSingleDefaultMode(isEnabled) {
      var banner = document.getElementById('single-default-banner');
      var pill = document.getElementById('single-default-state-pill');
      var badge = document.getElementById('sender-mode-badge');
      var defInput = document.getElementById('single-default-email');
      var items = document.querySelectorAll('#purpose-sender-grid .sender-item');
      var inputs = document.querySelectorAll('#purpose-sender-grid .sender-purpose-input');
      var tags = document.querySelectorAll('#purpose-sender-grid .sender-bucket-tag');

      if (banner) banner.classList.toggle('is-active', !!isEnabled);
      if (defInput) defInput.required = !!isEnabled;
      if (pill) {
        pill.textContent = isEnabled ? 'ACTIVE · OTHERS DISABLED' : 'OFF';
        pill.style.background = isEnabled ? '#D1FAE5' : '#E2E8F0';
        pill.style.color = isEnabled ? '#065F46' : '#475569';
      }
      if (badge) {
        badge.className = 'status-dot ' + (isEnabled ? 'st-ok' : 'st-blue');
        while (badge.firstChild) badge.removeChild(badge.firstChild);
        badge.appendChild(document.createElement('i'));
        badge.appendChild(document.createTextNode(isEnabled ? 'Single Default Active' : '8 Email Categories'));
      }
      for (var i = 0; i < items.length; i++) {
        items[i].classList.toggle('is-disabled', !!isEnabled);
      }
      for (var j = 0; j < inputs.length; j++) {
        inputs[j].disabled = !!isEnabled;
      }
      for (var k = 0; k < tags.length; k++) {
        var orig = tags[k].getAttribute('data-bucket') || '';
        tags[k].textContent = isEnabled ? 'DISABLED' : orig;
        tags[k].style.color = isEnabled ? 'var(--muted)' : 'var(--accent)';
      }
    }
  </script>
</body>
</html>
