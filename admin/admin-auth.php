<?php
/**
 * Leafs & Thread — Manager Authentication Portal (Log In & Apply / Sign Up)
 * New manager sign-ups start as "pending" and require Main Manager approval.
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/config/db.php';
require_once dirname(__DIR__) . '/config/mailer.php';

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
start_secure_session();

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

$rawMode = (string)($_GET['mode'] ?? $_POST['action'] ?? 'login');
$modeMap = [
    'login'         => 'login',
    'signup'        => 'signup',
    'forgot'        => 'forgot',
    'request_reset' => 'forgot',
    'reset'         => 'reset',
    'confirm_reset' => 'reset',
];
$mode    = $modeMap[$rawMode] ?? 'login';
$error   = '';
$notice  = '';
$warning = '';
if (isset($_GET['logged_out'])) {
    $notice = 'You have been signed out safely.';
} elseif (isset($_GET['expired'])) {
    $warning = 'Your session expired due to inactivity. Please log in again.';
} elseif (isset($_GET['revoked'])) {
    $error = 'Your manager access is no longer active. Please contact the Main Manager.';
}
$oldName  = '';
$oldEmail = strtolower(trim((string)($_GET['email'] ?? '')));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? 'login');
    $mode   = $modeMap[$action] ?? 'login';
    $token  = (string)($_POST['csrf_token'] ?? '');

    $oldName  = trim((string)($_POST['full_name'] ?? ''));
    $oldEmail = strtolower(trim((string)($_POST['email'] ?? '')));
    $password = (string)($_POST['password'] ?? '');
    $confirm  = (string)($_POST['confirm_password'] ?? '');
    $otpInput = preg_replace('/\D+/', '', (string)($_POST['otp_code'] ?? '')) ?? '';

    if (!hash_equals($csrfToken, $token)) {
        $error = 'Your session expired. Please refresh and try again.';
    } else {
        try {
            $pdo = get_db(false);
            ensure_portal_tables($pdo);

            if ($mode === 'forgot') {
                $rlReqIp    = check_rate_limit($pdo, 'admin_reset_req_ip', 5, 900);
                $rlReqEmail = $oldEmail !== '' ? check_rate_limit($pdo, 'admin_reset_req_email', 3, 900, $oldEmail) : ['allowed' => true, 'retry_after' => 0];

                if (!$rlReqIp['allowed'] || !$rlReqEmail['allowed']) {
                    $waitMins = max(1, (int)ceil(max($rlReqIp['retry_after'], $rlReqEmail['retry_after']) / 60));
                    $error = 'Too many reset requests. Please wait about ' . $waitMins . ' minute' . ($waitMins === 1 ? '' : 's') . ' before trying again.';
                } elseif (!filter_var($oldEmail, FILTER_VALIDATE_EMAIL)) {
                    $error = 'Please enter a valid manager email address.';
                } elseif (!lt_mailer_is_configured()) {
                    $error = 'Password reset emails are not configured yet. Please add BREVO_API_KEY and BREVO_SENDER_EMAIL in .env.';
                } else {
                    $stmt = $pdo->prepare('SELECT id, full_name, email, role, status FROM admins WHERE email = :email LIMIT 1');
                    $stmt->execute([':email' => $oldEmail]);
                    $admin = $stmt->fetch();

                    $sendFailed = false;
                    if ($admin && ($admin['status'] ?? '') === 'approved') {
                        // Invalidate previous unused OTPs for this account
                        $inv = $pdo->prepare('UPDATE admin_password_resets SET used_at = NOW() WHERE email = :email AND used_at IS NULL');
                        $inv->execute([':email' => $oldEmail]);

                        $otpCode = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
                        $otpHash = password_hash($otpCode, PASSWORD_DEFAULT);

                        $insReset = $pdo->prepare(
                            'INSERT INTO admin_password_resets (admin_id, email, otp_hash, expires_at)
                             VALUES (:admin_id, :email, :otp_hash, DATE_ADD(NOW(), INTERVAL 15 MINUTE))'
                        );
                        $insReset->execute([
                            ':admin_id' => (int)$admin['id'],
                            ':email'    => $oldEmail,
                            ':otp_hash' => $otpHash,
                        ]);

                        $mailRes = lt_send_manager_reset_otp_email(
                            (string)$admin['email'],
                            (string)$admin['full_name'],
                            $otpCode,
                            15
                        );

                        if (empty($mailRes['ok'])) {
                            $sendFailed = true;
                        } else {
                            log_audit_event($pdo, [
                                'actor_id'    => (int)$admin['id'],
                                'actor_name'  => (string)$admin['full_name'],
                                'actor_email' => (string)$admin['email'],
                                'actor_role'  => (string)$admin['role'],
                                'category'    => 'auth',
                                'action'      => 'Password Reset OTP Requested',
                                'target_type' => 'auth',
                                'target_id'   => (string)$admin['email'],
                                'details'     => 'Requested a 6-digit password reset OTP via email.',
                            ]);
                        }
                    }

                    if ($sendFailed) {
                        $error = 'We could not send the verification code right now. Please try again in a moment.';
                    } else {
                        $notice = 'If an approved manager account matches that email, a 6-digit verification code has been sent. Check your inbox (and spam folder) — the code expires in 15 minutes.';
                        $mode   = 'reset';
                    }
                }
            } elseif ($mode === 'reset') {
                $rlConfIp    = check_rate_limit($pdo, 'admin_reset_confirm_ip', 10, 900);
                $rlConfEmail = $oldEmail !== '' ? check_rate_limit($pdo, 'admin_reset_confirm_email', 8, 900, $oldEmail) : ['allowed' => true, 'retry_after' => 0];

                if (!$rlConfIp['allowed'] || !$rlConfEmail['allowed']) {
                    $waitMins = max(1, (int)ceil(max($rlConfIp['retry_after'], $rlConfEmail['retry_after']) / 60));
                    $error = 'Too many attempts. Please wait about ' . $waitMins . ' minute' . ($waitMins === 1 ? '' : 's') . ' before trying again.';
                } elseif (!filter_var($oldEmail, FILTER_VALIDATE_EMAIL)) {
                    $error = 'Please enter your manager email address.';
                } elseif (strlen($otpInput) !== 6) {
                    $error = 'Please enter the 6-digit verification code sent to your email.';
                } elseif (($pwError = validate_signup_password($password)) !== null) {
                    $error = $pwError;
                } elseif ($password !== $confirm) {
                    $error = 'Passwords do not match.';
                } else {
                    $selReset = $pdo->prepare(
                        'SELECT id, admin_id, otp_hash, attempts
                         FROM admin_password_resets
                         WHERE email = :email AND used_at IS NULL AND expires_at > NOW()
                         ORDER BY id DESC
                         LIMIT 1'
                    );
                    $selReset->execute([':email' => $oldEmail]);
                    $resetRow = $selReset->fetch();

                    if (!$resetRow || (int)$resetRow['attempts'] >= 5) {
                        $error = 'That verification code is invalid or has expired. Please request a new code.';
                    } elseif (!password_verify($otpInput, (string)$resetRow['otp_hash'])) {
                        $newAttempts = (int)$resetRow['attempts'] + 1;
                        if ($newAttempts >= 5) {
                            $lockStmt = $pdo->prepare('UPDATE admin_password_resets SET attempts = :a, used_at = NOW() WHERE id = :id');
                            $lockStmt->execute([':a' => $newAttempts, ':id' => (int)$resetRow['id']]);
                            $error = 'Too many incorrect code attempts. Please request a new verification code.';
                        } else {
                            $bumpStmt = $pdo->prepare('UPDATE admin_password_resets SET attempts = :a WHERE id = :id');
                            $bumpStmt->execute([':a' => $newAttempts, ':id' => (int)$resetRow['id']]);
                            $error = 'Incorrect verification code. Please check the 6-digit code from your email.';
                        }
                    } else {
                        $newHash = password_hash($password, PASSWORD_DEFAULT);
                        $updPw = $pdo->prepare('UPDATE admins SET password_hash = :hash WHERE id = :id AND status = "approved"');
                        $updPw->execute([
                            ':hash' => $newHash,
                            ':id'   => (int)$resetRow['admin_id'],
                        ]);

                        $markUsed = $pdo->prepare('UPDATE admin_password_resets SET used_at = NOW() WHERE email = :email AND used_at IS NULL');
                        $markUsed->execute([':email' => $oldEmail]);

                        $admStmt = $pdo->prepare('SELECT id, full_name, email, role FROM admins WHERE id = :id LIMIT 1');
                        $admStmt->execute([':id' => (int)$resetRow['admin_id']]);
                        $admRow = $admStmt->fetch();

                        log_audit_event($pdo, [
                            'actor_id'    => $admRow ? (int)$admRow['id'] : (int)$resetRow['admin_id'],
                            'actor_name'  => $admRow ? (string)$admRow['full_name'] : 'Manager',
                            'actor_email' => $oldEmail,
                            'actor_role'  => $admRow ? (string)$admRow['role'] : 'Manager',
                            'category'    => 'auth',
                            'action'      => 'Manager Password Reset',
                            'target_type' => 'auth',
                            'target_id'   => $oldEmail,
                            'details'     => 'Reset Manager Portal password after verifying 6-digit email OTP.',
                        ]);

                        $notice = 'Your password has been updated! You can now log in with your new password.';
                        $mode   = 'login';
                    }
                }
            } elseif ($mode === 'signup') {
                $rlSignup = check_rate_limit($pdo, 'admin_signup', 5, 3600);
                if (!$rlSignup['allowed']) {
                    $error = 'Too many sign-up attempts from your connection. Please try again later.';
                } elseif (mb_strlen($oldName) < 2) {
                    $error = 'Please enter your full name (at least 2 characters).';
                } elseif (!filter_var($oldEmail, FILTER_VALIDATE_EMAIL)) {
                    $error = 'Please enter a valid email address.';
                } elseif (($pwError = validate_signup_password($password)) !== null) {
                    $error = $pwError;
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
                $rlIp    = check_rate_limit($pdo, 'admin_login_ip', 10, 900);
                $rlEmail = $oldEmail !== '' ? check_rate_limit($pdo, 'admin_login_email', 8, 900, $oldEmail) : ['allowed' => true, 'retry_after' => 0];
                if (!$rlIp['allowed'] || !$rlEmail['allowed']) {
                    $waitMins = max(1, (int)ceil(max($rlIp['retry_after'], $rlEmail['retry_after']) / 60));
                    $error = 'Too many login attempts. Please wait about ' . $waitMins . ' minute' . ($waitMins === 1 ? '' : 's') . ' before trying again.';
                } elseif (!filter_var($oldEmail, FILTER_VALIDATE_EMAIL) || $password === '') {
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
            lt_log_exception($e, 'Admin auth error');
            $error = 'Unable to connect right now. Please try again in a moment.';
        }
    }
}

function validate_signup_password(string $password): ?string
{
    if (strlen($password) > 128) {
        return 'Password must be 128 characters or fewer.';
    }

    $missing = [];
    if (strlen($password) < 8) {
        $missing[] = 'at least 8 characters';
    }
    if (!preg_match('/[A-Z]/', $password)) {
        $missing[] = 'an uppercase letter (A–Z)';
    }
    if (!preg_match('/[a-z]/', $password)) {
        $missing[] = 'a lowercase letter (a–z)';
    }
    if (!preg_match('/[0-9]/', $password)) {
        $missing[] = 'a number (0–9)';
    }
    if (!preg_match('/[^A-Za-z0-9\s]/', $password)) {
        $missing[] = 'a special character (e.g. !@#$%^&*)';
    }

    if (!empty($missing)) {
        return 'Password must include ' . implode(', ', $missing) . '.';
    }

    return null;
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
  <link rel="manifest" href="../manifest.json" crossorigin="use-credentials">

  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Cormorant+Garamond:ital,wght@0,500;0,600;0,700;1,400;1,500;1,600;1,700&family=DM+Sans:ital,opsz,wght@0,9..40,400;0,9..40,500;0,9..40,600;0,9..40,700;1,9..40,400&family=Roboto:wght@400;500;600;700&display=swap" rel="stylesheet">

  <link rel="stylesheet" href="../assets/css/style.css?v=<?= (int)@filemtime(dirname(__DIR__) . '/assets/css/style.css') ?>">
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

        <?php $isLoginFlow = in_array($mode, ['login', 'forgot', 'reset'], true); ?>
        <div class="auth-tabs" role="tablist" aria-label="Manager authentication">
          <a href="admin-auth.php?mode=login" class="auth-tab<?= $isLoginFlow ? ' active' : '' ?>" role="tab" aria-selected="<?= $isLoginFlow ? 'true' : 'false' ?>">Log In</a>
          <a href="admin-auth.php?mode=signup" class="auth-tab<?= $mode === 'signup' ? ' active' : '' ?>" role="tab" aria-selected="<?= $mode === 'signup' ? 'true' : 'false' ?>">Apply / Sign Up</a>
        </div>

        <?php if ($notice !== ''): ?>
          <div class="alert alert-success" role="status"><?= h($notice) ?></div>
        <?php endif; ?>

        <?php if ($warning !== ''): ?>
          <div class="alert alert-warning" role="status"><?= h($warning) ?></div>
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
              <div class="auth-label-row">
                <label for="loginPassword">Password <span class="req">*</span></label>
                <a href="admin-auth.php?mode=forgot" class="auth-forgot-link">Forgot password?</a>
              </div>
              <div class="password-field">
                <input type="password" id="loginPassword" name="password" placeholder="Enter your password" autocomplete="current-password" required>
                <button type="button" class="password-toggle" data-toggle-password="loginPassword" aria-label="Show password" aria-pressed="false" title="Show password">
                  <svg class="eye-icon eye-show" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7-10-7-10-7Z"/>
                    <circle cx="12" cy="12" r="3"/>
                  </svg>
                  <svg class="eye-icon eye-hide" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <path d="M17.94 17.94A10.94 10.94 0 0 1 12 19c-6.5 0-10-7-10-7a21.8 21.8 0 0 1 5.06-5.94"/>
                    <path d="M9.9 4.24A10.94 10.94 0 0 1 12 5c6.5 0 10 7 10 7a21.8 21.8 0 0 1-3.17 4.49"/>
                    <path d="M14.12 14.12a3 3 0 1 1-4.24-4.24"/>
                    <line x1="2" y1="2" x2="22" y2="22"/>
                  </svg>
                </button>
              </div>
            </div>

            <button type="submit" class="btn btn-primary btn-block">Log In to Dashboard</button>

            <p class="auth-switch">
              Applying as a manager? <a href="admin-auth.php?mode=signup">Submit a sign-up application</a>
            </p>
          </form>
        <?php elseif ($mode === 'forgot'): ?>
          <form method="POST" action="admin-auth.php?mode=forgot" class="auth-form" novalidate>
            <input type="hidden" name="action" value="request_reset">
            <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">

            <p class="auth-helper-text">Enter your approved manager email address and we'll send you a 6-digit verification code to reset your password.</p>

            <div class="form-group">
              <label for="forgotEmail">Manager Email Address <span class="req">*</span></label>
              <input type="email" id="forgotEmail" name="email" value="<?= h($oldEmail) ?>" placeholder="manager@leafsandthread.ph" autocomplete="email" required>
            </div>

            <button type="submit" class="btn btn-primary btn-block">Send 6-Digit Reset Code</button>

            <p class="auth-switch">
              Already have a code? <a href="admin-auth.php?mode=reset<?= $oldEmail !== '' ? '&amp;email=' . urlencode($oldEmail) : '' ?>">Enter code &amp; reset password</a><br>
              Remembered your password? <a href="admin-auth.php?mode=login">Back to Log In</a>
            </p>
          </form>
        <?php elseif ($mode === 'reset'): ?>
          <form method="POST" action="admin-auth.php?mode=reset" class="auth-form" novalidate>
            <input type="hidden" name="action" value="confirm_reset">
            <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">

            <div class="form-group">
              <label for="resetEmail">Manager Email Address <span class="req">*</span></label>
              <input type="email" id="resetEmail" name="email" value="<?= h($oldEmail) ?>" placeholder="manager@leafsandthread.ph" autocomplete="email" required>
            </div>

            <div class="form-group">
              <label for="resetOtp">6-Digit Verification Code (OTP) <span class="req">*</span></label>
              <input type="text" id="resetOtp" name="otp_code" class="otp-input" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" placeholder="000000" autocomplete="one-time-code" required>
            </div>

            <div class="form-group">
              <label for="signupPassword">New Password <span class="req">*</span></label>
              <div class="password-field">
                <input type="password" id="signupPassword" name="password" placeholder="Min. 8 chars with A-Z, a-z, 0-9 &amp; symbol" autocomplete="new-password" minlength="8" maxlength="128" aria-describedby="passwordRequirements" required>
                <button type="button" class="password-toggle" data-toggle-password="signupPassword" aria-label="Show password" aria-pressed="false" title="Show password">
                  <svg class="eye-icon eye-show" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7-10-7-10-7Z"/>
                    <circle cx="12" cy="12" r="3"/>
                  </svg>
                  <svg class="eye-icon eye-hide" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <path d="M17.94 17.94A10.94 10.94 0 0 1 12 19c-6.5 0-10-7-10-7a21.8 21.8 0 0 1 5.06-5.94"/>
                    <path d="M9.9 4.24A10.94 10.94 0 0 1 12 5c6.5 0 10 7 10 7a21.8 21.8 0 0 1-3.17 4.49"/>
                    <path d="M14.12 14.12a3 3 0 1 1-4.24-4.24"/>
                    <line x1="2" y1="2" x2="22" y2="22"/>
                  </svg>
                </button>
              </div>
              <div class="password-requirements" id="passwordRequirements" aria-live="polite">
                <div class="password-strength" aria-hidden="true">
                  <div class="password-strength-track">
                    <div class="password-strength-fill" id="pwStrengthFill"></div>
                  </div>
                  <span class="password-strength-label" id="pwStrengthLabel">Password strength</span>
                </div>
                <ul class="password-req-list">
                  <li class="password-req-item" data-pw-rule="length"><span class="req-dot" aria-hidden="true"></span>At least 8 characters</li>
                  <li class="password-req-item" data-pw-rule="upper"><span class="req-dot" aria-hidden="true"></span>Uppercase letter (A–Z)</li>
                  <li class="password-req-item" data-pw-rule="lower"><span class="req-dot" aria-hidden="true"></span>Lowercase letter (a–z)</li>
                  <li class="password-req-item" data-pw-rule="number"><span class="req-dot" aria-hidden="true"></span>Number (0–9)</li>
                  <li class="password-req-item" data-pw-rule="special"><span class="req-dot" aria-hidden="true"></span>Special character (!@#$%…)</li>
                </ul>
              </div>
            </div>

            <div class="form-group">
              <label for="signupConfirm">Confirm New Password <span class="req">*</span></label>
              <div class="password-field">
                <input type="password" id="signupConfirm" name="confirm_password" placeholder="Re-enter your new password" autocomplete="new-password" minlength="8" maxlength="128" required>
                <button type="button" class="password-toggle" data-toggle-password="signupConfirm" aria-label="Show password" aria-pressed="false" title="Show password">
                  <svg class="eye-icon eye-show" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7-10-7-10-7Z"/>
                    <circle cx="12" cy="12" r="3"/>
                  </svg>
                  <svg class="eye-icon eye-hide" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <path d="M17.94 17.94A10.94 10.94 0 0 1 12 19c-6.5 0-10-7-10-7a21.8 21.8 0 0 1 5.06-5.94"/>
                    <path d="M9.9 4.24A10.94 10.94 0 0 1 12 5c6.5 0 10 7 10 7a21.8 21.8 0 0 1-3.17 4.49"/>
                    <path d="M14.12 14.12a3 3 0 1 1-4.24-4.24"/>
                    <line x1="2" y1="2" x2="22" y2="22"/>
                  </svg>
                </button>
              </div>
              <p class="password-match-hint" id="pwMatchHint" aria-live="polite" hidden></p>
            </div>

            <button type="submit" class="btn btn-primary btn-block">Verify Code &amp; Reset Password</button>

            <p class="auth-switch">
              Didn't receive a code? <a href="admin-auth.php?mode=forgot<?= $oldEmail !== '' ? '&amp;email=' . urlencode($oldEmail) : '' ?>">Request a new code</a><br>
              <a href="admin-auth.php?mode=login">Back to Log In</a>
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
              <div class="password-field">
                <input type="password" id="signupPassword" name="password" placeholder="Min. 8 chars with A-Z, a-z, 0-9 &amp; symbol" autocomplete="new-password" minlength="8" maxlength="128" aria-describedby="passwordRequirements" required>
                <button type="button" class="password-toggle" data-toggle-password="signupPassword" aria-label="Show password" aria-pressed="false" title="Show password">
                  <svg class="eye-icon eye-show" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7-10-7-10-7Z"/>
                    <circle cx="12" cy="12" r="3"/>
                  </svg>
                  <svg class="eye-icon eye-hide" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <path d="M17.94 17.94A10.94 10.94 0 0 1 12 19c-6.5 0-10-7-10-7a21.8 21.8 0 0 1 5.06-5.94"/>
                    <path d="M9.9 4.24A10.94 10.94 0 0 1 12 5c6.5 0 10 7 10 7a21.8 21.8 0 0 1-3.17 4.49"/>
                    <path d="M14.12 14.12a3 3 0 1 1-4.24-4.24"/>
                    <line x1="2" y1="2" x2="22" y2="22"/>
                  </svg>
                </button>
              </div>
              <div class="password-requirements" id="passwordRequirements" aria-live="polite">
                <div class="password-strength" aria-hidden="true">
                  <div class="password-strength-track">
                    <div class="password-strength-fill" id="pwStrengthFill"></div>
                  </div>
                  <span class="password-strength-label" id="pwStrengthLabel">Password strength</span>
                </div>
                <ul class="password-req-list">
                  <li class="password-req-item" data-pw-rule="length"><span class="req-dot" aria-hidden="true"></span>At least 8 characters</li>
                  <li class="password-req-item" data-pw-rule="upper"><span class="req-dot" aria-hidden="true"></span>Uppercase letter (A–Z)</li>
                  <li class="password-req-item" data-pw-rule="lower"><span class="req-dot" aria-hidden="true"></span>Lowercase letter (a–z)</li>
                  <li class="password-req-item" data-pw-rule="number"><span class="req-dot" aria-hidden="true"></span>Number (0–9)</li>
                  <li class="password-req-item" data-pw-rule="special"><span class="req-dot" aria-hidden="true"></span>Special character (!@#$%…)</li>
                </ul>
              </div>
            </div>

            <div class="form-group">
              <label for="signupConfirm">Confirm Password <span class="req">*</span></label>
              <div class="password-field">
                <input type="password" id="signupConfirm" name="confirm_password" placeholder="Re-enter your password" autocomplete="new-password" minlength="8" maxlength="128" required>
                <button type="button" class="password-toggle" data-toggle-password="signupConfirm" aria-label="Show password" aria-pressed="false" title="Show password">
                  <svg class="eye-icon eye-show" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7-10-7-10-7Z"/>
                    <circle cx="12" cy="12" r="3"/>
                  </svg>
                  <svg class="eye-icon eye-hide" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <path d="M17.94 17.94A10.94 10.94 0 0 1 12 19c-6.5 0-10-7-10-7a21.8 21.8 0 0 1 5.06-5.94"/>
                    <path d="M9.9 4.24A10.94 10.94 0 0 1 12 5c6.5 0 10 7 10 7a21.8 21.8 0 0 1-3.17 4.49"/>
                    <path d="M14.12 14.12a3 3 0 1 1-4.24-4.24"/>
                    <line x1="2" y1="2" x2="22" y2="22"/>
                  </svg>
                </button>
              </div>
              <p class="password-match-hint" id="pwMatchHint" aria-live="polite" hidden></p>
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
              <path d="M3 9l1.5-5h15L21 9"/>
              <path d="M3 9a3 3 0 0 0 6 0 3 3 0 0 0 6 0 3 3 0 0 0 6 0"/>
              <path d="M5 12v8h14v-8"/>
              <path d="M10 20v-5h4v5"/>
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

  <script>
    (function () {
      document.querySelectorAll('[data-toggle-password]').forEach(function (btn) {
        btn.addEventListener('click', function () {
          var input = document.getElementById(btn.getAttribute('data-toggle-password'));
          if (!input) return;
          var showing = input.type === 'text';
          input.type = showing ? 'password' : 'text';
          btn.classList.toggle('is-visible', !showing);
          btn.setAttribute('aria-pressed', String(!showing));
          btn.setAttribute('aria-label', showing ? 'Show password' : 'Hide password');
          btn.setAttribute('title', showing ? 'Show password' : 'Hide password');
          input.focus();
        });
      });

      var pwInput = document.getElementById('signupPassword');
      var confirmInput = document.getElementById('signupConfirm');
      var reqBox = document.getElementById('passwordRequirements');
      if (pwInput && reqBox) {
        var fillEl = document.getElementById('pwStrengthFill');
        var labelEl = document.getElementById('pwStrengthLabel');
        var matchEl = document.getElementById('pwMatchHint');
        var ruleEls = {
          length: reqBox.querySelector('[data-pw-rule="length"]'),
          upper: reqBox.querySelector('[data-pw-rule="upper"]'),
          lower: reqBox.querySelector('[data-pw-rule="lower"]'),
          number: reqBox.querySelector('[data-pw-rule="number"]'),
          special: reqBox.querySelector('[data-pw-rule="special"]')
        };

        function checkRules(val) {
          return {
            length: val.length >= 8,
            upper: /[A-Z]/.test(val),
            lower: /[a-z]/.test(val),
            number: /[0-9]/.test(val),
            special: /[^A-Za-z0-9\s]/.test(val)
          };
        }

        function updateMatchHint() {
          if (!confirmInput || !matchEl) return;
          var confirmVal = confirmInput.value;
          if (!confirmVal) {
            matchEl.hidden = true;
            matchEl.textContent = '';
            matchEl.className = 'password-match-hint';
            return;
          }
          matchEl.hidden = false;
          if (pwInput.value === confirmVal) {
            matchEl.textContent = 'Passwords match.';
            matchEl.className = 'password-match-hint is-match';
          } else {
            matchEl.textContent = 'Passwords do not match yet.';
            matchEl.className = 'password-match-hint is-mismatch';
          }
        }

        function updatePasswordUI() {
          var val = pwInput.value;
          var rules = checkRules(val);
          var score = 0;
          Object.keys(rules).forEach(function (key) {
            var met = rules[key];
            if (met) score++;
            if (ruleEls[key]) {
              ruleEls[key].classList.toggle('is-met', met);
            }
          });

          if (fillEl && labelEl) {
            var pct = (score / 5) * 100;
            fillEl.style.width = pct + '%';
            fillEl.setAttribute('data-score', String(score));
            if (!val) {
              labelEl.textContent = 'Password strength';
              labelEl.setAttribute('data-score', '0');
            } else if (score <= 2) {
              labelEl.textContent = 'Weak';
              labelEl.setAttribute('data-score', '1');
            } else if (score <= 3) {
              labelEl.textContent = 'Fair';
              labelEl.setAttribute('data-score', '3');
            } else if (score === 4) {
              labelEl.textContent = 'Almost there';
              labelEl.setAttribute('data-score', '4');
            } else {
              labelEl.textContent = 'Strong password';
              labelEl.setAttribute('data-score', '5');
            }
          }

          updateMatchHint();
        }

        pwInput.addEventListener('input', updatePasswordUI);
        if (confirmInput) {
          confirmInput.addEventListener('input', updateMatchHint);
        }

        var signupForm = pwInput.closest('form');
        if (signupForm) {
          signupForm.addEventListener('submit', function (e) {
            var rules = checkRules(pwInput.value);
            var allMet = Object.keys(rules).every(function (k) { return rules[k]; });
            if (!allMet) {
              e.preventDefault();
              reqBox.classList.remove('is-shake');
              void reqBox.offsetWidth;
              reqBox.classList.add('is-shake');
              pwInput.focus();
            } else if (confirmInput && pwInput.value !== confirmInput.value) {
              e.preventDefault();
              updateMatchHint();
              confirmInput.focus();
            }
          });
        }
      }
    })();
  </script>

  <script src="../assets/js/assistant.js" data-api-url="../api/assistant.php" defer></script>
  <script src="https://cdn.jsdelivr.net/npm/sienna-accessibility/dist/sienna-accessibility.umd.js" defer></script>
  <script src="../assets/js/sienna-enhancements.js" defer></script>
</body>
</html>
