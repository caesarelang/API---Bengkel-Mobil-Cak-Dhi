<?php
require_once 'config/connection.php';

header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');

// Handle preflight requests
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit(0);
}

$method = $_SERVER['REQUEST_METHOD'];

if ($method === 'GET') {
    // Dapatkan mechanic_id dari parameter
    $mechanicId = isset($_GET['mechanic_id']) ? intval($_GET['mechanic_id']) : null;
    
    if (!$mechanicId) {
        http_response_code(400);
        echo json_encode([
            'status' => 'error',
            'message' => 'mechanic_id diperlukan'
        ]);
        exit;
    }

    try {
        // Query untuk mendapatkan semua services berdasarkan mechanic_id
        $query = "SELECT s.*, 
                         s.tipe_service,
                         s.latitude,
                         s.longitude,
                         s.service_date,
                         s.status,
                         s.note,
                         s.fee,
                         r.vehicle_id, 
                         r.product_details, 
                         r.vehicle_complaint,
                         r.created_at as reservation_date,
                         v.name as vehicle_name, 
                         v.plate_number, 
                         v.brand, 
                         v.year,
                         c.name as customer_name, 
                         c.email, 
                         c.phone, 
                         c.address as customer_address,
                         m.name as mechanic_name
                  FROM services s
                  JOIN reservations r ON s.reservation_id = r.id
                  JOIN vehicles v ON r.vehicle_id = v.id
                  JOIN customers c ON v.customer_id = c.id
                  LEFT JOIN mechanics m ON s.mechanic_id = m.id
                  WHERE s.mechanic_id = ?
                  ORDER BY s.created_at DESC";

        $stmt = $conn->prepare($query);
        if (!$stmt) {
            throw new Exception('Database prepare error: ' . $conn->error);
        }

        $stmt->bind_param('i', $mechanicId);
        $stmt->execute();
        $result = $stmt->get_result();

        $services = [];
        while ($row = $result->fetch_assoc()) {
            // Proses product_details untuk mendapatkan harga
            $bill = 0;
            if (!empty($row['product_details'])) {
                try {
                    $productDetails = json_decode($row['product_details'], true);
                    if (json_last_error() === JSON_ERROR_NONE && isset($productDetails['total_price'])) {
                        $bill = floatval($productDetails['total_price']);
                    }
                } catch (Exception $e) {
                    error_log("Error parsing product_details: " . $e->getMessage());
                }
            }

            // Default biaya servis jika tidak ada harga yang ditemukan
            if ($bill == 0) {
                $bill = !empty($row['fee']) ? floatval($row['fee']) : 50000; // Gunakan fee atau default 50K
            }

            // Format data untuk response
            $row['bill'] = $bill;
            $row['package_detail'] = $row['product_details']; // Compatibility
            
            // Tambahkan flag untuk homecare
            $row['is_homecare'] = ($row['tipe_service'] === 'homecare' && 
                                  !empty($row['latitude']) && 
                                  !empty($row['longitude']));
            
            // Convert numeric fields
            $row['id'] = intval($row['id']);
            $row['reservation_id'] = intval($row['reservation_id']);
            $row['mechanic_id'] = !empty($row['mechanic_id']) ? intval($row['mechanic_id']) : null;
            $row['vehicle_id'] = intval($row['vehicle_id']);
            $row['fee'] = !empty($row['fee']) ? intval($row['fee']) : null;
            $row['is_homecare'] = (bool)$row['is_homecare'];
            
            $services[] = $row;
        }

        echo json_encode([
            'status' => 'success',
            'data' => $services,
            'total' => count($services)
        ]);

    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode([
            'status' => 'error',
            'message' => 'Database error: ' . $e->getMessage()
        ]);
    }

} else if ($method === 'PUT') {
    // Update status service, note, atau fee
    $input = json_decode(file_get_contents("php://input"), true);
    
    if (!$input || json_last_error() !== JSON_ERROR_NONE) {
        http_response_code(400);
        echo json_encode([
            'status' => 'error',
            'message' => 'Invalid JSON input'
        ]);
        exit;
    }

    $serviceId = isset($input['service_id']) ? intval($input['service_id']) : null;
    $mechanicId = isset($input['mechanic_id']) ? intval($input['mechanic_id']) : null;
    $status = isset($input['status']) ? trim($input['status']) : null;
    $note = isset($input['note']) ? trim($input['note']) : null;
    $fee = isset($input['fee']) ? intval($input['fee']) : null;

    if (!$serviceId) {
        http_response_code(400);
        echo json_encode([
            'status' => 'error',
            'message' => 'service_id diperlukan'
        ]);
        exit;
    }

    try {
        // Validasi service exists
        $checkQuery = "SELECT id FROM services WHERE id = ?";
        $checkStmt = $conn->prepare($checkQuery);
        if (!$checkStmt) {
            throw new Exception("Prepare failed: " . $conn->error);
        }
        
        $checkStmt->bind_param('i', $serviceId);
        $checkStmt->execute();
        $checkResult = $checkStmt->get_result();
        
        if ($checkResult->num_rows === 0) {
            http_response_code(404);
            echo json_encode([
                'status' => 'error',
                'message' => 'Service tidak ditemukan'
            ]);
            exit;
        }

        // Build dynamic update query
        $updateFields = [];
        $params = [];
        $types = '';

        if ($mechanicId) {
            $updateFields[] = "mechanic_id = ?";
            $params[] = $mechanicId;
            $types .= 'i';
        }

        if ($status) {
            // Validasi status
            $validStatuses = ['pending', 'process', 'selesai', 'finish'];
            if (!in_array($status, $validStatuses)) {
                http_response_code(400);
                echo json_encode([
                    'status' => 'error',
                    'message' => 'Status tidak valid. Harus salah satu dari: ' . implode(', ', $validStatuses)
                ]);
                exit;
            }
            
            $updateFields[] = "status = ?";
            $params[] = $status;
            $types .= 's';
        }

        if ($note !== null) {
            $updateFields[] = "note = ?";
            $params[] = $note;
            $types .= 's';
        }

        if ($fee !== null) {
            if ($fee < 0) {
                http_response_code(400);
                echo json_encode([
                    'status' => 'error',
                    'message' => 'Fee tidak boleh negatif'
                ]);
                exit;
            }
            
            $updateFields[] = "fee = ?";
            $params[] = $fee;
            $types .= 'i';
        }

        if (empty($updateFields)) {
            http_response_code(400);
            echo json_encode([
                'status' => 'error',
                'message' => 'Tidak ada field yang akan diupdate'
            ]);
            exit;
        }

        $updateFields[] = "updated_at = NOW()";
        $params[] = $serviceId;
        $types .= 'i';

        $query = "UPDATE services SET " . implode(', ', $updateFields) . " WHERE id = ?";
        $stmt = $conn->prepare($query);
        
        if (!$stmt) {
            throw new Exception("Prepare failed: " . $conn->error);
        }

        $stmt->bind_param($types, ...$params);
        
        if ($stmt->execute()) {
            if ($stmt->affected_rows > 0) {
                $message = 'Service berhasil diupdate';
                if ($status) $message = 'Status berhasil diupdate';
                if ($note !== null) $message = 'Catatan berhasil disimpan';
                if ($fee !== null) $message = 'Fee berhasil disimpan';
                
                echo json_encode([
                    'status' => 'success',
                    'message' => $message
                ]);
            } else {
                echo json_encode([
                    'status' => 'success',
                    'message' => 'Tidak ada perubahan data'
                ]);
            }
        } else {
            throw new Exception("Execute failed: " . $stmt->error);
        }

    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode([
            'status' => 'error',
            'message' => 'Database error: ' . $e->getMessage()
        ]);
    }

} else {
    http_response_code(405);
    echo json_encode([
        'status' => 'error',
        'message' => 'Method tidak diizinkan'
    ]);
}

$conn->close();
?>