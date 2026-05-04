<?php
    require_once(__DIR__ . "/../../config/config.php");

    // Start session only if one isn't already active
    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }

    $errors  = $_SESSION['register_errors'] ?? [];
    $old     = $_SESSION['register_old']    ?? [];
    $success = $_SESSION['register_success'] ?? '';
    unset($_SESSION['register_errors'], $_SESSION['register_old'], $_SESSION['register_success']);

    // Only run logic on POST — fall through to the form on GET
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {

        // 1. Collect & sanitize input
        $first_name = trim($_POST['first_name'] ?? '');
        $last_name  = trim($_POST['last_name']  ?? '');
        $phone      = trim($_POST['phone']      ?? '');
        $email      = trim($_POST['email']      ?? '');
        $password   = $_POST['password']        ?? '';

        // 2. Validation — keyed by field name for inline display
        if (empty($first_name))
            $errors['first_name'] = "First name is required.";

        if (empty($last_name))
            $errors['last_name'] = "Last name is required.";

        if (empty($phone))
            $errors['phone'] = "Phone number is required.";
        elseif (!preg_match('/^[0-9+\-\s]{7,20}$/', $phone))
            $errors['phone'] = "Invalid phone number format.";

        if (empty($email))
            $errors['email'] = "Email is required.";
        elseif (!filter_var($email, FILTER_VALIDATE_EMAIL))
            $errors['email'] = "Invalid email address.";

        if (strlen($password) < 8)
            $errors['password'] = "Password must be at least 8 characters.";

        // Keep old values so the form can repopulate on error
        $old = compact('first_name', 'last_name', 'phone', 'email');

        if (empty($errors)) {

            // 3. Database connection
            if (!isset($conn) || $conn->connect_error) {
                die("Database connection failed. Please check config.php.");
            }

            // 4. Check for duplicate email
            $stmt = $conn->prepare("SELECT user_id FROM `USER` WHERE email = ? LIMIT 1");
            $stmt->bind_param("s", $email);
            $stmt->execute();
            $stmt->store_result();

            if ($stmt->num_rows > 0) {
                $errors['email'] = "An account with that email already exists.";
            }
            $stmt->close();

            // 5. Insert if no errors
            if (empty($errors)) {
                $password_hash = password_hash($password, PASSWORD_BCRYPT);
                $conn->begin_transaction();

                try {
                    $stmt = $conn->prepare("
                        INSERT INTO `USER` (first_name, last_name, email, password_hash, phone, role_type)
                        VALUES (?, ?, ?, ?, ?, 'customer')
                    ");
                    $stmt->bind_param("sssss", $first_name, $last_name, $email, $password_hash, $phone);
                    $stmt->execute();
                    $user_id = $conn->insert_id;
                    $stmt->close();

                    $stmt = $conn->prepare("INSERT INTO `CUSTOMER` (user_id) VALUES (?)");
                    $stmt->bind_param("i", $user_id);
                    $stmt->execute();
                    $stmt->close();

                    $conn->commit();

                    // 6. Success — redirect to login
                    $_SESSION['register_success'] = "Account created! You can now sign in.";
                    header("Location: " . BASE_URL . "pages/auth/login_customer.php");
                    exit;

                } catch (Exception $e) {
                    $conn->rollback();
                    $errors['general'] = "Registration failed. Please try again.";
                }
            }
        }
    }

    include(BASE_PATH . "templates/header.php");
?>

<main class="login-section full-container">
    
    <div class="brand-heading">
        <h1>JMT<br>EXPRESS<br>LPG CENTER</h1>
    </div>

    <div class="login-card">

        <?php if ($success): ?>
            <div class="alert alert-success">
                <p><?= htmlspecialchars($success) ?></p>
            </div>
        <?php endif; ?>

        <?php if (!empty($errors['general'])): ?>
            <div class="alert alert-error">
                <p><?= htmlspecialchars($errors['general']) ?></p>
            </div>
        <?php endif; ?>

        <form action="" method="POST" class="login-form">
            
            <div class="input-group">
                <label for="first_name">First name</label>
                <input type="text" id="first_name" name="first_name"
                       class="<?= isset($errors['first_name']) ? 'input-error' : '' ?>"
                       value="<?= htmlspecialchars($old['first_name'] ?? '') ?>">
                <?php if (isset($errors['first_name'])): ?>
                    <span class="field-error"><?= htmlspecialchars($errors['first_name']) ?></span>
                <?php endif; ?>
            </div>

            <div class="input-group">
                <label for="last_name">Last name</label>
                <input type="text" id="last_name" name="last_name"
                       class="<?= isset($errors['last_name']) ? 'input-error' : '' ?>"
                       value="<?= htmlspecialchars($old['last_name'] ?? '') ?>">
                <?php if (isset($errors['last_name'])): ?>
                    <span class="field-error"><?= htmlspecialchars($errors['last_name']) ?></span>
                <?php endif; ?>
            </div>

            <div class="input-group">
                <label for="phone">Phone</label>
                <input type="text" id="phone" name="phone"
                       class="<?= isset($errors['phone']) ? 'input-error' : '' ?>"
                       value="<?= htmlspecialchars($old['phone'] ?? '') ?>">
                <?php if (isset($errors['phone'])): ?>
                    <span class="field-error"><?= htmlspecialchars($errors['phone']) ?></span>
                <?php endif; ?>
            </div>

            <div class="input-group">
                <label for="email">Email</label>
                <input type="email" id="email" name="email"
                       class="<?= isset($errors['email']) ? 'input-error' : '' ?>"
                       value="<?= htmlspecialchars($old['email'] ?? '') ?>">
                <?php if (isset($errors['email'])): ?>
                    <span class="field-error"><?= htmlspecialchars($errors['email']) ?></span>
                <?php endif; ?>
            </div>

            <div class="input-group">
                <label for="password">Password</label>
                <input type="password" id="password" name="password"
                       class="<?= isset($errors['password']) ? 'input-error' : '' ?>">
                <?php if (isset($errors['password'])): ?>
                    <span class="field-error"><?= htmlspecialchars($errors['password']) ?></span>
                <?php endif; ?>
            </div>

            <div class="form-links">
                <p>Already have an account? <a href="<?= BASE_URL ?>pages/auth/login_customer.php" class="create-link">Sign in</a></p>
            </div>

            <button type="submit" class="btn-submit">Register account</button>
            
        </form>
    </div>

</main>

<?php include BASE_PATH . 'templates/footer.php'; ?>