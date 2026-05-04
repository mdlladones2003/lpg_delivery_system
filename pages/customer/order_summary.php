<?php
    require_once(__DIR__ . "/../../config/config.php");

    // Auth guard
    if (!isset($_SESSION['user_id']) || $_SESSION['role_type'] !== 'customer') {
        header("Location: " . BASE_URL . "pages/auth/login_customer.php");
        exit();
    }

    $customer_id = (int) $_SESSION['customer_id'];
    $user_id     = (int) $_SESSION['user_id'];

    // Guard: empty cart
    if (empty($_SESSION['cart'])) {
        header("Location: " . BASE_URL . "pages/customer/products.php");
        exit();
    }

    $cart = $_SESSION['cart'];

    // Fetch default address
    $stmt = $conn->prepare("
        SELECT address_id, label, street, barangay, city, province, zip_code
        FROM   `ADDRESS`
        WHERE  customer_id = ?
        AND    is_default  = 1
        AND    deleted_at  IS NULL
        LIMIT 1
    ");
    $stmt->bind_param('i', $customer_id);
    $stmt->execute();
    $address = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$address) {
        $_SESSION['error'] = "Please add a delivery address before checking out.";
        header("Location: " . BASE_URL . "pages/customer/profile.php");
        exit();
    }

    // Re-validate cart items against live DB stock
    $variant_ids  = array_keys($cart);
    $placeholders = implode(',', array_fill(0, count($variant_ids), '?'));
    $types        = str_repeat('i', count($variant_ids));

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
        WHERE  v.variant_id IN ($placeholders)
        AND    v.is_active   = 1
        AND    v.deleted_at  IS NULL
        GROUP  BY v.variant_id
    ");
    $stmt->bind_param($types, ...$variant_ids);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    $live_variants = [];
    foreach ($rows as $row) {
        $live_variants[$row['variant_id']] = $row;
    }

    // Sync prices from DB and check stock
    $stock_errors = [];
    foreach ($cart as $vid => $item) {
        if (!isset($live_variants[$vid])) {
            $stock_errors[] = "{$item['brand']} {$item['type']} is no longer available.";
            unset($_SESSION['cart'][$vid]);
            continue;
        }
        $live = $live_variants[$vid];
        if ($item['qty'] > (int) $live['stock']) {
            $stock_errors[] = "{$live['brand']} {$live['type']} only has {$live['stock']} unit(s) left.";
            $_SESSION['cart'][$vid]['qty']   = (int) $live['stock'];
            $_SESSION['cart'][$vid]['stock'] = (int) $live['stock'];
        }
        // Always use live price (prevents price manipulation)
        $_SESSION['cart'][$vid]['price'] = $live['price'];
    }

    if (!empty($stock_errors)) {
        $_SESSION['error'] = implode(' ', $stock_errors) . " Your cart has been updated.";
        header("Location: " . BASE_URL . "pages/customer/order_summary.php");
        exit();
    }

    // Refresh cart after validation
    $cart = $_SESSION['cart'];

    // Cart totals
    $cart_total    = 0.0;
    foreach ($cart as $item) {
        $cart_total += $item['price'] * $item['qty'];
    }
    $points_earned = (int) floor($cart_total / 10);

    // Handle POST: place order
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'place_order') {
        $payment_method = $_POST['payment_method'] ?? 'cod';
        $gcash_ref      = trim($_POST['gcash_reference'] ?? '');

        if ($payment_method === 'gcash' && empty($gcash_ref)) {
            $_SESSION['error'] = "Please enter your GCash reference number.";
            header("Location: " . BASE_URL . "pages/customer/order_summary.php");
            exit();
        }

        $conn->begin_transaction();

        try {
            // 1. Find an available driver FIRST so we can set assigned_to
            //    on the ORDER row at insert time (no second UPDATE needed)
            $stmt = $conn->prepare("
                SELECT e.employee_id
                FROM   `EMPLOYEE` e
                JOIN   `USER`     u ON u.user_id = e.user_id
                WHERE  LOWER(e.position)    = 'driver'
                AND    e.employment_status  = 'active'
                AND    e.deleted_at         IS NULL
                AND    u.status             = 'active'
                AND    u.deleted_at         IS NULL
                ORDER  BY RAND()
                LIMIT  1
            ");
            $stmt->execute();
            $driver = $stmt->get_result()->fetch_assoc();
            $stmt->close();

            if (!$driver) {
                throw new Exception("No available driver at the moment. Please try again later.");
            }

            $driver_id = (int) $driver['employee_id'];

            // Step 2 — change 'pending' to 'out_for_delivery'
            $stmt = $conn->prepare("
                INSERT INTO `ORDER`
                    (customer_id, delivery_address_id, assigned_to, status, priority, total_amount, order_date)
                VALUES
                    (?, ?, ?, 'out_for_delivery', 'normal', ?, NOW())
            ");

            $stmt->bind_param('iiid', $customer_id, $address['address_id'], $driver_id, $cart_total);
            $stmt->execute();
            $order_id = $conn->insert_id;
            $stmt->close();

            // Step 3 — update the history note
            $stmt = $conn->prepare("
                INSERT INTO `ORDER_STATUS_HISTORY`
                    (order_id, changed_by, customer_id, assigned_to, status, notes)
                VALUES
                    (?, NULL, ?, ?, 'out_for_delivery', 'Order placed by customer — dispatched to driver')
            ");
            $stmt->bind_param('iii', $order_id, $customer_id, $driver_id);
            $stmt->execute();
            $stmt->close();

            // 4. Insert ORDER_ITEMs + assign inventory units
            $insertItem = $conn->prepare("
                INSERT INTO `ORDER_ITEM`
                    (order_id, product_id, variant_id, inventory_id, quantity, unit_price, subtotal, item_type)
                VALUES
                    (?, ?, ?, ?, ?, ?, ?, 'lpg_cylinder')
            ");

            $assignInv = $conn->prepare("
                UPDATE `LPG_INVENTORY`
                SET    status     = 'assigned',
                    updated_at = NOW()
                WHERE  lpg_inventory_id = ?
            ");

            foreach ($cart as $item) {
                $vid      = (int)   $item['variant_id'];
                $qty      = (int)   $item['qty'];
                $price    = (float) $item['price'];
                $subtotal = $price * $qty;

                // Pick $qty available+good units for this variant
                $pickStmt = $conn->prepare("
                    SELECT lpg_inventory_id
                    FROM   `LPG_INVENTORY`
                    WHERE  lpg_variant_id = ?
                    AND    status         = 'available'
                    AND    `condition`      = 'good'
                    AND    deleted_at     IS NULL
                    LIMIT  ?
                ");
                $pickStmt->bind_param('ii', $vid, $qty);
                $pickStmt->execute();
                $units = $pickStmt->get_result()->fetch_all(MYSQLI_ASSOC);
                $pickStmt->close();

                if (count($units) < $qty) {
                    throw new Exception("Not enough stock for one of your items. Please review your cart.");
                }

                foreach ($units as $unit) {
                    $inv_id   = (int) $unit['lpg_inventory_id'];
                    $qty_one  = 1;

                    // Insert one ORDER_ITEM row per cylinder unit
                    $insertItem->bind_param('iiiiidd',
                        $order_id, $vid, $vid, $inv_id, $qty_one, $price, $price
                    );
                    $insertItem->execute();

                    // Mark cylinder as assigned
                    $assignInv->bind_param('i', $inv_id);
                    $assignInv->execute();
                }
            }

            $insertItem->close();
            $assignInv->close();

            // 5. Insert PAYMENT record
            $stmt = $conn->prepare("
                INSERT INTO `PAYMENT` (order_id, status, payment_method)
                VALUES (?, 'pending', ?)
            ");
            $stmt->bind_param('is', $order_id, $payment_method);
            $stmt->execute();
            $payment_id = $conn->insert_id;
            $stmt->close();

            // 6. Insert PAYMENT_HISTORY
            $stmt = $conn->prepare("
                INSERT INTO `PAYMENT_HISTORY` (payment_id, status, payment_method_type)
                VALUES (?, 'pending', ?)
            ");
            $stmt->bind_param('is', $payment_id, $payment_method);
            $stmt->execute();
            $stmt->close();

            // 7. Insert payment subtype
            if ($payment_method === 'gcash') {
                $stmt = $conn->prepare("
                    INSERT INTO `GCASH` (payment_id, amount, reference_number)
                    VALUES (?, ?, ?)
                ");
                $stmt->bind_param('ids', $payment_id, $cart_total, $gcash_ref);
                $stmt->execute();
                $stmt->close();
            } else {
                // COD — driver collects, so collected_by_id = assigned driver
                $stmt = $conn->prepare("
                    INSERT INTO `CASH_ON_DELIVERY` (payment_id, amount, collected_by_id)
                    VALUES (?, ?, ?)
                ");
                $stmt->bind_param('idi', $payment_id, $cart_total, $driver_id);
                $stmt->execute();
                $stmt->close();
            }

            // 8. Update customer loyalty points
            $stmt = $conn->prepare("
                UPDATE `CUSTOMER`
                SET    loyalty_points = loyalty_points + ?
                WHERE  customer_id    = ?
            ");
            $stmt->bind_param('ii', $points_earned, $customer_id);
            $stmt->execute();
            $stmt->close();

            $_SESSION['loyalty_points'] = ($_SESSION['loyalty_points'] ?? 0) + $points_earned;

            $conn->commit();
            unset($_SESSION['cart']);

            $_SESSION['order_success'] = [
                'order_id'      => $order_id,
                'total'         => $cart_total,
                'points_earned' => $points_earned,
                'payment'       => $payment_method,
            ];

            header("Location: " . BASE_URL . "pages/customer/order_success.php");
            exit();

        } catch (Exception $e) {
            $conn->rollback();
            error_log("Checkout error: " . $e->getMessage());
            $_SESSION['error'] = $e->getMessage();
            header("Location: " . BASE_URL . "pages/customer/order_summary.php");
            exit();
        }
    }

    include(BASE_PATH . "pages/customer/templates/header.php");
?>

<main class="container">

    <?php if (!empty($_SESSION['error'])): ?>
        <div style="margin-bottom:1rem; padding:0.75rem 1rem; background:#f8d7da; color:#721c24; border-radius:8px;">
            <?= htmlspecialchars($_SESSION['error']) ?>
        </div>
        <?php unset($_SESSION['error']); ?>
    <?php endif; ?>

    <form method="POST" id="checkout-form">
        <input type="hidden" name="action"          value="place_order">
        <input type="hidden" name="payment_method"  id="payment_method_input" value="cod">
        <input type="hidden" name="gcash_reference" id="gcash_reference_input" value="">

        <div class="layout-sidebar">

            <!-- LEFT COLUMN -->
            <div>

                <!-- Delivery Address -->
                <div class="card">
                    <h3 style="color:var(--primary-color); margin-bottom:1rem; font-size:1.5rem;">Delivery Address</h3>
                    <div style="border:1px solid var(--primary-color); padding:1rem; border-radius:8px;
                                display:flex; justify-content:space-between; align-items:center; background:white;">
                        <div>
                            <strong><?= htmlspecialchars($address['label'] ?: 'Address') ?></strong><br>
                            <?= htmlspecialchars(
                                "{$address['street']}, {$address['barangay']}, {$address['city']}, {$address['province']} {$address['zip_code']}"
                            ) ?>
                        </div>
                        <span class="badge" style="background-color:var(--primary-color);">Default</span>
                    </div>
                </div>

                <!-- Payment Method -->
                <div class="card">
                    <h3 style="color:var(--primary-color); margin-bottom:1rem; font-size:1.5rem;">Payment Method</h3>

                    <label id="box-cod"
                           style="border:1px solid var(--primary-color); background:white; padding:1rem;
                                  border-radius:12px; margin-bottom:0.5rem; display:flex;
                                  align-items:center; gap:10px; cursor:pointer;">
                        <input type="radio" name="payment" value="cod" checked
                               onchange="updatePaymentHighlight()">
                        <strong>Cash on Delivery</strong>
                    </label>

                    <label id="box-gcash"
                           style="border:1px solid transparent; background:white; padding:1rem;
                                  border-radius:12px; display:flex; flex-direction:column;
                                  gap:10px; cursor:pointer;">
                        <div style="display:flex; align-items:center; gap:10px;">
                            <input type="radio" name="payment" value="gcash"
                                   onchange="updatePaymentHighlight()">
                            <strong>GCash</strong>
                        </div>
                        <div id="gcash-fields" style="display:none; padding-left:1.5rem;">
                            <label style="font-size:0.85rem; color:var(--text-muted); display:block; margin-bottom:4px;">
                                GCash Reference Number
                            </label>
                            <input type="text" id="gcash_ref_visible"
                                   placeholder="e.g. 1234567890"
                                   style="width:100%; padding:0.5rem 0.75rem; border:1px solid var(--border-color);
                                          border-radius:8px; font-size:0.95rem; box-sizing:border-box;"
                                   oninput="document.getElementById('gcash_reference_input').value = this.value">
                            <div style="font-size:0.75rem; color:var(--text-muted); margin-top:4px;">
                                Send payment to: <strong>09XX-XXX-XXXX</strong> (JMT Express LPG)
                            </div>
                        </div>
                    </label>
                </div>

            </div><!-- /left -->

            <!-- RIGHT COLUMN -->
            <div>
                <div class="card">
                    <h3 style="color:var(--primary-color); margin-bottom:1.5rem; font-size:1.5rem;">Confirm Summary</h3>

                    <?php foreach ($cart as $item): ?>
                    <div class="cart-item">
                        <div>
                            <strong>
                                <?= htmlspecialchars($item['brand']) ?>
                                <?= htmlspecialchars($item['type']) ?>
                                <?= number_format($item['capacity_kg'], 0) ?>kg
                            </strong><br>
                            <small>₱<?= number_format($item['price'], 2) ?> × <?= (int) $item['qty'] ?></small>
                        </div>
                        <div style="font-weight:600;">
                            ₱<?= number_format($item['price'] * $item['qty'], 2) ?>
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

                    <button type="submit" class="btn" id="confirm-btn">Confirm Order</button>

                    <div style="text-align:center; font-size:0.75rem; color:var(--text-muted); margin-top:1rem;">
                        By placing your order you agree to our terms and delivery policy.
                    </div>
                </div>
            </div><!-- /right -->

        </div><!-- /layout-sidebar -->
    </form>
</main>

<script>
    function updatePaymentHighlight() {
        const codBox      = document.getElementById('box-cod');
        const gcashBox    = document.getElementById('box-gcash');
        const gcashFields = document.getElementById('gcash-fields');
        const selected    = document.querySelector('input[name="payment"]:checked').value;

        document.getElementById('payment_method_input').value = selected;

        if (selected === 'cod') {
            codBox.style.border   = '1px solid var(--primary-color)';
            gcashBox.style.border = '1px solid transparent';
            gcashFields.style.display = 'none';
            document.getElementById('gcash_reference_input').value = '';
            document.getElementById('gcash_ref_visible').value     = '';
        } else {
            gcashBox.style.border = '1px solid var(--primary-color)';
            codBox.style.border   = '1px solid transparent';
            gcashFields.style.display = 'block';
        }
    }

    document.getElementById('checkout-form').addEventListener('submit', function (e) {
        const method = document.getElementById('payment_method_input').value;
        const ref    = document.getElementById('gcash_ref_visible').value.trim();
        if (method === 'gcash' && ref === '') {
            e.preventDefault();
            alert('Please enter your GCash reference number.');
            document.getElementById('gcash_ref_visible').focus();
        }
    });
</script>

<?php include 'templates/footer.php'; ?>