<?php
/**
 * Leafs & Thread — System Audit Logs
 * Protected by PHP session authentication (approved managers only).
 * Displays a searchable, filterable, exportable trail of manager actions,
 * authentication events, and order activity across the system.
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/config/db.php';

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
$sessionExpired = start_secure_session();

if (empty($_SESSION['admin_id'])) {
    header('Location: admin-auth.php?mode=login&next=audit-logs.php' . ($sessionExpired ? '&expired=1' : ''));
    exit;
}

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrfToken = (string)$_SESSION['csrf_token'];

$adminId       = (int)$_SESSION['admin_id'];
$adminName     = (string)($_SESSION['admin_name'] ?? 'Manager');
$adminEmail    = (string)($_SESSION['admin_email'] ?? '');
$adminRole     = (string)($_SESSION['admin_role'] ?? 'Manager');
$isMainManager = false;

$CATEGORY_LABELS = [
    'auth'     => 'Auth & Security',
    'products' => 'Products',
    'orders'   => 'Orders',
    'vouchers' => 'Vouchers',
    'reviews'  => 'Reviews',
    'settings' => 'Settings',
    'managers' => 'Managers',
];

$q        = trim((string)($_GET['q'] ?? ''));
$category = strtolower(trim((string)($_GET['category'] ?? '')));
if (!array_key_exists($category, $CATEGORY_LABELS)) {
    $category = '';
}
$actor    = trim((string)($_GET['actor'] ?? ''));
$dateFrom = trim((string)($_GET['from'] ?? ''));
$dateTo   = trim((string)($_GET['to'] ?? ''));
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom)) {
    $dateFrom = '';
}
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo)) {
    $dateTo = '';
}

$allowedPerPage = [10, 25, 50, 100];
$perPage = (int)($_GET['per_page'] ?? 10);
if (!in_array($perPage, $allowedPerPage, true)) {
    $perPage = 10;
}
$page   = max(1, (int)($_GET['page'] ?? 1));
$export = trim((string)($_GET['export'] ?? ''));

$logs          = [];
$actors        = [];
$totalFiltered = 0;
$totalPages    = 1;
$offset        = 0;
$dbError        = '';

try {
    $pdo = get_db(false);
    ensure_portal_tables($pdo);

    // Verify current session manager is still approved and session version matches
    $meStmt = $pdo->prepare('SELECT id, full_name, email, role, status, session_version FROM admins WHERE id = :id LIMIT 1');
    $meStmt->execute([':id' => $adminId]);
    $currentAdmin = $meStmt->fetch();

    $sessVer = (int)($_SESSION['admin_session_version'] ?? 0);
    $dbVer   = (int)($currentAdmin['session_version'] ?? 1);
    if (!$currentAdmin || ($currentAdmin['status'] ?? '') !== 'approved' || ($sessVer > 0 && $sessVer !== $dbVer)) {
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

    // Build WHERE clause from active filters
    $where  = [];
    $params = [];

    if ($category !== '') {
        $where[]             = 'category = :category';
        $params[':category'] = $category;
    }
    if ($actor !== '') {
        $where[]          = 'actor_name = :actor';
        $params[':actor'] = $actor;
    }
    if ($dateFrom !== '') {
        $where[]              = 'created_at >= :date_from';
        $params[':date_from'] = $dateFrom . ' 00:00:00';
    }
    if ($dateTo !== '') {
        $where[]            = 'created_at <= :date_to';
        $params[':date_to'] = $dateTo . ' 23:59:59';
    }
    if ($q !== '') {
        $like = '%' . $q . '%';
        $where[] = '(actor_name LIKE :q1 OR actor_email LIKE :q2 OR action LIKE :q3 OR target_id LIKE :q4 OR details LIKE :q5)';
        $params[':q1'] = $like;
        $params[':q2'] = $like;
        $params[':q3'] = $like;
        $params[':q4'] = $like;
        $params[':q5'] = $like;
    }

    $whereSql = $where !== [] ? ('WHERE ' . implode(' AND ', $where)) : '';

    // CSV Export (respects current filters, capped at 5000 most recent rows)
    if ($export === 'csv') {
        $csvStmt = $pdo->prepare(
            "SELECT id, created_at, actor_name, actor_email, actor_role, category, action, target_type, target_id, details
             FROM audit_logs
             {$whereSql}
             ORDER BY created_at DESC, id DESC
             LIMIT 5000"
        );
        $csvStmt->execute($params);

        $csvSafe = static function ($val): string {
            $s = (string)($val ?? '');
            if ($s !== '' && in_array($s[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
                return "'" . $s;
            }
            return $s;
        };

        $filename = 'leafs-and-thread-audit-logs-' . date('Y-m-d_His') . '.csv';
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('X-Content-Type-Options: nosniff');

        $out = fopen('php://output', 'wb');
        if ($out !== false) {
            fwrite($out, "\xEF\xBB\xBF"); // UTF-8 BOM for Excel (preserves ₱)
            fputcsv($out, ['ID', 'Date & Time', 'Actor', 'Email', 'Role', 'Category', 'Action', 'Target Type', 'Target ID', 'Details']);
            while (($r = $csvStmt->fetch()) !== false) {
                $tsRaw = (string)($r['created_at'] ?? '');
                $tsFmt = ($tsRaw !== '' && strtotime($tsRaw) !== false)
                    ? date('M j, Y g:i A', strtotime($tsRaw))
                    : $tsRaw;
                fputcsv($out, [
                    (int)$r['id'],
                    $csvSafe($tsFmt),
                    $csvSafe($r['actor_name']),
                    $csvSafe($r['actor_email']),
                    $csvSafe($r['actor_role']),
                    $csvSafe($r['category']),
                    $csvSafe($r['action']),
                    $csvSafe($r['target_type']),
                    $csvSafe($r['target_id']),
                    $csvSafe($r['details']),
                ]);
            }
            fclose($out);
        }
        exit;
    }

    // Distinct actors for filter dropdown
    $actors = $pdo->query(
        'SELECT DISTINCT actor_name FROM audit_logs WHERE actor_name <> "" ORDER BY actor_name ASC'
    )->fetchAll(PDO::FETCH_COLUMN);

    // Filtered count & pagination
    $cntStmt = $pdo->prepare("SELECT COUNT(*) FROM audit_logs {$whereSql}");
    $cntStmt->execute($params);
    $totalFiltered = (int)$cntStmt->fetchColumn();
    $totalPages    = max(1, (int)ceil($totalFiltered / $perPage));
    if ($page > $totalPages) {
        $page = $totalPages;
    }
    $offset = ($page - 1) * $perPage;

    $listStmt = $pdo->prepare(
        "SELECT id, actor_id, actor_name, actor_email, actor_role, category, action, target_type, target_id, details, ip_address, created_at
         FROM audit_logs
         {$whereSql}
         ORDER BY created_at DESC, id DESC
         LIMIT :lim OFFSET :off"
    );
    foreach ($params as $k => $v) {
        $listStmt->bindValue($k, $v);
    }
    $listStmt->bindValue(':lim', $perPage, PDO::PARAM_INT);
    $listStmt->bindValue(':off', $offset, PDO::PARAM_INT);
    $listStmt->execute();
    $logs = $listStmt->fetchAll();
} catch (Throwable $e) {
    lt_log_exception($e, 'Audit logs page error');
    $dbError = 'Could not load audit logs. Please ensure MySQL is running and "leafs_and_thread_db" is accessible.';
}

function h(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
}

function build_audit_query(array $overrides = []): string
{
    global $q, $category, $actor, $dateFrom, $dateTo, $page, $perPage;
    $params = [
        'q'        => $q,
        'category' => $category,
        'actor'    => $actor,
        'from'     => $dateFrom,
        'to'       => $dateTo,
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
    return 'audit-logs.php' . ($qs !== '' ? '?' . $qs : '');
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

$rangeStart = $totalFiltered > 0 ? ($offset + 1) : 0;
$rangeEnd   = $totalFiltered > 0 ? min($totalFiltered, $offset + count($logs)) : 0;

$hasActiveFilters = ($q !== '' || $category !== '' || $actor !== '' || $dateFrom !== '' || $dateTo !== '');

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
  <title>Audit Logs | Leafs &amp; Thread</title>

  <link rel="icon" type="image/png" href="../assets/logo.png">
  <link rel="apple-touch-icon" href="../assets/logo.png">
  <link rel="manifest" href="../manifest.json" crossorigin="use-credentials">

  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Cormorant+Garamond:ital,wght@0,500;0,600;0,700;1,400;1,500;1,600;1,700&family=DM+Sans:ital,opsz,wght@0,9..40,400;0,9..40,500;0,9..40,600;0,9..40,700;1,9..40,400&family=Roboto:wght@400;500;600;700&display=swap" rel="stylesheet">

  <link rel="stylesheet" href="../assets/css/style.css?v=<?= (int)@filemtime(dirname(__DIR__) . '/assets/css/style.css') ?>">
</head>
<body class="admin-page">

  <!-- ================= ADMIN NAVBAR ================= -->
  <header class="navbar admin-navbar">
    <nav class="nav-container" aria-label="Manager navigation">
      <a href="admin.php" class="brand">
        <img src="../assets/logo.png" alt="Leafs &amp; Thread logo" class="brand-icon">
        <span class="brand-lockup">
          <span class="brand-text">Leafs <em>&amp;</em> Thread</span>
          <span class="brand-sub">Audit Logs</span>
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

            <a href="audit-logs.php" class="admin-account-item admin-account-item-active" role="menuitem" aria-current="page">
              <svg class="admin-account-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path>
                <polyline points="14 2 14 8 20 8"></polyline>
                <line x1="8" y1="13" x2="16" y2="13"></line>
                <line x1="8" y1="17" x2="13" y2="17"></line>
              </svg>
              <span>Audit Logs</span>
            </a>

            <div class="admin-account-divider" role="separator"></div>

            <form
              method="POST"
              action="admin-logout.php"
              data-confirm-title="Log Out?"
              data-confirm="Are you sure you want to log out of the Manager Portal?"
              data-confirm-ok="Log Out"
              data-confirm-variant="danger"
            >
              <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
              <button type="submit" class="admin-account-item admin-account-item-danger" role="menuitem" style="width:100%;background:none;border:0;text-align:left;cursor:pointer;">
                <svg class="admin-account-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                  <path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"></path>
                  <polyline points="16 17 21 12 16 7"></polyline>
                  <line x1="21" y1="12" x2="9" y2="12"></line>
                </svg>
                <span>Log Out</span>
              </button>
            </form>
          </div>
        </div>
      </div>
    </nav>
  </header>

  <main class="admin-main">
    <div class="container">

      <header class="admin-header audit-header">
        <div>
          <p class="eyebrow">System Activity &amp; Accountability</p>
          <h1>Audit <em>Logs</em></h1>
        </div>
        <div class="audit-header-actions">
          <a href="admin.php" class="portal-back-link audit-back-btn">
            <svg class="ui-icon ui-icon-back" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
              <path d="M19 12H5"/>
              <path d="M12 19l-7-7 7-7"/>
            </svg>
            <span>Back to Dashboard</span>
          </a>
          <a href="<?= h(build_audit_query(['export' => 'csv', 'page' => null])) ?>" class="btn btn-primary audit-export-btn">
            <svg class="ui-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
              <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/>
              <polyline points="7 10 12 15 17 10"/>
              <line x1="12" y1="15" x2="12" y2="3"/>
            </svg>
            <span>Export CSV</span>
          </a>
        </div>
      </header>

      <?php if ($dbError !== ''): ?>
        <div class="alert alert-error" role="alert"><?= h($dbError) ?></div>
      <?php endif; ?>

      <!-- Filters & Activity Table -->
      <section class="admin-panel audit-panel" id="auditPanel" aria-label="Audit trail records">
        <div class="audit-loading-overlay" id="auditLoadingOverlay" role="status" aria-live="polite" hidden>
          <div class="audit-loading-card">
            <span class="audit-loading-spinner" aria-hidden="true"></span>
            <span class="audit-loading-text" id="auditLoadingText">Loading audit logs…</span>
          </div>
        </div>

        <form method="GET" action="audit-logs.php" class="audit-filter-bar">
          <?php if ($perPage !== 25): ?>
            <input type="hidden" name="per_page" value="<?= $perPage ?>">
          <?php endif; ?>
          <div class="audit-filter-field audit-filter-search">
            <label for="auditSearch">Search</label>
            <input
              type="search"
              id="auditSearch"
              name="q"
              value="<?= h($q) ?>"
              placeholder="Search action, manager, SKU, tracking ID, details…"
            >
          </div>

          <div class="audit-filter-field">
            <label for="auditCategory">Category</label>
            <select id="auditCategory" name="category">
              <option value="">All Categories</option>
              <?php foreach ($CATEGORY_LABELS as $catKey => $catLabel): ?>
                <option value="<?= h($catKey) ?>"<?= $category === $catKey ? ' selected' : '' ?>><?= h($catLabel) ?></option>
              <?php endforeach; ?>
            </select>
          </div>

          <div class="audit-filter-field">
            <label for="auditActor">Actor</label>
            <select id="auditActor" name="actor">
              <option value="">All Actors</option>
              <?php foreach ($actors as $actorOption): ?>
                <option value="<?= h((string)$actorOption) ?>"<?= $actor === (string)$actorOption ? ' selected' : '' ?>><?= h((string)$actorOption) ?></option>
              <?php endforeach; ?>
            </select>
          </div>

          <div class="audit-filter-field">
            <label for="auditFrom">From Date</label>
            <input type="date" id="auditFrom" name="from" value="<?= h($dateFrom) ?>">
          </div>

          <div class="audit-filter-field">
            <label for="auditTo">To Date</label>
            <input type="date" id="auditTo" name="to" value="<?= h($dateTo) ?>">
          </div>

          <div class="audit-filter-submit">
            <button type="submit" class="btn btn-primary btn-sm">Apply</button>
            <?php if ($hasActiveFilters): ?>
              <a href="audit-logs.php" class="btn btn-outline btn-sm audit-clear-btn" title="Clear all filters" aria-label="Clear all filters">Clear</a>
            <?php endif; ?>
          </div>
        </form>

        <?php if (empty($logs)): ?>
          <div class="audit-empty">
            <p><strong>No audit logs found<?= $hasActiveFilters ? ' for the selected filters' : ' yet' ?>.</strong></p>
            <p class="muted-cell">Actions performed by managers (logins, product edits, order updates, vouchers, shipping rates, and approvals) and new customer orders will appear here automatically.</p>
          </div>
        <?php else: ?>
          <div class="table-wrap">
            <table class="admin-table audit-table">
              <thead>
                <tr>
                  <th>Date &amp; Time</th>
                  <th>Actor</th>
                  <th>Category</th>
                  <th>Action &amp; Target</th>
                  <th>Details</th>
                </tr>
              </thead>
              <tbody>
                <?php foreach ($logs as $row): ?>
                  <?php
                    $catKey   = strtolower((string)($row['category'] ?? 'system'));
                    $catLabel = $CATEGORY_LABELS[$catKey] ?? ucfirst($catKey);
                    $roleText = (string)($row['actor_role'] ?? 'System');
                    $isMainRow = ($roleText === 'Main Manager');
                    $tsRaw    = (string)($row['created_at'] ?? '');
                    $tsUnix   = $tsRaw !== '' ? strtotime($tsRaw) : false;
                    $tsDate   = $tsUnix !== false ? date('M j, Y', $tsUnix) : $tsRaw;
                    $tsTime   = $tsUnix !== false ? date('g:i A', $tsUnix) : '';
                  ?>
                  <tr>
                    <td data-label="Date &amp; Time" class="audit-ts-cell">
                      <strong><?= h($tsDate) ?></strong>
                      <?php if ($tsTime !== ''): ?>
                        <small><?= h($tsTime) ?></small>
                      <?php endif; ?>
                    </td>
                    <td data-label="Actor">
                      <div class="audit-actor">
                        <strong><?= h((string)$row['actor_name']) ?></strong>
                        <span class="role-badge<?= $isMainRow ? ' role-badge-main' : '' ?>"><?= h($roleText) ?></span>
                      </div>
                      <?php if (!empty($row['actor_email'])): ?>
                        <small class="muted-cell"><?= h((string)$row['actor_email']) ?></small>
                      <?php endif; ?>
                    </td>
                    <td data-label="Category">
                      <span class="audit-cat-pill audit-cat-<?= h($catKey) ?>"><?= h($catLabel) ?></span>
                    </td>
                    <td data-label="Action">
                      <strong><?= h((string)$row['action']) ?></strong>
                      <?php if (!empty($row['target_id'])): ?>
                        <div class="audit-target-wrap">
                          <code class="audit-target-code"><?= h((string)$row['target_id']) ?></code>
                        </div>
                      <?php endif; ?>
                    </td>
                    <td data-label="Details" class="cell-full audit-details-cell">
                      <?= h((string)($row['details'] ?? '—')) ?>
                    </td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        <?php endif; ?>

        <?php if ($totalFiltered > 10): ?>
        <nav class="audit-pagination" aria-label="Audit logs pagination">
          <div class="audit-pagination-meta">
            <span class="audit-page-info">
              <?php if ($totalFiltered > 0): ?>
                Showing <strong><?= number_format($rangeStart) ?>&ndash;<?= number_format($rangeEnd) ?></strong> of <strong><?= number_format($totalFiltered) ?></strong>
              <?php else: ?>
                Showing <strong>0</strong> of <strong>0</strong>
              <?php endif; ?>
            </span>

            <form method="GET" action="audit-logs.php" class="audit-per-page-form">
              <?php if ($q !== ''): ?><input type="hidden" name="q" value="<?= h($q) ?>"><?php endif; ?>
              <?php if ($category !== ''): ?><input type="hidden" name="category" value="<?= h($category) ?>"><?php endif; ?>
              <?php if ($actor !== ''): ?><input type="hidden" name="actor" value="<?= h($actor) ?>"><?php endif; ?>
              <?php if ($dateFrom !== ''): ?><input type="hidden" name="from" value="<?= h($dateFrom) ?>"><?php endif; ?>
              <?php if ($dateTo !== ''): ?><input type="hidden" name="to" value="<?= h($dateTo) ?>"><?php endif; ?>
              <label for="auditPerPage">Rows:</label>
              <select id="auditPerPage" name="per_page">
                <?php foreach ($allowedPerPage as $opt): ?>
                  <option value="<?= $opt ?>"<?= $perPage === $opt ? ' selected' : '' ?>><?= $opt ?></option>
                <?php endforeach; ?>
              </select>
            </form>
          </div>

          <div class="audit-pagination-controls">
            <?php if ($page > 1): ?>
              <a href="<?= h(build_audit_query(['page' => $page - 1])) ?>" class="audit-page-btn" aria-label="Previous page">&larr; Prev</a>
            <?php else: ?>
              <span class="audit-page-btn is-disabled" aria-disabled="true">&larr; Prev</span>
            <?php endif; ?>

            <div class="audit-page-numbers">
              <?php foreach (build_page_numbers($page, $totalPages) as $pNum): ?>
                <?php if ($pNum === '...'): ?>
                  <span class="audit-page-ellipsis" aria-hidden="true">&hellip;</span>
                <?php elseif ((int)$pNum === $page): ?>
                  <span class="audit-page-num is-active" aria-current="page"><?= (int)$pNum ?></span>
                <?php else: ?>
                  <a href="<?= h(build_audit_query(['page' => (int)$pNum])) ?>" class="audit-page-num"><?= (int)$pNum ?></a>
                <?php endif; ?>
              <?php endforeach; ?>
            </div>

            <?php if ($page < $totalPages): ?>
              <a href="<?= h(build_audit_query(['page' => $page + 1])) ?>" class="audit-page-btn" aria-label="Next page">Next &rarr;</a>
            <?php else: ?>
              <span class="audit-page-btn is-disabled" aria-disabled="true">Next &rarr;</span>
            <?php endif; ?>
          </div>
        </nav>
        <?php endif; ?>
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

      const auditPanel = document.getElementById('auditPanel');
      const loadingOverlay = document.getElementById('auditLoadingOverlay');
      const loadingText = document.getElementById('auditLoadingText');
      if (auditPanel && loadingOverlay) {
        function isModifiedClick(e) {
          return e.defaultPrevented || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey;
        }
        function showLoading(message) {
          if (loadingText && message) {
            loadingText.textContent = message;
          }
          auditPanel.classList.add('is-loading');
          auditPanel.setAttribute('aria-busy', 'true');
          loadingOverlay.hidden = false;
        }
        function hideLoading() {
          auditPanel.classList.remove('is-loading');
          auditPanel.removeAttribute('aria-busy');
          loadingOverlay.hidden = true;
        }

        auditPanel.addEventListener('click', function (e) {
          if (isModifiedClick(e)) return;
          const pageLink = e.target.closest('a.audit-page-btn, a.audit-page-num');
          if (pageLink) {
            showLoading('Loading page…');
            return;
          }
          const clearLink = e.target.closest('a.audit-clear-btn');
          if (clearLink) {
            showLoading('Clearing filters…');
          }
        });

        const filterForm = auditPanel.querySelector('form.audit-filter-bar');
        if (filterForm) {
          filterForm.addEventListener('submit', function () {
            showLoading('Applying filters…');
          });
        }

        const perPageSelect = document.getElementById('auditPerPage');
        if (perPageSelect && perPageSelect.form) {
          perPageSelect.addEventListener('change', function () {
            showLoading('Updating rows…');
            perPageSelect.form.submit();
          });
        }

        window.addEventListener('pageshow', hideLoading);
      }
    })();
  </script>
  <script src="../assets/js/assistant.js" data-api-url="../api/assistant.php" defer></script>
  <script src="https://cdn.jsdelivr.net/npm/sienna-accessibility@2.2.333/dist/sienna-accessibility.umd.js" integrity="sha384-0KH2WYpIKGviyNd2L73jN0B5O/d6vMdncUyRe/ZuE1f9wLaExDOAJE6OH5TQRtOQ" crossorigin="anonymous" defer></script>
  <script src="../assets/js/sienna-enhancements.js" defer></script>
</body>
</html>

