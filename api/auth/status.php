<?php
ini_set('display_errors', '0');
error_reporting(E_ALL);

header("Content-Type: application/json; charset=UTF-8");
header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
header("Pragma: no-cache");

// Disable PDO and prevent fatal DB failure for status check
$NEED_PDO = false;
$ALLOW_DB_FAILURE = true;

// 1. Check session FIRST without needing DB connection
if (session_status() === PHP_SESSION_NONE) {
    if (isset($_COOKIE['corhis_session'])) {
        session_name('corhis_session');
    }
    @session_start();
}

$user_id = $_SESSION['user_id'] ?? $_SESSION['id'] ?? null;
if (!$user_id) {
    echo json_encode(['authenticated' => false]);
    exit;
}

try {
    require_once __DIR__ . '/../db.php';

    if (!isset($conn) || !($conn instanceof mysqli) || $conn->connect_error) {
        echo json_encode(['authenticated' => false, 'error' => 'Database connection unavailable']);
        exit;
    }

    // Direct query for essential fields
    $sql = "SELECT u.uid, u.username, u.firstname, u.lastname, u.profile_img, u.joiningdate, u.user_role, u.emp_code, u.ofc_mail FROM `user` u WHERE u.uid = ? LIMIT 1";
    $user = null;
    if ($stmt = @$conn->prepare($sql)) {
        $stmt->bind_param("i", $user_id);
        if ($stmt->execute()) {
            $user = $stmt->get_result()->fetch_assoc();
        }
        $stmt->close();
    } else {
        // Fallback without emp_code/ofc_mail
        $sqlFallback = "SELECT u.uid, u.username, u.firstname, u.lastname, u.profile_img, u.joiningdate, u.user_role FROM `user` u WHERE u.uid = ? LIMIT 1";
        if ($stmtF = @$conn->prepare($sqlFallback)) {
            $stmtF->bind_param("i", $user_id);
            if ($stmtF->execute()) {
                $user = $stmtF->get_result()->fetch_assoc();
            }
            $stmtF->close();
        }
    }

    if (!$user) {
        echo json_encode(['authenticated' => false]);
        exit;
    }

    // Clean profile image URL
    $img = isset($user['profile_img']) ? trim((string)$user['profile_img']) : '';
    if ($img !== '') {
        $encoded = implode('/', array_map('rawurlencode', explode('/', $img)));
        $user['profile_img_url'] = ((isset($_SERVER['REQUEST_URI']) && strpos($_SERVER['REQUEST_URI'], '/internal/corhis') !== false) ? '/internal/corhis/dist/img/user/' : '/dist/img/user/') . $encoded;
    } else {
        $user['profile_img_url'] = '';
    }

    // Lightweight online presence
    $user['status'] = 'online';
    $user['presence_status'] = 'online';
    $user['presence_status_message'] = null;
    $user['status_message'] = null;

    // Admin privileges
    $isAdmin = in_array((string)$user_id, ['26', '64', '205'], true) || ((int)($user['user_role'] ?? 0) === 1);
    $user['is_admin'] = $isAdmin;
    if ($isAdmin) {
        $user['user_role'] = 1;
    }

    echo json_encode(['authenticated' => true, 'user' => $user], JSON_UNESCAPED_SLASHES);

} catch (\Throwable $e) {
    // Graceful fallback: always return HTTP 200 with authenticated false
    echo json_encode(['authenticated' => false, 'error' => $e->getMessage()]);
}
