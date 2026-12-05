<?php
/**
 * Leafs & Thread — Manager / Admin Dashboard
 * Protected by PHP session authentication.
 * - All approved managers can add/delete products and inspect customer orders.
 * - Only the Main Manager (configured in .env) can approve or reject manager applications.
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/config/db.php';
require_once dirname(__DIR__) . '/config/mailer.php';

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
$sessionExpired = start_secure_session();

if (empty($_SESSION['admin_id'])) {
    header('Location: admin-auth.php?mode=login' . ($sessionExpired ? '&expired=1' : ''));
    exit;
}

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['csrf_token'];

$adminId    = (int)$_SESSION['admin_id'];
$adminName  = (string)($_SESSION['admin_name'] ?? 'Manager');
$adminEmail = (string)($_SESSION['admin_email'] ?? '');
$adminRole  = (string)($_SESSION['admin_role'] ?? 'Manager');
$isMainManager = false;

$flashSuccess = (string)($_SESSION['admin_flash_success'] ?? '');
$flashError   = (string)($_SESSION['admin_flash_error'] ?? '');
unset($_SESSION['admin_flash_success'], $_SESSION['admin_flash_error']);

$ART_OPTIONS = [
    'jacket'   => 'Utility Jacket',
    'shirt'    => 'Organic Linen Shirt',
    'trousers' => 'Relaxed Trousers',
    'set'      => 'Complete Outfit Set',
    'tote'     => 'Katsa Tote Bag',
    'skirt'    => 'Wrap Midi Skirt',
    'hat'      => 'Patchwork Bucket Hat',
];

$products     = [];
$orders       = [];
$vouchers     = [];
$managers     = [];
$shippingSettings = [
    'shipping_fee_ph'   => 40.0,
    'shipping_fee_intl' => 120.0,
    'free_shipping_min' => 2500.0,
];
$pendingCount = 0;
$activeVouchersCount = 0;
$totalRevenue = 0.0;
$gcashCount   = 0;
$codCount     = 0;
$ordersTotal  = 0;
$ordersActiveCount = 0;
$ordersArchivedCount = 0;
$ordersView   = 'active';
$ordersPage   = 1;
$ordersPerPage = 10;
$ordersTotalPages = 1;
$ordersRangeStart = 0;
$ordersRangeEnd   = 0;
$latestOrderId    = 0;
$reviews          = [];
$reviewCount      = 0;
$avgStoreRating   = 0.0;
$productRatings   = [];
$productNameBySku = [];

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

    $recordAudit = static function (string $category, string $auditAction, string $targetType = '', string $targetId = '', string $details = '') use ($pdo, $adminId, $adminName, $adminEmail, $adminRole): void {
        log_audit_event($pdo, [
            'actor_id'    => $adminId,
            'actor_name'  => $adminName,
            'actor_email' => $adminEmail,
            'actor_role'  => $adminRole,
            'category'    => $category,
            'action'      => $auditAction,
            'target_type' => $targetType,
            'target_id'   => $targetId,
            'details'     => $details,
        ]);
    };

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
                    $totalStock = array_sum(array_column($variants, 'stock'));
                    $recordAudit(
                        'products',
                        'Added Product',
                        'product',
                        $sku,
                        sprintf('Published "%s" (%s) starting at ₱%s with %d total stock across S/M/L/XL.', $name, $sku, number_format($minPrice, 2), $totalStock)
                    );
                }
            }
        } elseif ($action === 'update_product') {
            $productId = (int)($_POST['product_id'] ?? 0);
            $name      = trim((string)($_POST['name'] ?? ''));
            $tag       = trim((string)($_POST['tag'] ?? ''));
            $badge     = trim((string)($_POST['badge'] ?? ''));
            $art       = (string)($_POST['art'] ?? 'shirt');
            $desc      = trim((string)($_POST['description'] ?? ''));
            $removeBack = !empty($_POST['remove_back_image']);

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

            if ($productId <= 0) {
                $flashError = 'Invalid product selected.';
            } elseif (mb_strlen($name) < 2) {
                $flashError = 'Product name must be at least 2 characters.';
            } elseif ($variantErr !== '') {
                $flashError = $variantErr;
            } elseif ($tag === '') {
                $flashError = 'Please enter an eco-fabric tag (e.g. Upcycled Katsa).';
            } elseif (mb_strlen($desc) < 10) {
                $flashError = 'Please enter a short description (at least 10 characters).';
            } else {
                $curStmt = $pdo->prepare('SELECT id, sku, image_url, back_image_url FROM products WHERE id = :id LIMIT 1');
                $curStmt->execute([':id' => $productId]);
                $curProd = $curStmt->fetch();

                if (!$curProd) {
                    $flashError = 'Product not found.';
                } else {
                    $sku = (string)$curProd['sku'];
                    $uploadError = null;
                    $newFront = isset($_FILES['image'])
                        ? save_product_image($_FILES['image'], $sku . '-front', $uploadError)
                        : null;
                    $newBack = ($uploadError === null && isset($_FILES['back_image']))
                        ? save_product_image($_FILES['back_image'], $sku . '-back', $uploadError)
                        : null;

                    if ($uploadError !== null) {
                        $flashError = $uploadError;
                    } else {
                        $finalFront = $newFront !== null ? $newFront : (string)($curProd['image_url'] ?? '');
                        if ($newBack !== null) {
                            $finalBack = $newBack;
                        } elseif ($removeBack) {
                            $finalBack = '';
                        } else {
                            $finalBack = (string)($curProd['back_image_url'] ?? '');
                        }

                        $minPrice = min(array_column($variants, 'price'));
                        $upd = $pdo->prepare(
                            'UPDATE products
                             SET name = :name,
                                 price = :price,
                                 variants_json = :variants_json,
                                 tag = :tag,
                                 badge = :badge,
                                 art = :art,
                                 image_url = :image_url,
                                 back_image_url = :back_image_url,
                                 description = :description
                             WHERE id = :id'
                        );
                        $upd->execute([
                            ':name'           => mb_substr($name, 0, 180),
                            ':price'          => number_format($minPrice, 2, '.', ''),
                            ':variants_json'  => json_encode($variants),
                            ':tag'            => mb_substr($tag, 0, 80),
                            ':badge'          => mb_substr($badge, 0, 40),
                            ':art'            => $art,
                            ':image_url'      => $finalFront,
                            ':back_image_url' => $finalBack,
                            ':description'    => mb_substr($desc, 0, 1000),
                            ':id'             => $productId,
                        ]);

                        $flashSuccess = 'Updated "' . $name . '" (' . $sku . ') on the live storefront.';
                        $totalStock = array_sum(array_column($variants, 'stock'));
                        $recordAudit(
                            'products',
                            'Updated Product',
                            'product',
                            $sku,
                            sprintf('Edited "%s" (%s) — starting price ₱%s, total stock %d.', $name, $sku, number_format($minPrice, 2), $totalStock)
                        );
                    }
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
                $pInfoStmt = $pdo->prepare('SELECT sku, name FROM products WHERE id = :id LIMIT 1');
                $pInfoStmt->execute([':id' => $productId]);
                $pInfo = $pInfoStmt->fetch();
                $upd = $pdo->prepare('UPDATE products SET price = :price, variants_json = :variants WHERE id = :id');
                $upd->execute([
                    ':price'    => number_format($minPrice, 2, '.', ''),
                    ':variants' => json_encode($variants),
                    ':id'       => $productId,
                ]);
                $flashSuccess = 'Updated per-size pricing and stock.';
                $pSku  = (string)($pInfo['sku'] ?? ('#' . $productId));
                $pName = (string)($pInfo['name'] ?? 'Product');
                $stockSummary = [];
                foreach (['S', 'M', 'L', 'XL'] as $sz) {
                    $stockSummary[] = $sz . ': ₱' . number_format((float)$variants[$sz]['price'], 0) . ' (' . (int)$variants[$sz]['stock'] . ')';
                }
                $recordAudit(
                    'products',
                    'Updated Stock & Pricing',
                    'product',
                    $pSku,
                    sprintf('Updated variants for "%s" (%s): %s.', $pName, $pSku, implode(', ', $stockSummary))
                );
            }
        } elseif ($action === 'delete_product') {
            $productId = (int)($_POST['product_id'] ?? 0);
            if ($productId > 0) {
                $pInfoStmt = $pdo->prepare('SELECT sku, name FROM products WHERE id = :id LIMIT 1');
                $pInfoStmt->execute([':id' => $productId]);
                $pInfo = $pInfoStmt->fetch();
                $del = $pdo->prepare('DELETE FROM products WHERE id = :id');
                $del->execute([':id' => $productId]);
                $flashSuccess = 'Product removed from the catalog.';
                if ($pInfo) {
                    $recordAudit(
                        'products',
                        'Deleted Product',
                        'product',
                        (string)$pInfo['sku'],
                        sprintf('Removed "%s" (%s) from the live storefront catalog.', (string)$pInfo['name'], (string)$pInfo['sku'])
                    );
                }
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
                $selOrd = $pdo->prepare('SELECT id, tracking_id, customer_name, customer_email, total_amount, payment_method, order_status, items_json, voucher_code, shipping_voucher_code FROM orders WHERE id = :id FOR UPDATE');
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

                            // Restore voucher redemption slots if this order used item and/or shipping vouchers
                            $restV = $pdo->prepare(
                                'UPDATE vouchers SET used_count = GREATEST(0, used_count - 1) WHERE code = :code'
                            );
                            foreach (['voucher_code', 'shipping_voucher_code'] as $vCol) {
                                $usedCode = trim((string)($ordRow[$vCol] ?? ''));
                                if ($usedCode !== '') {
                                    $restV->execute([':code' => $usedCode]);
                                }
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
                        $auditOrderLabels = [
                            'confirmed' => 'Confirmed Order',
                            'shipped'   => 'Marked Order Shipped',
                            'delivered' => 'Marked Order Delivered',
                            'rejected'  => 'Rejected Order',
                        ];
                        $orderDetail = sprintf(
                            'Changed order #%s status from "%s" to "%s"%s.',
                            (string)$ordRow['tracking_id'],
                            $prevStatus,
                            $newStatus,
                            $note !== '' ? ' (Note: ' . $note . ')' : ''
                        );
                        $recordAudit(
                            'orders',
                            $auditOrderLabels[$newStatus] ?? 'Updated Order Status',
                            'order',
                            (string)$ordRow['tracking_id'],
                            $orderDetail
                        );

                        $custEmail = trim((string)($ordRow['customer_email'] ?? ''));
                        if ($prevStatus !== $newStatus && $custEmail !== '' && lt_mailer_is_configured()) {
                            try {
                                $mailRes = lt_send_order_status_email([
                                    'tracking_id'    => (string)$ordRow['tracking_id'],
                                    'customer_name'  => (string)($ordRow['customer_name'] ?? ''),
                                    'customer_email' => $custEmail,
                                    'total_amount'   => $ordRow['total_amount'] ?? 0,
                                    'payment_method' => (string)($ordRow['payment_method'] ?? ''),
                                ], $newStatus, $note);
                                if (!empty($mailRes['ok'])) {
                                    $flashSuccess .= ' Email update sent to customer.';
                                }
                            } catch (Throwable $mailEx) {
                                lt_log_exception($mailEx, 'Order status email failed');
                            }
                        }
                    }
                }
            }
        } elseif ($action === 'delete_order') {
            $orderId = (int)($_POST['order_id'] ?? 0);
            if ($orderId <= 0) {
                $flashError = 'Invalid order selected for deletion.';
            } else {
                $pdo->beginTransaction();
                $selOrd = $pdo->prepare('SELECT id, tracking_id, customer_name, total_amount, payment_method, order_status FROM orders WHERE id = :id FOR UPDATE');
                $selOrd->execute([':id' => $orderId]);
                $ordRow = $selOrd->fetch();

                if (!$ordRow) {
                    $pdo->rollBack();
                    $flashError = 'Order not found or already deleted.';
                } else {
                    $ordStatus = (string)($ordRow['order_status'] ?? '');
                    if ($ordStatus === '') {
                        $ordStatus = (($ordRow['payment_method'] ?? '') === 'COD') ? 'confirmed' : 'pending_verification';
                    }
                    if (!in_array($ordStatus, ['rejected', 'delivered'], true)) {
                        $pdo->rollBack();
                        $flashError = 'Only cancelled, rejected, or delivered orders can be deleted.';
                    } else {
                        $delOrd = $pdo->prepare('DELETE FROM orders WHERE id = :id');
                        $delOrd->execute([':id' => $orderId]);
                        $pdo->commit();
                        $trackingId = (string)$ordRow['tracking_id'];
                        $flashSuccess = 'Order #' . $trackingId . ' has been deleted.';
                        $recordAudit(
                            'orders',
                            'Deleted Order',
                            'order',
                            $trackingId,
                            sprintf(
                                'Deleted %s order #%s for %s (₱%s).',
                                $ordStatus,
                                $trackingId,
                                (string)($ordRow['customer_name'] ?? 'Customer'),
                                number_format((float)($ordRow['total_amount'] ?? 0), 2)
                            )
                        );
                    }
                }
            }
        } elseif ($action === 'add_voucher') {
            $code = strtoupper(trim((string)($_POST['code'] ?? '')));
            $code = preg_replace('/\s+/', '', $code) ?? '';
            $voucherScope  = trim((string)($_POST['voucher_scope'] ?? 'item'));
            $visibility    = trim((string)($_POST['visibility'] ?? 'public'));
            $discountType  = trim((string)($_POST['discount_type'] ?? 'percent'));
            $discountValue = isset($_POST['discount_value']) && is_numeric($_POST['discount_value'])
                ? round((float)$_POST['discount_value'], 2) : 0.0;
            $minSpend = isset($_POST['min_spend']) && $_POST['min_spend'] !== '' && is_numeric($_POST['min_spend'])
                ? max(0.0, round((float)$_POST['min_spend'], 2)) : 0.0;
            $maxDiscountRaw = trim((string)($_POST['max_discount'] ?? ''));
            $maxDiscount = ($maxDiscountRaw !== '' && is_numeric($maxDiscountRaw) && (float)$maxDiscountRaw > 0)
                ? round((float)$maxDiscountRaw, 2) : null;
            $accessMode = trim((string)($_POST['access_mode'] ?? 'one_time'));
            $customLimitRaw = trim((string)($_POST['usage_limit'] ?? ''));
            $perCustomerOnce = !empty($_POST['per_customer_once']) ? 1 : 0;
            $expiresRaw = trim((string)($_POST['expires_at'] ?? ''));
            $description = mb_substr(trim((string)($_POST['description'] ?? '')), 0, 180);

            if (!in_array($voucherScope, ['item', 'shipping'], true)) {
                $voucherScope = 'item';
            }
            if (!in_array($visibility, ['public', 'private'], true)) {
                $visibility = 'public';
            }
            if ($voucherScope === 'item' && $discountType === 'free_shipping') {
                $voucherScope = 'shipping';
            }

            $usageLimit = null;
            if ($accessMode === 'one_time') {
                $usageLimit = 1;
            } elseif ($accessMode === 'limited') {
                $usageLimit = (is_numeric($customLimitRaw) && (int)$customLimitRaw >= 1) ? (int)$customLimitRaw : 0;
            }

            $expiresAt = null;
            if ($expiresRaw !== '') {
                $ts = strtotime(str_replace('T', ' ', $expiresRaw));
                if ($ts === false) {
                    $flashError = 'Please enter a valid expiration date and time.';
                } else {
                    $expiresAt = date('Y-m-d H:i:s', $ts);
                }
            }

            if ($flashError === '') {
                if (!preg_match('/^[A-Z0-9_-]{3,40}$/', $code)) {
                    $flashError = 'Voucher code must be 3–40 characters (letters, numbers, - or _).';
                } elseif (!in_array($discountType, ['percent', 'fixed', 'free_shipping'], true)) {
                    $flashError = 'Invalid discount type selected.';
                } elseif ($discountType === 'percent' && ($discountValue <= 0 || $discountValue > 100)) {
                    $flashError = 'Percentage discount must be between 1% and 100%.';
                } elseif ($discountType === 'fixed' && ($discountValue <= 0 || $discountValue > 999999)) {
                    $flashError = 'Fixed discount amount must be greater than ₱0.';
                } elseif ($accessMode === 'limited' && ($usageLimit === null || $usageLimit < 1)) {
                    $flashError = 'Please enter a valid usage limit (at least 1) for limited-use vouchers.';
                } else {
                    if ($discountType === 'free_shipping') {
                        $discountValue = 0.0;
                        $maxDiscount   = null;
                    } elseif ($discountType === 'fixed') {
                        $maxDiscount = null;
                    }

                    $chkCode = $pdo->prepare('SELECT id FROM vouchers WHERE code = :code LIMIT 1');
                    $chkCode->execute([':code' => $code]);
                    if ($chkCode->fetch()) {
                        $flashError = 'Voucher code "' . $code . '" already exists. Please use a different code.';
                    } else {
                        $insV = $pdo->prepare(
                            'INSERT INTO vouchers
                               (code, description, voucher_scope, visibility, discount_type, discount_value, min_spend, max_discount,
                                usage_limit, per_customer_once, expires_at, is_active, created_by)
                             VALUES
                               (:code, :description, :voucher_scope, :visibility, :discount_type, :discount_value, :min_spend, :max_discount,
                                :usage_limit, :per_customer_once, :expires_at, 1, :created_by)'
                        );
                        $insV->execute([
                            ':code'              => $code,
                            ':description'       => $description !== '' ? $description : null,
                            ':voucher_scope'     => $voucherScope,
                            ':visibility'        => $visibility,
                            ':discount_type'     => $discountType,
                            ':discount_value'    => number_format($discountValue, 2, '.', ''),
                            ':min_spend'         => number_format($minSpend, 2, '.', ''),
                            ':max_discount'      => $maxDiscount !== null ? number_format($maxDiscount, 2, '.', '') : null,
                            ':usage_limit'       => $usageLimit,
                            ':per_customer_once' => $perCustomerOnce,
                            ':expires_at'        => $expiresAt,
                            ':created_by'        => $adminName,
                        ]);
                        $scopeText = $voucherScope === 'shipping' ? 'Shipping' : 'Item';
                        $visText   = $visibility === 'public' ? 'shown in checkout dropdown' : 'code-only (hidden from dropdown)';
                        $flashSuccess = $scopeText . ' voucher "' . $code . '" created (' . $visText . ')!';
                        $recordAudit(
                            'vouchers',
                            'Created Voucher',
                            'voucher',
                            $code,
                            sprintf('Created %s %s voucher "%s" (%s, value: %s, min spend: ₱%s).', $visibility, strtolower($scopeText), $code, $discountType, number_format($discountValue, 2), number_format($minSpend, 2))
                        );
                    }
                }
            }
        } elseif ($action === 'update_voucher') {
            $voucherId = (int)($_POST['voucher_id'] ?? 0);
            $code = strtoupper(trim((string)($_POST['code'] ?? '')));
            $code = preg_replace('/\s+/', '', $code) ?? '';
            $voucherScope  = trim((string)($_POST['voucher_scope'] ?? 'item'));
            $visibility    = trim((string)($_POST['visibility'] ?? 'public'));
            $discountType  = trim((string)($_POST['discount_type'] ?? 'percent'));
            $discountValue = isset($_POST['discount_value']) && is_numeric($_POST['discount_value'])
                ? round((float)$_POST['discount_value'], 2) : 0.0;
            $minSpend = isset($_POST['min_spend']) && $_POST['min_spend'] !== '' && is_numeric($_POST['min_spend'])
                ? max(0.0, round((float)$_POST['min_spend'], 2)) : 0.0;
            $maxDiscountRaw = trim((string)($_POST['max_discount'] ?? ''));
            $maxDiscount = ($maxDiscountRaw !== '' && is_numeric($maxDiscountRaw) && (float)$maxDiscountRaw > 0)
                ? round((float)$maxDiscountRaw, 2) : null;
            $accessMode = trim((string)($_POST['access_mode'] ?? 'one_time'));
            $customLimitRaw = trim((string)($_POST['usage_limit'] ?? ''));
            $perCustomerOnce = !empty($_POST['per_customer_once']) ? 1 : 0;
            $expiresRaw = trim((string)($_POST['expires_at'] ?? ''));
            $description = mb_substr(trim((string)($_POST['description'] ?? '')), 0, 180);

            if (!in_array($voucherScope, ['item', 'shipping'], true)) {
                $voucherScope = 'item';
            }
            if (!in_array($visibility, ['public', 'private'], true)) {
                $visibility = 'public';
            }
            if ($voucherScope === 'item' && $discountType === 'free_shipping') {
                $voucherScope = 'shipping';
            }

            $usageLimit = null;
            if ($accessMode === 'one_time') {
                $usageLimit = 1;
            } elseif ($accessMode === 'limited') {
                $usageLimit = (is_numeric($customLimitRaw) && (int)$customLimitRaw >= 1) ? (int)$customLimitRaw : 0;
            }

            $expiresAt = null;
            if ($expiresRaw !== '') {
                $ts = strtotime(str_replace('T', ' ', $expiresRaw));
                if ($ts === false) {
                    $flashError = 'Please enter a valid expiration date and time.';
                } else {
                    $expiresAt = date('Y-m-d H:i:s', $ts);
                }
            }

            if ($flashError === '') {
                if ($voucherId <= 0) {
                    $flashError = 'Invalid voucher selected.';
                } elseif (!preg_match('/^[A-Z0-9_-]{3,40}$/', $code)) {
                    $flashError = 'Voucher code must be 3–40 characters (letters, numbers, - or _).';
                } elseif (!in_array($discountType, ['percent', 'fixed', 'free_shipping'], true)) {
                    $flashError = 'Invalid discount type selected.';
                } elseif ($discountType === 'percent' && ($discountValue <= 0 || $discountValue > 100)) {
                    $flashError = 'Percentage discount must be between 1% and 100%.';
                } elseif ($discountType === 'fixed' && ($discountValue <= 0 || $discountValue > 999999)) {
                    $flashError = 'Fixed discount amount must be greater than ₱0.';
                } elseif ($accessMode === 'limited' && ($usageLimit === null || $usageLimit < 1)) {
                    $flashError = 'Please enter a valid usage limit (at least 1) for limited-use vouchers.';
                } else {
                    if ($discountType === 'free_shipping') {
                        $discountValue = 0.0;
                        $maxDiscount   = null;
                    } elseif ($discountType === 'fixed') {
                        $maxDiscount = null;
                    }

                    $chkCode = $pdo->prepare('SELECT id FROM vouchers WHERE code = :code AND id <> :id LIMIT 1');
                    $chkCode->execute([':code' => $code, ':id' => $voucherId]);
                    if ($chkCode->fetch()) {
                        $flashError = 'Another voucher already uses code "' . $code . '". Please choose a different code.';
                    } else {
                        $updV = $pdo->prepare(
                            'UPDATE vouchers
                             SET code = :code,
                                 description = :description,
                                 voucher_scope = :voucher_scope,
                                 visibility = :visibility,
                                 discount_type = :discount_type,
                                 discount_value = :discount_value,
                                 min_spend = :min_spend,
                                 max_discount = :max_discount,
                                 usage_limit = :usage_limit,
                                 per_customer_once = :per_customer_once,
                                 expires_at = :expires_at
                             WHERE id = :id'
                        );
                        $updV->execute([
                            ':code'              => $code,
                            ':description'       => $description !== '' ? $description : null,
                            ':voucher_scope'     => $voucherScope,
                            ':visibility'        => $visibility,
                            ':discount_type'     => $discountType,
                            ':discount_value'    => number_format($discountValue, 2, '.', ''),
                            ':min_spend'         => number_format($minSpend, 2, '.', ''),
                            ':max_discount'      => $maxDiscount !== null ? number_format($maxDiscount, 2, '.', '') : null,
                            ':usage_limit'       => $usageLimit,
                            ':per_customer_once' => $perCustomerOnce,
                            ':expires_at'        => $expiresAt,
                            ':id'                => $voucherId,
                        ]);
                        $flashSuccess = 'Updated voucher "' . $code . '" successfully!';
                        $recordAudit(
                            'vouchers',
                            'Updated Voucher',
                            'voucher',
                            $code,
                            sprintf('Edited %s %s voucher "%s" (%s, value: %s, min spend: ₱%s).', $visibility, $voucherScope, $code, $discountType, number_format($discountValue, 2), number_format($minSpend, 2))
                        );
                    }
                }
            }
        } elseif ($action === 'toggle_voucher') {
            $voucherId = (int)($_POST['voucher_id'] ?? 0);
            if ($voucherId > 0) {
                $selV = $pdo->prepare('SELECT id, code, is_active FROM vouchers WHERE id = :id LIMIT 1');
                $selV->execute([':id' => $voucherId]);
                $vRow = $selV->fetch();
                if ($vRow) {
                    $nextState = ((int)$vRow['is_active'] === 1) ? 0 : 1;
                    $updV = $pdo->prepare('UPDATE vouchers SET is_active = :active WHERE id = :id');
                    $updV->execute([':active' => $nextState, ':id' => $voucherId]);
                    $flashSuccess = $nextState === 1
                        ? 'Voucher "' . $vRow['code'] . '" is now Active.'
                        : 'Voucher "' . $vRow['code'] . '" has been Paused.';
                    $recordAudit(
                        'vouchers',
                        $nextState === 1 ? 'Activated Voucher' : 'Paused Voucher',
                        'voucher',
                        (string)$vRow['code'],
                        $nextState === 1
                            ? 'Resumed voucher "' . $vRow['code'] . '" so customers can redeem it.'
                            : 'Paused voucher "' . $vRow['code'] . '" so it can no longer be redeemed.'
                    );
                }
            }
        } elseif ($action === 'delete_voucher') {
            $voucherId = (int)($_POST['voucher_id'] ?? 0);
            if ($voucherId > 0) {
                $selV = $pdo->prepare('SELECT code FROM vouchers WHERE id = :id LIMIT 1');
                $selV->execute([':id' => $voucherId]);
                $vInfo = $selV->fetch();
                $delV = $pdo->prepare('DELETE FROM vouchers WHERE id = :id');
                $delV->execute([':id' => $voucherId]);
                $flashSuccess = 'Voucher code deleted.';
                if ($vInfo) {
                    $recordAudit(
                        'vouchers',
                        'Deleted Voucher',
                        'voucher',
                        (string)$vInfo['code'],
                        'Permanently deleted voucher code "' . $vInfo['code'] . '".'
                    );
                }
            }
        } elseif ($action === 'update_shipping_settings') {
            $feePh   = isset($_POST['shipping_fee_ph']) && is_numeric($_POST['shipping_fee_ph']) ? round((float)$_POST['shipping_fee_ph'], 2) : -1.0;
            $feeIntl = isset($_POST['shipping_fee_intl']) && is_numeric($_POST['shipping_fee_intl']) ? round((float)$_POST['shipping_fee_intl'], 2) : -1.0;
            $freeMin = isset($_POST['free_shipping_min']) && is_numeric($_POST['free_shipping_min']) ? round((float)$_POST['free_shipping_min'], 2) : -1.0;

            if ($feePh < 0 || $feePh > 99999 || $feeIntl < 0 || $feeIntl > 99999 || $freeMin < 0 || $freeMin > 999999) {
                $flashError = 'Please enter valid shipping fee amounts (₱0 or higher).';
            } else {
                $upSet = $pdo->prepare(
                    'INSERT INTO store_settings (setting_key, setting_value)
                     VALUES (:k, :v)
                     ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)'
                );
                $upSet->execute([':k' => 'shipping_fee_ph', ':v' => number_format($feePh, 2, '.', '')]);
                $upSet->execute([':k' => 'shipping_fee_intl', ':v' => number_format($feeIntl, 2, '.', '')]);
                $upSet->execute([':k' => 'free_shipping_min', ':v' => number_format($freeMin, 2, '.', '')]);
                $flashSuccess = 'Shipping fee settings updated! Storefront checkout will use the new rates immediately.';
                $recordAudit(
                    'settings',
                    'Updated Shipping Rates',
                    'settings',
                    'shipping',
                    sprintf('Set PH shipping to ₱%s, International to ₱%s, and Free Shipping threshold to ₱%s.', number_format($feePh, 2), number_format($feeIntl, 2), number_format($freeMin, 2))
                );
            }
        } elseif ($action === 'approve_manager' || $action === 'reject_manager') {
            if (!$isMainManager) {
                $flashError = 'Only the Main Manager can approve or reject manager applications.';
            } else {
                $targetId  = (int)($_POST['manager_id'] ?? 0);
                $newStatus = $action === 'approve_manager' ? 'approved' : 'rejected';

                if ($targetId > 0 && $targetId !== $adminId) {
                    $mInfoStmt = $pdo->prepare('SELECT full_name, email, status FROM admins WHERE id = :id AND role <> "Main Manager" LIMIT 1');
                    $mInfoStmt->execute([':id' => $targetId]);
                    $mInfo = $mInfoStmt->fetch();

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
                    if ($mInfo) {
                        $prevMStatus = (string)($mInfo['status'] ?? '');
                        $actionLabel = $newStatus === 'approved'
                            ? 'Approved Manager'
                            : ($prevMStatus === 'approved' ? 'Revoked Manager Access' : 'Rejected Manager Application');
                        $recordAudit(
                            'managers',
                            $actionLabel,
                            'manager',
                            (string)$mInfo['email'],
                            sprintf('%s (%s) status changed from "%s" to "%s".', (string)$mInfo['full_name'], (string)$mInfo['email'], $prevMStatus, $newStatus)
                        );
                    }
                }
            }
        } elseif ($action === 'delete_review') {
            $reviewId = (int)($_POST['review_id'] ?? 0);
            if ($reviewId > 0) {
                $selRev = $pdo->prepare('SELECT tracking_id, product_sku, customer_name, rating FROM product_reviews WHERE id = :id LIMIT 1');
                $selRev->execute([':id' => $reviewId]);
                $revInfo = $selRev->fetch();

                $delRev = $pdo->prepare('DELETE FROM product_reviews WHERE id = :id');
                $delRev->execute([':id' => $reviewId]);

                if ($delRev->rowCount() > 0) {
                    $flashSuccess = 'Customer review removed.';
                    if ($revInfo) {
                        $recordAudit(
                            'reviews',
                            'Deleted Review',
                            'review',
                            (string)$reviewId,
                            sprintf('Removed %d-star review by %s for %s (Order #%s).', (int)$revInfo['rating'], (string)$revInfo['customer_name'], (string)$revInfo['product_sku'], (string)$revInfo['tracking_id'])
                        );
                    }
                } else {
                    $flashError = 'Review not found or already deleted.';
                }
            }
        }

        // Post/Redirect/Get (PRG) — prevents "Confirm Form Resubmission" & repeated toast on refresh
        $actionAnchors = [
            'approve_manager'          => '#applications',
            'reject_manager'           => '#applications',
            'add_product'              => '#products',
            'update_product'           => '#products',
            'update_variants'          => '#products',
            'delete_product'           => '#products',
            'update_shipping_settings' => '#vouchers',
            'add_voucher'              => '#vouchers',
            'toggle_voucher'           => '#vouchers',
            'delete_voucher'           => '#vouchers',
            'update_voucher'           => '#vouchers',
            'update_order_status'      => '#orders',
            'delete_order'             => '#orders',
            'delete_review'            => '#reviews',
        ];
        if ($flashSuccess !== '') {
            $_SESSION['admin_flash_success'] = $flashSuccess;
        }
        if ($flashError !== '') {
            $_SESSION['admin_flash_error'] = $flashError;
        }
        $anchor = $actionAnchors[$action] ?? '';
        header('Location: admin.php' . $anchor, true, 303);
        exit;
    }

    $products = $pdo->query('SELECT * FROM products ORDER BY id DESC')->fetchAll();

    // Aggregate KPI metrics across all orders in the database (active + archived)
    $orderStatsRow = $pdo->query(
        'SELECT
            COUNT(*) AS total_orders,
            COALESCE(SUM(CASE WHEN archived_at IS NULL THEN 1 ELSE 0 END), 0) AS active_count,
            COALESCE(SUM(CASE WHEN archived_at IS NOT NULL THEN 1 ELSE 0 END), 0) AS archived_count,
            COALESCE(SUM(CASE WHEN COALESCE(order_status, "") <> "rejected" THEN total_amount ELSE 0 END), 0) AS total_revenue,
            COALESCE(SUM(CASE WHEN payment_method = "COD" THEN 1 ELSE 0 END), 0) AS cod_count,
            COALESCE(SUM(CASE WHEN payment_method <> "COD" THEN 1 ELSE 0 END), 0) AS online_count,
            COALESCE(MAX(id), 0) AS latest_order_id
         FROM orders'
    )->fetch() ?: [];

    $ordersTotal         = (int)($orderStatsRow['total_orders'] ?? 0);
    $ordersActiveCount   = (int)($orderStatsRow['active_count'] ?? 0);
    $ordersArchivedCount = (int)($orderStatsRow['archived_count'] ?? 0);
    $totalRevenue        = (float)($orderStatsRow['total_revenue'] ?? 0);
    $codCount            = (int)($orderStatsRow['cod_count'] ?? 0);
    $gcashCount          = (int)($orderStatsRow['online_count'] ?? 0);
    $latestOrderId       = (int)($orderStatsRow['latest_order_id'] ?? 0);

    $ordersView = strtolower(trim((string)($_GET['orders_view'] ?? 'active'))) === 'archived' ? 'archived' : 'active';
    $ordersViewTotal = $ordersView === 'archived' ? $ordersArchivedCount : $ordersActiveCount;

    $allowedOrdersPerPage = [10, 20, 50];
    $rawOrdersPerPage = (int)($_GET['orders_per_page'] ?? 10);
    $ordersPerPage = in_array($rawOrdersPerPage, $allowedOrdersPerPage, true) ? $rawOrdersPerPage : 10;
    $ordersTotalPages = max(1, (int)ceil($ordersViewTotal / $ordersPerPage));
    $ordersPage = max(1, min($ordersTotalPages, (int)($_GET['orders_page'] ?? 1)));
    $ordersOffset = ($ordersPage - 1) * $ordersPerPage;

    $ordersWhereSql = $ordersView === 'archived' ? 'WHERE archived_at IS NOT NULL' : 'WHERE archived_at IS NULL';
    $ordersOrderSql = $ordersView === 'archived' ? 'ORDER BY archived_at DESC, id DESC' : 'ORDER BY created_at DESC, id DESC';
    $ordersStmt = $pdo->prepare("SELECT * FROM orders {$ordersWhereSql} {$ordersOrderSql} LIMIT :lim OFFSET :off");
    $ordersStmt->bindValue(':lim', $ordersPerPage, PDO::PARAM_INT);
    $ordersStmt->bindValue(':off', $ordersOffset, PDO::PARAM_INT);
    $ordersStmt->execute();
    $orders = $ordersStmt->fetchAll();

    $ordersRangeStart = $ordersViewTotal > 0 ? ($ordersOffset + 1) : 0;
    $ordersRangeEnd   = $ordersViewTotal > 0 ? min($ordersViewTotal, $ordersOffset + count($orders)) : 0;

    $vouchers = $pdo->query('SELECT * FROM vouchers ORDER BY is_active DESC, id DESC')->fetchAll();
    $shippingSettings = get_shipping_settings($pdo);

    foreach ($vouchers as $v) {
        $isAct = (int)($v['is_active'] ?? 0) === 1;
        $isExp = !empty($v['expires_at']) && strtotime((string)$v['expires_at']) < time();
        $isMax = ($v['usage_limit'] !== null && (int)$v['used_count'] >= (int)$v['usage_limit']);
        if ($isAct && !$isExp && !$isMax) {
            $activeVouchersCount++;
        }
    }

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

    foreach ($products as $prodRow) {
        $productNameBySku[(string)$prodRow['sku']] = (string)$prodRow['name'];
    }

    // Load customer product reviews & rating summaries (non-fatal if table not yet created)
    try {
        $reviews = $pdo->query(
            'SELECT id, tracking_id, product_sku, customer_name, rating, COALESCE(comment, "") AS comment, created_at
             FROM product_reviews
             ORDER BY created_at DESC, id DESC
             LIMIT 100'
        )->fetchAll();

        $revAgg = $pdo->query(
            'SELECT product_sku, COUNT(*) AS cnt, ROUND(AVG(rating), 1) AS avg_rating
             FROM product_reviews
             GROUP BY product_sku'
        )->fetchAll();

        $totalRatingSum = 0.0;
        foreach ($revAgg as $rRow) {
            $sku = (string)$rRow['product_sku'];
            $cnt = (int)$rRow['cnt'];
            $avg = (float)$rRow['avg_rating'];
            $productRatings[$sku] = ['count' => $cnt, 'avg' => $avg];
            $reviewCount += $cnt;
            $totalRatingSum += ($avg * $cnt);
        }
        if ($reviewCount > 0) {
            $avgStoreRating = round($totalRatingSum / $reviewCount, 1);
        }
    } catch (Throwable $revErr) {
        // Ignore if product_reviews table does not exist yet
    }
} catch (Throwable $e) {
    lt_log_exception($e, 'Admin dashboard error');
    $flashError = 'Unable to load dashboard data right now. Please try again shortly.';
}

function h(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
}

function peso(float $amount): string
{
    return '₱' . number_format($amount, 2);
}

function format_order_datetime(string $raw): string
{
    $raw = trim($raw);
    if ($raw === '') {
        return '—';
    }
    $ts = strtotime($raw);
    return $ts !== false ? date('M j, Y · g:i A', $ts) : $raw;
}

function build_orders_page_numbers(int $current, int $total): array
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
  <title>Manager Dashboard | Leafs &amp; Thread</title>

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
          <span class="brand-sub">Manager Dashboard</span>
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

            <div class="admin-account-divider" role="separator"></div>

            <a
              href="admin-logout.php"
              class="admin-account-item admin-account-item-danger"
              role="menuitem"
              data-confirm-title="Log Out?"
              data-confirm="Are you sure you want to log out of the Manager Dashboard?"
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

      <header class="admin-header">
        <div>
          <p class="eyebrow">Operations Overview</p>
          <h1>Store <em>Dashboard</em></h1>
        </div>
      </header>

      <?php if ($flashSuccess !== '' || $flashError !== ''): ?>
        <div class="admin-toast-stack" id="adminToastStack" aria-live="polite">
          <?php if ($flashSuccess !== ''): ?>
            <div class="admin-toast admin-toast-success" role="status" data-auto-dismiss="10000">
              <span class="admin-toast-icon" aria-hidden="true">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
                  <path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/>
                  <polyline points="22 4 12 14.01 9 11.01"/>
                </svg>
              </span>
              <span class="admin-toast-text"><?= h($flashSuccess) ?></span>
              <button type="button" class="admin-toast-close" aria-label="Dismiss notification">&times;</button>
              <span class="admin-toast-progress" aria-hidden="true"></span>
            </div>
          <?php endif; ?>

          <?php if ($flashError !== ''): ?>
            <div class="admin-toast admin-toast-error" role="alert" data-auto-dismiss="10000">
              <span class="admin-toast-icon" aria-hidden="true">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
                  <circle cx="12" cy="12" r="10"/>
                  <line x1="12" y1="8" x2="12" y2="12"/>
                  <line x1="12" y1="16" x2="12.01" y2="16"/>
                </svg>
              </span>
              <span class="admin-toast-text"><?= h($flashError) ?></span>
              <button type="button" class="admin-toast-close" aria-label="Dismiss notification">&times;</button>
              <span class="admin-toast-progress" aria-hidden="true"></span>
            </div>
          <?php endif; ?>
        </div>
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
          <strong class="stat-value" id="kpiTotalOrders"><?= $ordersTotal ?></strong>
          <small id="kpiOrderBreakdown"><?= $codCount ?> COD · <?= $gcashCount ?> Online / QR</small>
        </article>
        <article class="stat-card">
          <span class="stat-label">Total Revenue</span>
          <strong class="stat-value" id="kpiTotalRevenue"><?= h(peso($totalRevenue)) ?></strong>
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
                <table class="admin-table managers-table">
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

            <form method="POST" action="admin.php#products" enctype="multipart/form-data" class="admin-form" id="addProductForm">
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
                        </td>
                        <td data-label="Price"><strong><?= h($priceLabel) ?></strong></td>
                        <td data-label="Action" class="cell-full">
                          <div class="action-inline voucher-actions product-actions">
                            <button type="button" class="btn-edit-link" data-toggle-product-edit="<?= (int)$p['id'] ?>">Edit</button>
                            <form method="POST" action="admin.php#products" data-confirm-title="Delete Product?" data-confirm="Remove <?= h((string)$p['name']) ?> from the live storefront? This cannot be undone." data-confirm-ok="Yes, Delete" data-confirm-variant="danger">
                              <input type="hidden" name="action" value="delete_product">
                              <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
                              <input type="hidden" name="product_id" value="<?= (int)$p['id'] ?>">
                              <button type="submit" class="btn-danger-link">Delete</button>
                            </form>
                          </div>
                        </td>
                      </tr>
                      <tr class="voucher-edit-row product-edit-row" id="productEditRow-<?= (int)$p['id'] ?>" hidden>
                        <td colspan="4" class="cell-full voucher-edit-cell">
                          <form method="POST" action="admin.php#products" enctype="multipart/form-data" class="admin-form voucher-edit-form" data-product-edit-form>
                            <input type="hidden" name="action" value="update_product">
                            <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
                            <input type="hidden" name="product_id" value="<?= (int)$p['id'] ?>">

                            <div class="voucher-edit-header">
                              <strong>Edit Product: <code><?= h((string)$p['sku']) ?></code></strong>
                              <span class="table-sub">Updates go live immediately on the storefront</span>
                            </div>

                            <div class="admin-form-row">
                              <div class="form-group">
                                <label>Product Name <span class="req">*</span></label>
                                <input type="text" name="name" value="<?= h((string)$p['name']) ?>" maxlength="180" required data-prod-name-input>
                              </div>
                              <div class="form-group">
                                <label>Eco-Fabric Tag <span class="req">*</span></label>
                                <input type="text" name="tag" value="<?= h((string)$p['tag']) ?>" maxlength="80" required>
                              </div>
                            </div>

                            <div class="admin-form-row">
                              <div class="form-group">
                                <label>Badge <span class="optional">(optional)</span></label>
                                <input type="text" name="badge" value="<?= h((string)($p['badge'] ?? '')) ?>" maxlength="40" placeholder="e.g. Signature, Bestseller, Value Set">
                              </div>
                              <div class="form-group">
                                <label>Category / Fallback Art</label>
                                <select name="art" class="form-select">
                                  <?php foreach ($ART_OPTIONS as $artKey => $artLabel): ?>
                                    <option value="<?= h($artKey) ?>"<?= ((string)$p['art'] === $artKey) ? ' selected' : '' ?>><?= h($artLabel) ?></option>
                                  <?php endforeach; ?>
                                </select>
                              </div>
                            </div>

                            <div class="form-group">
                              <label>Description <span class="req">*</span></label>
                              <textarea name="description" rows="3" maxlength="1000" required><?= h((string)$p['description']) ?></textarea>
                            </div>

                            <div class="admin-form-row">
                              <div class="form-group">
                                <label>Replace Front Photo <span class="optional">(optional)</span></label>
                                <input type="file" name="image" class="form-file" accept="image/jpeg,image/png,image/webp">
                                <small class="field-hint">Leave blank to keep the current front photo.</small>
                              </div>
                              <div class="form-group">
                                <label>Replace Back Photo <span class="optional">(optional)</span></label>
                                <input type="file" name="back_image" class="form-file" accept="image/jpeg,image/png,image/webp">
                                <?php if (!empty($p['back_image_url'])): ?>
                                  <label class="checkbox-inline" style="margin-top:0.35rem;">
                                    <input type="checkbox" name="remove_back_image" value="1">
                                    <span>Remove current back photo</span>
                                  </label>
                                <?php else: ?>
                                  <small class="field-hint">Optional second view for the product card.</small>
                                <?php endif; ?>
                              </div>
                            </div>

                            <div class="form-group">
                              <label>Per-Size Prices &amp; Stock <span class="req">*</span></label>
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
                            </div>

                            <div class="action-inline">
                              <button type="submit" class="btn btn-primary btn-sm">Save Product Changes</button>
                              <button type="button" class="btn btn-outline btn-sm" data-cancel-product-edit="<?= (int)$p['id'] ?>">Cancel</button>
                            </div>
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

      <!-- Discounts & Vouchers Management -->
      <section class="admin-section" id="vouchers">
        <!-- Shipping Fee Settings -->
        <div class="admin-panel" style="margin-bottom:1.5rem;">
          <div class="panel-header">
            <p class="eyebrow">Delivery Rates</p>
            <h2>Shipping Fee <em>Settings</em></h2>
            <p class="panel-lead">Automatically applies the Philippines rate for PH addresses and the International rate for all other countries. Set Free Shipping Minimum to <strong>0</strong> to disable automatic free shipping.</p>
          </div>

          <form method="POST" action="admin.php#vouchers" class="admin-form" id="shippingSettingsForm">
            <input type="hidden" name="action" value="update_shipping_settings">
            <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">

            <div class="shipping-settings-grid">
              <div class="form-group">
                <label for="shippingFeePh">Philippines Shipping Fee (₱) <span class="req">*</span></label>
                <input type="number" id="shippingFeePh" name="shipping_fee_ph" min="0" step="0.01" value="<?= h((string)$shippingSettings['shipping_fee_ph']) ?>" required>
              </div>
              <div class="form-group">
                <label for="shippingFeeIntl">Other Countries Shipping Fee (₱) <span class="req">*</span></label>
                <input type="number" id="shippingFeeIntl" name="shipping_fee_intl" min="0" step="0.01" value="<?= h((string)$shippingSettings['shipping_fee_intl']) ?>" required>
              </div>
              <div class="form-group">
                <label for="freeShippingMin">Free Shipping Minimum Order (₱) <span class="req">*</span></label>
                <input type="number" id="freeShippingMin" name="free_shipping_min" min="0" step="0.01" value="<?= h((string)$shippingSettings['free_shipping_min']) ?>" required>
              </div>
              <div class="form-group shipping-settings-btn-wrap">
                <button type="submit" class="btn btn-primary btn-block">Save Shipping Fees</button>
              </div>
            </div>
          </form>
        </div>

        <div class="admin-two-col">
          <!-- Create Voucher Form -->
          <div class="admin-panel">
            <div class="panel-header">
              <p class="eyebrow">Promotions</p>
              <h2>Create <em>Discount / Voucher</em></h2>
              <p class="panel-lead">Issue one-time access codes, limited-use vouchers, or open promo discounts that shoppers can redeem at checkout.</p>
            </div>

            <form method="POST" action="admin.php#vouchers" class="admin-form" id="voucherCreateForm">
              <input type="hidden" name="action" value="add_voucher">
              <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">

              <div class="form-group">
                <label for="voucherCode">Voucher Code <span class="req">*</span></label>
                <div class="voucher-code-input-row">
                  <input type="text" id="voucherCode" name="code" placeholder="e.g. LEAF10 or WELCOME100" maxlength="40" autocomplete="off" required>
                  <button type="button" class="btn btn-outline btn-sm" id="generateVoucherBtn">Generate</button>
                </div>
                <small class="field-hint">Letters, numbers, dashes (-), or underscores (_). Automatically uppercased.</small>
              </div>

              <div class="admin-form-row">
                <div class="form-group">
                  <label for="voucherScope">Voucher Category <span class="req">*</span></label>
                  <select id="voucherScope" name="voucher_scope" class="form-select">
                    <option value="item">Item Discount Voucher</option>
                    <option value="shipping">Shipping Fee Voucher</option>
                  </select>
                </div>

                <div class="form-group">
                  <label for="voucherVisibility">Availability <span class="req">*</span></label>
                  <select id="voucherVisibility" name="visibility" class="form-select">
                    <option value="public">Public (Available to all in dropdown)</option>
                    <option value="private">Private (Specific code only)</option>
                  </select>
                </div>
              </div>

              <div class="admin-form-row">
                <div class="form-group">
                  <label for="discountType">Discount Type <span class="req">*</span></label>
                  <select id="discountType" name="discount_type" class="form-select">
                    <option value="percent" data-scopes="item,shipping">Percentage (% Off)</option>
                    <option value="fixed" data-scopes="item,shipping">Fixed Amount (₱ Off)</option>
                    <option value="free_shipping" data-scopes="shipping">Free Shipping (100% Off Fee)</option>
                  </select>
                </div>

                <div class="form-group" id="discountValueGroup">
                  <label for="discountValue" id="discountValueLabel">Discount Value (%) <span class="req">*</span></label>
                  <input type="number" id="discountValue" name="discount_value" min="1" max="100" step="0.01" value="10" required>
                </div>
              </div>

              <div class="admin-form-row">
                <div class="form-group">
                  <label for="minSpend">Minimum Order (₱) <span class="optional">(optional)</span></label>
                  <input type="number" id="minSpend" name="min_spend" min="0" step="0.01" value="0" placeholder="0 = no minimum">
                </div>

                <div class="form-group" id="maxDiscountGroup">
                  <label for="maxDiscount">Max Discount Cap (₱) <span class="optional">(optional)</span></label>
                  <input type="number" id="maxDiscount" name="max_discount" min="1" step="0.01" placeholder="e.g. 300">
                </div>
              </div>

              <div class="admin-form-row">
                <div class="form-group">
                  <label for="accessMode">Redemption Access <span class="req">*</span></label>
                  <select id="accessMode" name="access_mode" class="form-select">
                    <option value="one_time">One-Time Access (1 use total)</option>
                    <option value="limited">Limited Uses (Custom limit)</option>
                    <option value="unlimited">Unlimited Uses</option>
                  </select>
                </div>

                <div class="form-group" id="usageLimitGroup" hidden>
                  <label for="usageLimit">Max Total Uses <span class="req">*</span></label>
                  <input type="number" id="usageLimit" name="usage_limit" min="1" step="1" value="10" placeholder="e.g. 25">
                </div>
              </div>

              <div class="form-group">
                <label class="checkbox-inline" for="perCustomerOnce">
                  <input type="checkbox" id="perCustomerOnce" name="per_customer_once" value="1">
                  <span>Limit to 1 redemption per customer (checked by email &amp; mobile number)</span>
                </label>
              </div>

              <div class="admin-form-row">
                <div class="form-group">
                  <label for="voucherExpires">Expires On <span class="optional">(optional)</span></label>
                  <input type="datetime-local" id="voucherExpires" name="expires_at">
                </div>

                <div class="form-group">
                  <label for="voucherDesc">Label / Note <span class="optional">(optional)</span></label>
                  <input type="text" id="voucherDesc" name="description" maxlength="180" placeholder="e.g. VIP 1-time voucher">
                </div>
              </div>

              <button type="submit" class="btn btn-primary btn-block">Create Voucher Code</button>
            </form>
          </div>

          <!-- Vouchers List -->
          <div class="admin-panel">
            <div class="panel-header">
              <p class="eyebrow">Active &amp; Past Codes</p>
              <h2>Discount <em>Vouchers</em> (<?= $activeVouchersCount ?> active / <?= count($vouchers) ?> total)</h2>
              <p class="panel-lead">Click any code to copy it. You can pause, reactivate, or delete vouchers anytime.</p>
            </div>

            <?php if (empty($vouchers)): ?>
              <p class="empty-note">No vouchers created yet. Create your first discount code on the left.</p>
            <?php else: ?>
              <div class="table-wrap">
                <table class="admin-table voucher-table">
                  <thead>
                    <tr>
                      <th>Code</th>
                      <th>Offer</th>
                      <th>Access &amp; Usage</th>
                      <th>Status</th>
                      <th>Action</th>
                    </tr>
                  </thead>
                  <tbody>
                    <?php foreach ($vouchers as $v): ?>
                      <?php
                        $vActive  = (int)($v['is_active'] ?? 0) === 1;
                        $vExpStr  = (string)($v['expires_at'] ?? '');
                        $vExpired = ($vExpStr !== '' && strtotime($vExpStr) < time());
                        $vLimit   = $v['usage_limit'] !== null ? (int)$v['usage_limit'] : null;
                        $vUsed    = (int)($v['used_count'] ?? 0);
                        $vUsedUp  = ($vLimit !== null && $vUsed >= $vLimit);

                        if (!$vActive) {
                            $vStatusLabel = 'Paused';
                            $vStatusCls   = 'status-pending';
                        } elseif ($vExpired) {
                            $vStatusLabel = 'Expired';
                            $vStatusCls   = 'status-rejected';
                        } elseif ($vUsedUp) {
                            $vStatusLabel = 'Redeemed';
                            $vStatusCls   = 'status-rejected';
                        } else {
                            $vStatusLabel = 'Active';
                            $vStatusCls   = 'status-approved';
                        }

                        if ($vLimit === 1) {
                            $usageText = $vUsed . ' / 1 · One-time';
                        } elseif ($vLimit !== null) {
                            $usageText = $vUsed . ' / ' . $vLimit . ' uses';
                        } else {
                            $usageText = $vUsed . ' / ∞ Unlimited';
                        }
                      ?>
                      <tr>
                        <td data-label="Code">
                          <button type="button" class="voucher-code-pill" data-copy-code="<?= h((string)$v['code']) ?>" title="Click to copy code">
                            <code><?= h((string)$v['code']) ?></code>
                          </button>
                          <?php
                            $vScope = (string)($v['voucher_scope'] ?? (($v['discount_type'] ?? '') === 'free_shipping' ? 'shipping' : 'item'));
                            $vVis   = (string)($v['visibility'] ?? 'public');
                          ?>
                          <div class="table-sub" style="margin-top:0.25rem;">
                            <span class="mini-pill"><?= $vScope === 'shipping' ? 'Shipping' : 'Item' ?></span>
                            <span class="mini-pill"><?= $vVis === 'private' ? 'Code-Only' : 'Public' ?></span>
                          </div>
                          <?php if (!empty($v['description'])): ?>
                            <div class="table-sub"><?= h((string)$v['description']) ?></div>
                          <?php endif; ?>
                        </td>
                        <td data-label="Offer">
                          <strong><?= h(format_voucher_label($v)) ?></strong>
                          <?php if ((float)($v['min_spend'] ?? 0) > 0): ?>
                            <div class="table-sub">Min. spend <?= h(peso((float)$v['min_spend'])) ?></div>
                          <?php endif; ?>
                          <?php if ($vExpStr !== ''): ?>
                            <div class="table-sub">Exp: <?= h(date('M j, Y g:i A', strtotime($vExpStr))) ?></div>
                          <?php else: ?>
                            <div class="table-sub">No expiry</div>
                          <?php endif; ?>
                        </td>
                        <td data-label="Usage">
                          <strong><?= h($usageText) ?></strong>
                          <?php if ((int)($v['per_customer_once'] ?? 0) === 1): ?>
                            <div class="table-sub"><span class="mini-pill">1× per customer</span></div>
                          <?php endif; ?>
                        </td>
                        <td data-label="Status">
                          <span class="status-pill <?= h($vStatusCls) ?>"><?= h($vStatusLabel) ?></span>
                        </td>
                        <td data-label="Action" class="cell-full">
                          <div class="action-inline voucher-actions">
                            <button type="button" class="btn-edit-link" data-toggle-voucher-edit="<?= (int)$v['id'] ?>">Edit</button>
                            <form method="POST" action="admin.php#vouchers"
                              data-confirm-title="<?= $vActive ? 'Pause Voucher?' : 'Activate Voucher?' ?>"
                              data-confirm="<?= $vActive ? 'Pause voucher ' . h((string)$v['code']) . ' (' . h(format_voucher_label($v)) . ')? Shoppers will not be able to redeem it until reactivated.' : 'Activate voucher ' . h((string)$v['code']) . ' (' . h(format_voucher_label($v)) . ')? Shoppers will be able to redeem it right away.' ?>"
                              data-confirm-ok="<?= $vActive ? 'Yes, Pause' : 'Yes, Activate' ?>"
                              <?= $vActive ? 'data-confirm-variant="danger"' : '' ?>>
                              <input type="hidden" name="action" value="toggle_voucher">
                              <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
                              <input type="hidden" name="voucher_id" value="<?= (int)$v['id'] ?>">
                              <button type="submit" class="<?= $vActive ? 'btn-reject' : 'btn-approve' ?>">
                                <?= $vActive ? 'Pause' : 'Activate' ?>
                              </button>
                            </form>
                            <form method="POST" action="admin.php#vouchers"
                              data-confirm-title="Delete Voucher?"
                              data-confirm="Are you sure you want to permanently delete this voucher?&#10;&#10;Code: <?= h((string)$v['code']) ?>&#10;Offer: <?= h(format_voucher_label($v)) ?>&#10;Usage: <?= h($usageText) ?>&#10;&#10;This action cannot be undone."
                              data-confirm-ok="Yes, Delete"
                              data-confirm-variant="danger">
                              <input type="hidden" name="action" value="delete_voucher">
                              <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
                              <input type="hidden" name="voucher_id" value="<?= (int)$v['id'] ?>">
                              <button type="submit" class="btn-danger-link">Delete</button>
                            </form>
                          </div>
                        </td>
                      </tr>
                      <?php
                        $vEditAccess = ($vLimit === 1) ? 'one_time' : ($vLimit !== null ? 'limited' : 'unlimited');
                        $vEditExpVal = $vExpStr !== '' ? date('Y-m-d\TH:i', strtotime($vExpStr)) : '';
                        $vEditType   = (string)($v['discount_type'] ?? 'percent');
                      ?>
                      <tr class="voucher-edit-row" id="voucherEditRow-<?= (int)$v['id'] ?>" hidden>
                        <td colspan="5" class="cell-full voucher-edit-cell">
                          <form method="POST" action="admin.php#vouchers" class="admin-form voucher-edit-form" data-voucher-edit-form>
                            <input type="hidden" name="action" value="update_voucher">
                            <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
                            <input type="hidden" name="voucher_id" value="<?= (int)$v['id'] ?>">

                            <div class="voucher-edit-header">
                              <strong>Edit Voucher: <code><?= h((string)$v['code']) ?></code></strong>
                              <span class="table-sub">Used <?= $vUsed ?> time<?= $vUsed === 1 ? '' : 's' ?></span>
                            </div>

                            <div class="admin-form-row">
                              <div class="form-group">
                                <label>Voucher Code <span class="req">*</span></label>
                                <input type="text" name="code" value="<?= h((string)$v['code']) ?>" maxlength="40" required data-code-input>
                              </div>
                              <div class="form-group">
                                <label>Label / Note</label>
                                <input type="text" name="description" value="<?= h((string)($v['description'] ?? '')) ?>" maxlength="180" placeholder="Optional note">
                              </div>
                            </div>

                            <div class="admin-form-row">
                              <div class="form-group">
                                <label>Voucher Category <span class="req">*</span></label>
                                <select name="voucher_scope" class="form-select" data-scope-select>
                                  <option value="item"<?= $vScope === 'item' ? ' selected' : '' ?>>Item Discount Voucher</option>
                                  <option value="shipping"<?= $vScope === 'shipping' ? ' selected' : '' ?>>Shipping Fee Voucher</option>
                                </select>
                              </div>
                              <div class="form-group">
                                <label>Availability <span class="req">*</span></label>
                                <select name="visibility" class="form-select">
                                  <option value="public"<?= $vVis === 'public' ? ' selected' : '' ?>>Public (Available to all in dropdown)</option>
                                  <option value="private"<?= $vVis === 'private' ? ' selected' : '' ?>>Private (Specific code only)</option>
                                </select>
                              </div>
                            </div>

                            <div class="admin-form-row">
                              <div class="form-group">
                                <label>Discount Type <span class="req">*</span></label>
                                <select name="discount_type" class="form-select" data-type-select>
                                  <option value="percent" data-scopes="item,shipping"<?= $vEditType === 'percent' ? ' selected' : '' ?>>Percentage (% Off)</option>
                                  <option value="fixed" data-scopes="item,shipping"<?= $vEditType === 'fixed' ? ' selected' : '' ?>>Fixed Amount (₱ Off)</option>
                                  <option value="free_shipping" data-scopes="shipping"<?= $vEditType === 'free_shipping' ? ' selected' : '' ?>>Free Shipping (100% Off Fee)</option>
                                </select>
                              </div>
                              <div class="form-group" data-val-group>
                                <label data-val-label>Discount Value <span class="req">*</span></label>
                                <input type="number" name="discount_value" min="1" step="0.01" value="<?= h((string)(float)$v['discount_value']) ?>" data-val-input required>
                              </div>
                            </div>

                            <div class="admin-form-row">
                              <div class="form-group">
                                <label>Minimum Order (₱)</label>
                                <input type="number" name="min_spend" min="0" step="0.01" value="<?= h((string)(float)$v['min_spend']) ?>">
                              </div>
                              <div class="form-group" data-max-group>
                                <label>Max Discount Cap (₱)</label>
                                <input type="number" name="max_discount" min="1" step="0.01" value="<?= $v['max_discount'] !== null ? h((string)(float)$v['max_discount']) : '' ?>" placeholder="Optional">
                              </div>
                            </div>

                            <div class="admin-form-row">
                              <div class="form-group">
                                <label>Redemption Access <span class="req">*</span></label>
                                <select name="access_mode" class="form-select" data-access-select>
                                  <option value="one_time"<?= $vEditAccess === 'one_time' ? ' selected' : '' ?>>One-Time Access (1 use total)</option>
                                  <option value="limited"<?= $vEditAccess === 'limited' ? ' selected' : '' ?>>Limited Uses (Custom limit)</option>
                                  <option value="unlimited"<?= $vEditAccess === 'unlimited' ? ' selected' : '' ?>>Unlimited Uses</option>
                                </select>
                              </div>
                              <div class="form-group" data-limit-group<?= $vEditAccess !== 'limited' ? ' hidden' : '' ?>>
                                <label>Max Total Uses <span class="req">*</span></label>
                                <input type="number" name="usage_limit" min="1" step="1" value="<?= $vLimit !== null ? (int)$vLimit : 10 ?>" data-limit-input>
                              </div>
                            </div>

                            <div class="admin-form-row">
                              <div class="form-group">
                                <label>Expires On</label>
                                <input type="datetime-local" name="expires_at" value="<?= h($vEditExpVal) ?>">
                              </div>
                              <div class="form-group" style="display:flex;align-items:flex-end;">
                                <label class="checkbox-inline">
                                  <input type="checkbox" name="per_customer_once" value="1"<?= (int)($v['per_customer_once'] ?? 0) === 1 ? ' checked' : '' ?>>
                                  <span>Limit to 1× per customer</span>
                                </label>
                              </div>
                            </div>

                            <div class="action-inline">
                              <button type="submit" class="btn btn-primary btn-sm">Save Voucher Changes</button>
                              <button type="button" class="btn btn-outline btn-sm" data-cancel-voucher-edit="<?= (int)$v['id'] ?>">Cancel</button>
                            </div>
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
        <div
          class="admin-panel orders-panel"
          id="ordersPanel"
          data-csrf="<?= h($csrfToken) ?>"
          data-view="<?= h($ordersView) ?>"
          data-page="<?= $ordersPage ?>"
          data-per-page="<?= $ordersPerPage ?>"
          data-total-orders="<?= $ordersTotal ?>"
          data-latest-order-id="<?= $latestOrderId ?>"
        >
          <div class="panel-header orders-panel-header">
            <div>
              <p class="eyebrow">Fulfillment</p>
              <h2>Customer <em>Orders</em> (<span id="ordersCountBadge"><?= $ordersViewTotal ?></span>)</h2>
            </div>
            <div class="orders-live-controls">
              <div class="orders-view-tabs" id="ordersViewTabs" role="tablist" aria-label="Order queue view">
                <button
                  type="button"
                  class="orders-tab-btn<?= $ordersView === 'active' ? ' is-active' : '' ?>"
                  data-orders-view="active"
                  role="tab"
                  aria-selected="<?= $ordersView === 'active' ? 'true' : 'false' ?>"
                >
                  <span>Active</span>
                  <span class="orders-tab-count" id="ordersActiveTabCount"><?= $ordersActiveCount ?></span>
                </button>
                <button
                  type="button"
                  class="orders-tab-btn<?= $ordersView === 'archived' ? ' is-active' : '' ?>"
                  data-orders-view="archived"
                  role="tab"
                  aria-selected="<?= $ordersView === 'archived' ? 'true' : 'false' ?>"
                >
                  <span>Archived</span>
                  <span class="orders-tab-count" id="ordersArchivedTabCount"><?= $ordersArchivedCount ?></span>
                </button>
              </div>
            </div>
          </div>

          <p class="empty-note" id="ordersEmptyNote"<?= !empty($orders) ? ' hidden' : '' ?>>
            <?= $ordersView === 'archived' ? 'No archived orders yet.' : 'No active customer orders right now.' ?>
          </p>

          <div class="table-wrap" id="ordersTableWrap"<?= empty($orders) ? ' hidden' : '' ?>>
            <table class="admin-table orders-table">
              <thead>
                <tr>
                  <th>Tracking ID</th>
                  <th>Customer</th>
                  <th>Items</th>
                  <th>Payment</th>
                  <th>Total</th>
                  <th>Status</th>
                  <th>Action</th>
                </tr>
              </thead>
              <tbody id="ordersTableBody">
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
                  <tr data-order-row="<?= (int)$o['id'] ?>">
                    <td data-label="Tracking ID">
                      <code>#<?= h((string)$o['tracking_id']) ?></code>
                      <div class="table-sub"><?= h(format_order_datetime((string)$o['created_at'])) ?></div>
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
                    <td data-label="Total">
                      <strong><?= h(peso((float)$o['total_amount'])) ?></strong>
                      <?php
                        $oVoucher  = (string)($o['voucher_code'] ?? ($decoded['voucher_code'] ?? ''));
                        $oDiscount = isset($o['discount_amount']) && (float)$o['discount_amount'] > 0
                            ? (float)$o['discount_amount']
                            : (float)($decoded['discount_amount'] ?? 0);
                        $oShipVoucher  = (string)($o['shipping_voucher_code'] ?? ($decoded['shipping_voucher_code'] ?? ''));
                        $oShipDiscount = isset($o['shipping_discount_amount']) && (float)$o['shipping_discount_amount'] > 0
                            ? (float)$o['shipping_discount_amount']
                            : (float)($decoded['shipping_discount_amount'] ?? 0);
                      ?>
                      <?php if ($oVoucher !== '' && $oDiscount > 0): ?>
                        <div class="table-sub voucher-order-tag">
                          Item <code><?= h($oVoucher) ?></code> (−<?= h(peso($oDiscount)) ?>)
                        </div>
                      <?php endif; ?>
                      <?php if ($oShipVoucher !== '' && $oShipDiscount > 0): ?>
                        <div class="table-sub voucher-order-tag">
                          Ship <code><?= h($oShipVoucher) ?></code> (−<?= h(peso($oShipDiscount)) ?>)
                        </div>
                      <?php endif; ?>
                    </td>
                    <td data-label="Status">
                      <span class="status-pill <?= h($sInfo['cls']) ?>"><?= h($sInfo['label']) ?></span>
                      <?php if (!empty($o['status_note'])): ?>
                        <div class="table-sub" style="margin-top:0.25rem;"><?= h((string)$o['status_note']) ?></div>
                      <?php endif; ?>
                      <?php if (!empty($o['archived_at'])): ?>
                        <div class="table-sub" style="margin-top:0.25rem;">Archived <?= h((string)$o['archived_at']) ?></div>
                      <?php endif; ?>
                    </td>
                    <td data-label="Action" class="cell-full">
                      <div class="action-inline order-actions">
                        <?php if ($ordersView === 'archived'): ?>
                          <button type="button" class="btn-restore" data-order-action="restore_order" data-order-id="<?= (int)$o['id'] ?>" data-tracking-id="<?= h((string)$o['tracking_id']) ?>">Restore</button>
                          <button type="button" class="btn-danger-link" data-order-action="delete_order" data-order-id="<?= (int)$o['id'] ?>" data-tracking-id="<?= h((string)$o['tracking_id']) ?>" data-order-status="<?= h($ordStatus) ?>">Delete</button>
                        <?php elseif ($ordStatus === 'pending_verification'): ?>
                          <button type="button" class="btn-approve" data-order-action="update_order_status" data-order-id="<?= (int)$o['id'] ?>" data-tracking-id="<?= h((string)$o['tracking_id']) ?>" data-new-status="confirmed">Accept Payment</button>
                          <button type="button" class="btn-reject" data-order-action="update_order_status" data-order-id="<?= (int)$o['id'] ?>" data-tracking-id="<?= h((string)$o['tracking_id']) ?>" data-new-status="rejected" data-reject-mode="reject">Reject</button>
                        <?php elseif ($ordStatus === 'confirmed'): ?>
                          <button type="button" class="btn-approve" data-order-action="update_order_status" data-order-id="<?= (int)$o['id'] ?>" data-tracking-id="<?= h((string)$o['tracking_id']) ?>" data-new-status="shipped">Mark Shipped</button>
                          <button type="button" class="btn-reject" data-order-action="update_order_status" data-order-id="<?= (int)$o['id'] ?>" data-tracking-id="<?= h((string)$o['tracking_id']) ?>" data-new-status="rejected" data-reject-mode="cancel">Cancel</button>
                        <?php elseif ($ordStatus === 'shipped'): ?>
                          <button type="button" class="btn-approve" data-order-action="update_order_status" data-order-id="<?= (int)$o['id'] ?>" data-tracking-id="<?= h((string)$o['tracking_id']) ?>" data-new-status="delivered">Mark Delivered</button>
                        <?php elseif (in_array($ordStatus, ['rejected', 'delivered'], true)): ?>
                          <button type="button" class="btn-archive" data-order-action="archive_order" data-order-id="<?= (int)$o['id'] ?>" data-tracking-id="<?= h((string)$o['tracking_id']) ?>" data-order-status="<?= h($ordStatus) ?>">Archive</button>
                        <?php else: ?>
                          <span class="table-sub">No actions</span>
                        <?php endif; ?>
                      </div>
                    </td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>

          <nav class="audit-pagination orders-pagination" id="ordersPagination" aria-label="Customer orders pagination"<?= $ordersViewTotal === 0 ? ' hidden' : '' ?>>
            <div class="audit-pagination-meta">
              <span class="audit-page-info" id="ordersPageInfo">
                Showing <strong><?= $ordersRangeStart ?>&ndash;<?= $ordersRangeEnd ?></strong> of <strong><?= number_format($ordersViewTotal) ?></strong> order<?= $ordersViewTotal === 1 ? '' : 's' ?>
              </span>
              <div class="audit-per-page-form">
                <label for="ordersPerPage">Rows:</label>
                <select id="ordersPerPage" name="orders_per_page">
                  <?php foreach ([10, 20, 50] as $opt): ?>
                    <option value="<?= $opt ?>"<?= $ordersPerPage === $opt ? ' selected' : '' ?>><?= $opt ?></option>
                  <?php endforeach; ?>
                </select>
              </div>
            </div>

            <div class="audit-pagination-controls" id="ordersPaginationControls">
              <?php if ($ordersPage > 1): ?>
                <button type="button" class="audit-page-btn" data-orders-page="<?= $ordersPage - 1 ?>" aria-label="Previous page">&larr; Prev</button>
              <?php else: ?>
                <span class="audit-page-btn is-disabled" aria-disabled="true">&larr; Prev</span>
              <?php endif; ?>

              <div class="audit-page-numbers">
                <?php foreach (build_orders_page_numbers($ordersPage, $ordersTotalPages) as $pNum): ?>
                  <?php if ($pNum === '...'): ?>
                    <span class="audit-page-ellipsis" aria-hidden="true">&hellip;</span>
                  <?php elseif ((int)$pNum === $ordersPage): ?>
                    <span class="audit-page-num is-active" aria-current="page"><?= (int)$pNum ?></span>
                  <?php else: ?>
                    <button type="button" class="audit-page-num" data-orders-page="<?= (int)$pNum ?>"><?= (int)$pNum ?></button>
                  <?php endif; ?>
                <?php endforeach; ?>
              </div>

              <?php if ($ordersPage < $ordersTotalPages): ?>
                <button type="button" class="audit-page-btn" data-orders-page="<?= $ordersPage + 1 ?>" aria-label="Next page">Next &rarr;</button>
              <?php else: ?>
                <span class="audit-page-btn is-disabled" aria-disabled="true">Next &rarr;</span>
              <?php endif; ?>
            </div>
          </nav>
        </div>
      </section>

      <!-- Customer Ratings & Reviews -->
      <section class="admin-section" id="reviews">
        <div class="admin-panel">
          <div class="panel-header">
            <p class="eyebrow">Customer Feedback</p>
            <h2>Product <em>Ratings &amp; Reviews</em> (<?= $reviewCount ?>)</h2>
            <p class="panel-lead">Verified star ratings and comments submitted by customers after placing an order.</p>
          </div>

          <?php if ($reviewCount > 0): ?>
            <div class="admin-review-summary">
              <div class="admin-review-overall">
                <span class="rating-stars" aria-hidden="true">
                  <?php for ($s = 1; $s <= 5; $s++): ?>
                    <span class="rating-star<?= $s <= (int)round($avgStoreRating) ? ' is-filled' : '' ?>">★</span>
                  <?php endfor; ?>
                </span>
                <strong><?= number_format($avgStoreRating, 1) ?> / 5.0</strong>
                <span>overall across <?= $reviewCount ?> <?= $reviewCount === 1 ? 'review' : 'reviews' ?></span>
              </div>
              <div class="admin-review-pills">
                <?php foreach ($productRatings as $sku => $stat): ?>
                  <span class="admin-review-pill">
                    <strong><?= h($productNameBySku[$sku] ?? $sku) ?>:</strong>
                    ★ <?= number_format((float)$stat['avg'], 1) ?> (<?= (int)$stat['count'] ?>)
                  </span>
                <?php endforeach; ?>
              </div>
            </div>
          <?php endif; ?>

          <?php if (empty($reviews)): ?>
            <p class="empty-note">No customer ratings or reviews have been submitted yet.</p>
          <?php else: ?>
            <div class="table-wrap">
              <table class="admin-table reviews-admin-table">
                <thead>
                  <tr>
                    <th>Order ID</th>
                    <th>Product</th>
                    <th>Customer</th>
                    <th>Rating</th>
                    <th>Comment</th>
                    <th>Date</th>
                    <th>Action</th>
                  </tr>
                </thead>
                <tbody>
                  <?php foreach ($reviews as $rev): ?>
                    <?php
                      $revSku = (string)$rev['product_sku'];
                      $revProdName = $productNameBySku[$revSku] ?? $revSku;
                      $revStars = max(1, min(5, (int)$rev['rating']));
                      $revComment = trim((string)($rev['comment'] ?? ''));
                      $revDate = !empty($rev['created_at']) ? date('M j, Y · g:i A', strtotime((string)$rev['created_at'])) : '—';
                    ?>
                    <tr>
                      <td data-label="Order ID"><code>#<?= h((string)$rev['tracking_id']) ?></code></td>
                      <td data-label="Product">
                        <strong><?= h($revProdName) ?></strong><br>
                        <small class="text-muted"><?= h($revSku) ?></small>
                      </td>
                      <td data-label="Customer"><?= h((string)$rev['customer_name']) ?></td>
                      <td data-label="Rating">
                        <span class="admin-review-stars" aria-label="<?= $revStars ?> out of 5 stars">
                          <span class="rating-stars" aria-hidden="true">
                            <?php for ($s = 1; $s <= 5; $s++): ?>
                              <span class="rating-star<?= $s <= $revStars ? ' is-filled' : '' ?>">★</span>
                            <?php endfor; ?>
                          </span>
                          <strong><?= $revStars ?>/5</strong>
                        </span>
                      </td>
                      <td data-label="Comment" class="admin-review-comment-cell">
                        <?php if ($revComment !== ''): ?>
                          <p class="admin-review-comment"><?= nl2br(h($revComment)) ?></p>
                        <?php else: ?>
                          <span class="text-muted">No written comment</span>
                        <?php endif; ?>
                      </td>
                      <td data-label="Date"><?= h($revDate) ?></td>
                      <td data-label="Action" class="cell-full">
                        <div class="action-inline voucher-actions">
                          <form method="POST" action="admin.php#reviews" data-confirm-title="Delete Review?" data-confirm="Remove this <?= $revStars ?>-star review by <?= h((string)$rev['customer_name']) ?>? This cannot be undone." data-confirm-ok="Yes, Delete" data-confirm-variant="danger">
                            <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
                            <input type="hidden" name="action" value="delete_review">
                            <input type="hidden" name="review_id" value="<?= (int)$rev['id'] ?>">
                            <button type="submit" class="btn-danger-link">Delete</button>
                          </form>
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
  <script>
    (function () {
      const codeInput = document.getElementById('voucherCode');
      const genBtn = document.getElementById('generateVoucherBtn');
      const scopeSelect = document.getElementById('voucherScope');
      const typeSelect = document.getElementById('discountType');
      const valGroup = document.getElementById('discountValueGroup');
      const valLabel = document.getElementById('discountValueLabel');
      const valInput = document.getElementById('discountValue');
      const maxGroup = document.getElementById('maxDiscountGroup');
      const accessSelect = document.getElementById('accessMode');
      const limitGroup = document.getElementById('usageLimitGroup');
      const limitInput = document.getElementById('usageLimit');

      if (codeInput) {
        codeInput.addEventListener('input', function () {
          codeInput.value = codeInput.value.toUpperCase().replace(/[^A-Z0-9_-]/g, '').slice(0, 40);
        });
      }

      if (genBtn && codeInput) {
        genBtn.addEventListener('click', function () {
          const chars = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
          let part = '';
          for (let i = 0; i < 6; i++) {
            part += chars.charAt(Math.floor(Math.random() * chars.length));
          }
          codeInput.value = (scopeSelect && scopeSelect.value === 'shipping' ? 'SHIP-' : 'LT-') + part;
          codeInput.focus();
        });
      }

      function syncVoucherScope() {
        if (!scopeSelect || !typeSelect) return;
        const sc = scopeSelect.value;
        Array.from(typeSelect.options).forEach(function (opt) {
          const allowed = (opt.dataset.scopes || '').split(',');
          const ok = allowed.indexOf(sc) !== -1;
          opt.hidden = !ok;
          opt.disabled = !ok;
        });
        if (sc === 'shipping') {
          typeSelect.value = 'free_shipping';
        } else if (typeSelect.value === 'free_shipping') {
          typeSelect.value = 'percent';
        }
        syncDiscountType();
      }

      function syncDiscountType() {
        if (!typeSelect) return;
        const t = typeSelect.value;
        const isShip = scopeSelect && scopeSelect.value === 'shipping';
        if (t === 'free_shipping') {
          if (valGroup) valGroup.hidden = true;
          if (valInput) { valInput.required = false; valInput.value = '0'; }
          if (maxGroup) maxGroup.hidden = true;
        } else if (t === 'fixed') {
          if (valGroup) valGroup.hidden = false;
          if (valLabel) valLabel.innerHTML = (isShip ? 'Shipping Discount (₱)' : 'Discount Amount (₱)') + ' <span class="req">*</span>';
          if (valInput) { valInput.required = true; valInput.removeAttribute('max'); valInput.min = '1'; if (valInput.value === '0') valInput.value = isShip ? '50' : '100'; }
          if (maxGroup) maxGroup.hidden = true;
        } else {
          if (valGroup) valGroup.hidden = false;
          if (valLabel) valLabel.innerHTML = (isShip ? 'Shipping Discount (%)' : 'Discount Value (%)') + ' <span class="req">*</span>';
          if (valInput) { valInput.required = true; valInput.max = '100'; valInput.min = '1'; if (valInput.value === '0' || Number(valInput.value) > 100) valInput.value = '10'; }
          if (maxGroup) maxGroup.hidden = false;
        }
      }

      function syncAccessMode() {
        if (!accessSelect) return;
        const isLimited = accessSelect.value === 'limited';
        if (limitGroup) limitGroup.hidden = !isLimited;
        if (limitInput) limitInput.required = isLimited;
      }

      if (scopeSelect) {
        scopeSelect.addEventListener('change', syncVoucherScope);
      }
      if (typeSelect) {
        typeSelect.addEventListener('change', syncDiscountType);
      }
      if (scopeSelect) {
        syncVoucherScope();
      } else if (typeSelect) {
        syncDiscountType();
      }
      if (accessSelect) {
        accessSelect.addEventListener('change', syncAccessMode);
        syncAccessMode();
      }

      function buildVoucherSummary(form) {
        const fd = new FormData(form);
        const code = String(fd.get('code') || '').trim().toUpperCase();
        const scope = String(fd.get('voucher_scope') || 'item');
        const visibility = String(fd.get('visibility') || 'public');
        const type = String(fd.get('discount_type') || 'percent');
        const val = Number(fd.get('discount_value') || 0);
        const minSpend = Number(fd.get('min_spend') || 0);
        const maxDcRaw = String(fd.get('max_discount') || '').trim();
        const maxDc = maxDcRaw !== '' ? Number(maxDcRaw) : 0;
        const access = String(fd.get('access_mode') || 'one_time');
        const limit = Number(fd.get('usage_limit') || 0);
        const perCust = fd.get('per_customer_once') ? 'Yes (1× per customer)' : 'No';
        const expiresRaw = String(fd.get('expires_at') || '').trim();
        const desc = String(fd.get('description') || '').trim();

        let offerText = '';
        if (type === 'free_shipping') {
          offerText = 'Free Shipping (100% off shipping fee)';
        } else if (type === 'fixed') {
          offerText = '₱' + val.toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) +
            (scope === 'shipping' ? ' OFF Shipping' : ' OFF Items');
        } else {
          offerText = val + '% OFF' + (scope === 'shipping' ? ' Shipping' : ' Items') +
            (maxDc > 0 ? ' (max ₱' + maxDc.toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) + ')' : '');
        }

        let accessText = 'Unlimited uses';
        if (access === 'one_time') accessText = 'One-Time Access (1 use total)';
        else if (access === 'limited') accessText = 'Limited (' + limit + ' total uses)';

        const lines = [
          'Code: ' + code,
          'Category: ' + (scope === 'shipping' ? 'Shipping Fee Voucher' : 'Item Discount Voucher'),
          'Availability: ' + (visibility === 'private' ? 'Private (Specific code only)' : 'Public (Shown in checkout dropdown)'),
          'Offer: ' + offerText,
          'Minimum Order: ' + (minSpend > 0 ? '₱' + minSpend.toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) : 'None'),
          'Access Limit: ' + accessText,
          'Limit 1× per Customer: ' + perCust,
          'Expires: ' + (expiresRaw ? expiresRaw.replace('T', ' ') : 'Never'),
        ];
        if (desc) lines.push('Note: ' + desc);
        return lines.join('\n');
      }

      // Summary confirmation popup when creating a new voucher
      const createForm = document.getElementById('voucherCreateForm');
      if (createForm) {
        createForm.addEventListener('submit', async function (e) {
          if (createForm.dataset.confirmed === 'true') return;
          e.preventDefault();
          if (!createForm.reportValidity()) return;
          const ok = await window.ltConfirm({
            title: 'Create This Voucher?',
            message: 'Please double-check the voucher summary before creating:\n\n' + buildVoucherSummary(createForm),
            confirmText: 'Yes, Create Voucher',
          });
          if (!ok) return;
          createForm.dataset.confirmed = 'true';
          createForm.submit();
        });
      }

      // Inline Edit Voucher toggles, dynamic field syncing, and summary confirmation popups
      document.querySelectorAll('[data-toggle-voucher-edit]').forEach(function (btn) {
        btn.addEventListener('click', function () {
          const id = btn.getAttribute('data-toggle-voucher-edit');
          const row = document.getElementById('voucherEditRow-' + id);
          if (!row) return;
          const willShow = row.hidden;
          document.querySelectorAll('.voucher-edit-row').forEach(function (r) { r.hidden = true; });
          row.hidden = !willShow;
          if (willShow) {
            const codeEl = row.querySelector('[data-code-input]');
            if (codeEl) codeEl.focus();
          }
        });
      });

      document.querySelectorAll('[data-cancel-voucher-edit]').forEach(function (btn) {
        btn.addEventListener('click', function () {
          const id = btn.getAttribute('data-cancel-voucher-edit');
          const row = document.getElementById('voucherEditRow-' + id);
          if (row) row.hidden = true;
        });
      });

      document.querySelectorAll('[data-voucher-edit-form]').forEach(function (form) {
        const cIn = form.querySelector('[data-code-input]');
        const scSel = form.querySelector('[data-scope-select]');
        const tSel = form.querySelector('[data-type-select]');
        const vGrp = form.querySelector('[data-val-group]');
        const vLbl = form.querySelector('[data-val-label]');
        const vIn = form.querySelector('[data-val-input]');
        const mGrp = form.querySelector('[data-max-group]');
        const aSel = form.querySelector('[data-access-select]');
        const lGrp = form.querySelector('[data-limit-group]');
        const lIn = form.querySelector('[data-limit-input]');

        if (cIn) {
          cIn.addEventListener('input', function () {
            cIn.value = cIn.value.toUpperCase().replace(/[^A-Z0-9_-]/g, '').slice(0, 40);
          });
        }

        function syncEditType() {
          if (!tSel) return;
          const t = tSel.value;
          const isShip = scSel && scSel.value === 'shipping';
          if (t === 'free_shipping') {
            if (vGrp) vGrp.hidden = true;
            if (vIn) { vIn.required = false; vIn.value = '0'; }
            if (mGrp) mGrp.hidden = true;
          } else if (t === 'fixed') {
            if (vGrp) vGrp.hidden = false;
            if (vLbl) vLbl.innerHTML = (isShip ? 'Shipping Discount (₱)' : 'Discount Amount (₱)') + ' <span class="req">*</span>';
            if (vIn) { vIn.required = true; vIn.removeAttribute('max'); vIn.min = '1'; if (Number(vIn.value) <= 0) vIn.value = isShip ? '50' : '100'; }
            if (mGrp) mGrp.hidden = true;
          } else {
            if (vGrp) vGrp.hidden = false;
            if (vLbl) vLbl.innerHTML = (isShip ? 'Shipping Discount (%)' : 'Discount Value (%)') + ' <span class="req">*</span>';
            if (vIn) { vIn.required = true; vIn.max = '100'; vIn.min = '1'; if (Number(vIn.value) <= 0 || Number(vIn.value) > 100) vIn.value = '10'; }
            if (mGrp) mGrp.hidden = false;
          }
        }

        function syncEditScope(resetDefault) {
          if (!scSel || !tSel) return;
          const sc = scSel.value;
          Array.from(tSel.options).forEach(function (opt) {
            const allowed = (opt.dataset.scopes || '').split(',');
            const ok = allowed.indexOf(sc) !== -1;
            opt.hidden = !ok;
            opt.disabled = !ok;
          });
          if (resetDefault) {
            if (sc === 'shipping') tSel.value = 'free_shipping';
            else if (tSel.value === 'free_shipping') tSel.value = 'percent';
          }
          syncEditType();
        }

        function syncEditAccess() {
          if (!aSel) return;
          const isLim = aSel.value === 'limited';
          if (lGrp) lGrp.hidden = !isLim;
          if (lIn) lIn.required = isLim;
        }

        if (scSel) scSel.addEventListener('change', function () { syncEditScope(true); });
        if (tSel) tSel.addEventListener('change', syncEditType);
        if (aSel) aSel.addEventListener('change', syncEditAccess);
        syncEditScope(false);
        syncEditAccess();

        form.addEventListener('submit', async function (e) {
          if (form.dataset.confirmed === 'true') return;
          e.preventDefault();
          if (!form.reportValidity()) return;
          const ok = await window.ltConfirm({
            title: 'Save Voucher Changes?',
            message: 'Are you sure you want to update this voucher with these details?\n\n' + buildVoucherSummary(form),
            confirmText: 'Yes, Save Changes',
          });
          if (!ok) return;
          form.dataset.confirmed = 'true';
          form.submit();
        });
      });

      // Summary confirmation popup when updating shipping fee settings
      const shipForm = document.getElementById('shippingSettingsForm');
      if (shipForm) {
        shipForm.addEventListener('submit', async function (e) {
          if (shipForm.dataset.confirmed === 'true') return;
          e.preventDefault();
          if (!shipForm.reportValidity()) return;
          const fd = new FormData(shipForm);
          const ph = Number(fd.get('shipping_fee_ph') || 0);
          const intl = Number(fd.get('shipping_fee_intl') || 0);
          const freeMin = Number(fd.get('free_shipping_min') || 0);
          const fmt = function (n) { return '₱' + n.toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); };
          const summary = [
            'Philippines Shipping Fee: ' + fmt(ph),
            'Other Countries Shipping Fee: ' + fmt(intl),
            'Free Shipping Threshold: ' + (freeMin > 0 ? 'Orders ' + fmt(freeMin) + ' and up' : 'Disabled (always charge shipping)'),
          ].join('\n');
          const ok = await window.ltConfirm({
            title: 'Save Shipping Fees?',
            message: 'Are you sure you want to update the live storefront shipping rates?\n\n' + summary,
            confirmText: 'Yes, Save Rates',
          });
          if (!ok) return;
          shipForm.dataset.confirmed = 'true';
          shipForm.submit();
        });
      }

      // Inline Edit Product toggles & confirmation summary
      document.querySelectorAll('[data-toggle-product-edit]').forEach(function (btn) {
        btn.addEventListener('click', function () {
          const id = btn.getAttribute('data-toggle-product-edit');
          const row = document.getElementById('productEditRow-' + id);
          if (!row) return;
          const willShow = row.hidden;
          document.querySelectorAll('.product-edit-row').forEach(function (r) { r.hidden = true; });
          row.hidden = !willShow;
          if (willShow) {
            const nameEl = row.querySelector('[data-prod-name-input]');
            if (nameEl) nameEl.focus();
          }
        });
      });

      document.querySelectorAll('[data-cancel-product-edit]').forEach(function (btn) {
        btn.addEventListener('click', function () {
          const id = btn.getAttribute('data-cancel-product-edit');
          const row = document.getElementById('productEditRow-' + id);
          if (row) row.hidden = true;
        });
      });

      document.querySelectorAll('[data-product-edit-form]').forEach(function (form) {
        form.addEventListener('submit', async function (e) {
          if (form.dataset.confirmed === 'true') return;
          e.preventDefault();
          if (!form.reportValidity()) return;
          const fd = new FormData(form);
          const pName = String(fd.get('name') || '').trim();
          const pTag = String(fd.get('tag') || '').trim();
          const pBadge = String(fd.get('badge') || '').trim();
          const sizeLines = ['S', 'M', 'L', 'XL'].map(function (sz) {
            const pr = Number(fd.get('size_price[' + sz + ']') || 0);
            const st = Number(fd.get('size_stock[' + sz + ']') || 0);
            return sz + ': ₱' + pr.toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) + ' (' + st + ' in stock)';
          });
          const summary = [
            'Product: ' + pName,
            'Eco-Fabric Tag: ' + pTag,
            pBadge ? 'Badge: ' + pBadge : null,
            'Sizes & Stock:',
            '  ' + sizeLines.join('\n  '),
          ].filter(Boolean).join('\n');

          const ok = await window.ltConfirm({
            title: 'Save Product Changes?',
            message: 'Are you sure you want to update this product on the live storefront?\n\n' + summary,
            confirmText: 'Yes, Save Changes',
          });
          if (!ok) return;
          form.dataset.confirmed = 'true';
          form.submit();
        });
      });

      // Summary confirmation popup when publishing a new product
      const addProdForm = document.getElementById('addProductForm');
      if (addProdForm) {
        addProdForm.addEventListener('submit', async function (e) {
          if (addProdForm.dataset.confirmed === 'true') return;
          e.preventDefault();
          if (!addProdForm.reportValidity()) return;
          const fd = new FormData(addProdForm);
          const pName = String(fd.get('name') || '').trim();
          const pTag = String(fd.get('tag') || '').trim();
          const pBadge = String(fd.get('badge') || '').trim();
          const sizeLines = ['S', 'M', 'L', 'XL'].map(function (sz) {
            const pr = Number(fd.get('size_price[' + sz + ']') || 0);
            const st = Number(fd.get('size_stock[' + sz + ']') || 0);
            return sz + ': ₱' + pr.toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) + ' (' + st + ' in stock)';
          });
          const summary = [
            'Product: ' + pName,
            'Eco-Fabric Tag: ' + pTag,
            pBadge ? 'Badge: ' + pBadge : null,
            'Sizes & Stock:',
            '  ' + sizeLines.join('\n  '),
          ].filter(Boolean).join('\n');

          const ok = await window.ltConfirm({
            title: 'Publish New Product?',
            message: 'Are you sure you want to publish this item to the live storefront?\n\n' + summary,
            confirmText: 'Yes, Publish Product',
          });
          if (!ok) return;
          addProdForm.dataset.confirmed = 'true';
          addProdForm.submit();
        });
      }

      document.querySelectorAll('[data-copy-code]').forEach(function (btn) {
        btn.addEventListener('click', async function () {
          const code = btn.getAttribute('data-copy-code') || '';
          if (!code) return;
          try {
            await navigator.clipboard.writeText(code);
            const orig = btn.innerHTML;
            btn.innerHTML = '<code>Copied!</code>';
            setTimeout(function () { btn.innerHTML = orig; }, 1200);
          } catch (e) {
            /* clipboard unavailable */
          }
        });
      });

      // Managerial account dropdown menu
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

      // Auto-dismissing flash toast popups (10s timer + manual × button)
      function initAdminToast(toast) {
        const duration = parseInt(toast.getAttribute('data-auto-dismiss') || '10000', 10);
        let dismissTimer = null;
        let remaining = duration;
        let startedAt = Date.now();

        function dismissToast() {
          if (toast.classList.contains('is-leaving')) return;
          if (dismissTimer) clearTimeout(dismissTimer);
          toast.classList.add('is-leaving');
          setTimeout(function () {
            const stack = toast.parentElement;
            toast.remove();
            if (stack && stack.children.length === 0) {
              stack.remove();
            }
          }, 260);
        }

        function startTimer() {
          startedAt = Date.now();
          toast.classList.remove('is-paused');
          dismissTimer = setTimeout(dismissToast, remaining);
        }

        function pauseTimer() {
          if (!dismissTimer) return;
          clearTimeout(dismissTimer);
          dismissTimer = null;
          remaining = Math.max(0, remaining - (Date.now() - startedAt));
          toast.classList.add('is-paused');
        }

        const closeBtn = toast.querySelector('.admin-toast-close');
        if (closeBtn) {
          closeBtn.addEventListener('click', dismissToast);
        }

        toast.addEventListener('mouseenter', pauseTimer);
        toast.addEventListener('mouseleave', startTimer);

        startTimer();
      }

      document.querySelectorAll('.admin-toast').forEach(initAdminToast);

      function showAdminToast(message, type) {
        if (!message) return;
        let stack = document.getElementById('adminToastStack');
        if (!stack) {
          stack = document.createElement('div');
          stack.className = 'admin-toast-stack';
          stack.id = 'adminToastStack';
          stack.setAttribute('aria-live', 'polite');
          const adminHeader = document.querySelector('.admin-header');
          if (adminHeader && adminHeader.parentElement) {
            adminHeader.parentElement.insertBefore(stack, adminHeader.nextSibling);
          } else {
            document.body.appendChild(stack);
          }
        }

        const isError = type === 'error';
        const toast = document.createElement('div');
        toast.className = 'admin-toast ' + (isError ? 'admin-toast-error' : 'admin-toast-success');
        toast.setAttribute('role', isError ? 'alert' : 'status');
        toast.setAttribute('data-auto-dismiss', '7000');

        const iconWrap = document.createElement('span');
        iconWrap.className = 'admin-toast-icon';
        iconWrap.setAttribute('aria-hidden', 'true');
        iconWrap.innerHTML = isError
          ? '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>'
          : '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/></svg>';

        const textSpan = document.createElement('span');
        textSpan.className = 'admin-toast-text';
        textSpan.textContent = message;

        const closeBtn = document.createElement('button');
        closeBtn.type = 'button';
        closeBtn.className = 'admin-toast-close';
        closeBtn.setAttribute('aria-label', 'Dismiss notification');
        closeBtn.innerHTML = '&times;';

        const progressSpan = document.createElement('span');
        progressSpan.className = 'admin-toast-progress';
        progressSpan.setAttribute('aria-hidden', 'true');

        toast.appendChild(iconWrap);
        toast.appendChild(textSpan);
        toast.appendChild(closeBtn);
        toast.appendChild(progressSpan);
        stack.appendChild(toast);
        initAdminToast(toast);
      }

      // ================= CUSTOMER ORDERS: AJAX, AUTO-REFRESH, PAGINATION & DELETE =================
      const ordersPanel = document.getElementById('ordersPanel');
      if (ordersPanel) {
        const ordersTableWrap = document.getElementById('ordersTableWrap');
        const ordersTableBody = document.getElementById('ordersTableBody');
        const ordersEmptyNote = document.getElementById('ordersEmptyNote');
        const ordersCountBadge = document.getElementById('ordersCountBadge');
        const ordersPagination = document.getElementById('ordersPagination');
        const ordersPageInfo = document.getElementById('ordersPageInfo');
        const ordersPerPageSelect = document.getElementById('ordersPerPage');
        const ordersPaginationControls = document.getElementById('ordersPaginationControls');
        const ordersViewTabs = document.getElementById('ordersViewTabs');
        const ordersActiveTabCount = document.getElementById('ordersActiveTabCount');
        const ordersArchivedTabCount = document.getElementById('ordersArchivedTabCount');

        const kpiTotalOrders = document.getElementById('kpiTotalOrders');
        const kpiOrderBreakdown = document.getElementById('kpiOrderBreakdown');
        const kpiTotalRevenue = document.getElementById('kpiTotalRevenue');

        const csrfToken = ordersPanel.dataset.csrf || '';
        const POLL_INTERVAL_MS = 10000;

        let currentView = ordersPanel.dataset.view === 'archived' ? 'archived' : 'active';
        let currentPage = Math.max(1, parseInt(ordersPanel.dataset.page || '1', 10));
        let currentPerPage = parseInt(ordersPanel.dataset.perPage || '10', 10);
        let knownLatestOrderId = parseInt(ordersPanel.dataset.latestOrderId || '0', 10);
        let isFetchingOrders = false;
        let isMutatingOrder = false;

        const STATUS_META = {
          pending_verification: { label: 'Pending Payment', cls: 'status-pending' },
          confirmed:            { label: 'Payment Verified', cls: 'status-approved' },
          shipped:              { label: 'Shipped', cls: 'status-shipped' },
          delivered:            { label: 'Delivered', cls: 'status-approved' },
          rejected:             { label: 'Rejected', cls: 'status-rejected' },
        };

        function escHtml(str) {
          return String(str == null ? '' : str)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#039;');
        }

        function formatPeso(amount) {
          const n = Number(amount || 0);
          return '₱' + n.toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
        }

        function buildPageNumbers(current, total) {
          if (total <= 7) {
            const arr = [];
            for (let i = 1; i <= Math.max(1, total); i++) arr.push(i);
            return arr;
          }
          const pages = [1];
          const start = Math.max(2, current - 1);
          const end = Math.min(total - 1, current + 1);
          if (start > 2) pages.push('...');
          for (let i = start; i <= end; i++) pages.push(i);
          if (end < total - 1) pages.push('...');
          pages.push(total);
          return pages;
        }

        function renderOrderActions(o) {
          const st = o.order_status;
          const id = Number(o.id);
          const tid = escHtml(o.tracking_id);

          if (currentView === 'archived') {
            return (
              '<button type="button" class="btn-restore" data-order-action="restore_order" data-order-id="' + id + '" data-tracking-id="' + tid + '">Restore</button>' +
              '<button type="button" class="btn-danger-link" data-order-action="delete_order" data-order-id="' + id + '" data-tracking-id="' + tid + '" data-order-status="' + escHtml(st) + '">Delete</button>'
            );
          }

          if (st === 'pending_verification') {
            return (
              '<button type="button" class="btn-approve" data-order-action="update_order_status" data-order-id="' + id + '" data-tracking-id="' + tid + '" data-new-status="confirmed">Accept Payment</button>' +
              '<button type="button" class="btn-reject" data-order-action="update_order_status" data-order-id="' + id + '" data-tracking-id="' + tid + '" data-new-status="rejected" data-reject-mode="reject">Reject</button>'
            );
          }
          if (st === 'confirmed') {
            return (
              '<button type="button" class="btn-approve" data-order-action="update_order_status" data-order-id="' + id + '" data-tracking-id="' + tid + '" data-new-status="shipped">Mark Shipped</button>' +
              '<button type="button" class="btn-reject" data-order-action="update_order_status" data-order-id="' + id + '" data-tracking-id="' + tid + '" data-new-status="rejected" data-reject-mode="cancel">Cancel</button>'
            );
          }
          if (st === 'shipped') {
            return (
              '<button type="button" class="btn-approve" data-order-action="update_order_status" data-order-id="' + id + '" data-tracking-id="' + tid + '" data-new-status="delivered">Mark Delivered</button>'
            );
          }
          if (st === 'rejected' || st === 'delivered') {
            return (
              '<button type="button" class="btn-archive" data-order-action="archive_order" data-order-id="' + id + '" data-tracking-id="' + tid + '" data-order-status="' + escHtml(st) + '">Archive</button>'
            );
          }
          return '<span class="table-sub">No actions</span>';
        }

        function renderOrderRow(o) {
          const sInfo = STATUS_META[o.order_status] || { label: o.order_status || 'Pending', cls: 'status-pending' };
          const itemsHtml = Array.isArray(o.items) && o.items.length > 0
            ? '<ul class="order-items-list">' + o.items.map(function (it) {
                return '<li>' + escHtml(it.name || 'Item') + ' (' + escHtml(it.size || '-') + ' × ' + Number(it.qty || 1) + ')</li>';
              }).join('') + '</ul>'
            : '<span class="table-sub">—</span>';

          const emailHtml = o.customer_email
            ? '<div class="table-sub">' + escHtml(o.customer_email) + '</div>'
            : '';

          const refHtml = o.gcash_reference
            ? '<div class="table-sub">Ref: <strong>' + escHtml(o.gcash_reference) + '</strong></div>'
            : '';

          let voucherHtml = '';
          if (o.voucher_code && Number(o.discount_amount) > 0) {
            voucherHtml += '<div class="table-sub voucher-order-tag">Item <code>' + escHtml(o.voucher_code) + '</code> (−' + escHtml(formatPeso(o.discount_amount)) + ')</div>';
          }
          if (o.shipping_voucher_code && Number(o.shipping_discount_amount) > 0) {
            voucherHtml += '<div class="table-sub voucher-order-tag">Ship <code>' + escHtml(o.shipping_voucher_code) + '</code> (−' + escHtml(formatPeso(o.shipping_discount_amount)) + ')</div>';
          }

          const noteHtml = o.status_note
            ? '<div class="table-sub" style="margin-top:0.25rem;">' + escHtml(o.status_note) + '</div>'
            : '';

          function formatOrderDateTime(raw) {
            if (!raw) return '—';
            const d = new Date(String(raw).replace(' ', 'T'));
            if (Number.isNaN(d.getTime())) return String(raw);
            const months = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
            const h24 = d.getHours();
            const ampm = h24 >= 12 ? 'PM' : 'AM';
            const h12 = h24 % 12 || 12;
            const mins = String(d.getMinutes()).padStart(2, '0');
            return months[d.getMonth()] + ' ' + d.getDate() + ', ' + d.getFullYear() + ' · ' + h12 + ':' + mins + ' ' + ampm;
          }

          const archivedHtml = o.archived_at
            ? '<div class="table-sub" style="margin-top:0.25rem;">Archived ' + escHtml(formatOrderDateTime(o.archived_at)) + '</div>'
            : '';

          return (
            '<tr data-order-row="' + Number(o.id) + '">' +
              '<td data-label="Tracking ID">' +
                '<code>#' + escHtml(o.tracking_id) + '</code>' +
                '<div class="table-sub">' + escHtml(formatOrderDateTime(o.created_at)) + '</div>' +
              '</td>' +
              '<td data-label="Customer" class="admin-customer-cell cell-full">' +
                '<strong>' + escHtml(o.customer_name) + '</strong>' +
                emailHtml +
                '<div class="table-sub">' + escHtml(o.mobile_number) + '</div>' +
                '<div class="table-sub">' + escHtml(o.delivery_address) + '</div>' +
              '</td>' +
              '<td data-label="Items" class="cell-full">' + itemsHtml + '</td>' +
              '<td data-label="Payment">' +
                '<span class="mini-pill">' + escHtml(o.payment_method) + '</span>' +
                refHtml +
              '</td>' +
              '<td data-label="Total">' +
                '<strong>' + escHtml(formatPeso(o.total_amount)) + '</strong>' +
                voucherHtml +
              '</td>' +
              '<td data-label="Status">' +
                '<span class="status-pill ' + escHtml(sInfo.cls) + '">' + escHtml(sInfo.label) + '</span>' +
                noteHtml +
                archivedHtml +
              '</td>' +
              '<td data-label="Action" class="cell-full">' +
                '<div class="action-inline order-actions">' + renderOrderActions(o) + '</div>' +
              '</td>' +
            '</tr>'
          );
        }

        function renderPagination(pg) {
          if (!ordersPagination || !ordersPageInfo || !ordersPaginationControls) return;
          const total = Number(pg.total_orders || 0);
          if (total === 0) {
            ordersPagination.hidden = true;
            return;
          }
          ordersPagination.hidden = false;
          ordersPageInfo.innerHTML =
            'Showing <strong>' + Number(pg.range_start) + '&ndash;' + Number(pg.range_end) + '</strong> of <strong>' +
            total.toLocaleString('en-PH') + '</strong> order' + (total === 1 ? '' : 's');

          const page = Number(pg.page || 1);
          const totalPages = Math.max(1, Number(pg.total_pages || 1));

          const prevHtml = page > 1
            ? '<button type="button" class="audit-page-btn" data-orders-page="' + (page - 1) + '" aria-label="Previous page">&larr; Prev</button>'
            : '<span class="audit-page-btn is-disabled" aria-disabled="true">&larr; Prev</span>';

          const numsHtml = buildPageNumbers(page, totalPages).map(function (pNum) {
            if (pNum === '...') {
              return '<span class="audit-page-ellipsis" aria-hidden="true">&hellip;</span>';
            }
            if (Number(pNum) === page) {
              return '<span class="audit-page-num is-active" aria-current="page">' + Number(pNum) + '</span>';
            }
            return '<button type="button" class="audit-page-num" data-orders-page="' + Number(pNum) + '">' + Number(pNum) + '</button>';
          }).join('');

          const nextHtml = page < totalPages
            ? '<button type="button" class="audit-page-btn" data-orders-page="' + (page + 1) + '" aria-label="Next page">Next &rarr;</button>'
            : '<span class="audit-page-btn is-disabled" aria-disabled="true">Next &rarr;</span>';

          ordersPaginationControls.innerHTML =
            prevHtml +
            '<div class="audit-page-numbers">' + numsHtml + '</div>' +
            nextHtml;
        }

        function syncViewTabsUI(counts) {
          if (ordersViewTabs) {
            ordersViewTabs.querySelectorAll('[data-orders-view]').forEach(function (tabBtn) {
              const isSelected = tabBtn.getAttribute('data-orders-view') === currentView;
              tabBtn.classList.toggle('is-active', isSelected);
              tabBtn.setAttribute('aria-selected', isSelected ? 'true' : 'false');
            });
          }
          if (counts) {
            if (ordersActiveTabCount && counts.active != null) {
              ordersActiveTabCount.textContent = String(Number(counts.active));
            }
            if (ordersArchivedTabCount && counts.archived != null) {
              ordersArchivedTabCount.textContent = String(Number(counts.archived));
            }
          }
        }

        function applyOrdersPayload(data, opts) {
          const options = opts || {};
          const orders = Array.isArray(data.orders) ? data.orders : [];
          const pg = data.pagination || {};
          const stats = data.stats || {};
          const counts = data.counts || null;

          if (data.view === 'archived' || data.view === 'active') {
            currentView = data.view;
          }
          currentPage = Math.max(1, Number(pg.page || currentPage));
          currentPerPage = Number(pg.per_page || currentPerPage);
          ordersPanel.dataset.view = currentView;
          ordersPanel.dataset.page = String(currentPage);
          ordersPanel.dataset.perPage = String(currentPerPage);
          if (ordersPerPageSelect && Number(ordersPerPageSelect.value) !== currentPerPage) {
            ordersPerPageSelect.value = String(currentPerPage);
          }

          syncViewTabsUI(counts);

          if (ordersTableBody) {
            ordersTableBody.innerHTML = orders.map(renderOrderRow).join('');
          }
          const isEmpty = orders.length === 0;
          if (ordersEmptyNote) {
            ordersEmptyNote.textContent = currentView === 'archived'
              ? 'No archived orders yet.'
              : 'No active customer orders right now.';
            ordersEmptyNote.hidden = !isEmpty;
          }
          if (ordersTableWrap) ordersTableWrap.hidden = isEmpty;

          const viewCount = Number(pg.total_orders != null ? pg.total_orders : orders.length);
          const totalOrders = Number(stats.total_orders != null ? stats.total_orders : viewCount);
          if (ordersCountBadge) ordersCountBadge.textContent = String(viewCount);
          if (kpiTotalOrders) kpiTotalOrders.textContent = String(totalOrders);
          if (kpiOrderBreakdown && stats.cod_count != null && stats.online_count != null) {
            kpiOrderBreakdown.textContent = Number(stats.cod_count) + ' COD · ' + Number(stats.online_count) + ' Online / QR';
          }
          if (kpiTotalRevenue && stats.total_revenue_formatted) {
            kpiTotalRevenue.textContent = stats.total_revenue_formatted;
          }

          renderPagination(pg);

          const latestId = Number(stats.latest_order_id || 0);
          if (options.isPoll && knownLatestOrderId > 0 && latestId > knownLatestOrderId) {
            showAdminToast('New customer order received! Order list updated.', 'success');
          }
          if (latestId > knownLatestOrderId || (totalOrders === 0 && latestId === 0)) {
            knownLatestOrderId = latestId;
          }
        }

        function handleAuthExpired(data) {
          showAdminToast((data && data.message) || 'Your session expired. Redirecting to login…', 'error');
          setTimeout(function () {
            window.location.href = 'admin-auth.php?mode=login&expired=1';
          }, 1200);
        }

        async function fetchOrders(opts) {
          const options = opts || {};
          if (isFetchingOrders || isMutatingOrder) return;
          isFetchingOrders = true;

          const targetView = options.view || currentView;
          const targetPage = options.page != null ? options.page : currentPage;
          const targetPerPage = options.perPage != null ? options.perPage : currentPerPage;

          if (!options.silent) {
            ordersPanel.classList.add('is-loading');
          }

          try {
            const url = 'admin-orders-api.php?view=' + encodeURIComponent(targetView) +
              '&page=' + encodeURIComponent(targetPage) +
              '&per_page=' + encodeURIComponent(targetPerPage) +
              (options.isPoll ? '&poll=1' : '');
            const res = await fetch(url, {
              method: 'GET',
              headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
              credentials: 'same-origin',
            });
            const data = await res.json().catch(function () { return {}; });
            if (res.status === 401 || data.auth_expired) {
              handleAuthExpired(data);
              return;
            }
            if (!res.ok || !data.success) {
              if (!options.silent) {
                showAdminToast(data.message || 'Could not refresh customer orders.', 'error');
              }
              return;
            }
            applyOrdersPayload(data, { isPoll: Boolean(options.isPoll) });
          } catch (err) {
            if (!options.silent) {
              showAdminToast('Network error while loading orders. Please try again.', 'error');
            }
          } finally {
            isFetchingOrders = false;
            ordersPanel.classList.remove('is-loading');
          }
        }

        async function mutateOrder(payload, rowEl) {
          if (isMutatingOrder) return;
          isMutatingOrder = true;
          const rowButtons = rowEl ? Array.from(rowEl.querySelectorAll('button')) : [];
          rowButtons.forEach(function (b) { b.disabled = true; });
          if (rowEl) rowEl.classList.add('is-updating');

          try {
            const body = new URLSearchParams();
            body.set('csrf_token', csrfToken);
            body.set('view', currentView);
            body.set('page', String(currentPage));
            body.set('per_page', String(currentPerPage));
            Object.keys(payload).forEach(function (k) {
              if (payload[k] !== undefined && payload[k] !== null) {
                body.set(k, String(payload[k]));
              }
            });

            const res = await fetch('admin-orders-api.php', {
              method: 'POST',
              headers: {
                'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8',
                'Accept': 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
              },
              credentials: 'same-origin',
              body: body.toString(),
            });

            const data = await res.json().catch(function () { return {}; });
            if (res.status === 401 || data.auth_expired) {
              handleAuthExpired(data);
              return;
            }
            if (!res.ok || !data.success) {
              showAdminToast(data.message || 'Could not update order. Please try again.', 'error');
              rowButtons.forEach(function (b) { b.disabled = false; });
              if (rowEl) rowEl.classList.remove('is-updating');
              return;
            }

            applyOrdersPayload(data, { isPoll: false });
            if (data.message) {
              showAdminToast(data.message, 'success');
            }
          } catch (err) {
            showAdminToast('Network error while updating order. Please try again.', 'error');
            rowButtons.forEach(function (b) { b.disabled = false; });
            if (rowEl) rowEl.classList.remove('is-updating');
          } finally {
            isMutatingOrder = false;
          }
        }

        // Delegated click handler for all Order Action buttons
        if (ordersTableBody) {
          ordersTableBody.addEventListener('click', async function (e) {
            const btn = e.target.closest('button[data-order-action]');
            if (!btn || btn.disabled) return;

            const action = btn.getAttribute('data-order-action');
            const orderId = btn.getAttribute('data-order-id');
            const trackingId = btn.getAttribute('data-tracking-id') || '';
            const rowEl = btn.closest('tr');

            if (action === 'update_order_status') {
              const newStatus = btn.getAttribute('data-new-status') || '';
              const rejectMode = btn.getAttribute('data-reject-mode') || '';

              let confirmOpts = null;
              if (newStatus === 'confirmed') {
                confirmOpts = {
                  title: 'Accept Payment?',
                  message: 'Accept payment for order #' + trackingId + '? This will mark it as Payment Verified and ready for shipping.',
                  confirmText: 'Accept Payment',
                };
              } else if (newStatus === 'shipped') {
                confirmOpts = {
                  title: 'Mark as Shipped?',
                  message: 'Mark order #' + trackingId + ' as Shipped? Customers will see it on Track Order.',
                  confirmText: 'Mark Shipped',
                };
              } else if (newStatus === 'delivered') {
                confirmOpts = {
                  title: 'Mark as Delivered?',
                  message: 'Mark order #' + trackingId + ' as Delivered?',
                  confirmText: 'Mark Delivered',
                };
              } else if (newStatus === 'rejected' && rejectMode === 'cancel') {
                confirmOpts = {
                  title: 'Cancel Order?',
                  message: 'Cancel order #' + trackingId + '? Item stock will be restored to inventory.',
                  confirmText: 'Cancel Order',
                  variant: 'danger',
                  prompt: true,
                  promptLabel: 'Reason (shown to customer on Track Order)',
                  promptDefault: 'Order cancelled by store.',
                };
              } else if (newStatus === 'rejected') {
                confirmOpts = {
                  title: 'Reject Payment?',
                  message: 'Reject payment for order #' + trackingId + '? Item stock will be restored to inventory.',
                  confirmText: 'Reject Order',
                  variant: 'danger',
                  prompt: true,
                  promptLabel: 'Reason (shown to customer on Track Order)',
                  promptDefault: 'Payment reference number did not match our records.',
                };
              }

              if (!confirmOpts) return;
              const result = await window.ltConfirm(confirmOpts);
              if (confirmOpts.prompt) {
                if (result === null) return;
                await mutateOrder({
                  action: 'update_order_status',
                  order_id: orderId,
                  new_status: newStatus,
                  status_note: result,
                }, rowEl);
              } else {
                if (!result) return;
                await mutateOrder({
                  action: 'update_order_status',
                  order_id: orderId,
                  new_status: newStatus,
                  status_note: '',
                }, rowEl);
              }
            } else if (action === 'archive_order') {
              const ordStatus = btn.getAttribute('data-order-status') || '';
              const statusDesc = ordStatus === 'delivered' ? 'delivered' : 'cancelled / rejected';
              const ok = await window.ltConfirm({
                title: 'Archive Order?',
                message: 'Move ' + statusDesc + ' order #' + trackingId + ' to Archived Orders?\n\nThis clears it from your active queue while keeping your Total Revenue history and customer Track Order intact.',
                confirmText: 'Yes, Archive',
              });
              if (!ok) return;
              await mutateOrder({
                action: 'archive_order',
                order_id: orderId,
              }, rowEl);
            } else if (action === 'restore_order') {
              const ok = await window.ltConfirm({
                title: 'Restore Order?',
                message: 'Move order #' + trackingId + ' back to the Active Orders queue?',
                confirmText: 'Yes, Restore',
              });
              if (!ok) return;
              await mutateOrder({
                action: 'restore_order',
                order_id: orderId,
              }, rowEl);
            } else if (action === 'delete_order') {
              const ordStatus = btn.getAttribute('data-order-status') || '';
              const isDelivered = ordStatus === 'delivered';
              const ok = await window.ltConfirm({
                title: 'Permanently Delete Order?',
                message: 'Permanently delete archived order #' + trackingId + '?' +
                  (isDelivered
                    ? '\n\nWarning: Because this order was Delivered, deleting it permanently will also remove its amount from Total Revenue and disable customer Track Order for this ID. This cannot be undone.'
                    : '\n\nThis permanently removes the record from the database and cannot be undone.'),
                confirmText: 'Yes, Delete Permanently',
                variant: 'danger',
              });
              if (!ok) return;
              await mutateOrder({
                action: 'delete_order',
                order_id: orderId,
              }, rowEl);
            }
          });
        }

        // Active / Archived view tabs
        if (ordersViewTabs) {
          ordersViewTabs.addEventListener('click', function (e) {
            const tabBtn = e.target.closest('button[data-orders-view]');
            if (!tabBtn) return;
            const nextView = tabBtn.getAttribute('data-orders-view') === 'archived' ? 'archived' : 'active';
            if (nextView !== currentView) {
              fetchOrders({ view: nextView, page: 1, perPage: currentPerPage });
            }
          });
        }

        // AJAX Pagination clicks
        if (ordersPaginationControls) {
          ordersPaginationControls.addEventListener('click', function (e) {
            const pageBtn = e.target.closest('button[data-orders-page]');
            if (!pageBtn) return;
            const nextPage = parseInt(pageBtn.getAttribute('data-orders-page') || '1', 10);
            if (!isNaN(nextPage) && nextPage >= 1 && nextPage !== currentPage) {
              fetchOrders({ page: nextPage, perPage: currentPerPage });
            }
          });
        }

        // Rows per page selector
        if (ordersPerPageSelect) {
          ordersPerPageSelect.addEventListener('change', function () {
            const nextPer = parseInt(ordersPerPageSelect.value || '10', 10);
            fetchOrders({ page: 1, perPage: nextPer });
          });
        }

        // Background auto-refresh (pauses when tab is hidden or confirm modal is open)
        function isConfirmModalOpen() {
          const modal = document.getElementById('ltConfirmModal');
          return Boolean(modal && !modal.hidden);
        }

        setInterval(function () {
          if (document.visibilityState !== 'visible') return;
          if (isConfirmModalOpen()) return;
          fetchOrders({ silent: true, isPoll: true });
        }, POLL_INTERVAL_MS);

        document.addEventListener('visibilitychange', function () {
          if (document.visibilityState === 'visible' && !isConfirmModalOpen()) {
            fetchOrders({ silent: true, isPoll: true });
          }
        });
      }
    })();
  </script>
  <script src="../assets/js/assistant.js" data-api-url="../api/assistant.php" defer></script>
  <script src="https://cdn.jsdelivr.net/npm/sienna-accessibility/dist/sienna-accessibility.umd.js" defer></script>
  <script src="../assets/js/sienna-enhancements.js" defer></script>
</body>
</html>
