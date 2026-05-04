<?php
    // Guard: redirect to login if not logged in
    if (!isset($_SESSION['user_id'])) {
        header("Location: " . BASE_URL . "pages/auth/login_customer.php");
        exit();
    }

    $initials = strtoupper(
        substr($_SESSION['first_name'] ?? '', 0, 1) .
        substr($_SESSION['last_name']  ?? '', 0, 1)
    );
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>JMT Express LPG Center</title>
    <link rel="icon" href="<?= BASE_URL ?>assets/images/logo.png" type="image/x-icon">
    <link rel="stylesheet" href="<?= BASE_URL ?>pages/customer/assets/css/style.css">
</head>
<body>

<header class="header">
    <div class="logo">
        <img src="<?= BASE_URL ?>assets/images/logo.png" alt="Logo" style="width: 60px; height: auto;">
    </div>
    <nav class="nav-links">
        <a href="<?= BASE_URL ?>pages/customer/products.php">Products</a>
        <a href="<?= BASE_URL ?>pages/customer/my_orders.php">My Orders</a>
        <a onclick="toggleModal()" class="profile-avatar"><?= htmlspecialchars($initials) ?></a>
    </nav>
    <div id="profileModal" class="modal">
        <button class="logout-btn" onclick="location.href='<?= BASE_URL ?>pages/customer/profile.php'">Profile</button>
        <button class="logout-btn" onclick="logout()">Logout</button>
    </div>
</header>

<script>
    function toggleModal() {
        const modal = document.getElementById('profileModal');
        const isOpen = modal.style.display === 'block';

        modal.style.display = isOpen ? 'none' : 'block';

        function handleClickOutside(event) {
            if (!modal.contains(event.target)) {
                modal.style.display = 'none';
                document.removeEventListener('click', handleClickOutside);
            }
        }

        if (!isOpen) {
            setTimeout(() => {
                document.addEventListener('click', handleClickOutside);
            }, 10);
        }
    }

    function logout() {
        window.location.href = '<?= BASE_URL ?>pages/auth/logout.php';
    }
</script>