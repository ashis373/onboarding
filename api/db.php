<?php
// Database connection bridge for Onboard API
// Provides both MySQLi ($conn) and PDO ($pdo) connections
// Fully integrated with CorHis Core Platform configuration and session management

$httpHost = $_SERVER['HTTP_HOST'] ?? '';
$isLocal = ($httpHost === 'localhost' || $httpHost === '127.0.0.1' || strpos($httpHost, '192.168.') !== false || (php_sapi_name() === 'cli' && stripos(__DIR__, 'onboardlatestdrive') !== false));
if (stripos($httpHost, 'hexalearn.com') !== false) {
    $isLocal = false;
}

// Buffer any stray output from includes
ob_start();

// 1. Only load local override if truly running locally
if ($isLocal && file_exists(__DIR__ . '/config.local.php')) {
    require_once __DIR__ . '/config.local.php';
}

// 2. Discover and include parent db.php / config.php
$parentDbCandidates = [
    __DIR__ . '/../db.php',                          // /public_html/onboard/db.php
    __DIR__ . '/../../db.php',                         // /public_html/db.php
    __DIR__ . '/../../../db.php',                        // /domains/corhis.hexalearn.com/db.php
    dirname(__DIR__, 2) . '/db.php',
    dirname(__DIR__, 2) . '/includes/db.php',
    dirname(__DIR__, 2) . '/include/db.php',
    dirname(__DIR__, 2) . '/config/db.php',
    dirname(__DIR__, 2) . '/internal/corhis/db.php',
    dirname(__DIR__, 2) . '/internal/corhis/include/db.php',
    dirname(__DIR__, 2) . '/internal/hex-timesheet/db.php',
    dirname(__DIR__, 2) . '/internal/hex-timesheet/include/db.php',
    dirname(__DIR__, 2) . '/internal/hex-timesheet/config.php',
    dirname(__DIR__, 2) . '/config.php',
    dirname(__DIR__, 3) . '/config.php',
    ($_SERVER['DOCUMENT_ROOT'] ?? '') . '/db.php',
    ($_SERVER['DOCUMENT_ROOT'] ?? '') . '/includes/db.php',
    ($_SERVER['DOCUMENT_ROOT'] ?? '') . '/include/db.php',
    ($_SERVER['DOCUMENT_ROOT'] ?? '') . '/internal/corhis/db.php',
    ($_SERVER['DOCUMENT_ROOT'] ?? '') . '/internal/corhis/include/db.php',
    ($_SERVER['DOCUMENT_ROOT'] ?? '') . '/internal/hex-timesheet/db.php',
    ($_SERVER['DOCUMENT_ROOT'] ?? '') . '/internal/hex-timesheet/config.php',
    ($_SERVER['DOCUMENT_ROOT'] ?? '') . '/config.php',
];

foreach ($parentDbCandidates as $candidate) {
    if (!empty($candidate) && file_exists($candidate)) {
        require_once $candidate;
        // If a valid mysqli connection was already established, break early
        if (isset($conn) && ($conn instanceof mysqli) && !$conn->connect_error) {
            break;
        }
        if (isset($con) && ($con instanceof mysqli) && !$con->connect_error) {
            $conn = $con;
            break;
        }
        if (isset($link) && ($link instanceof mysqli) && !$link->connect_error) {
            $conn = $link;
            break;
        }
        if (isset($mysqli) && ($mysqli instanceof mysqli) && !$mysqli->connect_error) {
            $conn = $mysqli;
            break;
        }
    }
}

$coreBootstrap = dirname(__DIR__, 2) . '/core/bootstrap.php';
if (file_exists($coreBootstrap)) {
    require_once $coreBootstrap;
}
ob_end_clean();

