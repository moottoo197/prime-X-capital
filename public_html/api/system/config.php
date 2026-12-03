<?php
/**
 * Platform System Configuration - Direct API Endpoint
 * Returns public platform flags (never exposes SMTP or secret credentials).
 */
require_once dirname(__DIR__) . '/bootstrap.php';

$languageEnabled = true;
$maintenanceMode = false;
$buildsMeta = [];
$upgradeNoticeRaw = [];

$supabase = getSupabaseClient();
if ($supabase->isConfigured()) {
    $res = $supabase->select('system_settings', [
        'setting_key' => 'in.(FEATURE_LANGUAGE_ENABLED,MAINTENANCE_MODE,APP_MOBILE_BUILDS_META,APP_UPGRADE_NOTICE)'
    ]);
    if (!empty($res['success']) && is_array($res['data'])) {
        foreach ($res['data'] as $row) {
            $k = strtoupper(trim((string)($row['setting_key'] ?? '')));
            $v = trim((string)($row['setting_value'] ?? ''));
            if ($k === 'FEATURE_LANGUAGE_ENABLED') {
                $languageEnabled = ($v !== '0' && strtolower($v) !== 'false');
            } elseif ($k === 'MAINTENANCE_MODE') {
                $maintenanceMode = ($v === '1' || strtolower($v) === 'true');
            } elseif ($k === 'APP_MOBILE_BUILDS_META' && $v !== '') {
                $decoded = json_decode($v, true);
                if (is_array($decoded)) $buildsMeta = $decoded;
            } elseif ($k === 'APP_UPGRADE_NOTICE' && $v !== '') {
                $decoded = json_decode($v, true);
                if (is_array($decoded)) $upgradeNoticeRaw = $decoded;
            }
        }
    }
}

$formatBytes = static function (int $bytes): string {
    if ($bytes >= 1048576) return number_format($bytes / 1048576, 2) . ' MB';
    if ($bytes >= 1024) return number_format($bytes / 1024, 1) . ' KB';
    return $bytes . ' B';
};

$downloadsDir = dirname(__DIR__, 2) . '/downloads';
$androidPath = is_file($downloadsDir . '/PRIME-X-CAPITAL-Android.apk')
    ? ($downloadsDir . '/PRIME-X-CAPITAL-Android.apk')
    : ($downloadsDir . '/Alphavest-Android.apk');
$iosPath = $downloadsDir . '/PRIME-X-CAPITAL-iOS.ipa';

$androidMeta = is_array($buildsMeta['android'] ?? null) ? $buildsMeta['android'] : [];
$iosMeta = is_array($buildsMeta['ios'] ?? null) ? $buildsMeta['ios'] : [];

$androidAvail = is_file($androidPath) && is_readable($androidPath);
$androidSize = $androidAvail ? (int)@filesize($androidPath) : 0;
$androidMtime = $androidAvail ? (int)@filemtime($androidPath) : 0;
$androidVersion = trim((string)($androidMeta['version'] ?? 'v3.4.1')) ?: 'v3.4.1';

$iosAvail = is_file($iosPath) && is_readable($iosPath);
$iosSize = $iosAvail ? (int)@filesize($iosPath) : 0;
$iosMtime = $iosAvail ? (int)@filemtime($iosPath) : 0;
$iosVersion = trim((string)($iosMeta['version'] ?? 'v3.4.1')) ?: 'v3.4.1';

$noticeActive = !empty($upgradeNoticeRaw['active']);
$noticePlatforms = strtolower(trim((string)($upgradeNoticeRaw['platforms'] ?? 'both')));
if (!in_array($noticePlatforms, ['both', 'android', 'ios'], true)) {
    $noticePlatforms = 'both';
}

sendSuccess([
    'environment'     => 'production',
    'platform'        => 'PRIME X CAPITAL Institutional',
    'version'         => '1.0.0',
    'maintenance'     => $maintenanceMode,
    'real_money_mode' => true,
    'database_engine' => 'Supabase REST',
    'features'        => [
        'trading'     => false,
        'signals'     => true,
        'copytrading' => false,
        'custody'     => true,
        'admin'       => true,
        'referrals'   => true,
        'kyc'         => true,
        'marketing'   => true,
        'language'    => $languageEnabled
    ],
    'app_builds' => [
        'android' => [
            'available'    => $androidAvail,
            'version'      => $androidVersion,
            'size_bytes'   => $androidSize,
            'size_label'   => $androidAvail ? $formatBytes($androidSize) : 'Unavailable',
            'updated_at'   => trim((string)($androidMeta['uploaded_at'] ?? ($androidMtime ? gmdate('Y-m-d\TH:i:s\Z', $androidMtime) : ''))),
            'notes'        => trim((string)($androidMeta['notes'] ?? '')),
            'download_url' => '/api/app/download.php?platform=android&v=' . rawurlencode($androidVersion),
        ],
        'ios' => [
            'available'    => $iosAvail,
            'version'      => $iosVersion,
            'size_bytes'   => $iosSize,
            'size_label'   => $iosAvail ? $formatBytes($iosSize) : 'Unavailable',
            'updated_at'   => trim((string)($iosMeta['uploaded_at'] ?? ($iosMtime ? gmdate('Y-m-d\TH:i:s\Z', $iosMtime) : ''))),
            'notes'        => trim((string)($iosMeta['notes'] ?? '')),
            'download_url' => '/api/app/download.php?platform=ios&v=' . rawurlencode($iosVersion),
        ],
    ],
    'app_upgrade_notice' => [
        'active'    => $noticeActive,
        'notice_id' => trim((string)($upgradeNoticeRaw['notice_id'] ?? '')),
        'platforms' => $noticePlatforms,
        'version'   => trim((string)($upgradeNoticeRaw['version'] ?? $androidVersion)),
        'title'     => trim((string)($upgradeNoticeRaw['title'] ?? 'Mobile App Upgrade Available')),
        'message'   => trim((string)($upgradeNoticeRaw['message'] ?? '')),
        'sent_at'   => trim((string)($upgradeNoticeRaw['sent_at'] ?? '')),
    ],
    'time_sync'   => [
        'utc_time'    => gmdate('Y-m-d\TH:i:s\Z'),
        'timestamp'   => time()
    ],
    'supabase'    => [
        'connected'   => true,
        'mode'        => 'LIVE'
    ]
], 'System configuration loaded');
