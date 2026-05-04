<?php
    require_once(__DIR__ . "/../../config/config.php");
    include(BASE_PATH . "pages/admin/templates/header.php");

    // SETTINGS
    $limit = 6; 
    $page = isset($_GET['page']) ? (int)$_GET['page'] : 1;
    $page = max($page, 1);
    $offset = ($page - 1) * $limit;
    $search = isset($_GET['search']) ? mysqli_real_escape_string($conn, $_GET['search']) : "";

    // SEARCH CONDITION
    $searchCondition = "";
    if (!empty($search)) {
        $searchCondition = "AND (
            u.first_name LIKE '%$search%' OR 
            u.last_name LIKE '%$search%' OR 
            u.email LIKE '%$search%'
        )";
    }

    // TOTAL COUNT (for pagination)
    $countQuery = "
        SELECT COUNT(*) as total
        FROM CUSTOMER c
        JOIN USER u ON c.user_id = u.user_id
        WHERE u.deleted_at IS NULL
        $searchCondition
    ";
    $countResult = mysqli_query($conn, $countQuery);
    $totalRows = mysqli_fetch_assoc($countResult)['total'];
    $totalPages = ceil($totalRows / $limit);

    // FETCH CUSTOMERS
    $query = "
        SELECT 
            u.first_name,
            u.last_name,
            u.email,
            c.loyalty_tier,
            c.loyalty_points
        FROM CUSTOMER c
        JOIN USER u ON c.user_id = u.user_id
        WHERE u.deleted_at IS NULL
        $searchCondition
        LIMIT $limit OFFSET $offset
    ";

    $result = mysqli_query($conn, $query);
?>

<div class="layout-wrapper">
    <?php include 'templates/sidebar.php'; ?>
    
    <main class="main-content">

        <!-- HEADER -->
        <div class="page-header">
            <div>
                <h1>Customers</h1>
                <p>Customer profiles and loyalty tiers</p>
            </div>

            <div class="header-actions">
                <form method="GET" class="search-container">
                    <img src="<?= BASE_URL ?>pages/admin/assets/images/search.svg" 
                         alt="search-icon" class="search-icon">

                    <input 
                        type="text" 
                        name="search"
                        class="search-bar" 
                        placeholder="Search"
                        value="<?= isset($_GET['search']) ? htmlspecialchars($_GET['search']) : '' ?>"
                    >
                </form>
            </div>
        </div>

        <!-- CUSTOMER GRID -->
        <div style="display:grid; grid-template-columns: repeat(auto-fill, minmax(300px, 1fr)); gap:20px;">

        <?php if (mysqli_num_rows($result) > 0): ?>
            <?php while ($row = mysqli_fetch_assoc($result)): 

                $initials = strtoupper($row['first_name'][0] . $row['last_name'][0]);
                $badges = ['Active', ucfirst($row['loyalty_tier'])];
                $percentage = ($row['loyalty_points'] / 5000) * 100;
            ?>

                <div class="kpi-card customer-card">
                    
                    <div class="customer-card-info">
                        <div class="customer-initials"><?= $initials ?></div>
                        <div>
                            <h3 style="font-size: 1rem; color: #2C3E50;">
                                <?= $row['first_name'] . ' ' . $row['last_name'] ?>
                            </h3>
                            <p style="font-size: 0.85rem; color: #666666;">
                                <?= $row['email'] ?>
                            </p>
                        </div>
                    </div>

                    <div style="display: flex; gap: 8px; margin-bottom: 20px;">
                        <?php foreach ($badges as $badge): ?>
                            <span class="badge"><?= $badge ?></span>
                        <?php endforeach; ?>
                    </div>

                    <div class="customer-points-header">
                        <h3>Loyalty Points</h3>
                        <span class="customer-points-value">
                            <?= number_format($row['loyalty_points']) ?> pts
                        </span>
                    </div>

                    <div class="progress-container">
                        <div class="progress-bar" style="width: <?= $percentage ?>%;"></div>
                    </div>

                </div>

            <?php endwhile; ?>
        <?php else: ?>
            <p>No customers found.</p>
        <?php endif; ?>

        </div>

        <!-- PAGINATION -->
        <div style="margin-top:20px; display:flex; gap:10px; flex-wrap:wrap;">
            <?php for ($i = 1; $i <= $totalPages; $i++): ?>
                <a 
                    href="?page=<?= $i ?>&search=<?= urlencode($search) ?>" 
                    style="
                        padding:8px 12px; 
                        background: <?= ($i == $page) ? '#2C3E50' : '#ecf0f1' ?>;
                        color: <?= ($i == $page) ? '#fff' : '#333' ?>;
                        border-radius:6px;
                        text-decoration:none;
                    "
                >
                    <?= $i ?>
                </a>
            <?php endfor; ?>
        </div>

    </main>
</div>

<?php include 'templates/footer.php'; ?>