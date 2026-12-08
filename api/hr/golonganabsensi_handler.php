<?php
header('Content-Type: application/json');
require_once __DIR__ . '/../../includes/bootstrap.php';

// Cek autentikasi
if (!isset($_SESSION['loggedin']) || $_SESSION['loggedin'] !== true) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Unauthorized']);
    exit;
}

$conn = Database::getInstance()->getConnection();
$method = $_SERVER['REQUEST_METHOD'];

if ($method === 'POST') {
    $user_role = strtolower((string)($_SESSION['role'] ?? ''));
    $role_id = (int)($_SESSION['role_id'] ?? 0);
    if ($user_role !== 'admin' && $role_id !== 1) {
        http_response_code(403);
        echo json_encode(['success' => false, 'message' => 'Anda tidak memiliki izin untuk melakukan operasi ini. Hanya admin yang diizinkan.']);
        exit;
    }
    verify_csrf_token();
}

try {
    if ($method === 'GET') {
        $sql = "SELECT * FROM hr_absensi_golongan WHERE 1=1";
        $params = [];
        $types = "";

        if (!empty($_GET['search'])) {
            $search = "%" . $_GET['search'] . "%";
            $sql .= " AND nama_golongan LIKE ?";
            $params[] = $search;
            $types .= "s";
        }

        $sql .= " ORDER BY nama_golongan ASC";

        $stmt = $conn->prepare($sql);
        if (!empty($params)) {
            $stmt->bind_param($types, ...$params);
        }
        
        $stmt->execute();
        $result = $stmt->get_result();
        $data = $result->fetch_all(MYSQLI_ASSOC);
        
        echo json_encode(['success' => true, 'data' => $data]);

    } elseif ($method === 'POST') {
        $action = $_POST['action'] ?? '';

        if ($action === 'save') {
            if (empty($_POST['nama_golongan'])) {
                throw new Exception("Nama Golongan wajib diisi.");
            }

            $id = !empty($_POST['id']) ? (int)$_POST['id'] : null;
            $nama_golongan = trim((string)$_POST['nama_golongan']);
            $is_active = isset($_POST['is_active']) ? (int)$_POST['is_active'] : 1;

            if ($id) {
                $stmt_exist = $conn->prepare("SELECT id FROM hr_absensi_golongan WHERE id = ? LIMIT 1");
                $stmt_exist->bind_param("i", $id);
                $stmt_exist->execute();
                if ($stmt_exist->get_result()->num_rows === 0) {
                    $stmt_exist->close();
                    http_response_code(404);
                    echo json_encode(['success' => false, 'message' => 'Data golongan tidak ditemukan.']);
                    exit;
                }
                $stmt_exist->close();
                $stmt = $conn->prepare("UPDATE hr_absensi_golongan SET nama_golongan=?, is_active=? WHERE id=?");
                $stmt->bind_param("sii", $nama_golongan, $is_active, $id);
            } else {
                $stmt = $conn->prepare("INSERT INTO hr_absensi_golongan (nama_golongan, is_active) VALUES (?, ?)");
                $stmt->bind_param("si", $nama_golongan, $is_active);
            }

            if ($stmt->execute()) {
                $stmt->close();
                echo json_encode(['success' => true, 'message' => 'Data golongan berhasil disimpan.']);
            } else {
                $err = $stmt->error;
                $stmt->close();
                throw new Exception("Gagal menyimpan data: " . $err);
            }

        } elseif ($action === 'delete') {
            $id = !empty($_POST['id']) ? (int)$_POST['id'] : null;
            if (!$id) throw new Exception("ID tidak valid.");

            // Cek apakah golongan sedang digunakan
            $stmt_check = $conn->prepare("SELECT COUNT(*) as count FROM hr_absensi WHERE golongan = (SELECT nama_golongan FROM hr_absensi_golongan WHERE id = ?)");
            $stmt_check->bind_param("i", $id);
            $stmt_check->execute();
            $result_check = $stmt_check->get_result()->fetch_assoc();
            $stmt_check->close();

            if (($result_check['count'] ?? 0) > 0) {
                throw new Exception("Golongan tidak dapat dihapus karena sedang digunakan pada data absensi.");
            }

            $stmt = $conn->prepare("DELETE FROM hr_absensi_golongan WHERE id = ?");
            $stmt->bind_param("i", $id);
            
            if ($stmt->execute()) {
                $affected = $stmt->affected_rows;
                $stmt->close();
                if ($affected === 0) {
                    http_response_code(404);
                    echo json_encode(['success' => false, 'message' => 'Data golongan tidak ditemukan.']);
                    exit;
                }
                echo json_encode(['success' => true, 'message' => 'Data golongan berhasil dihapus.']);
            } else {
                $err = $stmt->error;
                $stmt->close();
                throw new Exception("Gagal menghapus data: " . $err);
            }
        } else {
            throw new Exception("Aksi tidak valid.");
        }
    }
} catch (Exception $e) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => $e->getMessage()]);
}