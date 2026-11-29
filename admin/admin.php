<?php
/**
 * Leafs & Thread — Manager / Admin Dashboard
 * Protected by PHP session authentication.
 * - All approved managers can add/delete products and inspect customer orders.
 * - Only the Main Manager (configured in .env) can approve or reject manager applications.
 */

declare(strict_types=1);

session_set_cookie_params([
    'httponly' => true,
    'samesite' => 'Lax',
]);
session_start();

if (empty($_SESSION['admin_id'])) {
    header('Location: admin-auth.php?mode=login');
    exit;
}

require_once dirname(__DIR__) . '/config/db.php';

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['csrf_token'];

$adminId    = (int)$_SESSION['admin_id'];
$adminName  = (string)($_SESSION['admin_name'] ?? 'Manager');
$adminEmail = (string)($_SESSION['admin_email'] ?? '');
$adminRole  = (string)($_SESSION['admin_role'] ?? 'Manager');
$isMainManager = false;

$flashSuccess = '';
$flashError   = '';

$ART_OPTIONS = [
    'jacket'   => 'Utility Jacket',
    'shirt'    => 'Organic Linen Shirt',
    'trousers' => 'Relaxed Trousers',
    'tote'     => 'Katsa Tote Bag',
    'skirt'    => 'Wrap Midi Skirt',
    'hat'      => 'Patchwork Bucket Hat',
];

$products     = [];
$orders       = [];
$managers     = [];
$pendingCount = 0;
$totalRevenue = 0.0;
$gcashCount   = 0;
$codCount     = 0;

function save_product_image(array $file, string $prefix, ?string &$errorMsg): ?string
{
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        return null;
    }
    if (($file['error'] ?? UPLOAD_ERR_OK) !== UPLOAD_ERR_OK) {
        $errorMsg = 'Image upload failed. Please try another file.';
        return null;
    }
    if (($file['size'] ?? 0) > 5 * 1024 * 1024) {
        $errorMsg = 'Product image must be 5 MB or smaller.';
        return null;
    }

    $tmpPath = (string)($file['tmp_name'] ?? '');
    if ($tmpPath === '' || !is_uploaded_file($tmpPath)) {
        $errorMsg = 'Invalid uploaded image.';
        return null;
    }

    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime  = (string)$finfo->file($tmpPath);
    $extMap = [
        'image/jpeg' => 'jpg',
        'image/png'  => 'png',
        'image/webp' => 'webp',
    ];
    if (!isset($extMap[$mime])) {
        $errorMsg = 'Only JPG, PNG, and WEBP product photos are allowed.';
        return null;
    }

    $uploadDir = dirname(__DIR__) . '/assets/products';
    if (!is_dir($uploadDir) && !mkdir($uploadDir, 0755, true) && !is_dir($uploadDir)) {
        $errorMsg = 'Could not create assets/products directory.';
        return null;
    }

    $filename = $prefix . '-' . bin2hex(random_bytes(6)) . '.' . $extMap[$mime];
    $destPath = $uploadDir . '/' . $filename;

    if (!move_uploaded_file($tmpPath, $destPath)) {
        $errorMsg = 'Could not save uploaded image.';
        return null;
    }

    return 'assets/products/' . $filename;
}