// Check if parent defined variables instead of constants
if (!defined('DB_HOST')) {
    if (isset($servername)) define('DB_HOST', $servername);
    elseif (isset($db_host)) define('DB_HOST', $db_host);
    elseif (isset($host)) define('DB_HOST', $host);
}
if (!defined('DB_USER')) {
    if (isset($username)) define('DB_USER', $username);
    elseif (isset($db_user)) define('DB_USER', $db_user);
    elseif (isset($user)) define('DB_USER', $user);
}
if (!defined('DB_PASSWORD')) {
    if (isset($password)) define('DB_PASSWORD', $password);
    elseif (isset($db_pass)) define('DB_PASSWORD', $db_pass);
    elseif (isset($pass)) define('DB_PASSWORD', $pass);
}
if (!defined('DB_NAME')) {
    if (isset($dbname)) define('DB_NAME', $dbname);
    elseif (isset($db_name)) define('DB_NAME', $db_name);
}

use CorHis\Core\Config\Config;

if (!defined('DB_HOST')) {
    define('DB_HOST', class_exists('CorHis\Core\Config\Config') ? (string)Config::get('database.host', $isLocal ? '127.0.0.1' : 'localhost') : ($isLocal ? '127.0.0.1' : 'localhost'));
}
if (!defined('DB_USER')) {
    define('DB_USER', class_exists('CorHis\Core\Config\Config') ? (string)Config::get('database.username', $isLocal ? 'root' : 'u413479707_corhis') : ($isLocal ? 'root' : 'u413479707_corhis'));
}
if (!defined('DB_PASSWORD')) {
    define('DB_PASSWORD', class_exists('CorHis\Core\Config\Config') ? (string)Config::get('database.password', '') : '');
}
if (!defined('DB_NAME')) {
    define('DB_NAME', class_exists('CorHis\Core\Config\Config') ? (string)Config::get('database.database', $isLocal ? 'corhis_recovery' : 'u413479707_corhis') : ($isLocal ? 'corhis_recovery' : 'u413479707_corhis'));
}
if (!defined('DB_PORT')) {
    define('DB_PORT', class_exists('CorHis\Core\Config\Config') ? (int)Config::get('database.port', 3306) : 3306);
}

// By default, create both $conn and $pdo for full backward compatibility.
$needMysqli = !isset($NEED_MYSQLI) || $NEED_MYSQLI === true;
$needPdo = !isset($NEED_PDO) || $NEED_PDO === true;

// MySQLi Connection
if ($needMysqli) {
    if (!isset($conn) || !($conn instanceof mysqli) || $conn->connect_error) {
        try {
            $conn = new mysqli(DB_HOST, DB_USER, DB_PASSWORD, DB_NAME, DB_PORT);
            if ($conn->connect_error) {
                if (!empty($ALLOW_DB_FAILURE)) {
                    $conn = null;
                } else {
                    header('Content-Type: application/json');
                    http_response_code(500);
                    echo json_encode(['success' => false, 'message' => 'MySQLi Connection failed: ' . $conn->connect_error]);
                    exit;
                }
            } else {
                $conn->set_charset("utf8mb4");
            }
        } catch (\Throwable $e) {
            if (!empty($ALLOW_DB_FAILURE)) {
                $conn = null;
            } else {
                header('Content-Type: application/json');
                http_response_code(500);
                echo json_encode(['success' => false, 'message' => 'MySQLi Connection failed: ' . $e->getMessage()]);
                exit;
            }
        }
    }
}

// PDO Connection (Non-fatal if unavailable)
if ($needPdo) {
    if (!isset($pdo) || !($pdo instanceof PDO)) {
        try {
            $pdo = new PDO(
                "mysql:host=" . DB_HOST . ";port=" . DB_PORT . ";dbname=" . DB_NAME . ";charset=utf8mb4",
                DB_USER,
                DB_PASSWORD,
                [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                    PDO::ATTR_EMULATE_PREPARES => false
                ]
            );
        } catch (\Throwable $e) {
            $pdo = null;
            error_log('PDO Connection warning: ' . $e->getMessage());
        }
    }
}

// Ensure session uses CorHis central session
if (class_exists('CorHis\Core\Auth\SessionManager')) {
    \CorHis\Core\Auth\SessionManager::start();
} elseif (session_status() === PHP_SESSION_NONE) {
    if (isset($_COOKIE['corhis_session'])) {
        session_name('corhis_session');
    }
    @session_start();
}
