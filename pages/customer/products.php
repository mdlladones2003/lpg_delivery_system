<?php
    require_once(__DIR__ . "/../../config/config.php");
    include(BASE_PATH . "pages/customer/templates/header.php");

    // Auth guard — must be before header include
    if (!isset($_SESSION['user_id']) || $_SESSION['role_type'] !== 'customer') {
        header("Location: " . BASE_URL . "pages/auth/login_customer.php");
        exit();
    }

    $user_id = (int) $_SESSION['user_id'];

    // Fetch customer record (for loyalty info)
    $stmt = $conn->prepare("
        SELECT c.customer_id, c.loyalty_tier, c.loyalty_points
        FROM   CUSTOMER c
        WHERE  c.user_id = ?
        AND  c.deleted_at IS NULL
        LIMIT 1
    ");
    $stmt->bind_param('i', $user_id);
    $stmt->execute();
    $customer = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$customer) {
        // Shouldn't happen for a logged-in customer, but fail gracefully
        die('Customer record not found.');
    }

    $customer_id   = (int) $customer['customer_id'];
    $loyalty_tier  = $customer['loyalty_tier'];
    $loyalty_points = (int) $customer['loyalty_points'];

    // Loyalty progress to next tier (simple example thresholds)
    $tier_thresholds = ['bronze' => 500, 'silver' => 1000, 'gold' => 2000, 'platinum' => PHP_INT_MAX];
    $tier_order      = ['bronze', 'silver', 'gold', 'platinum'];
    $current_index   = array_search($loyalty_tier, $tier_order);
    $next_tier       = $tier_order[$current_index + 1] ?? null;
    $next_threshold  = $next_tier ? $tier_thresholds[$loyalty_tier] : null;
    $pts_to_next     = $next_tier ? max(0, $next_threshold - $loyalty_points) : 0;

    // Cart helpers (session structure)
    // $_SESSION['cart'] = [
    //     variant_id => ['variant_id', 'brand', 'type', 'capacity_kg', 'price', 'qty']
    // ]
    if (!isset($_SESSION['cart'])) {
        $_SESSION['cart'] = [];
    }

    // Handle POST actions (add / remove / update qty)
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $action     = $_POST['action']     ?? '';
        $variant_id = (int) ($_POST['variant_id'] ?? 0);

        if ($action === 'add' && $variant_id > 0) {
            // Verify the variant exists, is active, and has available stock
            $stmt = $conn->prepare("
                SELECT v.variant_id,
                    b.brand,
                    v.type,
                    v.capacity_kg,
                    v.price,
                    COUNT(i.lpg_inventory_id) AS stock
                FROM   LPG_VARIANT   v
                JOIN   LPG_BRAND     b ON b.lpg_id     = v.lpg_id
                LEFT JOIN LPG_INVENTORY i
                    ON i.lpg_variant_id = v.variant_id
                    AND i.status        = 'available'
                    AND i.condition     = 'good'
                    AND i.deleted_at    IS NULL
                WHERE  v.variant_id  = ?
                AND  v.is_active   = 1
                AND  v.deleted_at  IS NULL
                AND  b.is_active   = 1
                AND  b.deleted_at  IS NULL
                GROUP  BY v.variant_id
            ");
            $stmt->bind_param('i', $variant_id);
            $stmt->execute();
            $variant = $stmt->get_result()->fetch_assoc();
            $stmt->close();

            if ($variant && $variant['stock'] > 0) {
                $current_qty = $_SESSION['cart'][$variant_id]['qty'] ?? 0;
                if ($current_qty < (int) $variant['stock']) {
                    $_SESSION['cart'][$variant_id] = [
                        'variant_id'  => $variant['variant_id'],
                        'brand'       => $variant['brand'],
                        'type'        => $variant['type'],
                        'capacity_kg' => $variant['capacity_kg'],
                        'price'       => $variant['price'],
                        'qty'         => $current_qty + 1,
                        'stock'       => (int) $variant['stock'],
                    ];
                }
            }

        } elseif ($action === 'remove' && $variant_id > 0) {
            unset($_SESSION['cart'][$variant_id]);

        } elseif ($action === 'decrease' && $variant_id > 0) {
            if (isset($_SESSION['cart'][$variant_id])) {
                $_SESSION['cart'][$variant_id]['qty']--;
                if ($_SESSION['cart'][$variant_id]['qty'] <= 0) {
                    unset($_SESSION['cart'][$variant_id]);
                }
            }
        }

        // PRG pattern — redirect back to the same page
        header('Location: ' . $_SERVER['PHP_SELF']);
        exit;
    }

    // Fetch all active products with available stock count
    $products_result = $conn->query("
        SELECT v.variant_id,
            b.brand,
            b.image_url,
            v.type,
            v.capacity_kg,
            v.price,
            COUNT(i.lpg_inventory_id) AS stock
        FROM   LPG_VARIANT   v
        JOIN   LPG_BRAND     b ON b.lpg_id     = v.lpg_id
        LEFT JOIN LPG_INVENTORY i
            ON i.lpg_variant_id = v.variant_id
            AND i.status        = 'available'
            AND i.condition     = 'good'
            AND i.deleted_at    IS NULL
        WHERE  v.is_active  = 1
        AND  v.deleted_at IS NULL
        AND  b.is_active  = 1
        AND  b.deleted_at IS NULL
        GROUP  BY v.variant_id
        ORDER  BY b.brand, v.capacity_kg
    ");

    // Cart totals
    $cart        = $_SESSION['cart'];
    $cart_total  = 0.0;
    foreach ($cart as $item) {
        $cart_total += $item['price'] * $item['qty'];
    }
    // Simple loyalty point formula: 1 pt per ₱10 spent
    $points_earned = (int) floor($cart_total / 10);
?>

<main class="container">
    <div class="layout-sidebar">

        <!-- Product grid -->
        <div>
            <h2 style="color: var(--primary-color);">LPG Cylinders</h2>
            <div class="product-grid">
                <?php while ($p = $products_result->fetch_assoc()):
                    $in_cart  = isset($cart[$p['variant_id']]);
                    $cart_qty = $in_cart ? $cart[$p['variant_id']]['qty'] : 0;
                    $out      = (int) $p['stock'] === 0;
                ?>
                <div class="product-card <?= $out ? 'out-of-stock' : '' ?>">
                    <!-- <div class="product-image"> -->
                        <?php if ($p['image_url']): ?>
                            <img src="../../<?= htmlspecialchars($p['image_url']) ?>"
                                alt="<?= htmlspecialchars($p['brand']) ?>" class="product-image">
                        <?php else: ?>
                            <div class="product-image-placeholder"></div>
                        <?php endif; ?>
                    <!-- </div> -->
                    <div class="product-title"><?= htmlspecialchars($p['brand']) ?></div>
                    <div class="product-weight"><?= htmlspecialchars($p['type']) ?>
                        · <?= number_format($p['capacity_kg'], 0) ?>kg</div>
                    <div class="product-price">₱<?= number_format($p['price'], 2) ?></div>
                    <div class="product-stock">
                        <?= $out ? 'Out of stock' : $p['stock'] . ' available' ?>
                    </div>

                    <?php if ($out): ?>
                        <button class="btn" disabled>Out of Stock</button>
                    <?php elseif ($in_cart): ?>
                        <!-- Qty stepper shown once item is in cart -->
                        <div style="display:flex; justify-content:space-evenly; align-items:center; width:100%;">
                            <form method="POST" style="display:contents;">
                                <input type="hidden" name="action"     value="decrease">
                                <input type="hidden" name="variant_id" value="<?= $p['variant_id'] ?>">
                                <button class="btn btn-sm" type="submit">−</button>
                            </form>

                            <span style="min-width:2rem; text-align:center; font-weight:600;">
                                <?= $cart_qty ?>
                            </span>

                            <form method="POST" style="display:contents;">
                                <input type="hidden" name="action"     value="add">
                                <input type="hidden" name="variant_id" value="<?= $p['variant_id'] ?>">
                                <button class="btn btn-sm" type="submit"
                                    <?= $cart_qty >= (int) $p['stock'] ? 'disabled' : '' ?>>+</button>
                            </form>
                        </div>
                    <?php else: ?>
                        <form method="POST">
                            <input type="hidden" name="action"     value="add">
                            <input type="hidden" name="variant_id" value="<?= $p['variant_id'] ?>">
                            <button class="btn" type="submit">Add to Cart</button>
                        </form>
                    <?php endif; ?>
                </div>
                <?php endwhile; ?>
            </div>
        </div>

        <!-- Sidebar -->
        <div>

            <!-- Cart -->
            <div class="card">
                <div class="cart-title">
                    <img src="<?= BASE_URL ?>pages/customer/assets/images/cart.svg" alt="Cart"> Your Cart
                </div>

                <?php if (empty($cart)): ?>
                    <div id="empty-cart" style="text-align:center; padding:2rem 0; color:var(--text-muted);">
                        Add items to start an order
                    </div>
                <?php else: ?>
                    <div id="filled-cart">
                        <?php foreach ($cart as $item): ?>
                        <div class="cart-item">
                            <div>
                                <strong>
                                    <?= htmlspecialchars($item['brand']) ?>
                                    <?= htmlspecialchars($item['type']) ?>
                                    <?= number_format($item['capacity_kg'], 0) ?>kg
                                </strong><br>
                                <small>₱<?= number_format($item['price'], 2) ?>
                                    × <?= $item['qty'] ?></small>
                            </div>
                            <div style="font-weight:600; white-space:nowrap;">
                                ₱<?= number_format($item['price'] * $item['qty'], 2) ?>
                                <form method="POST" style="display:inline;">
                                    <input type="hidden" name="action"     value="remove">
                                    <input type="hidden" name="variant_id" value="<?= $item['variant_id'] ?>">
                                    <button type="submit" style="background:none; border:none; cursor:pointer;">⊗</button>
                                </form>
                            </div>
                        </div>
                        <?php endforeach; ?>

                        <div class="cart-total">
                            <span>Total</span>
                            <span>₱<?= number_format($cart_total, 2) ?></span>
                        </div>
                        <div style="font-size:0.8rem; color:var(--text-muted); margin-bottom:1rem;">
                            +<?= $points_earned ?> loyalty points
                        </div>
                        <a href="order_summary.php" class="btn">Checkout ➔</a>
                    </div>
                <?php endif; ?>
            </div>

            <!-- Loyalty status -->
            <div class="card">
                <div style="font-weight:700; margin-bottom:1rem;">YOUR LOYALTY STATUS</div>
                <div class="loyalty-points">
                    <span>
                        <img src="<?= BASE_URL ?>pages/customer/assets/images/badge.svg" alt="award">
                        <?= ucfirst($loyalty_tier) ?>
                    </span>
                    <span><?= number_format($loyalty_points) ?></span>
                </div>
                <?php if ($next_tier): ?>
                    <?php
                        // Progress within current tier band
                        $prev_threshold  = $current_index > 0
                            ? $tier_thresholds[$tier_order[$current_index - 1]]
                            : 0;
                        $band            = $next_threshold - $prev_threshold;
                        $earned_in_band  = $loyalty_points - $prev_threshold;
                        $pct             = min(100, max(0, round($earned_in_band / $band * 100)));
                    ?>
                    <div class="progress-bar">
                        <div class="progress-fill" style="width:<?= $pct ?>%;"></div>
                    </div>
                    <div style="font-size:0.8rem; color:var(--text-muted);">
                        <?= number_format($pts_to_next) ?> pts to <?= ucfirst($next_tier) ?>
                    </div>
                <?php else: ?>
                    <div style="font-size:0.8rem; color:var(--text-muted);">
                        You've reached the highest tier! 🎉
                    </div>
                <?php endif; ?>
            </div>

        </div><!-- /sidebar -->
    </div><!-- /layout-sidebar -->
</main>

<?php include 'templates/footer.php'; ?>