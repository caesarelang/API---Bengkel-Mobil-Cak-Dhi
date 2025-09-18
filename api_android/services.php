<?php
require_once 'config/connection.php';

header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');

// Handle preflight requests
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    exit(0);
}

$method = $_SERVER['REQUEST_METHOD'];

// ✅ Tambahkan logging untuk debugging
error_log("=== Services API Called ===");
error_log("Method: " . $method);
error_log("Request URI: " . $_SERVER['REQUEST_URI']);

if ($method === 'GET') {
    if (isset($_GET['id'])) {
        $serviceId = intval($_GET['id']);
        
        error_log("Getting service with ID: " . $serviceId);

        $query = "SELECT s.*, 
                         s.tipe_service,
                         s.latitude,
                         s.longitude,
                         r.vehicle_id, 
                         r.product_details, 
                         r.vehicle_complaint,
                         v.name as vehicle_name, 
                         v.plate_number, 
                         v.brand, 
                         v.year,
                         c.name as customer_name, 
                         c.email, 
                         c.phone, 
                         c.address
                  FROM services s
                  JOIN reservations r ON s.reservation_id = r.id
                  JOIN vehicles v ON r.vehicle_id = v.id
                  JOIN customers c ON v.customer_id = c.id
                  WHERE s.id = ?";

        $stmt = $conn->prepare($query);
        if (!$stmt) {
            error_log("Prepare failed: " . $conn->error);
            echo json_encode([
                'status' => 'error',
                'message' => 'Database prepare error: ' . $conn->error
            ]);
            exit;
        }

        $stmt->bind_param('i', $serviceId);
        $stmt->execute();
        $result = $stmt->get_result();

        if ($result->num_rows > 0) {
            $service = $result->fetch_assoc();

            // Ambil harga dari product_details yang tersimpan dalam JSON
            $bill = 0;
            if (!empty($service['product_details'])) {
                try {
                    $productDetails = json_decode($service['product_details'], true);
                    if (isset($productDetails['total_price'])) {
                        $bill = floatval($productDetails['total_price']);
                    }
                } catch (Exception $e) {
                    error_log("Error parsing product_details: " . $e->getMessage());
                }
            }

            // Default biaya servis jika tidak ada harga yang ditemukan
            if ($bill == 0) {
                $bill = 50000; // Default 50K untuk servis dasar
            }

            $service['bill'] = $bill;
            $service['package_detail'] = $service['product_details']; // Compatibility

            echo json_encode([
                'status' => 'success',
                'data' => $service
            ]);
        } else {
            echo json_encode([
                'status' => 'error',
                'message' => 'Servis tidak ditemukan'
            ]);
        }
    } else {
        echo json_encode([
            'status' => 'error',
            'message' => 'ID servis diperlukan'
        ]);
    }
} else if ($method === 'POST') {
    // ✅ Baca input dan log untuk debugging
    $input = json_decode(file_get_contents("php://input"), true);
    error_log("POST Input: " . json_encode($input));

    if (!$input) {
        echo json_encode([
            'status' => 'error',
            'message' => 'Invalid JSON input'
        ]);
        exit;
    }

    $reservationId = isset($input['reservation_id']) ? intval($input['reservation_id']) : null;
    $latitude = isset($input['latitude']) ? floatval($input['latitude']) : null;
    $longitude = isset($input['longitude']) ? floatval($input['longitude']) : null;
    $tipeService = isset($input['tipe_service']) ? $input['tipe_service'] : 'bengkel';

    error_log("Parsed values - ReservationID: $reservationId, Lat: $latitude, Lng: $longitude, Type: $tipeService");

    if (!$reservationId) {
        echo json_encode([
            'status' => 'error',
            'message' => 'reservation_id diperlukan'
        ]);
        exit;
    }

    try {
        // ✅ Validasi bahwa reservation_id ada di tabel reservations
        $checkReservation = "SELECT id FROM reservations WHERE id = ?";
        $stmt = $conn->prepare($checkReservation);
        if (!$stmt) {
            throw new Exception("Prepare check reservation failed: " . $conn->error);
        }
        
        $stmt->bind_param("i", $reservationId);
        $stmt->execute();
        $reservationResult = $stmt->get_result();
        
        if ($reservationResult->num_rows === 0) {
            echo json_encode([
                'status' => 'error',
                'message' => 'Reservation tidak ditemukan dengan ID: ' . $reservationId
            ]);
            exit;
        }

        // ✅ Cek apakah services record sudah ada untuk reservation_id ini
        $checkService = "SELECT id FROM services WHERE reservation_id = ?";
        $stmt = $conn->prepare($checkService);
        if (!$stmt) {
            throw new Exception("Prepare check service failed: " . $conn->error);
        }
        
        $stmt->bind_param("i", $reservationId);
        $stmt->execute();
        $result = $stmt->get_result();

        if ($result->num_rows > 0) {
            // ✅ UPDATE service yang sudah ada
            error_log("Updating existing service for reservation_id: $reservationId");
            
            if ($latitude !== null && $longitude !== null) {
                // Update dengan lokasi untuk homecare
                $query = "UPDATE services 
                          SET latitude = ?, longitude = ?, tipe_service = ?, updated_at = NOW()
                          WHERE reservation_id = ?";
                $stmt = $conn->prepare($query);
                if (!$stmt) {
                    throw new Exception("Prepare update with location failed: " . $conn->error);
                }
                $stmt->bind_param("ddsi", $latitude, $longitude, $tipeService, $reservationId);
            } else {
                // Update tanpa lokasi untuk bengkel
                $query = "UPDATE services 
                          SET tipe_service = ?, updated_at = NOW()
                          WHERE reservation_id = ?";
                $stmt = $conn->prepare($query);
                if (!$stmt) {
                    throw new Exception("Prepare update without location failed: " . $conn->error);
                }
                $stmt->bind_param("si", $tipeService, $reservationId);
            }

            if ($stmt->execute()) {
                error_log("Service updated successfully");
                echo json_encode([
                    'status' => 'success',
                    'message' => 'Servis berhasil diperbarui.'
                ]);
            } else {
                throw new Exception("Execute update failed: " . $stmt->error);
            }
        } else {
            // ✅ INSERT service baru
            error_log("Creating new service for reservation_id: $reservationId");
            
            if ($latitude !== null && $longitude !== null) {
                // Insert dengan lokasi untuk homecare
                $query = "INSERT INTO services (reservation_id, latitude, longitude, tipe_service, status, created_at, updated_at) 
                          VALUES (?, ?, ?, ?, 'Pending', NOW(), NOW())";
                $stmt = $conn->prepare($query);
                if (!$stmt) {
                    throw new Exception("Prepare insert with location failed: " . $conn->error);
                }
                $stmt->bind_param("idds", $reservationId, $latitude, $longitude, $tipeService);
            } else {
                // Insert tanpa lokasi untuk bengkel
                $query = "INSERT INTO services (reservation_id, tipe_service, status, created_at, updated_at) 
                          VALUES (?, ?, 'Pending', NOW(), NOW())";
                $stmt = $conn->prepare($query);
                if (!$stmt) {
                    throw new Exception("Prepare insert without location failed: " . $conn->error);
                }
                $stmt->bind_param("is", $reservationId, $tipeService);
            }

            if ($stmt->execute()) {
                $newServiceId = $conn->insert_id;
                error_log("Service created successfully with ID: $newServiceId");
                echo json_encode([
                    'status' => 'success',
                    'message' => 'Servis berhasil dibuat.',
                    'service_id' => $newServiceId
                ]);
            } else {
                throw new Exception("Execute insert failed: " . $stmt->error);
            }
        }

    } catch (Exception $e) {
        error_log("Exception in services.php: " . $e->getMessage());
        echo json_encode([
            'status' => 'error',
            'message' => 'Error: ' . $e->getMessage()
        ]);
    }
} else {
    echo json_encode([
        'status' => 'error',
        'message' => 'Method tidak diizinkan'
    ]);
}

$conn->close();
?>