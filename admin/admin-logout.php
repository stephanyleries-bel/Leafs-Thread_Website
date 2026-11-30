<?php
/**
 * Leafs & Thread — Manager Log Out
 */

declare(strict_types=1);

session_set_cookie_params([
    'httponly' => true,
    'samesite' => 'Lax',
]);
session_start();

if (!empty($_SESSION['admin_id'])) {
    try {
        require_once dirname(__DIR__) . '/config/db.php';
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
        error_log('[Leafs & Thread] Logout audit log error: ' . $e->getMessage());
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

