<?php
    require_once(__DIR__ . "/../../config/config.php");
    include 'templates/header.php';
    include 'templates/sidebar.php';

    $user_id = (int) $_SESSION['user_id'];

    // FETCH EMPLOYEE PROFILE
    $stmt = $conn->prepare("
        SELECT
            u.first_name,
            u.last_name,
            e.employee_id,
            e.position,
            e.vehicle_number,
            e.license_number,
            e.license_expiry_date
        FROM USER u
        JOIN EMPLOYEE e ON e.user_id = u.user_id
        WHERE u.user_id    = ?
        AND u.deleted_at IS NULL
        AND e.deleted_at IS NULL
        LIMIT 1
    ");
    $stmt->bind_param("i", $user_id);
    $stmt->execute();
    $employee = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    $employee_id   = (int) $employee['employee_id'];
    $firstName     = htmlspecialchars($employee['first_name']);
    $position      = htmlspecialchars($employee['position']);
    $vehicleNumber = htmlspecialchars($employee['vehicle_number'] ?? '—');
    $licenseNumber = htmlspecialchars($employee['license_number'] ?? '—');
    $licenseExpiry = $employee['license_expiry_date']
        ? date('Y-m-d', strtotime($employee['license_expiry_date']))
        : '—';

    // Greeting based on time
    $hour = (int) date('H');
    $greeting = match(true) {
        $hour < 12 => 'Good morning',
        $hour < 18 => 'Good afternoon',
        default    => 'Good evening',
    };

    // STAT: ACTIVE DELIVERIES
    $stmt = $conn->prepare("
        SELECT COUNT(*) AS cnt
        FROM `ORDER`
        WHERE assigned_to = ?
        AND status      = 'out_for_delivery'
        AND deleted_at  IS NULL
    ");
    $stmt->bind_param("i", $employee_id);
    $stmt->execute();
    $activeCount = (int) $stmt->get_result()->fetch_assoc()['cnt'];
    $stmt->close();

    // STAT: PENDING INSPECTIONS
    // Cylinders in inventory that have been inspected by this employee
    // and are in a non-'good' condition, or available cylinders awaiting inspection
    $stmt = $conn->prepare("
        SELECT COUNT(*) AS cnt
        FROM LPG_INVENTORY
        WHERE inspected_by = ?
        AND status       = 'available'
        AND deleted_at   IS NULL
    ");
    $stmt->bind_param("i", $employee_id);
    $stmt->execute();
    $pendingInspections = (int) $stmt->get_result()->fetch_assoc()['cnt'];
    $stmt->close();

    // STAT: DELIVERED TODAY
    $today = date('Y-m-d');
    $stmt = $conn->prepare("
        SELECT COUNT(DISTINCT o.order_id) AS cnt
        FROM `ORDER` o
        JOIN ORDER_STATUS_HISTORY osh
            ON  osh.order_id   = o.order_id
            AND osh.changed_by = ?
            AND osh.status     = 'delivered'
            AND DATE(osh.created_at) = ?
        WHERE o.deleted_at IS NULL
    ");
    $stmt->bind_param("is", $employee_id, $today);
    $stmt->execute();
    $deliveredToday = (int) $stmt->get_result()->fetch_assoc()['cnt'];
    $stmt->close();

    $stmt = $conn->prepare("
        SELECT
            o.order_id,
            CONCAT('ORD-', LPAD(o.order_id, 3, '0'))         AS order_ref,
            CONCAT(u.first_name, ' ', u.last_name)            AS customer_name,
            CONCAT(a.street, ', ', a.barangay, ', ', a.city)  AS delivery_address,
            o.status
        FROM `ORDER` o
        JOIN CUSTOMER c ON c.customer_id = o.customer_id
        JOIN USER     u ON u.user_id     = c.user_id
        JOIN ADDRESS  a ON a.address_id  = o.delivery_address_id
        WHERE o.assigned_to = ?
        AND o.status      = 'out_for_delivery'
        AND o.deleted_at  IS NULL
        ORDER BY o.order_date DESC
        LIMIT 5
    ");
    $stmt->bind_param("i", $employee_id);
    $stmt->execute();
    $activeDeliveries = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    // INSPECTION QUEUE
    $stmt = $conn->prepare("
        SELECT
            i.lpg_inventory_id,
            i.serial_number,
            i.condition,
            i.status,
            i.defect_type,
            CONCAT(b.brand, ' ', v.type, ' ', CAST(v.capacity_kg AS UNSIGNED), 'kg') AS cylinder_label
        FROM LPG_INVENTORY i
        JOIN LPG_VARIANT v  ON v.variant_id = i.lpg_variant_id
        JOIN LPG_BRAND   b  ON b.lpg_id     = v.lpg_id
        WHERE i.inspected_by = ?
        AND i.status       = 'available'
        AND i.deleted_at   IS NULL
        ORDER BY i.created_at DESC
        LIMIT 5
    ");
    $stmt->bind_param("i", $employee_id);
    $stmt->execute();
    $inspectionQueue = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    // HELPERS
    function conditionBadgeStyle(string $condition): string {
        return match($condition) {
            'good'      => 'background:#2ecc71;color:#fff;',
            'damaged'   => 'background:#e67e22;color:#fff;',
            'defective' => 'background:#a6cbe9;color:#333;',
            default     => '',
        };
    }

    function statusLabel(string $status): string {
        return match($status) {
            'out_for_delivery' => 'Out for Delivery',
            'pending'          => 'Pending',
            'confirmed'        => 'Confirmed',
            'delivered'        => 'Delivered',
            'cancelled'        => 'Cancelled',
            default            => ucfirst($status),
        };
    }
?>

<main class="content-area">
    <div class="page-header">
        <div>
            <h1>Dashboard</h1>
            <p>Your shift overview</p>
        </div>
        <div class="header-actions">
            <span class="date-badge"><?= date('F j, Y') ?></span>
            <span class="shift-toggle"><i class="fas fa-circle"></i> On Shift</span>
        </div>
    </div>

    <div class="stats-grid">
        <!-- Welcome card -->
        <div class="stat-card welcome-card">
            <div>
                <h3><?= $greeting ?>, <?= $firstName ?>!</h3>
                <p class="text-sm">
                    <?= $position ?>
                    <?php if (strtolower($employee['position']) === 'driver'): ?>
                        · Vehicle <?= $vehicleNumber ?> · License<br>
                        valid until <?= $licenseExpiry ?>
                    <?php endif; ?>
                </p>
            </div>
        </div>

        <div class="stat-card">
            <h2><?= $activeCount ?></h2>
            <p>Active Deliveries</p>
        </div>

        <div class="stat-card">
            <h2><?= $pendingInspections ?></h2>
            <p>Pending Inspections</p>
        </div>

        <div class="stat-card">
            <h2><?= $deliveredToday ?></h2>
            <p>Delivered Today</p>
        </div>
    </div>

    <div class="dashboard-columns">

        <!-- Active Deliveries -->
        <div class="col-card">
            <div class="card-header-flex">
                <h2>Active Deliveries</h2>
                <button onclick="window.location.href='my_deliveries.php'" class="btn-outline">
                    View <i class="fas fa-arrow-right"></i>
                </button>
            </div>

            <?php if (empty($activeDeliveries)): ?>
                <p style="color:#aaa;padding:12px 0;">No active deliveries right now.</p>
            <?php else: foreach ($activeDeliveries as $d): ?>
                <div class="list-item">
                    <div>
                        <strong><?= htmlspecialchars($d['order_ref']) ?></strong>
                        <p>
                            <?= htmlspecialchars($d['customer_name']) ?><br>
                            <?= htmlspecialchars($d['delivery_address']) ?>
                        </p>
                    </div>
                    <span class="badge-blue"><?= statusLabel($d['status']) ?></span>
                </div>
            <?php endforeach; endif; ?>
        </div>

        <!-- Inspection Queue -->
        <div class="col-card">
            <div class="card-header-flex">
                <h2>Inspection Queue</h2>
                <button onclick="window.location.href='inspect.php'" class="btn-outline">
                    Inspect <i class="fas fa-arrow-right"></i>
                </button>
            </div>

            <?php if (empty($inspectionQueue)): ?>
                <p style="color:#aaa;padding:12px 0;">No cylinders pending inspection.</p>
            <?php else: foreach ($inspectionQueue as $item): ?>
                <div class="list-item">
                    <div>
                        <strong><?= htmlspecialchars($item['serial_number']) ?></strong>
                        <p>
                            <?= htmlspecialchars($item['cylinder_label']) ?>
                            <?php if ($item['defect_type']): ?>
                                · <?= htmlspecialchars($item['defect_type']) ?>
                            <?php endif; ?>
                        </p>
                    </div>
                    <span class="badge-blue">
                        <?= ucfirst($item['condition']) ?>
                    </span>
                </div>
            <?php endforeach; endif; ?>
        </div>

    </div>
</main>

<?php include 'templates/footer.php'; ?>