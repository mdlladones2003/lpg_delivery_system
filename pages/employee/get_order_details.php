<?php
require_once(__DIR__ . "/../../config/config.php");

header('Content-Type: application/json');

if (!isset($_SESSION['user_id'])) {
    echo json_encode(['error' => 'Unauthorized']); exit;
}

$order_id = (int) ($_GET['order_id'] ?? 0);
if (!$order_id) {
    echo json_encode(['error' => 'Invalid order']); exit;
}

$sql = "
    SELECT
        o.order_id,
        o.status,
        o.priority,
        o.total_amount,
        CONCAT(u.first_name, ' ', u.last_name) AS customer_name,
        CONCAT(a.street, ', ', a.barangay, ', ', a.city) AS delivery_address,
        (SELECT COUNT(*) FROM ORDER_ITEM oi WHERE oi.order_id = o.order_id AND oi.deleted_at IS NULL) AS item_count,
        p.status AS payment_status
    FROM `ORDER` o
    JOIN CUSTOMER c ON c.customer_id = o.customer_id
    JOIN USER     u ON u.user_id     = c.user_id
    JOIN ADDRESS  a ON a.address_id  = o.delivery_address_id
    LEFT JOIN PAYMENT p ON p.payment_id = (
        SELECT payment_id FROM PAYMENT WHERE order_id = o.order_id ORDER BY created_at DESC LIMIT 1
    )
    WHERE o.order_id = $order_id AND o.deleted_at IS NULL
    LIMIT 1
";

$result = mysqli_query($conn, $sql);
$row    = mysqli_fetch_assoc($result);

echo $row ? json_encode($row) : json_encode(['error' => 'Order not found']);