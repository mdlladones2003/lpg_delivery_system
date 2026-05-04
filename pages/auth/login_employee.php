<?php
    require_once(__DIR__ . "/../../config/config.php");

    // Redirect if already logged in
    if (isset($_SESSION['user_id']) && $_SESSION['role_type'] === 'employee') {
        header("Location: " . BASE_URL . "pages/employee/dashboard.php");
        exit();
    }

    // POST: process login
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {

        $email    = trim($_POST['email']    ?? '');
        $password = trim($_POST['password'] ?? '');

        if (empty($email)) {
            $_SESSION['field_errors']['email'] = "Email is required.";
        }
        if (empty($password)) {
            $_SESSION['field_errors']['password'] = "Password is required.";
        }
        if (!empty($_SESSION['field_errors'])) {
            $_SESSION['old']['email'] = $email;
            header("Location: " . BASE_URL . "pages/auth/login_employee.php");
            exit();
        }

        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $_SESSION['field_errors']['email'] = "Invalid email format.";
            $_SESSION['old']['email'] = $email;
            header("Location: " . BASE_URL . "pages/auth/login_employee.php");
            exit();
        }

        $stmt = $conn->prepare("
            SELECT u.user_id,
                   u.first_name,
                   u.last_name,
                   u.email,
                   u.password_hash,
                   u.status,
                   u.role_type,
                   e.employee_id,
                   e.position
            FROM   `USER` u
            INNER JOIN `EMPLOYEE` e ON e.user_id = u.user_id
            WHERE  u.email      = ?
              AND  u.deleted_at IS NULL
            LIMIT 1
        ");

        if (!$stmt) {
            error_log("Prepare failed: " . $conn->error);
            $_SESSION['field_errors']['general'] = "Something went wrong. Please try again.";
            $_SESSION['old']['email'] = $email;
            header("Location: " . BASE_URL . "pages/auth/login_employee.php");
            exit();
        }

        $stmt->bind_param("s", $email);
        $stmt->execute();
        $result = $stmt->get_result();

        if ($result->num_rows === 0) {
            $_SESSION['field_errors']['general'] = "Invalid email or password.";
            $_SESSION['old']['email'] = $email;
            header("Location: " . BASE_URL . "pages/auth/login_employee.php");
            exit();
        }

        $user = $result->fetch_assoc();

        if (!password_verify($password, $user['password_hash'])) {
            $_SESSION['field_errors']['general'] = "Invalid email or password.";
            $_SESSION['old']['email'] = $email;
            header("Location: " . BASE_URL . "pages/auth/login_employee.php");
            exit();
        }

        // Check account is active
        if ($user['status'] !== 'active') {
            $_SESSION['field_errors']['general'] = "Your account has been deactivated. Please contact your administrator.";
            $_SESSION['old']['email'] = $email;
            header("Location: " . BASE_URL . "pages/auth/login_employee.php");
            exit();
        }

        // Check role is actually employee
        if ($user['role_type'] !== 'employee') {
            $_SESSION['field_errors']['general'] = "This account is not registered as an employee.";
            $_SESSION['old']['email'] = $email;
            header("Location: " . BASE_URL . "pages/auth/login_employee.php");
            exit();
        }

        session_regenerate_id(true);

        $_SESSION['user_id']     = $user['user_id'];
        $_SESSION['employee_id'] = $user['employee_id'];
        $_SESSION['first_name']  = $user['first_name'];
        $_SESSION['last_name']   = $user['last_name'];
        $_SESSION['email']       = $user['email'];
        $_SESSION['role_type']   = $user['role_type'];
        $_SESSION['position']    = $user['position'];

        header("Location: " . BASE_URL . "pages/employee/dashboard.php");
        exit();
    }

    // GET: pull flash data and render the form
    $errors = $_SESSION['field_errors'] ?? [];
    $old    = $_SESSION['old']          ?? [];
    unset($_SESSION['field_errors'], $_SESSION['old']);

    include(BASE_PATH . "templates/header.php");
?>

<link rel="stylesheet" href="../../assets/css/style.css">

<main class="login-section full-container">
    <div class="brand-heading">
        <h1>JMT<br>EXPRESS<br>LPG CENTER</h1>
    </div>

    <div class="login-card">
        <h2>Employee Login</h2>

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

            <button type="submit" class="btn-submit" style="margin-top: 10px;">Login</button>

        </form>

        <p style="margin-top:14px;text-align:center;font-size:0.85rem;">
            <a href="<?= BASE_URL ?>pages/auth/login_as.php">← Back to login options</a>
        </p>
    </div>
</main>

<?php include(BASE_PATH . "templates/footer.php"); ?>