<?php
    require_once(__DIR__ . "/../../config/config.php");
    include(BASE_PATH . "pages/customer/templates/header.php");

    // Auth guard
    if (!isset($_SESSION['user_id']) || $_SESSION['role_type'] !== 'customer') {
        header("Location: " . BASE_URL . "pages/auth/login_customer.php");
        exit();
    }

    // Guard: must arrive here from checkout
    if (empty($_SESSION['order_success'])) {
        header("Location: " . BASE_URL . "pages/customer/products.php");
        exit();
    }

    // Read once then clear so refreshing doesn't re-show stale data
    $success       = $_SESSION['order_success'];
    unset($_SESSION['order_success']);

    $order_id      = (int)   $success['order_id'];
    $total         = (float) $success['total'];
    $points_earned = (int)   $success['points_earned'];
    $payment       = $success['payment'];

    $order_label   = 'ORD-' . str_pad($order_id, 3, '0', STR_PAD_LEFT);
    $payment_label = $payment === 'gcash' ? 'GCash' : 'Cash on Delivery';
?>

<main class="container" style="display:flex; align-items:center; justify-content:center;">
    <div class="card" style="text-align:center; padding:3rem; max-width:500px; width:100%;">

        <div style="font-size:4rem; color:var(--primary-color);">✔</div>
        <h2 style="color:var(--primary-color); margin:1rem 0;">Order Placed!</h2>
        <p style="color:var(--text-muted); margin-bottom:2rem;">
            Your order <strong><?= htmlspecialchars($order_label) ?></strong> has been confirmed.
            You'll receive updates as it progresses.
        </p>

        <div style="background:white; padding:1.5rem; border-radius:8px; margin-bottom:1rem;">
            <div style="font-size:0.9rem; color:var(--text-muted);">Order Total</div>
            <div style="font-size:1.5rem; font-weight:700; color:var(--primary-color);">
                ₱<?= number_format($total, 2) ?>
            </div>
        </div>

        <div style="background:white; padding:1.5rem; border-radius:8px; margin-bottom:1rem;">
            <div style="font-size:0.9rem; color:var(--text-muted);">Payment Method</div>
            <div style="font-size:1.1rem; font-weight:600; color:var(--primary-color);">
                <?= htmlspecialchars($payment_label) ?>
            </div>
        </div>

        <div style="background:white; padding:1.5rem; border-radius:8px; margin-bottom:2rem;">
            <div style="font-size:0.9rem; color:var(--text-muted);">Loyalty points earned</div>
            <div style="font-size:1.5rem; font-weight:700; color:var(--primary-color);">
                +<?= number_format($points_earned) ?> pts
            </div>
        </div>

        <div style="display:flex; gap:1rem; justify-content:center; flex-wrap:wrap;">
            <a href="<?= BASE_URL ?>pages/customer/my_orders.php" class="btn"
               style="background:white; color:var(--primary-color);
                      border:1px solid var(--primary-color); border-radius:16px; width:auto;">
                View My Orders
            </a>
            <a href="<?= BASE_URL ?>pages/customer/products.php" class="btn"
               style="border-radius:16px; width:auto;">
                Continue Shopping
            </a>
        </div>

    </div>
</main>

<?php include 'templates/footer.php'; ?>