<?php
    require_once(__DIR__ . "/../../config/config.php");
    include(BASE_PATH . "pages/customer/templates/header.php");

    // Auth guard
    if (!isset($_SESSION['user_id']) || $_SESSION['role_type'] !== 'customer') {
        header("Location: " . BASE_URL . "pages/auth/login_customer.php");
        exit();
    }

    $customer_id = (int) $_SESSION['customer_id'];

    // Handle Cancel Order
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'cancel_order') {
        $order_id = (int) ($_POST['order_id'] ?? 0);

        // Only cancel if order belongs to this customer AND is still pending
        $stmt = $conn->prepare("
            UPDATE `ORDER`
            SET    status     = 'cancelled',
                   updated_at = NOW()
            WHERE  order_id   = ?
            AND    customer_id = ?
            AND    status     = 'pending'
        ");
        $stmt->bind_param('ii', $order_id, $customer_id);
        $stmt->execute();

        if ($stmt->affected_rows > 0) {
            // Append to ORDER_STATUS_HISTORY
            // changed_by = NULL (reserved for employees/drivers)
            // customer_id = the customer who cancelled
            $hist = $conn->prepare("
                INSERT INTO `ORDER_STATUS_HISTORY` (order_id, changed_by, customer_id, status, notes)
                VALUES (?, NULL, ?, 'cancelled', 'Cancelled by customer')
            ");
            $hist->bind_param('ii', $order_id, $customer_id);
            $hist->execute();
            $hist->close();

            $_SESSION['success'] = "Order #$order_id has been cancelled.";
        } else {
            $_SESSION['error'] = "Unable to cancel order. It may have already been processed.";
        }
        $stmt->close();

        header("Location: " . BASE_URL . "pages/customer/my_orders.php");
        exit();
    }

    // Fetch all orders for this customer
    $stmt = $conn->prepare("
        SELECT o.order_id,
               o.status,
               o.priority,
               o.total_amount,
               o.order_date,
               COUNT(oi.order_item_id) AS item_count,
               p.status               AS payment_status
        FROM   `ORDER` o
        LEFT JOIN `ORDER_ITEM` oi ON oi.order_id  = o.order_id
                                 AND oi.deleted_at IS NULL
        LEFT JOIN `PAYMENT`    p  ON p.order_id   = o.order_id
                                 AND p.deleted_at  IS NULL
        WHERE  o.customer_id = ?
        AND    o.deleted_at  IS NULL
        GROUP  BY o.order_id, p.status
        ORDER  BY o.order_date DESC
    ");
    $stmt->bind_param('i', $customer_id);
    $stmt->execute();
    $orders = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    // Fetch line items for each order
    $order_items = [];
    if (!empty($orders)) {
        $order_ids    = array_column($orders, 'order_id');
        $placeholders = implode(',', array_fill(0, count($order_ids), '?'));
        $types        = str_repeat('i', count($order_ids));

        $stmt = $conn->prepare("
            SELECT oi.order_id,
                   b.brand,
                   v.type,
                   v.capacity_kg,
                   oi.quantity,
                   oi.subtotal
            FROM   `ORDER_ITEM` oi
            JOIN   `LPG_VARIANT` v ON v.variant_id = oi.product_id
            JOIN   `LPG_BRAND`   b ON b.lpg_id     = v.lpg_id
            WHERE  oi.order_id IN ($placeholders)
            AND    oi.deleted_at IS NULL
            ORDER  BY oi.order_item_id ASC
        ");
        $stmt->bind_param($types, ...$order_ids);
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();

        foreach ($rows as $row) {
            $order_items[$row['order_id']][] = $row;
        }
    }

    // Step definitions (must match ORDER.status ENUM)
    $steps = [
        'pending'          => 0,
        'confirmed'        => 1,
        'out_for_delivery' => 2,
        'delivered'        => 3,
        'cancelled'        => -1,
    ];

    $step_labels = ['Pending', 'Confirmed', 'Out For Delivery', 'Delivered'];

    // Priority badge colours
    $priority_colours = [
        'normal' => 'var(--primary-color)',
        'high'   => '#f0a500',
        'urgent' => '#dc3545',
    ];

    // Payment badge label
    function payment_label(?string $status): string {
        return match($status) {
            'paid'     => 'Paid',
            'failed'   => 'Failed',
            'refunded' => 'Refunded',
            default    => 'Pending Pay',
        };
    }
?>

<!-- ============================================================
     Cancel Confirmation Modal
     ============================================================ -->
<div id="cancelModal" style="
        display:none; position:fixed; inset:0; z-index:9999;
        background:rgba(0,0,0,0.45); align-items:center; justify-content:center;">
    <div style="
            background:#fff; border-radius:16px; padding:2rem;
            width:90%; max-width:420px; box-shadow:0 8px 32px rgba(0,0,0,0.18);
            animation:slideUp .2s ease;">
        <h3 style="margin:0 0 0.5rem; font-size:1.2rem; color:#333;">Cancel Order</h3>
        <p id="cancelModalBody" style="margin:0 0 1.5rem; color:#555; font-size:0.95rem;"></p>
        <div style="display:flex; gap:0.75rem; justify-content:flex-end;">
            <button onclick="closeCancelModal()"
                    style="padding:0.5rem 1.25rem; border:1px solid #ccc; border-radius:8px;
                           background:#fff; color:#555; cursor:pointer; font-size:0.95rem;">
                Keep Order
            </button>
            <form id="cancelModalForm" method="POST" style="margin:0;">
                <input type="hidden" name="action"   value="cancel_order">
                <input type="hidden" name="order_id" id="cancelModalOrderId" value="">
                <button type="submit"
                        style="padding:0.5rem 1.25rem; border:none; border-radius:8px;
                               background:#dc3545; color:#fff; cursor:pointer; font-size:0.95rem; font-weight:600;">
                    Yes, Cancel
                </button>
            </form>
        </div>
    </div>
</div>

<style>
@keyframes slideUp {
    from { transform: translateY(24px); opacity: 0; }
    to   { transform: translateY(0);    opacity: 1; }
}
</style>

<script>
function openCancelModal(orderId, orderLabel) {
    document.getElementById('cancelModalOrderId').value = orderId;
    document.getElementById('cancelModalBody').textContent =
        'Are you sure you want to cancel ' + orderLabel + '? This cannot be undone.';
    const modal = document.getElementById('cancelModal');
    modal.style.display = 'flex';
}
function closeCancelModal() {
    document.getElementById('cancelModal').style.display = 'none';
}
// Close on backdrop click
document.getElementById('cancelModal').addEventListener('click', function(e) {
    if (e.target === this) closeCancelModal();
});
</script>

<main class="container">

    <?php if (!empty($_SESSION['success'])): ?>
        <div class="alert alert-success" style="margin-bottom:1rem; padding:0.75rem 1rem; background:#d4edda; color:#155724; border-radius:8px;">
            <?= htmlspecialchars($_SESSION['success']) ?>
        </div>
        <?php unset($_SESSION['success']); ?>
    <?php endif; ?>

    <?php if (!empty($_SESSION['error'])): ?>
        <div class="alert alert-error" style="margin-bottom:1rem; padding:0.75rem 1rem; background:#f8d7da; color:#721c24; border-radius:8px;">
            <?= htmlspecialchars($_SESSION['error']) ?>
        </div>
        <?php unset($_SESSION['error']); ?>
    <?php endif; ?>

    <?php if (empty($orders)): ?>
        <div class="card" style="text-align:center; padding:3rem; color:var(--text-muted);">
            You have no orders yet.
        </div>
    <?php endif; ?>

    <?php foreach ($orders as $order):
        $oid          = (int) $order['order_id'];
        $status       = $order['status'];
        $current_step = $steps[$status] ?? 0;
        $is_cancelled = $status === 'cancelled';
        $priority_col = $priority_colours[$order['priority']] ?? 'var(--primary-color)';
        $items        = $order_items[$oid] ?? [];
        $order_label  = 'ORD-' . str_pad($oid, 3, '0', STR_PAD_LEFT);
    ?>
    <div class="card" style="margin-bottom:1.5rem;">

        <!-- Order header -->
        <div class="order-header">
            <div>
                <span style="font-size:1.25rem; font-weight:700; color:var(--primary-color);">
                    <?= htmlspecialchars($order_label) ?>
                </span>
                <span class="badge" style="margin-left:10px; background-color:<?= $priority_col ?>;">
                    <?= ucfirst($order['priority']) ?>
                </span>
                <div style="font-size:0.85rem; color:var(--text-muted); margin-top:5px;">
                    <?= date('Y-m-d', strtotime($order['order_date'])) ?>
                    · <?= (int) $order['item_count'] ?> <?= (int) $order['item_count'] === 1 ? 'item' : 'items' ?>
                </div>
            </div>
            <div style="display:flex; gap:10px; flex-wrap:wrap;">
                <span class="badge badge-light"><?= payment_label($order['payment_status']) ?></span>
                <span class="badge badge-light"><?= ucfirst(str_replace('_', ' ', $status)) ?></span>
            </div>
        </div>

        <!-- Line items -->
        <div style="border:1px solid var(--border-color); border-radius:8px; padding:1rem; margin-bottom:1rem;">
            <?php foreach ($items as $i => $item):
                $is_last = $i === array_key_last($items);
            ?>
            <div style="display:flex; justify-content:space-between;
                        <?= !$is_last ? 'border-bottom:1px solid var(--border-color); padding-bottom:0.5rem; margin-bottom:0.5rem;' : 'margin-bottom:0.5rem;' ?>">
                <span>
                    <?= htmlspecialchars($item['brand']) ?>
                    <?= htmlspecialchars($item['type']) ?>
                    <?= number_format($item['capacity_kg'], 0) ?>kg
                    × <?= (int) $item['quantity'] ?>
                </span>
                <span>₱<?= number_format($item['subtotal'], 2) ?></span>
            </div>
            <?php endforeach; ?>

            <div style="display:flex; justify-content:space-between; font-weight:700; font-size:1.1rem;
                        border-top:2px solid var(--primary-color); padding-top:0.5rem; margin-top:0.25rem;">
                <span>Total</span>
                <span>₱<?= number_format($order['total_amount'], 2) ?></span>
            </div>
        </div>

        <!-- Stepper -->
        <?php if ($is_cancelled): ?>
            <div style="text-align:center; padding:0.75rem; background:#f8d7da; color:#721c24; border-radius:8px; font-weight:600;">
                This order was cancelled.
            </div>
        <?php else: ?>
            <div class="stepper">
                <?php foreach ($step_labels as $idx => $label):
                    $active = $idx <= $current_step;
                ?>
                <div class="step <?= $active ? 'active' : '' ?>">
                    <div class="step-icon" <?= !$active ? 'style="background:#b3d4f0"' : '' ?>>✔</div>
                    <span <?= !$active ? 'style="color:var(--light-blue)"' : '' ?>>
                        <?= $label ?>
                    </span>
                </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

        <!-- Cancel button — only when pending -->
        <?php if ($status === 'pending'): ?>
            <div style="text-align:right; margin-top:1rem;">
                <button type="button"
                        onclick="openCancelModal(<?= $oid ?>, '<?= htmlspecialchars($order_label, ENT_QUOTES) ?>')"
                        class="btn"
                        style="background:white; color:var(--primary-color);
                               border:1px solid var(--primary-color);
                               border-radius:16px; width:auto;">
                    Cancel Order
                </button>
            </div>
        <?php endif; ?>

    </div>
    <?php endforeach; ?>

</main>

<?php include 'templates/footer.php'; ?>