<?php
require_once 'config/connection.php';

// Set header untuk response JSON
header('Content-Type: application/json');

// Fungsi untuk mengirim notifikasi WhatsApp
function sendWhatsAppNotification($conn, $customerId, $message)
{
    // Ambil nomor telepon pelanggan
    $query = "SELECT phone FROM customers WHERE id = ?";
    $stmt = $conn->prepare($query);
    $stmt->bind_param('i', $customerId);
    $stmt->execute();
    $result = $stmt->get_result();

    if ($result->num_rows === 0) {
        return false;
    }

    $customer = $result->fetch_assoc();
    $phoneNumber = $customer['phone'];

    // Pastikan nomor telepon valid
    if (empty($phoneNumber)) {
        return false;
    }

    // Token API Fonnte
    $token = "WGuz779GKoh9a7hoUMmx";

    // Data untuk POST
    $postData = http_build_query([
        'target' => $phoneNumber,
        'message' => $message
    ]);

    // Context untuk file_get_contents
    $context = stream_context_create([
        'http' => [
            'method' => 'POST',
            'header' => "Authorization: $token\r\n" .
                       "Content-Type: application/x-www-form-urlencoded\r\n" .
                       "Content-Length: " . strlen($postData) . "\r\n",
            'content' => $postData,
            'timeout' => 30,
            'ignore_errors' => true
        ]
    ]);

    try {
        $response = @file_get_contents('https://api.fonnte.com/send', false, $context);
        
        if ($response !== false) {
            error_log("WhatsApp notification sent successfully: " . $response);
            return true;
        } else {
            error_log("WhatsApp notification failed");
            return false;
        }
    } catch (Exception $e) {
        error_log("WhatsApp notification error: " . $e->getMessage());
        return false;
    }
}

// Ambil data produk berdasarkan ID
function getProductDetails($conn, $productIds)
{
    if (empty($productIds)) return [];

    $placeholders = str_repeat('?,', count($productIds) - 1) . '?';
    $stmt = $conn->prepare("SELECT * FROM products WHERE id IN ($placeholders)");
    $types = str_repeat('i', count($productIds));
    $stmt->bind_param($types, ...$productIds);
    $stmt->execute();
    $result = $stmt->get_result();

    $products = [];
    $totalPrice = 0;
    while ($row = $result->fetch_assoc()) {
        $price = (float)$row['price'];
        $products[] = [
            'id' => (int)$row['id'],
            'name' => $row['name'],
            'price' => $price,
            'description' => $row['description'] ?? null
        ];
        $totalPrice += $price;
    }

    return [
        'products' => $products,
        'total_price' => $totalPrice
    ];
}

