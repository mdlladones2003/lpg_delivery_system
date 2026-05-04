<?php
    require_once(__DIR__ . "/../../config/config.php");

    // Auth guard — redirect if not logged in as customer
    if (!isset($_SESSION['user_id']) || $_SESSION['role_type'] !== 'customer') {
        header("Location: " . BASE_URL . "pages/auth/login_customer.php");
        exit();
    }

    $customer_id = $_SESSION['customer_id'];
    $user_id     = $_SESSION['user_id'];

    // Handle Save Changes (profile update)
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'update_profile') {
        $first_name = trim($_POST['first_name'] ?? '');
        $last_name  = trim($_POST['last_name']  ?? '');
        $phone      = trim($_POST['phone']      ?? '');

        if (empty($first_name) || empty($last_name)) {
            $_SESSION['error'] = "First name and last name are required.";
        } else {
            $stmt = $conn->prepare("
                UPDATE `USER`
                SET first_name = ?, last_name = ?, phone = ?, updated_at = NOW()
                WHERE user_id = ?
            ");
            $stmt->bind_param("sssi", $first_name, $last_name, $phone, $user_id);

            if ($stmt->execute()) {
                // Update session
                $_SESSION['first_name'] = $first_name;
                $_SESSION['last_name']  = $last_name;
                $_SESSION['success']    = "Profile updated successfully.";
            } else {
                error_log("Profile update failed: " . $stmt->error);
                $_SESSION['error'] = "Failed to update profile. Please try again.";
            }
            $stmt->close();
        }

        header("Location: " . BASE_URL . "pages/customer/profile.php");
        exit();
    }

    // Handle Add Address
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'add_address') {
        $label    = trim($_POST['label']    ?? '');
        $street   = trim($_POST['street']   ?? '');
        $barangay = trim($_POST['barangay'] ?? '');
        $city     = trim($_POST['city']     ?? '');
        $province = trim($_POST['province'] ?? '');
        $zip_code = trim($_POST['zip_code'] ?? '');

        if (empty($street) || empty($barangay) || empty($city) || empty($province) || empty($zip_code)) {
            $_SESSION['error'] = "Please fill in all address fields.";
        } else {
            // Check if this is the first address — make it default
            $check = $conn->prepare("SELECT COUNT(*) AS cnt FROM `ADDRESS` WHERE customer_id = ? AND deleted_at IS NULL");
            $check->bind_param("i", $customer_id);
            $check->execute();
            $is_default = $check->get_result()->fetch_assoc()['cnt'] === 0 ? 1 : 0;
            $check->close();

            $stmt = $conn->prepare("
                INSERT INTO `ADDRESS` (customer_id, label, street, barangay, city, province, zip_code, is_default)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?)
            ");
            $stmt->bind_param("issssssi", $customer_id, $label, $street, $barangay, $city, $province, $zip_code, $is_default);

            if ($stmt->execute()) {
                $_SESSION['success'] = "Address added successfully.";
            } else {
                error_log("Add address failed: " . $stmt->error);
                $_SESSION['error'] = "Failed to add address. Please try again.";
            }
            $stmt->close();
        }

        header("Location: " . BASE_URL . "pages/customer/profile.php");
        exit();
    }

    // Handle Set Default Address
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'set_default') {
        $address_id = (int) ($_POST['address_id'] ?? 0);

        // Clear current default
        $conn->prepare("UPDATE `ADDRESS` SET is_default = 0 WHERE customer_id = ?");
        $stmt = $conn->prepare("UPDATE `ADDRESS` SET is_default = 0 WHERE customer_id = ?");
        $stmt->bind_param("i", $customer_id);
        $stmt->execute();
        $stmt->close();

        // Set new default (only if it belongs to this customer)
        $stmt = $conn->prepare("UPDATE `ADDRESS` SET is_default = 1 WHERE address_id = ? AND customer_id = ?");
        $stmt->bind_param("ii", $address_id, $customer_id);
        $stmt->execute();
        $stmt->close();

        $_SESSION['success'] = "Default address updated.";
        header("Location: " . BASE_URL . "pages/customer/profile.php");
        exit();
    }

    // Handle Delete Address
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'delete_address') {
        $address_id = (int) ($_POST['address_id'] ?? 0);

        $stmt = $conn->prepare("
            UPDATE `ADDRESS` SET deleted_at = NOW()
            WHERE address_id = ? AND customer_id = ?
        ");
        $stmt->bind_param("ii", $address_id, $customer_id);
        $stmt->execute();
        $stmt->close();

        $_SESSION['success'] = "Address removed.";
        header("Location: " . BASE_URL . "pages/customer/profile.php");
        exit();
    }

    // Fetch user + customer data
    $stmt = $conn->prepare("
        SELECT u.first_name, u.last_name, u.email, u.phone,
            c.loyalty_tier, c.loyalty_points
        FROM   `USER` u
        INNER JOIN `CUSTOMER` c ON c.user_id = u.user_id
        WHERE  u.user_id = ? AND u.deleted_at IS NULL
        LIMIT 1
    ");
    $stmt->bind_param("i", $user_id);
    $stmt->execute();
    $user = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$user) {
        session_destroy();
        header("Location: " . BASE_URL . "pages/auth/login_customer.php");
        exit();
    }

    // Fetch addresses
    $stmt = $conn->prepare("
        SELECT address_id, label, street, barangay, city, province, zip_code, is_default
        FROM   `ADDRESS`
        WHERE  customer_id = ? AND deleted_at IS NULL
        ORDER BY is_default DESC, address_id ASC
    ");
    $stmt->bind_param("i", $customer_id);
    $stmt->execute();
    $addresses = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    // Loyalty progress calculation
    $tier_thresholds = [
        'bronze'   => ['next' => 'Silver',   'current_min' => 0,    'next_min' => 500],
        'silver'   => ['next' => 'Gold',     'current_min' => 500,  'next_min' => 1500],
        'gold'     => ['next' => 'Platinum', 'current_min' => 1500, 'next_min' => 2000],
        'platinum' => ['next' => null,       'current_min' => 2000, 'next_min' => 2000],
    ];
    $tier        = strtolower($user['loyalty_tier']);
    $tier_info   = $tier_thresholds[$tier] ?? $tier_thresholds['bronze'];
    $points      = (int) $user['loyalty_points'];
    $pts_to_next = $tier_info['next'] ? max(0, $tier_info['next_min'] - $points) : 0;
    $progress    = $tier_info['next']
        ? min(100, round((($points - $tier_info['current_min']) / ($tier_info['next_min'] - $tier_info['current_min'])) * 100))
        : 100;

    // Display helpers
    $first_name = htmlspecialchars($user['first_name']);
    $last_name  = htmlspecialchars($user['last_name']);
    $initials   = strtoupper(substr($user['first_name'], 0, 1) . substr($user['last_name'], 0, 1));

    include(BASE_PATH . "pages/customer/templates/header.php");
?>

<main class="container">
    <div class="layout-sidebar">

        <!-- LEFT COLUMN -->
        <div>

            <!-- Flash messages -->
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

            <!-- Profile Information -->
            <div class="card">
                <h3 style="color: var(--primary-color); margin-bottom: 1.5rem; font-size: 1.5rem;">Profile Information</h3>
                <form method="POST" action="">
                    <input type="hidden" name="action" value="update_profile">
                    <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 1rem;">
                        <div class="form-group">
                            <label>FIRST NAME</label>
                            <input type="text" name="first_name" class="form-control"
                                   value="<?= $first_name ?>">
                        </div>
                        <div class="form-group">
                            <label>LAST NAME</label>
                            <input type="text" name="last_name" class="form-control"
                                   value="<?= $last_name ?>">
                        </div>
                        <div class="form-group">
                            <label>EMAIL</label>
                            <!-- Email is read-only; changing email needs its own verified flow -->
                            <input type="email" class="form-control"
                                   value="<?= htmlspecialchars($user['email']) ?>" disabled>
                        </div>
                        <div class="form-group">
                            <label>PHONE</label>
                            <input type="text" name="phone" class="form-control"
                                   value="<?= htmlspecialchars($user['phone'] ?? '') ?>">
                        </div>
                    </div>
                    <div style="text-align: right; margin-top: 1rem;">
                        <button type="submit" class="btn" style="width: auto; border-radius: 12px;">Save Changes</button>
                    </div>
                </form>
            </div>

            <!-- Saved Addresses -->
            <div class="card">
                <h3 style="color: var(--primary-color); margin-bottom: 1.5rem; font-size: 1.5rem;">Saved Addresses</h3>

                <?php if (empty($addresses)): ?>
                    <p style="color: var(--text-muted); margin-bottom: 1rem;">No saved addresses yet.</p>
                <?php else: ?>
                    <?php foreach ($addresses as $addr): ?>
                        <div style="border: 1px solid var(--primary-color); padding: 1rem; border-radius: 8px;
                                    display: flex; justify-content: space-between; align-items: center;
                                    margin-bottom: 1rem; background: white;">
                            <div>
                                <strong><?= htmlspecialchars($addr['label'] ?: 'Address') ?></strong><br>
                                <?= htmlspecialchars("{$addr['street']}, {$addr['barangay']}, {$addr['city']}, {$addr['province']} {$addr['zip_code']}") ?>
                            </div>
                            <div style="display: flex; gap: 8px; align-items: center; flex-wrap: wrap;">
                                <?php if ($addr['is_default']): ?>
                                    <span class="badge badge-light">Default</span>
                                <?php else: ?>
                                    <!-- Set as default -->
                                    <form method="POST" action="" style="margin:0;">
                                        <input type="hidden" name="action" value="set_default">
                                        <input type="hidden" name="address_id" value="<?= $addr['address_id'] ?>">
                                        <button type="submit"
                                                style="background:white; border:1px solid var(--border-color);
                                                       padding:0.25rem 0.75rem; border-radius:20px; cursor:pointer; font-size:0.8rem;">
                                            Set Default
                                        </button>
                                    </form>
                                <?php endif; ?>

                                <!-- Delete -->
                                <form method="POST" action="" style="margin:0;"
                                      onsubmit="return confirm('Remove this address?');">
                                    <input type="hidden" name="action" value="delete_address">
                                    <input type="hidden" name="address_id" value="<?= $addr['address_id'] ?>">
                                    <button type="submit"
                                            style="background:white; border:1px solid #dc3545; color:#dc3545;
                                                   padding:0.25rem 0.75rem; border-radius:20px; cursor:pointer; font-size:0.8rem;">
                                        Remove
                                    </button>
                                </form>
                            </div>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>

                <!-- Add Address Form (toggle) -->
                <div style="text-align: right; margin-bottom: 1rem;">
                    <button type="button" class="btn" style="width: auto; border-radius: 12px;"
                            onclick="document.getElementById('add-address-form').style.display =
                                     document.getElementById('add-address-form').style.display === 'none' ? 'block' : 'none';">
                        + Add Address
                    </button>
                </div>

                <div id="add-address-form" style="display: none;">
                    <form method="POST" action="">
                        <input type="hidden" name="action" value="add_address">
                        <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 0.75rem;">
                            <div class="form-group" style="grid-column: span 2;">
                                <label>LABEL (e.g. Home, Work)</label>
                                <input type="text" name="label" class="form-control" placeholder="Home">
                            </div>
                            <div class="form-group" style="grid-column: span 2;">
                                <label>STREET</label>
                                <input type="text" name="street" class="form-control" required>
                            </div>
                            <div class="form-group">
                                <label>BARANGAY</label>
                                <input type="text" name="barangay" class="form-control" required>
                            </div>
                            <div class="form-group">
                                <label>CITY</label>
                                <input type="text" name="city" class="form-control" required>
                            </div>
                            <div class="form-group">
                                <label>PROVINCE</label>
                                <input type="text" name="province" class="form-control" required>
                            </div>
                            <div class="form-group">
                                <label>ZIP CODE</label>
                                <input type="text" name="zip_code" class="form-control" required>
                            </div>
                        </div>
                        <div style="text-align: right; margin-top: 0.5rem;">
                            <button type="submit" class="btn" style="width: auto; border-radius: 12px;">Save Address</button>
                        </div>
                    </form>
                </div>
            </div>

        </div><!-- end left column -->

        <!-- RIGHT COLUMN -->
        <div>

            <!-- Avatar + Name -->
            <div class="card" style="text-align: center; padding: 2rem;">
                <div class="profile-avatar"
                     style="width: 80px; height: 80px; font-size: 2rem; margin: 0 auto 1rem;
                            display:flex; align-items:center; justify-content:center;
                            background: var(--primary-color); color: white; border-radius: 50%;">
                    <?= htmlspecialchars($initials) ?>
                </div>
                <h2 style="color: var(--primary-color); margin-bottom: 0.5rem;">
                    <?= $first_name . ' ' . $last_name ?>
                </h2>
                <span class="badge badge-light" style="font-size: 0.9rem; padding: 0.25rem 2rem; text-transform: capitalize;">
                    <?= htmlspecialchars($user['loyalty_tier']) ?>
                </span>
            </div>

            <!-- Loyalty Points -->
            <div class="card">
                <div style="font-weight: 700; margin-bottom: 1rem;">LOYALTY POINTS</div>
                <div style="text-align: center; margin-bottom: 1rem;">
                    <div style="font-size: 2.5rem; font-weight: 700; color: var(--primary-color);">
                        <?= number_format($points) ?>
                    </div>
                    <div style="font-size: 0.8rem; color: var(--text-muted);">points available</div>
                </div>
                <div class="progress-bar" style="background: #e9ecef; border-radius: 8px; height: 10px; overflow: hidden;">
                    <div class="progress-fill"
                         style="width: <?= $progress ?>%; height: 100%; background: var(--primary-color); border-radius: 8px; transition: width 0.4s ease;">
                    </div>
                </div>
                <div style="font-size: 0.8rem; color: var(--text-muted); text-align: center; margin-top: 0.5rem;">
                    <?php if ($tier_info['next']): ?>
                        <?= number_format($pts_to_next) ?> pts to <?= $tier_info['next'] ?>
                    <?php else: ?>
                        Maximum tier reached 🎉
                    <?php endif; ?>
                </div>
            </div>

        </div><!-- end right column -->

    </div>
</main>

<?php include 'templates/footer.php'; ?>