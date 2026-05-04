<?php
    require_once(__DIR__ . "/../../config/config.php");
    include(BASE_PATH . "pages/admin/templates/header.php");

    // HANDLE EDIT BRAND
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'edit_brand') {
        $lpg_id = (int) $_POST['lpg_id'];
        $brand  = $conn->real_escape_string(trim($_POST['brand']));
        $desc   = $conn->real_escape_string(trim($_POST['description']));

        $imageSql = "";

        if (isset($_FILES['brand_image']) && $_FILES['brand_image']['error'] === 0) {
            $uploadDir = __DIR__ . "/../../uploads/brands/";
            if (!is_dir($uploadDir)) mkdir($uploadDir, 0777, true);

            $fileTmp = $_FILES['brand_image']['tmp_name'];
            $fileExt = strtolower(pathinfo($_FILES['brand_image']['name'], PATHINFO_EXTENSION));
            $allowed = ['jpg', 'jpeg', 'png', 'gif', 'webp'];

            if (!in_array($fileExt, $allowed)) die("Invalid file type.");

            $fileName   = uniqid("brand_", true) . "." . $fileExt;
            $targetFile = $uploadDir . $fileName;

            if (move_uploaded_file($fileTmp, $targetFile)) {
                $newImagePath = "uploads/brands/" . $fileName;
                $imageSql = ", image_url = '$newImagePath'";
            }
        }

        $stmt = $conn->prepare("UPDATE LPG_BRAND SET brand = ?, description = ? $imageSql WHERE lpg_id = ?");
        $stmt->bind_param("ssi", $brand, $desc, $lpg_id);

        if ($stmt->execute()) {
            header("Location: " . $_SERVER['PHP_SELF'] . ($search !== '' ? '?search=' . urlencode($search) : ''));
            exit;
        } else {
            echo "Error: " . $stmt->error;
        }
        $stmt->close();
    }

    // HANDLE EDIT VARIANTS
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'edit_variants') {
        $variant_ids   = $_POST['variant_id']     ?? [];
        $types         = $_POST['variant_type']   ?? [];
        $capacities    = $_POST['capacity_kg']    ?? [];
        $prices        = $_POST['price']          ?? [];
        $reorders      = $_POST['reorder_level']  ?? [];
        $is_actives    = $_POST['variant_active'] ?? [];

        foreach ($variant_ids as $idx => $vid) {
            $vid          = (int) $vid;
            $type         = $conn->real_escape_string(trim($types[$idx] ?? ''));
            $capacity     = (float) ($capacities[$idx] ?? 0);
            $price        = (float) ($prices[$idx]     ?? 0);
            $reorder      = (int)   ($reorders[$idx]   ?? 0);
            $is_active    = isset($is_actives[$idx]) ? 1 : 0;

            $conn->query("
                UPDATE LPG_VARIANT
                SET type          = '$type',
                    capacity_kg   = $capacity,
                    price         = $price,
                    reorder_level = $reorder,
                    is_active     = $is_active
                WHERE variant_id  = $vid
            ");
        }

        $redirect_search = trim($_POST['search'] ?? '');
        header("Location: " . $_SERVER['PHP_SELF'] . ($redirect_search !== '' ? '?search=' . urlencode($redirect_search) : ''));
        exit;
    }

    // FETCH BRANDS
    $search = trim($_GET['search'] ?? '');

    $brandSql = "SELECT * FROM LPG_BRAND WHERE deleted_at IS NULL ORDER BY brand ASC";
    $brandResult = mysqli_query($conn, $brandSql);

    $brands = [];
    while ($brand = mysqli_fetch_assoc($brandResult)) {
        $lpg_id = (int) $brand['lpg_id'];

        $variantSql = "
            SELECT
                v.*,
                COUNT(i.lpg_inventory_id) AS available_count
            FROM LPG_VARIANT v
            LEFT JOIN LPG_INVENTORY i
                ON  i.lpg_variant_id = v.variant_id
                AND i.status         = 'available'
                AND i.deleted_at     IS NULL
            WHERE v.lpg_id     = $lpg_id
              AND v.deleted_at IS NULL
            GROUP BY v.variant_id
            ORDER BY v.capacity_kg ASC
        ";

        $variantResult = mysqli_query($conn, $variantSql);
        $brand['variants'] = [];
        while ($variant = mysqli_fetch_assoc($variantResult)) {
            $brand['variants'][] = $variant;
        }

        $brands[] = $brand;
    }

    if ($search !== '') {
        $brands = array_filter($brands, function ($b) use ($search) {
            return stripos($b['brand'], $search) !== false
                || stripos($b['description'], $search) !== false;
        });
    }
?>

<div class="layout-wrapper">
    <?php include 'templates/sidebar.php'; ?>

    <main class="main-content">
        <div class="page-header">
            <div>
                <h1>Product Catalog</h1>
                <p>Brands and variants</p>
            </div>
            <div class="header-actions">
                <form method="GET" style="display:contents;">
                    <div class="search-container">
                        <img src="<?= BASE_URL ?>pages/admin/assets/images/search.svg" alt="search-icon" class="search-icon">
                        <input
                            type="text"
                            name="search"
                            class="search-bar"
                            placeholder="Search brands..."
                            value="<?= htmlspecialchars($search) ?>"
                            onchange="this.form.submit()"
                        >
                    </div>
                </form>
            </div>
        </div>

        <?php if (empty($brands)): ?>
            <p style="color: #888; padding: 20px;">No brands found.</p>

        <?php else: foreach ($brands as $brand): ?>

        <div class="catalog-brand-card">
            <div class="brand-header">
                <div>
                    <h2><?= htmlspecialchars($brand['brand']) ?></h2>
                    <p><?= htmlspecialchars($brand['description'] ?? '') ?></p>
                </div>
                <div style="display:flex;align-items:center;gap:8px;">
                    <?php if ($brand['is_active']): ?>
                        <span class="badge">Active</span>
                    <?php else: ?>
                        <span class="badge badge-inactive">Inactive</span>
                    <?php endif; ?>

                    <!-- Edit Brand → opens modal (passes variants as JSON too) -->
                    <button
                        class="btn-view"
                        onclick="openEditBrand(
                            <?= $brand['lpg_id'] ?>,
                            <?= htmlspecialchars(json_encode($brand['brand'])) ?>,
                            <?= htmlspecialchars(json_encode($brand['description'] ?? '')) ?>,
                            <?= htmlspecialchars(json_encode($brand['variants'])) ?>
                        )"
                    >Edit Brand</button>
                </div>
            </div>

            <?php if (empty($brand['variants'])): ?>
                <p style="color: #aaa; padding: 10px 0;">No variants for this brand.</p>

            <?php else: ?>
            <div class="variant-grid">
                <?php foreach ($brand['variants'] as $v):
                    $available    = (int) $v['available_count'];
                    $reorderLevel = (int) $v['reorder_level'];
                    $isLow        = $available <= $reorderLevel;
                    $stockLabel   = $isLow ? 'LOW' : 'OK';
                    $priceFormatted = '₱' . number_format($v['price'], 0);
                    $capacityDisplay = (int) $v['capacity_kg'];
                ?>
                <div class="variant-card">
                    <?php if ($v['is_active']): ?>
                        <span class="badge">Active</span>
                    <?php else: ?>
                        <span class="badge badge-inactive">Inactive</span>
                    <?php endif; ?>

                    <div class="variant-title"><?= htmlspecialchars($v['type']) ?></div>
                    <div class="variant-sub"><?= $capacityDisplay ?>kg cylinder</div>
                    <div class="variant-price"><?= $priceFormatted ?></div>
                    <div class="variant-stock">
                        <?= $available ?> available -
                        <strong style="color: <?= $isLow ? '#e74c3c' : '#27ae60' ?>;">
                            <?= $stockLabel ?>
                        </strong><br>
                        Reorder at: <?= $reorderLevel ?>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>

        </div>

        <?php endforeach; endif; ?>

    </main>
