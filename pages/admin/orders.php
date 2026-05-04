<?php
    require_once(__DIR__ . "/../../config/config.php");
    include(BASE_PATH . "pages/admin/templates/header.php");

    //  Filter: status 
    $allowed_statuses = ['pending', 'confirmed', 'out_for_delivery', 'delivered', 'cancelled'];
    $status_filter = isset($_GET['status']) && in_array($_GET['status'], $allowed_statuses)
        ? $_GET['status']
        : '';

    // Filter: search (customer name or order id)
    $search = isset($_GET['search']) ? trim($_GET['search']) : '';

    // Pagination
    $page     = isset($_GET['page']) && is_numeric($_GET['page']) ? (int)$_GET['page'] : 1;
    $per_page = 10;
    $offset   = ($page - 1) * $per_page;

    // Build WHERE clause
    $where_parts = ["o.deleted_at IS NULL"];
    $params      = [];
    $types       = '';

    if ($status_filter !== '') {
        $where_parts[] = "o.status = ?";
        $params[]      = $status_filter;
        $types        .= 's';
    }

    if ($search !== '') {
        $where_parts[] = "(o.order_id LIKE ? OR CONCAT(u.first_name, ' ', u.last_name) LIKE ?)";
        $like          = '%' . $search . '%';
        $params[]      = $like;
        $params[]      = $like;
        $types        .= 'ss';
    }

    $where_sql = implode(' AND ', $where_parts);

    // Count total rows (for pagination)
    $count_sql = "
        SELECT COUNT(*) AS total
        FROM `ORDER` o
        JOIN CUSTOMER c  ON o.customer_id        = c.customer_id
        JOIN `USER`   u  ON c.user_id             = u.user_id
        WHERE $where_sql
    ";

    $count_stmt = $conn->prepare($count_sql);
    if ($types !== '') {
        $count_stmt->bind_param($types, ...$params);
    }
    $count_stmt->execute();
    $total_rows  = $count_stmt->get_result()->fetch_assoc()['total'];
    $total_pages = (int)ceil($total_rows / $per_page);
    $count_stmt->close();

    // Main query
    $sql = "
        SELECT
            o.order_id,
            CONCAT(u.first_name, ' ', u.last_name)  AS customer_name,
            o.order_date,
            o.priority,
            o.status                                 AS order_status,
            o.total_amount,
            COUNT(oi.order_item_id)                  AS item_count,
            p.status                                 AS payment_status
        FROM `ORDER` o
        JOIN CUSTOMER c   ON o.customer_id        = c.customer_id
        JOIN `USER`   u   ON c.user_id             = u.user_id
        LEFT JOIN ORDER_ITEM oi ON oi.order_id     = o.order_id
                                AND oi.deleted_at  IS NULL
        LEFT JOIN PAYMENT p    ON p.order_id       = o.order_id
                                AND p.deleted_at   IS NULL
                                AND p.payment_id   = (
                                    SELECT payment_id
                                    FROM PAYMENT
                                    WHERE order_id   = o.order_id
                                      AND deleted_at IS NULL
                                    ORDER BY created_at DESC
                                    LIMIT 1
                                )
        WHERE $where_sql
        GROUP BY o.order_id, u.first_name, u.last_name,
                 o.order_date, o.priority, o.status,
                 o.total_amount, p.status
        ORDER BY o.order_date DESC
        LIMIT ? OFFSET ?
    ";

    // Append pagination params
    $params[]  = $per_page;
    $params[]  = $offset;
    $types    .= 'ii';

    $stmt = $conn->prepare($sql);
    $stmt->bind_param($types, ...$params);
    $stmt->execute();
    $orders = $stmt->get_result();
    $stmt->close();

    // Helper: badge CSS class per value
    function status_class(string $val): string {
        return match(strtolower($val)) {
            'pending'          => 'badge-warning',
            'confirmed'        => 'badge-info',
            'out_for_delivery' => 'badge-primary',
            'delivered'        => 'badge-success',
            'cancelled'        => 'badge-danger',
            'paid'             => 'badge-success',
            'failed'           => 'badge-danger',
            'refunded'         => 'badge-secondary',
            'high'             => 'badge-danger',
            'urgent'           => 'badge-danger',
            'normal'           => 'badge-secondary',
            default            => 'badge-secondary',
        };
    }

    function format_status(string $val): string {
        return match(strtolower($val)) {
            'out_for_delivery' => 'Out for Delivery',
            default            => ucfirst($val),
        };
    }

    // Build URL helpers for filters / pagination
    function build_url(array $overrides = []): string {
        $params = array_merge($_GET, $overrides);
        return '?' . http_build_query($params);
    }
?>

