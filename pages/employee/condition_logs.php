<?php
    require_once(__DIR__ . "/../../config/config.php");
    include 'templates/header.php';
    include 'templates/sidebar.php';

    // FILTER
    $allowed_filters = ['all', 'good', 'damaged', 'defective'];
    $filter = in_array($_GET['filter'] ?? '', $allowed_filters) ? $_GET['filter'] : 'all';

    $where = "WHERE 1=1";
    if ($filter !== 'all') {
        $f = $conn->real_escape_string($filter);
        $where .= " AND cl.new_condition = '$f'";
    }

    // FETCH LOGS
    $sql = "
        SELECT
            cl.lpg_condition_id,
            cl.previous_condition,
            cl.new_condition,
            cl.reason,
            cl.created_at,
            i.serial_number,
            CONCAT(u.first_name, ' ', u.last_name) AS changed_by_name
        FROM LPG_CONDITION_LOG cl
        JOIN LPG_INVENTORY i
            ON i.lpg_inventory_id = cl.lpg_inventory_id
        JOIN EMPLOYEE e
            ON e.employee_id = cl.changed_by
        JOIN USER u
            ON u.user_id = e.user_id
        $where
        ORDER BY cl.created_at DESC
    ";

    $result = mysqli_query($conn, $sql);
    $logs   = [];
    while ($row = mysqli_fetch_assoc($result)) {
        $logs[] = $row;
    }

    // BADGE HELPER
    function conditionBadge(string $cond): string {
        $colors = [
            'good'      => '#27ae60',
            'damaged'   => '#e67e22',
            'defective' => '#e74c3c',
        ];
        $color = $colors[strtolower($cond)] ?? '#7f8c8d';
        $label = ucfirst($cond);
        return "<span class='badge-blue' style='background:var(--light-blue);'>$label</span>";
    }
?>

<main class="content-area">
    <div class="page-header">
        <div>
            <h1>Condition Logs</h1>
            <p>Cylinder condition history</p>
        </div>
    </div>

    <!-- ── FILTERS ── -->
    <div class="filters">
        <?php
        $filterOptions = ['all' => 'All', 'good' => 'Good', 'damaged' => 'Damaged', 'defective' => 'Defective'];
        foreach ($filterOptions as $val => $label):
            $active = ($filter === $val) ? 'active' : '';
            $style  = ($filter === $val) ? 'style="background-color:var(--light-blue);border-color:var(--light-blue);"' : '';
        ?>
            <a href="?filter=<?= $val ?>" style="text-decoration:none;">
                <button class="<?= $active ?>" <?= $style ?>><?= $label ?></button>
            </a>
        <?php endforeach; ?>
    </div>

    <!-- ── TABLE ── -->
    <div class="logs-table-container">
        <table>
            <thead>
                <tr>
                    <th>SERIAL NO.</th>
                    <th>PREVIOUS</th>
                    <th>NEW CONDITION</th>
                    <th>REASON</th>
                    <th>CHANGED BY</th>
                    <th>DATE / TIME</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($logs)): ?>
                    <tr>
                        <td colspan="6" style="text-align:center;color:#888;padding:24px;">
                            No condition logs found.
                        </td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($logs as $log): ?>
                    <tr>
                        <td><?= htmlspecialchars($log['serial_number']) ?></td>
                        <td><?= conditionBadge($log['previous_condition']) ?></td>
                        <td><?= conditionBadge($log['new_condition']) ?></td>
                        <td><?= htmlspecialchars($log['reason'] ?? '—') ?></td>
                        <td><?= htmlspecialchars($log['changed_by_name']) ?></td>
                        <td><?= date('Y-m-d H:i', strtotime($log['created_at'])) ?></td>
                    </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</main>

<?php include 'templates/footer.php'; ?>