try {
    $pdo = get_db(false);
    ensure_portal_tables($pdo);

    // Verify the current session user is still approved in the database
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

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $token  = (string)($_POST['csrf_token'] ?? '');
        $action = (string)($_POST['action'] ?? '');

        if (!hash_equals($csrfToken, $token)) {
            $flashError = 'Security token mismatch. Please try again.';
        } elseif ($action === 'add_product') {
            $name  = trim((string)($_POST['name'] ?? ''));
            $tag   = trim((string)($_POST['tag'] ?? ''));
            $badge = trim((string)($_POST['badge'] ?? ''));
            $art   = (string)($_POST['art'] ?? 'shirt');
            $desc  = trim((string)($_POST['description'] ?? ''));

            if (!array_key_exists($art, $ART_OPTIONS)) {
                $art = 'shirt';
            }

            $rawPrices = is_array($_POST['size_price'] ?? null) ? $_POST['size_price'] : [];
            $rawStocks = is_array($_POST['size_stock'] ?? null) ? $_POST['size_stock'] : [];
            $variants  = [];
            $variantErr = '';

            foreach (['S', 'M', 'L', 'XL'] as $sz) {
                $szPrice = isset($rawPrices[$sz]) && is_numeric($rawPrices[$sz]) ? round((float)$rawPrices[$sz], 2) : 0.0;
                $szStock = isset($rawStocks[$sz]) && is_numeric($rawStocks[$sz]) ? (int)$rawStocks[$sz] : -1;
                if ($szPrice <= 0 || $szPrice > 999999) {
                    $variantErr = 'Please enter a valid price (₱) for size ' . $sz . '.';
                    break;
                }
                if ($szStock < 0 || $szStock > 99999) {
                    $variantErr = 'Please enter a valid stock count (0 or more) for size ' . $sz . '.';
                    break;
                }
                $variants[$sz] = ['price' => $szPrice, 'stock' => $szStock];
            }

            if (mb_strlen($name) < 2) {
                $flashError = 'Product name must be at least 2 characters.';
            } elseif ($variantErr !== '') {
                $flashError = $variantErr;
            } elseif ($tag === '') {
                $flashError = 'Please enter an eco-fabric tag (e.g. Upcycled Katsa).';
            } elseif (mb_strlen($desc) < 10) {
                $flashError = 'Please enter a short description (at least 10 characters).';
            } else {
                $minPrice = min(array_column($variants, 'price'));
                $nextNum = (int)$pdo->query('SELECT COALESCE(MAX(id), 0) + 1 FROM products')->fetchColumn();
                $sku = sprintf('lt-%03d', $nextNum);
                $checkSku = $pdo->prepare('SELECT id FROM products WHERE sku = :sku LIMIT 1');
                while (true) {
                    $checkSku->execute([':sku' => $sku]);
                    if (!$checkSku->fetch()) {
                        break;
                    }
                    $nextNum++;
                    $sku = sprintf('lt-%03d', $nextNum);
                }

                $uploadError = null;
                $imageUrl = isset($_FILES['image'])
                    ? save_product_image($_FILES['image'], $sku . '-front', $uploadError)
                    : null;
                $backImageUrl = ($uploadError === null && isset($_FILES['back_image']))
                    ? save_product_image($_FILES['back_image'], $sku . '-back', $uploadError)
                    : null;

                if ($uploadError !== null) {
                    $flashError = $uploadError;
                } elseif ($imageUrl === null) {
                    $flashError = 'Please upload a picture of the product.';
                } else {
                    $stmt = $pdo->prepare(
                        'INSERT INTO products (sku, name, price, variants_json, tag, badge, art, image_url, back_image_url, description)
                         VALUES (:sku, :name, :price, :variants_json, :tag, :badge, :art, :image_url, :back_image_url, :description)'
                    );
                    $stmt->execute([
                        ':sku'            => $sku,
                        ':name'           => mb_substr($name, 0, 180),
                        ':price'          => number_format($minPrice, 2, '.', ''),
                        ':variants_json'  => json_encode($variants),
                        ':tag'            => mb_substr($tag, 0, 80),
                        ':badge'          => mb_substr($badge, 0, 40),
                        ':art'            => $art,
                        ':image_url'      => $imageUrl,
                        ':back_image_url' => $backImageUrl,
                        ':description'    => mb_substr($desc, 0, 1000),
                    ]);

                    $flashSuccess = 'Added "' . $name . '" (' . $sku . ') to the live storefront catalog!';
                }
            }
        } elseif ($action === 'update_variants') {
            $productId = (int)($_POST['product_id'] ?? 0);
            $rawPrices = is_array($_POST['size_price'] ?? null) ? $_POST['size_price'] : [];
            $rawStocks = is_array($_POST['size_stock'] ?? null) ? $_POST['size_stock'] : [];
            $variants  = [];
            $variantErr = '';

            foreach (['S', 'M', 'L', 'XL'] as $sz) {
                $szPrice = isset($rawPrices[$sz]) && is_numeric($rawPrices[$sz]) ? round((float)$rawPrices[$sz], 2) : 0.0;
                $szStock = isset($rawStocks[$sz]) && is_numeric($rawStocks[$sz]) ? (int)$rawStocks[$sz] : -1;
                if ($szPrice <= 0 || $szPrice > 999999) {
                    $variantErr = 'Please enter a valid price (₱) for size ' . $sz . '.';
                    break;
                }
                if ($szStock < 0 || $szStock > 99999) {
                    $variantErr = 'Please enter a valid stock count (0 or more) for size ' . $sz . '.';
                    break;
                }
                $variants[$sz] = ['price' => $szPrice, 'stock' => $szStock];
            }

            if ($productId <= 0) {
                $flashError = 'Invalid product selected.';
            } elseif ($variantErr !== '') {
                $flashError = $variantErr;
            } else {
                $minPrice = min(array_column($variants, 'price'));
                $upd = $pdo->prepare('UPDATE products SET price = :price, variants_json = :variants WHERE id = :id');
                $upd->execute([
                    ':price'    => number_format($minPrice, 2, '.', ''),
                    ':variants' => json_encode($variants),
                    ':id'       => $productId,
                ]);
                $flashSuccess = 'Updated per-size pricing and stock.';
            }
        } elseif ($action === 'delete_product') {
            $productId = (int)($_POST['product_id'] ?? 0);
            if ($productId > 0) {
                $del = $pdo->prepare('DELETE FROM products WHERE id = :id');
                $del->execute([':id' => $productId]);
                $flashSuccess = 'Product removed from the catalog.';
            }
        } elseif ($action === 'update_order_status') {
            $orderId   = (int)($_POST['order_id'] ?? 0);
            $newStatus = trim((string)($_POST['new_status'] ?? ''));
            $note      = mb_substr(trim((string)($_POST['status_note'] ?? '')), 0, 255);
            $allowed   = ['confirmed', 'shipped', 'delivered', 'rejected'];

            if ($orderId <= 0 || !in_array($newStatus, $allowed, true)) {
                $flashError = 'Invalid order status update request.';
            } else {
                $pdo->beginTransaction();
                $selOrd = $pdo->prepare('SELECT id, tracking_id, order_status, items_json FROM orders WHERE id = :id FOR UPDATE');
                $selOrd->execute([':id' => $orderId]);
                $ordRow = $selOrd->fetch();

                if (!$ordRow) {
                    $pdo->rollBack();
                    $flashError = 'Order not found.';
                } else {
                    $prevStatus = (string)($ordRow['order_status'] ?? 'pending_verification');

                    if ($prevStatus === 'rejected') {
                        $pdo->rollBack();
                        $flashError = 'Order #' . $ordRow['tracking_id'] . ' was already rejected and cannot be modified.';
                    } else {
                        // Restore per-size stock automatically when rejecting/cancelling an order
                        if ($newStatus === 'rejected') {
                            if ($note === '') {
                                $note = 'Payment reference number could not be verified.';
                            }
                            $decoded = json_decode((string)$ordRow['items_json'], true);
                            $ordItems = is_array($decoded['items'] ?? null) ? $decoded['items'] : [];
                            $restoreBySku = [];
                            foreach ($ordItems as $ci) {
                                $sku = (string)($ci['id'] ?? '');
                                $sz  = (string)($ci['size'] ?? '');
                                $qty = (int)($ci['qty'] ?? 0);
                                if ($sku !== '' && in_array($sz, ['S', 'M', 'L', 'XL'], true) && $qty > 0) {
                                    $restoreBySku[$sku][$sz] = ($restoreBySku[$sku][$sz] ?? 0) + $qty;
                                }
                            }
                            $lockP = $pdo->prepare('SELECT id, price, variants_json FROM products WHERE sku = :sku FOR UPDATE');
                            $updP  = $pdo->prepare('UPDATE products SET variants_json = :variants WHERE id = :id');
                            foreach ($restoreBySku as $sku => $szMap) {
                                $lockP->execute([':sku' => $sku]);
                                $pRow = $lockP->fetch();
                                if (!$pRow) {
                                    continue;
                                }
                                $vars = normalize_product_variants($pRow['variants_json'] ?? null, (float)$pRow['price']);
                                foreach ($szMap as $sz => $q) {
                                    $vars[$sz]['stock'] = (int)($vars[$sz]['stock'] ?? 0) + $q;
                                }
                                $updP->execute([
                                    ':variants' => json_encode($vars),
                                    ':id'       => (int)$pRow['id'],
                                ]);
                            }
                        }

                        $updOrd = $pdo->prepare(
                            'UPDATE orders SET order_status = :status, status_note = :note WHERE id = :id'
                        );
                        $updOrd->execute([
                            ':status' => $newStatus,
                            ':note'   => $note !== '' ? $note : null,
                            ':id'     => $orderId,
                        ]);
                        $pdo->commit();

                        $labels = [
                            'confirmed' => 'Payment accepted — order #' . $ordRow['tracking_id'] . ' is now ready for shipping.',
                            'shipped'   => 'Order #' . $ordRow['tracking_id'] . ' marked as Shipped.',
                            'delivered' => 'Order #' . $ordRow['tracking_id'] . ' marked as Delivered.',
                            'rejected'  => 'Order #' . $ordRow['tracking_id'] . ' rejected and item stock restored.',
                        ];
                        $flashSuccess = $labels[$newStatus] ?? 'Order updated.';
                    }
                }
            }
        } elseif ($action === 'approve_manager' || $action === 'reject_manager') {
            if (!$isMainManager) {
                $flashError = 'Only the Main Manager can approve or reject manager applications.';
            } else {
                $targetId  = (int)($_POST['manager_id'] ?? 0);
                $newStatus = $action === 'approve_manager' ? 'approved' : 'rejected';

                if ($targetId > 0 && $targetId !== $adminId) {
                    $upd = $pdo->prepare(
                        'UPDATE admins SET status = :status WHERE id = :id AND role <> "Main Manager"'
                    );
                    $upd->execute([
                        ':status' => $newStatus,
                        ':id'     => $targetId,
                    ]);
                    $flashSuccess = $newStatus === 'approved'
                        ? 'Manager application approved. They can now log in.'
                        : 'Manager application rejected / access revoked.';
                }
            }
        }
    }

    $products = $pdo->query('SELECT * FROM products ORDER BY id DESC')->fetchAll();
    $orders   = $pdo->query('SELECT * FROM orders ORDER BY created_at DESC LIMIT 100')->fetchAll();

    if ($isMainManager) {
        $managers = $pdo->query(
            'SELECT id, full_name, email, role, status, created_at
             FROM admins
             WHERE role <> "Main Manager"
             ORDER BY FIELD(status, "pending", "approved", "rejected"), created_at DESC'
        )->fetchAll();

        foreach ($managers as $m) {
            if (($m['status'] ?? '') === 'pending') {
                $pendingCount++;
            }
        }
    }

    foreach ($orders as $order) {
        if (($order['order_status'] ?? '') !== 'rejected') {
            $totalRevenue += (float)$order['total_amount'];
        }
        if (($order['payment_method'] ?? '') !== 'COD') {
            $gcashCount++;
        } else {
            $codCount++;
        }
    }
} catch (Throwable $e) {
    error_log('[Leafs & Thread] Admin dashboard error: ' . $e->getMessage());
    $flashError = 'Database error: make sure MySQL is running and "leafs_and_thread_db" is imported.';
}

