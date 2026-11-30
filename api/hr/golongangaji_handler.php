<?php
header('Content-Type: application/json');
require_once __DIR__ . '/../../includes/bootstrap.php';

if (!isset($_SESSION['loggedin']) || $_SESSION['loggedin'] !== true) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Unauthorized']);
    exit;
}

$method = $_SERVER['REQUEST_METHOD'];
if ($method === 'POST') {
    $user_role = $_SESSION['role'] ?? '';
    if ($user_role !== 'admin') {
        http_response_code(403);
        echo json_encode(['success' => false, 'message' => 'Anda tidak memiliki izin untuk melakukan operasi ini. Hanya admin yang boleh mengubah data golongan gaji.']);
        exit;
    }

    verify_csrf_token();
} elseif ($method !== 'GET') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Metode request tidak diizinkan.']);
    exit;
}

$conn = Database::getInstance()->getConnection();

try {
    if ($method === 'GET') {
        $sql = "SELECT id, nama_golongan, gaji_pokok, keterangan FROM hr_golongan_gaji ORDER BY nama_golongan ASC";
        $result = $conn->query($sql);
        $data = $result->fetch_all(MYSQLI_ASSOC);
        http_response_code(200);
        echo json_encode(['success' => true, 'data' => $data]);
        exit;
    }

    $action = $_POST['action'] ?? '';

    if ($action === 'save') {
        $id = !empty($_POST['id']) ? (int)$_POST['id'] : null;
        $nama_golongan = trim($_POST['nama_golongan'] ?? '');
        $gaji_pokok_raw = $_POST['gaji_pokok'] ?? '';
        $keterangan = trim($_POST['keterangan'] ?? '');

        if ($nama_golongan === '') {
            throw new Exception("Nama Golongan wajib diisi.");
        }

        if (mb_strlen($nama_golongan, 'UTF-8') > 100) {
            throw new Exception("Nama Golongan maksimal 100 karakter.");
        }

        if ($gaji_pokok_raw === '' || !is_numeric($gaji_pokok_raw) || (float)$gaji_pokok_raw < 0) {
            throw new Exception("Gaji pokok harus berupa angka valid minimal 0.");
        }
        $gaji_pokok = (float)$gaji_pokok_raw;

        if ($id !== null) {
            if ($id <= 0) {
                throw new Exception("ID golongan gaji tidak valid.");
            }
            $stmt_check_id = $conn->prepare("SELECT id FROM hr_golongan_gaji WHERE id = ?");
            $stmt_check_id->bind_param("i", $id);
            $stmt_check_id->execute();
            $id_exists = $stmt_check_id->get_result()->fetch_assoc();
            $stmt_check_id->close();

            if (!$id_exists) {
                throw new Exception("Golongan gaji dengan ID tersebut tidak ditemukan.");
            }
        }

        if ($id !== null) {
            $stmt_dup = $conn->prepare("SELECT id FROM hr_golongan_gaji WHERE nama_golongan = ? AND id != ? LIMIT 1");
            $stmt_dup->bind_param("si", $nama_golongan, $id);
        } else {
            $stmt_dup = $conn->prepare("SELECT id FROM hr_golongan_gaji WHERE nama_golongan = ? LIMIT 1");
            $stmt_dup->bind_param("s", $nama_golongan);
        }
        $stmt_dup->execute();
        $dup_exists = $stmt_dup->get_result()->fetch_assoc();
        $stmt_dup->close();

        if ($dup_exists) {
            throw new Exception("Nama golongan '{$nama_golongan}' sudah digunakan. Silakan gunakan nama lain.");
        }

        $conn->begin_transaction();
        try {
            if ($id !== null) {
                $stmt = $conn->prepare("UPDATE hr_golongan_gaji SET nama_golongan=?, gaji_pokok=?, keterangan=? WHERE id=?");
                $stmt->bind_param("sdsi", $nama_golongan, $gaji_pokok, $keterangan, $id);
                if (!$stmt->execute()) {
                    $err = $stmt->error;
                    $stmt->close();
                    throw new Exception("Gagal mengupdate data: " . $err);
                }
                $stmt->close();
            } else {
                $stmt = $conn->prepare("INSERT INTO hr_golongan_gaji (nama_golongan, gaji_pokok, keterangan) VALUES (?, ?, ?)");
                $stmt->bind_param("sds", $nama_golongan, $gaji_pokok, $keterangan);
                if (!$stmt->execute()) {
                    $err = $stmt->error;
                    $stmt->close();
                    throw new Exception("Gagal menyimpan data: " . $err);
                }
                $stmt->close();
            }
            $conn->commit();
            http_response_code(200);
            echo json_encode(['success' => true, 'message' => 'Data golongan gaji berhasil disimpan.']);
            exit;
        } catch (Exception $e) {
            $conn->rollback();
            throw $e;
        }

    } elseif ($action === 'delete') {
        $id = !empty($_POST['id']) ? (int)$_POST['id'] : 0;
        if ($id <= 0) {
            throw new Exception("ID tidak valid.");
        }

        $stmt_check = $conn->prepare("SELECT id FROM hr_golongan_gaji WHERE id = ?");
        $stmt_check->bind_param("i", $id);
        $stmt_check->execute();
        $exists = $stmt_check->get_result()->fetch_assoc();
        $stmt_check->close();

        if (!$exists) {
            throw new Exception("Golongan gaji tidak ditemukan.");
        }

        $check = $conn->prepare("SELECT id FROM hr_karyawan WHERE golongan_gaji_id = ? LIMIT 1");
        $check->bind_param("i", $id);
        $check->execute();
        $in_use = $check->get_result()->num_rows > 0;
        $check->close();

        if ($in_use) {
            throw new Exception("Golongan gaji tidak dapat dihapus karena sedang digunakan oleh data karyawan.");
        }

        $conn->begin_transaction();
        try {
            $stmt = $conn->prepare("DELETE FROM hr_golongan_gaji WHERE id = ?");
            $stmt->bind_param("i", $id);
            if (!$stmt->execute()) {
                $err = $stmt->error;
                $stmt->close();
                throw new Exception("Gagal menghapus data: " . $err);
            }
            $affected = $stmt->affected_rows;
            $stmt->close();

            if ($affected === 0) {
                throw new Exception("Tidak ada data yang dihapus.");
            }
            $conn->commit();
            http_response_code(200);
            echo json_encode(['success' => true, 'message' => 'Data golongan gaji berhasil dihapus.']);
            exit;
        } catch (Exception $e) {
            $conn->rollback();
            throw $e;
        }
    } else {
        throw new Exception("Aksi tidak valid.");
    }
} catch (Exception $e) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    error_log("Golongan Gaji Handler Error: " . $e->getMessage());
}