</div>


<!-- ── EDIT BRAND MODAL ───────────────────────────────────────── -->
<div class="modal-overlay" id="edit-brand-modal" style="display:none;">
    <div class="modal-container" style="max-width:680px;width:100%;">
        <h2 class="modal-title" style="color:white;">Edit Brand</h2>

        <!-- Brand fields -->
        <form method="POST" enctype="multipart/form-data" id="edit-brand-form">
            <input type="hidden" name="action" value="edit_brand">
            <input type="hidden" name="lpg_id" id="edit-brand-id">
            <input type="hidden" name="search" value="<?= htmlspecialchars($search) ?>">

            <div class="form-group">
                <label>BRAND NAME</label>
                <input type="text" name="brand" id="edit-brand-name" required>
            </div>

            <div class="form-group">
                <label>DESCRIPTION</label>
                <input type="text" name="description" id="edit-brand-desc">
            </div>

            <div class="form-group">
                <label>BRAND IMAGE <span style="font-weight:400;font-size:0.8rem;">(leave empty to keep current)</span></label>
                <input type="file" name="brand_image" accept="image/*">
            </div>

            <div class="modal-footer">
                <button type="button" class="btn-cancel" onclick="closeEditBrand()">Cancel</button>
                <button type="submit" class="btn-submit">Save Brand</button>
            </div>
        </form>

        <hr style="border-color:rgba(255,255,255,0.15);margin:20px 0;">

        <!-- Variants section -->
        <h3 style="color:white;margin:0 0 14px;">Edit Variants</h3>
        <form method="POST" id="edit-variants-form">
            <input type="hidden" name="action" value="edit_variants">
            <input type="hidden" name="search" value="<?= htmlspecialchars($search) ?>">

            <div id="variants-list" style="display:flex;flex-direction:column;gap:12px;"></div>

            <div class="modal-footer" style="margin-top:16px;">
                <button type="button" class="btn-cancel" onclick="closeEditBrand()">Cancel</button>
                <button type="submit" class="btn-submit">Save Variants</button>
            </div>
        </form>
    </div>