<div class="layout-wrapper">
    <?php include 'templates/sidebar.php'; ?>

    <main class="main-content">
        <div class="page-header">
            <div>
                <h1>Order Management</h1>
                <p>All orders across the system</p>
            </div>
            <div class="header-actions">
                <!-- Search form (GET so it merges with other filters) -->
                <form method="GET" class="search-container" style="display:flex;align-items:center;">
                    <?php if ($status_filter): ?>
                        <input type="hidden" name="status" value="<?= htmlspecialchars($status_filter) ?>">
                    <?php endif; ?>
                    <img src="<?= BASE_URL ?>pages/admin/assets/images/search.svg" alt="search-icon" class="search-icon">
                    <input
                        type="text"
                        name="search"
                        class="search-bar"
                        placeholder="Search by name or order ID"
                        value="<?= htmlspecialchars($search) ?>"
                    >
                </form>
            </div>
        </div>

        <!-- Status filter tabs -->
        <div class="filters">
            <a href="<?= build_url(['status' => '', 'page' => 1]) ?>"
               class="filter-btn <?= $status_filter === '' ? 'active' : '' ?>" style="text-decoration: none;">All</a>
            <?php
            $filter_labels = [
                'pending'          => 'Pending',
                'confirmed'        => 'Confirmed',
                'out_for_delivery' => 'Out for Delivery',
                'delivered'        => 'Delivered',
                'cancelled'        => 'Cancelled',
            ];
            foreach ($filter_labels as $val => $label):
            ?>
                <a href="<?= build_url(['status' => $val, 'page' => 1]) ?>"
                   class="filter-btn <?= $status_filter === $val ? 'active' : '' ?>" style="text-decoration: none;">
                    <?= $label ?>
                </a>
            <?php endforeach; ?>
        </div>

        <div class="table-section">
            <table>
                <thead>
                    <tr>
                        <th>ORDER ID</th>
                        <th>CUSTOMER</th>
                        <th>DATE</th>
                        <th>PRIORITY</th>
                        <th>ITEMS</th>
                        <th>TOTAL</th>
                        <th>STATUS</th>
                        <th>PAYMENT</th>
                    </tr>
                </thead>
                <tbody>
                <?php if ($orders->num_rows === 0): ?>
                    <tr>
                        <td colspan="9" style="text-align:center; padding: 2rem; color: #888;">
                            No orders found.
                        </td>
                    </tr>
                <?php else: ?>
                    <?php while ($row = $orders->fetch_assoc()): ?>
                    <tr>
                        <td>ORD-<?= str_pad($row['order_id'], 3, '0', STR_PAD_LEFT) ?></td>
                        <td><?= htmlspecialchars($row['customer_name']) ?></td>
                        <td><?= date('Y-m-d', strtotime($row['order_date'])) ?></td>
                        <td>
                            <span class="badge <?= status_class($row['priority']) ?>">
                                <?= ucfirst($row['priority']) ?>
                            </span>
                        </td>
                        <td><?= $row['item_count'] ?> item<?= $row['item_count'] != 1 ? 's' : '' ?></td>
                        <td>₱<?= number_format($row['total_amount'], 2) ?></td>
                        <td>
                            <span class="badge <?= status_class($row['order_status']) ?>">
                                <?= format_status($row['order_status']) ?>
                            </span>
                        </td>
                        <td>
                            <?php $pay = $row['payment_status'] ?? 'pending'; ?>
                            <span class="badge <?= status_class($pay) ?>">
                                <?= ucfirst($pay) ?>
                            </span>
                        </td>
                    </tr>
                    <?php endwhile; ?>
                <?php endif; ?>
                </tbody>
            </table>
        </div>

        <!-- Pagination -->
        <?php if ($total_pages > 1): ?>
        <div class="pagination">
            <?php if ($page > 1): ?>
                <a href="<?= build_url(['page' => $page - 1]) ?>" class="page-btn">← Prev</a>
            <?php endif; ?>

            <?php for ($p = 1; $p <= $total_pages; $p++): ?>
                <a href="<?= build_url(['page' => $p]) ?>"
                   class="page-btn <?= $p === $page ? 'active' : '' ?>">
                    <?= $p ?>
                </a>
            <?php endfor; ?>

            <?php if ($page < $total_pages): ?>
                <a href="<?= build_url(['page' => $page + 1]) ?>" class="page-btn">Next →</a>
            <?php endif; ?>
        </div>
        <?php endif; ?>

        <p style="color:#888; font-size:0.85rem; margin-top:0.5rem;">
            Showing <?= min($offset + 1, $total_rows) ?>–<?= min($offset + $per_page, $total_rows) ?>
            of <?= $total_rows ?> order<?= $total_rows != 1 ? 's' : '' ?>
        </p>

    </main>
</div>

<?php include 'templates/footer.php'; ?>