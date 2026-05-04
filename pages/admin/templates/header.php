<?php
    // Guard: redirect to login if not logged in
    if (!isset($_SESSION['user_id'])) {
        header("Location: " . BASE_URL . "pages/auth/login_admin.php");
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
    <title>JMT Express LPG Center - Admin</title>
    <link rel="icon" href="<?= BASE_URL ?>assets/images/logo.png" type="image/x-icon">
    <link rel="stylesheet" href="<?= BASE_URL ?>pages/admin/assets/css/style.css">
</head>
<body>

<header class="top-bar">
    <div class="logo-placeholder" style="margin-left: 20px;">
        <img src="<?= BASE_URL ?>assets/images/logo.png" alt="Logo" style="height: 60px;">
    </div>
    
    <div class="profile-menu" style="margin-right: 20px;">
        <div class="profile-circle" onclick="toggleModal()" style="width: 50px; height: 50px; font-size: 18px;">
            <?php echo $initials; ?>
        </div>
        <!-- Modal for Logout -->
        <div id="logoutModal" class="modal">
            <button class="logout-btn" onclick="logout()">Logout</button>
        </div>
    </div>
</header>

<!-- Burger Menu Button for Mobile -->
<div class="mobile-menu-bar">
    <button class="burger-menu" onclick="toggleSidebar()" aria-label="Toggle sidebar">
        <span class="burger-line"></span>
        <span class="burger-line"></span>
        <span class="burger-line"></span>
    </button>
</div>

<script>
    // Modal for profile logout
    function toggleModal() {
        const modal = document.getElementById('logoutModal');
        const isOpen = modal.style.display === 'block';

        // Toggle the modal
        modal.style.display = isOpen ? 'none' : 'block';

        // Handle outside click only when modal is open
        function handleClickOutside(event) {
            if (!modal.contains(event.target)) {
                modal.style.display = 'none';
                document.removeEventListener('click', handleClickOutside);
            }
        }

        // Add or remove the listener based on modal state
        if (!isOpen) {
            // Use setTimeout to prevent immediate closure
            setTimeout(() => {
                document.addEventListener('click', handleClickOutside);
            }, 10);
        }
    }   

    // Toggle sidebar for mobile view
    function toggleSidebar() {
        const sidebar = document.querySelector('.sidebar');
        const burger = document.querySelector('.burger-menu');
        if (sidebar) {
            sidebar.classList.toggle('show');
        }
        if (burger) {
            burger.classList.toggle('active');
        }
    }

    function logout() {
        window.location.href = '<?= BASE_URL ?>pages/auth/logout.php';
    }
</script>