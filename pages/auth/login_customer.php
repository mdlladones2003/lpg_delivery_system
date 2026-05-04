<?php
    require_once(__DIR__ . "/../../config/config.php");

    // Redirect if already logged in
    if (isset($_SESSION['user_id'])) {
        header("Location: " . BASE_URL . "pages/customer/products.php");
        exit();
    }

    // POST: process login
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {

        $email    = trim($_POST['email']    ?? '');
        $password = trim($_POST['password'] ?? '');

        // Validation
        if (empty($email)) {
            $_SESSION['field_errors']['email'] = "Email is required.";
        }
        if (empty($password)) {
            $_SESSION['field_errors']['password'] = "Password is required.";
        }

        if (!empty($_SESSION['field_errors'])) {
            $_SESSION['old']['email'] = $email;
            header("Location: " . BASE_URL . "pages/auth/login_customer.php");
            exit();
        }

        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $_SESSION['field_errors']['email'] = "Invalid email format.";
            $_SESSION['old']['email'] = $email;
            header("Location: " . BASE_URL . "pages/auth/login_customer.php");
            exit();
        }

        // Fetch user + customer record
        $stmt = $conn->prepare("
            SELECT u.user_id,
                u.first_name,
                u.last_name,
                u.email,
                u.password_hash,
                u.status,
                u.role_type,
                c.customer_id,
                c.loyalty_tier,
                c.loyalty_points
            FROM   `USER` u
            INNER JOIN `CUSTOMER` c ON c.user_id = u.user_id
            WHERE  u.email     = ?
            AND  u.deleted_at IS NULL
            LIMIT 1
        ");

        if (!$stmt) {
            error_log("Prepare failed: " . $conn->error);
            $_SESSION['field_errors']['general'] = "Something went wrong. Please try again.";
            $_SESSION['old']['email'] = $email;
            header("Location: " . BASE_URL . "pages/auth/login_customer.php");
            exit();
        }

        $stmt->bind_param("s", $email);
        $stmt->execute();
        $user = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$user) {
            $_SESSION['field_errors']['email'] = "No account found with this email.";
            $_SESSION['old']['email'] = $email;
            header("Location: " . BASE_URL . "pages/auth/login_customer.php");
            exit();
        }

        if ($user['status'] === 'banned') {
            $_SESSION['field_errors']['general'] = "Your account has been banned. Please contact support.";
            $_SESSION['old']['email'] = $email;
            header("Location: " . BASE_URL . "pages/auth/login_customer.php");
            exit();
        }

        if ($user['status'] === 'inactive') {
            $_SESSION['field_errors']['general'] = "Your account is inactive. Please contact support.";
            $_SESSION['old']['email'] = $email;
            header("Location: " . BASE_URL . "pages/auth/login_customer.php");
            exit();
        }

        if (!password_verify($password, $user['password_hash'])) {
            $_SESSION['field_errors']['password'] = "Incorrect password.";
            $_SESSION['old']['email'] = $email;
            header("Location: " . BASE_URL . "pages/auth/login_customer.php");
            exit();
        }

        // Success — regenerate session and store data
        session_regenerate_id(true);

        $_SESSION['user_id']        = $user['user_id'];
        $_SESSION['customer_id']    = $user['customer_id'];
        $_SESSION['first_name']     = $user['first_name'];
        $_SESSION['last_name']      = $user['last_name'];
        $_SESSION['email']          = $user['email'];
        $_SESSION['role_type']      = $user['role_type'];
        $_SESSION['loyalty_tier']   = $user['loyalty_tier'];
        $_SESSION['loyalty_points'] = $user['loyalty_points'];

        header("Location: " . BASE_URL . "pages/customer/products.php");
        exit();
    }

    // GET: show form
    // Pull flash data ONLY when rendering the form (GET), not during POST processing
    $errors = $_SESSION['field_errors'] ?? [];
    $old    = $_SESSION['old']          ?? [];
    unset($_SESSION['field_errors'], $_SESSION['old']);

    include(BASE_PATH . "templates/header.php");
?>

<main class="login-section full-container">
    <div class="brand-heading">
        <h1>JMT<br>EXPRESS<br>LPG CENTER</h1>
    </div>

    <div class="login-card">

        <?php if (!empty($errors['general'])): ?>
            <div class="error-banner"><?= htmlspecialchars($errors['general']) ?></div>
        <?php endif; ?>

        <form action="" method="POST" class="login-form">

            <div class="input-group <?= !empty($errors['email']) ? 'has-error' : '' ?>">
                <label for="email">Email</label>
                <input type="email" id="email" name="email"
                       value="<?= htmlspecialchars($old['email'] ?? '') ?>">
                <?php if (!empty($errors['email'])): ?>
                    <span class="field-error"><?= htmlspecialchars($errors['email']) ?></span>
                <?php endif; ?>
            </div>

            <div class="input-group <?= !empty($errors['password']) ? 'has-error' : '' ?>">
                <label for="password">Password</label>
                <input type="password" id="password" name="password">
                <?php if (!empty($errors['password'])): ?>
                    <span class="field-error"><?= htmlspecialchars($errors['password']) ?></span>
                <?php endif; ?>
            </div>

            <div class="form-links">
                <a href="#" class="reset-link">Reset password</a>
                <p>No account? <a href="<?= BASE_URL ?>pages/auth/register_customer.php" class="create-link">Create one</a></p>
            </div>

            <button type="submit" class="btn-submit">Login</button>

        </form>
    </div>
</main>

<?php include BASE_PATH . 'templates/footer.php'; ?>