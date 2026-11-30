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
        echo json_encode(['success' => false, 'message' => 'Anda tidak memiliki izin untuk melakukan operasi ini. Hanya admin yang boleh mengubah data jadwal kerja.']);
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
        $sql = "SELECT id, nama_jadwal, jam_masuk, jam_pulang, is_active FROM hr_jadwal_kerja ORDER BY nama_jadwal ASC";
        $result = $conn->query($sql);
        $data = $result->fetch_all(MYSQLI_ASSOC);
        http_response_code(200);
        echo json_encode(['success' => true, 'data' => $data]);
        exit;
    }

    $action = $_POST['action'] ?? '';

    if ($action === 'save') {
        $id = !empty($_POST['id']) ? (int)$_POST['id'] : null;
        $nama_jadwal = trim($_POST['nama_jadwal'] ?? '');
        $jam_masuk = trim($_POST['jam_masuk'] ?? '');
        $jam_pulang = trim($_POST['jam_pulang'] ?? '');
        $is_active_raw = $_POST['is_active'] ?? '1';

        if ($nama_jadwal === '' || $jam_masuk === '' || $jam_pulang === '') {
            throw new Exception("Nama jadwal, jam masuk, dan jam pulang wajib diisi.");
        }

        if (mb_strlen($nama_jadwal, 'UTF-8') > 100) {
            throw new Exception("Nama jadwal maksimal 100 karakter.");
        }

        $time_pattern = '/^(?:[01]\d|2[0-3]):[0-5]\d(?::[0-5]\d)?$/';
        if (!preg_match($time_pattern, $jam_masuk) || !preg_match($time_pattern, $jam_pulang)) {
            throw new Exception("Format jam masuk atau jam pulang tidak valid (gunakan format HH:MM).");
        }

        if (strlen($jam_masuk) === 5) {
            $jam_masuk .= ':00';
        }
        if (strlen($jam_pulang) === 5) {
            $jam_pulang .= ':00';
        }

        if (!in_array((string)$is_active_raw, ['0', '1'], true)) {
            throw new Exception("Status jadwal tidak valid.");
        }
        $is_active = (int)$is_active_raw;

        if ($id !== null) {
            if ($id <= 0) {
                throw new Exception("ID jadwal kerja tidak valid.");
            }
            $stmt_check_id = $conn->prepare("SELECT id FROM hr_jadwal_kerja WHERE id = ?");
            $stmt_check_id->bind_param("i", $id);
            $stmt_check_id->execute();
            $id_exists = $stmt_check_id->get_result()->fetch_assoc();
            $stmt_check_id->close();

            if (!$id_exists) {
                throw new Exception("Jadwal kerja dengan ID tersebut tidak ditemukan.");
            }
        }

        // Cek duplikasi nama_jadwal (unique key di database)
        if ($id !== null) {
            $stmt_dup = $conn->prepare("SELECT id FROM hr_jadwal_kerja WHERE nama_jadwal = ? AND id != ? LIMIT 1");
            $stmt_dup->bind_param("si", $nama_jadwal, $id);
        } else {
            $stmt_dup = $conn->prepare("SELECT id FROM hr_jadwal_kerja WHERE nama_jadwal = ? LIMIT 1");
            $stmt_dup->bind_param("s", $nama_jadwal);
        }
        $stmt_dup->execute();
        $dup_exists = $stmt_dup->get_result()->fetch_assoc();
        $stmt_dup->close();

        if ($dup_exists) {
            throw new Exception("Nama jadwal '{$nama_jadwal}' sudah digunakan. Silakan gunakan nama lain.");
        }

        $conn->begin_transaction();
        try {
            if ($id !== null) {
                $stmt = $conn->prepare("UPDATE hr_jadwal_kerja SET nama_jadwal=?, jam_masuk=?, jam_pulang=?, is_active=? WHERE id=?");
                $stmt->bind_param("sssii", $nama_jadwal, $jam_masuk, $jam_pulang, $is_active, $id);
                if (!$stmt->execute()) {
                    $err = $stmt->error;
                    $stmt->close();
                    throw new Exception("Gagal mengupdate data: " . $err);
                }
                $stmt->close();
            } else {
                $stmt = $conn->prepare("INSERT INTO hr_jadwal_kerja (nama_jadwal, jam_masuk, jam_pulang, is_active) VALUES (?, ?, ?, ?)");
                $stmt->bind_param("sssi", $nama_jadwal, $jam_masuk, $jam_pulang, $is_active);
                if (!$stmt->execute()) {
                    $err = $stmt->error;
                    $stmt->close();
                    throw new Exception("Gagal menyimpan data: " . $err);
                }
                $stmt->close();
            }
            $conn->commit();
            http_response_code(200);
            echo json_encode(['success' => true, 'message' => 'Data jadwal berhasil disimpan.']);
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

        $stmt_check = $conn->prepare("SELECT id FROM hr_jadwal_kerja WHERE id = ?");
        $stmt_check->bind_param("i", $id);
        $stmt_check->execute();
        $exists = $stmt_check->get_result()->fetch_assoc();
        $stmt_check->close();

        if (!$exists) {
            throw new Exception("Jadwal kerja tidak ditemukan.");
        }

        $check = $conn->prepare("SELECT id FROM hr_karyawan WHERE jadwal_kerja_id = ? LIMIT 1");
        $check->bind_param("i", $id);
        $check->execute();
        $in_use = $check->get_result()->num_rows > 0;
        $check->close();

        if ($in_use) {
            throw new Exception("Jadwal tidak dapat dihapus karena sedang digunakan oleh data karyawan.");
        }

        $conn->begin_transaction();
        try {
            $stmt = $conn->prepare("DELETE FROM hr_jadwal_kerja WHERE id = ?");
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
            echo json_encode(['success' => true, 'message' => 'Data jadwal berhasil dihapus.']);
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
    error_log("Jadwal Kerja Handler Error: " . $e->getMessage());
}
