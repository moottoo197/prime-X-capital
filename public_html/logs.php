<?php
/**
 * PRIME X CAPITAL - Restricted Server Logs & Telemetry Console (/logs)
 * Strictly inaccessible to standard users and never linked from the user dashboard.
 */

declare(strict_types=1);

define('PRIMEX_LOGS_WEB_ENTRY', true);

require_once __DIR__ . '/api/bootstrap.php';

$serverLogsFallback = dirname(__DIR__) . '/server/logs.php';
if (!function_exists('primex_fetch_combined_logs') && is_file($serverLogsFallback)) {
    require_once $serverLogsFallback;
}

$isJsonFormat = (strtolower(trim((string)($_GET['format'] ?? ''))) === 'json');

if (!headers_sent()) {
    header('X-Robots-Tag: noindex, nofollow');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0, proxy-revalidate');
    header('Pragma: no-cache');
    header('Expires: 0');
    header('Content-Type: ' . ($isJsonFormat ? 'application/json; charset=utf-8' : 'text/html; charset=utf-8'));
}

function primex_logs_h($value): string {
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function primex_logs_verify_csrf(string $csrfCookie): bool {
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
                'LOGS_UNAUTHORIZED_USER_ATTEMPT',
                'Blocked non-admin user access to /logs console',
                ['role' => $userRole, 'is_active' => $userActive],
                'SECURITY',
                (string)($currentUser['id'] ?? ''),
                (string)($currentUser['email'] ?? '')
            );
        }
        http_response_code(403);
        if ($isJsonFormat) {
            echo json_encode([
                'success' => false,
                'error_code' => 'FORBIDDEN',
                'message' => 'Access denied. Administrator privileges are required to view server logs.'
            ], JSON_UNESCAPED_SLASHES);
            exit();
        }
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
    h1{margin:0 0 8px;font-size:20px;font-weight:800;color:#B91C1C}
    p{margin:0 0 20px;font-size:13.5px;color:#475569;line-height:1.55}
    .btn{display:inline-flex;align-items:center;justify-content:center;min-height:44px;padding:0 20px;border-radius:10px;background:#2563EB;color:#FFFFFF;font-size:13.5px;font-weight:700;text-decoration:none}
  </style>
</head>
<body>
  <main class="panel">
    <h1>403 · Restricted Access</h1>
    <p>This security telemetry console is restricted to authorized platform administrators only.</p>
    <a class="btn" href="/">Return to Platform</a>
  </main>
</body>
</html><?php
        exit();
    }
}

// Handle unauthenticated visitors: show admin-only gate (or 401 JSON).
$authError = '';
if ($currentUser === null) {
    if ($isJsonFormat) {
        http_response_code(401);
        echo json_encode(['success' => false, 'error_code' => 'UNAUTHORIZED', 'message' => 'Administrator authentication required.'], JSON_UNESCAPED_SLASHES);
        exit();
    }

    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && ($_POST['action'] ?? '') === 'admin_login') {
        if (!primex_logs_verify_csrf($csrfCookie)) {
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
                            'LOGS_LOGIN_DENIED',
                            'Denied login attempt on /logs console',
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
                            'LOGS_ADMIN_LOGIN',
                            'Administrator authenticated on /logs console',
                            ['role' => $profileRole],
                            'INFO',
                            (string)$userProfile['id'],
                            $email
                        );
                    }
                    header('Location: /logs', true, 303);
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
  <title>Server Logs · Administrator Sign In · PRIME X CAPITAL</title>
  <link rel="icon" type="image/webp" href="/assets/aistudio/primex-mark_326fd678.webp">
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@500;600;700;800&display=swap" rel="stylesheet">
  <style>
    *{box-sizing:border-box}
    body{margin:0;min-height:100vh;display:grid;place-items:center;padding:20px;background:radial-gradient(circle at top right, rgba(37,99,235,.08), transparent 46%), #F5F7FB;color:#0F172A;font-family:"Plus Jakarta Sans",system-ui,-apple-system,sans-serif}
    .panel{width:min(100%,440px);background:#FFFFFF;border:1px solid #E2E8F0;border-radius:20px;padding:30px 26px;box-shadow:0 20px 44px rgba(15,23,42,.07)}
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
        <div class="brand-sub">Security &amp; Audit Telemetry</div>
      </div>
    </div>
    <h1>Administrator Sign In</h1>
    <p class="desc">Sign in with an authorized administrator account to inspect real-time system, audit, and security logs.</p>
    <?php if ($authError !== ''): ?>
      <div class="err"><?php echo primex_logs_h($authError); ?></div>
    <?php endif; ?>
    <form method="POST" action="/logs" autocomplete="on">
      <input type="hidden" name="action" value="admin_login">
      <input type="hidden" name="csrf_token" value="<?php echo primex_logs_h($csrfCookie); ?>">
      <label for="log-admin-email">Administrator Email</label>
      <input id="log-admin-email" type="email" name="email" required placeholder="admin@prime-x-capital.com" autocomplete="username">
      <label for="log-admin-pass">Password</label>
      <div class="pw-wrap">
        <input id="log-admin-pass" type="password" name="password" required placeholder="Enter password" autocomplete="current-password">
        <button type="button" class="eye-btn" onclick="toggleLogPw('log-admin-pass', this)" aria-label="Show password">
          <svg width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>
        </button>
      </div>
      <button type="submit" class="submit-btn">Open Telemetry Console</button>
    </form>
  </main>
  <script>
    function toggleLogPw(id, btn) {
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

// Authenticated Administrator from here onward.
$flashMessage = '';
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    if (!primex_logs_verify_csrf($csrfCookie)) {
        http_response_code(403);
        $flashMessage = 'Security token mismatch. Action rejected.';
    } else {
        $action = (string)($_POST['action'] ?? '');
        if ($action === 'clear_file_logs') {
            if (function_exists('primex_clear_file_logs')) {
                primex_clear_file_logs();
            }
            if (function_exists('primex_write_log')) {
                primex_write_log(
                    'SYSTEM',
                    'LOGS_CLEARED',
                    'Server file logs cleared by administrator',
                    [],
                    'WARNING',
                    (string)($currentUser['id'] ?? ''),
                    (string)($currentUser['email'] ?? '')
                );
            }
            header('Location: /logs?cleared=1', true, 303);
            exit();
        }
        if ($action === 'logout') {
            $token = extractBearerToken();
            if ($token) {
                primex_delete_session_by_token($token);
            }
            if (!headers_sent()) {
                setcookie('alphavest_session', '', [
                    'expires' => time() - 3600,
                    'path' => '/',
                    'httponly' => true,
                    'samesite' => 'Lax',
                    'secure' => isHttpsRequest()
                ]);
            }
            header('Location: /logs', true, 303);
            exit();
        }
    }
}

$levelFilter = strtoupper(trim((string)($_GET['level'] ?? 'ALL')));
$allowedLevels = ['ALL', 'INFO', 'WARNING', 'ERROR', 'SECURITY', 'AUTH', 'ADMIN_AUDIT', 'USER_ACCOUNT', 'WALLET_DEPOSIT', 'WALLET_WITHDRAW'];
if (!in_array($levelFilter, $allowedLevels, true)) {
    $levelFilter = 'ALL';
}
$searchQuery = trim((string)($_GET['q'] ?? ''));
$limit = max(25, min(500, (int)($_GET['limit'] ?? 200)));

$logs = function_exists('primex_fetch_combined_logs')
    ? primex_fetch_combined_logs($supabase, $limit, $levelFilter, $searchQuery)
    : [];

$serverEngineConnected = function_exists('primex_logs_storage_path');
$filePath = $serverEngineConnected ? primex_logs_storage_path() : '';
$fileBytes = ($filePath !== '' && is_file($filePath)) ? (int)@filesize($filePath) : 0;

if ($isJsonFormat) {
    echo json_encode([
        'success' => true,
        'count' => count($logs),
        'level' => $levelFilter,
        'server_file_bytes' => $fileBytes,
        'logs' => $logs
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    exit();
}

// Compute real telemetry metrics & time-series directly from $logs
$totalShown = count($logs);
$infoCount = 0;
$warnCount = 0;
$errorOnlyCount = 0;
$securityCount = 0;
$fileSourceCount = 0;
$dbSourceCount = 0;
$catCounts = [];
$actorCounts = [];
$hourBuckets = [];

foreach ($logs as $row) {
    $lvl = strtoupper((string)($row['level'] ?? 'INFO'));
    if ($lvl === 'ERROR') {
        $errorOnlyCount++;
    } elseif ($lvl === 'WARNING' || $lvl === 'WARN') {
        $warnCount++;
    } elseif ($lvl === 'SECURITY') {
        $securityCount++;
    } else {
        $infoCount++;
    }

    $src = strtoupper(trim((string)($row['source'] ?? 'SERVER_FILE')));
    if ($src === 'SERVER_FILE') {
        $fileSourceCount++;
    } else {
        $dbSourceCount++;
    }

    $cat = strtoupper(trim((string)($row['category'] ?? 'SYSTEM')));
    if ($cat === '') $cat = 'SYSTEM';
    $catCounts[$cat] = ($catCounts[$cat] ?? 0) + 1;

    $actorRaw = trim((string)($row['actor_email'] ?? ''));
    if ($actorRaw !== '') {
        $actorKey = strtolower($actorRaw);
    } else {
        $ipRaw = trim((string)($row['ip'] ?? ''));
        $actorKey = $ipRaw !== '' ? $ipRaw : 'system';
    }
    if (!isset($actorCounts[$actorKey])) {
        $actorCounts[$actorKey] = ['count' => 0, 'alerts' => 0];
    }
    $actorCounts[$actorKey]['count']++;
    $isAlertLvl = in_array($lvl, ['WARNING', 'WARN', 'ERROR', 'SECURITY'], true);
    if ($isAlertLvl) {
        $actorCounts[$actorKey]['alerts']++;
    }

    $tsRaw = trim((string)($row['ts'] ?? ''));
    $tsEpoch = $tsRaw !== '' ? strtotime($tsRaw) : false;
    if ($tsEpoch !== false) {
        $bucketKey = gmdate('Y-m-d H:00', $tsEpoch);
        if (!isset($hourBuckets[$bucketKey])) {
            $hourBuckets[$bucketKey] = [
                'label' => gmdate('H:00', $tsEpoch),
                'date_label' => gmdate('M d H:00', $tsEpoch),
                'total' => 0,
                'alerts' => 0,
                'ts' => $tsEpoch,
            ];
        }
        $hourBuckets[$bucketKey]['total']++;
        if ($isAlertLvl) {
            $hourBuckets[$bucketKey]['alerts']++;
        }
    }
}

$errorCount = $warnCount + $errorOnlyCount;
$healthPct = $totalShown > 0
    ? round(max(0, (($totalShown - $errorCount) / $totalShown) * 100), 1)
    : 100.0;
$uniqueActorCount = count($actorCounts);
uasort($actorCounts, static function ($a, $b) {
    if ($b['count'] !== $a['count']) {
        return $b['count'] <=> $a['count'];
    }
    return $b['alerts'] <=> $a['alerts'];
});
$topActors = array_slice($actorCounts, 0, 4, true);

arsort($catCounts);
$topCategories = array_slice($catCounts, 0, 5, true);

ksort($hourBuckets);
$timelineSeries = array_slice(array_values($hourBuckets), -14);
$maxBucketTotal = 1;
foreach ($timelineSeries as $tb) {
    if ($tb['total'] > $maxBucketTotal) {
        $maxBucketTotal = $tb['total'];
    }
}

if (!empty($_GET['cleared'])) {
    $flashMessage = 'Local server log file has been cleared. Database audit trail remains preserved.';
}
?><!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <meta name="robots" content="noindex,nofollow">
  <title>Server &amp; Security Logs · PRIME X CAPITAL</title>
  <link rel="icon" type="image/webp" href="/assets/aistudio/primex-mark_326fd678.webp">
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=JetBrains+Mono:wght@500;600;700&family=Plus+Jakarta+Sans:wght@500;600;700;800&display=swap" rel="stylesheet">
  <style>
    :root{
      --bg:#F5F7FB;
      --surface:#FFFFFF;
      --surface-alt:#F8FAFC;
      --text:#0F172A;
      --text-sec:#334155;
      --muted:#64748B;
      --border:#E2E8F0;
      --border-strong:#CBD5E1;
      --accent:#2563EB;
      --accent-hover:#1D4ED8;
      --accent-soft:#EFF6FF;
      --emerald:#059669;
      --emerald-soft:#ECFDF5;
      --amber:#D97706;
      --amber-soft:#FFFBEB;
      --red:#DC2626;
      --red-soft:#FEF2F2;
      --violet:#6D28D9;
      --violet-soft:#F5F3FF;
      --radius:14px;
    }
    *{box-sizing:border-box}
    html,body{
      margin:0;padding:0;max-width:100%;overflow-x:hidden;
      background:var(--bg);color:var(--text);
      font-family:"Plus Jakarta Sans",system-ui,-apple-system,sans-serif;
      -webkit-font-smoothing:antialiased;line-height:1.45;
    }
    .mono{font-family:"JetBrains Mono",ui-monospace,SFMono-Regular,Menlo,monospace;font-variant-numeric:tabular-nums}

    /* Sticky Compact Topbar (<= 15% mobile height) */
    .topbar{
      position:sticky;top:0;z-index:40;
      background:rgba(255,255,255,.94);backdrop-filter:blur(12px);
      border-bottom:1px solid var(--border);
    }
    .topbar-inner{
      max-width:1360px;margin:0 auto;padding:10px 18px;
      display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;
    }
    .brand{display:flex;align-items:center;gap:11px;min-width:0}
    .brand img{width:36px;height:36px;border-radius:10px;border:1px solid var(--border);background:#FFF;padding:3px;object-fit:contain;flex-shrink:0}
    .brand-title{margin:0;font-size:15.5px;font-weight:800;letter-spacing:-.01em;color:var(--text)}
    .brand-meta{margin:2px 0 0;font-size:11.5px;font-weight:600;color:var(--muted);white-space:nowrap;overflow:hidden;text-overflow:ellipsis;max-width:560px}
    .top-actions{display:flex;align-items:center;gap:8px;flex-wrap:wrap}

    .btn{
      display:inline-flex;align-items:center;justify-content:center;gap:6px;
      min-height:40px;padding:0 14px;border-radius:10px;
      border:1px solid var(--border-strong);background:#FFFFFF;color:var(--text);
      font-size:13px;font-weight:700;font-family:inherit;text-decoration:none;cursor:pointer;
      transition:background .15s, border-color .15s, transform .12s;
    }
    .btn:hover{background:var(--surface-alt);border-color:#94A3B8}
    .btn:active{transform:translateY(1px)}
    .btn-primary{background:var(--accent);border-color:var(--accent);color:#FFFFFF}
    .btn-primary:hover{background:var(--accent-hover);border-color:var(--accent-hover)}
    .btn-soft{background:var(--accent-soft);border-color:#BFDBFE;color:var(--accent)}
    .btn-soft:hover{background:#DBEAFE}
    .btn-danger{background:var(--red-soft);border-color:#FECACA;color:var(--red)}
    .btn-danger:hover{background:#FEE2E2;border-color:#FCA5A5}
    .btn-sm{min-height:36px;padding:0 12px;font-size:12px}

    .shell{max-width:1360px;margin:0 auto;padding:20px 18px 48px}

    .flash{
      display:flex;align-items:center;gap:10px;padding:12px 16px;border-radius:12px;
      background:var(--accent-soft);border:1px solid #BFDBFE;color:#1E40AF;
      font-size:13px;font-weight:700;margin-bottom:16px;
    }

    /* Metric Strip */
    .kpi-grid{
      display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:14px;margin-bottom:18px;
    }
    .kpi{
      background:var(--surface);border:1px solid var(--border);border-radius:var(--radius);
      padding:16px 18px;
      animation:fadeSlideUp .38s cubic-bezier(.16,1,.3,1) both;
    }
    .kpi:nth-child(2){animation-delay:.04s}
    .kpi:nth-child(3){animation-delay:.08s}
    .kpi:nth-child(4){animation-delay:.12s}
    .kpi-top{display:flex;align-items:center;justify-content:space-between;gap:8px}
    .kpi-label{font-size:11.5px;font-weight:700;text-transform:uppercase;letter-spacing:.05em;color:var(--muted)}
    .kpi-tag{font-size:11px;font-weight:700}
    .kpi-val{margin-top:8px;font-size:26px;font-weight:800;letter-spacing:-.025em;color:var(--text);line-height:1.1}
    .kpi-sub{margin-top:6px;font-size:12px;color:var(--muted);font-weight:500}

    /* Telemetry Visual Grid (Charts) */
    .viz-grid{
      display:grid;grid-template-columns:minmax(0,1.45fr) minmax(0,1fr);gap:16px;margin-bottom:18px;
    }
    .card{
      background:var(--surface);border:1px solid var(--border);border-radius:16px;padding:18px 20px;
      animation:fadeSlideUp .42s cubic-bezier(.16,1,.3,1) both;
    }
    .card-head{
      display:flex;align-items:flex-start;justify-content:space-between;gap:12px;flex-wrap:wrap;
      margin-bottom:14px;
    }
    .card-title{margin:0;font-size:15px;font-weight:800;letter-spacing:-.01em;color:var(--text)}
    .card-sub{margin:3px 0 0;font-size:12px;color:var(--muted)}
    .legend-inline{display:flex;align-items:center;gap:14px;font-size:11.5px;font-weight:600;color:var(--text-sec)}
    .legend-dot{width:8px;height:8px;border-radius:2px;display:inline-block;margin-right:5px}

    /* SVG Charts & Interactive Timeline Inspector */
    .chart-box{width:100%;overflow-x:auto;-webkit-overflow-scrolling:touch}
    .timeline-inspector{
      display:flex;align-items:center;justify-content:space-between;gap:10px;flex-wrap:wrap;
      padding:8px 12px;border-radius:10px;background:var(--surface-alt);border:1px solid var(--border);
      margin-bottom:10px;font-size:12px;color:var(--text-sec);
    }
    .svg-bar{
      transform-box:fill-box;transform-origin:bottom center;
      animation:barGrowY .55s cubic-bezier(.16,1,.3,1) both;
      transition:opacity .15s;
    }
    .svg-bar:hover{opacity:.82}

    /* Stacked Severity Strip & Actors Grid */
    .sev-strip{
      display:flex;height:10px;width:100%;border-radius:999px;overflow:hidden;background:#F1F5F9;margin:8px 0 12px;
    }
    .sev-seg{height:100%;transition:width .45s cubic-bezier(.16,1,.3,1)}
    .cat-list{display:flex;flex-direction:column;gap:9px}
    .cat-row{display:flex;flex-direction:column;gap:4px}
    .cat-row-top{display:flex;align-items:center;justify-content:space-between;font-size:12px;font-weight:700;color:var(--text-sec)}
    .cat-bar-bg{height:6px;border-radius:999px;background:#F1F5F9;overflow:hidden}
    .cat-bar-fill{height:100%;border-radius:999px;background:var(--accent);animation:barGrowX .55s cubic-bezier(.16,1,.3,1) both}
    .actors-strip{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:10px;margin-bottom:16px}
    .actor-chip{
      background:var(--surface);border:1px solid var(--border);border-radius:12px;padding:11px 13px;
      display:flex;flex-direction:column;gap:4px;animation:fadeSlideUp .4s cubic-bezier(.16,1,.3,1) both;
    }
    .actor-name{font-size:12.5px;font-weight:700;color:var(--text);white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
    .actor-meta{font-size:11.5px;color:var(--muted);display:flex;align-items:center;justify-content:space-between;gap:6px}

    /* Filter Bar */
    .filter-shell{
      background:var(--surface);border:1px solid var(--border);border-radius:16px;padding:14px 16px;margin-bottom:16px;
    }
    .quick-tabs{display:flex;align-items:center;gap:6px;overflow-x:auto;-webkit-overflow-scrolling:touch;padding-bottom:2px;margin-bottom:12px}
    .q-tab{
      display:inline-flex;align-items:center;gap:5px;min-height:36px;padding:0 12px;border-radius:9px;
      border:1px solid var(--border);background:var(--surface-alt);color:var(--text-sec);
      font-size:12px;font-weight:700;text-decoration:none;white-space:nowrap;flex-shrink:0;transition:all .15s;
    }
    .q-tab:hover{border-color:var(--accent);color:var(--accent)}
    .q-tab.active{background:var(--accent);border-color:var(--accent);color:#FFFFFF}
    .filters-form{
      display:flex;flex-wrap:wrap;gap:10px;align-items:center;
    }
    .filters-form input,.filters-form select{
      min-height:42px;border:1px solid var(--border-strong);border-radius:10px;padding:0 12px;
      font-size:13.5px;font-family:inherit;background:var(--surface-alt);color:var(--text);outline:none;
    }
    .filters-form input{flex:1 1 240px;min-width:0}
    .filters-form input:focus,.filters-form select:focus{border-color:var(--accent);background:#FFFFFF;box-shadow:0 0 0 3px rgba(37,99,235,.10)}

    /* Logs Stream Table */
    .list-card{background:var(--surface);border:1px solid var(--border);border-radius:16px;overflow:hidden}
    .list-toolbar{
      display:flex;align-items:center;justify-content:space-between;gap:10px;flex-wrap:wrap;
      padding:14px 18px;border-bottom:1px solid var(--border);background:var(--surface-alt);
    }
    .list-toolbar-title{font-size:13.5px;font-weight:800;color:var(--text)}
    .log-table{width:100%;border-collapse:collapse;table-layout:fixed}
    .log-table th{
      background:var(--surface-alt);text-align:left;font-size:11px;font-weight:700;text-transform:uppercase;
      letter-spacing:.05em;color:var(--muted);padding:11px 14px;border-bottom:1px solid var(--border);
    }
    .log-table td{
      padding:13px 14px;border-bottom:1px solid #F1F5F9;font-size:13px;vertical-align:top;word-break:break-word;
    }
    .log-table tbody tr:hover td{background:#FAFBFD}
    .log-table tr:last-child td{border-bottom:none}

    /* Crisp semantic level indicator (text + tiny dot, avoiding pill clutter) */
    .sev-tag{
      display:inline-flex;align-items:center;gap:6px;font-size:11.5px;font-weight:800;letter-spacing:.03em;
    }
    .sev-dot{width:7px;height:7px;border-radius:50%;flex-shrink:0}
    .sev-INFO{color:var(--accent)} .sev-INFO .sev-dot{background:var(--accent)}
    .sev-WARNING,.sev-WARN{color:var(--amber)} .sev-WARNING .sev-dot,.sev-WARN .sev-dot{background:var(--amber)}
    .sev-ERROR{color:var(--red)} .sev-ERROR .sev-dot{background:var(--red)}
    .sev-SECURITY{color:var(--violet)} .sev-SECURITY .sev-dot{background:var(--violet)}

    details.payload-box{margin-top:6px}
    details.payload-box summary{
      cursor:pointer;color:var(--accent);font-size:12px;font-weight:700;display:inline-flex;align-items:center;gap:4px;user-select:none;
    }
    .payload-pre-wrap{position:relative;margin-top:6px}
    .payload-pre{
      margin:0;padding:10px 12px;border-radius:10px;background:#F8FAFC;border:1px solid var(--border);
      font-family:"JetBrains Mono",monospace;font-size:11.5px;line-height:1.5;color:#1E293B;
      white-space:pre-wrap;word-break:break-word;max-width:100%;overflow-x:auto;
    }
    .copy-json-btn{
      position:absolute;top:6px;right:6px;height:26px;padding:0 9px;border-radius:6px;
      border:1px solid var(--border-strong);background:#FFFFFF;color:var(--text-sec);
      font-size:11px;font-weight:700;cursor:pointer;font-family:inherit;
    }
    .copy-json-btn:hover{border-color:var(--accent);color:var(--accent)}

    .empty{padding:44px 20px;text-align:center;color:var(--muted);font-size:14px}

    @keyframes fadeSlideUp{
      from{opacity:0;transform:translateY(8px)}
      to{opacity:1;transform:translateY(0)}
    }
    @keyframes barGrowY{
      from{transform:scaleY(0)}
      to{transform:scaleY(1)}
    }
    @keyframes barGrowX{
      from{width:0}
    }
    @media (prefers-reduced-motion:reduce){
      .kpi,.card,.svg-bar,.cat-bar-fill{animation:none!important}
    }

    @media (max-width:980px){
      .viz-grid{grid-template-columns:1fr}
      .actors-strip{grid-template-columns:repeat(2,minmax(0,1fr))}
    }
    @media (max-width:860px){
      .topbar-inner{padding:10px 14px}
      .top-actions{width:100%;overflow-x:auto;flex-wrap:nowrap;padding-bottom:2px;-webkit-overflow-scrolling:touch}
      .top-actions .btn,.top-actions form{flex-shrink:0}
      .shell{padding:14px 12px 36px}
      .kpi-grid{grid-template-columns:repeat(2,minmax(0,1fr));gap:10px}
      .kpi{padding:13px 14px}
      .kpi-val{font-size:21px}
      .filters-form{flex-direction:column;align-items:stretch}
      .filters-form input,.filters-form select,.filters-form button{width:100%;min-height:44px}
      .log-table thead{display:none}
      .log-table,.log-table tbody,.log-table tr,.log-table td{display:block;width:100%}
      .log-table tr{padding:14px;border-bottom:1px solid var(--border)}
      .log-table td{
        padding:4px 0;border:none;
        display:flex;flex-direction:column;gap:2px;
      }
      .log-table td::before{
        content:attr(data-label);
        font-size:10.5px;font-weight:700;text-transform:uppercase;letter-spacing:.05em;color:var(--muted);
      }
    }
    @media (max-width:480px){
      .actors-strip{grid-template-columns:1fr}
    }
  </style>
</head>
<body>
  <header class="topbar">
    <div class="topbar-inner">
      <div class="brand">
        <img src="/assets/aistudio/primex-mark_326fd678.webp" alt="PRIME X CAPITAL">
        <div style="min-width:0;">
          <h1 class="brand-title">Server &amp; Security Telemetry</h1>
          <div class="brand-meta">
            <?php echo primex_logs_h($currentUser['email'] ?? 'Admin'); ?> &middot; <?php echo primex_logs_h($currentUser['role'] ?? 'ADMIN'); ?> &middot; Restricted /logs
          </div>
        </div>
      </div>
      <div class="top-actions">
        <a class="btn btn-soft" href="/console">System Console</a>
        <a class="btn btn-primary" href="/?view=admin">Admin Panel</a>
        <a class="btn" href="/logs?level=<?php echo urlencode($levelFilter); ?>&amp;q=<?php echo urlencode($searchQuery); ?>&amp;limit=<?php echo (int)$limit; ?>">Refresh</a>
        <a class="btn" href="/logs?format=json&amp;level=<?php echo urlencode($levelFilter); ?>&amp;q=<?php echo urlencode($searchQuery); ?>&amp;limit=<?php echo (int)$limit; ?>">Export JSON</a>
        <form method="POST" action="/logs" style="display:inline;margin:0;" onsubmit="return confirm('Clear the local server log file? Database audit records remain preserved.');">
          <input type="hidden" name="action" value="clear_file_logs">
          <input type="hidden" name="csrf_token" value="<?php echo primex_logs_h($csrfCookie); ?>">
          <button type="submit" class="btn btn-danger">Clear File Logs</button>
        </form>
        <form method="POST" action="/logs" style="display:inline;margin:0;">
          <input type="hidden" name="action" value="logout">
          <input type="hidden" name="csrf_token" value="<?php echo primex_logs_h($csrfCookie); ?>">
          <button type="submit" class="btn">Sign Out</button>
        </form>
      </div>
    </div>
  </header>

  <main class="shell">
    <?php if ($flashMessage !== ''): ?>
      <div class="flash" role="status">&#10003; <?php echo primex_logs_h($flashMessage); ?></div>
    <?php endif; ?>

    <!-- KPI Telemetry Strip -->
    <section class="kpi-grid" aria-label="Log Summary Metrics">
      <div class="kpi">
        <div class="kpi-top">
          <span class="kpi-label">Events Loaded</span>
          <span class="kpi-tag mono" style="color:var(--accent);">LIVE</span>
        </div>
        <div class="kpi-val mono"><?php echo number_format($totalShown); ?></div>
        <div class="kpi-sub">DB Audit: <?php echo number_format($dbSourceCount); ?> &middot; File: <?php echo number_format($fileSourceCount); ?></div>
      </div>

      <div class="kpi">
        <div class="kpi-top">
          <span class="kpi-label">Warnings &amp; Errors</span>
          <span class="kpi-tag" style="color:<?php echo $errorCount > 0 ? 'var(--red)' : 'var(--emerald)'; ?>;">
            <?php echo $errorCount > 0 ? ($errorOnlyCount . ' Err · ' . $warnCount . ' Warn') : 'Clean'; ?>
          </span>
        </div>
        <div class="kpi-val mono" style="color:<?php echo $errorOnlyCount > 0 ? 'var(--red)' : 'var(--text)'; ?>;">
          <?php echo number_format($errorCount); ?>
        </div>
        <div class="kpi-sub">Exceptions, failed mail, &amp; HTTP errors</div>
      </div>

      <div class="kpi">
        <div class="kpi-top">
          <span class="kpi-label">Security Events</span>
          <span class="kpi-tag" style="color:var(--violet);">GUARD</span>
        </div>
        <div class="kpi-val mono"><?php echo number_format($securityCount); ?></div>
        <div class="kpi-sub">Rate limits, auth denials &amp; role blocks</div>
      </div>

      <div class="kpi">
        <div class="kpi-top">
          <span class="kpi-label">System Stability &amp; Actors</span>
          <span class="kpi-tag mono" style="color:var(--emerald);"><?php echo primex_logs_h(number_format($healthPct, 1)); ?>% Clean</span>
        </div>
        <div class="kpi-val mono" style="font-size:21px;margin-top:10px;">
          <?php echo number_format($uniqueActorCount); ?> <span style="font-size:13px;font-weight:700;color:var(--muted);">Actors</span>
        </div>
        <div class="kpi-sub"><?php echo $serverEngineConnected ? primex_logs_h(number_format($fileBytes / 1024, 1) . ' KB store') : 'DB Audit'; ?> &middot; <?php echo number_format($infoCount); ?> info</div>
      </div>
    </section>

    <?php if (!empty($topActors)): ?>
      <!-- Most Active Actors & Endpoints Strip -->
      <section class="actors-strip" aria-label="Top Active Actors">
        <?php foreach ($topActors as $actName => $actStats): ?>
          <div class="actor-chip">
            <div class="actor-name" title="<?php echo primex_logs_h($actName); ?>"><?php echo primex_logs_h($actName); ?></div>
            <div class="actor-meta mono">
              <span><?php echo number_format((int)$actStats['count']); ?> events</span>
              <span style="color:<?php echo (int)$actStats['alerts'] > 0 ? 'var(--red)' : 'var(--emerald)'; ?>;">
                <?php echo (int)$actStats['alerts'] > 0 ? ((int)$actStats['alerts'] . ' alerts') : 'clean'; ?>
              </span>
            </div>
          </div>
        <?php endforeach; ?>
      </section>
    <?php endif; ?>

    <!-- Visual Telemetry Charts -->
    <section class="viz-grid" aria-label="Telemetry Analytics Charts">
      <div class="card">
        <div class="card-head">
          <div>
            <h2 class="card-title">Event Volume Timeline (UTC Hours)</h2>
            <p class="card-sub">Hourly distribution computed strictly from live captured logs</p>
          </div>
          <div class="legend-inline">
            <span><i class="legend-dot" style="background:#2563EB;"></i>Normal</span>
            <span><i class="legend-dot" style="background:#DC2626;"></i>Alerts / Sec</span>
          </div>
        </div>
        <div class="timeline-inspector" id="logs-timeline-inspector">
          <span style="font-weight:700;">Hover or tap any hour bar to inspect event breakdown</span>
          <span class="mono" style="font-size:11.5px;color:var(--muted);"><?php echo count($timelineSeries); ?> Hours Shown</span>
        </div>
        <div class="chart-box">
          <?php if (empty($timelineSeries)): ?>
            <div class="empty" style="padding:26px 12px;">No timestamped events in current filter window.</div>
          <?php else:
            $svgW = 620;
            $svgH = 186;
            $padL = 24;
            $padR = 14;
            $padT = 18;
            $padB = 28;
            $plotW = $svgW - $padL - $padR;
            $plotH = $svgH - $padT - $padB;
            $barCount = count($timelineSeries);
            $slotW = $plotW / max(1, $barCount);
            $barW = max(12, min(32, $slotW * 0.56));
          ?>
            <svg viewBox="0 0 <?php echo $svgW; ?> <?php echo $svgH; ?>" width="100%" height="186" style="min-width:440px;" role="img" aria-label="Hourly event volume histogram">
              <?php foreach ([0.25, 0.5, 0.75, 1.0] as $g):
                $gy = round($padT + $plotH * $g, 1);
              ?>
                <line x1="<?php echo $padL; ?>" y1="<?php echo $gy; ?>" x2="<?php echo $svgW - $padR; ?>" y2="<?php echo $gy; ?>" stroke="#EEF2F6" stroke-width="1" stroke-dasharray="3 3" />
              <?php endforeach; ?>

              <?php foreach ($timelineSeries as $idx => $tb):
                $tot = (int)$tb['total'];
                $alrt = (int)$tb['alerts'];
                $norm = max(0, $tot - $alrt);
                $xCenter = $padL + ($slotW * $idx) + ($slotW / 2);
                $xLeft = round($xCenter - ($barW / 2), 1);

                $totH = $maxBucketTotal > 0 ? round(($tot / $maxBucketTotal) * ($plotH - 8), 1) : 0;
                $alrtH = $tot > 0 ? round(($alrt / $tot) * $totH, 1) : 0;
                $normH = max(0, $totH - $alrtH);

                $yBase = $padT + $plotH;
                $yNorm = round($yBase - $normH, 1);
                $yAlrt = round($yNorm - $alrtH, 1);
                $delay = number_format($idx * 0.03, 2);
              ?>
                <g tabindex="0"
                   onmouseenter="inspectLogBar(this)"
                   onfocus="inspectLogBar(this)"
                   data-hour="<?php echo primex_logs_h($tb['date_label'] . ' UTC'); ?>"
                   data-total="<?php echo $tot; ?>"
                   data-normal="<?php echo $norm; ?>"
                   data-alerts="<?php echo $alrt; ?>">
                  <title><?php echo primex_logs_h($tb['date_label'] . ' UTC: ' . $tot . ' events (' . $alrt . ' alerts)'); ?></title>
                  <?php if ($normH > 0): ?>
                    <rect class="svg-bar" x="<?php echo $xLeft; ?>" y="<?php echo $yNorm; ?>" width="<?php echo round($barW, 1); ?>" height="<?php echo $normH; ?>" rx="4" fill="#2563EB" style="animation-delay:<?php echo $delay; ?>s" />
                  <?php endif; ?>
                  <?php if ($alrtH > 0): ?>
                    <rect class="svg-bar" x="<?php echo $xLeft; ?>" y="<?php echo $yAlrt; ?>" width="<?php echo round($barW, 1); ?>" height="<?php echo $alrtH; ?>" rx="4" fill="#DC2626" style="animation-delay:<?php echo $delay; ?>s" />
                  <?php endif; ?>
                  <?php if ($tot > 0): ?>
                    <text x="<?php echo round($xCenter, 1); ?>" y="<?php echo max(11, $yAlrt - 5); ?>" text-anchor="middle" font-size="10" font-weight="700" fill="#475569"><?php echo $tot; ?></text>
                  <?php endif; ?>
                  <?php if ($barCount <= 9 || $idx % 2 === 0 || $idx === $barCount - 1): ?>
                    <text x="<?php echo round($xCenter, 1); ?>" y="<?php echo $svgH - 7; ?>" text-anchor="middle" font-size="10" font-weight="600" fill="#64748B"><?php echo primex_logs_h($tb['label']); ?></text>
                  <?php endif; ?>
                </g>
              <?php endforeach; ?>
            </svg>
          <?php endif; ?>
        </div>
      </div>

      <div class="card">
        <div class="card-head">
          <div>
            <h2 class="card-title">Severity &amp; Category Mix</h2>
            <p class="card-sub">Distribution across captured event categories</p>
          </div>
          <span class="mono" style="font-size:12px;font-weight:700;color:var(--muted);"><?php echo count($catCounts); ?> Categories</span>
        </div>

        <?php
          $safeDenom = max(1, $totalShown);
          $pInfo = round(($infoCount / $safeDenom) * 100, 1);
          $pWarn = round(($warnCount / $safeDenom) * 100, 1);
          $pErr  = round(($errorOnlyCount / $safeDenom) * 100, 1);
          $pSec  = max(0, round(100 - $pInfo - $pWarn - $pErr, 1));
        ?>
        <div class="sev-strip" title="INFO <?php echo $pInfo; ?>% · WARN <?php echo $pWarn; ?>% · ERR <?php echo $pErr; ?>% · SEC <?php echo $pSec; ?>%">
          <div class="sev-seg" style="width:<?php echo $pInfo; ?>%;background:#2563EB;"></div>
          <div class="sev-seg" style="width:<?php echo $pWarn; ?>%;background:#D97706;"></div>
          <div class="sev-seg" style="width:<?php echo $pErr; ?>%;background:#DC2626;"></div>
          <div class="sev-seg" style="width:<?php echo $pSec; ?>%;background:#6D28D9;"></div>
        </div>
        <div style="display:flex;justify-content:space-between;flex-wrap:wrap;gap:8px;font-size:11.5px;font-weight:600;color:var(--text-sec);margin-bottom:14px;">
          <span>Info: <strong class="mono"><?php echo $infoCount; ?></strong></span>
          <span>Warn: <strong class="mono"><?php echo $warnCount; ?></strong></span>
          <span>Error: <strong class="mono" style="color:var(--red);"><?php echo $errorOnlyCount; ?></strong></span>
          <span>Security: <strong class="mono" style="color:var(--violet);"><?php echo $securityCount; ?></strong></span>
        </div>

        <div class="cat-list">
          <?php if (empty($topCategories)): ?>
            <div style="font-size:12.5px;color:var(--muted);">No categories recorded yet.</div>
          <?php else:
            $topMax = max($topCategories);
            foreach ($topCategories as $catName => $catCnt):
              $pct = $topMax > 0 ? round(($catCnt / $topMax) * 100, 1) : 0;
          ?>
            <div class="cat-row">
              <div class="cat-row-top">
                <span><?php echo primex_logs_h($catName); ?></span>
                <span class="mono"><?php echo number_format($catCnt); ?></span>
              </div>
              <div class="cat-bar-bg">
                <div class="cat-bar-fill" style="width:<?php echo $pct; ?>%;"></div>
              </div>
            </div>
          <?php endforeach; endif; ?>
        </div>
      </div>
    </section>

    <!-- Filters & Quick Level Tabs -->
    <section class="filter-shell" aria-label="Log Filters">
      <div class="quick-tabs">
        <?php foreach (['ALL' => 'All Logs', 'ERROR' => 'Errors', 'WARNING' => 'Warnings', 'SECURITY' => 'Security', 'AUTH' => 'Auth', 'ADMIN_AUDIT' => 'Admin Audit', 'INFO' => 'Info'] as $lvKey => $lvLabel):
          $lvHref = '/logs?level=' . urlencode($lvKey) . ($searchQuery !== '' ? '&q=' . urlencode($searchQuery) : '') . '&limit=' . (int)$limit;
        ?>
          <a class="q-tab <?php echo $levelFilter === $lvKey ? 'active' : ''; ?>" href="<?php echo primex_logs_h($lvHref); ?>">
            <?php echo primex_logs_h($lvLabel); ?>
          </a>
        <?php endforeach; ?>
      </div>

      <form class="filters-form" method="GET" action="/logs">
        <input type="text" name="q" value="<?php echo primex_logs_h($searchQuery); ?>" placeholder="Search email, event name, IP address, API path, or payload...">
        <select name="level" aria-label="Filter level or category">
          <?php foreach ($allowedLevels as $opt): ?>
            <option value="<?php echo primex_logs_h($opt); ?>" <?php echo $levelFilter === $opt ? 'selected' : ''; ?>><?php echo primex_logs_h($opt); ?></option>
          <?php endforeach; ?>
        </select>
        <select name="limit" aria-label="Record limit">
          <?php foreach ([50, 100, 200, 500] as $lim): ?>
            <option value="<?php echo $lim; ?>" <?php echo $limit === $lim ? 'selected' : ''; ?>>Last <?php echo $lim; ?> rows</option>
          <?php endforeach; ?>
        </select>
        <button type="submit" class="btn btn-primary">Apply Filter</button>
        <?php if ($searchQuery !== '' || $levelFilter !== 'ALL'): ?>
          <a href="/logs" class="btn">Reset</a>
        <?php endif; ?>
      </form>
    </section>

    <!-- Live Logs Stream -->
    <section class="list-card" aria-label="Captured Events Stream">
      <div class="list-toolbar">
        <div class="list-toolbar-title">
          Captured Log Events <span class="mono" style="color:var(--muted);font-weight:600;">(<?php echo number_format($totalShown); ?>)</span>
        </div>
        <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
          <input id="quick-client-filter" type="search" placeholder="Instant filter visible rows..." oninput="filterVisibleRows(this.value)" style="min-height:34px;padding:0 10px;border:1px solid var(--border-strong);border-radius:8px;font-size:12.5px;background:#FFF;outline:none;">
          <button type="button" id="btn-toggle-payloads" class="btn btn-sm" onclick="toggleAllPayloads()">Expand Payloads</button>
        </div>
      </div>

      <?php if (empty($logs)): ?>
        <div class="empty">No matching log entries found yet. Auth events, registrations, admin actions, and server warnings are recorded automatically.</div>
      <?php else: ?>
        <table class="log-table" id="logs-stream-table">
          <thead>
            <tr>
              <th style="width:168px;">Timestamp (UTC)</th>
              <th style="width:116px;">Severity</th>
              <th style="width:155px;">Category / Source</th>
              <th style="width:205px;">Actor &amp; Network</th>
              <th>Event &amp; Diagnostics</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($logs as $entry):
              $lvl = strtoupper((string)($entry['level'] ?? 'INFO'));
              $sevClass = in_array($lvl, ['INFO', 'WARNING', 'WARN', 'ERROR', 'SECURITY'], true) ? ('sev-' . $lvl) : 'sev-INFO';
              $contextJson = !empty($entry['context']) ? json_encode($entry['context'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : '';
            ?>
              <tr class="log-row">
                <td data-label="Timestamp (UTC)" class="mono" style="font-size:12px;color:var(--text-sec);"><?php echo primex_logs_h($entry['ts'] ?? '-'); ?></td>
                <td data-label="Severity">
                  <span class="sev-tag <?php echo primex_logs_h($sevClass); ?>">
                    <span class="sev-dot" aria-hidden="true"></span>
                    <?php echo primex_logs_h($lvl); ?>
                  </span>
                </td>
                <td data-label="Category / Source">
                  <div style="font-weight:700;font-size:12.5px;color:var(--text);"><?php echo primex_logs_h($entry['category'] ?? 'SYSTEM'); ?></div>
                  <div class="mono" style="font-size:11px;color:var(--muted);margin-top:2px;"><?php echo primex_logs_h($entry['source'] ?? 'SERVER'); ?></div>
                </td>
                <td data-label="Actor &amp; Network">
                  <div style="font-weight:700;font-size:12.5px;color:var(--text);"><?php echo primex_logs_h($entry['actor_email'] ?: ($entry['actor_id'] ?: 'System')); ?></div>
                  <div class="mono" style="font-size:11px;color:var(--muted);margin-top:2px;"><?php echo primex_logs_h(($entry['ip'] ?: '-') . (!empty($entry['path']) ? ' · ' . $entry['path'] : '')); ?></div>
                </td>
                <td data-label="Event &amp; Diagnostics">
                  <div style="font-weight:800;font-size:13px;color:var(--text);"><?php echo primex_logs_h($entry['event'] ?? 'EVENT'); ?></div>
                  <?php if (!empty($entry['message'])): ?>
                    <div style="margin-top:3px;color:var(--text-sec);font-size:12.5px;"><?php echo primex_logs_h($entry['message']); ?></div>
                  <?php endif; ?>
                  <?php if ($contextJson !== ''): ?>
                    <details class="payload-box">
                      <summary>Inspect payload</summary>
                      <div class="payload-pre-wrap">
                        <button type="button" class="copy-json-btn" onclick="copyPayload(this)">Copy</button>
                        <pre class="payload-pre"><?php echo primex_logs_h($contextJson); ?></pre>
                      </div>
                    </details>
                  <?php endif; ?>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      <?php endif; ?>
    </section>
  </main>

  <script>
    var payloadsExpanded = false;
    function toggleAllPayloads() {
      payloadsExpanded = !payloadsExpanded;
      var els = document.querySelectorAll('#logs-stream-table details.payload-box');
      for (var i = 0; i < els.length; i++) {
        els[i].open = payloadsExpanded;
      }
      var btn = document.getElementById('btn-toggle-payloads');
      if (btn) btn.textContent = payloadsExpanded ? 'Collapse Payloads' : 'Expand Payloads';
    }

    function filterVisibleRows(q) {
      var needle = String(q || '').toLowerCase().trim();
      var rows = document.querySelectorAll('#logs-stream-table tbody tr.log-row');
      for (var i = 0; i < rows.length; i++) {
        var txt = (rows[i].textContent || '').toLowerCase();
        rows[i].style.display = (!needle || txt.indexOf(needle) !== -1) ? '' : 'none';
      }
    }

    function copyPayload(btn) {
      var pre = btn && btn.parentElement ? btn.parentElement.querySelector('pre') : null;
      if (!pre) return;
      var txt = pre.textContent || '';
      if (navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard.writeText(txt).then(function() {
          btn.textContent = 'Copied';
          setTimeout(function() { btn.textContent = 'Copy'; }, 1400);
        }).catch(function() {});
      }
    }

    function inspectLogBar(gEl) {
      var box = document.getElementById('logs-timeline-inspector');
      if (!box || !gEl) return;
      var hour = gEl.getAttribute('data-hour') || '';
      var total = gEl.getAttribute('data-total') || '0';
      var norm = gEl.getAttribute('data-normal') || '0';
      var alerts = gEl.getAttribute('data-alerts') || '0';
      while (box.firstChild) box.removeChild(box.firstChild);

      var left = document.createElement('span');
      left.style.fontWeight = '800';
      left.style.color = '#0F172A';
      left.textContent = hour + ' — ' + total + ' total events';

      var right = document.createElement('span');
      right.className = 'mono';
      right.style.fontSize = '11.5px';
      var nSpan = document.createElement('span');
      nSpan.style.color = '#2563EB';
      nSpan.textContent = norm + ' normal';
      var sep = document.createTextNode(' · ');
      var aSpan = document.createElement('span');
      aSpan.style.color = Number(alerts) > 0 ? '#DC2626' : '#059669';
      aSpan.textContent = alerts + ' alerts/security';
      right.appendChild(nSpan);
      right.appendChild(sep);
      right.appendChild(aSpan);

      box.appendChild(left);
      box.appendChild(right);
    }
  </script>
</body>
</html>
