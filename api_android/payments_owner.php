<?php
require_once 'config/connection.php';

// Set header untuk response JSON
header('Content-Type: application/json');

// Mengambil method request
$method = $_SERVER['REQUEST_METHOD'];

if ($method === 'GET') {
    // Get semua pembayaran untuk owner
    $query = "SELECT p.*, s.reservation_id, r.vehicle_id, v.name as vehicle_name, v.plate_number,
             r.package_id, pk.name as package_name, s.service_date,
             c.name as customer_name, c.phone as customer_phone
             FROM payments p
             JOIN services s ON p.service_id = s.id
             JOIN reservations r ON s.reservation_id = r.id
             JOIN vehicles v ON r.vehicle_id = v.id
             JOIN packages pk ON r.package_id = pk.id
             JOIN customers c ON v.customer_id = c.id
             ORDER BY p.id DESC";
    
    $stmt = $conn->prepare($query);
    $stmt->execute();
    $result = $stmt->get_result();
    
    $payments = [];
    while ($row = $result->fetch_assoc()) {
        $payments[] = $row;
    }
    
    echo json_encode(['status' => 'success', 'data' => $payments]);
} else {
    echo json_encode([
        'status' => 'error',
        'message' => 'Method tidak diizinkan'
    ]);
}

$conn->close();
?>