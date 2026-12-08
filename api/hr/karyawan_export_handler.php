<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/../../includes/bootstrap.php';
require_once PROJECT_ROOT . '/includes/ReportBuilders/KaryawanReportService.php';

if (!isset($_SESSION['loggedin']) || $_SESSION['loggedin'] !== true) {
    http_response_code(401);
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'message' => 'Unauthorized']);
    exit;
}

check_permission('hr_karyawan', 'menu');

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'message' => 'Metode request tidak diizinkan.']);
    exit;
}

try {
    $status = strtolower(trim((string)($_GET['status'] ?? '')));
    if ($status !== '' && !in_array($status, KaryawanReportService::VALID_STATUSES, true)) {
        throw new InvalidArgumentException('Filter status karyawan tidak valid.');
    }

    $divisiId = null;
    if (isset($_GET['divisi_id']) && $_GET['divisi_id'] !== '') {
        if (!ctype_digit((string)$_GET['divisi_id']) || (int)$_GET['divisi_id'] <= 0) {
            throw new InvalidArgumentException('Parameter divisi_id tidak valid.');
        }
        $divisiId = (int)$_GET['divisi_id'];
    }

    $jabatanId = null;
    if (isset($_GET['jabatan_id']) && $_GET['jabatan_id'] !== '') {
        if (!ctype_digit((string)$_GET['jabatan_id']) || (int)$_GET['jabatan_id'] <= 0) {
            throw new InvalidArgumentException('Parameter jabatan_id tidak valid.');
        }
        $jabatanId = (int)$_GET['jabatan_id'];
    }

    $kantorId = null;
    if (isset($_GET['kantor_id']) && $_GET['kantor_id'] !== '') {
        if (!ctype_digit((string)$_GET['kantor_id']) || (int)$_GET['kantor_id'] <= 0) {
            throw new InvalidArgumentException('Parameter kantor_id tidak valid.');
        }
        $kantorId = (int)$_GET['kantor_id'];
    }

    $golonganGajiId = null;
    if (isset($_GET['golongan_gaji_id']) && $_GET['golongan_gaji_id'] !== '') {
        if (!ctype_digit((string)$_GET['golongan_gaji_id']) || (int)$_GET['golongan_gaji_id'] <= 0) {
            throw new InvalidArgumentException('Parameter golongan_gaji_id tidak valid.');
        }
        $golonganGajiId = (int)$_GET['golongan_gaji_id'];
    }

    $filters = [
        'search'           => trim((string)($_GET['search'] ?? '')),
        'status'           => $status,
        'divisi_id'        => $divisiId,
        'jabatan_id'       => $jabatanId,
        'kantor_id'        => $kantorId,
        'golongan_gaji_id' => $golonganGajiId,
    ];

    $conn = Database::getInstance()->getConnection();
    $service = new KaryawanReportService($conn);
    $report = $service->getMasterEmployeeReport($filters);
    $writer = $service->buildMasterEmployeeXlsx($report);

    $dateSuffix = date('Y-m-d_His');
    $filename = "Laporan_Master_Data_Karyawan_{$dateSuffix}.xlsx";

    if (!empty($_SESSION['username'])) {
        log_activity(
            $_SESSION['username'],
            'Export Laporan Master Karyawan',
            "Total: {$report['summary']['total_karyawan']} karyawan, File: {$filename}"
        );
    }

    $writer->output($filename);
    exit;
} catch (InvalidArgumentException $e) {
    http_response_code(400);
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'message' => $e->getMessage()]);
} catch (Throwable $e) {
    error_log('Karyawan Export Error: ' . $e->getMessage());
    http_response_code(500);
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'message' => 'Terjadi kesalahan saat membuat file Excel: ' . $e->getMessage()]);
}
