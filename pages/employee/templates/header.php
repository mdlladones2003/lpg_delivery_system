<?php
    require_once(__DIR__ . "/../../../config/config.php");

    // Redirect to login if not logged in
    if (empty($_SESSION['user_id'])) {
        header("Location: " . BASE_URL . "pages/auth/login_employee.php");
        exit;
    }

    // Fetch current user from DB using mysqli
    $user_id = (int) $_SESSION['user_id'];
    $stmt = mysqli_prepare($conn, "SELECT first_name, last_name FROM USER WHERE user_id = ? AND deleted_at IS NULL LIMIT 1");
    mysqli_stmt_bind_param($stmt, "i", $user_id);
    mysqli_stmt_execute($stmt);
    $result = mysqli_stmt_get_result($stmt);
    $currentUser = mysqli_fetch_assoc($result);
    mysqli_stmt_close($stmt);

    if (!$currentUser) {
        // User not found or deleted — force logout
        session_destroy();
        header("Location: " . BASE_URL . "pages/auth/login_employee.php");
        exit;
    }

    $initials = strtoupper(
        substr($currentUser['first_name'], 0, 1) .
        substr($currentUser['last_name'],  0, 1)
    );
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Employee Portal</title>
    <link rel="icon" href="<?= BASE_URL ?>assets/images/logo.png" type="image/x-icon">
    <link rel="stylesheet" href="<?= BASE_URL ?>pages/employee/assets/css/style.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
</head>
<body>
    <header class="top-navbar">
        <div class="logo-container" style="margin-left: 20px;">
            <button class="burger-btn" id="burgerBtn" style="right: 40px; position: relative;">
                <i class="fas fa-bars"></i>
            </button>
            <img src="<?= BASE_URL ?>assets/images/logo.png" alt="Logo" style="height: 60px;">
        </div>
        <div class="profile-container" style="margin-right: 20px;">
            <div class="profile-avatar" onclick="toggleModal()" title="<?= htmlspecialchars($currentUser['first_name'] . ' ' . $currentUser['last_name']) ?>">
                <?= htmlspecialchars($initials) ?>
            </div>
        </div>
        <div id="logoutModal" class="modal">
            <button class="logout-btn" onclick="logout()">Logout</button>
        </div>
    </header>
    <div class="main-wrapper">

<script>
    function toggleModal() {
        const modal = document.getElementById('logoutModal');
        const isOpen = modal.style.display === 'block';
        modal.style.display = isOpen ? 'none' : 'block';

        if (!isOpen) {
            setTimeout(() => {
                document.addEventListener('click', function handleClickOutside(event) {
                    if (!modal.contains(event.target)) {
                        modal.style.display = 'none';
                        document.removeEventListener('click', handleClickOutside);
                    }
                });
            }, 10);
        }
    }

    function logout() {
        window.location.href = '<?= BASE_URL ?>pages/auth/logout.php';
    }
</script>