<?php
header('Content-Type: application/json');
require_once __DIR__ . '/../includes/bootstrap.php';

if (!isset($_SESSION['loggedin']) || $_SESSION['loggedin'] !== true) {
    http_response_code(401);
    echo json_encode(['status' => 'error', 'message' => 'Unauthorized']);
    exit;
}

$method = $_SERVER['REQUEST_METHOD'];
if ($method === 'POST') {
    verify_csrf_token();
} elseif ($method !== 'GET') {
    http_response_code(405);
    echo json_encode(['status' => 'error', 'message' => 'Metode request tidak diizinkan.']);
    exit;
}

$conn = Database::getInstance()->getConnection();
$user_id = 1; // Data dimiliki oleh user_id 1
$logged_in_user_id = $_SESSION['user_id'] ?? 1;

function get_saldo_normal($tipe_akun) {
    return in_array($tipe_akun, ['Aset', 'Beban'], true) ? 'Debit' : 'Kredit';
}

$allowed_types = ['Aset', 'Liabilitas', 'Ekuitas', 'Pendapatan', 'Beban'];

try {
    if ($method === 'GET') {
        $stmt = $conn->prepare("SELECT id, parent_id, kode_akun, nama_akun, tipe_akun, is_kas FROM accounts WHERE user_id = ? ORDER BY kode_akun ASC");
        $stmt->bind_param('i', $user_id);
        $stmt->execute();
        $result = $stmt->get_result();
        $accounts = $result->fetch_all(MYSQLI_ASSOC);
        $stmt->close();

        http_response_code(200);
        echo json_encode(['status' => 'success', 'data' => $accounts]);
        exit;
    }

    $action = $_POST['action'] ?? '';

    switch ($action) {
        case 'add':
            $parent_id = !empty($_POST['parent_id']) ? (int)$_POST['parent_id'] : null;
            $kode_akun = trim($_POST['kode_akun'] ?? '');
            $nama_akun = trim($_POST['nama_akun'] ?? '');
            $tipe_akun = trim($_POST['tipe_akun'] ?? '');
            $is_kas = isset($_POST['is_kas']) ? 1 : 0;

            if ($kode_akun === '' || $nama_akun === '' || $tipe_akun === '') {
                throw new Exception("Kode, Nama, dan Tipe Akun tidak boleh kosong.");
            }
            if (!in_array($tipe_akun, $allowed_types, true)) {
                throw new Exception("Tipe akun tidak valid.");
            }
            $saldo_normal = get_saldo_normal($tipe_akun);

            $stmt = $conn->prepare("INSERT INTO accounts (user_id, parent_id, kode_akun, nama_akun, tipe_akun, saldo_normal, is_kas, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
            $stmt->bind_param('iissssii', $user_id, $parent_id, $kode_akun, $nama_akun, $tipe_akun, $saldo_normal, $is_kas, $logged_in_user_id);
            if (!$stmt->execute()) {
                $errno = $conn->errno;
                $err = $stmt->error;
                $stmt->close();
                if ($errno == 1062) {
                    throw new Exception("Kode akun '{$kode_akun}' sudah ada.");
                }
                throw new Exception("Gagal menyimpan akun: " . $err);
            }
            $stmt->close();
            log_activity($_SESSION['username'] ?? 'system', 'Tambah Akun COA', "Akun '{$nama_akun}' ditambahkan.");
            http_response_code(200);
            echo json_encode(['status' => 'success', 'message' => 'Akun berhasil ditambahkan.']);
            break;

        case 'get_single':
            $id = (int)($_POST['id'] ?? 0);
            if ($id <= 0) {
                throw new Exception("ID akun tidak valid.");
            }
            $stmt = $conn->prepare("SELECT id, parent_id, kode_akun, nama_akun, tipe_akun, is_kas FROM accounts WHERE id = ? AND user_id = ?");
            $stmt->bind_param('ii', $id, $user_id);
            $stmt->execute();
            $account = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if (!$account) {
                throw new Exception("Akun tidak ditemukan.");
            }
            http_response_code(200);
            echo json_encode(['status' => 'success', 'data' => $account]);
            break;

        case 'update':
            $id = (int)($_POST['id'] ?? 0);
            $parent_id = !empty($_POST['parent_id']) ? (int)$_POST['parent_id'] : null;
            $kode_akun = trim($_POST['kode_akun'] ?? '');
            $nama_akun = trim($_POST['nama_akun'] ?? '');
            $tipe_akun = trim($_POST['tipe_akun'] ?? '');
            $is_kas = isset($_POST['is_kas']) ? 1 : 0;

            if ($id <= 0) {
                throw new Exception("ID akun tidak valid.");
            }
            if ($kode_akun === '' || $nama_akun === '' || $tipe_akun === '') {
                throw new Exception("Kode, Nama, dan Tipe Akun tidak boleh kosong.");
            }
            if (!in_array($tipe_akun, $allowed_types, true)) {
                throw new Exception("Tipe akun tidak valid.");
            }
            if ($parent_id !== null && $parent_id === $id) {
                throw new Exception("Akun tidak dapat menjadi induk bagi dirinya sendiri.");
            }
            $saldo_normal = get_saldo_normal($tipe_akun);

            $stmt = $conn->prepare("UPDATE accounts SET parent_id = ?, kode_akun = ?, nama_akun = ?, tipe_akun = ?, saldo_normal = ?, is_kas = ?, updated_by = ? WHERE id = ? AND user_id = ?");
            $stmt->bind_param('issssiiii', $parent_id, $kode_akun, $nama_akun, $tipe_akun, $saldo_normal, $is_kas, $logged_in_user_id, $id, $user_id);
            if (!$stmt->execute()) {
                $errno = $conn->errno;
                $err = $stmt->error;
                $stmt->close();
                if ($errno == 1062) {
                    throw new Exception("Kode akun '{$kode_akun}' sudah digunakan oleh akun lain.");
                }
                throw new Exception("Gagal memperbarui akun: " . $err);
            }
            $stmt->close();
            log_activity($_SESSION['username'] ?? 'system', 'Update Akun COA', "Akun ID {$id} diperbarui.");
            http_response_code(200);
            echo json_encode(['status' => 'success', 'message' => 'Akun berhasil diperbarui.']);
            break;

        case 'delete':
            $id = (int)($_POST['id'] ?? 0);
            if ($id <= 0) {
                throw new Exception("ID akun tidak valid.");
            }

            $stmt_check_child = $conn->prepare("SELECT COUNT(*) as count FROM accounts WHERE parent_id = ?");
            $stmt_check_child->bind_param('i', $id);
            $stmt_check_child->execute();
            $child_count = $stmt_check_child->get_result()->fetch_assoc()['count'] ?? 0;
            $stmt_check_child->close();
            if ($child_count > 0) {
                throw new Exception("Tidak dapat menghapus akun karena memiliki sub-akun.");
            }

            $stmt_check_gl = $conn->prepare("SELECT COUNT(*) as count FROM general_ledger WHERE account_id = ? AND user_id = ?");
            $stmt_check_gl->bind_param('ii', $id, $user_id);
            $stmt_check_gl->execute();
            $gl_count = $stmt_check_gl->get_result()->fetch_assoc()['count'] ?? 0;
            $stmt_check_gl->close();
            if ($gl_count > 0) {
                throw new Exception("Tidak dapat menghapus akun karena sudah memiliki riwayat di buku besar (jurnal).");
            }

            $stmt = $conn->prepare("DELETE FROM accounts WHERE id = ? AND user_id = ?");
            $stmt->bind_param('ii', $id, $user_id);
            if (!$stmt->execute()) {
                $err = $stmt->error;
                $stmt->close();
                throw new Exception("Gagal menghapus akun: " . $err);
            }
            $affected = $stmt->affected_rows;
            $stmt->close();

            if ($affected === 0) {
                throw new Exception("Akun tidak ditemukan atau tidak ada data yang dihapus.");
            }

            log_activity($_SESSION['username'] ?? 'system', 'Hapus Akun COA', "Akun ID {$id} dihapus.");
            http_response_code(200);
            echo json_encode(['status' => 'success', 'message' => 'Akun berhasil dihapus.']);
            break;

        default:
            throw new Exception("Aksi tidak valid.");
    }
} catch (Exception $e) {
    http_response_code(400);
    echo json_encode(['status' => 'error', 'message' => $e->getMessage()]);
    error_log("COA Handler Error: " . $e->getMessage());
}
