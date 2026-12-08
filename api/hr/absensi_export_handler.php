<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/../../includes/bootstrap.php';
require_once PROJECT_ROOT . '/includes/ReportBuilders/AbsensiReportService.php';

if (!isset($_SESSION['loggedin']) || $_SESSION['loggedin'] !== true) {
    http_response_code(401);
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'message' => 'Unauthorized']);
    exit;
}

check_permission('hr_absensi', 'menu');

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'message' => 'Metode request tidak diizinkan.']);
    exit;
}

try {
    $type = strtolower(trim((string)($_GET['type'] ?? 'daily')));
    if (!in_array($type, ['daily', 'monthly'], true)) {
        throw new InvalidArgumentException('Jenis laporan export tidak valid.');
    }

    $bulan = isset($_GET['bulan']) && $_GET['bulan'] !== '' ? (int)$_GET['bulan'] : (int)date('n');
    $tahun = isset($_GET['tahun']) && $_GET['tahun'] !== '' ? (int)$_GET['tahun'] : (int)date('Y');
    if ($bulan < 1 || $bulan > 12) {
        throw new InvalidArgumentException('Parameter bulan tidak valid (harus 1-12).');
    }
    if ($tahun < 2000 || $tahun > 2100) {
        throw new InvalidArgumentException('Parameter tahun tidak valid.');
    }

    $tanggal = !empty($_GET['tanggal']) ? trim((string)$_GET['tanggal']) : null;
    $tanggalMulai = !empty($_GET['tanggal_mulai']) ? trim((string)$_GET['tanggal_mulai']) : null;
    $tanggalSelesai = !empty($_GET['tanggal_selesai']) ? trim((string)$_GET['tanggal_selesai']) : null;

    if ($tanggal !== null && !AbsensiReportService::isValidDate($tanggal)) {
        throw new InvalidArgumentException('Format tanggal tidak valid (gunakan YYYY-MM-DD).');
    }
    if (($tanggalMulai !== null && $tanggalSelesai === null) || ($tanggalMulai === null && $tanggalSelesai !== null)) {
        throw new InvalidArgumentException('Tanggal mulai dan tanggal selesai harus diisi keduanya.');
    }
    if ($tanggalMulai !== null && $tanggalSelesai !== null) {
        if (!AbsensiReportService::isValidDate($tanggalMulai) || !AbsensiReportService::isValidDate($tanggalSelesai)) {
            throw new InvalidArgumentException('Format rentang tanggal tidak valid (gunakan YYYY-MM-DD).');
        }
        if ($tanggalMulai > $tanggalSelesai) {
            throw new InvalidArgumentException('Tanggal mulai tidak boleh lebih besar dari tanggal selesai.');
        }
    }

    $filters = [
        'bulan'           => $bulan,
        'tahun'           => $tahun,
        'tanggal'         => $tanggal,
        'tanggal_mulai'   => $tanggalMulai,
        'tanggal_selesai' => $tanggalSelesai,
        'divisi_id'       => !empty($_GET['divisi_id']) ? (int)$_GET['divisi_id'] : null,
        'karyawan_id'     => !empty($_GET['karyawan_id']) ? (int)$_GET['karyawan_id'] : null,
        'status'          => $_GET['status'] ?? '',
        'search'          => $_GET['search'] ?? '',
    ];

    $conn = Database::getInstance()->getConnection();
    $service = new AbsensiReportService($conn);
    $bulanPad = str_pad((string)$bulan, 2, '0', STR_PAD_LEFT);

    if ($type === 'daily') {
        $report = $service->getDailyLogReport($filters);
        $writer = $service->buildDailyLogXlsx($report);

        if ($tanggal !== null) {
            $suffix = $tanggal;
        } elseif ($tanggalMulai !== null && $tanggalSelesai !== null) {
            $suffix = "{$tanggalMulai}_sd_{$tanggalSelesai}";
        } else {
            $suffix = "{$tahun}-{$bulanPad}";
        }
        $filename = "Laporan_Log_Absensi_Harian_{$suffix}.xlsx";
    } else {
        $report = $service->getMonthlyRecapReport($filters);
        $writer = $service->buildMonthlyRecapXlsx($report);
        $filename = "Laporan_Rekapitulasi_Absensi_Bulanan_{$tahun}-{$bulanPad}.xlsx";
    }

    if (!empty($_SESSION['username'])) {
        log_activity($_SESSION['username'], 'Export Laporan Absensi', "Tipe: {$type}, File: {$filename}");
    }

    $writer->output($filename);
    exit;
} catch (InvalidArgumentException $e) {
    http_response_code(400);
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'message' => $e->getMessage()]);
} catch (Throwable $e) {
    error_log('Absensi Export Error: ' . $e->getMessage());
    http_response_code(500);
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'message' => 'Terjadi kesalahan saat membuat file Excel: ' . $e->getMessage()]);
}
