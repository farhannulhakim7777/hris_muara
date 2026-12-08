<?php
header('Content-Type: application/json');
require_once __DIR__ . '/../../includes/bootstrap.php';
require_once PROJECT_ROOT . '/includes/ReportBuilders/KaryawanReportService.php';

// Cek autentikasi
if (!isset($_SESSION['loggedin']) || $_SESSION['loggedin'] !== true) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Unauthorized']);
    exit;
}

// Cek otorisasi untuk operasi yang mengubah data (POST)
// Hanya admin yang boleh mengubah data karyawan
$method = $_SERVER['REQUEST_METHOD'];
if ($method === 'POST') {
    $user_role = strtolower((string)($_SESSION['role'] ?? ''));
    $role_id = (int)($_SESSION['role_id'] ?? 0);
    if ($user_role !== 'admin' && $role_id !== 1) {
        http_response_code(403);
        echo json_encode(['success' => false, 'message' => 'Anda tidak memiliki izin untuk melakukan operasi ini. Hanya admin yang boleh mengubah data karyawan.']);
        exit;
    }
    verify_csrf_token();
} elseif ($method !== 'GET') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Metode request tidak diizinkan.']);
    exit;
}

$conn = Database::getInstance()->getConnection();

function verify_optional_fk(mysqli $conn, string $table, ?int $id, string $label): void {
    if ($id === null) {
        return;
    }
    $allowed = ['hr_jabatan', 'hr_divisi', 'hr_kantor', 'hr_golongan_gaji', 'hr_jadwal_kerja', 'hr_karyawan'];
    if (!in_array($table, $allowed, true)) {
        throw new Exception("Referensi tabel tidak valid.");
    }
    $stmt = $conn->prepare("SELECT id FROM {$table} WHERE id = ? LIMIT 1");
    $stmt->bind_param("i", $id);
    $stmt->execute();
    $found = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$found) {
        throw new Exception("{$label} yang dipilih tidak ditemukan.");
    }
}

