<?php
    require_once(__DIR__ . "/../../config/config.php");
    include 'templates/header.php';
    include 'templates/sidebar.php';

    // AUTH CHECK
    if (!isset($_SESSION['user_id']) || $_SESSION['role_type'] !== 'employee') {
        header("Location: /login.php");
        exit;
    }

    $user_id = (int) $_SESSION['user_id'];

    // Get employee record for this user
    $empStmt = $conn->prepare("SELECT employee_id FROM EMPLOYEE WHERE user_id = ? AND deleted_at IS NULL LIMIT 1");
    $empStmt->bind_param("i", $user_id);
    $empStmt->execute();
    $empRow = $empStmt->get_result()->fetch_assoc();
    $empStmt->close();

    if (!$empRow) {
        die("Employee record not found.");
    }
    $employee_id = (int) $empRow['employee_id'];

    // ---------------------------------------------------------------
    // HANDLE: MARK DELIVERED
    // ---------------------------------------------------------------
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'mark_delivered') {
        $order_id = (int) $_POST['order_id'];
        $note     = trim($_POST['delivery_note'] ?? '');

        if ($note === '') {
            $_SESSION['flash_error'] = "Delivery note is required.";
            header("Location: " . $_SERVER['PHP_SELF']);
            exit;
        }

        $conn->begin_transaction();
        try {
            // Inside the mark_delivered transaction, after updating the ORDER status:
            $updStmt = $conn->prepare("
                UPDATE `ORDER`
                SET status = 'delivered', updated_at = NOW()
                WHERE order_id = ? AND assigned_to = ? AND status = 'out_for_delivery'
            ");
            $updStmt->bind_param("ii", $order_id, $employee_id);
            $updStmt->execute();

            if ($updStmt->affected_rows === 0) {
                throw new Exception("Order not found or not assigned to you.");
            }
            $updStmt->close();

            // ADD THIS — mark payment as paid
            $payStmt = $conn->prepare("
                UPDATE `PAYMENT`
                SET    status  = 'paid',
                    paid_at = NOW()
                WHERE  order_id = ?
                AND    deleted_at IS NULL
            ");
            $payStmt->bind_param("i", $order_id);
            $payStmt->execute();
            $payStmt->close();

            // ADD THIS — log to payment history
            $payHistStmt = $conn->prepare("
                INSERT INTO `PAYMENT_HISTORY` (payment_id, status, payment_method_type)
                SELECT payment_id, 'paid', payment_method
                FROM   `PAYMENT`
                WHERE  order_id = ?
                AND    deleted_at IS NULL
                LIMIT  1
            ");
            $payHistStmt->bind_param("i", $order_id);
            $payHistStmt->execute();
            $payHistStmt->close();

            $logStmt = $conn->prepare("
                INSERT INTO ORDER_STATUS_HISTORY
                    (order_id, changed_by, status, notes, created_at)
                VALUES (?, ?, 'delivered', ?, NOW())
            ");
            $logStmt->bind_param("iis", $order_id, $employee_id, $note);
            $logStmt->execute();
            $logStmt->close();

            $conn->commit();
            $_SESSION['flash_success'] = "Order #$order_id marked as delivered.";
        } catch (Exception $e) {
            $conn->rollback();
            $_SESSION['flash_error'] = "Error: " . $e->getMessage();
        }

        header("Location: " . $_SERVER['PHP_SELF']);
        exit;
    }

    // ---------------------------------------------------------------
    // HANDLE: FAILED DELIVERY
    // ---------------------------------------------------------------
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'failed_delivery') {
        $order_id       = (int) $_POST['order_id'];
        $failure_reason = trim($_POST['failure_reason'] ?? '');
        $extra_notes    = trim($_POST['extra_notes']    ?? '');
        $notes_combined = $failure_reason . ($extra_notes ? " — " . $extra_notes : '');

        // Count previous FAILED: entries for this order in the history
        // (status stays 'out_for_delivery' on the order; we log the attempt)
        $attemptStmt = $conn->prepare("
            SELECT COUNT(*) AS attempt_count
            FROM ORDER_STATUS_HISTORY
            WHERE order_id = ?
              AND changed_by = ?
              AND notes LIKE 'FAILED:%'
        ");
        $attemptStmt->bind_param("ii", $order_id, $employee_id);
        $attemptStmt->execute();
        $attemptRow    = $attemptStmt->get_result()->fetch_assoc();
        $attemptStmt->close();
        $attempt_count = (int) $attemptRow['attempt_count'];

        $conn->begin_transaction();
        try {
            if ($attempt_count >= 1) {
                // 2nd failed attempt → auto-cancel
                $updStmt = $conn->prepare("
                    UPDATE `ORDER`
                    SET status = 'cancelled', updated_at = NOW()
                    WHERE order_id = ? AND assigned_to = ?
                ");
                $updStmt->bind_param("ii", $order_id, $employee_id);
                $updStmt->execute();
                $updStmt->close();

                $cancelNote = "FAILED: Auto-cancelled after 2 failed attempts. Last reason: " . $notes_combined;
                $logStmt = $conn->prepare("
                    INSERT INTO ORDER_STATUS_HISTORY
                        (order_id, changed_by, status, notes, created_at)
                    VALUES (?, ?, 'cancelled', ?, NOW())
                ");
                $logStmt->bind_param("iis", $order_id, $employee_id, $cancelNote);
                $logStmt->execute();
                $logStmt->close();

                $_SESSION['flash_success'] = "Order #$order_id auto-cancelled after 2 failed attempts.";
            } else {
                // 1st failed attempt — keep order as out_for_delivery, just log it
                // NOTE: status logged here is 'out_for_delivery' (not 'pending')
                // so it accurately reflects the order state at time of failure
                $failNote = "FAILED: " . $notes_combined;
                $logStmt  = $conn->prepare("
                    INSERT INTO ORDER_STATUS_HISTORY
                        (order_id, changed_by, status, notes, created_at)
                    VALUES (?, ?, 'out_for_delivery', ?, NOW())
                ");
                $logStmt->bind_param("iis", $order_id, $employee_id, $failNote);
                $logStmt->execute();
                $logStmt->close();

                $_SESSION['flash_success'] = "Failed attempt recorded. 1 attempt remaining before auto-cancel.";
            }

            $conn->commit();
        } catch (Exception $e) {
            $conn->rollback();
            $_SESSION['flash_error'] = "Error: " . $e->getMessage();
        }

        header("Location: " . $_SERVER['PHP_SELF']);
        exit;
    }

    // ---------------------------------------------------------------
    // FETCH ASSIGNED ORDERS
    // Uses o.assigned_to = $employee_id — reliable, no fragile EXISTS hack
    // ---------------------------------------------------------------
    $stmt = $conn->prepare("
        SELECT
            o.order_id,
            o.status,
            o.priority,
            o.total_amount,
            o.order_date,
            CONCAT(u.first_name, ' ', u.last_name) AS customer_name,
            CONCAT(a.street, ', ', a.barangay, ', ', a.city) AS delivery_address,
            (
                SELECT COUNT(*)
                FROM ORDER_ITEM oi
                WHERE oi.order_id = o.order_id AND oi.deleted_at IS NULL
            ) AS item_count,
            (
                SELECT p.status
                FROM PAYMENT p
                WHERE p.order_id = o.order_id AND p.deleted_at IS NULL
                ORDER BY p.created_at DESC
                LIMIT 1
            ) AS payment_status,
            (
                SELECT COUNT(*)
                FROM ORDER_STATUS_HISTORY osh
                WHERE osh.order_id   = o.order_id
                  AND osh.changed_by = ?
                  AND osh.notes LIKE 'FAILED:%'
            ) AS failed_attempts
        FROM `ORDER` o
        JOIN CUSTOMER c ON c.customer_id = o.customer_id
        JOIN USER     u ON u.user_id     = c.user_id
        JOIN ADDRESS  a ON a.address_id  = o.delivery_address_id
        WHERE o.assigned_to = ?
          AND o.status      = 'out_for_delivery'
          AND o.deleted_at  IS NULL
        ORDER BY
            CASE o.priority WHEN 'urgent' THEN 1 WHEN 'high' THEN 2 ELSE 3 END,
            o.order_date ASC
    ");
    $stmt->bind_param("ii", $employee_id, $employee_id);
    $stmt->execute();
    $orders = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    $today = date('F j, Y');
?>

<main class="content-area">
    <div class="page-header">
        <div>
            <h1>My Deliveries</h1>
            <p>Orders assigned to you</p>
        </div>
        <div class="header-actions">
            <span class="date-badge"><?= htmlspecialchars($today) ?></span>
            <span class="shift-toggle"><i class="fas fa-circle"></i> On Shift</span>
        </div>
    </div>

    <?php if (!empty($_SESSION['flash_success'])): ?>
        <div class="alert alert-success" style="background:#d4edda;color:#155724;padding:12px 16px;border-radius:6px;margin-bottom:16px;">
            <?= htmlspecialchars($_SESSION['flash_success']) ?>
        </div>
        <?php unset($_SESSION['flash_success']); ?>
    <?php endif; ?>
    <?php if (!empty($_SESSION['flash_error'])): ?>
        <div class="alert alert-error" style="background:#f8d7da;color:#721c24;padding:12px 16px;border-radius:6px;margin-bottom:16px;">
            <?= htmlspecialchars($_SESSION['flash_error']) ?>
        </div>
        <?php unset($_SESSION['flash_error']); ?>
    <?php endif; ?>

    <?php if (empty($orders)): ?>
        <div style="text-align:center;padding:3rem;color:#888;">
            <i class="fas fa-truck" style="font-size:2.5rem;margin-bottom:1rem;display:block;opacity:0.3;"></i>
            No active deliveries assigned to you.
        </div>
    <?php else: foreach ($orders as $order):
        $orderId        = (int) $order['order_id'];
        $orderLabel     = 'ORD-' . str_pad($orderId, 3, '0', STR_PAD_LEFT);
        $totalFormatted = '₱' . number_format($order['total_amount'], 0);
        $payStatus      = ucfirst($order['payment_status'] ?? 'pending');
        $failedAttempts = (int) $order['failed_attempts'];
        $attemptsLeft   = 2 - $failedAttempts;
        $priorityClass  = match($order['priority']) {
            'urgent' => 'badge-red',
            'high'   => 'badge-orange',
            default  => 'badge-blue',
        };
    ?>
    <div class="delivery-detail-card">
        <div class="delivery-header">
            <h2>
                <?= htmlspecialchars($orderLabel) ?>
                <span class="badge-blue">Out for Delivery</span>
                <?php if ($order['priority'] !== 'normal'): ?>
                    <span class="<?= $priorityClass ?>" style="font-size:0.75rem;padding:2px 8px;border-radius:4px;text-transform:uppercase;">
                        <?= htmlspecialchars($order['priority']) ?>
                    </span>
                <?php endif; ?>
            </h2>
            <h2><?= $totalFormatted ?></h2>
        </div>

        <div class="delivery-grid">
            <div>
                <strong>CUSTOMER</strong>
                <p><?= htmlspecialchars($order['customer_name']) ?></p>
            </div>
            <div>
                <strong>ITEMS</strong>
                <p><?= (int) $order['item_count'] ?> item(s)</p>
            </div>
            <div>
                <strong>PAYMENT</strong>
                <p><?= htmlspecialchars($payStatus) ?></p>
            </div>
            <div>
                <strong>FAILED ATTEMPTS</strong>
                <p style="color:<?= $failedAttempts > 0 ? '#e74c3c' : 'inherit' ?>;">
                    <?= $failedAttempts ?> / 2
                    <?php if ($attemptsLeft === 1): ?>
                        <span style="color:#e67e22;font-size:0.8rem;"> — 1 left before cancel</span>
                    <?php endif; ?>
                </p>
            </div>
        </div>

        <div class="delivery-address">
            <i class="fas fa-map-marker-alt" style="margin-right:6px;color:var(--primary-color);"></i>
            <?= htmlspecialchars($order['delivery_address']) ?>
        </div>

        <div class="action-buttons">
            <button class="btn-dark"    onclick="openModal('confirm', <?= $orderId ?>)"><i class="fas fa-check"></i> Mark Delivered</button>
            <button class="btn-light"   onclick="openModal('failed',  <?= $orderId ?>, <?= $failedAttempts ?>)"><i class="fas fa-times"></i> Failed Delivery</button>
            <button class="btn-outline" onclick="openModal('details', <?= $orderId ?>)">View Details</button>
        </div>
    </div>
    <?php endforeach; endif; ?>

</main>

<!-- MODAL -->
<div id="modalOverlay" class="modal-overlay" style="display:none;">
    <div class="modal-container">
        <div class="modal-header">
            <h2 id="modalTitle"></h2>
            <span id="closeModal" class="close-modal">&times;</span>
        </div>
        <div id="modalContent" class="modal-content"></div>
        <div id="modalFooter" class="modal-footer"></div>
    </div>
</div>

<script>
    const modalOverlay = document.getElementById('modalOverlay');
    const modalTitle   = document.getElementById('modalTitle');
    const modalContent = document.getElementById('modalContent');
    const modalFooter  = document.getElementById('modalFooter');
    const closeModalEl = document.getElementById('closeModal');

    function openModal(type, orderId, failedAttempts = 0) {
        modalOverlay.style.display = 'flex';
        const orderLabel   = 'ORD-' + String(orderId).padStart(3, '0');
        const attemptsLeft = 2 - failedAttempts;

        if (type === 'confirm') {
            modalTitle.textContent = `Confirm Delivery – ${orderLabel}`;
            modalContent.innerHTML = `
                <div class="modal-success-banner">
                    <i class="fas fa-check"></i>
                    <div><strong>Delivery Confirmation</strong><br>
                    This will mark the order as delivered.</div>
                </div>
                <div style="margin-top:1rem;">
                    <label style="display:block;font-size:0.75rem;font-weight:700;margin-bottom:6px;letter-spacing:.05em;">
                        DELIVERY NOTE (REQUIRED)
                    </label>
                    <textarea id="deliveryNote" class="modal-textarea"
                        placeholder="e.g. Delivered to customer at gate. Customer signed receipt."
                        style="width:100%;min-height:90px;"></textarea>
                    <div id="deliveryNoteError" style="color:#dc3545;font-size:0.82rem;margin-top:4px;display:none;">
                        Delivery note is required.
                    </div>
                </div>
            `;
            modalFooter.innerHTML = `
                <button class="modal-btn modal-btn-secondary" onclick="closeModalFunc()">Cancel</button>
                <button class="modal-btn modal-btn-primary"   onclick="submitDelivered(${orderId})">Confirm Delivery</button>
            `;

        } else if (type === 'failed') {
            const attemptNum = failedAttempts + 1;
            modalTitle.textContent = `Record Failed Delivery – ${orderLabel}`;
            modalContent.innerHTML = `
                <div class="modal-info-banner" style="${attemptsLeft <= 1 ? 'background:#fff3cd;' : ''}">
                    <i class="fas fa-exclamation-circle"></i>
                    <div>
                        <strong>Attempt ${attemptNum} of 2</strong><br>
                        ${attemptsLeft <= 1
                            ? '<span style="color:#856404;">⚠ This is the last attempt. The order will be auto-cancelled.</span>'
                            : 'After 2 failed attempts, the order will be auto-cancelled.'
                        }
                    </div>
                </div>
                <div style="margin-top:1rem;">
                    <label style="display:block;font-size:0.75rem;font-weight:700;margin-bottom:6px;letter-spacing:.05em;">
                        FAILURE REASON
                    </label>
                    <select id="failureReason" class="modal-select" style="width:100%;">
                        <option>Customer unreachable - no answer</option>
                        <option>Incorrect address</option>
                        <option>Customer refused</option>
                        <option>Road / access issue</option>
                        <option>Other</option>
                    </select>
                </div>
                <div style="margin-top:1rem;">
                    <label style="display:block;font-size:0.75rem;font-weight:700;margin-bottom:6px;letter-spacing:.05em;">
                        ADDITIONAL NOTES
                    </label>
                    <textarea id="extraNotes" class="modal-textarea"
                        placeholder="Additional details..."
                        style="width:100%;min-height:70px;"></textarea>
                </div>
            `;
            modalFooter.innerHTML = `
                <button class="modal-btn modal-btn-secondary" onclick="closeModalFunc()">Cancel</button>
                <button class="modal-btn modal-btn-primary"   onclick="submitFailed(${orderId})">Record Failed Attempt</button>
            `;

        } else if (type === 'details') {
            modalTitle.textContent = `Order Details – ${orderLabel}`;
            modalContent.innerHTML = `<p style="color:#aaa;text-align:center;padding:2rem;">Loading...</p>`;
            modalFooter.innerHTML  = `<button class="modal-btn modal-btn-secondary" onclick="closeModalFunc()">Close</button>`;

            fetch(`get-order-details.php?order_id=${orderId}`)
                .then(r => r.json())
                .then(data => {
                    if (data.error) {
                        modalContent.innerHTML = `<p style="color:red;">${escHtml(data.error)}</p>`;
                        return;
                    }
                    modalContent.innerHTML = `
                        <div class="details-grid">
                            <div class="detail-box">
                                <span class="detail-label">CUSTOMER</span>
                                <div class="detail-value">${escHtml(data.customer_name)}</div>
                            </div>
                            <div class="detail-box">
                                <span class="detail-label">STATUS</span>
                                <div class="detail-value"><span class="tag tag-out-for-delivery" style="margin-left:0;">Out for Delivery</span></div>
                            </div>
                            <div class="detail-box">
                                <span class="detail-label">TOTAL</span>
                                <div class="detail-value">₱${Number(data.total_amount).toLocaleString()}</div>
                            </div>
                            <div class="detail-box">
                                <span class="detail-label">PAYMENT</span>
                                <div class="detail-value">${escHtml(data.payment_status ?? 'Pending')}</div>
                            </div>
                            <div class="detail-box">
                                <span class="detail-label">PRIORITY</span>
                                <div class="detail-value">${escHtml(data.priority)}</div>
                            </div>
                            <div class="detail-box">
                                <span class="detail-label">ITEMS</span>
                                <div class="detail-value">${escHtml(String(data.item_count))} item(s)</div>
                            </div>
                            <div class="detail-box detail-address-box">
                                <span class="detail-label">DELIVERY ADDRESS</span>
                                <div class="detail-value">${escHtml(data.delivery_address)}</div>
                            </div>
                        </div>
                    `;
                })
                .catch(() => {
                    modalContent.innerHTML = `<p style="color:red;">Failed to load order details.</p>`;
                });
        }
    }

    function submitDelivered(orderId) {
        const note      = document.getElementById('deliveryNote').value.trim();
        const errorDiv  = document.getElementById('deliveryNoteError');
        if (!note) {
            errorDiv.style.display = 'block';
            document.getElementById('deliveryNote').focus();
            return;
        }
        errorDiv.style.display = 'none';
        submitForm({
            action:        'mark_delivered',
            order_id:      orderId,
            delivery_note: note
        });
    }

    function submitFailed(orderId) {
        const reason = document.getElementById('failureReason').value;
        const notes  = document.getElementById('extraNotes').value.trim();
        submitForm({
            action:         'failed_delivery',
            order_id:       orderId,
            failure_reason: reason,
            extra_notes:    notes
        });
    }

    // Generic form builder — avoids XSS via escHtml on values
    function submitForm(fields) {
        const form = document.createElement('form');
        form.method = 'POST';
        form.action = '';
        for (const [name, value] of Object.entries(fields)) {
            const input = document.createElement('input');
            input.type  = 'hidden';
            input.name  = name;
            input.value = value;   // DOM property assignment — safe, no HTML injection
            form.appendChild(input);
        }
        document.body.appendChild(form);
        form.submit();
    }

    function closeModalFunc() {
        modalOverlay.style.display = 'none';
    }

    function escHtml(str) {
        const d = document.createElement('div');
        d.appendChild(document.createTextNode(String(str)));
        return d.innerHTML;
    }

    closeModalEl.addEventListener('click', closeModalFunc);
    window.addEventListener('click', e => { if (e.target === modalOverlay) closeModalFunc(); });
</script>

<?php include(BASE_PATH . "pages/employee/templates/footer.php"); ?>