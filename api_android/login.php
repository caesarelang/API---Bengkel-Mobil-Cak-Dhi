<?php
require_once 'config/connection.php';

$data = json_decode(file_get_contents('php://input'), true);

if (!isset($data['email']) || !isset($data['password'])) {
    echo json_encode(['status' => 'error', 'message' => 'Email dan password diperlukan']);
    exit;
}

$email = $data['email'];
$password = $data['password'];

// Cek apakah user adalah customer
$query = "SELECT id, name, username, email, password, role FROM customers WHERE email = ?";
$stmt = $conn->prepare($query);
$stmt->bind_param('s', $email);
$stmt->execute();
$result = $stmt->get_result();

if ($result->num_rows > 0) {
    $user = $result->fetch_assoc();
    if (password_verify($password, $user['password'])) {
        unset($user['password']); // Hapus password dari response
        echo json_encode([
            'status' => 'success',
            'message' => 'Login berhasil',
            'data' => $user
        ]);
        $conn->close();
        exit;
    }
}

// Jika tidak ditemukan di customers, cek di mechanics
// Cek berdasarkan name sebagai email dan nin sebagai password
$query = "SELECT id, name, nin, phone, address, 'mekanik' as role FROM mechanics WHERE name = ?";
$stmt = $conn->prepare($query);
$stmt->bind_param('s', $email);
$stmt->execute();
$result = $stmt->get_result();

if ($result->num_rows > 0) {
    $mechanic = $result->fetch_assoc();
    // Untuk mekanik, password yang diinput harus sama dengan NIN
    if ($password === $mechanic['nin']) {
        // Format response agar konsisten dengan customer
        $responseData = [
            'id' => $mechanic['id'],
            'name' => $mechanic['name'],
            'email' => $mechanic['name'], // Gunakan name sebagai email
            'role' => 'mekanik',
            'nin' => $mechanic['nin'],
            'phone' => $mechanic['phone'],
            'address' => $mechanic['address']
        ];
        
        echo json_encode([
            'status' => 'success',
            'message' => 'Login berhasil',
            'data' => $responseData
        ]);
        $conn->close();
        exit;
    }
}

// Jika tidak ditemukan di kedua tabel atau password salah
echo json_encode(['status' => 'error', 'message' => 'Email/Name atau password salah']);
$conn->close();
?>