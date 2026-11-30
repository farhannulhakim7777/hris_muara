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
        echo json_encode(['success' => false, 'message' => 'Anda tidak memiliki izin untuk mengubah pengaturan pajak & BPJS.']);
        exit;
    }

    verify_csrf_token();
} elseif ($method !== 'GET') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Metode request tidak diizinkan.']);
    exit;
}

$conn = Database::getInstance()->getConnection();

$ptkp_keys = [
    'ptkp_tk0',
    'ptkp_k0',
    'ptkp_k1',
    'ptkp_k2',
    'ptkp_k3',
];

$bpjs_keys = [
    'bpjs_kes_perusahaan',
    'bpjs_kes_karyawan',
    'bpjs_tk_jht_perusahaan',
    'bpjs_tk_jht_karyawan',
    'bpjs_tk_jp_perusahaan',
    'bpjs_tk_jp_karyawan',
];

$allowed_keys = array_merge($ptkp_keys, $bpjs_keys);

try {
    if ($method === 'GET') {
        $sql = "SELECT setting_key, setting_value FROM hr_pengaturan_pajak";
        $result = $conn->query($sql);
        if (!$result) {
            throw new Exception("Gagal mengambil data pengaturan pajak.");
        }

        $settings = [];
        while ($row = $result->fetch_assoc()) {
            $settings[$row['setting_key']] = $row['setting_value'];
        }

        http_response_code(200);
        echo json_encode(['success' => true, 'data' => $settings]);
        exit;
    }

    $action = $_POST['action'] ?? '';
    if ($action !== 'save_settings') {
        throw new Exception("Aksi tidak valid.");
    }

    $updates = [];
    foreach ($allowed_keys as $key) {
        if (!isset($_POST[$key])) {
            continue;
        }
        $raw = trim((string)$_POST[$key]);
        if ($raw === '' || !is_numeric($raw)) {
            throw new Exception("Nilai untuk '{$key}' harus berupa angka yang valid.");
        }
        $val = (float)$raw;
        if ($val < 0) {
            throw new Exception("Nilai untuk '{$key}' tidak boleh negatif.");
        }
        if (in_array($key, $bpjs_keys, true) && $val > 100) {
            throw new Exception("Tarif BPJS '{$key}' tidak boleh melebihi 100%.");
        }
        $updates[$key] = (string)$raw;
    }

    if (empty($updates)) {
        throw new Exception("Tidak ada data pengaturan yang dikirim.");
    }

    $conn->begin_transaction();
    try {
        $stmt = $conn->prepare(
            "INSERT INTO hr_pengaturan_pajak (setting_key, setting_value) VALUES (?, ?)
             ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)"
        );
        if (!$stmt) {
            throw new Exception("Gagal menyiapkan query penyimpanan.");
        }

        foreach ($updates as $key => $val) {
            $stmt->bind_param("ss", $key, $val);
            if (!$stmt->execute()) {
                $err = $stmt->error;
                $stmt->close();
                throw new Exception("Gagal menyimpan pengaturan '{$key}': " . $err);
            }
        }
        $stmt->close();

        $conn->commit();
        http_response_code(200);
        echo json_encode(['success' => true, 'message' => 'Pengaturan pajak & BPJS berhasil disimpan.']);
        exit;
    } catch (Exception $e) {
        $conn->rollback();
        throw $e;
    }
} catch (Exception $e) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    error_log("Pengaturan Pajak Handler Error: " . $e->getMessage());
}
