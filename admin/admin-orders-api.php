<?php
/**
 * Leafs & Thread — Manager Customer Orders AJAX API
 * Protected by PHP session authentication + CSRF validation on state changes.
 *
 * GET  ?page=1&per_page=10
 *   Returns paginated customer orders, pagination metadata, and live KPI stats.
 *
 * POST action=update_order_status | archive_order | restore_order | delete_order
 *   Updates order status (with state-machine validation, stock/voucher restore & Brevo email),
 *   archives/restores orders, or permanently deletes an archived rejected order (Main Manager only),
 *   then returns the refreshed page of orders and updated KPI stats.
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/config/db.php';
require_once dirname(__DIR__) . '/config/mailer.php';

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

$isBackgroundPoll = ($_SERVER['REQUEST_METHOD'] === 'GET' && (string)($_GET['poll'] ?? '') === '1');
$sessionExpired = start_secure_session(7200, !$isBackgroundPoll);

function orders_api_respond(int $status, array $payload): void
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

if (empty($_SESSION['admin_id'])) {
    orders_api_respond(401, [
        'success' => false,
        'auth_expired' => true,
        'message' => $sessionExpired
            ? 'Your session expired due to inactivity. Please log in again.'
            : 'Authentication required. Please log in again.',
    ]);
}

$adminId = (int)$_SESSION['admin_id'];
$csrfToken = (string)($_SESSION['csrf_token'] ?? '');

try {
    $pdo = get_db(false);
    ensure_portal_tables($pdo);
    expire_stale_pending_orders($pdo);

    // Verify current manager is still approved and session version matches
    $meStmt = $pdo->prepare('SELECT id, full_name, email, role, status, session_version FROM admins WHERE id = :id LIMIT 1');
    $meStmt->execute([':id' => $adminId]);
    $currentAdmin = $meStmt->fetch();

    $sessVer = (int)($_SESSION['admin_session_version'] ?? 0);
    $dbVer   = (int)($currentAdmin['session_version'] ?? 1);
    if (!$currentAdmin || ($currentAdmin['status'] ?? '') !== 'approved' || ($sessVer > 0 && $sessVer !== $dbVer)) {
        $_SESSION = [];
        session_destroy();
        orders_api_respond(401, [
            'success' => false,
            'auth_expired' => true,
            'message' => 'Your manager access is no longer active. Please log in again.',
        ]);
    }

    $adminName     = (string)$currentAdmin['full_name'];
    $adminEmail    = (string)$currentAdmin['email'];
    $adminRole     = (string)$currentAdmin['role'];
    $isMainManager = ($adminRole === 'Main Manager');

    $recordAudit = static function (
        string $category,
        string $auditAction,
        string $targetType = '',
        string $targetId = '',
        string $details = ''
    ) use ($pdo, $adminId, $adminName, $adminEmail, $adminRole): void {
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

    $allowedPerPage = [10, 20, 50];
    $rawPerPage = (int)($_REQUEST['per_page'] ?? 10);
    $perPage = in_array($rawPerPage, $allowedPerPage, true) ? $rawPerPage : 10;
    $page = max(1, (int)($_REQUEST['page'] ?? 1));
    $rawView = strtolower(trim((string)($_REQUEST['view'] ?? 'active')));
    $view = $rawView === 'archived' ? 'archived' : 'active';

    $actionMessage = '';

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $token  = (string)($_POST['csrf_token'] ?? '');
        $action = trim((string)($_POST['action'] ?? ''));

        if ($csrfToken === '' || !hash_equals($csrfToken, $token)) {
            orders_api_respond(403, [
                'success' => false,
                'message' => 'Security token mismatch. Please refresh the page and try again.',
            ]);
        }

        if ($action === 'update_order_status') {
            $orderId   = (int)($_POST['order_id'] ?? 0);
            $newStatus = trim((string)($_POST['new_status'] ?? ''));
            $note      = mb_substr(trim((string)($_POST['status_note'] ?? '')), 0, 255);
            $allowed   = ['confirmed', 'shipped', 'delivered', 'rejected'];

            if ($orderId <= 0 || !in_array($newStatus, $allowed, true)) {
                orders_api_respond(422, [
                    'success' => false,
                    'message' => 'Invalid order status update request.',
                ]);
            }

            // Before rejecting a pending_payment PayMongo order, verify live status on PayMongo
            // and expire its Checkout Session if unpaid (outside the DB transaction).
            if ($newStatus === 'rejected') {
                $preStmt = $pdo->prepare(
                    'SELECT tracking_id, payment_method, order_status, paymongo_session_id
                     FROM orders
                     WHERE id = :id
                     LIMIT 1'
                );
                $preStmt->execute([':id' => $orderId]);
                $preOrd = $preStmt->fetch();
                if (
                    $preOrd
                    && (string)($preOrd['payment_method'] ?? '') === 'PayMongo'
                    && (string)($preOrd['order_status'] ?? '') === 'pending_payment'
                ) {
                    $pmSid = trim((string)($preOrd['paymongo_session_id'] ?? ''));
                    if ($pmSid !== '') {
                        require_once dirname(__DIR__) . '/config/paymongo.php';
                        if (lt_paymongo_is_enabled()) {
                            $inspect = lt_paymongo_inspect_checkout_session($pmSid);
                            if ($inspect['ok'] && $inspect['is_paid']) {
                                lt_paymongo_mark_order_paid(
                                    $pdo,
                                    (string)$preOrd['tracking_id'],
                                    $inspect['payment_id'],
                                    $inspect['channel_label'],
                                    $pmSid,
                                    $inspect['paid_centavos'],
                                    $inspect['currency']
                                );
                                orders_api_respond(409, [
                                    'success' => false,
                                    'message' => 'Order #' . $preOrd['tracking_id'] . ' was already paid on PayMongo and has been automatically confirmed instead of rejected.',
                                ]);
                            }
                            if ($inspect['ok']) {
                                lt_paymongo_expire_checkout_session($pmSid);
                            }
                        }
                    }
                }
            }

            $pdo->beginTransaction();
            $selOrd = $pdo->prepare(
                'SELECT id, tracking_id, customer_name, customer_email, total_amount, payment_method,
                        order_status, items_json, voucher_code, shipping_voucher_code
                 FROM orders
                 WHERE id = :id
                 FOR UPDATE'
            );
            $selOrd->execute([':id' => $orderId]);
            $ordRow = $selOrd->fetch();

            if (!$ordRow) {
                $pdo->rollBack();
                orders_api_respond(404, [
                    'success' => false,
                    'message' => 'Order not found.',
                ]);
            }

            $prevStatus = (string)($ordRow['order_status'] ?? 'pending_verification');
            if ($prevStatus === '') {
                $prevStatus = (($ordRow['payment_method'] ?? '') === 'COD') ? 'confirmed' : 'pending_verification';
            }

            if ($prevStatus === 'rejected' || $prevStatus === 'delivered') {
                $pdo->rollBack();
                orders_api_respond(409, [
                    'success' => false,
                    'message' => 'Order #' . $ordRow['tracking_id'] . ' is already ' . $prevStatus . ' and cannot be modified.',
                ]);
            }

            $validTransitions = [
                'pending_verification' => ['confirmed', 'rejected'],
                'pending_payment'      => ['confirmed', 'rejected'],
                'confirmed'            => ['shipped', 'rejected'],
                'shipped'              => ['delivered', 'rejected'],
            ];
            if (!isset($validTransitions[$prevStatus]) || !in_array($newStatus, $validTransitions[$prevStatus], true)) {
                $pdo->rollBack();
                orders_api_respond(409, [
                    'success' => false,
                    'message' => sprintf(
                        'Cannot change order #%s directly from "%s" to "%s".',
                        $ordRow['tracking_id'],
                        $prevStatus,
                        $newStatus
                    ),
                ]);
            }

            // Restore per-size stock and voucher slots automatically when rejecting/cancelling
            if ($newStatus === 'rejected') {
                if ($note === '') {
                    $note = 'Payment reference number could not be verified.';
                }
                $decoded  = json_decode((string)$ordRow['items_json'], true);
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
                ksort($restoreBySku);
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
            $actionMessage = $labels[$newStatus] ?? 'Order updated.';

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
                        $actionMessage .= ' Email update sent to customer.';
                    }
                } catch (Throwable $mailEx) {
                    lt_log_exception($mailEx, 'Order status email failed');
                }
            }
        } elseif ($action === 'archive_order') {
            $orderId = (int)($_POST['order_id'] ?? 0);
            if ($orderId <= 0) {
                orders_api_respond(422, [
                    'success' => false,
                    'message' => 'Invalid order selected for archiving.',
                ]);
            }

            $pdo->beginTransaction();
            $selOrd = $pdo->prepare(
                'SELECT id, tracking_id, customer_name, total_amount, payment_method, order_status, archived_at
                 FROM orders
                 WHERE id = :id
                 FOR UPDATE'
            );
            $selOrd->execute([':id' => $orderId]);
            $ordRow = $selOrd->fetch();

            if (!$ordRow) {
                $pdo->rollBack();
                orders_api_respond(404, [
                    'success' => false,
                    'message' => 'Order not found.',
                ]);
            }

            $ordStatus = (string)($ordRow['order_status'] ?? '');
            if ($ordStatus === '') {
                $ordStatus = (($ordRow['payment_method'] ?? '') === 'COD') ? 'confirmed' : 'pending_verification';
            }

            if (!in_array($ordStatus, ['rejected', 'delivered'], true)) {
                $pdo->rollBack();
                orders_api_respond(409, [
                    'success' => false,
                    'message' => 'Only cancelled, rejected, or delivered orders can be archived.',
                ]);
            }

            if (empty($ordRow['archived_at'])) {
                $archStmt = $pdo->prepare('UPDATE orders SET archived_at = NOW() WHERE id = :id');
                $archStmt->execute([':id' => $orderId]);
            }
            $pdo->commit();

            $trackingId = (string)$ordRow['tracking_id'];
            $actionMessage = 'Order #' . $trackingId . ' moved to Archived Orders. Revenue & customer tracking remain intact.';

            $recordAudit(
                'orders',
                'Archived Order',
                'order',
                $trackingId,
                sprintf(
                    'Archived %s order #%s for %s (₱%s).',
                    $ordStatus,
                    $trackingId,
                    (string)($ordRow['customer_name'] ?? 'Customer'),
                    number_format((float)($ordRow['total_amount'] ?? 0), 2)
                )
            );
        } elseif ($action === 'restore_order') {
            $orderId = (int)($_POST['order_id'] ?? 0);
            if ($orderId <= 0) {
                orders_api_respond(422, [
                    'success' => false,
                    'message' => 'Invalid order selected to restore.',
                ]);
            }

            $pdo->beginTransaction();
            $selOrd = $pdo->prepare(
                'SELECT id, tracking_id, customer_name, total_amount, order_status, archived_at
                 FROM orders
                 WHERE id = :id
                 FOR UPDATE'
            );
            $selOrd->execute([':id' => $orderId]);
            $ordRow = $selOrd->fetch();

            if (!$ordRow) {
                $pdo->rollBack();
                orders_api_respond(404, [
                    'success' => false,
                    'message' => 'Order not found.',
                ]);
            }

            $restStmt = $pdo->prepare('UPDATE orders SET archived_at = NULL WHERE id = :id');
            $restStmt->execute([':id' => $orderId]);
            $pdo->commit();

            $trackingId = (string)$ordRow['tracking_id'];
            $actionMessage = 'Order #' . $trackingId . ' restored to Active Orders.';

            $recordAudit(
                'orders',
                'Restored Order',
                'order',
                $trackingId,
                sprintf(
                    'Restored archived order #%s for %s back to Active Orders.',
                    $trackingId,
                    (string)($ordRow['customer_name'] ?? 'Customer')
                )
            );
        } elseif ($action === 'delete_order') {
            if (!$isMainManager) {
                orders_api_respond(403, [
                    'success' => false,
                    'message' => 'Only the Main Manager can permanently delete archived rejected orders.',
                ]);
            }

            $orderId = (int)($_POST['order_id'] ?? 0);
            if ($orderId <= 0) {
                orders_api_respond(422, [
                    'success' => false,
                    'message' => 'Invalid order selected for deletion.',
                ]);
            }

            $pdo->beginTransaction();
            $selOrd = $pdo->prepare(
                'SELECT id, tracking_id, customer_name, total_amount, payment_method, order_status, archived_at, payment_receipt
                 FROM orders
                 WHERE id = :id
                 FOR UPDATE'
            );
            $selOrd->execute([':id' => $orderId]);
            $ordRow = $selOrd->fetch();

            if (!$ordRow) {
                $pdo->rollBack();
                orders_api_respond(404, [
                    'success' => false,
                    'message' => 'Order not found or already deleted.',
                ]);
            }

            $ordStatus = (string)($ordRow['order_status'] ?? '');
            if ($ordStatus === '') {
                $ordStatus = (($ordRow['payment_method'] ?? '') === 'COD') ? 'confirmed' : 'pending_verification';
            }

            if ($ordStatus !== 'rejected') {
                $pdo->rollBack();
                orders_api_respond(409, [
                    'success' => false,
                    'message' => 'Delivered and active orders cannot be permanently deleted so revenue and tracking records remain intact. Keep delivered orders archived instead.',
                ]);
            }

            if (empty($ordRow['archived_at'])) {
                $pdo->rollBack();
                orders_api_respond(409, [
                    'success' => false,
                    'message' => 'Only archived rejected orders can be permanently deleted. Please archive the order first.',
                ]);
            }

            $receiptToDelete = trim((string)($ordRow['payment_receipt'] ?? ''));

            $delStmt = $pdo->prepare('DELETE FROM orders WHERE id = :id');
            $delStmt->execute([':id' => $orderId]);
            $pdo->commit();

            // Clean up orphaned customer receipt screenshot from private storage
            if ($receiptToDelete !== '' && preg_match('/^rcpt_[A-Za-z0-9_]+\.(jpg|png|webp)$/', $receiptToDelete)) {
                $rcptPath = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'receipts' . DIRECTORY_SEPARATOR . $receiptToDelete;
                if (is_file($rcptPath)) {
                    @unlink($rcptPath);
                }
            }

            $trackingId = (string)$ordRow['tracking_id'];
            $actionMessage = 'Order #' . $trackingId . ' has been deleted.';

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
        } else {
            orders_api_respond(400, [
                'success' => false,
                'message' => 'Unknown action requested.',
            ]);
        }
    } elseif ($_SERVER['REQUEST_METHOD'] !== 'GET') {
        orders_api_respond(405, [
            'success' => false,
            'message' => 'Method not allowed.',
        ]);
    }

    // Aggregate KPI stats across ALL orders (active + archived so revenue history stays intact)
    $statsRow = $pdo->query(
        'SELECT
            COUNT(*) AS total_orders,
            COALESCE(SUM(CASE WHEN archived_at IS NULL THEN 1 ELSE 0 END), 0) AS active_count,
            COALESCE(SUM(CASE WHEN archived_at IS NOT NULL THEN 1 ELSE 0 END), 0) AS archived_count,
            COALESCE(SUM(CASE WHEN order_status IN ("confirmed", "shipped", "delivered") THEN total_amount ELSE 0 END), 0) AS total_revenue,
            COALESCE(SUM(CASE WHEN payment_method = "COD" THEN 1 ELSE 0 END), 0) AS cod_count,
            COALESCE(SUM(CASE WHEN payment_method <> "COD" THEN 1 ELSE 0 END), 0) AS online_count,
            COALESCE(MAX(id), 0) AS latest_order_id
         FROM orders'
    )->fetch() ?: [];

    $totalOrders   = (int)($statsRow['total_orders'] ?? 0);
    $activeCount   = (int)($statsRow['active_count'] ?? 0);
    $archivedCount = (int)($statsRow['archived_count'] ?? 0);
    $totalRevenue  = (float)($statsRow['total_revenue'] ?? 0);
    $codCount      = (int)($statsRow['cod_count'] ?? 0);
    $onlineCount   = (int)($statsRow['online_count'] ?? 0);
    $latestOrderId = (int)($statsRow['latest_order_id'] ?? 0);

    $viewTotal  = $view === 'archived' ? $archivedCount : $activeCount;
    $totalPages = max(1, (int)ceil($viewTotal / $perPage));
    if ($page > $totalPages) {
        $page = $totalPages;
    }
    $offset = ($page - 1) * $perPage;

    $whereSql = $view === 'archived' ? 'WHERE archived_at IS NOT NULL' : 'WHERE archived_at IS NULL';
    $orderSql = $view === 'archived' ? 'ORDER BY archived_at DESC, id DESC' : 'ORDER BY created_at DESC, id DESC';

    $listStmt = $pdo->prepare(
        "SELECT id, tracking_id, customer_name, customer_email, mobile_number, delivery_address,
                order_notes, items_json, total_amount, payment_method, gcash_reference, payment_receipt,
                paymongo_payment_id, order_status, status_note, voucher_code, discount_amount,
                shipping_voucher_code, shipping_discount_amount, created_at, archived_at
         FROM orders
         {$whereSql}
         {$orderSql}
         LIMIT :lim OFFSET :off"
    );
    $listStmt->bindValue(':lim', $perPage, PDO::PARAM_INT);
    $listStmt->bindValue(':off', $offset, PDO::PARAM_INT);
    $listStmt->execute();
    $rows = $listStmt->fetchAll();

    $ordersPayload = [];
    foreach ($rows as $o) {
        $decoded = json_decode((string)($o['items_json'] ?? ''), true);
        $rawItems = (is_array($decoded) && isset($decoded['items']) && is_array($decoded['items']))
            ? $decoded['items']
            : [];
        $items = [];
        foreach ($rawItems as $it) {
            $items[] = [
                'name' => (string)($it['name'] ?? 'Item'),
                'size' => (string)($it['size'] ?? '-'),
                'qty'  => (int)($it['qty'] ?? 1),
            ];
        }

        $ordStatus = (string)($o['order_status'] ?? '');
        if ($ordStatus === '') {
            $ordStatus = (($o['payment_method'] ?? '') === 'COD') ? 'confirmed' : 'pending_verification';
        }

        $oVoucher = (string)($o['voucher_code'] ?? ($decoded['voucher_code'] ?? ''));
        $oDiscount = isset($o['discount_amount']) && (float)$o['discount_amount'] > 0
            ? (float)$o['discount_amount']
            : (float)($decoded['discount_amount'] ?? 0);
        $oShipVoucher = (string)($o['shipping_voucher_code'] ?? ($decoded['shipping_voucher_code'] ?? ''));
        $oShipDiscount = isset($o['shipping_discount_amount']) && (float)$o['shipping_discount_amount'] > 0
            ? (float)$o['shipping_discount_amount']
            : (float)($decoded['shipping_discount_amount'] ?? 0);

        $ordersPayload[] = [
            'id'                       => (int)$o['id'],
            'tracking_id'              => (string)$o['tracking_id'],
            'created_at'               => (string)$o['created_at'],
            'archived_at'              => $o['archived_at'] !== null ? (string)$o['archived_at'] : null,
            'customer_name'            => (string)$o['customer_name'],
            'customer_email'           => (string)($o['customer_email'] ?? ''),
            'mobile_number'            => (string)$o['mobile_number'],
            'delivery_address'         => (string)$o['delivery_address'],
            'order_notes'              => (string)($o['order_notes'] ?? ''),
            'items'                    => $items,
            'payment_method'           => (string)$o['payment_method'],
            'gcash_reference'          => (string)($o['gcash_reference'] ?? ''),
            'paymongo_payment_id'      => (string)($o['paymongo_payment_id'] ?? ''),
            'has_receipt'              => !empty($o['payment_receipt']),
            'receipt_url'              => !empty($o['payment_receipt']) ? ('view-receipt.php?order_id=' . (int)$o['id']) : '',
            'total_amount'             => (float)$o['total_amount'],
            'order_status'             => $ordStatus,
            'status_note'              => (string)($o['status_note'] ?? ''),
            'voucher_code'             => $oVoucher,
            'discount_amount'          => $oDiscount,
            'shipping_voucher_code'    => $oShipVoucher,
            'shipping_discount_amount' => $oShipDiscount,
        ];
    }

    $rangeStart = $viewTotal > 0 ? ($offset + 1) : 0;
    $rangeEnd   = $viewTotal > 0 ? min($viewTotal, $offset + count($ordersPayload)) : 0;

    orders_api_respond(200, [
        'success' => true,
        'message' => $actionMessage,
        'view'    => $view,
        'orders'  => $ordersPayload,
        'counts'  => [
            'active'   => $activeCount,
            'archived' => $archivedCount,
            'total'    => $totalOrders,
        ],
        'pagination' => [
            'page'         => $page,
            'per_page'     => $perPage,
            'total_orders' => $viewTotal,
            'total_pages'  => $totalPages,
            'range_start'  => $rangeStart,
            'range_end'    => $rangeEnd,
        ],
        'stats' => [
            'total_orders'            => $totalOrders,
            'total_revenue'           => $totalRevenue,
            'total_revenue_formatted' => '₱' . number_format($totalRevenue, 2),
            'cod_count'               => $codCount,
            'online_count'            => $onlineCount,
            'latest_order_id'         => $latestOrderId,
        ],
        'server_time' => date('g:i:s A'),
    ]);
} catch (Throwable $e) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    lt_log_exception($e, 'Admin orders API error');
    orders_api_respond(500, [
        'success' => false,
        'message' => 'Unable to process order request right now. Please try again shortly.',
    ]);
}
