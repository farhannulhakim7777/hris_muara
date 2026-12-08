<?php
header('Content-Type: application/json');
require_once __DIR__ . '/../../includes/bootstrap.php';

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
} elseif ($method !== 'GET') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Metode request tidak diizinkan.']);
    exit;
}

try {
    if ($method === 'GET') {
        $action = $_GET['action'] ?? 'list';

        if ($action === 'list') {
            $sql = "SELECT o.*, k.nama_lengkap, k.nip, j.nama_jabatan 
                    FROM hr_offboarding o
                    JOIN hr_karyawan k ON o.karyawan_id = k.id
                    LEFT JOIN hr_jabatan j ON k.jabatan_id = j.id
                    ORDER BY o.status ASC, o.tanggal_efektif ASC";
            $data = $conn->query($sql)->fetch_all(MYSQLI_ASSOC);
            echo json_encode(['success' => true, 'data' => $data]);
        }

    } elseif ($method === 'POST') {
        $action = $_POST['action'] ?? '';

        if ($action === 'initiate') {
            $karyawan_id = !empty($_POST['karyawan_id']) ? (int)$_POST['karyawan_id'] : 0;
            $tipe = trim((string)($_POST['tipe'] ?? ''));
            $tanggal_pengajuan = trim((string)($_POST['tanggal_pengajuan'] ?? ''));
            $tanggal_efektif = trim((string)($_POST['tanggal_efektif'] ?? ''));
            $alasan = trim((string)($_POST['alasan'] ?? ''));

            if ($karyawan_id <= 0) {
                throw new Exception("ID karyawan tidak valid.");
            }
            if (!in_array($tipe, ['resign', 'terminate'], true)) {
                throw new Exception("Tipe offboarding tidak valid.");
            }
            $dtPengajuan = DateTime::createFromFormat('Y-m-d', $tanggal_pengajuan);
            $dtEfektif = DateTime::createFromFormat('Y-m-d', $tanggal_efektif);
            if (!$dtPengajuan || $dtPengajuan->format('Y-m-d') !== $tanggal_pengajuan ||
                !$dtEfektif || $dtEfektif->format('Y-m-d') !== $tanggal_efektif) {
                throw new Exception("Format tanggal pengajuan atau tanggal efektif tidak valid.");
            }
            if ($alasan === '') {
                throw new Exception("Alasan offboarding wajib diisi.");
            }

            // Pastikan karyawan ada
            $stmt_kar = $conn->prepare("SELECT id FROM hr_karyawan WHERE id = ?");
            $stmt_kar->bind_param("i", $karyawan_id);
            $stmt_kar->execute();
            $kar_exists = $stmt_kar->get_result()->fetch_assoc();
            $stmt_kar->close();
            if (!$kar_exists) {
                throw new Exception("Karyawan tidak ditemukan.");
            }

            // Cek apakah karyawan sudah dalam proses offboarding
            $stmt_check = $conn->prepare("SELECT id FROM hr_offboarding WHERE karyawan_id = ? AND status = 'proses'");
            $stmt_check->bind_param("i", $karyawan_id);
            $stmt_check->execute();
            $already_in_process = $stmt_check->get_result()->num_rows > 0;
            $stmt_check->close();
            if ($already_in_process) {
                throw new Exception("Karyawan ini sudah dalam proses offboarding.");
            }

            $stmt = $conn->prepare("INSERT INTO hr_offboarding (karyawan_id, tipe, tanggal_pengajuan, tanggal_efektif, alasan) VALUES (?, ?, ?, ?, ?)");
            $stmt->bind_param("issss", $karyawan_id, $tipe, $tanggal_pengajuan, $tanggal_efektif, $alasan);
            
            if ($stmt->execute()) {
                $stmt->close();
                echo json_encode(['success' => true, 'message' => 'Proses offboarding berhasil dimulai.']);
            } else {
                $err = $stmt->error;
                $stmt->close();
                throw new Exception("Gagal memulai proses: " . $err);
            }
        }
        elseif ($action === 'update_checklist') {
            $id = !empty($_POST['id']) ? (int)$_POST['id'] : 0;
            $checklist_data = $_POST['checklist_data'] ?? '[]';

            if ($id <= 0) {
                throw new Exception("ID offboarding tidak valid.");
            }

            $stmt = $conn->prepare("UPDATE hr_offboarding SET checklist_data = ? WHERE id = ?");
            $stmt->bind_param("si", $checklist_data, $id);
            
            if ($stmt->execute()) {
                $stmt->close();
                echo json_encode(['success' => true, 'message' => 'Checklist berhasil diperbarui.']);
            } else {
                $stmt->close();
                throw new Exception("Gagal memperbarui checklist.");
            }
        }
        elseif ($action === 'finalize') {
            $id = !empty($_POST['id']) ? (int)$_POST['id'] : 0;
            if ($id <= 0) {
                throw new Exception("ID offboarding tidak valid.");
            }

            $conn->begin_transaction();
            try {
                // 1. Get Karyawan ID
                $stmt_get = $conn->prepare("SELECT karyawan_id FROM hr_offboarding WHERE id = ?");
                $stmt_get->bind_param("i", $id);
                $stmt_get->execute();
                $row_get = $stmt_get->get_result()->fetch_assoc();
                $stmt_get->close();

                $karyawan_id = $row_get ? (int)$row_get['karyawan_id'] : 0;
                if ($karyawan_id <= 0) throw new Exception("Data offboarding tidak ditemukan.");

                // 2. Update status offboarding
                $stmt_off = $conn->prepare("UPDATE hr_offboarding SET status = 'selesai' WHERE id = ?");
                $stmt_off->bind_param("i", $id);
                $stmt_off->execute();
                $stmt_off->close();

                // 3. Update status karyawan
                $stmt_kar = $conn->prepare("UPDATE hr_karyawan SET status = 'nonaktif' WHERE id = ?");
                $stmt_kar->bind_param("i", $karyawan_id);
                $stmt_kar->execute();
                $stmt_kar->close();

                // 4. (Optional) Deactivate user login
                $stmt_user = $conn->prepare("UPDATE users SET is_active = 0 WHERE id = (SELECT user_id FROM hr_karyawan WHERE id = ?)");
                $stmt_user->bind_param("i", $karyawan_id);
                $stmt_user->execute();
                $stmt_user->close();

                $conn->commit();
                echo json_encode(['success' => true, 'message' => 'Proses offboarding telah selesai. Status karyawan diubah menjadi nonaktif.']);

            } catch (Exception $e) {
                $conn->rollback();
                throw $e;
            }
        }
        elseif ($action === 'delete') {
            $id = (int)$_POST['id'];
            $stmt = $conn->prepare("DELETE FROM hr_offboarding WHERE id = ? AND status = 'proses'");
            $stmt->bind_param("i", $id);
            if ($stmt->execute() && $stmt->affected_rows > 0) {
                echo json_encode(['success' => true, 'message' => 'Proses offboarding dibatalkan.']);
            } else {
                throw new Exception("Gagal membatalkan. Mungkin proses sudah selesai.");
            }
        }
    }
} catch (Exception $e) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => $e->getMessage()]);
}
?>