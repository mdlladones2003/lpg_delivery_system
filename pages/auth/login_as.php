<?php
    require_once(__DIR__ . "/../../config/config.php");
    include(BASE_PATH . "templates/header.php");
?>

<link rel="stylesheet" href="../../assets/css/style.css">

<main class="login-section full-container">
    
    <div class="brand-heading">
        <h1>JMT<br>EXPRESS<br>LPG CENTER</h1>
    </div>

    <div class="login-card">
        <h2>Login as</h2>
        <div class="login-options">
            <a href="<?= BASE_URL ?>pages/auth/login_employee.php" class="btn-login-option">Employee</a>
            <a href="<?= BASE_URL ?>pages/auth/login_customer.php" class="btn-login-option">Customer</a>
            <a href="<?= BASE_URL ?>pages/auth/login_admin.php" class="btn-login-option">Admin</a>
        </div>
    </div>

</main>

<?php include '../../templates/footer.php'; ?>