$method = $_SERVER['REQUEST_METHOD'];
switch ($method) {
    case 'POST':
        $contentType = $_SERVER['CONTENT_TYPE'] ?? '';
        $data = (strpos($contentType, 'application/json') !== false)
            ? json_decode(file_get_contents('php://input'), true)
            : $_POST;

        if (!isset($data['customer_id'], $data['vehicle_id'], $data['product_ids'], $data['reservation_date'], $data['reservation_time'])) {
            echo json_encode(['status' => 'error', 'message' => 'Data tidak lengkap']);
            exit;
        }

        $productIds = is_array($data['product_ids']) ? $data['product_ids'] : explode(',', $data['product_ids']);
        $productIds = array_map('intval', $productIds);
        $productDetails = getProductDetails($conn, $productIds);

        if (empty($productDetails['products'])) {
            echo json_encode(['status' => 'error', 'message' => 'Produk tidak ditemukan']);
            exit;
        }

        $productDetailJson = json_encode($productDetails);
        $complaint = $data['vehicle_complaint'] ?? '';
        
        // ✅ HAPUS tipe_service dari sini karena tidak ada di tabel reservations
        // $tipeService = $data['tipe_service'] ?? 'bengkel';

        $conn->begin_transaction();

        try {
            // ✅ PERBAIKAN: Hapus tipe_service dari INSERT reservations
            $stmt = $conn->prepare("INSERT INTO reservations (customer_id, vehicle_id, product_details, reservation_date, reservation_time, vehicle_complaint)
                                    VALUES (?, ?, ?, ?, ?, ?)");
            $stmt->bind_param(
                'iissss',
                $data['customer_id'],
                $data['vehicle_id'],
                $productDetailJson,
                $data['reservation_date'],
                $data['reservation_time'],
                $complaint
            );
            $stmt->execute();

            if ($stmt->affected_rows > 0) {
                $reservationId = $conn->insert_id;

                // ✅ Buat service dengan status pending (TANPA tipe_service dan lokasi dulu)
                // tipe_service akan diset nanti oleh Android melalui services.php
                $stmt = $conn->prepare("INSERT INTO services (reservation_id, service_date, status) VALUES (?, ?, 'Pending')");
                $stmt->bind_param('is', $reservationId, $data['reservation_date']);
                $stmt->execute();

                if ($stmt->affected_rows > 0) {
                    $conn->commit();
                    
                    // ✅ Kembalikan reservation_id untuk digunakan Android
                    echo json_encode([
                        'status' => 'success', 
                        'message' => 'Reservasi berhasil dibuat',
                        'reservation_id' => $reservationId
                    ]);
                } else {
                    $conn->rollback();
                    echo json_encode(['status' => 'error', 'message' => 'Gagal membuat layanan']);
                }
            } else {
                $conn->rollback();
                echo json_encode(['status' => 'error', 'message' => 'Gagal membuat reservasi']);
            }
        } catch (Exception $e) {
            $conn->rollback();
            echo json_encode(['status' => 'error', 'message' => 'Error: ' . $e->getMessage()]);
        }
        break;

    case 'GET':
        // Handle getting single reservation detail by ID
        if (isset($_GET['id'])) {
            $reservationId = $_GET['id'];
            
            $query = "SELECT r.*, v.name as vehicle_name, v.plate_number,
                     s.id as service_id, s.status as service_status, s.latitude, s.longitude, s.tipe_service,
                     IFNULL((SELECT COUNT(*) FROM payments WHERE service_id = s.id), 0) as payment_exists 
                     FROM reservations r
                     JOIN vehicles v ON r.vehicle_id = v.id
                     LEFT JOIN services s ON r.id = s.reservation_id
                     WHERE r.id = ?";
            
            $stmt = $conn->prepare($query);
            $stmt->bind_param('i', $reservationId);
            $stmt->execute();
            $result = $stmt->get_result();
            
            if ($result->num_rows > 0) {
                $row = $result->fetch_assoc();
                
                // Process product_details if exists
                if (!empty($row['product_details'])) {
                    $productDetails = json_decode($row['product_details'], true);
                    if ($productDetails) {
                        // Add the parsed product details to the response
                        $row['package_detail'] = json_encode($productDetails);
                        $row['product_names'] = implode(', ', array_column($productDetails['products'], 'name'));
                        $row['total_price'] = $productDetails['total_price'];
                    }
                }
                
                echo json_encode(['status' => 'success', 'data' => $row]);
            } else {
                echo json_encode(['status' => 'error', 'message' => 'Reservasi tidak ditemukan']);
            }
        }
        // Handle getting reservations by customer_id
        elseif (isset($_GET['customer_id'])) {
            $customerId = $_GET['customer_id'];
            $query = "SELECT r.*, v.name as vehicle_name, v.plate_number,
                     s.id as service_id, s.status as service_status, s.latitude, s.longitude, s.tipe_service,
                     IFNULL((SELECT COUNT(*) FROM payments WHERE service_id = s.id), 0) as payment_exists 
                     FROM reservations r
                     JOIN vehicles v ON r.vehicle_id = v.id
                     LEFT JOIN services s ON r.id = s.reservation_id
                     WHERE v.customer_id = ?
                     ORDER BY r.reservation_date DESC, r.reservation_time DESC";
            $stmt = $conn->prepare($query);
            $stmt->bind_param('i', $customerId);
            $stmt->execute();
            $result = $stmt->get_result();
            $reservations = [];
            while ($row = $result->fetch_assoc()) {
                if (!empty($row['product_details'])) {
                    $productDetails = json_decode($row['product_details'], true);
                    $row['product_names'] = implode(', ', array_column($productDetails['products'], 'name'));
                    $row['total_price'] = $productDetails['total_price'];
                }
                $reservations[] = $row;
            }
            echo json_encode(['status' => 'success', 'data' => $reservations]);
        } else {
            echo json_encode(['status' => 'error', 'message' => 'Parameter id atau customer_id diperlukan']);
        }
        break;

    case 'DELETE':
        $data = json_decode(file_get_contents('php://input'), true);

        if (!isset($data['id'])) {
            echo json_encode(['status' => 'error', 'message' => 'ID reservasi diperlukan']);
            exit;
        }

        // Check if service status is "Pending"
        $query = "SELECT s.status, r.customer_id, r.reservation_date, r.reservation_time, 
                 v.name as vehicle_name
                 FROM services s 
                 JOIN reservations r ON s.reservation_id = r.id
                 JOIN vehicles v ON r.vehicle_id = v.id
                 WHERE r.id = ?";
        $stmt = $conn->prepare($query);
        $stmt->bind_param('i', $data['id']);
        $stmt->execute();
        $result = $stmt->get_result();

        if ($result->num_rows > 0) {
            $row = $result->fetch_assoc();
            if ($row['status'] !== 'Pending') {
                echo json_encode(['status' => 'error', 'message' => 'Tidak dapat membatalkan reservasi yang sudah diproses']);
                exit;
            }

            // Begin transaction
            $conn->begin_transaction();

            try {
                // Delete the reservation and associated service
                $query = "DELETE FROM services WHERE reservation_id = ?";
                $stmt = $conn->prepare($query);
                $stmt->bind_param('i', $data['id']);
                $stmt->execute();

                $query = "DELETE FROM reservations WHERE id = ?";
                $stmt = $conn->prepare($query);
                $stmt->bind_param('i', $data['id']);
                $stmt->execute();

                if ($stmt->affected_rows > 0) {
                    $conn->commit();

                    // Pesan notifikasi WhatsApp
                    $message = "Halo! Reservasi servis kendaraan *{$row['vehicle_name']}* anda telah berhasil dibatalkan.\n\n";
                    $message .= "Detail Reservasi yang Dibatalkan:\n";
                    $message .= "- Tanggal: {$row['reservation_date']}\n";
                    $message .= "- Waktu: {$row['reservation_time']}\n\n";
                    $message .= "Terima kasih atas pengertian Anda.";

                    // Kirim notifikasi WhatsApp
                    sendWhatsAppNotification($conn, $row['customer_id'], $message);

                    echo json_encode(['status' => 'success', 'message' => 'Reservasi berhasil dibatalkan']);
                } else {
                    $conn->rollback();
                    echo json_encode(['status' => 'error', 'message' => 'Gagal membatalkan reservasi']);
                }
            } catch (Exception $e) {
                $conn->rollback();
                echo json_encode(['status' => 'error', 'message' => 'Error: ' . $e->getMessage()]);
            }
        } else {
            echo json_encode(['status' => 'error', 'message' => 'Reservasi tidak ditemukan']);
        }
        break;

    default:
        echo json_encode([
            'status' => 'error',
            'message' => 'Method tidak diizinkan'
        ]);
        break;
}

$conn->close();
?>