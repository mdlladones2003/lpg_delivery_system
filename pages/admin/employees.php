<?php
    require_once(__DIR__ . "/../../config/config.php");
    include(BASE_PATH . "pages/admin/templates/header.php");

    $form_error   = '';
    $form_success = '';

    // Fetch single employee data for Edit modal
    if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['fetch_employee'])) {
        $employee_id = (int)$_GET['fetch_employee'];

        $stmt = $conn->prepare("
            SELECT
                e.employee_id,
                u.first_name,
                u.last_name,
                u.email,
                u.phone,
                e.position,
                e.employment_status,
                COALESCE(e.vehicle_number, '')                               AS vehicle_number,
                COALESCE(e.license_number, '')                               AS license_number,
                COALESCE(DATE_FORMAT(e.license_expiry_date, '%Y-%m-%d'), '') AS license_expiry_date
            FROM EMPLOYEE e
            JOIN USER u ON u.user_id = e.user_id
            WHERE e.employee_id = ?
            AND e.deleted_at IS NULL
            AND u.deleted_at IS NULL
            LIMIT 1
        ");
        $stmt->bind_param('i', $employee_id);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        header('Content-Type: application/json');
        echo $row
            ? json_encode(['success' => true,  'data'    => $row])
            : json_encode(['success' => false, 'message' => 'Employee not found.']);
        exit;
    }

    // Add Employee
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'add_employee') {
        $first_name     = trim($_POST['first_name']          ?? '');
        $last_name      = trim($_POST['last_name']           ?? '');
        $email          = trim($_POST['email']               ?? '');
        $password       =      $_POST['password']            ?? '';
        $phone          = trim($_POST['phone']               ?? '') ?: null;
        $position       = trim($_POST['position']            ?? '');
        $vehicle_number = trim($_POST['vehicle_number']      ?? '') ?: null;
        $license_number = trim($_POST['license_number']      ?? '') ?: null;
        $license_expiry = trim($_POST['license_expiry_date'] ?? '') ?: null;

        if (!$first_name || !$last_name || !$email || !$password || !$position) {
            $form_error = 'Please fill in all required fields.';
        } else {
            $password_hash = password_hash($password, PASSWORD_BCRYPT);

            $stmt = $conn->prepare("
                INSERT INTO USER (first_name, last_name, email, password_hash, phone, role_type, status)
                VALUES (?, ?, ?, ?, ?, 'employee', 'active')
            ");
            $stmt->bind_param('sssss', $first_name, $last_name, $email, $password_hash, $phone);

            if ($stmt->execute()) {
                $user_id = $conn->insert_id;
                $stmt->close();

                $stmt2 = $conn->prepare("
                    INSERT INTO EMPLOYEE (user_id, position, employment_status, vehicle_number, license_number, license_expiry_date)
                    VALUES (?, ?, 'active', ?, ?, ?)
                ");
                $stmt2->bind_param('issss', $user_id, $position, $vehicle_number, $license_number, $license_expiry);

                if ($stmt2->execute()) {
                    $form_success = 'Employee added successfully.';
                } else {
                    $form_error = 'Database error: ' . $stmt2->error;
                }
                $stmt2->close();
            } else {
                $form_error = ($conn->errno === 1062)
                    ? 'That email address is already in use.'
                    : 'Database error: ' . $stmt->error;
                $stmt->close();
            }
        }
    }

    // Edit Employee
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'edit_employee') {
        $employee_id    = (int) ($_POST['employee_id']        ?? 0);
        $first_name     = trim($_POST['first_name']           ?? '');
        $last_name      = trim($_POST['last_name']            ?? '');
        $email          = trim($_POST['email']                ?? '');
        $phone          = trim($_POST['phone']                ?? '') ?: null;
        $position       = trim($_POST['position']             ?? '');
        $vehicle_number = trim($_POST['vehicle_number']       ?? '') ?: null;
        $license_number = trim($_POST['license_number']       ?? '') ?: null;
        $license_expiry = trim($_POST['license_expiry_date']  ?? '') ?: null;
        $new_password   =      $_POST['password']             ?? '';

        if (!$employee_id || !$first_name || !$last_name || !$email || !$position) {
            $form_error = 'Please fill in all required fields.';
        } else {
            if ($new_password !== '') {
                $password_hash = password_hash($new_password, PASSWORD_BCRYPT);
                $stmt = $conn->prepare("
                    UPDATE USER u
                    JOIN EMPLOYEE e ON e.user_id = u.user_id
                    SET u.first_name    = ?,
                        u.last_name     = ?,
                        u.email         = ?,
                        u.phone         = ?,
                        u.password_hash = ?
                    WHERE e.employee_id = ?
                ");
                $stmt->bind_param('sssssi', $first_name, $last_name, $email, $phone, $password_hash, $employee_id);
            } else {
                $stmt = $conn->prepare("
                    UPDATE USER u
                    JOIN EMPLOYEE e ON e.user_id = u.user_id
                    SET u.first_name = ?,
                        u.last_name  = ?,
                        u.email      = ?,
                        u.phone      = ?
                    WHERE e.employee_id = ?
                ");
                $stmt->bind_param('ssssi', $first_name, $last_name, $email, $phone, $employee_id);
            }

            $ok    = $stmt->execute();
            $err   = $stmt->error;
            $errno = $conn->errno;
            $stmt->close();

            if (!$ok) {
                $form_error = ($errno === 1062)
                    ? 'That email address is already in use by another account.'
                    : 'Database error: ' . $err;
            } else {
                $stmt2 = $conn->prepare("
                    UPDATE EMPLOYEE
                    SET position            = ?,
                        vehicle_number      = ?,
                        license_number      = ?,
                        license_expiry_date = ?
                    WHERE employee_id = ?
                ");
                $stmt2->bind_param('ssssi', $position, $vehicle_number, $license_number, $license_expiry, $employee_id);

                if ($stmt2->execute()) {
                    $form_success = 'Employee updated successfully.';
                } else {
                    $form_error = 'Database error: ' . $stmt2->error;
                }
                $stmt2->close();
            }
        }
    }

    // Toggle employee status
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'toggle_status') {
        $employee_id = (int)($_POST['employee_id'] ?? 0);
        $new_status  = $_POST['new_status'] ?? '';

        if ($employee_id && in_array($new_status, ['active', 'on_leave', 'terminated'])) {
            $stmt = $conn->prepare("UPDATE EMPLOYEE SET employment_status = ? WHERE employee_id = ?");
            $stmt->bind_param('si', $new_status, $employee_id);
            $stmt->execute();
            $stmt->close();

            $user_status = ($new_status === 'active') ? 'active' : 'inactive';
            $stmt2 = $conn->prepare("
                UPDATE USER u
                JOIN EMPLOYEE e ON e.user_id = u.user_id
                SET u.status = ?
                WHERE e.employee_id = ?
            ");
            $stmt2->bind_param('si', $user_status, $employee_id);
            if (!$stmt2->execute()) {
                $form_error = 'Could not update status: ' . $stmt2->error;
            }
            $stmt2->close();
        }

        if (!$form_error) {
            header('Location: ' . $_SERVER['PHP_SELF']);
            exit;
        }
    }

    // Fetch all employees for the table
    $employees = [];
    $result = $conn->query("
        SELECT
            e.employee_id,
            CONCAT(u.first_name, ' ', u.last_name)                          AS name,
            e.position,
            e.employment_status,
            COALESCE(e.vehicle_number, '-')                                  AS vehicle,
            COALESCE(DATE_FORMAT(e.license_expiry_date, '%Y-%m-%d'), 'N/A') AS license_expiry
        FROM EMPLOYEE e
        JOIN USER u ON u.user_id = e.user_id
        WHERE e.deleted_at IS NULL AND u.deleted_at IS NULL
        ORDER BY e.employee_id DESC
    ");

    if ($result) {
        while ($row = $result->fetch_assoc()) {
            $employees[] = $row;
        }
        $result->free();
    } else {
        $form_error = 'Could not load employees: ' . $conn->error;
    }
?>
<div class="layout-wrapper">
    <?php include 'templates/sidebar.php'; ?>

    <main class="main-content">
        <div class="page-header">
            <div>
                <h1>Employees</h1>
                <p>Staff, drivers and inspectors</p>
            </div>
            <div class="header-actions">
                <button class="btn-icon" id="add-employee-btn"
                    style="border:none;background-color:#26354a;display:flex;align-items:center;gap:6px;">
                    + Add Employee
                </button>
                <div class="search-container">
                    <img src="<?= BASE_URL ?>pages/admin/assets/images/search.svg" alt="search-icon" class="search-icon">
                    <input type="text" id="employee-search" class="search-bar" placeholder="Search employee...">
                </div>
            </div>
        </div>

        <?php if ($form_error): ?>
            <div class="alert alert-error" style="color:#c0392b;background:#fdecea;padding:10px 16px;border-radius:6px;margin-bottom:12px;">
                <?= htmlspecialchars($form_error) ?>
            </div>
        <?php endif; ?>
        <?php if ($form_success): ?>
            <div class="alert alert-success" style="color:#27ae60;background:#eafaf1;padding:10px 16px;border-radius:6px;margin-bottom:12px;">
                <?= htmlspecialchars($form_success) ?>
            </div>
        <?php endif; ?>

        <div class="table-section">
            <div style="overflow-x:auto;">
                <table>
                    <thead>
                        <tr>
                            <th>EMPLOYEE ID</th>
                            <th>NAME</th>
                            <th>POSITION</th>
                            <th>STATUS</th>
                            <th>VEHICLE</th>
                            <th>LICENSE EXPIRY</th>
                            <th>ACTION</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($employees)): ?>
                            <tr><td colspan="7" style="text-align:center;padding:20px;">No employees found.</td></tr>
                        <?php endif; ?>
                        <?php foreach ($employees as $emp): ?>
                            <tr>
                                <td>EMP<?= str_pad($emp['employee_id'], 3, '0', STR_PAD_LEFT) ?></td>
                                <td><?= htmlspecialchars($emp['name']) ?></td>
                                <td><span class="badge" style="text-transform:capitalize;"><?= htmlspecialchars($emp['position']) ?></span></td>
                                <td><span class="badge" style="text-transform:capitalize;"><?= htmlspecialchars($emp['employment_status']) ?></span></td>
                                <td><?= htmlspecialchars($emp['vehicle']) ?></td>
                                <td><?= htmlspecialchars($emp['license_expiry']) ?></td>
                                <td>
                                    <button class="btn-view btn-edit-employee"
                                        data-id="<?= $emp['employee_id'] ?>"
                                        style="font-size:0.8rem;background-color:#8AB4D9;color:#2C3E50;">
                                        Edit
                                    </button>
                                    <form method="POST" style="display:inline;">
                                        <input type="hidden" name="action"      value="toggle_status">
                                        <input type="hidden" name="employee_id" value="<?= $emp['employee_id'] ?>">
                                        <input type="hidden" name="new_status"
                                            value="<?= $emp['employment_status'] === 'active' ? 'terminated' : 'active' ?>">
                                        <button type="submit" class="btn-view"
                                            style="font-size:0.8rem;border-color:#2C3E50;color:#2C3E50;">
                                            <?= $emp['employment_status'] === 'active' ? 'Deactivate' : 'Activate' ?>
                                        </button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </main>
</div>

<!-- Add / Edit Employee Modal  (shared) -->
<div class="modal-overlay" id="add-employee-modal-overlay" style="display:none;">
    <div class="modal-container" id="add-employee-modal">

        <h2 class="modal-title" id="modal-title">Add Employee</h2>

        <form id="add-employee-form" action="" method="POST">
            <input type="hidden" name="action"      id="form-action"      value="add_employee">
            <input type="hidden" name="employee_id" id="form-employee-id" value="">

            <div class="form-row two-columns">
                <div class="form-group">
                    <label for="first_name">FIRST NAME</label>
                    <input type="text" id="first_name" name="first_name" placeholder="First" required>
                </div>
                <div class="form-group">
                    <label for="last_name">LAST NAME</label>
                    <input type="text" id="last_name" name="last_name" placeholder="Last" required>
                </div>
            </div>

            <div class="form-row single-column">
                <div class="form-group dropdown-group">
                    <label for="position">POSITION</label>
                    <div class="select-container">
                        <select id="position" name="position" required>
                            <option value="">-- Select Position --</option>
                            <option value="Driver">Driver</option>
                            <option value="Inspector">Inspector</option>
                            <option value="Dispatcher">Dispatcher</option>
                            <option value="Manager">Manager</option>
                        </select>
                    </div>
                </div>
            </div>

            <div id="driver-fields" style="display:none;">
                <div class="form-row single-column">
                    <div class="form-group">
                        <label for="vehicle_number">VEHICLE NUMBER</label>
                        <input type="text" id="vehicle_number" name="vehicle_number" placeholder="e.g. ABC-1234">
                    </div>
                </div>
                <div class="form-row two-columns">
                    <div class="form-group">
                        <label for="license_number">LICENSE NUMBER</label>
                        <input type="text" id="license_number" name="license_number" placeholder="e.g. N01-23-456789">
                    </div>
                    <div class="form-group">
                        <label for="license_expiry_date">LICENSE EXPIRY DATE</label>
                        <input type="date" id="license_expiry_date" name="license_expiry_date">
                    </div>
                </div>
            </div>

            <div class="form-row two-columns">
                <div class="form-group">
                    <label for="email">EMAIL</label>
                    <input type="email" id="email" name="email" placeholder="employee@gmail.com" required>
                </div>
                <div class="form-group">
                    <label for="password" id="password-label">PASSWORD</label>
                    <input type="password" id="password" name="password" placeholder="••••••••">
                </div>
            </div>

            <div class="form-row single-column">
                <div class="form-group">
                    <label for="phone">PHONE</label>
                    <input type="tel" id="phone" name="phone" placeholder="09XXXXXXXXX">
                </div>
            </div>

            <div class="modal-footer">
                <button type="button" class="btn-cancel" id="cancel-modal">Cancel</button>
                <button type="submit" class="btn-submit" id="modal-submit-btn">Add Employee</button>
            </div>
        </form>
    </div>
</div>

<script>
    document.addEventListener("DOMContentLoaded", function () {
        const modalOverlay   = document.getElementById("add-employee-modal-overlay");
        const addBtn         = document.getElementById("add-employee-btn");
        const cancelBtn      = document.getElementById("cancel-modal");
        const form           = document.getElementById("add-employee-form");
        const positionSel    = document.getElementById("position");
        const driverFields   = document.getElementById("driver-fields");
        const modalTitle     = document.getElementById("modal-title");
        const formAction     = document.getElementById("form-action");
        const formEmpId      = document.getElementById("form-employee-id");
        const passwordInput  = document.getElementById("password");
        const passwordLabel  = document.getElementById("password-label");
        const submitBtn      = document.getElementById("modal-submit-btn");
        const driverInputIds = ["vehicle_number", "license_number", "license_expiry_date"];
        const searchInput = document.getElementById("employee-search");

        searchInput.addEventListener("keyup", function () {
            const keyword = this.value.toLowerCase();
            const rows = document.querySelectorAll("tbody tr");

            rows.forEach(function (row) {
                const text = row.innerText.toLowerCase();

                if (text.includes(keyword)) {
                    row.style.display = "";
                } else {
                    row.style.display = "none";
                }
            });
        });

        function toggleDriverFields(force) {
            const show = (force !== undefined) ? force : (positionSel.value === "Driver");
            driverFields.style.display = show ? "block" : "none";
            driverInputIds.forEach(function (id) {
                const el = document.getElementById(id);
                if (el) el.required = show;
            });
        }
        positionSel.addEventListener("change", function () { toggleDriverFields(); });

        function setAddMode() {
            modalTitle.textContent    = "Add Employee";
            formAction.value          = "add_employee";
            formEmpId.value           = "";
            submitBtn.textContent     = "Add Employee";
            passwordLabel.textContent = "PASSWORD";
            passwordInput.required    = true;
            passwordInput.placeholder = "••••••••";
        }

        function setEditMode(data) {
            modalTitle.textContent    = "Edit Employee";
            formAction.value          = "edit_employee";
            formEmpId.value           = data.employee_id;
            submitBtn.textContent     = "Save Changes";
            passwordLabel.textContent = "NEW PASSWORD (leave blank to keep current)";
            passwordInput.required    = false;
            passwordInput.placeholder = "Leave blank to keep current";
            passwordInput.value       = "";

            document.getElementById("first_name").value = data.first_name;
            document.getElementById("last_name").value  = data.last_name;
            document.getElementById("email").value      = data.email;
            document.getElementById("phone").value      = data.phone || "";

            positionSel.value = data.position;
            const isDriver = data.position === "Driver";
            toggleDriverFields(isDriver);

            if (isDriver) {
                document.getElementById("vehicle_number").value      = data.vehicle_number      || "";
                document.getElementById("license_number").value      = data.license_number      || "";
                document.getElementById("license_expiry_date").value = data.license_expiry_date || "";
            }
        }

        function resetForm() {
            form.reset();
            driverFields.style.display = "none";
            driverInputIds.forEach(function (id) {
                const el = document.getElementById(id);
                if (el) el.required = false;
            });
        }

        function openModal()  { modalOverlay.style.display = "flex"; }
        function closeModal() { modalOverlay.style.display = "none"; resetForm(); }

        if (addBtn) {
            addBtn.addEventListener("click", function () {
                resetForm();
                setAddMode();
                openModal();
            });
        }

        document.addEventListener("click", function (e) {
            const btn = e.target.closest(".btn-edit-employee");
            if (!btn) return;

            const employeeId = btn.dataset.id;
            resetForm();

            fetch(window.location.pathname + "?fetch_employee=" + employeeId)
                .then(function (res) { return res.json(); })
                .then(function (json) {
                    if (json.success) {
                        setEditMode(json.data);
                        openModal();
                    } else {
                        alert("Could not load employee data: " + (json.message || "Unknown error"));
                    }
                })
                .catch(function (err) {
                    alert("Network error fetching employee data.");
                    console.error(err);
                });
        });

        if (cancelBtn) cancelBtn.addEventListener("click", closeModal);

        modalOverlay.addEventListener("click", function (e) {
            if (e.target === modalOverlay) closeModal();
        });

        <?php if ($form_error): ?>
        (function () {
            var action = <?= json_encode($_POST['action'] ?? 'add_employee') ?>;
            if (action === 'edit_employee') {
                var postData = {
                    employee_id:         <?= json_encode($_POST['employee_id']         ?? '') ?>,
                    first_name:          <?= json_encode($_POST['first_name']          ?? '') ?>,
                    last_name:           <?= json_encode($_POST['last_name']           ?? '') ?>,
                    email:               <?= json_encode($_POST['email']               ?? '') ?>,
                    phone:               <?= json_encode($_POST['phone']               ?? '') ?>,
                    position:            <?= json_encode($_POST['position']            ?? '') ?>,
                    vehicle_number:      <?= json_encode($_POST['vehicle_number']      ?? '') ?>,
                    license_number:      <?= json_encode($_POST['license_number']      ?? '') ?>,
                    license_expiry_date: <?= json_encode($_POST['license_expiry_date'] ?? '') ?>
                };
                setEditMode(postData);
            } else {
                setAddMode();
                document.getElementById("first_name").value = <?= json_encode($_POST['first_name'] ?? '') ?>;
                document.getElementById("last_name").value  = <?= json_encode($_POST['last_name']  ?? '') ?>;
                document.getElementById("email").value      = <?= json_encode($_POST['email']      ?? '') ?>;
                document.getElementById("phone").value      = <?= json_encode($_POST['phone']      ?? '') ?>;
                positionSel.value = <?= json_encode($_POST['position'] ?? '') ?>;
                toggleDriverFields();
                if (positionSel.value === "Driver") {
                    document.getElementById("vehicle_number").value      = <?= json_encode($_POST['vehicle_number']      ?? '') ?>;
                    document.getElementById("license_number").value      = <?= json_encode($_POST['license_number']      ?? '') ?>;
                    document.getElementById("license_expiry_date").value = <?= json_encode($_POST['license_expiry_date'] ?? '') ?>;
                }
            }
            openModal();
        })();
        <?php endif; ?>
    });
</script>

<?php include 'templates/footer.php'; ?>