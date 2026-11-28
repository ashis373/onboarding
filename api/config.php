<?php
// Optional local configuration override for local development
$httpHost = $_SERVER['HTTP_HOST'] ?? '';
$isLocal = ($httpHost === 'localhost' || $httpHost === '127.0.0.1' || strpos($httpHost, '192.168.') !== false || (php_sapi_name() === 'cli' && stripos(__DIR__, 'onboardlatestdrive') !== false));
if (stripos($httpHost, 'hexalearn.com') !== false) {
    $isLocal = false;
}

if ($isLocal && file_exists(__DIR__ . '/config.local.php')) {
    require_once __DIR__ . '/config.local.php';
}

// Reuse main CorHis config for DB and global constants
if (file_exists(__DIR__ . '/../../config.php')) {
    require_once __DIR__ . '/../../config.php';
} elseif (file_exists(__DIR__ . '/../../../config.php')) {
    require_once __DIR__ . '/../../../config.php';
} elseif (isset($_SERVER['DOCUMENT_ROOT']) && file_exists($_SERVER['DOCUMENT_ROOT'] . '/internal/hex-timesheet/config.php')) {
    require_once $_SERVER['DOCUMENT_ROOT'] . '/internal/hex-timesheet/config.php';
} elseif (isset($_SERVER['DOCUMENT_ROOT']) && file_exists($_SERVER['DOCUMENT_ROOT'] . '/config.php')) {
    require_once $_SERVER['DOCUMENT_ROOT'] . '/config.php';
}
