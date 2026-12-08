<?php
header('Content-Type: application/json');
require_once __DIR__ . '/../../includes/bootstrap.php';

// Cek autentikasi
if (!isset($_SESSION['loggedin']) || $_SESSION['loggedin'] !== true) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Unauthorized']);
    exit;
}

check_permission('hr_absensi', 'menu');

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
        $bulan = isset($_GET['bulan']) ? max(1, min(12, (int)$_GET['bulan'])) : (int)date('n');
        $tahun = isset($_GET['tahun']) ? max(2000, min(2100, (int)$_GET['tahun'])) : (int)date('Y');
        $divisi_id = !empty($_GET['divisi_id']) ? (int)$_GET['divisi_id'] : null;
        $karyawan_id = !empty($_GET['karyawan_id']) ? (int)$_GET['karyawan_id'] : null;

        // Aksi untuk mengambil data master
        if (isset($_GET['action'])) {
            if ($_GET['action'] === 'get_golongan') {
                $result = $conn->query("SELECT nama_golongan FROM hr_absensi_golongan WHERE is_active = 1 ORDER BY nama_golongan");
                $data = $result ? $result->fetch_all(MYSQLI_ASSOC) : [];
                echo json_encode(['success' => true, 'data' => $data]);
                exit;
            }
            if ($_GET['action'] === 'get_status') {
                $result = $conn->query("SELECT nama_status FROM hr_absensi_status WHERE is_active = 1 ORDER BY id");
                $data = $result ? $result->fetch_all(MYSQLI_ASSOC) : [];
                echo json_encode(['success' => true, 'data' => $data]);
                exit;
            }
        }

        // Aksi utama: mengambil daftar absensi
        $sql = "SELECT a.*, k.nama_lengkap, k.nip, k.status AS status_karyawan, s.badge_class 
                FROM hr_absensi a 
                JOIN hr_karyawan k ON a.karyawan_id = k.id 
                LEFT JOIN hr_absensi_status s ON a.status = s.nama_status
                WHERE 1=1";

        $params = [];
        $types = "";

        if (!empty($_GET['search'])) {
            $search = "%" . trim($_GET['search']) . "%";
            $sql .= " AND (k.nama_lengkap LIKE ? OR k.nip LIKE ?)";
            $params[] = $search;
            $params[] = $search;
            $types .= "ss";
        }

        if (!empty($_GET['tanggal'])) {
            $sql .= " AND a.tanggal = ?";
            $params[] = $_GET['tanggal'];
            $types .= "s";
        } else {
            // Jika tidak ada filter tanggal spesifik, filter berdasarkan bulan & tahun
            $sql .= " AND MONTH(a.tanggal) = ? AND YEAR(a.tanggal) = ?";
            $params[] = $bulan;
            $params[] = $tahun;
            $types .= "ii";
        }

        if (!empty($_GET['status'])) {
            $sql .= " AND a.status = ?";
            $params[] = $_GET['status'];
            $types .= "s";
        }

        if ($divisi_id) {
            $sql .= " AND k.divisi_id = ?";
            $params[] = $divisi_id;
            $types .= "i";
        }

        if ($karyawan_id) {
            $sql .= " AND a.karyawan_id = ?";
            $params[] = $karyawan_id;
            $types .= "i";
        }

        $sql .= " ORDER BY a.tanggal DESC, k.nama_lengkap ASC";

        $stmt = $conn->prepare($sql);
        if (!empty($params)) {
            $stmt->bind_param($types, ...$params);
        }

        $stmt->execute();
        $result = $stmt->get_result();
        $data = $result->fetch_all(MYSQLI_ASSOC);
        $stmt->close();

        // Hitung total karyawan aktif bekerja (aktif, probation, kontrak) untuk referensi persentase
        $sql_count = "SELECT COUNT(id) as total FROM hr_karyawan WHERE status IN ('aktif', 'probation', 'kontrak')";
        if ($divisi_id) {
            $sql_count .= " AND divisi_id = ?";
            $stmt_count = $conn->prepare($sql_count);
            $stmt_count->bind_param("i", $divisi_id);
            $stmt_count->execute();
            $row_count = $stmt_count->get_result()->fetch_assoc();
            $total_karyawan = (int)($row_count['total'] ?? 0);
            $stmt_count->close();
        } else {
            $res_count = $conn->query($sql_count);
            $row_count = $res_count ? $res_count->fetch_assoc() : null;
            $total_karyawan = (int)($row_count['total'] ?? 0);
        }

        // Ambil data untuk grafik harian
        $sql_chart = "SELECT 
                        DAY(a.tanggal) as day,
                        SUM(CASE WHEN a.status = 'hadir' THEN 1 ELSE 0 END) as hadir,
                        SUM(CASE WHEN a.status = 'sakit' THEN 1 ELSE 0 END) as sakit,
                        SUM(CASE WHEN a.status = 'izin' THEN 1 ELSE 0 END) as izin,
                        SUM(CASE WHEN a.status = 'alpa' THEN 1 ELSE 0 END) as alpa
                    FROM hr_absensi a
                    " . ($divisi_id ? "JOIN hr_karyawan k ON a.karyawan_id = k.id" : "") . "
                    WHERE MONTH(a.tanggal) = ? AND YEAR(a.tanggal) = ?";

        if ($divisi_id) {
            $sql_chart .= " AND k.divisi_id = ?";
        }

        $sql_chart .= "
                    GROUP BY DAY(a.tanggal) 
                    ORDER BY day ASC";
        $stmt_chart = $conn->prepare($sql_chart);
        if ($divisi_id) {
            $stmt_chart->bind_param("iii", $bulan, $tahun, $divisi_id);
        } else {
            $stmt_chart->bind_param("ii", $bulan, $tahun);
        }
        $stmt_chart->execute();
        $chart_data = $stmt_chart->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt_chart->close();

        // Ambil Top 5 Karyawan Rajin
        $sql_top = "SELECT 
                        k.nama_lengkap, 
                        k.nip,
                        COUNT(a.id) as total_hadir,
                        SEC_TO_TIME(AVG(TIME_TO_SEC(a.jam_masuk))) as avg_masuk,
                        SEC_TO_TIME(AVG(TIME_TO_SEC(a.jam_keluar))) as avg_pulang
                    FROM hr_absensi a
                    JOIN hr_karyawan k ON a.karyawan_id = k.id
                    WHERE a.status = 'hadir' 
                      AND MONTH(a.tanggal) = ?
                      AND YEAR(a.tanggal) = ?";

        if ($divisi_id) {
            $sql_top .= " AND k.divisi_id = ?";
        }

        $sql_top .= "
                    GROUP BY a.karyawan_id, k.nama_lengkap, k.nip
                    ORDER BY total_hadir DESC, avg_masuk ASC
                    LIMIT 5";
        $stmt_top = $conn->prepare($sql_top);
        if ($divisi_id) {
            $stmt_top->bind_param("iii", $bulan, $tahun, $divisi_id);
        } else {
            $stmt_top->bind_param("ii", $bulan, $tahun);
        }
        $stmt_top->execute();
        $top_employees = $stmt_top->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt_top->close();

        echo json_encode([
            'success' => true,
            'data' => $data,
            'total_karyawan' => $total_karyawan,
            'chart_data' => $chart_data,
            'top_employees' => $top_employees
        ]);

    } elseif ($method === 'POST') {
        $action = $_POST['action'] ?? '';

        if ($action === 'save') {
            if (empty($_POST['karyawan_id']) || empty($_POST['tanggal'])) {
                throw new Exception("Karyawan dan Tanggal wajib diisi.");
            }

            $id = !empty($_POST['id']) ? (int)$_POST['id'] : null;
            $karyawan_id = (int)$_POST['karyawan_id'];
            $tanggal = trim((string)$_POST['tanggal']);
            $golongan = !empty($_POST['golongan']) ? trim((string)$_POST['golongan']) : null;
            $jam_masuk = !empty($_POST['jam_masuk']) ? trim((string)$_POST['jam_masuk']) : null;
            $jam_keluar = !empty($_POST['jam_keluar']) ? trim((string)$_POST['jam_keluar']) : null;
            $status = strtolower(trim((string)($_POST['status'] ?? 'hadir')));
            $keterangan = trim((string)($_POST['keterangan'] ?? ''));

            if ($karyawan_id <= 0) {
                throw new Exception("Karyawan tidak valid.");
            }

            $dt = DateTime::createFromFormat('Y-m-d', $tanggal);
            if ($dt === false || $dt->format('Y-m-d') !== $tanggal) {
                throw new Exception("Format tanggal tidak valid.");
            }

            if (!in_array($status, ['hadir', 'izin', 'sakit', 'alpa'], true)) {
                throw new Exception("Status absensi tidak valid.");
            }

            $timePattern = '/^(?:[01]\d|2[0-3]):[0-5]\d(?::[0-5]\d)?$/';
            if ($jam_masuk !== null) {
                if (!preg_match($timePattern, $jam_masuk)) {
                    throw new Exception("Format Jam Masuk tidak valid.");
                }
                if (strlen($jam_masuk) === 5) {
                    $jam_masuk .= ':00';
                }
            }
            if ($jam_keluar !== null) {
                if (!preg_match($timePattern, $jam_keluar)) {
                    throw new Exception("Format Jam Keluar tidak valid.");
                }
                if (strlen($jam_keluar) === 5) {
                    $jam_keluar .= ':00';
                }
            }

            // Pastikan karyawan ada
            $stmt_k = $conn->prepare("SELECT id FROM hr_karyawan WHERE id = ? LIMIT 1");
            $stmt_k->bind_param("i", $karyawan_id);
            $stmt_k->execute();
            if ($stmt_k->get_result()->num_rows === 0) {
                $stmt_k->close();
                throw new Exception("Data karyawan tidak ditemukan.");
            }
            $stmt_k->close();

            // Cegah duplikat absensi untuk karyawan & tanggal yang sama
            if ($id) {
                $stmt_dup = $conn->prepare("SELECT id FROM hr_absensi WHERE karyawan_id = ? AND tanggal = ? AND id != ? LIMIT 1");
                $stmt_dup->bind_param("isi", $karyawan_id, $tanggal, $id);
            } else {
                $stmt_dup = $conn->prepare("SELECT id FROM hr_absensi WHERE karyawan_id = ? AND tanggal = ? LIMIT 1");
                $stmt_dup->bind_param("is", $karyawan_id, $tanggal);
            }
            $stmt_dup->execute();
            $is_dup = $stmt_dup->get_result()->num_rows > 0;
            $stmt_dup->close();

            if ($is_dup) {
                http_response_code(409);
                echo json_encode(['success' => false, 'message' => 'Data absensi untuk karyawan pada tanggal tersebut sudah ada. Silakan edit data yang sudah ada.']);
                exit;
            }

            if ($id) {
                $stmt_exist = $conn->prepare("SELECT id FROM hr_absensi WHERE id = ? LIMIT 1");
                $stmt_exist->bind_param("i", $id);
                $stmt_exist->execute();
                if ($stmt_exist->get_result()->num_rows === 0) {
                    $stmt_exist->close();
                    http_response_code(404);
                    echo json_encode(['success' => false, 'message' => 'Data absensi tidak ditemukan.']);
                    exit;
                }
                $stmt_exist->close();

                $stmt = $conn->prepare("UPDATE hr_absensi SET karyawan_id=?, tanggal=?, golongan=?, jam_masuk=?, jam_keluar=?, status=?, keterangan=? WHERE id=?");
                $stmt->bind_param("issssssi", $karyawan_id, $tanggal, $golongan, $jam_masuk, $jam_keluar, $status, $keterangan, $id);
            } else {
                $stmt = $conn->prepare("INSERT INTO hr_absensi (karyawan_id, tanggal, golongan, jam_masuk, jam_keluar, status, keterangan) VALUES (?, ?, ?, ?, ?, ?, ?)");
                $stmt->bind_param("issssss", $karyawan_id, $tanggal, $golongan, $jam_masuk, $jam_keluar, $status, $keterangan);
            }

            if ($stmt->execute()) {
                $stmt->close();
                echo json_encode(['success' => true, 'message' => 'Data absensi berhasil disimpan.']);
            } else {
                $err = $stmt->error;
                $stmt->close();
                throw new Exception("Gagal menyimpan data: " . $err);
            }

        } elseif ($action === 'delete') {
            $id = !empty($_POST['id']) ? (int)$_POST['id'] : null;
            if (!$id) {
                throw new Exception("ID tidak valid.");
            }

            $stmt = $conn->prepare("DELETE FROM hr_absensi WHERE id = ?");
            $stmt->bind_param("i", $id);

            if ($stmt->execute()) {
                $affected = $stmt->affected_rows;
                $stmt->close();
                if ($affected === 0) {
                    http_response_code(404);
                    echo json_encode(['success' => false, 'message' => 'Data absensi tidak ditemukan.']);
                    exit;
                }
                echo json_encode(['success' => true, 'message' => 'Data absensi berhasil dihapus.']);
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