</div>


<script>
    function openEditBrand(id, name, desc, variants) {
        // Brand fields
        document.getElementById('edit-brand-id').value   = id;
        document.getElementById('edit-brand-name').value = name;
        document.getElementById('edit-brand-desc').value = desc;

        // Build variant rows
        const container = document.getElementById('variants-list');
        container.innerHTML = '';

        if (!variants || variants.length === 0) {
            container.innerHTML = '<p style="color:#aaa;">No variants for this brand.</p>';
        } else {
            variants.forEach(function(v) {
                const isActive = parseInt(v.is_active) === 1;
                const capacity = parseFloat(v.capacity_kg) % 1 === 0
                    ? parseInt(v.capacity_kg)
                    : parseFloat(v.capacity_kg);

                const row = document.createElement('div');
                row.style.cssText = 'background:rgba(255,255,255,0.05);border-radius:8px;padding:14px;display:grid;grid-template-columns:1fr 80px 100px 90px auto;gap:10px;align-items:end;';
                row.innerHTML = `
                    <input type="hidden" name="variant_id[]" value="${v.variant_id}">
                    <div class="form-group" style="margin:0;">
                        <label style="font-size:0.7rem;">TYPE</label>
                        <input type="text" name="variant_type[]" value="${escHtml(v.type)}" required style="width:100%;">
                    </div>
                    <div class="form-group" style="margin:0;">
                        <label style="font-size:0.7rem;">KG</label>
                        <input type="number" name="capacity_kg[]" value="${capacity}" step="0.01" min="0" required style="width:100%;">
                    </div>
                    <div class="form-group" style="margin:0;">
                        <label style="font-size:0.7rem;">PRICE (₱)</label>
                        <input type="number" name="price[]" value="${parseFloat(v.price).toFixed(2)}" step="0.01" min="0" required style="width:100%;">
                    </div>
                    <div class="form-group" style="margin:0;">
                        <label style="font-size:0.7rem;">REORDER AT</label>
                        <input type="number" name="reorder_level[]" value="${v.reorder_level}" min="0" required style="width:100%;">
                    </div>
                    <div class="form-group" style="margin:0;text-align:center;">
                        <label style="font-size:0.7rem;">ACTIVE</label>
                        <input type="checkbox" name="variant_active[${v.variant_id}]" value="1" ${isActive ? 'checked' : ''} style="width:18px;height:18px;margin-top:8px;display:block;margin-inline:auto;">
                    </div>
                `;
                container.appendChild(row);
            });
        }

        document.getElementById('edit-brand-modal').style.display = 'block';
    }

    function closeEditBrand() {
        document.getElementById('edit-brand-modal').style.display = 'none';
    }

    function escHtml(str) {
        const d = document.createElement('div');
        d.appendChild(document.createTextNode(str));
        return d.innerHTML;
    }

    document.getElementById('edit-brand-modal').addEventListener('click', function (e) {
        if (e.target === this) closeEditBrand();
    });
</script>

<?php include 'templates/footer.php'; ?>