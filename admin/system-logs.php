<?php
/**
 * Leafs & Thread — System Logs Viewer (Laravel-style)
 * Protected by PHP session authentication (approved managers only).
 * Inspects, filters, searches, downloads, and manages file-based application
 * logs stored in storage/logs/ (app-YYYY-MM-DD.log or app.log).
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/config/db.php';

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
$sessionExpired = start_secure_session();

if (empty($_SESSION['admin_id'])) {
    header('Location: admin-auth.php?mode=login&next=system-logs.php' . ($sessionExpired ? '&expired=1' : ''));
    exit;
}

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['csrf_token'];

$adminId       = (int)$_SESSION['admin_id'];
$adminName     = (string)($_SESSION['admin_name'] ?? 'Manager');
$adminEmail    = (string)($_SESSION['admin_email'] ?? '');
$adminRole     = (string)($_SESSION['admin_role'] ?? 'Manager');
$isMainManager = false;

$flashSuccess = (string)($_SESSION['syslog_flash_success'] ?? '');
$flashError   = (string)($_SESSION['syslog_flash_error'] ?? '');
unset($_SESSION['syslog_flash_success'], $_SESSION['syslog_flash_error']);

$pdo = null;
try {
    $pdo = get_db(false);
    ensure_portal_tables($pdo);

    $meStmt = $pdo->prepare('SELECT id, full_name, email, role, status FROM admins WHERE id = :id LIMIT 1');
    $meStmt->execute([':id' => $adminId]);
    $currentAdmin = $meStmt->fetch();

    if (!$currentAdmin || ($currentAdmin['status'] ?? '') !== 'approved') {
        $_SESSION = [];
        session_destroy();
        header('Location: admin-auth.php?mode=login&revoked=1');
        exit;
    }

    $adminName     = (string)$currentAdmin['full_name'];
    $adminEmail    = (string)$currentAdmin['email'];
    $adminRole     = (string)$currentAdmin['role'];
    $isMainManager = ($adminRole === 'Main Manager');
    $_SESSION['admin_role'] = $adminRole;
} catch (Throwable $e) {
    lt_log_exception($e, 'System logs auth check error');
    // Allow viewing system logs even if DB is temporarily unreachable, using session role
    $isMainManager = ($adminRole === 'Main Manager');
}

$LEVEL_LABELS = [
    'emergency' => 'EMERGENCY',
    'alert'     => 'ALERT',
    'critical'  => 'CRITICAL',
    'error'     => 'ERROR',
    'warning'   => 'WARNING',
    'notice'    => 'NOTICE',
    'info'      => 'INFO',
    'debug'     => 'DEBUG',
];

$logFiles = lt_log_list_files();
$fileMap  = [];
foreach ($logFiles as $lf) {
    $fileMap[$lf['name']] = $lf;
}

// Handle POST actions (Clear / Delete log file — Main Manager only; Test entry — any approved manager)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $token      = (string)($_POST['csrf_token'] ?? '');
    $postAction = (string)($_POST['action'] ?? '');
    $targetName = basename((string)($_POST['file'] ?? ''));

    if (!hash_equals($csrfToken, $token)) {
        $_SESSION['syslog_flash_error'] = 'Your session token expired. Please try again.';
        header('Location: system-logs.php');
        exit;
    }

    if ($postAction === 'write_test') {
        lt_log_info('System log test entry triggered from Manager Portal', [
            'triggered_by' => $adminEmail !== '' ? $adminEmail : $adminName,
            'role'         => $adminRole,
        ]);
        $_SESSION['syslog_flash_success'] = 'Test INFO entry written to ' . basename(lt_log_current_file()) . '.';
        header('Location: system-logs.php?file=' . rawurlencode(basename(lt_log_current_file())));
        exit;
    }

    if (!$isMainManager) {
        $_SESSION['syslog_flash_error'] = 'Only the Main Manager can clear or delete system log files.';
        header('Location: system-logs.php' . ($targetName !== '' ? '?file=' . rawurlencode($targetName) : ''));
        exit;
    }

    if ($targetName === '' || !isset($fileMap[$targetName])) {
        $_SESSION['syslog_flash_error'] = 'Selected log file was not found.';
        header('Location: system-logs.php');
        exit;
    }

    $targetPath = $fileMap[$targetName]['path'];

    if ($postAction === 'clear_file') {
        if (@file_put_contents($targetPath, '', LOCK_EX) !== false) {
            if ($pdo instanceof PDO) {
                log_audit_event($pdo, [
                    'actor_id'    => $adminId,
                    'actor_name'  => $adminName,
                    'actor_email' => $adminEmail,
                    'actor_role'  => $adminRole,
                    'category'    => 'settings',
                    'action'      => 'Cleared System Log',
                    'target_type' => 'log_file',
                    'target_id'   => $targetName,
                    'details'     => 'Emptied system log file storage/logs/' . $targetName,
                ]);
            }
            $_SESSION['syslog_flash_success'] = 'Cleared log file "' . $targetName . '".';
        } else {
            $_SESSION['syslog_flash_error'] = 'Could not clear "' . $targetName . '". Check file permissions.';
        }
        header('Location: system-logs.php?file=' . rawurlencode($targetName));
        exit;
    }

    if ($postAction === 'delete_file') {
        if (@unlink($targetPath)) {
            if ($pdo instanceof PDO) {
                log_audit_event($pdo, [
                    'actor_id'    => $adminId,
                    'actor_name'  => $adminName,
                    'actor_email' => $adminEmail,
                    'actor_role'  => $adminRole,
                    'category'    => 'settings',
                    'action'      => 'Deleted System Log',
                    'target_type' => 'log_file',
                    'target_id'   => $targetName,
                    'details'     => 'Deleted system log file storage/logs/' . $targetName,
                ]);
            }
            $_SESSION['syslog_flash_success'] = 'Deleted log file "' . $targetName . '".';
        } else {
            $_SESSION['syslog_flash_error'] = 'Could not delete "' . $targetName . '". Check file permissions.';
        }
        header('Location: system-logs.php');
        exit;
    }
}

// Resolve selected file
$requestedFile = basename(trim((string)($_GET['file'] ?? '')));
$selectedFile  = null;
if ($requestedFile !== '' && isset($fileMap[$requestedFile])) {
    $selectedFile = $fileMap[$requestedFile];
} elseif (!empty($logFiles)) {
    $selectedFile = $logFiles[0];
}

// Raw .log download
if (isset($_GET['download']) && $_GET['download'] === '1' && $selectedFile !== null) {
    $dlPath = $selectedFile['path'];
    if (is_file($dlPath) && is_readable($dlPath)) {
        header('Content-Type: text/plain; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $selectedFile['name'] . '"');
        header('Content-Length: ' . (string)filesize($dlPath));
        header('X-Content-Type-Options: nosniff');
        readfile($dlPath);
        exit;
    }
}

// Filters & pagination
$q     = trim((string)($_GET['q'] ?? ''));
$level = strtolower(trim((string)($_GET['level'] ?? '')));
if (!array_key_exists($level, $LEVEL_LABELS)) {
    $level = '';
}
$allowedPerPage = [10, 25, 50, 100];
$perPage = (int)($_GET['per_page'] ?? 25);
if (!in_array($perPage, $allowedPerPage, true)) {
    $perPage = 25;
}
$page = max(1, (int)($_GET['page'] ?? 1));

$allEntries    = [];
$truncated     = false;
$levelCounts   = array_fill_keys(array_keys($LEVEL_LABELS), 0);
$filtered      = [];
$pagedEntries  = [];
$totalEntries  = 0;
$totalFiltered = 0;
$totalPages    = 1;
$offset        = 0;

if ($selectedFile !== null) {
    $parsed     = lt_log_parse_file($selectedFile['path']);
    $allEntries = $parsed['entries'];
    $truncated  = $parsed['truncated'];
    $totalEntries = count($allEntries);

    foreach ($allEntries as $entry) {
        $lvl = (string)($entry['level'] ?? 'info');
        if (isset($levelCounts[$lvl])) {
            $levelCounts[$lvl]++;
        }

        if ($level !== '' && $lvl !== $level) {
            continue;
        }
        if ($q !== '') {
            $haystack = ($entry['timestamp'] ?? '') . ' '
                . ($entry['env'] ?? '') . ' '
                . $lvl . ' '
                . ($entry['message'] ?? '') . ' '
                . (!empty($entry['context']) ? json_encode($entry['context'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : '') . ' '
                . ($entry['stacktrace'] ?? '');
            if (mb_stripos($haystack, $q) === false) {
                continue;
            }
        }
        $filtered[] = $entry;
    }

    $totalFiltered = count($filtered);
    $totalPages    = max(1, (int)ceil($totalFiltered / $perPage));
    if ($page > $totalPages) {
        $page = $totalPages;
    }
    $offset       = ($page - 1) * $perPage;
    $pagedEntries = array_slice($filtered, $offset, $perPage);
}

$rangeStart = $totalFiltered > 0 ? ($offset + 1) : 0;
$rangeEnd   = $totalFiltered > 0 ? min($offset + $perPage, $totalFiltered) : 0;

function h(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
}

function format_bytes(int $bytes): string
{
    if ($bytes < 1024) {
        return $bytes . ' B';
    }
    if ($bytes < 1048576) {
        return number_format($bytes / 1024, 1) . ' KB';
    }
    return number_format($bytes / 1048576, 2) . ' MB';
}

function build_syslog_query(array $overrides = []): string
{
    global $selectedFile, $q, $level, $page, $perPage;
    $params = [
        'file'     => $selectedFile !== null ? $selectedFile['name'] : '',
        'q'        => $q,
        'level'    => $level,
        'per_page' => $perPage !== 25 ? $perPage : null,
        'page'     => $page,
    ];
    foreach ($overrides as $k => $v) {
        if ($v === null || $v === '') {
            unset($params[$k]);
        } else {
            $params[$k] = $v;
        }
    }
    $params = array_filter($params, static fn($v) => $v !== '' && $v !== null);
    if (($params['page'] ?? null) == 1) {
        unset($params['page']);
    }
    if (($params['per_page'] ?? null) == 25) {
        unset($params['per_page']);
    }
    $qs = http_build_query($params);
    return 'system-logs.php' . ($qs !== '' ? '?' . $qs : '');
}

function build_page_numbers(int $current, int $total): array
{
    if ($total <= 7) {
        return range(1, max(1, $total));
    }
    $pages = [1];
    $start = max(2, $current - 1);
    $end   = min($total - 1, $current + 1);
    if ($start > 2) {
        $pages[] = '...';
    }
    for ($i = $start; $i <= $end; $i++) {
        $pages[] = $i;
    }
    if ($end < $total - 1) {
        $pages[] = '...';
    }
    $pages[] = $total;
    return $pages;
}

$hasActiveFilters = ($q !== '' || $level !== '');

$nameParts = preg_split('/\s+/', trim($adminName)) ?: [];
$adminInitials = '';
foreach ($nameParts as $part) {
    if ($part !== '') {
        $adminInitials .= mb_strtoupper(mb_substr($part, 0, 1));
        if (mb_strlen($adminInitials) >= 2) {
            break;
        }
    }
}
if ($adminInitials === '') {
    $adminInitials = 'M';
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
  <title>System Logs | Leafs &amp; Thread</title>

  <link rel="icon" type="image/png" href="../assets/logo.png">
  <link rel="apple-touch-icon" href="../assets/logo.png">
  <link rel="manifest" href="../manifest.json" crossorigin="use-credentials">

  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&family=JetBrains+Mono:wght@400;500&family=Playfair+Display:ital,wght@0,400;0,500;0,600;0,700;1,400;1,500;1,600&display=swap" rel="stylesheet">

  <link rel="stylesheet" href="../assets/css/style.css">
  <style>
    .syslog-meta-bar {
      display: flex;
      flex-wrap: wrap;
      align-items: center;
      gap: 0.5rem 1rem;
      margin-bottom: 1rem;
      font-size: 0.82rem;
      color: var(--text-muted, #5f6659);
    }
    .syslog-meta-chip {
      display: inline-flex;
      align-items: center;
      gap: 0.35rem;
      padding: 0.25rem 0.65rem;
      border-radius: 999px;
      background: rgba(75, 83, 32, 0.08);
      border: 1px solid rgba(75, 83, 32, 0.16);
      font-family: 'JetBrains Mono', ui-monospace, SFMono-Regular, Menlo, monospace;
      font-size: 0.76rem;
    }
    .syslog-level-strip {
      display: flex;
      flex-wrap: wrap;
      gap: 0.45rem;
      margin-bottom: 1rem;
    }
    .syslog-level-chip {
      display: inline-flex;
      align-items: center;
      gap: 0.4rem;
      padding: 0.3rem 0.7rem;
      border-radius: 999px;
      font-size: 0.74rem;
      font-weight: 600;
      text-decoration: none;
      border: 1px solid transparent;
      transition: transform 0.12s ease, opacity 0.12s ease;
    }
    .syslog-level-chip:hover { transform: translateY(-1px); }
    .syslog-level-chip.is-active { box-shadow: 0 0 0 2px currentColor; }
    .syslog-level-count {
      font-family: 'JetBrains Mono', ui-monospace, monospace;
      font-size: 0.72rem;
      opacity: 0.85;
    }

    .syslog-badge {
      display: inline-block;
      padding: 0.2rem 0.55rem;
      border-radius: 6px;
      font-family: 'JetBrains Mono', ui-monospace, monospace;
      font-size: 0.72rem;
      font-weight: 600;
      letter-spacing: 0.03em;
      text-transform: uppercase;
    }
    .syslog-lvl-emergency, .syslog-lvl-alert, .syslog-lvl-critical {
      background: #fde8e8; color: #9b1c1c; border-color: #f8b4b4;
    }
    .syslog-lvl-error {
      background: #fef2f2; color: #b91c1c; border-color: #fecaca;
    }
    .syslog-lvl-warning {
      background: #fefce8; color: #92400e; border-color: #fde68a;
    }
    .syslog-lvl-notice {
      background: #eff6ff; color: #1d4ed8; border-color: #bfdbfe;
    }
    .syslog-lvl-info {
      background: #ecfdf5; color: #065f46; border-color: #a7f3d0;
    }
    .syslog-lvl-debug {
      background: #f3f4f6; color: #374151; border-color: #d1d5db;
    }

    html.lt-dark-mode .syslog-lvl-emergency,
    html.lt-dark-mode .syslog-lvl-alert,
    html.lt-dark-mode .syslog-lvl-critical { background: rgba(185, 28, 28, 0.25); color: #fca5a5; border-color: rgba(248, 113, 113, 0.4); }
    html.lt-dark-mode .syslog-lvl-error    { background: rgba(220, 38, 38, 0.2); color: #fca5a5; border-color: rgba(248, 113, 113, 0.35); }
    html.lt-dark-mode .syslog-lvl-warning  { background: rgba(217, 119, 6, 0.22); color: #fcd34d; border-color: rgba(251, 191, 36, 0.35); }
    html.lt-dark-mode .syslog-lvl-notice   { background: rgba(37, 99, 235, 0.22); color: #93c5fd; border-color: rgba(96, 165, 250, 0.35); }
    html.lt-dark-mode .syslog-lvl-info     { background: rgba(5, 150, 105, 0.22); color: #6ee7b7; border-color: rgba(52, 211, 153, 0.35); }
    html.lt-dark-mode .syslog-lvl-debug    { background: rgba(107, 114, 128, 0.25); color: #d1d5db; border-color: rgba(156, 163, 175, 0.35); }

    .syslog-env-pill {
      display: inline-block;
      margin-top: 0.25rem;
      padding: 0.1rem 0.45rem;
      border-radius: 4px;
      font-family: 'JetBrains Mono', ui-monospace, monospace;
      font-size: 0.68rem;
      background: rgba(75, 83, 32, 0.1);
      color: var(--olive, #4B5320);
    }
    html.lt-dark-mode .syslog-env-pill {
      background: rgba(163, 177, 138, 0.16);
      color: #c5d1b2;
    }

    .syslog-msg {
      font-weight: 500;
      word-break: break-word;
      line-height: 1.45;
    }
    .syslog-details {
      margin-top: 0.45rem;
    }
    .syslog-details summary {
      cursor: pointer;
      font-size: 0.76rem;
      font-weight: 600;
      color: var(--olive, #4B5320);
      user-select: none;
    }
    html.lt-dark-mode .syslog-details summary {
      color: #b7c99e;
    }
    .syslog-pre {
      margin: 0.4rem 0 0;
      padding: 0.7rem 0.85rem;
      border-radius: 8px;
      background: #141712;
      color: #e5ebe0;
      font-family: 'JetBrains Mono', ui-monospace, SFMono-Regular, Menlo, monospace;
      font-size: 0.74rem;
      line-height: 1.5;
      overflow-x: auto;
      max-height: 320px;
      white-space: pre-wrap;
      word-break: break-word;
    }
    .syslog-actions-row {
      display: flex;
      flex-wrap: wrap;
      gap: 0.5rem;
      align-items: center;
    }
    .syslog-actions-row form {
      margin: 0;
    }
    .syslog-btn-danger {
      color: #b91c1c !important;
      border-color: rgba(185, 28, 28, 0.35) !important;
    }
    .syslog-btn-danger:hover {
      background: #fef2f2 !important;
    }
    html.lt-dark-mode .syslog-btn-danger {
      color: #fca5a5 !important;
      border-color: rgba(248, 113, 113, 0.4) !important;
    }
    html.lt-dark-mode .syslog-btn-danger:hover {
      background: rgba(185, 28, 28, 0.2) !important;
    }
  </style>
</head>
<body class="admin-page">

  <!-- ================= ADMIN NAVBAR ================= -->
  <header class="navbar admin-navbar">
    <nav class="nav-container" aria-label="Manager navigation">
      <a href="admin.php" class="brand">
        <img src="../assets/logo.png" alt="Leafs &amp; Thread logo" class="brand-icon">
        <span class="brand-lockup">
          <span class="brand-text">Leafs <em>&amp;</em> Thread</span>
          <span class="brand-sub">System Logs</span>
        </span>
      </a>

      <div class="admin-nav-actions">
        <div class="admin-account-menu" id="adminAccountMenu">
          <button
            type="button"
            class="admin-account-trigger"
            id="adminAccountTrigger"
            aria-haspopup="menu"
            aria-expanded="false"
            aria-controls="adminAccountDropdown"
            title="<?= h($adminName . ($adminEmail !== '' ? ' (' . $adminEmail . ')' : '')) ?>"
          >
            <span class="admin-avatar<?= $isMainManager ? ' admin-avatar-main' : '' ?>" aria-hidden="true"><?= h($adminInitials) ?></span>
            <span class="admin-account-meta">
              <strong class="admin-account-name"><?= h($adminName) ?></strong>
              <span class="role-badge<?= $isMainManager ? ' role-badge-main' : '' ?>"><?= h($adminRole) ?></span>
            </span>
            <svg class="admin-account-chevron" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
              <polyline points="5 8 10 13 15 8"></polyline>
            </svg>
          </button>

          <div class="admin-account-dropdown" id="adminAccountDropdown" role="menu" hidden>
            <div class="admin-account-summary">
              <div class="admin-account-summary-head">
                <strong><?= h($adminName) ?></strong>
                <span class="role-badge<?= $isMainManager ? ' role-badge-main' : '' ?>"><?= h($adminRole) ?></span>
              </div>
              <?php if ($adminEmail !== ''): ?>
                <span class="admin-account-email"><?= h($adminEmail) ?></span>
              <?php endif; ?>
            </div>

            <div class="admin-account-divider" role="separator"></div>

            <a href="admin.php" class="admin-account-item" role="menuitem">
              <svg class="admin-account-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                <rect x="3" y="3" width="7" height="9" rx="1"></rect>
                <rect x="14" y="3" width="7" height="5" rx="1"></rect>
                <rect x="14" y="12" width="7" height="9" rx="1"></rect>
                <rect x="3" y="16" width="7" height="5" rx="1"></rect>
              </svg>
              <span>Manager Dashboard</span>
            </a>

            <a href="../index.html" class="admin-account-item" role="menuitem">
              <svg class="admin-account-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                <path d="M16 3h5v5"></path>
                <path d="M4 20L21 3"></path>
                <path d="M21 16v5h-5"></path>
                <path d="M15 15l6 6"></path>
                <path d="M4 4l5 5"></path>
              </svg>
              <span>Switch Portal</span>
            </a>

            <a href="audit-logs.php" class="admin-account-item" role="menuitem">
              <svg class="admin-account-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path>
                <polyline points="14 2 14 8 20 8"></polyline>
                <line x1="8" y1="13" x2="16" y2="13"></line>
                <line x1="8" y1="17" x2="13" y2="17"></line>
              </svg>
              <span>Audit Logs</span>
            </a>

            <a href="system-logs.php" class="admin-account-item admin-account-item-active" role="menuitem" aria-current="page">
              <svg class="admin-account-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                <polyline points="4 17 10 11 4 5"></polyline>
                <line x1="12" y1="19" x2="20" y2="19"></line>
              </svg>
              <span>System Logs</span>
            </a>

            <div class="admin-account-divider" role="separator"></div>

            <a
              href="admin-logout.php"
              class="admin-account-item admin-account-item-danger"
              role="menuitem"
              data-confirm-title="Log Out?"
              data-confirm="Are you sure you want to log out of the Manager Portal?"
              data-confirm-ok="Log Out"
              data-confirm-variant="danger"
            >
              <svg class="admin-account-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                <path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"></path>
                <polyline points="16 17 21 12 16 7"></polyline>
                <line x1="21" y1="12" x2="9" y2="12"></line>
              </svg>
              <span>Log Out</span>
            </a>
          </div>
        </div>
      </div>
    </nav>
  </header>

  <main class="admin-main">
    <div class="container">

      <?php if ($flashSuccess !== ''): ?>
        <div class="admin-alert admin-alert-success" role="status"><?= h($flashSuccess) ?></div>
      <?php endif; ?>

      <?php if ($flashError !== ''): ?>
        <div class="admin-alert admin-alert-error" role="alert"><?= h($flashError) ?></div>
      <?php endif; ?>

      <section class="admin-panel" id="syslogPanel">
        <div class="admin-panel-head audit-panel-head">
          <div>
            <h1>System Logs</h1>
            <p class="admin-panel-sub">Laravel-style application &amp; PHP error logs written to <code>storage/logs/</code> (exceptions, warnings, API errors, and stack traces).</p>
          </div>

          <div class="syslog-actions-row">
            <form method="POST" action="system-logs.php">
              <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
              <input type="hidden" name="action" value="write_test">
              <button type="submit" class="btn btn-outline btn-sm" title="Write a sample INFO entry to today's log file">Write Test Entry</button>
            </form>

            <?php if ($selectedFile !== null): ?>
              <a href="<?= h(build_syslog_query(['download' => '1', 'page' => null])) ?>" class="btn btn-outline btn-sm">
                Download .log
              </a>

              <?php if ($isMainManager): ?>
                <form
                  method="POST"
                  action="system-logs.php"
                  data-confirm-title="Clear Log File?"
                  data-confirm="Empty all entries inside <?= h($selectedFile['name']) ?>? This cannot be undone."
                  data-confirm-ok="Clear File"
                  data-confirm-variant="danger"
                >
                  <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
                  <input type="hidden" name="action" value="clear_file">
                  <input type="hidden" name="file" value="<?= h($selectedFile['name']) ?>">
                  <button type="submit" class="btn btn-outline btn-sm syslog-btn-danger">Clear</button>
                </form>

                <form
                  method="POST"
                  action="system-logs.php"
                  data-confirm-title="Delete Log File?"
                  data-confirm="Permanently delete <?= h($selectedFile['name']) ?> from storage/logs/?"
                  data-confirm-ok="Delete File"
                  data-confirm-variant="danger"
                >
                  <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
                  <input type="hidden" name="action" value="delete_file">
                  <input type="hidden" name="file" value="<?= h($selectedFile['name']) ?>">
                  <button type="submit" class="btn btn-outline btn-sm syslog-btn-danger">Delete</button>
                </form>
              <?php endif; ?>
            <?php endif; ?>
          </div>
        </div>

        <div class="syslog-meta-bar">
          <span class="syslog-meta-chip">Channel: <?= h(lt_log_channel()) ?></span>
          <span class="syslog-meta-chip">Min Level: <?= h(strtoupper(lt_log_min_level())) ?></span>
          <span class="syslog-meta-chip">Env: <?= h(lt_log_app_env()) ?></span>
          <?php if ($selectedFile !== null): ?>
            <span class="syslog-meta-chip">File Size: <?= h(format_bytes($selectedFile['size'])) ?></span>
            <span class="syslog-meta-chip">Entries: <?= number_format($totalEntries) ?></span>
          <?php endif; ?>
        </div>

        <?php if ($truncated): ?>
          <div class="admin-alert admin-alert-error" role="status" style="margin-bottom:1rem;">
            Showing the most recent 2 MB of <strong><?= h($selectedFile['name']) ?></strong>. Download the raw file to inspect older entries.
          </div>
        <?php endif; ?>

        <?php if ($selectedFile !== null): ?>
          <div class="syslog-level-strip" aria-label="Filter by log level">
            <a
              href="<?= h(build_syslog_query(['level' => '', 'page' => 1])) ?>"
              class="syslog-level-chip syslog-lvl-debug<?= $level === '' ? ' is-active' : '' ?>"
            >
              ALL <span class="syslog-level-count"><?= number_format($totalEntries) ?></span>
            </a>
            <?php foreach ($LEVEL_LABELS as $lvlKey => $lvlLabel): ?>
              <?php if ($levelCounts[$lvlKey] > 0 || $level === $lvlKey): ?>
                <a
                  href="<?= h(build_syslog_query(['level' => $lvlKey, 'page' => 1])) ?>"
                  class="syslog-level-chip syslog-lvl-<?= h($lvlKey) ?><?= $level === $lvlKey ? ' is-active' : '' ?>"
                >
                  <?= h($lvlLabel) ?> <span class="syslog-level-count"><?= number_format($levelCounts[$lvlKey]) ?></span>
                </a>
              <?php endif; ?>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>

        <form method="GET" action="system-logs.php" class="audit-filter-bar">
          <?php if ($perPage !== 25): ?>
            <input type="hidden" name="per_page" value="<?= $perPage ?>">
          <?php endif; ?>

          <div class="audit-filter-field">
            <label for="syslogFile">Log File</label>
            <select id="syslogFile" name="file" onchange="this.form.submit()">
              <?php if (empty($logFiles)): ?>
                <option value="">No log files yet</option>
              <?php else: ?>
                <?php foreach ($logFiles as $lf): ?>
                  <option value="<?= h($lf['name']) ?>"<?= ($selectedFile !== null && $selectedFile['name'] === $lf['name']) ? ' selected' : '' ?>>
                    <?= h($lf['name']) ?> (<?= h(format_bytes($lf['size'])) ?>)
                  </option>
                <?php endforeach; ?>
              <?php endif; ?>
            </select>
          </div>

          <div class="audit-filter-field">
            <label for="syslogLevel">Level</label>
            <select id="syslogLevel" name="level">
              <option value="">All Levels</option>
              <?php foreach ($LEVEL_LABELS as $lvlKey => $lvlLabel): ?>
                <option value="<?= h($lvlKey) ?>"<?= $level === $lvlKey ? ' selected' : '' ?>><?= h($lvlLabel) ?></option>
              <?php endforeach; ?>
            </select>
          </div>

          <div class="audit-filter-field audit-filter-search">
            <label for="syslogSearch">Search</label>
            <input type="search" id="syslogSearch" name="q" value="<?= h($q) ?>" placeholder="Message, exception, file path, IP, or URI...">
          </div>

          <div class="audit-filter-submit">
            <button type="submit" class="btn btn-primary btn-sm">Apply</button>
            <?php if ($hasActiveFilters): ?>
              <a href="<?= h(build_syslog_query(['q' => '', 'level' => '', 'page' => 1])) ?>" class="btn btn-outline btn-sm">Clear</a>
            <?php endif; ?>
          </div>
        </form>

        <?php if (empty($pagedEntries)): ?>
          <div class="audit-empty">
            <p><strong>No system log entries found<?= $hasActiveFilters ? ' for the selected filters' : ' yet' ?>.</strong></p>
            <p class="muted-cell">PHP errors, uncaught exceptions, database/API failures, and explicit <code>lt_log()</code> calls are recorded automatically in <code>storage/logs/</code>. Click <strong>Write Test Entry</strong> above to verify logging.</p>
          </div>
        <?php else: ?>
          <div class="table-wrap">
            <table class="admin-table audit-table">
              <thead>
                <tr>
                  <th>Date &amp; Time</th>
                  <th>Level</th>
                  <th>Message, Context &amp; Stack Trace</th>
                </tr>
              </thead>
              <tbody>
                <?php foreach ($pagedEntries as $entry): ?>
                  <?php
                    $lvlKey   = (string)($entry['level'] ?? 'info');
                    $lvlLabel = $LEVEL_LABELS[$lvlKey] ?? strtoupper($lvlKey);
                    $tsRaw    = (string)($entry['timestamp'] ?? '');
                    $tsUnix   = $tsRaw !== '' ? strtotime($tsRaw) : false;
                    $tsDate   = $tsUnix !== false ? date('M j, Y', $tsUnix) : $tsRaw;
                    $tsTime   = $tsUnix !== false ? date('H:i:s', $tsUnix) : '';
                    $ctx      = $entry['context'] ?? null;
                    $trace    = (string)($entry['stacktrace'] ?? '');
                  ?>
                  <tr>
                    <td data-label="Date &amp; Time" class="audit-ts-cell">
                      <strong><?= h($tsDate) ?></strong>
                      <?php if ($tsTime !== ''): ?>
                        <small><?= h($tsTime) ?></small>
                      <?php endif; ?>
                    </td>
                    <td data-label="Level">
                      <span class="syslog-badge syslog-lvl-<?= h($lvlKey) ?>"><?= h($lvlLabel) ?></span>
                      <div><span class="syslog-env-pill"><?= h((string)($entry['env'] ?? 'local')) ?></span></div>
                    </td>
                    <td data-label="Message" class="cell-full">
                      <div class="syslog-msg"><?= h((string)($entry['message'] ?? '')) ?></div>

                      <?php if (is_array($ctx) && $ctx !== []): ?>
                        <details class="syslog-details">
                          <summary>Context (<?= count($ctx) ?> fields)</summary>
                          <pre class="syslog-pre"><?= h((string)json_encode($ctx, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) ?></pre>
                        </details>
                      <?php endif; ?>

                      <?php if ($trace !== ''): ?>
                        <details class="syslog-details">
                          <summary>Stack Trace</summary>
                          <pre class="syslog-pre"><?= h($trace) ?></pre>
                        </details>
                      <?php endif; ?>
                    </td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        <?php endif; ?>

        <nav class="audit-pagination" aria-label="System logs pagination">
          <div class="audit-pagination-meta">
            <span class="audit-page-info">
              <?php if ($totalFiltered > 0): ?>
                Showing <strong><?= number_format($rangeStart) ?>&ndash;<?= number_format($rangeEnd) ?></strong> of <strong><?= number_format($totalFiltered) ?></strong>
              <?php else: ?>
                Showing <strong>0</strong> of <strong>0</strong>
              <?php endif; ?>
            </span>

            <form method="GET" action="system-logs.php" class="audit-per-page-form">
              <?php if ($selectedFile !== null): ?><input type="hidden" name="file" value="<?= h($selectedFile['name']) ?>"><?php endif; ?>
              <?php if ($q !== ''): ?><input type="hidden" name="q" value="<?= h($q) ?>"><?php endif; ?>
              <?php if ($level !== ''): ?><input type="hidden" name="level" value="<?= h($level) ?>"><?php endif; ?>
              <label for="syslogPerPage">Rows</label>
              <select id="syslogPerPage" name="per_page" onchange="this.form.submit()">
                <?php foreach ($allowedPerPage as $opt): ?>
                  <option value="<?= $opt ?>"<?= $perPage === $opt ? ' selected' : '' ?>><?= $opt ?></option>
                <?php endforeach; ?>
              </select>
            </form>
          </div>

          <?php if ($totalPages > 1): ?>
            <div class="audit-pagination-controls">
              <?php if ($page > 1): ?>
                <a href="<?= h(build_syslog_query(['page' => $page - 1])) ?>" class="audit-page-btn" rel="prev">&lsaquo; Prev</a>
              <?php else: ?>
                <span class="audit-page-btn is-disabled" aria-disabled="true">&lsaquo; Prev</span>
              <?php endif; ?>

              <div class="audit-page-numbers">
                <?php foreach (build_page_numbers($page, $totalPages) as $p): ?>
                  <?php if ($p === '...'): ?>
                    <span class="audit-page-ellipsis" aria-hidden="true">&hellip;</span>
                  <?php elseif ((int)$p === $page): ?>
                    <span class="audit-page-num is-current" aria-current="page"><?= (int)$p ?></span>
                  <?php else: ?>
                    <a href="<?= h(build_syslog_query(['page' => (int)$p])) ?>" class="audit-page-num"><?= (int)$p ?></a>
                  <?php endif; ?>
                <?php endforeach; ?>
              </div>

              <?php if ($page < $totalPages): ?>
                <a href="<?= h(build_syslog_query(['page' => $page + 1])) ?>" class="audit-page-btn" rel="next">Next &rsaquo;</a>
              <?php else: ?>
                <span class="audit-page-btn is-disabled" aria-disabled="true">Next &rsaquo;</span>
              <?php endif; ?>
            </div>
          <?php endif; ?>
        </nav>
      </section>

    </div>
  </main>

  <script src="../assets/js/confirm-modal.js"></script>
  <script>
    (function () {
      const accountMenu = document.getElementById('adminAccountMenu');
      const accountTrigger = document.getElementById('adminAccountTrigger');
      const accountDropdown = document.getElementById('adminAccountDropdown');
      if (accountMenu && accountTrigger && accountDropdown) {
        function closeAccountMenu() {
          accountDropdown.hidden = true;
          accountTrigger.setAttribute('aria-expanded', 'false');
          accountMenu.classList.remove('is-open');
        }
        function toggleAccountMenu() {
          const nextOpen = accountDropdown.hidden;
          accountDropdown.hidden = !nextOpen;
          accountTrigger.setAttribute('aria-expanded', nextOpen ? 'true' : 'false');
          accountMenu.classList.toggle('is-open', nextOpen);
        }
        accountTrigger.addEventListener('click', function (e) {
          e.stopPropagation();
          toggleAccountMenu();
        });
        accountDropdown.addEventListener('click', function (e) {
          if (e.target.closest('a[role="menuitem"]')) {
            closeAccountMenu();
          }
        });
        document.addEventListener('click', function (e) {
          if (!accountDropdown.hidden && !accountMenu.contains(e.target)) {
            closeAccountMenu();
          }
        });
        document.addEventListener('keydown', function (e) {
          if (e.key === 'Escape' && !accountDropdown.hidden) {
            closeAccountMenu();
            accountTrigger.focus();
          }
        });
      }
    })();
  </script>
  <script src="../assets/js/assistant.js" data-api-url="../api/assistant.php" defer></script>
  <script src="https://cdn.jsdelivr.net/npm/sienna-accessibility/dist/sienna-accessibility.umd.js" defer></script>
  <script src="../assets/js/sienna-enhancements.js"></script>
</body>
</html>