function h(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
}

function peso(float $amount): string
{
    return '₱' . number_format($amount, 2);
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
  <meta name="theme-color" content="#4B5320">
  <meta name="mobile-web-app-capable" content="yes">
  <meta name="apple-mobile-web-app-status-bar-style" content="default">
  <meta name="apple-mobile-web-app-title" content="Leafs &amp; Thread">
  <title>Manager Dashboard | Leafs &amp; Thread</title>

  <link rel="icon" type="image/png" href="../assets/logo.png">
  <link rel="apple-touch-icon" href="../assets/logo.png">
  <link rel="manifest" href="../manifest.json">

  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&family=Playfair+Display:ital,wght@0,400;0,500;0,600;0,700;1,400;1,500;1,600&display=swap" rel="stylesheet">

  <link rel="stylesheet" href="../assets/css/style.css">
</head>
<body class="admin-page">

  <!-- ================= ADMIN NAVBAR ================= -->
  <header class="navbar admin-navbar">
    <nav class="nav-container" aria-label="Manager navigation">
      <a href="admin.php" class="brand">
        <img src="../assets/logo.png" alt="Leafs &amp; Thread logo" class="brand-icon">
        <span class="brand-lockup">
          <span class="brand-text">Leafs <em>&amp;</em> Thread</span>
          <span class="brand-sub">Manager Dashboard</span>
        </span>
      </a>

      <div class="admin-nav-actions">
        <span class="admin-user-pill" title="<?= h($adminEmail) ?>">
          <strong><?= h($adminName) ?></strong>
          <span class="role-badge<?= $isMainManager ? ' role-badge-main' : '' ?>"><?= h($adminRole) ?></span>
        </span>
        <a href="../pages/shop.html" class="btn btn-outline btn-sm"><span class="label-extra">View </span>Storefront</a>
        <a href="admin-logout.php" class="btn btn-primary btn-sm" data-confirm-title="Log Out?" data-confirm="Are you sure you want to log out of the Manager Dashboard?" data-confirm-ok="Log Out">Log Out</a>
      </div>
    </nav>
  </header>

  <main class="admin-main">
    <div class="container">

      <header class="admin-header">
        <div>
          <p class="eyebrow">Operations Overview</p>
          <h1>Store <em>Dashboard</em></h1>
        </div>
        <a href="../index.html" class="portal-back-link">Role Selection Portal</a>
      </header>

      <?php if ($flashSuccess !== ''): ?>
        <div class="alert alert-success" role="status"><?= h($flashSuccess) ?></div>
      <?php endif; ?>

      <?php if ($flashError !== ''): ?>
        <div class="alert alert-error" role="alert"><?= h($flashError) ?></div>
      <?php endif; ?>

      <!-- KPI Cards -->
      <section class="admin-stats<?= $isMainManager ? ' admin-stats-4' : '' ?>" aria-label="Store metrics">
        <article class="stat-card">
          <span class="stat-label">Live Products</span>
          <strong class="stat-value"><?= count($products) ?></strong>
          <small>Shown in customer storefront</small>
        </article>
        <article class="stat-card">
          <span class="stat-label">Total Orders</span>
          <strong class="stat-value"><?= count($orders) ?></strong>
          <small><?= $codCount ?> COD · <?= $gcashCount ?> Online / QR</small>
        </article>
        <article class="stat-card">
          <span class="stat-label">Total Revenue</span>
          <strong class="stat-value"><?= h(peso($totalRevenue)) ?></strong>
          <small>Across recorded orders</small>
        </article>
        <?php if ($isMainManager): ?>
          <article class="stat-card stat-card-highlight">
            <span class="stat-label">Pending Applications</span>
            <strong class="stat-value"><?= $pendingCount ?></strong>
            <small><?= $pendingCount === 1 ? 'Manager awaiting review' : 'Managers awaiting review' ?></small>
          </article>
        <?php endif; ?>
      </section>

      <?php if ($isMainManager): ?>
        <!-- Main Manager Only: Manager Applications & Team -->
        <section class="admin-section" id="applications">
          <div class="admin-panel">
            <div class="panel-header">
              <p class="eyebrow">Main Manager Controls</p>
              <h2>Manager <em>Applications &amp; Team</em> (<?= count($managers) ?>)</h2>
              <p class="panel-lead">Approve or reject new manager sign-ups. Only approved managers can sign in to this dashboard.</p>
            </div>

            <?php if (empty($managers)): ?>
              <p class="empty-note">No manager applications have been submitted yet.</p>
            <?php else: ?>
              <div class="table-wrap">
                <table class="admin-table">
                  <thead>
                    <tr>
                      <th>Applicant</th>
                      <th>Email</th>
                      <th>Status</th>
                      <th>Applied</th>
                      <th>Decision</th>
                    </tr>
                  </thead>
                  <tbody>
                    <?php foreach ($managers as $m): ?>
                      <?php $st = (string)($m['status'] ?? 'pending'); ?>
                      <tr>
                        <td data-label="Applicant"><strong><?= h((string)$m['full_name']) ?></strong></td>
                        <td data-label="Email" class="cell-break"><?= h((string)$m['email']) ?></td>
                        <td data-label="Status">
                          <span class="status-pill status-<?= h($st) ?>"><?= h(ucfirst($st)) ?></span>
                        </td>
                        <td data-label="Applied" class="table-sub"><?= h((string)$m['created_at']) ?></td>
                        <td data-label="Decision">
                          <div class="action-inline">
                            <?php if ($st !== 'approved'): ?>
                              <form method="POST" action="admin.php#applications" data-confirm-title="Approve Manager?" data-confirm="Approve <?= h((string)$m['full_name']) ?>? They will be able to log in and manage the dashboard." data-confirm-ok="Yes, Approve">
                                <input type="hidden" name="action" value="approve_manager">
                                <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
                                <input type="hidden" name="manager_id" value="<?= (int)$m['id'] ?>">
                                <button type="submit" class="btn-approve">Approve</button>
                              </form>
                            <?php endif; ?>
                            <?php if ($st !== 'rejected'): ?>
                              <form method="POST" action="admin.php#applications" data-confirm-title="<?= $st === 'approved' ? 'Revoke Access?' : 'Reject Application?' ?>" data-confirm="<?= $st === 'approved' ? 'Revoke dashboard access for ' . h((string)$m['full_name']) . '?' : 'Reject the manager application from ' . h((string)$m['full_name']) . '?' ?>" data-confirm-ok="<?= $st === 'approved' ? 'Yes, Revoke' : 'Yes, Reject' ?>" data-confirm-variant="danger">
                                <input type="hidden" name="action" value="reject_manager">
                                <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
                                <input type="hidden" name="manager_id" value="<?= (int)$m['id'] ?>">
                                <button type="submit" class="btn-reject"><?= $st === 'approved' ? 'Revoke' : 'Reject' ?></button>
                              </form>
                            <?php endif; ?>
                          </div>
                        </td>
                      </tr>
                    <?php endforeach; ?>
                  </tbody>
                </table>
              </div>
            <?php endif; ?>
          </div>
        </section>
      <?php endif; ?>

      <!-- Products Management -->
      <section class="admin-section" id="products">
        <div class="admin-two-col">
          <!-- Add Product Form -->
          <div class="admin-panel">
            <div class="panel-header">
              <p class="eyebrow">Catalog</p>
              <h2>Add New <em>Product</em></h2>
              <p class="panel-lead">New items immediately appear on the customer storefront so shoppers can add them to their cart.</p>
            </div>

            <form method="POST" action="admin.php#products" enctype="multipart/form-data" class="admin-form">
              <input type="hidden" name="action" value="add_product">
              <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">

              <div class="form-group">
                <label for="prodName">Product Name <span class="req">*</span></label>
                <input type="text" id="prodName" name="name" placeholder="e.g. Katsa Button-Down Shirt" required>
              </div>

              <div class="admin-form-row">
                <div class="form-group">
                  <label for="prodImage">Product Photo (Front) <span class="req">*</span></label>
                  <input type="file" id="prodImage" name="image" accept="image/jpeg,image/png,image/webp" class="form-file" required>
                </div>

                <div class="form-group">
                  <label for="prodBackImage">Back View Photo <span class="optional">(optional)</span></label>
                  <input type="file" id="prodBackImage" name="back_image" accept="image/jpeg,image/png,image/webp" class="form-file">
                </div>
              </div>

              <div class="form-group">
                <label>Price (₱) &amp; Stock per Size <span class="req">*</span></label>
                <div class="variant-grid">
                  <div class="variant-grid-head">
                    <span>Size</span>
                    <span>Price (₱)</span>
                    <span>Stock</span>
                  </div>
                  <?php
                    $defaultNewPrices = ['S' => '890', 'M' => '890', 'L' => '940', 'XL' => '990'];
                    foreach (['S', 'M', 'L', 'XL'] as $sz):
                  ?>
                    <div class="variant-grid-row">
                      <span class="variant-size-tag"><?= $sz ?></span>
                      <input type="number" name="size_price[<?= $sz ?>]" min="1" step="0.01" value="<?= $defaultNewPrices[$sz] ?>" placeholder="890" aria-label="Price for size <?= $sz ?>" required>
                      <input type="number" name="size_stock[<?= $sz ?>]" min="0" step="1" value="10" placeholder="10" aria-label="Stock for size <?= $sz ?>" required>
                    </div>
                  <?php endforeach; ?>
                </div>
              </div>

              <div class="admin-form-row">
                <div class="form-group">
                  <label for="prodTag">Eco-Fabric Tag <span class="req">*</span></label>
                  <input type="text" id="prodTag" name="tag" placeholder="e.g. Upcycled Katsa" required>
                </div>

                <div class="form-group">
                  <label for="prodArt">Fallback Category</label>
                  <select id="prodArt" name="art" class="form-select">
                    <?php foreach ($ART_OPTIONS as $key => $label): ?>
                      <option value="<?= h($key) ?>"><?= h($label) ?></option>
                    <?php endforeach; ?>
                  </select>
                </div>
              </div>

              <div class="form-group">
                <label for="prodBadge">Badge <span class="optional">(optional)</span></label>
                <input type="text" id="prodBadge" name="badge" placeholder="e.g. New, Limited">
              </div>

              <div class="form-group">
                <label for="prodDesc">Description <span class="req">*</span></label>
                <textarea id="prodDesc" name="description" rows="3" placeholder="Describe the fabric, fit, and sustainability story…" required></textarea>
              </div>

              <button type="submit" class="btn btn-primary btn-block">Publish to Storefront</button>
            </form>
          </div>

          <!-- Product List -->
          <div class="admin-panel">
            <div class="panel-header">
              <p class="eyebrow">Inventory</p>
              <h2>Active <em>Products</em> (<?= count($products) ?>)</h2>
            </div>

            <?php if (empty($products)): ?>
              <p class="empty-note">No products in the catalog yet. Add your first piece on the left.</p>
            <?php else: ?>
              <div class="table-wrap">
                <table class="admin-table">
                  <thead>
                    <tr>
                      <th>Photo</th>
                      <th>Item</th>
                      <th>Price</th>
                      <th>Action</th>
                    </tr>
                  </thead>
                  <tbody>
                    <?php foreach ($products as $p): ?>
                      <?php
                        $pVariants = normalize_product_variants($p['variants_json'] ?? null, (float)$p['price']);
                        $pPrices   = array_column($pVariants, 'price');
                        $pMin      = min($pPrices);
                        $pMax      = max($pPrices);
                        $priceLabel = ($pMax > $pMin)
                            ? '₱' . number_format($pMin, 0) . ' – ₱' . number_format($pMax, 0)
                            : peso($pMin);
                      ?>
                      <tr>
                        <td data-label="Photo" class="cell-photo">
                          <?php if (!empty($p['image_url'])): ?>
                            <?php $imgSrc = preg_match('#^(https?://|/|\.\./)#i', (string)$p['image_url']) ? (string)$p['image_url'] : '../' . ltrim((string)$p['image_url'], '/'); ?>
                            <img src="<?= h($imgSrc) ?>" alt="<?= h((string)$p['name']) ?>" class="admin-thumb">
                          <?php else: ?>
                            <code><?= h((string)$p['sku']) ?></code>
                          <?php endif; ?>
                        </td>
                        <td data-label="Item" class="cell-full">
                          <strong><?= h((string)$p['name']) ?></strong>
                          <div class="table-sub">
                            <code><?= h((string)$p['sku']) ?></code> · <?= h((string)$p['tag']) ?>
                            <?php if (!empty($p['badge'])): ?>
                              · <span class="mini-pill"><?= h((string)$p['badge']) ?></span>
                            <?php endif; ?>
                          </div>
                          <div class="stock-pills">
                            <?php foreach (['S', 'M', 'L', 'XL'] as $sz): ?>
                              <?php $stQty = (int)$pVariants[$sz]['stock']; ?>
                              <span class="stock-pill<?= $stQty === 0 ? ' stock-pill-out' : ($stQty <= 3 ? ' stock-pill-low' : '') ?>" title="Size <?= $sz ?>: ₱<?= number_format((float)$pVariants[$sz]['price'], 2) ?>">
                                <?= $sz ?>: <?= $stQty ?>
                              </span>
                            <?php endforeach; ?>
                          </div>
                          <details class="variant-editor">
                            <summary>Edit stock &amp; prices</summary>
                            <form method="POST" action="admin.php#products" class="variant-edit-form" data-confirm-title="Save Changes?" data-confirm="Save updated per-size prices and stock for <?= h((string)$p['name']) ?>?" data-confirm-ok="Save Changes">
                              <input type="hidden" name="action" value="update_variants">
                              <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
                              <input type="hidden" name="product_id" value="<?= (int)$p['id'] ?>">
                              <div class="variant-grid variant-grid-compact">
                                <div class="variant-grid-head">
                                  <span>Size</span>
                                  <span>Price (₱)</span>
                                  <span>Stock</span>
                                </div>
                                <?php foreach (['S', 'M', 'L', 'XL'] as $sz): ?>
                                  <div class="variant-grid-row">
                                    <span class="variant-size-tag"><?= $sz ?></span>
                                    <input type="number" name="size_price[<?= $sz ?>]" min="1" step="0.01" value="<?= h((string)$pVariants[$sz]['price']) ?>" required>
                                    <input type="number" name="size_stock[<?= $sz ?>]" min="0" step="1" value="<?= (int)$pVariants[$sz]['stock'] ?>" required>
                                  </div>
                                <?php endforeach; ?>
                              </div>
                              <button type="submit" class="btn btn-primary btn-sm">Save Changes</button>
                            </form>
                          </details>
                        </td>
                        <td data-label="Price"><strong><?= h($priceLabel) ?></strong></td>
                        <td data-label="Action">
                          <form method="POST" action="admin.php#products" data-confirm-title="Delete Product?" data-confirm="Remove <?= h((string)$p['name']) ?> from the live storefront? This cannot be undone." data-confirm-ok="Yes, Delete" data-confirm-variant="danger">
                            <input type="hidden" name="action" value="delete_product">
                            <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
                            <input type="hidden" name="product_id" value="<?= (int)$p['id'] ?>">
                            <button type="submit" class="btn-danger-link">Delete</button>
                          </form>
                        </td>
                      </tr>
                    <?php endforeach; ?>
                  </tbody>
                </table>
              </div>
            <?php endif; ?>
          </div>
        </div>
      </section>

      <!-- Customer Orders -->
      <section class="admin-section" id="orders">
        <div class="admin-panel">
          <div class="panel-header">
            <p class="eyebrow">Fulfillment</p>
            <h2>Customer <em>Orders</em> (<?= count($orders) ?>)</h2>
          </div>

          <?php if (empty($orders)): ?>
            <p class="empty-note">No customer orders have been placed yet.</p>
          <?php else: ?>
            <div class="table-wrap">
              <table class="admin-table">
                <thead>
                  <tr>
                    <th>Tracking ID</th>
                    <th>Customer</th>
                    <th>Items</th>
                    <th>Payment</th>
                    <th>Total</th>
                    <th>Status &amp; Action</th>
                  </tr>
                </thead>
                <tbody>
                  <?php foreach ($orders as $o): ?>
                    <?php
                      $decoded = json_decode((string)$o['items_json'], true);
                      $orderItems = is_array($decoded) && isset($decoded['items']) && is_array($decoded['items'])
                        ? $decoded['items']
                        : [];
                      $ordStatus = (string)($o['order_status'] ?? '');
                      if ($ordStatus === '') {
                          $ordStatus = (($o['payment_method'] ?? '') === 'COD') ? 'confirmed' : 'pending_verification';
                      }
                      $statusMeta = [
                          'pending_verification' => ['label' => 'Pending Payment',  'cls' => 'status-pending'],
                          'confirmed'            => ['label' => 'Payment Verified', 'cls' => 'status-approved'],
                          'shipped'              => ['label' => 'Shipped',          'cls' => 'status-shipped'],
                          'delivered'            => ['label' => 'Delivered',        'cls' => 'status-approved'],
                          'rejected'             => ['label' => 'Rejected',         'cls' => 'status-rejected'],
                      ];
                      $sInfo = $statusMeta[$ordStatus] ?? ['label' => ucfirst($ordStatus), 'cls' => 'status-pending'];
                    ?>
                    <tr>
                      <td data-label="Tracking ID">
                        <code>#<?= h((string)$o['tracking_id']) ?></code>
                        <div class="table-sub"><?= h((string)$o['created_at']) ?></div>
                      </td>
                      <td data-label="Customer" class="admin-customer-cell cell-full">
                        <strong><?= h((string)$o['customer_name']) ?></strong>
                        <?php if (!empty($o['customer_email'])): ?>
                          <div class="table-sub"><?= h((string)$o['customer_email']) ?></div>
                        <?php endif; ?>
                        <div class="table-sub"><?= h((string)$o['mobile_number']) ?></div>
                        <div class="table-sub"><?= h((string)$o['delivery_address']) ?></div>
                      </td>
                      <td data-label="Items" class="cell-full">
                        <?php if (!empty($orderItems)): ?>
                          <ul class="order-items-list">
                            <?php foreach ($orderItems as $it): ?>
                              <li><?= h((string)($it['name'] ?? 'Item')) ?> (<?= h((string)($it['size'] ?? '-')) ?> × <?= (int)($it['qty'] ?? 1) ?>)</li>
                            <?php endforeach; ?>
                          </ul>
                        <?php else: ?>
                          <span class="table-sub">—</span>
                        <?php endif; ?>
                      </td>
                      <td data-label="Payment">
                        <span class="mini-pill"><?= h((string)$o['payment_method']) ?></span>
                        <?php if (!empty($o['gcash_reference'])): ?>
                          <div class="table-sub">Ref: <strong><?= h((string)$o['gcash_reference']) ?></strong></div>
                        <?php endif; ?>
                      </td>
                      <td data-label="Total"><strong><?= h(peso((float)$o['total_amount'])) ?></strong></td>
                      <td data-label="Status" class="cell-full">
                        <span class="status-pill <?= h($sInfo['cls']) ?>"><?= h($sInfo['label']) ?></span>
                        <?php if (!empty($o['status_note'])): ?>
                          <div class="table-sub" style="margin-top:0.25rem;"><?= h((string)$o['status_note']) ?></div>
                        <?php endif; ?>

                        <div class="action-inline" style="margin-top:0.45rem;">
                          <?php if ($ordStatus === 'pending_verification'): ?>
                            <form method="POST" action="admin.php#orders" data-confirm-title="Accept Payment?" data-confirm="Accept payment for order #<?= h((string)$o['tracking_id']) ?>? This will mark it as Payment Verified and ready for shipping." data-confirm-ok="Accept Payment">
                              <input type="hidden" name="action" value="update_order_status">
                              <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
                              <input type="hidden" name="order_id" value="<?= (int)$o['id'] ?>">
                              <input type="hidden" name="new_status" value="confirmed">
                              <button type="submit" class="btn-approve">Accept Payment</button>
                            </form>
                            <form method="POST" action="admin.php#orders" data-confirm-title="Reject Payment?" data-confirm="Reject payment for order #<?= h((string)$o['tracking_id']) ?>? Item stock will be restored to inventory." data-confirm-ok="Reject Order" data-confirm-variant="danger" data-confirm-prompt="true" data-confirm-prompt-label="Reason (shown to customer on Track Order)" data-confirm-prompt-default="Payment reference number did not match our records.">
                              <input type="hidden" name="action" value="update_order_status">
                              <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
                              <input type="hidden" name="order_id" value="<?= (int)$o['id'] ?>">
                              <input type="hidden" name="new_status" value="rejected">
                              <input type="hidden" name="status_note" value="">
                              <button type="submit" class="btn-reject">Reject</button>
                            </form>
                          <?php elseif ($ordStatus === 'confirmed'): ?>
                            <form method="POST" action="admin.php#orders" data-confirm-title="Mark as Shipped?" data-confirm="Mark order #<?= h((string)$o['tracking_id']) ?> as Shipped? Customers will see it on Track Order." data-confirm-ok="Mark Shipped">
                              <input type="hidden" name="action" value="update_order_status">
                              <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
                              <input type="hidden" name="order_id" value="<?= (int)$o['id'] ?>">
                              <input type="hidden" name="new_status" value="shipped">
                              <button type="submit" class="btn-approve">Mark Shipped</button>
                            </form>
                            <form method="POST" action="admin.php#orders" data-confirm-title="Cancel Order?" data-confirm="Cancel order #<?= h((string)$o['tracking_id']) ?>? Item stock will be restored to inventory." data-confirm-ok="Cancel Order" data-confirm-variant="danger" data-confirm-prompt="true" data-confirm-prompt-label="Reason (shown to customer on Track Order)" data-confirm-prompt-default="Order cancelled by store.">
                              <input type="hidden" name="action" value="update_order_status">
                              <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
                              <input type="hidden" name="order_id" value="<?= (int)$o['id'] ?>">
                              <input type="hidden" name="new_status" value="rejected">
                              <input type="hidden" name="status_note" value="">
                              <button type="submit" class="btn-reject">Cancel</button>
                            </form>
                          <?php elseif ($ordStatus === 'shipped'): ?>
                            <form method="POST" action="admin.php#orders" data-confirm-title="Mark as Delivered?" data-confirm="Mark order #<?= h((string)$o['tracking_id']) ?> as Delivered?" data-confirm-ok="Mark Delivered">
                              <input type="hidden" name="action" value="update_order_status">
                              <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
                              <input type="hidden" name="order_id" value="<?= (int)$o['id'] ?>">
                              <input type="hidden" name="new_status" value="delivered">
                              <button type="submit" class="btn-approve">Mark Delivered</button>
                            </form>
                          <?php endif; ?>
                        </div>
                      </td>
                    </tr>
                  <?php endforeach; ?>
                </tbody>
              </table>
            </div>
          <?php endif; ?>
        </div>
      </section>

    </div>
  </main>

  <script src="../assets/js/confirm-modal.js"></script>
  <script src="https://cdn.jsdelivr.net/npm/sienna-accessibility/dist/sienna-accessibility.umd.js" defer></script>
  <script src="../assets/js/sienna-enhancements.js" defer></script>
</body>
</html>
