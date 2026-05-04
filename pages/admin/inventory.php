<?php
    require_once(__DIR__ . "/../../config/config.php");
    include(BASE_PATH . "pages/admin/templates/header.php");

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {

        $action = $_POST['action'] ?? '';

        // ADD BRAND 
        if ($action === 'add_brand') {

            $brand = $conn->real_escape_string(trim($_POST['brand']));
            $desc  = $conn->real_escape_string(trim($_POST['description']));

            $imagePath = null;

            if (isset($_FILES['brand_image']) && $_FILES['brand_image']['error'] === 0) {

                $uploadDir = __DIR__ . "/../../uploads/brands/";
                if (!is_dir($uploadDir)) {
                    mkdir($uploadDir, 0777, true);
                }

                $fileTmp = $_FILES['brand_image']['tmp_name'];
                $fileExt = strtolower(pathinfo($_FILES['brand_image']['name'], PATHINFO_EXTENSION));
                $allowed = ['jpg', 'jpeg', 'png', 'gif', 'webp'];

                if (!in_array($fileExt, $allowed)) {
                    die("Invalid file type.");
                }

                $fileName   = uniqid("brand_", true) . "." . $fileExt;
                $targetFile = $uploadDir . $fileName;

                if (move_uploaded_file($fileTmp, $targetFile)) {
                    $imagePath = "uploads/brands/" . $fileName;
                } else {
                    die("Failed to move uploaded file.");
                }
            } else {
                die("Image upload error: " . ($_FILES['brand_image']['error'] ?? 'No file'));
            }

            $stmt = $conn->prepare("INSERT INTO LPG_BRAND (brand, description, image_url) VALUES (?, ?, ?)");
            $stmt->bind_param("sss", $brand, $desc, $imagePath);

            if ($stmt->execute()) {
                header("Location: " . $_SERVER['PHP_SELF']);
                exit;
            } else {
                echo "Error: " . $stmt->error;
            }
            $stmt->close();
        }

        // ── ADD VARIANT 
        if ($action === 'add_variant') {

            $lpg_id        = (int) $_POST['lpg_id'];
            $type          = $conn->real_escape_string(trim($_POST['type']));
            $capacity      = (float) $_POST['capacity_kg'];
            $price         = (float) $_POST['price'];
            $reorder_level = (int) $_POST['reorder_level'];

            $stmt = $conn->prepare("
                INSERT INTO LPG_VARIANT (lpg_id, type, capacity_kg, price, reorder_level)
                VALUES (?, ?, ?, ?, ?)
            ");
            $stmt->bind_param("isddi", $lpg_id, $type, $capacity, $price, $reorder_level);

            if ($stmt->execute()) {
                header("Location: " . $_SERVER['PHP_SELF']);
                exit;
            } else {
                echo "Error: " . $stmt->error;
            }
            $stmt->close();
        }

        // REGISTER CYLINDER
        if ($action === 'add_cylinder') {

            $serial     = $conn->real_escape_string(trim($_POST['serial_number']));
            $variant_id = (int) $_POST['variant_id'];
            $condition  = $_POST['initial_condition'];
            $employee   = (int) $_POST['inspected_by'];

            // Validate ENUM value against schema
            $allowed_conditions = ['good', 'damaged', 'defective'];
            if (!in_array($condition, $allowed_conditions)) {
                die("Invalid condition value.");
            }

            // Validate variant exists
            $chkVariant = $conn->prepare("SELECT variant_id FROM LPG_VARIANT WHERE variant_id = ? AND deleted_at IS NULL");
            $chkVariant->bind_param("i", $variant_id);
            $chkVariant->execute();
            if ($chkVariant->get_result()->num_rows === 0) {
                die("Selected variant does not exist.");
            }
            $chkVariant->close();

            // Validate employee exists and is active
            $chkEmp = $conn->prepare("SELECT employee_id FROM EMPLOYEE WHERE employee_id = ? AND deleted_at IS NULL AND employment_status = 'active'");
            $chkEmp->bind_param("i", $employee);
            $chkEmp->execute();
            if ($chkEmp->get_result()->num_rows === 0) {
                die("Selected employee does not exist or is inactive.");
            }
            $chkEmp->close();

            // Check for duplicate serial number
            $chkSerial = $conn->prepare("SELECT lpg_inventory_id FROM LPG_INVENTORY WHERE serial_number = ? AND deleted_at IS NULL");
            $chkSerial->bind_param("s", $serial);
            $chkSerial->execute();
            if ($chkSerial->get_result()->num_rows > 0) {
                die("A cylinder with serial number '$serial' is already registered.");
            }
            $chkSerial->close();

            // Insert
            $stmt = $conn->prepare("
                INSERT INTO LPG_INVENTORY (lpg_variant_id, inspected_by, serial_number, `condition`, status)
                VALUES (?, ?, ?, ?, 'available')
            ");
            $stmt->bind_param("iiss", $variant_id, $employee, $serial, $condition);

            if ($stmt->execute()) {
                header("Location: " . $_SERVER['PHP_SELF']);
                exit;
            } else {
                echo "Error: " . $stmt->error;
            }
            $stmt->close();
        }
    }


    // FETCH CYLINDERS 
    $cylinders = [];

    $result = $conn->query("
        SELECT 
            inv.serial_number,
            CONCAT(br.brand, ' ', var.capacity_kg, 'kg ', var.type) AS variant,
            inv.condition,
            inv.status,
            inv.defect_type,
            CONCAT(u.first_name, ' ', u.last_name) AS inspector_name
        FROM LPG_INVENTORY inv
        LEFT JOIN LPG_VARIANT var ON inv.lpg_variant_id = var.variant_id
        LEFT JOIN LPG_BRAND br ON var.lpg_id = br.lpg_id
        LEFT JOIN EMPLOYEE emp ON inv.inspected_by = emp.employee_id
        LEFT JOIN USER u ON emp.user_id = u.user_id
        WHERE inv.deleted_at IS NULL
        ORDER BY inv.created_at DESC
    ");

    if ($result) {
        while ($row = $result->fetch_assoc()) {
            $cylinders[] = [
                'serial'    => $row['serial_number'],
                'variant'   => $row['variant'],
                'condition' => ucfirst($row['condition']),
                'status'    => ucfirst($row['status']),
                'defect'    => $row['defect_type'] ?? '-',
                'inspector' => $row['inspector_name'] ?? '-'
            ];
        }
    }


    // FETCH CONDITION LOGS
    $logs = [];

    $resultLogs = $conn->query("
        SELECT 
            inv.serial_number,
            log.previous_condition,
            log.new_condition,
            log.reason,
            log.created_at,
            CONCAT(u.first_name, ' ', u.last_name) AS changed_by_name
        FROM LPG_CONDITION_LOG log
        JOIN LPG_INVENTORY inv ON log.lpg_inventory_id = inv.lpg_inventory_id
        JOIN EMPLOYEE emp ON log.changed_by = emp.employee_id
        JOIN USER u ON emp.user_id = u.user_id
        ORDER BY log.created_at DESC
    ");

    if ($resultLogs) {
        while ($row = $resultLogs->fetch_assoc()) {
            $logs[] = [
                'serial' => $row['serial_number'],
                'prev'   => ucfirst($row['previous_condition']),
                'new'    => ucfirst($row['new_condition']),
                'reason' => $row['reason'],
                'by'     => $row['changed_by_name'],
                'date'   => date("Y-m-d", strtotime($row['created_at']))
            ];
        }
    }


    // FETCH VARIANTS for Register Cylinder dropdown
    $variants = [];
    $variantResult = $conn->query("
        SELECT v.variant_id, CONCAT(b.brand, ' ', v.capacity_kg, 'kg ', v.type) AS label
        FROM LPG_VARIANT v
        JOIN LPG_BRAND b ON v.lpg_id = b.lpg_id
        WHERE v.deleted_at IS NULL AND v.is_active = 1
        ORDER BY b.brand, v.capacity_kg
    ");
    if ($variantResult) {
        while ($row = $variantResult->fetch_assoc()) {
            $variants[] = $row;
        }
    }


    // FETCH EMPLOYEES for Register Cylinder dropdown
    $employees = [];
    $empResult = $conn->query("
        SELECT e.employee_id, CONCAT(u.first_name, ' ', u.last_name) AS full_name
        FROM EMPLOYEE e
        JOIN USER u ON e.user_id = u.user_id
        WHERE e.deleted_at IS NULL AND e.employment_status = 'active'
        ORDER BY u.last_name, u.first_name
    ");
    if ($empResult) {
        while ($row = $empResult->fetch_assoc()) {
            $employees[] = $row;
        }
    }
?>

<div class="layout-wrapper">
    <?php include 'templates/sidebar.php'; ?>
    
    <main class="main-content">
        <div class="page-header">
            <div>
                <h1>Cylinder Inventory</h1>
                <p>Track and manage LPG cylinders</p>
            </div>
            <div class="header-actions">
                <div class="search-container">
                    <img src="<?= BASE_URL ?>pages/admin/assets/images/search.svg" class="search-icon">
                    <input type="text" class="search-bar" placeholder="Search">
                </div>
            </div>
        </div>
        
        <div class="filters" style="display: flex; gap: 10px;">
            <button class="filter-btn active" id="tab-cylinders">Cylinders</button>
            <button class="filter-btn" id="tab-logs">Condition Logs</button>
            <button class="btn-icon" id="register-brand-btn" style="background:#26354a;color:white;border-radius:10px;padding:8px 15px;">
                + LPG Brand
            </button>
            <button class="btn-icon" id="register-variant-btn" style="background:#26354a;color:white;border-radius:10px;padding:8px 15px;">
                + LPG Variant
            </button>
            <button class="btn-icon" id="register-cylinder-btn" style="background:#26354a;color:white;border-radius:10px;padding:8px 15px;">
                + Register Cylinder
            </button>
        </div>

        <!-- CYLINDERS TABLE -->
        <div class="table-section" id="view-cylinders">
            <div style="overflow-x: auto;">
                <table>
                    <thead>
                        <tr>
                            <th>SERIAL NO.</th>
                            <th>VARIANT</th>
                            <th>CONDITION</th>
                            <th>STATUS</th>
                            <th>DEFECT</th>
                            <th>INSPECTOR</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($cylinders)): ?>
                            <tr><td colspan="6" style="text-align:center;color:#999;">No cylinders registered yet.</td></tr>
                        <?php else: ?>
                            <?php foreach ($cylinders as $item): ?>
                                <tr>
                                    <td><?= htmlspecialchars($item['serial']); ?></td>
                                    <td><?= htmlspecialchars($item['variant']); ?></td>
                                    <td><span class="badge"><?= htmlspecialchars($item['condition']); ?></span></td>
                                    <td><span class="badge" style="background:#A0C8EA;"><?= htmlspecialchars($item['status']); ?></span></td>
                                    <td><?= htmlspecialchars($item['defect']); ?></td>
                                    <td><?= htmlspecialchars($item['inspector']); ?></td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <!-- CONDITION LOGS TABLE -->
        <div class="table-section" id="view-logs" style="display:none;">
            <div style="overflow-x: auto;">
                <table>
                    <thead>
                        <tr>
                            <th>SERIAL NO.</th>
                            <th>PREVIOUS</th>
                            <th>NEW CONDITION</th>
                            <th>REASON</th>
                            <th>CHANGED BY</th>
                            <th>DATE</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($logs)): ?>
                            <tr><td colspan="6" style="text-align:center;color:#999;">No condition logs yet.</td></tr>
                        <?php else: ?>
                            <?php foreach ($logs as $log): ?>
                                <tr>
                                    <td><?= htmlspecialchars($log['serial']); ?></td>
                                    <td><span class="badge"><?= htmlspecialchars($log['prev']); ?></span></td>
                                    <td><span class="badge"><?= htmlspecialchars($log['new']); ?></span></td>
                                    <td style="max-width:300px;font-size:0.85rem;color:#666;">
                                        <?= htmlspecialchars($log['reason']); ?>
                                    </td>
                                    <td><?= htmlspecialchars($log['by']); ?></td>
                                    <td><?= htmlspecialchars($log['date']); ?></td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </main>
</div>


<!-- NEW LPG BRAND MODAL -->
<div class="modal-overlay" id="brand-modal">
    <div class="modal-container">
        <h2 class="modal-title" style="color:white;">Register LPG Brand</h2>
        <form method="POST" enctype="multipart/form-data">
            <input type="hidden" name="action" value="add_brand">
            <div class="form-group">
                <label>BRAND IMAGE</label>
                <input type="file" name="brand_image" accept="image/*" required>
            </div>
            <div class="form-group">
                <label>BRAND NAME</label>
                <input type="text" name="brand" required>
            </div>
            <div class="form-group">
                <label>DESCRIPTION</label>
                <input type="text" name="description">
            </div>
            <div class="modal-footer">
                <button type="button" class="btn-cancel" id="close-brand-modal">Cancel</button>
                <button type="submit" class="btn-submit">Save</button>
            </div>
        </form>
    </div>
</div>


<!-- NEW LPG VARIANT MODAL -->
<div class="modal-overlay" id="variant-modal">
    <div class="modal-container">
        <h2 class="modal-title" style="color:white;">Register LPG Variant</h2>
        <form method="POST">
            <input type="hidden" name="action" value="add_variant">
            <div class="form-group dropdown-group">
                <label>BRAND</label>
                <div class="select-container">
                    <select name="lpg_id">
                        <?php
                        $brands = $conn->query("SELECT lpg_id, brand FROM LPG_BRAND WHERE deleted_at IS NULL");
                        while ($b = $brands->fetch_assoc()):
                        ?>
                            <option value="<?= $b['lpg_id']; ?>"><?= htmlspecialchars($b['brand']); ?></option>
                        <?php endwhile; ?>
                    </select>
                </div>
            </div>
            <div class="form-group">
                <label>TYPE</label>
                <input type="text" name="type" placeholder="Refill / New Tank" required>
            </div>
            <div class="form-group">
                <label>CAPACITY (kg)</label>
                <input type="number" step="0.01" name="capacity_kg" required>
            </div>
            <div class="form-group">
                <label>PRICE</label>
                <input type="number" step="0.01" name="price" required>
            </div>
            <div class="form-group">
                <label>REORDER LEVEL</label>
                <input type="number" name="reorder_level" min="0" placeholder="Minimum stock before restock" required>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn-cancel" id="close-variant-modal">Cancel</button>
                <button type="submit" class="btn-submit">Save</button>
            </div>
        </form>
    </div>
</div>


<!-- REGISTER CYLINDER MODAL -->
<div class="modal-overlay" id="register-modal-overlay">
    <div class="modal-container">
        <h2 class="modal-title" style="color:white;">Register Cylinder</h2>
        <form method="POST">
            <!-- FIX: named action so the correct branch runs server-side -->
            <input type="hidden" name="action" value="add_cylinder">

            <div class="form-group">
                <label for="serial_number">SERIAL NUMBER</label>
                <input type="text" id="serial_number" name="serial_number"
                       placeholder="e.g. CYL-2024-001" required>
            </div>

            <div class="form-group dropdown-group">
                <label for="variant_id">VARIANT</label>
                <div class="select-container">
                    <!-- FIX: DB-driven, uses variant_id as value -->
                    <select id="variant_id" name="variant_id" required>
                        <option value="">-- Select Variant --</option>
                        <?php foreach ($variants as $v): ?>
                            <option value="<?= $v['variant_id']; ?>">
                                <?= htmlspecialchars($v['label']); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>

            <div class="form-group dropdown-group">
                <label for="initial_condition">INITIAL CONDITION</label>
                <div class="select-container">
                    <!-- FIX: values match ENUM('good','damaged','defective') in schema -->
                    <select id="initial_condition" name="initial_condition" required>
                        <option value="good">Good</option>
                        <option value="damaged">Damaged</option>
                        <option value="defective">Defective</option>
                    </select>
                </div>
            </div>

            <div class="form-group dropdown-group">
                <label for="inspected_by">INSPECTED BY</label>
                <div class="select-container">
                    <!-- FIX: DB-driven, uses employee_id as value -->
                    <select id="inspected_by" name="inspected_by" required>
                        <option value="">-- Select Employee --</option>
                        <?php foreach ($employees as $emp): ?>
                            <option value="<?= $emp['employee_id']; ?>">
                                <?= htmlspecialchars($emp['full_name']); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>

            <div class="modal-footer">
                <button type="button" class="btn-cancel" id="close-register-modal">Cancel</button>
                <button type="submit" class="btn-submit">Register</button>
            </div>
        </form>
    </div>
</div>


<script>
    document.addEventListener("DOMContentLoaded", function () {

        // Tab switching
        const btnCylinders  = document.getElementById('tab-cylinders');
        const btnLogs       = document.getElementById('tab-logs');
        const viewCylinders = document.getElementById('view-cylinders');
        const viewLogs      = document.getElementById('view-logs');

        btnCylinders.onclick = () => {
            btnCylinders.classList.add('active');
            btnLogs.classList.remove('active');
            viewCylinders.style.display = 'block';
            viewLogs.style.display = 'none';
        };
        btnLogs.onclick = () => {
            btnLogs.classList.add('active');
            btnCylinders.classList.remove('active');
            viewCylinders.style.display = 'none';
            viewLogs.style.display = 'block';
        };

        // Modal helpers
        function openModal(id)  { document.getElementById(id).style.display = 'block'; }
        function closeModal(id) { document.getElementById(id).style.display = 'none';  }

        document.getElementById('register-cylinder-btn').onclick = () => openModal('register-modal-overlay');
        document.getElementById('close-register-modal').onclick  = () => closeModal('register-modal-overlay');

        document.getElementById('register-brand-btn').onclick  = () => openModal('brand-modal');
        document.getElementById('close-brand-modal').onclick   = () => closeModal('brand-modal');

        document.getElementById('register-variant-btn').onclick = () => openModal('variant-modal');
        document.getElementById('close-variant-modal').onclick  = () => closeModal('variant-modal');

        // Close modals when clicking outside the container
        document.querySelectorAll('.modal-overlay').forEach(overlay => {
            overlay.addEventListener('click', function (e) {
                if (e.target === this) this.style.display = 'none';
            });
        });
    });
</script>

<?php include 'templates/footer.php'; ?>