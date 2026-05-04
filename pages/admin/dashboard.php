<?php
    require_once(__DIR__ . "/../../config/config.php");
    include(BASE_PATH . "pages/admin/templates/header.php");

    // KPI 1: Pending Orders
    $pendingOrdersCount = 0;
    $pendingYesterdayCount = 0;

    $res = mysqli_query($conn, "
        SELECT COUNT(*) AS cnt
        FROM `ORDER`
        WHERE `status` = 'pending'
          AND `deleted_at` IS NULL
    ");
    if ($row = mysqli_fetch_assoc($res)) {
        $pendingOrdersCount = (int) $row['cnt'];
    }

    // Orders added since yesterday (midnight)
    $res = mysqli_query($conn, "
        SELECT COUNT(*) AS cnt
        FROM `ORDER`
        WHERE `status` = 'pending'
          AND `deleted_at` IS NULL
          AND `created_at` >= CURDATE()
    ");
    if ($row = mysqli_fetch_assoc($res)) {
        $pendingYesterdayCount = (int) $row['cnt'];
    }

    // KPI 2: Active Deliveries (out_for_delivery) 
    $activeDeliveriesCount = 0;
    $longDeliveriesCount   = 0;   // deliveries running > 4 hours

    $res = mysqli_query($conn, "
        SELECT COUNT(*) AS cnt
        FROM `ORDER`
        WHERE `status` = 'out_for_delivery'
          AND `deleted_at` IS NULL
    ");
    if ($row = mysqli_fetch_assoc($res)) {
        $activeDeliveriesCount = (int) $row['cnt'];
    }

    // Deliveries that have been out_for_delivery for more than 4 hours
    $res = mysqli_query($conn, "
        SELECT COUNT(*) AS cnt
        FROM `ORDER` o
        INNER JOIN `ORDER_STATUS_HISTORY` h
            ON h.order_id = o.order_id
           AND h.status = 'out_for_delivery'
        WHERE o.status = 'out_for_delivery'
          AND o.deleted_at IS NULL
          AND h.created_at <= NOW() - INTERVAL 4 HOUR
    ");
    if ($row = mysqli_fetch_assoc($res)) {
        $longDeliveriesCount = (int) $row['cnt'];
    }

    //  KPI 3: Revenue (paid payments this week vs last week) 
    $revenueThisWeek = 0;
    $revenueLastWeek = 0;

    $res = mysqli_query($conn, "
        SELECT COALESCE(SUM(o.total_amount), 0) AS revenue
        FROM `ORDER` o
        INNER JOIN `PAYMENT` p ON p.order_id = o.order_id
        WHERE p.status = 'paid'
          AND o.deleted_at IS NULL
          AND p.deleted_at IS NULL
          AND p.paid_at >= DATE_SUB(CURDATE(), INTERVAL WEEKDAY(CURDATE()) DAY)
    ");
    if ($row = mysqli_fetch_assoc($res)) {
        $revenueThisWeek = (float) $row['revenue'];
    }

    $res = mysqli_query($conn, "
        SELECT COALESCE(SUM(o.total_amount), 0) AS revenue
        FROM `ORDER` o
        INNER JOIN `PAYMENT` p ON p.order_id = o.order_id
        WHERE p.status = 'paid'
          AND o.deleted_at IS NULL
          AND p.deleted_at IS NULL
          AND p.paid_at >= DATE_SUB(CURDATE(), INTERVAL (WEEKDAY(CURDATE()) + 7) DAY)
          AND p.paid_at <  DATE_SUB(CURDATE(), INTERVAL WEEKDAY(CURDATE()) DAY)
    ");
    if ($row = mysqli_fetch_assoc($res)) {
        $revenueLastWeek = (float) $row['revenue'];
    }

    $revenueChangeText = '';
    if ($revenueLastWeek > 0) {
        $pct = round((($revenueThisWeek - $revenueLastWeek) / $revenueLastWeek) * 100);
        $sign = $pct >= 0 ? '+' : '';
        $revenueChangeText = "{$sign}{$pct}% vs last week";
    } else {
        $revenueChangeText = $revenueThisWeek > 0 ? 'New revenue this week' : 'No revenue yet';
    }

    //  KPI 4: Low Stock Alerts 
    // Variants where the count of available cylinders <= reorder_level
    $lowStockCount = 0;

    $res = mysqli_query($conn, "
        SELECT COUNT(*) AS cnt
        FROM (
            SELECT
                v.variant_id,
                v.reorder_level,
                COUNT(i.lpg_inventory_id) AS available_qty
            FROM `LPG_VARIANT` v
            LEFT JOIN `LPG_INVENTORY` i
                ON i.lpg_variant_id = v.variant_id
               AND i.status = 'available'
               AND i.deleted_at IS NULL
            WHERE v.deleted_at IS NULL
              AND v.is_active = 1
            GROUP BY v.variant_id, v.reorder_level
            HAVING available_qty <= v.reorder_level
        ) AS low_stock_variants
    ");
    if ($row = mysqli_fetch_assoc($res)) {
        $lowStockCount = (int) $row['cnt'];
    }

    //  Recent Orders Table (last 10) 
    $recentOrders = [];

    $res = mysqli_query($conn, "
        SELECT
            o.order_id,
            CONCAT(u.first_name, ' ', u.last_name) AS customer_name,
            o.total_amount,
            o.status          AS order_status,
            o.created_at,
            COALESCE(p.status, 'unpaid') AS payment_status
        FROM `ORDER` o
        INNER JOIN `CUSTOMER`  c ON c.customer_id = o.customer_id
        INNER JOIN `USER`      u ON u.user_id      = c.user_id
        LEFT  JOIN `PAYMENT`   p ON p.order_id     = o.order_id
                                 AND p.deleted_at IS NULL
        WHERE o.deleted_at IS NULL
        ORDER BY o.created_at DESC
        LIMIT 10
    ");
    while ($row = mysqli_fetch_assoc($res)) {
        $recentOrders[] = $row;
    }

    //  Inventory Quick View 
    // Show all active variants with their available cylinder count
    $inventoryItems = [];

    $res = mysqli_query($conn, "
        SELECT
            v.variant_id,
            CONCAT(b.brand, ' ', v.type, ' (', v.capacity_kg, 'kg)') AS name,
            v.reorder_level,
            COUNT(i.lpg_inventory_id) AS available_qty
        FROM `LPG_VARIANT` v
        INNER JOIN `LPG_BRAND` b ON b.lpg_id = v.lpg_id
        LEFT  JOIN `LPG_INVENTORY` i
            ON  i.lpg_variant_id = v.variant_id
            AND i.status = 'available'
            AND i.deleted_at IS NULL
        WHERE v.deleted_at IS NULL
          AND v.is_active = 1
          AND b.deleted_at IS NULL
        GROUP BY v.variant_id, b.brand, v.type, v.capacity_kg, v.reorder_level
        ORDER BY available_qty ASC
        LIMIT 6
    ");
    while ($row = mysqli_fetch_assoc($res)) {
        $inventoryItems[] = $row;
    }

    // Determine max stock for progress bar scaling
    $maxStock = 1;
    foreach ($inventoryItems as $item) {
        if ((int)$item['available_qty'] > $maxStock) {
            $maxStock = (int)$item['available_qty'];
        }
    }

    // -
    // HELPERS
    // -
    function orderStatusBadgeClass(string $status): string {
        return match($status) {
            'pending'           => 'badge badge-warning',
            'confirmed'         => 'badge badge-info',
            'out_for_delivery'  => 'badge badge-primary',
            'delivered'         => 'badge badge-success',
            'cancelled'         => 'badge badge-danger',
            default             => 'badge',
        };
    }

    function paymentStatusBadgeClass(string $status): string {
        return match($status) {
            'paid'     => 'badge badge-success',
            'pending'  => 'badge badge-warning',
            'failed'   => 'badge badge-danger',
            'refunded' => 'badge badge-info',
            'unpaid'   => 'badge badge-secondary',
            default    => 'badge',
        };
    }

    function formatStatus(string $status): string {
        return ucwords(str_replace('_', ' ', $status));
    }
?>

<div class="layout-wrapper">
    <?php include 'templates/sidebar.php'; ?>
    
    <main class="main-content">
        <div class="page-header">
            <div>
                <h1>Dashboard</h1>
                <p>Operations overview</p>
            </div>
        </div>

        <!-- KPI CARDS -->
        <div class="dashboard-grid" style="font-weight: bold;">

            <div class="kpi-card">
                <div class="kpi-value"><?= $pendingOrdersCount ?></div>
                <div>
                    <div class="kpi-title">Pending Orders</div>
                    <div class="kpi-subtitle">
                        +<?= $pendingYesterdayCount ?> since yesterday
                    </div>
                </div>
            </div>

            <div class="kpi-card">
                <div class="kpi-value"><?= $activeDeliveriesCount ?></div>
                <div>
                    <div class="kpi-title">Active Deliveries</div>
                    <div class="kpi-subtitle">
                        <?= $longDeliveriesCount ?> over 4 hours
                    </div>
                </div>
            </div>

            <div class="kpi-card">
                <div class="kpi-value">₱<?= number_format($revenueThisWeek, 2) ?></div>
                <div>
                    <div class="kpi-title">Revenue (paid)</div>
                    <div class="kpi-subtitle"><?= htmlspecialchars($revenueChangeText) ?></div>
                </div>
            </div>

            <div class="kpi-card" style="align-items: flex-end;">
                <div class="kpi-value"><?= $lowStockCount ?></div>
                <div style="width: 100%;">
                    <div class="kpi-title">Low Stock Alerts</div>
                    <div class="kpi-subtitle">Needs restocking</div>
                </div>
            </div>

        </div>

        <!-- RECENT ORDERS + INVENTORY -->
        <div class="dashboard-content-row">

            <div class="table-section orders-card">
                <h3>Recent Orders</h3>
                <table>
                    <thead>
                        <tr>
                            <th>ORDER</th>
                            <th>CUSTOMER</th>
                            <th>TOTAL</th>
                            <th>STATUS</th>
                            <th>PAYMENT</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($recentOrders)): ?>
                            <tr>
                                <td colspan="5" style="text-align:center; color: #888;">No orders found.</td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($recentOrders as $order): ?>
                                <tr>
                                    <td>ORD-<?= str_pad($order['order_id'], 3, '0', STR_PAD_LEFT) ?></td>
                                    <td><?= htmlspecialchars($order['customer_name']) ?></td>
                                    <td>₱<?= number_format($order['total_amount'], 2) ?></td>
                                    <td>
                                        <span class="<?= orderStatusBadgeClass($order['order_status']) ?>">
                                            <?= formatStatus($order['order_status']) ?>
                                        </span>
                                    </td>
                                    <td>
                                        <span class="<?= paymentStatusBadgeClass($order['payment_status']) ?>">
                                            <?= formatStatus($order['payment_status']) ?>
                                        </span>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>

            <div class="table-section inventory-card">
                <h3>INVENTORY QUICK VIEW</h3>
                <?php if (empty($inventoryItems)): ?>
                    <p style="color: #888;">No inventory data available.</p>
                <?php else: ?>
                    <?php foreach ($inventoryItems as $item):
                        $qty        = (int) $item['available_qty'];
                        $reorder    = (int) $item['reorder_level'];
                        $percentage = $maxStock > 0 ? ($qty / $maxStock) * 100 : 0;
                        $isLow      = $qty <= $reorder;
                        $barColor   = $isLow ? 'var(--primary-blue)' : 'var(--primary-dark)';
                    ?>
                        <div class="inventory-item">
                            <div class="inventory-labels">
                                <span>
                                    <?= htmlspecialchars($item['name']) ?>
                                    <?php if ($isLow): ?>
                                        <span class="badge badge-danger" style="font-size:0.7rem; margin-left:4px;">Low</span>
                                    <?php endif; ?>
                                </span>
                                <span><?= $qty ?> available</span>
                            </div>
                            <div class="progress-container">
                                <div class="progress-bar"
                                     style="width: <?= round($percentage, 1) ?>%;
                                            background-color: <?= $barColor ?>;"></div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>

        </div>
    </main>
</div>

<?php include 'templates/footer.php'; ?>