try {
    if ($method === 'GET' && (!isset($_GET['action']) || $_GET['action'] === 'list')) {
        // Ambil data karyawan dengan filter pencarian, status, divisi, jabatan, dan kantor
        $sql = "SELECT k.*, j.nama_jabatan, COALESCE(j.tunjangan, 0) as tunjangan_jabatan,
                d.nama_divisi, jk.nama_jadwal, jk.jam_masuk, jk.jam_pulang,
                kt.nama_kantor, kt.jenis_kantor,
                gg.nama_golongan as nama_golongan_gaji, COALESCE(gg.gaji_pokok, 0) as gaji_pokok,
                atasan.nama_lengkap as nama_atasan,
                u.username as username_user,
                (SELECT id FROM hr_evaluasi_probation WHERE karyawan_id = k.id ORDER BY created_at DESC LIMIT 1) as latest_probation_evaluation_id,
                (SELECT COUNT(*) FROM hr_evaluasi_probation WHERE karyawan_id = k.id) as probation_history_count,
                (SELECT COUNT(*) FROM hr_riwayat_gaji WHERE karyawan_id = k.id) as salary_history_count
                FROM hr_karyawan k 
                LEFT JOIN hr_jabatan j ON k.jabatan_id = j.id 
                LEFT JOIN hr_jadwal_kerja jk ON k.jadwal_kerja_id = jk.id
                LEFT JOIN hr_divisi d ON k.divisi_id = d.id
                LEFT JOIN hr_kantor kt ON k.kantor_id = kt.id
                LEFT JOIN hr_golongan_gaji gg ON k.golongan_gaji_id = gg.id
                LEFT JOIN hr_karyawan atasan ON k.atasan_id = atasan.id
                LEFT JOIN users u ON k.user_id = u.id
                WHERE 1=1";
        
        $params = [];
        $types = "";

        if (!empty($_GET['search'])) {
            $search = "%" . trim((string)$_GET['search']) . "%";
            $sql .= " AND (k.nip LIKE ? OR k.nama_lengkap LIKE ? OR k.email LIKE ? OR k.no_hp LIKE ?)";
            $params[] = $search;
            $params[] = $search;
            $params[] = $search;
            $params[] = $search;
            $types .= "ssss";
        }

        if (!empty($_GET['status'])) {
            $statusFilter = strtolower(trim((string)$_GET['status']));
            if (!in_array($statusFilter, KaryawanReportService::VALID_STATUSES, true)) {
                throw new Exception("Filter status karyawan tidak valid.");
            }
            $sql .= " AND k.status = ?";
            $params[] = $statusFilter;
            $types .= "s";
        }

        if (!empty($_GET['divisi_id'])) {
            $sql .= " AND k.divisi_id = ?";
            $params[] = (int)$_GET['divisi_id'];
            $types .= "i";
        }

        if (!empty($_GET['jabatan_id'])) {
            $sql .= " AND k.jabatan_id = ?";
            $params[] = (int)$_GET['jabatan_id'];
            $types .= "i";
        }

        if (!empty($_GET['kantor_id'])) {
            $sql .= " AND k.kantor_id = ?";
            $params[] = (int)$_GET['kantor_id'];
            $types .= "i";
        }

        if (!empty($_GET['golongan_gaji_id'])) {
            $sql .= " AND k.golongan_gaji_id = ?";
            $params[] = (int)$_GET['golongan_gaji_id'];
            $types .= "i";
        }

        $sql .= " ORDER BY k.nama_lengkap ASC";

        $stmt = $conn->prepare($sql);
        if (!empty($params)) {
            $stmt->bind_param($types, ...$params);
        }
        
        $stmt->execute();
        $result = $stmt->get_result();
        $data = $result->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        
        echo json_encode(['success' => true, 'data' => $data]);

    } elseif ($method === 'GET' && isset($_GET['action']) && $_GET['action'] === 'master_report') {
        check_permission('hr_karyawan', 'menu');

        $status = strtolower(trim((string)($_GET['status'] ?? '')));
        if ($status !== '' && !in_array($status, KaryawanReportService::VALID_STATUSES, true)) {
            throw new Exception("Filter status karyawan tidak valid.");
        }

        $filters = [
            'search'           => trim((string)($_GET['search'] ?? '')),
            'status'           => $status,
            'divisi_id'        => !empty($_GET['divisi_id']) ? (int)$_GET['divisi_id'] : null,
            'jabatan_id'       => !empty($_GET['jabatan_id']) ? (int)$_GET['jabatan_id'] : null,
            'kantor_id'        => !empty($_GET['kantor_id']) ? (int)$_GET['kantor_id'] : null,
            'golongan_gaji_id' => !empty($_GET['golongan_gaji_id']) ? (int)$_GET['golongan_gaji_id'] : null,
        ];

        $service = new KaryawanReportService($conn);
        $report = $service->getMasterEmployeeReport($filters);
        // Nama/teks dari database tetap harus menghasilkan JSON valid meski ada byte UTF-8 lama yang rusak.
        echo json_encode(
            ['success' => true, 'data' => $report],
            JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
        );

    } elseif ($method === 'GET' && isset($_GET['action']) && $_GET['action'] === 'get_stats') {
        $sql = "SELECT 
                    COUNT(CASE WHEN status = 'aktif' THEN 1 END) as aktif,
                    COUNT(CASE WHEN status = 'nonaktif' THEN 1 END) as nonaktif,
                    COUNT(CASE WHEN status = 'probation' THEN 1 END) as probation,
                    COUNT(CASE WHEN status = 'kontrak' THEN 1 END) as kontrak,
                    COUNT(*) as total
                FROM hr_karyawan";
        $result = $conn->query($sql);
        $data = $result->fetch_assoc();
        echo json_encode(['success' => true, 'data' => $data]);

    } elseif ($method === 'GET' && isset($_GET['action']) && $_GET['action'] === 'get_org_chart_data') {
        // Ambil data untuk struktur organisasi
        $divisi_id = !empty($_GET['divisi_id']) ? (int)$_GET['divisi_id'] : null;
        
        $sql = "SELECT k.id, k.nama_lengkap, j.nama_jabatan, d.nama_divisi, k.atasan_id, u.foto_profil
                FROM hr_karyawan k
                LEFT JOIN hr_jabatan j ON k.jabatan_id = j.id
                LEFT JOIN hr_divisi d ON k.divisi_id = d.id
                LEFT JOIN users u ON k.user_id = u.id
                WHERE k.status = 'aktif'";
        
        if ($divisi_id) {
            $sql .= " AND k.divisi_id = ?";
            $stmt = $conn->prepare($sql);
            $stmt->bind_param("i", $divisi_id);
            $stmt->execute();
            $data = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
            $stmt->close();
        } else {
            $result = $conn->query($sql);
            $data = $result->fetch_all(MYSQLI_ASSOC);
        }
        
        echo json_encode(['success' => true, 'data' => $data]);

    } elseif ($method === 'GET' && isset($_GET['action']) && $_GET['action'] === 'get_detail') {
        $id = !empty($_GET['id']) ? (int)$_GET['id'] : 0;
        if ($id <= 0) {
            throw new Exception("ID karyawan tidak valid.");
        }
        $sql = "SELECT k.*, j.nama_jabatan, d.nama_divisi, jk.nama_jadwal, kt.nama_kantor, u.foto_profil
                FROM hr_karyawan k 
                LEFT JOIN hr_jabatan j ON k.jabatan_id = j.id 
                LEFT JOIN hr_jadwal_kerja jk ON k.jadwal_kerja_id = jk.id
                LEFT JOIN hr_divisi d ON k.divisi_id = d.id
                LEFT JOIN hr_kantor kt ON k.kantor_id = kt.id
                LEFT JOIN users u ON k.user_id = u.id
                WHERE k.id = ?";
        
        $stmt = $conn->prepare($sql);
        $stmt->bind_param("i", $id);
        $stmt->execute();
        $data = $stmt->get_result()->fetch_assoc();
        
        if ($data) {
            // Inisialisasi default array kosong
            $data['riwayat_jabatan'] = [];
            $data['riwayat_gaji'] = [];

            // Fetch job history
            $stmt_hist = $conn->prepare("
                SELECT rhj.tanggal_mulai, rhj.tanggal_selesai, hj.nama_jabatan 
                FROM hr_riwayat_jabatan rhj
                LEFT JOIN hr_jabatan hj ON rhj.jabatan_id = hj.id
                WHERE rhj.karyawan_id = ?
                ORDER BY rhj.tanggal_mulai DESC
            ");
            if ($stmt_hist) {
                $stmt_hist->bind_param("i", $id);
                if ($stmt_hist->execute()) $data['riwayat_jabatan'] = $stmt_hist->get_result()->fetch_all(MYSQLI_ASSOC);
            }
            $stmt_hist->close();

            // Fetch salary history
            $stmt_salary = $conn->prepare("
                SELECT tanggal_perubahan, gaji_lama, gaji_baru, keterangan
                FROM hr_riwayat_gaji
                WHERE karyawan_id = ?
                ORDER BY tanggal_perubahan DESC
            ");
            if ($stmt_salary) {
                $stmt_salary->bind_param("i", $id);
                if ($stmt_salary->execute()) $data['riwayat_gaji'] = $stmt_salary->get_result()->fetch_all(MYSQLI_ASSOC);
            }
            $stmt_salary->close();
        }
        
        if ($data) {
            echo json_encode(['success' => true, 'data' => $data]);
        } else {
            echo json_encode(['success' => false, 'message' => 'Karyawan tidak ditemukan']);
        }

    } elseif ($method === 'GET' && isset($_GET['action']) && $_GET['action'] === 'get_available_users') {
        // Ambil daftar user yang belum terhubung dengan karyawan lain
        // Atau sudah terhubung dengan karyawan yang sedang diedit
        $karyawan_id = !empty($_GET['karyawan_id']) ? (int)$_GET['karyawan_id'] : null;
        
        if ($karyawan_id === null) {
            // MODE ADD: Ambil semua user yang belum terhubung dengan karyawan manapun
            $sql = "SELECT u.id, u.username, u.nama_lengkap, u.role
                    FROM users u
                    WHERE NOT EXISTS (
                        SELECT 1
                        FROM hr_karyawan hk
                        WHERE hk.user_id = u.id
                    )
                    ORDER BY u.username ASC";
            
            $stmt = $conn->prepare($sql);
            $stmt->execute();
        } else {
            // MODE EDIT: Ambil user yang belum terhubung dengan karyawan lain
            // Kecuali user yang sudah terhubung dengan karyawan yang sedang diedit
            $sql = "SELECT u.id, u.username, u.nama_lengkap, u.role
                    FROM users u
                    WHERE NOT EXISTS (
                        SELECT 1
                        FROM hr_karyawan hk
                        WHERE hk.user_id = u.id
                        AND hk.id != ?
                    )
                    ORDER BY u.username ASC";
            
            $stmt = $conn->prepare($sql);
            $stmt->bind_param("i", $karyawan_id);
            $stmt->execute();
        }
        
        $data = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        
        echo json_encode(['success' => true, 'data' => $data]);

    } elseif ($method === 'POST' && isset($_POST['action']) && $_POST['action'] === 'get_probation_history') {
        $karyawan_id = !empty($_POST['karyawan_id']) ? (int)$_POST['karyawan_id'] : 0;
        if ($karyawan_id <= 0) {
            throw new Exception("ID karyawan tidak valid.");
        }
        
        $sql = "SELECT ep.*, u.nama_lengkap as nama_penilai 
                FROM hr_evaluasi_probation ep
                LEFT JOIN users u ON ep.penilai_id = u.id
                WHERE ep.karyawan_id = ? 
                ORDER BY ep.tanggal_evaluasi DESC";
        
        $stmt = $conn->prepare($sql);
        $stmt->bind_param("i", $karyawan_id);
        $stmt->execute();
        $data = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        
        echo json_encode(['success' => true, 'data' => $data]);

    } elseif ($method === 'POST' && isset($_POST['action']) && $_POST['action'] === 'get_salary_history') {
        $karyawan_id = !empty($_POST['karyawan_id']) ? (int)$_POST['karyawan_id'] : 0;
        if ($karyawan_id <= 0) {
            throw new Exception("ID karyawan tidak valid.");
        }
        
        $sql = "SELECT * FROM hr_riwayat_gaji 
                WHERE karyawan_id = ? 
                ORDER BY tanggal_perubahan DESC";
        
        $stmt = $conn->prepare($sql);
        $stmt->bind_param("i", $karyawan_id);
        $stmt->execute();
        $data = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        
        echo json_encode(['success' => true, 'data' => $data]);

    } elseif ($method === 'POST') {
        $action = $_POST['action'] ?? '';

        if ($action === 'save') {
            // Generate request ID for logging
            $request_id = uniqid('req_');
            
            // Validasi Input
            if (empty($_POST['nip']) || empty($_POST['nama_lengkap'])) {
                error_log("[$request_id] Validation failed: NIP or nama lengkap empty");
                throw new Exception("NIP dan Nama Lengkap wajib diisi.");
            }

            $id = !empty($_POST['id']) ? (int)$_POST['id'] : null;
            $nip = trim($_POST['nip']);
            $nama_lengkap = trim($_POST['nama_lengkap']);
            $jabatan_id = !empty($_POST['jabatan_id']) ? (int)$_POST['jabatan_id'] : null;
            $atasan_id = !empty($_POST['atasan_id']) ? (int)$_POST['atasan_id'] : null;
            $jadwal_kerja_id = !empty($_POST['jadwal_kerja_id']) ? (int)$_POST['jadwal_kerja_id'] : null;
            $divisi_id = !empty($_POST['divisi_id']) ? (int)$_POST['divisi_id'] : null;
            $kantor_id = !empty($_POST['kantor_id']) ? (int)$_POST['kantor_id'] : null;
            $golongan_gaji_id = !empty($_POST['golongan_gaji_id']) ? (int)$_POST['golongan_gaji_id'] : null;
            $tanggal_lahir = !empty($_POST['tanggal_lahir']) ? $_POST['tanggal_lahir'] : null;
            // Konversi format tanggal dari DD/MM/YYYY ke YYYY-MM-DD jika diperlukan
            if ($tanggal_lahir && preg_match('/^\d{2}\/\d{2}\/\d{4}$/', $tanggal_lahir)) {
                error_log("[$request_id] Converting date from DD/MM/YYYY to YYYY-MM-DD: $tanggal_lahir");
                $date = DateTime::createFromFormat('d/m/Y', $tanggal_lahir);
                if ($date !== false) {
                    $tanggal_lahir = $date->format('Y-m-d');
                    error_log("[$request_id] Converted date: $tanggal_lahir");
                } else {
                    error_log("[$request_id] Date conversion failed: $tanggal_lahir");
                    throw new Exception("Format tanggal lahir tidak valid.");
                }
            }
            $no_hp = !empty($_POST['no_hp']) ? trim($_POST['no_hp']) : null;
            $email = !empty($_POST['email']) ? trim($_POST['email']) : null;
            $tanggal_masuk = !empty($_POST['tanggal_masuk']) ? trim((string)$_POST['tanggal_masuk']) : null;
            if (!$tanggal_masuk) {
                throw new Exception("Tanggal masuk wajib diisi.");
            }
            if (!KaryawanReportService::isValidDate($tanggal_masuk)) {
                throw new Exception("Format tanggal masuk tidak valid (gunakan YYYY-MM-DD).");
            }

            $tanggal_berakhir_kontrak = !empty($_POST['tanggal_berakhir_kontrak']) ? trim((string)$_POST['tanggal_berakhir_kontrak']) : null;
            if ($tanggal_berakhir_kontrak !== null) {
                if (!KaryawanReportService::isValidDate($tanggal_berakhir_kontrak)) {
                    throw new Exception("Format tanggal berakhir kontrak tidak valid (gunakan YYYY-MM-DD).");
                }
                if ($tanggal_berakhir_kontrak < $tanggal_masuk) {
                    throw new Exception("Tanggal berakhir kontrak tidak boleh lebih awal dari tanggal masuk.");
                }
            }

            $status = !empty($_POST['status']) ? strtolower(trim((string)$_POST['status'])) : 'aktif';
            if (!in_array($status, KaryawanReportService::VALID_STATUSES, true)) {
                throw new Exception("Status karyawan tidak valid.");
            }

            $npwp = !empty($_POST['npwp']) ? trim((string)$_POST['npwp']) : null;
            if ($npwp !== null && mb_strlen($npwp, 'UTF-8') > 20) {
                throw new Exception("NPWP maksimal 20 karakter.");
            }

            $status_ptkp = trim((string)($_POST['status_ptkp'] ?? 'TK/0'));
            $validPtkp = ['TK/0', 'K/0', 'K/1', 'K/2', 'K/3'];
            if (!in_array($status_ptkp, $validPtkp, true)) {
                throw new Exception("Status PTKP tidak valid.");
            }

            $ikut_bpjs_kes = (!empty($_POST['ikut_bpjs_kes']) && in_array($_POST['ikut_bpjs_kes'], [1, '1', true, 'true', 'on'], true)) ? 1 : 0;
            $ikut_bpjs_tk = (!empty($_POST['ikut_bpjs_tk']) && in_array($_POST['ikut_bpjs_tk'], [1, '1', true, 'true', 'on'], true)) ? 1 : 0;
            $user_id = !empty($_POST['user_id']) && $_POST['user_id'] !== '0' ? (int)$_POST['user_id'] : null;

            if (mb_strlen($nip, 'UTF-8') > 50) {
                throw new Exception("NIP maksimal 50 karakter.");
            }
            if (mb_strlen($nama_lengkap, 'UTF-8') > 100) {
                throw new Exception("Nama lengkap maksimal 100 karakter.");
            }

            // Validasi referensi master data jika diisi
            verify_optional_fk($conn, 'hr_jabatan', $jabatan_id, 'Jabatan');
            verify_optional_fk($conn, 'hr_divisi', $divisi_id, 'Divisi');
            verify_optional_fk($conn, 'hr_kantor', $kantor_id, 'Kantor');
            verify_optional_fk($conn, 'hr_golongan_gaji', $golongan_gaji_id, 'Golongan gaji');
            verify_optional_fk($conn, 'hr_jadwal_kerja', $jadwal_kerja_id, 'Jadwal kerja');
            verify_optional_fk($conn, 'hr_karyawan', $atasan_id, 'Atasan langsung');

            // Validasi tanggal lahir (setelah konversi ke YYYY-MM-DD)
            if ($tanggal_lahir) {
                error_log("[$request_id] Validating tanggal_lahir: $tanggal_lahir");
                $date = DateTime::createFromFormat('Y-m-d', $tanggal_lahir);
                if ($date === false) {
                    error_log("[$request_id] Date format invalid after conversion: $tanggal_lahir");
                    throw new Exception("Format tanggal lahir tidak valid.");
                }
                // Check for errors like 31 February
                $errors = DateTime::getLastErrors();
                if ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0)) {
                    error_log("[$request_id] Date calendar error: " . print_r($errors, true));
                    throw new Exception("Tanggal lahir tidak valid.");
                }
                // Tanggal lahir boleh di masa depan, jadi tidak ada validasi timestamp
                error_log("[$request_id] Date validation passed");
            }

            // Validasi nomor HP
            if ($no_hp) {
                if (strlen($no_hp) > 20) {
                    throw new Exception("Nomor HP maksimal 20 karakter.");
                }
                // Validasi format nomor Indonesia: 08xxxxxxxxxx atau +628xxxxxxxxxx
                if (!preg_match('/^(\+62|0)[0-9]{8,20}$/', $no_hp)) {
                    throw new Exception("Format nomor HP tidak valid. Gunakan format 08xxxxxxxxxx atau +628xxxxxxxxxx.");
                }
                // Cek tanda + ganda
                if (substr_count($no_hp, '+') > 1) {
                    throw new Exception("Nomor HP tidak boleh memiliki lebih dari satu tanda +.");
                }
            }

            // Validasi email
            if ($email) {
                if (strlen($email) > 100) {
                    throw new Exception("Email maksimal 100 karakter.");
                }
                if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    throw new Exception("Format email tidak valid.");
                }
            }

            // Jika ID dikirim, verifikasi bahwa ID tersebut ada di database
            if ($id) {
                $stmt_check_id = $conn->prepare("SELECT id FROM hr_karyawan WHERE id = ?");
                $stmt_check_id->bind_param("i", $id);
                $stmt_check_id->execute();
                $id_exists = $stmt_check_id->get_result()->fetch_assoc();
                $stmt_check_id->close();

                if (!$id_exists) {
                    throw new Exception("Karyawan dengan ID tersebut tidak ditemukan.");
                }
            }

            // Cek NIP unik (kecuali untuk ID sendiri saat edit)
            $sql_check = "SELECT id FROM hr_karyawan WHERE nip = ?";
            $params_check = [$nip];
            $types_check = "s";

            if ($id) {
                $sql_check .= " AND id != ?";
                $params_check[] = $id;
                $types_check .= "i";
            }

            $stmt_check = $conn->prepare($sql_check);
            $stmt_check->bind_param($types_check, ...$params_check);
            $stmt_check->execute();
            if ($stmt_check->get_result()->num_rows > 0) {
                throw new Exception("NIP sudah digunakan oleh karyawan lain.");
            }
            $stmt_check->close();

            // Validasi user_id jika dipilih
            if ($user_id) {
                // Cek apakah user_id ada di tabel users
                $stmt_user_check = $conn->prepare("SELECT id FROM users WHERE id = ?");
                $stmt_user_check->bind_param("i", $user_id);
                $stmt_user_check->execute();
                if ($stmt_user_check->get_result()->num_rows == 0) {
                    $stmt_user_check->close();
                    throw new Exception("Akun pengguna tidak ditemukan.");
                }
                $stmt_user_check->close();

                // Cek apakah user_id sudah terhubung dengan karyawan lain
                $sql_user_check = "SELECT id FROM hr_karyawan WHERE user_id = ?";
                $params_user_check = [$user_id];
                $types_user_check = "i";

                if ($id) {
                    $sql_user_check .= " AND id != ?";
                    $params_user_check[] = $id;
                    $types_user_check .= "i";
                }

                $stmt_user_check2 = $conn->prepare($sql_user_check);
                $stmt_user_check2->bind_param($types_user_check, ...$params_user_check);
                $stmt_user_check2->execute();
                if ($stmt_user_check2->get_result()->num_rows > 0) {
                    $stmt_user_check2->close();
                    throw new Exception("Akun pengguna ini sudah terhubung dengan karyawan lain.");
                }
                $stmt_user_check2->close();
            }

            // Mulai transaksi database untuk operasi INSERT/UPDATE yang aman
            error_log("[$request_id] Starting transaction");
            $conn->begin_transaction();

            try {
                if ($id) {
                    error_log("[$request_id] UPDATE mode: karyawan_id=$id");
                    // UPDATE - Pastikan ID valid dan ditemukan
                    if ($atasan_id == $id) {
                        throw new Exception("Karyawan tidak bisa menjadi atasan untuk dirinya sendiri.");
                    }

                    // Get old jabatan_id before update
                    $stmt_old_jabatan = $conn->prepare("SELECT jabatan_id FROM hr_karyawan WHERE id = ?");
                    $stmt_old_jabatan->bind_param("i", $id);
                    $stmt_old_jabatan->execute();
                    $old_jabatan_result = $stmt_old_jabatan->get_result()->fetch_assoc();
                    $old_jabatan_id = $old_jabatan_result ? $old_jabatan_result['jabatan_id'] : null;
                    $stmt_old_jabatan->close();

                    // Cek perubahan gaji/golongan untuk riwayat
                    $stmt_old = $conn->prepare("SELECT k.golongan_gaji_id, gg.gaji_pokok FROM hr_karyawan k LEFT JOIN hr_golongan_gaji gg ON k.golongan_gaji_id = gg.id WHERE k.id = ?");
                    $stmt_old->bind_param("i", $id);
                    $stmt_old->execute();
                    $old_data = $stmt_old->get_result()->fetch_assoc();
                    $stmt_old->close();

                    // Ambil gaji baru berdasarkan golongan baru
                    $gaji_baru = 0;
                    if ($golongan_gaji_id) {
                        $stmt_new_gaji = $conn->prepare("SELECT gaji_pokok FROM hr_golongan_gaji WHERE id = ?");
                        $stmt_new_gaji->bind_param("i", $golongan_gaji_id);
                        $stmt_new_gaji->execute();
                        $res_new_gaji = $stmt_new_gaji->get_result()->fetch_assoc();
                        if ($res_new_gaji) $gaji_baru = $res_new_gaji['gaji_pokok'];
                        $stmt_new_gaji->close();
                    }

                    $gaji_lama = $old_data['gaji_pokok'] ?? 0;

                    // Jika ada perubahan golongan dan gaji berbeda, catat riwayat
                    if ($old_data && $old_data['golongan_gaji_id'] != $golongan_gaji_id && $gaji_lama != $gaji_baru) {
                        $tgl_perubahan = date('Y-m-d');
                        $ket_perubahan = "Perubahan Golongan Gaji";
                        $stmt_hist = $conn->prepare("INSERT INTO hr_riwayat_gaji (karyawan_id, tanggal_perubahan, gaji_lama, gaji_baru, keterangan) VALUES (?, ?, ?, ?, ?)");
                        $stmt_hist->bind_param("isdds", $id, $tgl_perubahan, $gaji_lama, $gaji_baru, $ket_perubahan);
                        $stmt_hist->execute();
                        $stmt_hist->close();
                    }

                    // Update Data
                    try {
                        $stmt = $conn->prepare("UPDATE hr_karyawan SET nip=?, nama_lengkap=?, email=?, no_hp=?, tanggal_lahir=?, jabatan_id=?, atasan_id=?, jadwal_kerja_id=?, divisi_id=?, kantor_id=?, golongan_gaji_id=?, tanggal_masuk=?, tanggal_berakhir_kontrak=?, user_id=?, status=?, npwp=?, status_ptkp=?, ikut_bpjs_kes=?, ikut_bpjs_tk=? WHERE id=?");
                        $stmt->bind_param("sssssiiiiiississsiii", $nip, $nama_lengkap, $email, $no_hp, $tanggal_lahir, $jabatan_id, $atasan_id, $jadwal_kerja_id, $divisi_id, $kantor_id, $golongan_gaji_id, $tanggal_masuk, $tanggal_berakhir_kontrak, $user_id, $status, $npwp, $status_ptkp, $ikut_bpjs_kes, $ikut_bpjs_tk, $id);

                        if (!$stmt->execute()) {
                            throw new Exception("Gagal mengupdate data: " . $stmt->error);
                        }
                        $stmt->close();
                    } catch (Exception $e) {
                        // Cek duplicate key error (error code 1062)
                        if ($e instanceof mysqli_sql_exception && $e->getCode() == 1062) {
                            throw new Exception("Akun pengguna ini sudah terhubung dengan karyawan lain.");
                        }
                        throw $e;
                    }

                    // After successful update, check if jabatan changed
                    if ($old_jabatan_id != $jabatan_id && $jabatan_id !== null) {
                        // End the previous job history record
                        $stmt_end_hist = $conn->prepare("UPDATE hr_riwayat_jabatan SET tanggal_selesai = CURDATE() WHERE karyawan_id = ? AND tanggal_selesai IS NULL");
                        $stmt_end_hist->bind_param("i", $id);
                        $stmt_end_hist->execute();
                        $stmt_end_hist->close();

                        // Insert new job history record
                        $stmt_new_hist = $conn->prepare("INSERT INTO hr_riwayat_jabatan (karyawan_id, jabatan_id, tanggal_mulai) VALUES (?, ?, CURDATE())");
                        $stmt_new_hist->bind_param("ii", $id, $jabatan_id);
                        $stmt_new_hist->execute();
                        $stmt_new_hist->close();
                    }
                } else {
                    // INSERT - ID kosong, buat data baru
                    error_log("[$request_id] INSERT mode");
                    try {
                        // === AUTO-CREATE USER ACCOUNT ===
                        // Username = NIP, password default = NIP (di-hash)
                        // Cek apakah username (NIP) sudah digunakan di tabel users
                        $stmt_user_exists = $conn->prepare("SELECT id FROM users WHERE username = ?");
                        $stmt_user_exists->bind_param("s", $nip);
                        $stmt_user_exists->execute();
                        $existing_user = $stmt_user_exists->get_result()->fetch_assoc();
                        $stmt_user_exists->close();

                        if ($existing_user) {
                            // Username sudah ada: gunakan akun yang sudah ada (link saja)
                            // Tapi pastikan akun itu belum terhubung ke karyawan lain
                            $existing_user_id = (int)$existing_user['id'];
                            $stmt_link_check = $conn->prepare("SELECT id FROM hr_karyawan WHERE user_id = ?");
                            $stmt_link_check->bind_param("i", $existing_user_id);
                            $stmt_link_check->execute();
                            $link_check = $stmt_link_check->get_result()->fetch_assoc();
                            $stmt_link_check->close();
                            if ($link_check) {
                                throw new Exception("Username '{$nip}' sudah digunakan oleh akun lain yang terhubung ke karyawan lain. Gunakan NIP yang berbeda atau hapus relasi akun tersebut terlebih dahulu.");
                            }
                            $auto_user_id = $existing_user_id;
                            error_log("[$request_id] Linked existing user id=$auto_user_id for NIP=$nip");
                        } else {
                            // Buat akun user baru: role_id=4 (Karyawan), password=NIP
                            $default_password = password_hash($nip, PASSWORD_DEFAULT);
                            $karyawan_role_id = 4; // role Karyawan
                            $stmt_insert_user = $conn->prepare("INSERT INTO users (username, nama_lengkap, password, role_id) VALUES (?, ?, ?, ?)");
                            $stmt_insert_user->bind_param("sssi", $nip, $nama_lengkap, $default_password, $karyawan_role_id);
                            if (!$stmt_insert_user->execute()) {
                                $user_err = $stmt_insert_user->error;
                                $stmt_insert_user->close();
                                error_log("[$request_id] INSERT users failed: $user_err");
                                throw new Exception("Gagal membuat akun pengguna: " . $user_err);
                            }
                            $auto_user_id = (int)$conn->insert_id;
                            $stmt_insert_user->close();
                            error_log("[$request_id] Created new user id=$auto_user_id for NIP=$nip");
                        }
                        // Override user_id dari form dengan user yang baru/ditemukan
                        $user_id = $auto_user_id;
                        // === END AUTO-CREATE USER ACCOUNT ===

                        $stmt = $conn->prepare("INSERT INTO hr_karyawan (nip, nama_lengkap, email, no_hp, tanggal_lahir, jabatan_id, atasan_id, jadwal_kerja_id, divisi_id, kantor_id, golongan_gaji_id, tanggal_masuk, tanggal_berakhir_kontrak, user_id, status, npwp, status_ptkp, ikut_bpjs_kes, ikut_bpjs_tk) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
                        error_log("[$request_id] INSERT prepared statement ready");
                        $stmt->bind_param("sssssiiiiiississsii", $nip, $nama_lengkap, $email, $no_hp, $tanggal_lahir, $jabatan_id, $atasan_id, $jadwal_kerja_id, $divisi_id, $kantor_id, $golongan_gaji_id, $tanggal_masuk, $tanggal_berakhir_kontrak, $user_id, $status, $npwp, $status_ptkp, $ikut_bpjs_kes, $ikut_bpjs_tk);
                        error_log("[$request_id] INSERT bind_param done");

                        if (!$stmt->execute()) {
                            $error = $stmt->error;
                            $stmt->close();
                            error_log("[$request_id] INSERT execute failed: $error");
                            throw new Exception("Gagal menyimpan data karyawan: " . $error);
                        }
                        $stmt->close();
                        error_log("[$request_id] INSERT execute success");

                        $karyawan_id = $conn->insert_id;
                        // Insert initial job history
                        if ($jabatan_id) {
                            $stmt_hist = $conn->prepare("INSERT INTO hr_riwayat_jabatan (karyawan_id, jabatan_id, tanggal_mulai) VALUES (?, ?, ?)");
                            $stmt_hist->bind_param("iis", $karyawan_id, $jabatan_id, $tanggal_masuk);
                            $stmt_hist->execute();
                            $stmt_hist->close();
                        }
                    } catch (Exception $e) {
                        // Cek duplicate key error (error code 1062)
                        if ($e instanceof mysqli_sql_exception && $e->getCode() == 1062) {
                            throw new Exception("NIP sudah digunakan atau akun pengguna sudah terhubung dengan karyawan lain.");
                        }
                        throw $e;
                    }
                }

                $conn->commit();
                if (!empty($_SESSION['username'])) {
                    log_activity($_SESSION['username'], $id ? 'Update Karyawan' : 'Tambah Karyawan', "NIP: {$nip}, Nama: {$nama_lengkap}");
                }
                $successMessage = $id
                    ? 'Data karyawan berhasil diperbarui.'
                    : 'Data karyawan dan akun login berhasil dibuat. Username: ' . $nip . ' | Password default: ' . $nip;
                echo json_encode(['success' => true, 'message' => $successMessage]);
            } catch (Exception $e) {
                $conn->rollback();
                throw $e;
            }

        } elseif ($action === 'delete') {
            $id = !empty($_POST['id']) ? (int)$_POST['id'] : null;
            if (!$id) throw new Exception("ID tidak valid.");

            // Verifikasi bahwa karyawan ada sebelum menghapus
            $stmt_check = $conn->prepare("SELECT id, nip, nama_lengkap FROM hr_karyawan WHERE id = ?");
            $stmt_check->bind_param("i", $id);
            $stmt_check->execute();
            $exists = $stmt_check->get_result()->fetch_assoc();
            $stmt_check->close();

            if (!$exists) {
                throw new Exception("Karyawan tidak ditemukan.");
            }

            $conn->begin_transaction();
            try {
                $stmt = $conn->prepare("DELETE FROM hr_karyawan WHERE id = ?");
                $stmt->bind_param("i", $id);

                if (!$stmt->execute()) {
                    throw new Exception("Gagal menghapus data: " . $stmt->error);
                }

                if ($stmt->affected_rows === 0) {
                    throw new Exception("Tidak ada data yang dihapus.");
                }
                $stmt->close();

                $conn->commit();
                if (!empty($_SESSION['username'])) {
                    log_activity($_SESSION['username'], 'Hapus Karyawan', "NIP: {$exists['nip']}, Nama: {$exists['nama_lengkap']}");
                }
                echo json_encode(['success' => true, 'message' => 'Data karyawan berhasil dihapus.']);
            } catch (Exception $e) {
                $conn->rollback();
                if ($e instanceof mysqli_sql_exception && (int)$e->getCode() === 1451) {
                    throw new Exception("Karyawan tidak dapat dihapus karena masih memiliki data terkait (cuti/lembur/klaim/dokumen). Ubah status menjadi Nonaktif sebagai gantinya.");
                }
                throw $e;
            }
        } elseif ($action === 'save_probation_evaluation') {
            $karyawan_id = !empty($_POST['karyawan_id']) ? (int)$_POST['karyawan_id'] : 0;
            $tanggal_evaluasi = trim((string)($_POST['tanggal_evaluasi'] ?? ''));
            $skor_teknis_raw = $_POST['skor_teknis'] ?? '';
            $skor_budaya_raw = $_POST['skor_budaya'] ?? '';
            $rekomendasi = trim((string)($_POST['rekomendasi'] ?? ''));
            $catatan = trim((string)($_POST['catatan'] ?? ''));
            $penilai_id = $_SESSION['user_id'] ?? null;

            if ($karyawan_id <= 0) {
                throw new Exception("ID karyawan tidak valid.");
            }
            if (!KaryawanReportService::isValidDate($tanggal_evaluasi)) {
                throw new Exception("Tanggal evaluasi tidak valid.");
            }
            if (!is_numeric($skor_teknis_raw) || (int)$skor_teknis_raw < 0 || (int)$skor_teknis_raw > 100 ||
                !is_numeric($skor_budaya_raw) || (int)$skor_budaya_raw < 0 || (int)$skor_budaya_raw > 100) {
                throw new Exception("Skor teknis dan budaya harus bernilai antara 0 sampai 100.");
            }
            $skor_teknis = (int)$skor_teknis_raw;
            $skor_budaya = (int)$skor_budaya_raw;
            if (!in_array($rekomendasi, ['angkat_tetap', 'perpanjang_probation', 'terminasi'], true)) {
                throw new Exception("Rekomendasi evaluasi tidak valid.");
            }
            if ($catatan === '') {
                throw new Exception("Catatan evaluasi wajib diisi.");
            }

            // Verifikasi karyawan ada
            $stmt_check = $conn->prepare("SELECT id FROM hr_karyawan WHERE id = ?");
            $stmt_check->bind_param("i", $karyawan_id);
            $stmt_check->execute();
            $karyawan_exists = $stmt_check->get_result()->fetch_assoc();
            $stmt_check->close();

            if (!$karyawan_exists) {
                throw new Exception("Karyawan tidak ditemukan.");
            }

            $conn->begin_transaction();
            try {
                $stmt = $conn->prepare("INSERT INTO hr_evaluasi_probation (karyawan_id, tanggal_evaluasi, penilai_id, skor_teknis, skor_budaya, rekomendasi, catatan) VALUES (?, ?, ?, ?, ?, ?, ?)");
                $stmt->bind_param("isiisss", $karyawan_id, $tanggal_evaluasi, $penilai_id, $skor_teknis, $skor_budaya, $rekomendasi, $catatan);
                $stmt->execute();
                $stmt->close();

                // Jika rekomendasi adalah angkat tetap atau terminasi, update status karyawan dengan prepared statement
                if ($rekomendasi === 'angkat_tetap') {
                    $stmt_update = $conn->prepare("UPDATE hr_karyawan SET status = 'aktif' WHERE id = ?");
                    $stmt_update->bind_param("i", $karyawan_id);
                    $stmt_update->execute();
                    $stmt_update->close();
                } elseif ($rekomendasi === 'terminasi') {
                    $stmt_update = $conn->prepare("UPDATE hr_karyawan SET status = 'nonaktif' WHERE id = ?");
                    $stmt_update->bind_param("i", $karyawan_id);
                    $stmt_update->execute();
                    $stmt_update->close();

                    // Optional: Nonaktifkan user login juga dengan prepared statement
                    $stmt_user = $conn->prepare("UPDATE users SET is_active = 0 WHERE id = (SELECT user_id FROM hr_karyawan WHERE id = ?)");
                    $stmt_user->bind_param("i", $karyawan_id);
                    $stmt_user->execute();
                    $stmt_user->close();
                }
                // Jika perpanjang_probation, status tetap 'probation', mungkin update tanggal berakhir kontrak jika ada fieldnya

                $conn->commit();
                echo json_encode(['success' => true, 'message' => 'Evaluasi probation berhasil disimpan.']);
            } catch (Exception $e) {
                $conn->rollback();
                throw $e;
            }
        } elseif ($action === 'update_atasan') {
            $karyawan_id = !empty($_POST['karyawan_id']) ? (int)$_POST['karyawan_id'] : 0;
            $atasan_id = !empty($_POST['atasan_id']) ? (int)$_POST['atasan_id'] : null;

            if ($karyawan_id <= 0) {
                throw new Exception("ID karyawan tidak valid.");
            }
            if ($atasan_id !== null && $karyawan_id === $atasan_id) {
                throw new Exception("Karyawan tidak bisa menjadi atasan untuk dirinya sendiri.");
            }

            // Verifikasi karyawan ada
            $stmt_check = $conn->prepare("SELECT id FROM hr_karyawan WHERE id = ?");
            $stmt_check->bind_param("i", $karyawan_id);
            $stmt_check->execute();
            $karyawan_exists = $stmt_check->get_result()->fetch_assoc();
            $stmt_check->close();

            if (!$karyawan_exists) {
                throw new Exception("Karyawan tidak ditemukan.");
            }

            // Jika atasan_id tidak kosong, verifikasi atasan juga ada
            if ($atasan_id !== null) {
                $stmt_check_atasan = $conn->prepare("SELECT id FROM hr_karyawan WHERE id = ?");
                $stmt_check_atasan->bind_param("i", $atasan_id);
                $stmt_check_atasan->execute();
                $atasan_exists = $stmt_check_atasan->get_result()->fetch_assoc();
                $stmt_check_atasan->close();

                if (!$atasan_exists) {
                    throw new Exception("Atasan tidak ditemukan.");
                }
            }

            $conn->begin_transaction();
            try {
                $stmt = $conn->prepare("UPDATE hr_karyawan SET atasan_id = ? WHERE id = ?");
                $stmt->bind_param("ii", $atasan_id, $karyawan_id);

                if (!$stmt->execute()) {
                    throw new Exception("Gagal memperbarui atasan: " . $stmt->error);
                }
                $stmt->close();

                $conn->commit();
                echo json_encode(['success' => true, 'message' => 'Atasan berhasil diperbarui.']);
            } catch (Exception $e) {
                $conn->rollback();
                throw $e;
            }
        } else {
            throw new Exception("Action tidak valid.");
        }
    }
} catch (Exception $e) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    error_log("Karyawan Handler Error: " . $e->getMessage());
}
