<?php
require_once 'config/connection.php';

// Set header untuk response JSON
header('Content-Type: application/json');

// Mengambil method request
$method = $_SERVER['REQUEST_METHOD'];

switch ($method) {
    case 'GET':
        if (isset($_GET['id'])) {
            // Get product detail by ID
            $productId = $_GET['id'];
            
            $query = "SELECT * FROM products WHERE id = ?";
            $stmt = $conn->prepare($query);
            $stmt->bind_param('i', $productId);
            $stmt->execute();
            $result = $stmt->get_result();
            
            if ($result->num_rows > 0) {
                $product = $result->fetch_assoc();
                echo json_encode(['status' => 'success', 'data' => $product]);
            } else {
                echo json_encode(['status' => 'error', 'message' => 'Produk tidak ditemukan']);
            }
        } else {
            // Get all products
            $query = "SELECT * FROM products ORDER BY name";
            $result = $conn->query($query);
            
            $products = [];
            if ($result->num_rows > 0) {
                while ($row = $result->fetch_assoc()) {
                    $products[] = $row;
                }
            }
            
            echo json_encode(['status' => 'success', 'data' => $products]);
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