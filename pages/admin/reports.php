<?php
    require_once(__DIR__ . "/../../config/config.php");
    include(BASE_PATH . "pages/admin/templates/header.php");

    // Helper: current & previous month boundaries
    $month_start = date('Y-m-01 00:00:00');
    $month_end   = date('Y-m-t 23:59:59');
    $prev_start  = date('Y-m-01 00:00:00', strtotime('first day of last month'));
    $prev_end    = date('Y-m-t 23:59:59',  strtotime('last day of last month'));
    $p2_start    = date('Y-m-01 00:00:00', strtotime('first day of -2 months'));
    $p2_end      = date('Y-m-t 23:59:59',  strtotime('last day of -2 months'));

    // Helper: prepared query that returns a single associative row
    function query_row(mysqli $conn, string $sql, array $params): array {
        $stmt = $conn->prepare($sql);
        $stmt->bind_param(str_repeat('s', count($params)), ...$params);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        return $row ?? [];
    }

    // TOTAL REVENUE — delivered orders, current vs prev month    
    $rev = query_row($conn, "
        SELECT
            COALESCE(SUM(CASE WHEN order_date BETWEEN ? AND ? THEN total_amount END), 0) AS curr_rev,
            COALESCE(SUM(CASE WHEN order_date BETWEEN ? AND ? THEN total_amount END), 0) AS prev_rev
        FROM `ORDER`
        WHERE status = 'delivered' AND deleted_at IS NULL
    ", [$month_start, $month_end, $prev_start, $prev_end]);

    $curr_rev = (float)$rev['curr_rev'];
    $prev_rev = (float)$rev['prev_rev'];
    $rev_pct  = $prev_rev > 0 ? round((($curr_rev - $prev_rev) / $prev_rev) * 100) : 0;

    // ORDERS FULFILLED
    $ful = query_row($conn, "
        SELECT
            SUM(CASE WHEN order_date BETWEEN ? AND ? THEN 1 ELSE 0 END) AS curr_f,
            SUM(CASE WHEN order_date BETWEEN ? AND ? THEN 1 ELSE 0 END) AS prev_f
        FROM `ORDER`
        WHERE status = 'delivered' AND deleted_at IS NULL
    ", [$month_start, $month_end, $prev_start, $prev_end]);

    $curr_fulfilled = (int)$ful['curr_f'];
    $prev_fulfilled = (int)$ful['prev_f'];
    $fulfilled_pct  = $prev_fulfilled > 0 ? round((($curr_fulfilled - $prev_fulfilled) / $prev_fulfilled) * 100) : 0;

    // AVG ORDER VALUE    
    $avg_row = query_row($conn, "
        SELECT
            AVG(CASE WHEN order_date BETWEEN ? AND ? THEN total_amount END) AS curr_avg,
            AVG(CASE WHEN order_date BETWEEN ? AND ? THEN total_amount END) AS prev_avg
        FROM `ORDER`
        WHERE status = 'delivered' AND deleted_at IS NULL
    ", [$month_start, $month_end, $prev_start, $prev_end]);

    $curr_avg = (float)($avg_row['curr_avg'] ?? 0);
    $prev_avg = (float)($avg_row['prev_avg'] ?? 0);
    $avg_pct  = $prev_avg > 0 ? round((($curr_avg - $prev_avg) / $prev_avg) * 100) : 0;
    
    // CUSTOMER RETENTION
    // Customers who ordered last month AND also ordered this month
    $ret = query_row($conn, "
        SELECT
            COUNT(DISTINCT CASE WHEN order_date BETWEEN ? AND ? THEN customer_id END) AS prev_custs,
            COUNT(DISTINCT CASE
                WHEN order_date BETWEEN ? AND ?
                AND customer_id IN (
                    SELECT DISTINCT customer_id FROM `ORDER`
                    WHERE order_date BETWEEN ? AND ? AND deleted_at IS NULL
                ) THEN customer_id END) AS retained
        FROM `ORDER`
        WHERE deleted_at IS NULL
    ", [$prev_start, $prev_end, $prev_start, $prev_end, $month_start, $month_end]);

    $prev_custs     = (int)$ret['prev_custs'];
    $retained       = (int)$ret['retained'];
    $curr_retention = $prev_custs > 0 ? round(($retained / $prev_custs) * 100) : 0;

    // Previous period retention (2 months ago → last month) for % change
    $ret2 = query_row($conn, "
        SELECT
            COUNT(DISTINCT CASE WHEN order_date BETWEEN ? AND ? THEN customer_id END) AS p2_custs,
            COUNT(DISTINCT CASE
                WHEN order_date BETWEEN ? AND ?
                AND customer_id IN (
                    SELECT DISTINCT customer_id FROM `ORDER`
                    WHERE order_date BETWEEN ? AND ? AND deleted_at IS NULL
                ) THEN customer_id END) AS p2_retained
        FROM `ORDER`
        WHERE deleted_at IS NULL
    ", [$p2_start, $p2_end, $p2_start, $p2_end, $prev_start, $prev_end]);

    $p2_custs       = (int)$ret2['p2_custs'];
    $p2_retained    = (int)$ret2['p2_retained'];
    $prev_retention = $p2_custs > 0 ? round(($p2_retained / $p2_custs) * 100) : 0;
    $retention_pct  = $curr_retention - $prev_retention;

    // ON-TIME DELIVERY  (delivered / (delivered + cancelled))    
    $otd_row = query_row($conn, "
        SELECT
            SUM(CASE WHEN order_date BETWEEN ? AND ? AND status = 'delivered'               THEN 1 ELSE 0 END) AS curr_del,
            SUM(CASE WHEN order_date BETWEEN ? AND ? AND status IN ('delivered','cancelled') THEN 1 ELSE 0 END) AS curr_tot,
            SUM(CASE WHEN order_date BETWEEN ? AND ? AND status = 'delivered'               THEN 1 ELSE 0 END) AS prev_del,
            SUM(CASE WHEN order_date BETWEEN ? AND ? AND status IN ('delivered','cancelled') THEN 1 ELSE 0 END) AS prev_tot
        FROM `ORDER`
        WHERE deleted_at IS NULL
    ", [$month_start, $month_end, $month_start, $month_end, $prev_start, $prev_end, $prev_start, $prev_end]);

    $curr_otd = ($otd_row['curr_tot'] > 0) ? round(($otd_row['curr_del'] / $otd_row['curr_tot']) * 100) : 0;
    $prev_otd = ($otd_row['prev_tot'] > 0) ? round(($otd_row['prev_del'] / $otd_row['prev_tot']) * 100) : 0;
    $otd_pct  = $curr_otd - $prev_otd;

    // FAILED DELIVERIES — cancelled orders
    $fail_row = query_row($conn, "
        SELECT
            SUM(CASE WHEN order_date BETWEEN ? AND ? THEN 1 ELSE 0 END) AS curr_f,
            SUM(CASE WHEN order_date BETWEEN ? AND ? THEN 1 ELSE 0 END) AS prev_f
        FROM `ORDER`
        WHERE status = 'cancelled' AND deleted_at IS NULL
    ", [$month_start, $month_end, $prev_start, $prev_end]);

    $curr_failed = (int)$fail_row['curr_f'];
    $prev_failed = (int)$fail_row['prev_f'];
    $failed_pct  = $prev_failed > 0 ? round((($curr_failed - $prev_failed) / $prev_failed) * 100) : 0;

    // Build KPI cards arra    
    $kpis = [
        [
            'title'    => 'TOTAL REVENUE',
            'value'    => '₱' . number_format($curr_rev, 0),
            'change'   => ($rev_pct >= 0 ? '+' : '') . $rev_pct . '% vs last month',
            'positive' => $rev_pct >= 0,
        ],
        [
            'title'    => 'ORDERS FULFILLED',
            'value'    => number_format($curr_fulfilled),
            'change'   => ($fulfilled_pct >= 0 ? '+' : '') . $fulfilled_pct . '% vs last month',
            'positive' => $fulfilled_pct >= 0,
        ],
        [
            'title'    => 'AVG ORDER VALUE',
            'value'    => '₱' . number_format($curr_avg, 0),
            'change'   => ($avg_pct >= 0 ? '+' : '') . $avg_pct . '% vs last month',
            'positive' => $avg_pct >= 0,
        ],
        [
            'title'    => 'CUSTOMER RETENTION',
            'value'    => $curr_retention . '%',
            'change'   => ($retention_pct >= 0 ? '+' : '') . $retention_pct . '% vs last month',
            'positive' => $retention_pct >= 0,
        ],
        [
            'title'    => 'ON-TIME DELIVERY',
            'value'    => $curr_otd . '%',
            'change'   => ($otd_pct >= 0 ? '+' : '') . $otd_pct . '% vs last month',
            'positive' => $otd_pct >= 0,
        ],
        [
            'title'    => 'FAILED DELIVERIES',
            'value'    => number_format($curr_failed),
            'change'   => ($failed_pct <= 0 ? '' : '+') . $failed_pct . '% vs last month',
            'positive' => $failed_pct <= 0,   // fewer failures = good
        ],
    ];

    // REVENUE BY BRAND — ORDER → ORDER_ITEM → LPG_VARIANT → LPG_BRAND    
    $stmt = $conn->prepare("
        SELECT
            lb.brand,
            COALESCE(SUM(oi.subtotal), 0) AS amount
        FROM `ORDER` o
        JOIN `ORDER_ITEM`  oi ON oi.order_id   = o.order_id   AND oi.deleted_at IS NULL
        JOIN `LPG_VARIANT` lv ON lv.variant_id = oi.product_id
        JOIN `LPG_BRAND`   lb ON lb.lpg_id     = lv.lpg_id
        WHERE o.status     = 'delivered'
        AND o.deleted_at IS NULL
        AND o.order_date BETWEEN ? AND ?
        GROUP BY lb.lpg_id, lb.brand
        ORDER BY amount DESC
    ");
    $stmt->bind_param('ss', $month_start, $month_end);
    $stmt->execute();
    $brand_revenue       = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    $total_revenue_value = array_sum(array_column($brand_revenue, 'amount'));

    // CUSTOMER TIER DISTRIBUTION
    $result   = $conn->query("
        SELECT loyalty_tier, COUNT(*) AS cnt
        FROM `CUSTOMER`
        WHERE deleted_at IS NULL
        GROUP BY loyalty_tier
    ");
    $db_tiers = [];
    while ($row = $result->fetch_assoc()) {
        $db_tiers[$row['loyalty_tier']] = (int)$row['cnt'];
    }

    $tier_distribution = [];
    foreach (['Platinum', 'Gold', 'Silver', 'Bronze'] as $t) {
        $tier_distribution[] = [
            'tier'  => $t,
            'count' => $db_tiers[strtolower($t)] ?? 0,
        ];
    }
    ?>

    <div class="layout-wrapper">
        <?php include 'templates/sidebar.php'; ?>

        <main class="main-content">
            <div class="page-header">
                <div>
                    <h1>Reports</h1>
                    <p>Business performance metrics — <?= date('F Y') ?></p>
                </div>
            </div>

            <div class="report-grid">
                <?php foreach ($kpis as $kpi): ?>
                    <div class="kpi-card">
                        <p class="kpi-title" style="margin-top:0;font-size:0.85rem;font-weight:700;">
                            <?= htmlspecialchars($kpi['title']) ?>
                        </p>
                        <h2 class="kpi-value" style="font-size:2.2rem;margin:10px 0;text-align:left">
                            <?= htmlspecialchars($kpi['value']) ?>
                        </h2>
                        <p class="kpi-subtitle">
                            <?= htmlspecialchars($kpi['change']) ?>
                        </p>
                    </div>
                <?php endforeach; ?>
            </div>

            <div class="reports-flex-container">
                <div class="reports-card-section revenue-wide">
                    <div class="reports-card">
                        <h2 style="color:#2C3E50;margin-bottom:10px;">
                            Revenue by Brand — <?= date('F Y') ?>
                        </h2>
                        <?php if (empty($brand_revenue)): ?>
                            <p style="color:#888;">No delivered orders recorded this month yet.</p>
                        <?php else: ?>
                            <ul class="list-group">
                                <?php foreach ($brand_revenue as $brand):
                                    $percentage = ($total_revenue_value > 0)
                                        ? round(($brand['amount'] / $total_revenue_value) * 100)
                                        : 0;
                                ?>
                                    <li class="list-group-item brand-report-item">
                                        <div class="brand-info-row">
                                            <span class="item-title"><?= htmlspecialchars($brand['brand']) ?></span>
                                            <span class="item-val">
                                                ₱<?= number_format($brand['amount']) ?> · <?= $percentage ?>%
                                            </span>
                                        </div>
                                        <div class="item-progress-container full-width">
                                            <div class="item-progress-bar" style="width:<?= $percentage ?>%;"></div>
                                        </div>
                                    </li>
                                <?php endforeach; ?>
                            </ul>
                        <?php endif; ?>
                    </div>
                </div>

                <div class="reports-card-section tier-narrow">
                    <div class="reports-card">
                        <h3 style="color:#2C3E50;margin-bottom:10px;">Customer Tier Distribution</h3>
                        <ul class="list-group">
                            <?php foreach ($tier_distribution as $tier): ?>
                                <li class="list-group-item">
                                    <span class="badge" style="text-transform:capitalize;padding:5px 12px;font-weight:bold;font-size:0.8rem;">
                                        <?= htmlspecialchars($tier['tier']) ?>
                                    </span>
                                    <span class="item-val">
                                        <?= $tier['count'] ?> customer<?= ($tier['count'] !== 1) ? 's' : '' ?>
                                    </span>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    </div>
                </div>
            </div>
        </main>
    </div>

<?php
    $conn->close();
    include 'templates/footer.php';
?>