<?php $currentPage = basename($_SERVER['PHP_SELF']); ?>
<aside class="sidebar" id="sidebar">
    <h2 class="sidebar-heading">EMPLOYEE PORTAL</h2>
    <nav class="sidebar-menu">
        <a href="dashboard.php" class="<?= $currentPage == 'dashboard.php' ? 'active' : '' ?>">DASHBOARD</a>
        <a href="my_deliveries.php" class="<?= $currentPage == 'my_deliveries.php' ? 'active' : '' ?>">MY DELIVERIES</a>
        <a href="inspect.php" class="<?= $currentPage == 'inspect.php' ? 'active' : '' ?>">INSPECT</a>
        <a href="condition_logs.php" class="<?= $currentPage == 'condition_logs.php' ? 'active' : '' ?>">CONDITION LOG</a>
    </nav>
</aside>