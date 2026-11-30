<?php
/**
 * Leafs & Thread — Manager Authentication Portal (Log In & Apply / Sign Up)
 * New manager sign-ups start as "pending" and require Main Manager approval.
 */

declare(strict_types=1);

session_set_cookie_params([
    'httponly' => true,
    'samesite' => 'Lax',
]);
session_start();

require_once dirname(__DIR__) . '/config/db.php';

$allowedNext = ['admin.php', 'audit-logs.php'];
$rawNext = trim((string)($_GET['next'] ?? $_POST['next'] ?? ''));
$nextPage = in_array($rawNext, $allowedNext, true) ? $rawNext : 'admin.php';

// Redirect already-authenticated managers straight to the requested admin page
if (!empty($_SESSION['admin_id'])) {
    header('Location: ' . $nextPage);
    exit;
}

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['csrf_token'];

$mode   = ($_GET['mode'] ?? $_POST['action'] ?? 'login') === 'signup' ? 'signup' : 'login';
$error  = '';
$notice = '';
if (isset($_GET['logged_out'])) {
    $notice = 'You have been signed out safely.';
} elseif (isset($_GET['revoked'])) {
    $error = 'Your manager access is no longer active. Please contact the Main Manager.';
}
$oldName  = '';
$oldEmail = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? 'login');
    $mode   = $action === 'signup' ? 'signup' : 'login';
    $token  = (string)($_POST['csrf_token'] ?? '');

    $oldName  = trim((string)($_POST['full_name'] ?? ''));
    $oldEmail = strtolower(trim((string)($_POST['email'] ?? '')));
    $password = (string)($_POST['password'] ?? '');
    $confirm  = (string)($_POST['confirm_password'] ?? '');

    if (!hash_equals($csrfToken, $token)) {
        $error = 'Your session expired. Please refresh and try again.';
    } else {
        try {
            $pdo = get_db(false);
            ensure_portal_tables($pdo);

            if ($mode === 'signup') {
                if (mb_strlen($oldName) < 2) {
                    $error = 'Please enter your full name (at least 2 characters).';
                } elseif (!filter_var($oldEmail, FILTER_VALIDATE_EMAIL)) {
                    $error = 'Please enter a valid email address.';
                } elseif (strlen($password) < 8) {
                    $error = 'Password must be at least 8 characters long.';
                } elseif ($password !== $confirm) {
                    $error = 'Passwords do not match.';
                } else {
                    $check = $pdo->prepare('SELECT id, status FROM admins WHERE email = :email LIMIT 1');
                    $check->execute([':email' => $oldEmail]);
                    $existing = $check->fetch();

                    if ($existing) {
                        if (($existing['status'] ?? '') === 'pending') {
                            $error = 'An application with that email is already pending approval from the Main Manager.';
                        } else {
                            $error = 'A manager account with that email already exists. Please log in instead.';
                        }
                    } else {
                        $hash = password_hash($password, PASSWORD_DEFAULT);
                        $ins  = $pdo->prepare(
                            'INSERT INTO admins (full_name, email, password_hash, role, status)
                             VALUES (:full_name, :email, :password_hash, "Manager", "pending")'
                        );
                        $ins->execute([
                            ':full_name'     => mb_substr($oldName, 0, 150),
                            ':email'         => mb_substr($oldEmail, 0, 190),
                            ':password_hash' => $hash,
                        ]);

                        log_audit_event($pdo, [
                            'actor_id'    => (int)$pdo->lastInsertId(),
                            'actor_name'  => $oldName,
                            'actor_email' => $oldEmail,
                            'actor_role'  => 'Applicant',
                            'category'    => 'managers',
                            'action'      => 'Manager Application Submitted',
                            'target_type' => 'manager',
                            'target_id'   => $oldEmail,
                            'details'     => $oldName . ' (' . $oldEmail . ') submitted a new manager sign-up application (pending Main Manager approval).',
                        ]);

                        $notice   = 'Application submitted! Your manager account is pending approval from the Main Manager. You can log in once approved.';
                        $oldName  = '';
                        $oldEmail = '';
                        $mode     = 'login';
                    }
                }
            } else {
                if (!filter_var($oldEmail, FILTER_VALIDATE_EMAIL) || $password === '') {
                    $error = 'Please enter your email address and password.';
                } else {
                    $stmt = $pdo->prepare(
                        'SELECT id, full_name, email, password_hash, role, status
                         FROM admins
                         WHERE email = :email
                         LIMIT 1'
                    );
                    $stmt->execute([':email' => $oldEmail]);
                    $admin = $stmt->fetch();

                    if (!$admin || !password_verify($password, (string)$admin['password_hash'])) {
                        log_audit_event($pdo, [
                            'actor_id'    => $admin ? (int)$admin['id'] : null,
                            'actor_name'  => $admin ? (string)$admin['full_name'] : 'Unknown User',
                            'actor_email' => $oldEmail,
                            'actor_role'  => $admin ? (string)$admin['role'] : 'Guest',
                            'category'    => 'auth',
                            'action'      => 'Failed Login Attempt',
                            'target_type' => 'auth',
                            'target_id'   => $oldEmail,
                            'details'     => 'Invalid email or password entered on Manager Portal login.',
                        ]);
                        $error = 'Invalid email or password.';
                    } elseif (($admin['status'] ?? 'pending') === 'pending') {
                        log_audit_event($pdo, [
                            'actor_id'    => (int)$admin['id'],
                            'actor_name'  => (string)$admin['full_name'],
                            'actor_email' => (string)$admin['email'],
                            'actor_role'  => (string)$admin['role'],
                            'category'    => 'auth',
                            'action'      => 'Login Blocked (Pending)',
                            'target_type' => 'auth',
                            'target_id'   => (string)$admin['email'],
                            'details'     => 'Login blocked because manager application is still pending Main Manager approval.',
                        ]);
                        $error = 'Your manager application is still pending approval from the Main Manager.';
                    } elseif (($admin['status'] ?? 'pending') === 'rejected') {
                        log_audit_event($pdo, [
                            'actor_id'    => (int)$admin['id'],
                            'actor_name'  => (string)$admin['full_name'],
                            'actor_email' => (string)$admin['email'],
                            'actor_role'  => (string)$admin['role'],
                            'category'    => 'auth',
                            'action'      => 'Login Blocked (Declined)',
                            'target_type' => 'auth',
                            'target_id'   => (string)$admin['email'],
                            'details'     => 'Login blocked because manager access was declined or revoked.',
                        ]);
                        $error = 'Your manager application was declined by the Main Manager.';
                    } else {
                        session_regenerate_id(true);
                        $_SESSION['admin_id']    = (int)$admin['id'];
                        $_SESSION['admin_name']  = (string)$admin['full_name'];
                        $_SESSION['admin_email'] = (string)$admin['email'];
                        $_SESSION['admin_role']  = (string)$admin['role'];
                        $_SESSION['csrf_token']  = bin2hex(random_bytes(32));

                        log_audit_event($pdo, [
                            'actor_id'    => (int)$admin['id'],
                            'actor_name'  => (string)$admin['full_name'],
                            'actor_email' => (string)$admin['email'],
                            'actor_role'  => (string)$admin['role'],
                            'category'    => 'auth',
                            'action'      => 'Manager Logged In',
                            'target_type' => 'auth',
                            'target_id'   => (string)$admin['email'],
                            'details'     => 'Signed in to the Manager Portal' . ($nextPage === 'audit-logs.php' ? ' (redirected to Audit Logs).' : '.'),
                        ]);

                        header('Location: ' . $nextPage);
                        exit;
                    }
                }
            }
        } catch (Throwable $e) {
            error_log('[Leafs & Thread] Auth error: ' . $e->getMessage());
            $error = 'Could not connect to the database. Make sure MySQL is running in XAMPP and "leafs_and_thread_db" exists.';
        }
    }
}

