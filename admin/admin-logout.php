<?php
/**
 * Leafs & Thread — Manager Log Out
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/config/db.php';
start_secure_session();

// Require POST + valid CSRF token to prevent cross-site logout CSRF
$method    = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$csrfToken = (string)($_SESSION['csrf_token'] ?? '');
$postedTok = (string)($_POST['csrf_token'] ?? '');

if ($method !== 'POST' || $csrfToken === '' || !hash_equals($csrfToken, $postedTok)) {
    header('Location: ' . (!empty($_SESSION['admin_id']) ? 'admin.php' : 'admin-auth.php?mode=login'));
    exit;
}

if (!empty($_SESSION['admin_id'])) {
    try {
        $pdo = get_db(false);
        log_audit_event($pdo, [
            'actor_id'    => (int)$_SESSION['admin_id'],
            'actor_name'  => (string)($_SESSION['admin_name'] ?? 'Manager'),
            'actor_email' => (string)($_SESSION['admin_email'] ?? ''),
            'actor_role'  => (string)($_SESSION['admin_role'] ?? 'Manager'),
            'category'    => 'auth',
            'action'      => 'Manager Logged Out',
            'target_type' => 'auth',
            'target_id'   => (string)($_SESSION['admin_email'] ?? ''),
            'details'     => 'Signed out of the Manager Portal.',
        ]);
    } catch (Throwable $e) {
        lt_log_exception($e, 'Logout audit log error');
    }
}

$_SESSION = [];

if (ini_get('session.use_cookies')) {
    $params = session_get_cookie_params();
    setcookie(
        session_name(),
        '',
        time() - 42000,
        $params['path'],
        $params['domain'],
        $params['secure'],
        $params['httponly']
    );
}

session_destroy();

header('Location: admin-auth.php?mode=login&logged_out=1');
exit;

