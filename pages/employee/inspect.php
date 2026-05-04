<?php
    require_once(__DIR__ . "/../../config/config.php");
    include 'templates/header.php';
    include 'templates/sidebar.php';

    // AUTH: get logged-in employee
    $current_user_id = $_SESSION['user_id'] ?? 0;

    $empRow = mysqli_fetch_assoc(mysqli_query($conn,
        "SELECT employee_id FROM EMPLOYEE WHERE user_id = $current_user_id AND deleted_at IS NULL LIMIT 1"
    ));
    $employee_id = $empRow ? (int) $empRow['employee_id'] : 0;

    // HANDLE INSPECTION SUBMIT
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'submit_inspection') {
        $inventory_id   = (int)   $_POST['inventory_id'];
        $new_condition  = $conn->real_escape_string($_POST['new_condition']);   // good | damaged | defective
        $defect_type    = $conn->real_escape_string(trim($_POST['defect_type']  ?? ''));
        $notes          = $conn->real_escape_string(trim($_POST['notes']        ?? ''));

        // 1. Fetch current condition
        $row = mysqli_fetch_assoc(mysqli_query($conn,
            "SELECT `condition` FROM LPG_INVENTORY WHERE lpg_inventory_id = $inventory_id AND deleted_at IS NULL LIMIT 1"
        ));

        if ($row) {
            $prev_condition = $conn->real_escape_string($row['condition']);

            // 2. Update inventory condition (and defect_type, inspected_by)
            $defect_sql = $new_condition === 'defective'
                ? "defect_type = '$defect_type',"
                : "defect_type = NULL,";

            $conn->query("
                UPDATE LPG_INVENTORY
                SET `condition` = '$new_condition',
                    $defect_sql
                    inspected_by = $employee_id
                WHERE lpg_inventory_id = $inventory_id
            ");

            // 3. Append to condition log
            $conn->query("
                INSERT INTO LPG_CONDITION_LOG
                    (lpg_inventory_id, changed_by, previous_condition, new_condition, reason)
                VALUES
                    ($inventory_id, $employee_id, '$prev_condition', '$new_condition', '$notes')
            ");
        }

        header("Location: " . $_SERVER['PHP_SELF']);
        exit;
    }

    // FETCH CYLINDERS PENDING INSPECTION
    // "Inspection queue" = available or returned cylinders that need a look
    // We show cylinders whose status is 'available' or 'returned'
    $queueSql = "
        SELECT
            i.lpg_inventory_id,
            i.serial_number,
            i.`condition`,
            i.status,
            i.defect_type,
            CONCAT(b.brand, ' ', v.type, ' ', CAST(v.capacity_kg AS UNSIGNED), 'kg') AS description,
            (
                SELECT cl.new_condition
                FROM LPG_CONDITION_LOG cl
                WHERE cl.lpg_inventory_id = i.lpg_inventory_id
                ORDER BY cl.created_at DESC
                LIMIT 1
            ) AS last_logged_condition,
            (
                SELECT cl.reason
                FROM LPG_CONDITION_LOG cl
                WHERE cl.lpg_inventory_id = i.lpg_inventory_id
                ORDER BY cl.created_at DESC
                LIMIT 1
            ) AS last_reason
        FROM LPG_INVENTORY i
        JOIN LPG_VARIANT v  ON v.variant_id = i.lpg_variant_id AND v.deleted_at IS NULL
        JOIN LPG_BRAND   b  ON b.lpg_id     = v.lpg_id         AND b.deleted_at IS NULL
        WHERE i.deleted_at IS NULL
        AND i.status IN ('available', 'returned')
        ORDER BY i.status DESC, i.serial_number ASC
    ";

    $queueResult = mysqli_query($conn, $queueSql);
    $queue = [];
    while ($row = mysqli_fetch_assoc($queueResult)) {
        $queue[] = $row;
    }

    $total_queued    = count($queue);
    $total_inspected = (int) mysqli_fetch_assoc(mysqli_query($conn,
        "SELECT COUNT(*) AS c FROM LPG_CONDITION_LOG WHERE changed_by = $employee_id
        AND DATE(created_at) = CURDATE()"
    ))['c'];
    $total = $total_queued + $total_inspected;
?>

<main class="content-area">
    <div class="page-header">
        <div>
            <h1>Inspect Cylinders</h1>
            <p>Inspection queue</p>
        </div>
        <div class="header-actions">
            <span class="date-badge"><?= date('F j, Y') ?></span>
            <span class="shift-toggle"><i class="fas fa-circle"></i> On Shift</span>
        </div>
    </div>

    <div class="stats-grid" style="grid-template-columns: repeat(3, 1fr);">
        <div class="stat-card"><h2><?= $total_queued ?></h2><p>QUEUED</p></div>
        <div class="stat-card"><h2><?= $total_inspected ?></h2><p>INSPECTED TODAY</p></div>
        <div class="stat-card"><h2><?= $total ?></h2><p>TOTAL</p></div>
    </div>

    <?php if (empty($queue)): ?>
        <p style="color:#888; padding:20px;">No cylinders in the inspection queue.</p>
    <?php else: ?>
    <div class="dashboard-columns">
        <?php foreach ($queue as $cyl):
            $prevCondition   = $cyl['last_logged_condition'] ?? $cyl['condition'];
            $prevReason      = $cyl['last_reason'] ?? '';
            $statusLabel     = ucfirst($cyl['status']);
            $condBadgeStyle  = $prevCondition === 'defective' ? 'background:#a6cbe9;' : '';
            $condDisplay     = ucfirst($prevCondition);
        ?>
        <div class="col-card">
            <div class="card-header-flex">
                <h2><?= htmlspecialchars($cyl['serial_number']) ?></h2>
                <span class="badge-blue"><?= $statusLabel ?></span>
            </div>
            <p class="text-sm"><?= htmlspecialchars($cyl['description']) ?></p>
            <div class="list-item" style="background:#fafaf5;margin-top:10px;">
                <div style="width:100%;">
                    <label style="font-size:0.6rem;font-weight:bold;color:var(--dark-blue);">LAST CONDITION</label>
                    <div style="display:flex;justify-content:space-between;align-items:center;margin-top:5px;">
                        <span class="badge-blue" style="<?= $condBadgeStyle ?>"><?= $condDisplay ?></span>
                    </div>
                    <?php if ($prevReason): ?>
                        <p class="text-sm" style="margin-top:10px;color:#666;"><?= htmlspecialchars($prevReason) ?></p>
                    <?php endif; ?>
                </div>
            </div>
            <button
                class="btn-dark"
                style="width:100%;margin-top:15px;"
                onclick="openInspectModal(
                    <?= $cyl['lpg_inventory_id'] ?>,
                    '<?= htmlspecialchars(addslashes($cyl['serial_number'])) ?>',
                    '<?= $prevCondition ?>',
                    '<?= htmlspecialchars(addslashes($cyl['description'])) ?>'
                )"
            >
                <i class="fas fa-search"></i> Inspect This Cylinder
            </button>
        </div>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>
</main>

<!-- INSPECT MODAL -->
<div id="modalOverlay" class="modal-overlay" style="display:none;">
    <div class="modal-container">
        <div class="modal-header">
            <h2 id="modalTitle"></h2>
            <span class="close-modal" onclick="closeModalFunc()">&times;</span>
        </div>
        <div id="modalContent" class="modal-content"></div>
        <div id="modalFooter" class="modal-footer"></div>
    </div>
</div>

<script>
    let currentCondition  = 'good';
    let currentInventoryId = null;

    function openInspectModal(inventoryId, serial, prevCondition, description) {
        currentInventoryId = inventoryId;
        currentCondition   = 'good';

        document.getElementById('modalOverlay').style.display = 'flex';
        document.getElementById('modalTitle').textContent = `Inspect ${serial}`;

        renderInspectBody(serial, prevCondition, description);
    }

    function renderInspectBody(serial, prevCondition, description) {
        const content = document.getElementById('modalContent');
        const footer  = document.getElementById('modalFooter');

        const prevDisplay   = prevCondition.charAt(0).toUpperCase() + prevCondition.slice(1);
        const prevBadgeStyle = prevCondition === 'defective' ? 'background:#a6cbe9;' : '';

        content.innerHTML = `
            <div class="cylinder-info-banner">
                <div class="cylinder-info-header">
                    <div>
                        <strong>${serial}</strong><br>
                        <span style="font-size:0.8rem;color:#666;">${description}</span>
                    </div>
                </div>
                <span class="prev-condition-label">PREVIOUS CONDITION:</span>
                <span class="badge-blue" style="${prevBadgeStyle}">${prevDisplay}</span>
            </div>

            <label>NEW CONDITION</label>
            <div class="condition-toggle-container">
                <div class="toggle-btn toggle-good ${currentCondition === 'good' ? 'active' : ''}"
                    onclick="setCondition('good','${serial}','${prevCondition}','${description}')">
                    <i class="fas fa-check"></i> Good
                </div>
                <div class="toggle-btn toggle-defective ${currentCondition === 'defective' ? 'active' : ''}"
                    onclick="setCondition('defective','${serial}','${prevCondition}','${description}')">
                    <i class="fas fa-times"></i> Defective
                </div>
            </div>

            ${currentCondition === 'defective' ? `
                <div>
                    <label>DEFECTIVE TYPE</label>
                    <select class="modal-select" id="defect-type-select">
                        <option value="Valve Leak">Valve Leak</option>
                        <option value="Dented Body">Dented Body</option>
                        <option value="Rust/Corrosion">Rust/Corrosion</option>
                        <option value="Expired Tank">Expired Tank</option>
                    </select>
                </div>
            ` : ''}

            <div>
                <label>INSPECTION NOTES</label>
                <textarea class="modal-textarea" id="inspection-notes"
                    placeholder="Describe inspection findings in detail..."></textarea>
            </div>
        `;

        footer.innerHTML = `
            <button class="modal-btn modal-btn-secondary" onclick="closeModalFunc()">Cancel</button>
            <button class="modal-btn modal-btn-primary" onclick="submitInspection('${serial}')">
                ${currentCondition === 'good' ? 'Pass &amp; Save' : 'Mark Defective'}
            </button>
        `;
    }

    function setCondition(condition, serial, prev, desc) {
        currentCondition = condition;
        renderInspectBody(serial, prev, desc);
    }

    function submitInspection(serial) {
        const notes      = document.getElementById('inspection-notes')?.value ?? '';
        const defectType = document.getElementById('defect-type-select')?.value ?? '';

        const form = document.createElement('form');
        form.method = 'POST';
        form.action = '';

        const fields = {
            action:        'submit_inspection',
            inventory_id:  currentInventoryId,
            new_condition: currentCondition,
            defect_type:   defectType,
            notes:         notes
        };

        Object.entries(fields).forEach(([name, value]) => {
            const input = document.createElement('input');
            input.type  = 'hidden';
            input.name  = name;
            input.value = value;
            form.appendChild(input);
        });

        document.body.appendChild(form);
        form.submit();
    }

    function closeModalFunc() {
        document.getElementById('modalOverlay').style.display = 'none';
        currentCondition   = 'good';
        currentInventoryId = null;
    }

    window.onclick = function(e) {
        if (e.target === document.getElementById('modalOverlay')) closeModalFunc();
    };
</script>

<?php include(BASE_PATH . "pages/employee/templates/footer.php"); ?>