function h(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
  <meta name="theme-color" content="#4B5320">
  <script>try{if(localStorage.getItem('lt-dark-mode')==='1'){document.documentElement.classList.add('lt-dark-mode');document.documentElement.style.colorScheme='dark';var m=document.querySelector('meta[name="theme-color"]');if(m)m.setAttribute('content','#141712');}}catch(e){}</script>
  <meta name="mobile-web-app-capable" content="yes">
  <meta name="apple-mobile-web-app-status-bar-style" content="default">
  <meta name="apple-mobile-web-app-title" content="Leafs &amp; Thread">
  <meta name="description" content="Leafs &amp; Thread Manager Portal — Log in or apply for a manager account.">
  <title>Manager Portal | Leafs &amp; Thread</title>

  <link rel="icon" type="image/png" href="../assets/logo.png">
  <link rel="apple-touch-icon" href="../assets/logo.png">
  <link rel="manifest" href="../manifest.json">

  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&family=Playfair+Display:ital,wght@0,400;0,500;0,600;0,700;1,400;1,500;1,600&display=swap" rel="stylesheet">

  <link rel="stylesheet" href="../assets/css/style.css">
</head>
<body class="portal-page">

  <header class="portal-topbar">
    <div class="container portal-topbar-inner">
      <a href="../index.html" class="brand" aria-label="Leafs &amp; Thread role portal">
        <img src="../assets/logo.png" alt="Leafs &amp; Thread logo" class="brand-icon">
        <span class="brand-lockup">
          <span class="brand-text">Leafs <em>&amp;</em> Thread</span>
          <span class="brand-sub">Manager Portal</span>
        </span>
      </a>
      <a href="../index.html" class="portal-back-link">
        <svg class="ui-icon ui-icon-back" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">
          <path d="M19 12H5"/>
          <path d="M12 19l-7-7 7-7"/>
        </svg>
        <span>Back to Role Selection</span>
      </a>
    </div>
  </header>

  <main class="portal-main">
    <div class="container">
      <div class="auth-card">
        <div class="auth-header">
          <p class="eyebrow">Store Management</p>
          <h1>Manager <em>Access</em></h1>
          <p class="auth-lead">Log in with an approved manager account, or apply for manager access (subject to Main Manager approval).</p>
        </div>

        <div class="auth-tabs" role="tablist" aria-label="Manager authentication">
          <a href="admin-auth.php?mode=login" class="auth-tab<?= $mode === 'login' ? ' active' : '' ?>" role="tab" aria-selected="<?= $mode === 'login' ? 'true' : 'false' ?>">Log In</a>
          <a href="admin-auth.php?mode=signup" class="auth-tab<?= $mode === 'signup' ? ' active' : '' ?>" role="tab" aria-selected="<?= $mode === 'signup' ? 'true' : 'false' ?>">Apply / Sign Up</a>
        </div>

        <?php if ($notice !== ''): ?>
          <div class="alert alert-success" role="status"><?= h($notice) ?></div>
        <?php endif; ?>

        <?php if ($error !== ''): ?>
          <div class="alert alert-error" role="alert"><?= h($error) ?></div>
        <?php endif; ?>

        <?php if ($mode === 'login'): ?>
          <form method="POST" action="admin-auth.php?mode=login<?= $nextPage !== 'admin.php' ? '&amp;next=' . urlencode($nextPage) : '' ?>" class="auth-form" novalidate>
            <input type="hidden" name="action" value="login">
            <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
            <?php if ($nextPage !== 'admin.php'): ?>
              <input type="hidden" name="next" value="<?= h($nextPage) ?>">
            <?php endif; ?>

            <div class="form-group">
              <label for="loginEmail">Email Address <span class="req">*</span></label>
              <input type="email" id="loginEmail" name="email" value="<?= h($oldEmail) ?>" placeholder="manager@leafsandthread.ph" autocomplete="email" required>
            </div>

            <div class="form-group">
              <label for="loginPassword">Password <span class="req">*</span></label>
              <input type="password" id="loginPassword" name="password" placeholder="Enter your password" autocomplete="current-password" required>
            </div>

            <button type="submit" class="btn btn-primary btn-block">Log In to Dashboard</button>

            <p class="auth-switch">
              Applying as a manager? <a href="admin-auth.php?mode=signup">Submit a sign-up application</a>
            </p>
          </form>
        <?php else: ?>
          <form method="POST" action="admin-auth.php?mode=signup" class="auth-form" novalidate>
            <input type="hidden" name="action" value="signup">
            <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">

            <div class="form-group">
              <label for="signupName">Full Name <span class="req">*</span></label>
              <input type="text" id="signupName" name="full_name" value="<?= h($oldName) ?>" placeholder="Maria Santos" autocomplete="name" required>
            </div>

            <div class="form-group">
              <label for="signupEmail">Email Address <span class="req">*</span></label>
              <input type="email" id="signupEmail" name="email" value="<?= h($oldEmail) ?>" placeholder="manager@leafsandthread.ph" autocomplete="email" required>
            </div>

            <div class="form-group">
              <label for="signupPassword">Password <span class="req">*</span></label>
              <input type="password" id="signupPassword" name="password" placeholder="At least 8 characters" autocomplete="new-password" minlength="8" required>
            </div>

            <div class="form-group">
              <label for="signupConfirm">Confirm Password <span class="req">*</span></label>
              <input type="password" id="signupConfirm" name="confirm_password" placeholder="Re-enter your password" autocomplete="new-password" minlength="8" required>
            </div>

            <button type="submit" class="btn btn-primary btn-block">Submit Manager Application</button>

            <p class="auth-switch">
              Already approved? <a href="admin-auth.php?mode=login">Log in here</a>
            </p>
          </form>
        <?php endif; ?>

        <div class="auth-footer-note">
          <p class="auth-footer-label">Shopping as a customer? No login needed.</p>
          <a href="../pages/shop.html" class="auth-storefront-link">
            <svg class="ui-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">
              <path d="M6 7h12l-1.2 12.2a2 2 0 0 1-2 1.8H9.2a2 2 0 0 1-2-1.8L6 7Z"/>
              <path d="M9 9V6a3 3 0 0 1 6 0v3"/>
            </svg>
            <span>Continue to Storefront</span>
            <svg class="ui-icon ui-icon-forward" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">
              <path d="M5 12h14"/>
              <path d="M12 5l7 7-7 7"/>
            </svg>
          </a>
        </div>
      </div>
    </div>
  </main>

  <script src="https://cdn.jsdelivr.net/npm/sienna-accessibility/dist/sienna-accessibility.umd.js" defer></script>
  <script src="../assets/js/sienna-enhancements.js" defer></script>
</body>
</html>
