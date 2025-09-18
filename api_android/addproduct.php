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
    case 'GET':
        // Ambil semua reservasi untuk ditampilkan di activity
        if (isset($_GET['action']) && $_GET['action'] === 'get_reservations') {
            $query = "SELECT r.*, 
                     c.name as customer_name, c.phone as customer_phone,
                     v.name as vehicle_name, v.plate_number,
                     s.id as service_id, s.status as service_status, s.latitude, s.longitude, s.tipe_service
                     FROM reservations r
                     JOIN vehicles v ON r.vehicle_id = v.id
                     JOIN customers c ON v.customer_id = c.id
                     LEFT JOIN services s ON r.id = s.reservation_id
                     ORDER BY r.reservation_date DESC, r.reservation_time DESC";
            
            $result = $conn->query($query);
            $reservations = [];
            
            while ($row = $result->fetch_assoc()) {
                // Parse product details jika ada
                if (!empty($row['product_details'])) {
                    $productDetails = json_decode($row['product_details'], true);
                    if ($productDetails) {
                        $row['product_names'] = implode(', ', array_column($productDetails['products'], 'name'));
                        $row['total_price'] = $productDetails['total_price'];
                    } else {
                        $row['product_names'] = 'Tidak ada produk';
                        $row['total_price'] = 0;
                    }
                } else {
                    $row['product_names'] = 'Tidak ada produk';
                    $row['total_price'] = 0;
                }
                
                $reservations[] = $row;
            }
            
            echo json_encode(['status' => 'success', 'data' => $reservations]);
        }
        
        // Ambil detail reservasi berdasarkan ID
        elseif (isset($_GET['reservation_id'])) {
            $reservationId = $_GET['reservation_id'];
            
            $query = "SELECT r.*, 
                     c.name as customer_name, c.phone as customer_phone,
                     v.name as vehicle_name, v.plate_number,
                     s.id as service_id, s.status as service_status
                     FROM reservations r
                     JOIN vehicles v ON r.vehicle_id = v.id
                     JOIN customers c ON v.customer_id = c.id
                     LEFT JOIN services s ON r.id = s.reservation_id
                     WHERE r.id = ?";
            
            $stmt = $conn->prepare($query);
            $stmt->bind_param('i', $reservationId);
            $stmt->execute();
            $result = $stmt->get_result();
            
            if ($result->num_rows > 0) {
                $row = $result->fetch_assoc();
                
                // Parse product details jika ada
                if (!empty($row['product_details'])) {
                    $productDetails = json_decode($row['product_details'], true);
                    if ($productDetails) {
                        $row['existing_products'] = $productDetails['products'];
                        $row['existing_total_price'] = $productDetails['total_price'];
                    } else {
                        $row['existing_products'] = [];
                        $row['existing_total_price'] = 0;
                    }
                } else {
                    $row['existing_products'] = [];
                    $row['existing_total_price'] = 0;
                }
                
                echo json_encode(['status' => 'success', 'data' => $row]);
            } else {
                echo json_encode(['status' => 'error', 'message' => 'Reservasi tidak ditemukan']);
            }
        }
        
        // Ambil semua produk untuk pilihan
        elseif (isset($_GET['action']) && $_GET['action'] === 'get_products') {
            $query = "SELECT * FROM products ORDER BY name ASC";
            $result = $conn->query($query);
            $products = [];
            
            while ($row = $result->fetch_assoc()) {
                $products[] = [
                    'id' => (int)$row['id'],
                    'name' => $row['name'],
                    'price' => (float)$row['price'],
                    'description' => $row['description'] ?? null
                ];
            }
            
            echo json_encode(['status' => 'success', 'data' => $products]);
        }
        
        else {
            echo json_encode(['status' => 'error', 'message' => 'Parameter tidak valid']);
        }
        break;

    case 'POST':
        // Tambah produk ke reservasi
        $contentType = $_SERVER['CONTENT_TYPE'] ?? '';
        $data = (strpos($contentType, 'application/json') !== false)
            ? json_decode(file_get_contents('php://input'), true)
            : $_POST;

        if (!isset($data['reservation_id'], $data['product_ids'])) {
            echo json_encode(['status' => 'error', 'message' => 'Data tidak lengkap']);
            exit;
        }

        $reservationId = $data['reservation_id'];
        $productIds = is_array($data['product_ids']) ? $data['product_ids'] : explode(',', $data['product_ids']);
        $productIds = array_map('intval', $productIds);

        // Validasi reservasi exists
        $query = "SELECT r.*, v.customer_id, c.name as customer_name, v.name as vehicle_name 
                  FROM reservations r 
                  JOIN vehicles v ON r.vehicle_id = v.id 
                  JOIN customers c ON v.customer_id = c.id 
                  WHERE r.id = ?";
        $stmt = $conn->prepare($query);
        $stmt->bind_param('i', $reservationId);
        $stmt->execute();
        $result = $stmt->get_result();

        if ($result->num_rows === 0) {
            echo json_encode(['status' => 'error', 'message' => 'Reservasi tidak ditemukan']);
            exit;
        }

        $reservationData = $result->fetch_assoc();

        // Ambil produk yang dipilih
        $newProductDetails = getProductDetails($conn, $productIds);
        
        if (empty($newProductDetails['products'])) {
            echo json_encode(['status' => 'error', 'message' => 'Produk tidak ditemukan']);
            exit;
        }

        // Gabungkan dengan produk yang sudah ada (jika ada)
        $existingProducts = [];
        $existingTotalPrice = 0;
        
        if (!empty($reservationData['product_details'])) {
            $existingProductData = json_decode($reservationData['product_details'], true);
            if ($existingProductData) {
                $existingProducts = $existingProductData['products'];
                $existingTotalPrice = $existingProductData['total_price'];
            }
        }

        // Merge produk baru dengan yang sudah ada
        $allProducts = array_merge($existingProducts, $newProductDetails['products']);
        $totalPrice = $existingTotalPrice + $newProductDetails['total_price'];

        $updatedProductDetails = [
            'products' => $allProducts,
            'total_price' => $totalPrice
        ];

        $conn->begin_transaction();

        try {
            // Update reservasi dengan produk baru
            $stmt = $conn->prepare("UPDATE reservations SET product_details = ? WHERE id = ?");
            $productDetailJson = json_encode($updatedProductDetails);
            $stmt->bind_param('si', $productDetailJson, $reservationId);
            $stmt->execute();

            if ($stmt->affected_rows > 0) {
                $conn->commit();

                // Buat pesan notifikasi WhatsApp
                $newProductNames = implode(', ', array_column($newProductDetails['products'], 'name'));
                $message = "Halo *{$reservationData['customer_name']}*!\n\n";
                $message .= "Produk baru telah ditambahkan ke reservasi servis kendaraan *{$reservationData['vehicle_name']}* Anda.\n\n";
                $message .= "Produk yang ditambahkan:\n";
                $message .= "- {$newProductNames}\n";
                $message .= "- Total harga produk baru: Rp " . number_format($newProductDetails['total_price'], 0, ',', '.') . "\n\n";
                $message .= "Total keseluruhan: Rp " . number_format($totalPrice, 0, ',', '.') . "\n\n";
                $message .= "Terima kasih telah menggunakan layanan kami!";

                // Kirim notifikasi WhatsApp
                sendWhatsAppNotification($conn, $reservationData['customer_id'], $message);

                echo json_encode([
                    'status' => 'success', 
                    'message' => 'Produk berhasil ditambahkan ke reservasi',
                    'data' => [
                        'reservation_id' => $reservationId,
                        'added_products' => $newProductDetails['products'],
                        'new_total_price' => $totalPrice
                    ]
                ]);
            } else {
                $conn->rollback();
                echo json_encode(['status' => 'error', 'message' => 'Gagal menambahkan produk']);
            }
        } catch (Exception $e) {
            $conn->rollback();
            echo json_encode(['status' => 'error', 'message' => 'Error: ' . $e->getMessage()]);
        }
        break;

    case 'PUT':
        // Update produk di reservasi (replace existing products)
        $contentType = $_SERVER['CONTENT_TYPE'] ?? '';
        $data = (strpos($contentType, 'application/json') !== false)
            ? json_decode(file_get_contents('php://input'), true)
            : $_POST;

        if (!isset($data['reservation_id'], $data['product_ids'])) {
            echo json_encode(['status' => 'error', 'message' => 'Data tidak lengkap']);
            exit;
        }

        $reservationId = $data['reservation_id'];
        $productIds = is_array($data['product_ids']) ? $data['product_ids'] : explode(',', $data['product_ids']);
        $productIds = array_map('intval', $productIds);

        // Validasi reservasi exists
        $query = "SELECT r.*, v.customer_id, c.name as customer_name, v.name as vehicle_name 
                  FROM reservations r 
                  JOIN vehicles v ON r.vehicle_id = v.id 
                  JOIN customers c ON v.customer_id = c.id 
                  WHERE r.id = ?";
        $stmt = $conn->prepare($query);
        $stmt->bind_param('i', $reservationId);
        $stmt->execute();
        $result = $stmt->get_result();

        if ($result->num_rows === 0) {
            echo json_encode(['status' => 'error', 'message' => 'Reservasi tidak ditemukan']);
            exit;
        }

        $reservationData = $result->fetch_assoc();

        // Ambil produk yang dipilih
        $productDetails = getProductDetails($conn, $productIds);
        
        if (empty($productDetails['products'])) {
            echo json_encode(['status' => 'error', 'message' => 'Produk tidak ditemukan']);
            exit;
        }

        $conn->begin_transaction();

        try {
            // Update reservasi dengan produk baru (replace)
            $stmt = $conn->prepare("UPDATE reservations SET product_details = ? WHERE id = ?");
            $productDetailJson = json_encode($productDetails);
            $stmt->bind_param('si', $productDetailJson, $reservationId);
            $stmt->execute();

            if ($stmt->affected_rows > 0) {
                $conn->commit();

                // Buat pesan notifikasi WhatsApp
                $productNames = implode(', ', array_column($productDetails['products'], 'name'));
                $message = "Halo *{$reservationData['customer_name']}*!\n\n";
                $message .= "Produk pada reservasi servis kendaraan *{$reservationData['vehicle_name']}* Anda telah diperbarui.\n\n";
                $message .= "Produk terbaru:\n";
                $message .= "- {$productNames}\n";
                $message .= "- Total harga: Rp " . number_format($productDetails['total_price'], 0, ',', '.') . "\n\n";
                $message .= "Terima kasih telah menggunakan layanan kami!";

                // Kirim notifikasi WhatsApp
                sendWhatsAppNotification($conn, $reservationData['customer_id'], $message);

                echo json_encode([
                    'status' => 'success', 
                    'message' => 'Produk berhasil diperbarui',
                    'data' => [
                        'reservation_id' => $reservationId,
                        'products' => $productDetails['products'],
                        'total_price' => $productDetails['total_price']
                    ]
                ]);
            } else {
                $conn->rollback();
                echo json_encode(['status' => 'error', 'message' => 'Gagal memperbarui produk']);
            }
        } catch (Exception $e) {
            $conn->rollback();
            echo json_encode(['status' => 'error', 'message' => 'Error: ' . $e->getMessage()]);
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