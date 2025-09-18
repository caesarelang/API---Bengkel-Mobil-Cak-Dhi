<?php
require_once 'config/connection.php';

// Set header untuk response JSON
header('Content-Type: application/json');

// Mengambil method request
$method = $_SERVER['REQUEST_METHOD'];

if ($method === 'GET') {
    // Get semua reservasi untuk owner
    $query = "SELECT r.*, v.name as vehicle_name, v.plate_number, p.name as package_name,
             c.name as customer_name, c.phone as customer_phone,
             s.id as service_id, s.status as service_status,
             IFNULL((SELECT COUNT(*) FROM payments WHERE service_id = s.id), 0) as payment_exists 
             FROM reservations r
             JOIN vehicles v ON r.vehicle_id = v.id
             JOIN packages p ON r.package_id = p.id
             JOIN customers c ON v.customer_id = c.id
             LEFT JOIN services s ON r.id = s.reservation_id
             ORDER BY r.reservation_date DESC, r.reservation_time DESC";
    
    $stmt = $conn->prepare($query);
    $stmt->execute();
    $result = $stmt->get_result();
    
    $reservations = [];
    while ($row = $result->fetch_assoc()) {
        $reservations[] = $row;
    }
    
    echo json_encode(['status' => 'success', 'data' => $reservations]);
} else {
    echo json_encode([
        'status' => 'error',
        'message' => 'Method tidak diizinkan'
    ]);
}

$conn->close();
?>