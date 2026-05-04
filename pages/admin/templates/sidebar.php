<?php 
    // Get current file name to set active state
    $currentPage = basename($_SERVER['PHP_SELF']); 
?>
<aside class="sidebar">
    <h2>ADMIN CONSOLE</h2>
    <ul class="nav-links">
        <li><a href="dashboard.php" class="<?php echo ($currentPage == 'dashboard.php') ? 'active' : ''; ?>">DASHBOARD</a></li>
        <li><a href="orders.php" class="<?php echo ($currentPage == 'orders.php') ? 'active' : ''; ?>">ORDERS</a></li>
        <li><a href="catalog.php" class="<?php echo ($currentPage == 'catalog.php') ? 'active' : ''; ?>">CATALOG</a></li>
        <li><a href="inventory.php" class="<?php echo ($currentPage == 'inventory.php') ? 'active' : ''; ?>">INVENTORY</a></li>
        <li><a href="customers.php" class="<?php echo ($currentPage == 'customers.php') ? 'active' : ''; ?>">CUSTOMERS</a></li>
        <li><a href="employees.php" class="<?php echo ($currentPage == 'employees.php') ? 'active' : ''; ?>">EMPLOYEES</a></li>
        <li><a href="reports.php" class="<?php echo ($currentPage == 'reports.php') ? 'active' : ''; ?>">REPORTS</a></li>
    </ul>
</aside>