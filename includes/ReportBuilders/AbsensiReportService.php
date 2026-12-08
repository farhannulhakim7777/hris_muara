<?php

require_once __DIR__ . '/../SimpleXlsxWriter.php';

/**
 * Service untuk menyusun data dan workbook Excel (.xlsx) laporan absensi:
 * 1. Laporan Log Kehadiran Harian (Detail Clock-In / Clock-Out)
 * 2. Laporan Rekapitulasi Bulanan (Summary per Karyawan + Matriks Harian 1-31)
 */
class AbsensiReportService
{
    private mysqli $conn;

    private const VALID_STATUSES = ['hadir', 'sakit', 'izin', 'alpa'];

    private const MONTH_NAMES_ID = [
        1 => 'Januari', 2 => 'Februari', 3 => 'Maret', 4 => 'April',
        5 => 'Mei', 6 => 'Juni', 7 => 'Juli', 8 => 'Agustus',
        9 => 'September', 10 => 'Oktober', 11 => 'November', 12 => 'Desember',
    ];

    private const DAY_NAMES_ID = [
        1 => 'Senin', 2 => 'Selasa', 3 => 'Rabu', 4 => 'Kamis',
        5 => 'Jumat', 6 => 'Sabtu', 7 => 'Minggu',
    ];

    public function __construct(mysqli $conn)
    {
        $this->conn = $conn;
    }

    /**
     * Mengambil nama bulan dalam Bahasa Indonesia.
     */
    public static function getMonthName(int $bulan): string
    {
        return self::MONTH_NAMES_ID[$bulan] ?? (string)$bulan;
    }

    /**
     * Mengambil info perusahaan dari tabel settings.
     *
     * @return array{company_name: string, company_address: string}
     */
    public function getCompanyInfo(): array
    {
        $settings = [];
        $res = $this->conn->query("SELECT setting_key, setting_value FROM settings WHERE setting_key IN ('pdf_header_line2', 'pdf_header_line3', 'app_name')");
        if ($res) {
            while ($row = $res->fetch_assoc()) {
                $settings[$row['setting_key']] = $row['setting_value'];
            }
        }

        $companyName = trim((string)($settings['pdf_header_line2'] ?? ''));
        if ($companyName === '') {
            $companyName = trim((string)($settings['app_name'] ?? 'HRIS System'));
        }
        $companyAddress = trim((string)($settings['pdf_header_line3'] ?? ''));

        return [
            'company_name' => $companyName,
            'company_address' => $companyAddress,
        ];
    }

    /**
     * Mengubah string waktu HH:MM[:SS] menjadi detik sejak 00:00:00.
     */
    public static function timeToSeconds(?string $time): ?int
    {
        if ($time === null) {
            return null;
        }
        $trimmed = trim($time);
        if ($trimmed === '' || $trimmed === '0000-00-00') {
            return null;
        }
        if (!preg_match('/^(\d{1,2}):(\d{2})(?::(\d{2}))?$/', $trimmed, $m)) {
            return null;
        }
        $h = (int)$m[1];
        $i = (int)$m[2];
        $s = isset($m[3]) ? (int)$m[3] : 0;
        if ($h < 0 || $h > 23 || $i < 0 || $i > 59 || $s < 0 || $s > 59) {
            return null;
        }
        return ($h * 3600) + ($i * 60) + $s;
    }

    /**
     * Menghitung durasi kerja, keterlambatan, dan pulang cepat secara aman
     * (mendukung shift normal maupun lintas tengah malam).
     *
     * @return array{
     *   durasi_detik: ?int,
     *   durasi_jam: ?float,
     *   durasi_label: string,
     *   terlambat_menit: ?int,
     *   pulang_cepat_menit: ?int,
     *   ketepatan_label: string
     * }
     */
    public static function calculateAttendanceMetrics(
        ?string $jamMasuk,
        ?string $jamKeluar,
        ?string $schedMasuk,
        ?string $schedPulang,
        string $status
    ): array {
        $normStatus = strtolower(trim($status));
        $inSec = self::timeToSeconds($jamMasuk);
        $outSec = self::timeToSeconds($jamKeluar);
        $schedInSec = self::timeToSeconds($schedMasuk);
        $schedOutSec = self::timeToSeconds($schedPulang);

        $durasiDetik = null;
        $durasiJam = null;
        $durasiLabel = '-';
        $terlambatMenit = null;
        $pulangCepatMenit = null;
        $ketepatanLabel = '-';

        if ($normStatus === 'hadir') {
            if ($inSec !== null && $outSec !== null) {
                $durasiDetik = ($outSec >= $inSec)
                    ? ($outSec - $inSec)
                    : (($outSec + 86400) - $inSec);
                $durasiJam = round($durasiDetik / 3600, 2);
                $jamPart = intdiv($durasiDetik, 3600);
                $menitPart = intdiv($durasiDetik % 3600, 60);
                $durasiLabel = sprintf('%02dj %02dm', $jamPart, $menitPart);
            }

            if ($schedInSec !== null && $schedOutSec !== null) {
                $isOvernightSchedule = ($schedOutSec < $schedInSec) || ($schedInSec < 3600);

                if ($inSec !== null) {
                    if ($isOvernightSchedule) {
                        $diffInSec = (($inSec - $schedInSec + 129600) % 86400) - 43200;
                    } else {
                        $diffInSec = $inSec - $schedInSec;
                    }
                    $terlambatMenit = ($diffInSec >= 60) ? intdiv($diffInSec, 60) : 0;
                }

                if ($outSec !== null) {
                    if ($schedOutSec < $schedInSec) {
                        // Jadwal lintas tengah malam (mis. 22:00 - 06:00)
                        $normSchedOut = $schedOutSec + 86400;
                        $normOut = ($outSec < $schedInSec && $outSec <= ($schedOutSec + 43200))
                            ? ($outSec + 86400)
                            : $outSec;
                        $earlySec = $normSchedOut - $normOut;
                    } else {
                        // Jadwal normal siang hari; jika aktual pulang lewat tengah malam, tidak dianggap pulang cepat
                        $effectiveOutSec = ($inSec !== null && $outSec < $inSec)
                            ? ($outSec + 86400)
                            : $outSec;
                        $earlySec = $schedOutSec - $effectiveOutSec;
                    }
                    $pulangCepatMenit = ($earlySec >= 60) ? intdiv($earlySec, 60) : 0;
                }

                $parts = [];
                if ($terlambatMenit !== null && $terlambatMenit > 0) {
                    $parts[] = "Terlambat {$terlambatMenit} mnt";
                }
                if ($pulangCepatMenit !== null && $pulangCepatMenit > 0) {
                    $parts[] = "Pulang Cepat {$pulangCepatMenit} mnt";
                }
                if (!empty($parts)) {
                    $ketepatanLabel = implode(' & ', $parts);
                } elseif ($terlambatMenit === 0) {
                    $ketepatanLabel = 'Tepat Waktu';
                }
            }
        }

        return [
            'durasi_detik'       => $durasiDetik,
            'durasi_jam'         => $durasiJam,
            'durasi_label'       => $durasiLabel,
            'terlambat_menit'    => $terlambatMenit,
            'pulang_cepat_menit' => $pulangCepatMenit,
            'ketepatan_label'    => $ketepatanLabel,
        ];
    }

    /**
     * Memvalidasi format tanggal Y-m-d.
     */
    public static function isValidDate(?string $date): bool
    {
        if ($date === null || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            return false;
        }
        $dt = DateTime::createFromFormat('Y-m-d', $date);
        return $dt !== false && $dt->format('Y-m-d') === $date;
    }

    private function getDivisiName(?int $divisiId): string
    {
        if (!$divisiId) {
            return 'Semua Divisi';
        }
        $stmt = $this->conn->prepare('SELECT nama_divisi FROM hr_divisi WHERE id = ?');
        $stmt->bind_param('i', $divisiId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        return $row ? $row['nama_divisi'] : 'Divisi #' . $divisiId;
    }

    private function getKaryawanLabel(?int $karyawanId): ?string
    {
        if (!$karyawanId) {
            return null;
        }
        $stmt = $this->conn->prepare('SELECT nama_lengkap, nip FROM hr_karyawan WHERE id = ?');
        $stmt->bind_param('i', $karyawanId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$row) {
            return 'Karyawan #' . $karyawanId;
        }
        return $row['nama_lengkap'] . ($row['nip'] ? ' (' . $row['nip'] . ')' : '');
    }

    private function formatMetode(?string $jenis): string
    {
        switch (strtolower((string)$jenis)) {
            case 'qrcode':
                return 'QR Code';
            case 'selfie':
                return 'Selfie';
            case 'manual':
            default:
                return 'Manual';
        }
    }

    private function formatGpsInfo(array $row): string
    {
        $parts = [];
        if (isset($row['jarak_masuk']) && $row['jarak_masuk'] !== null && $row['jarak_masuk'] !== '') {
            $parts[] = 'In: ' . round((float)$row['jarak_masuk']) . ' m';
        } elseif (!empty($row['lokasi_masuk'])) {
            $parts[] = 'In: ' . $row['lokasi_masuk'];
        }

        if (isset($row['jarak_keluar']) && $row['jarak_keluar'] !== null && $row['jarak_keluar'] !== '') {
            $parts[] = 'Out: ' . round((float)$row['jarak_keluar']) . ' m';
        } elseif (!empty($row['lokasi_keluar'])) {
            $parts[] = 'Out: ' . $row['lokasi_keluar'];
        }

        return empty($parts) ? '-' : implode(' | ', $parts);
    }

    /**
     * Mengambil data untuk Laporan 1: Log Kehadiran Harian (Detail Clock-In / Clock-Out).
     *
     * @param array<string, mixed> $filters
     * @return array<string, mixed>
     */
    public function getDailyLogReport(array $filters): array
    {
        $bulan = isset($filters['bulan']) ? max(1, min(12, (int)$filters['bulan'])) : (int)date('n');
        $tahun = isset($filters['tahun']) ? max(2000, min(2100, (int)$filters['tahun'])) : (int)date('Y');
        $divisiId = !empty($filters['divisi_id']) ? (int)$filters['divisi_id'] : null;
        $karyawanId = !empty($filters['karyawan_id']) ? (int)$filters['karyawan_id'] : null;
        $search = trim((string)($filters['search'] ?? ''));
        $status = strtolower(trim((string)($filters['status'] ?? '')));
        if ($status !== '' && !in_array($status, self::VALID_STATUSES, true)) {
            $status = '';
        }

        $tanggal = !empty($filters['tanggal']) ? trim((string)$filters['tanggal']) : null;
        $tanggalMulai = !empty($filters['tanggal_mulai']) ? trim((string)$filters['tanggal_mulai']) : null;
        $tanggalSelesai = !empty($filters['tanggal_selesai']) ? trim((string)$filters['tanggal_selesai']) : null;

        $sql = "SELECT a.*,
                       k.nip, k.nama_lengkap, k.status AS status_karyawan,
                       d.nama_divisi, j.nama_jabatan, kt.nama_kantor,
                       jk.nama_jadwal, jk.jam_masuk AS jadwal_masuk, jk.jam_pulang AS jadwal_pulang
                FROM hr_absensi a
                JOIN hr_karyawan k ON a.karyawan_id = k.id
                LEFT JOIN hr_divisi d ON k.divisi_id = d.id
                LEFT JOIN hr_jabatan j ON k.jabatan_id = j.id
                LEFT JOIN hr_kantor kt ON k.kantor_id = kt.id
                LEFT JOIN hr_jadwal_kerja jk ON k.jadwal_kerja_id = jk.id
                WHERE 1=1";

        $params = [];
        $types = '';
        $periodLabel = '';

        if ($tanggal !== null && self::isValidDate($tanggal)) {
            $sql .= ' AND a.tanggal = ?';
            $params[] = $tanggal;
            $types .= 's';
            $periodLabel = 'Tanggal: ' . date('d-m-Y', strtotime($tanggal));
        } elseif ($tanggalMulai !== null && $tanggalSelesai !== null && self::isValidDate($tanggalMulai) && self::isValidDate($tanggalSelesai)) {
            if ($tanggalMulai > $tanggalSelesai) {
                throw new InvalidArgumentException('Tanggal mulai tidak boleh lebih besar dari tanggal selesai.');
            }
            $sql .= ' AND a.tanggal BETWEEN ? AND ?';
            $params[] = $tanggalMulai;
            $params[] = $tanggalSelesai;
            $types .= 'ss';
            $periodLabel = 'Periode: ' . date('d-m-Y', strtotime($tanggalMulai)) . ' s/d ' . date('d-m-Y', strtotime($tanggalSelesai));
        } else {
            $monthStart = sprintf('%04d-%02d-01', $tahun, $bulan);
            $monthEnd = date('Y-m-t', strtotime($monthStart));
            $sql .= ' AND a.tanggal BETWEEN ? AND ?';
            $params[] = $monthStart;
            $params[] = $monthEnd;
            $types .= 'ss';
            $periodLabel = 'Periode: ' . self::getMonthName($bulan) . ' ' . $tahun;
        }

        if ($divisiId) {
            $sql .= ' AND k.divisi_id = ?';
            $params[] = $divisiId;
            $types .= 'i';
        }
        if ($karyawanId) {
            $sql .= ' AND a.karyawan_id = ?';
            $params[] = $karyawanId;
            $types .= 'i';
        }
        if ($status !== '') {
            $sql .= ' AND a.status = ?';
            $params[] = $status;
            $types .= 's';
        }
        if ($search !== '') {
            $like = '%' . $search . '%';
            $sql .= ' AND (k.nama_lengkap LIKE ? OR k.nip LIKE ?)';
            $params[] = $like;
            $params[] = $like;
            $types .= 'ss';
        }

        $sql .= ' ORDER BY a.tanggal ASC, k.nama_lengkap ASC, a.id ASC';

        $stmt = $this->conn->prepare($sql);
        if (!empty($params)) {
            $stmt->bind_param($types, ...$params);
        }
        $stmt->execute();
        $rawRows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();

        $rows = [];
        $summary = [
            'total_log'             => 0,
            'hadir'                 => 0,
            'sakit'                 => 0,
            'izin'                  => 0,
            'alpa'                  => 0,
            'total_terlambat_kali'  => 0,
            'total_terlambat_menit' => 0,
            'total_pulang_cepat_kali' => 0,
            'total_jam_kerja'       => 0.0,
        ];

        foreach ($rawRows as $r) {
            $normStatus = strtolower((string)$r['status']);
            $metrics = self::calculateAttendanceMetrics(
                $r['jam_masuk'] ?? null,
                $r['jam_keluar'] ?? null,
                $r['jadwal_masuk'] ?? null,
                $r['jadwal_pulang'] ?? null,
                $normStatus
            );

            $summary['total_log']++;
            if (isset($summary[$normStatus])) {
                $summary[$normStatus]++;
            }
            if ($metrics['terlambat_menit'] !== null && $metrics['terlambat_menit'] > 0) {
                $summary['total_terlambat_kali']++;
                $summary['total_terlambat_menit'] += $metrics['terlambat_menit'];
            }
            if ($metrics['pulang_cepat_menit'] !== null && $metrics['pulang_cepat_menit'] > 0) {
                $summary['total_pulang_cepat_kali']++;
            }
            if ($metrics['durasi_jam'] !== null) {
                $summary['total_jam_kerja'] += $metrics['durasi_jam'];
            }

            $dayNum = (int)date('N', strtotime($r['tanggal']));
            $jadwalLabel = '-';
            if (!empty($r['nama_jadwal'])) {
                $inShort = !empty($r['jadwal_masuk']) ? substr($r['jadwal_masuk'], 0, 5) : '--:--';
                $outShort = !empty($r['jadwal_pulang']) ? substr($r['jadwal_pulang'], 0, 5) : '--:--';
                $jadwalLabel = $r['nama_jadwal'] . " ({$inShort}-{$outShort})";
            }

            $rows[] = [
                'tanggal'            => $r['tanggal'],
                'tanggal_formatted'  => date('d-m-Y', strtotime($r['tanggal'])),
                'hari'               => self::DAY_NAMES_ID[$dayNum] ?? '-',
                'nip'                => $r['nip'] ?: '-',
                'nama_lengkap'       => $r['nama_lengkap'],
                'divisi'             => $r['nama_divisi'] ?: '-',
                'jabatan'            => $r['nama_jabatan'] ?: '-',
                'kantor'             => $r['nama_kantor'] ?: '-',
                'golongan'           => $r['golongan'] ?: '-',
                'jadwal_kerja'       => $jadwalLabel,
                'jam_masuk'          => !empty($r['jam_masuk']) ? $r['jam_masuk'] : '-',
                'jam_keluar'         => !empty($r['jam_keluar']) ? $r['jam_keluar'] : '-',
                'durasi_label'       => $metrics['durasi_label'],
                'durasi_jam'         => $metrics['durasi_jam'],
                'status'             => $normStatus,
                'status_label'       => ucfirst($normStatus),
                'ketepatan_label'    => $metrics['ketepatan_label'],
                'terlambat_menit'    => $metrics['terlambat_menit'],
                'pulang_cepat_menit' => $metrics['pulang_cepat_menit'],
                'metode'             => $this->formatMetode($r['jenis_absensi'] ?? 'manual'),
                'gps_info'           => $this->formatGpsInfo($r),
                'keterangan'         => trim((string)($r['keterangan'] ?? '')) !== '' ? trim((string)$r['keterangan']) : '-',
            ];
        }

        $summary['total_jam_kerja'] = round($summary['total_jam_kerja'], 2);

        return [
            'company'        => $this->getCompanyInfo(),
            'period_label'   => $periodLabel,
            'divisi_label'   => $this->getDivisiName($divisiId),
            'status_label'   => $status !== '' ? ucfirst($status) : 'Semua Status',
            'search_label'   => $search !== '' ? $search : null,
            'karyawan_label' => $this->getKaryawanLabel($karyawanId),
            'rows'           => $rows,
            'summary'        => $summary,
        ];
    }

    /**
     * Mengambil data untuk Laporan 2: Rekapitulasi Bulanan & Matriks Harian 1-31.
     *
     * @param array<string, mixed> $filters
     * @return array<string, mixed>
     */
    public function getMonthlyRecapReport(array $filters): array
    {
        $bulan = isset($filters['bulan']) ? max(1, min(12, (int)$filters['bulan'])) : (int)date('n');
        $tahun = isset($filters['tahun']) ? max(2000, min(2100, (int)$filters['tahun'])) : (int)date('Y');
        $divisiId = !empty($filters['divisi_id']) ? (int)$filters['divisi_id'] : null;
        $karyawanId = !empty($filters['karyawan_id']) ? (int)$filters['karyawan_id'] : null;
        $search = trim((string)($filters['search'] ?? ''));

        $today = !empty($filters['today_override']) && self::isValidDate($filters['today_override'])
            ? $filters['today_override']
            : date('Y-m-d');

        $monthStart = sprintf('%04d-%02d-01', $tahun, $bulan);
        $daysInMonth = (int)date('t', strtotime($monthStart));
        $monthEnd = sprintf('%04d-%02d-%02d', $tahun, $bulan, $daysInMonth);

        // 1. Ambil daftar hari libur nasional di bulan ini
        $holidays = [];
        $stmtHol = $this->conn->prepare('SELECT tanggal, keterangan, is_cuti_bersama FROM hr_libur_nasional WHERE tanggal BETWEEN ? AND ? ORDER BY tanggal ASC');
        $stmtHol->bind_param('ss', $monthStart, $monthEnd);
        $stmtHol->execute();
        $resHol = $stmtHol->get_result();
        while ($h = $resHol->fetch_assoc()) {
            $holidays[$h['tanggal']] = $h['keterangan'] . (!empty($h['is_cuti_bersama']) ? ' (Cuti Bersama)' : '');
        }
        $stmtHol->close();

        // 2. Ambil daftar karyawan yang tercakup pada periode ini:
        //    aktif, probation, kontrak (+ nonaktif jika punya catatan absensi pada bulan ini),
        //    dengan tanggal_masuk <= akhir bulan.
        $sqlEmp = "SELECT k.id, k.nip, k.nama_lengkap, k.status AS status_karyawan, k.tanggal_masuk,
                          d.nama_divisi, j.nama_jabatan, kt.nama_kantor,
                          jk.nama_jadwal, jk.jam_masuk AS jadwal_masuk, jk.jam_pulang AS jadwal_pulang,
                          ob.tanggal_efektif AS offboard_tanggal, ob.status AS offboard_status
                   FROM hr_karyawan k
                   LEFT JOIN hr_divisi d ON k.divisi_id = d.id
                   LEFT JOIN hr_jabatan j ON k.jabatan_id = j.id
                   LEFT JOIN hr_kantor kt ON k.kantor_id = kt.id
                   LEFT JOIN hr_jadwal_kerja jk ON k.jadwal_kerja_id = jk.id
                   LEFT JOIN hr_offboarding ob ON k.id = ob.karyawan_id
                   WHERE (
                       k.status IN ('aktif', 'probation', 'kontrak')
                       OR EXISTS (
                           SELECT 1 FROM hr_absensi a2
                           WHERE a2.karyawan_id = k.id AND a2.tanggal BETWEEN ? AND ?
                       )
                   )
                   AND (k.tanggal_masuk IS NULL OR k.tanggal_masuk <= ?)";

        $paramsEmp = [$monthStart, $monthEnd, $monthEnd];
        $typesEmp = 'sss';

        if ($divisiId) {
            $sqlEmp .= ' AND k.divisi_id = ?';
            $paramsEmp[] = $divisiId;
            $typesEmp .= 'i';
        }
        if ($karyawanId) {
            $sqlEmp .= ' AND k.id = ?';
            $paramsEmp[] = $karyawanId;
            $typesEmp .= 'i';
        }
        if ($search !== '') {
            $like = '%' . $search . '%';
            $sqlEmp .= ' AND (k.nama_lengkap LIKE ? OR k.nip LIKE ?)';
            $paramsEmp[] = $like;
            $paramsEmp[] = $like;
            $typesEmp .= 'ss';
        }

        $sqlEmp .= ' ORDER BY k.nama_lengkap ASC';

        $stmtEmp = $this->conn->prepare($sqlEmp);
        $stmtEmp->bind_param($typesEmp, ...$paramsEmp);
        $stmtEmp->execute();
        $employees = $stmtEmp->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmtEmp->close();

        // 3. Ambil semua data absensi bulan ini dan indeks per (karyawan_id, tanggal)
        $absensiMap = [];
        $sqlAbs = 'SELECT a.id, a.karyawan_id, a.tanggal, a.jam_masuk, a.jam_keluar, a.status
                   FROM hr_absensi a
                   WHERE a.tanggal BETWEEN ? AND ?
                   ORDER BY a.tanggal ASC, a.id ASC';
        $stmtAbs = $this->conn->prepare($sqlAbs);
        $stmtAbs->bind_param('ss', $monthStart, $monthEnd);
        $stmtAbs->execute();
        $resAbs = $stmtAbs->get_result();

        $statusPriority = ['hadir' => 4, 'sakit' => 3, 'izin' => 2, 'alpa' => 1];
        while ($a = $resAbs->fetch_assoc()) {
            $kId = (int)$a['karyawan_id'];
            $tgl = $a['tanggal'];
            $newStatus = strtolower((string)$a['status']);
            if (!isset($absensiMap[$kId][$tgl])) {
                $absensiMap[$kId][$tgl] = $a;
            } else {
                // Konsolidasi jika ada duplikat historis pada tanggal sama
                $oldStatus = strtolower((string)$absensiMap[$kId][$tgl]['status']);
                $newPrio = $statusPriority[$newStatus] ?? 0;
                $oldPrio = $statusPriority[$oldStatus] ?? 0;
                if ($newPrio > $oldPrio || ($newPrio === $oldPrio && !empty($a['jam_masuk']) && empty($absensiMap[$kId][$tgl]['jam_masuk']))) {
                    $absensiMap[$kId][$tgl] = $a;
                }
            }
        }
        $stmtAbs->close();

        // 4. Ambil total jam lembur yang sudah approved per karyawan di bulan ini
        $overtimeMap = [];
        $sqlLembur = "SELECT karyawan_id,
                             SUM(
                                 CASE
                                     WHEN jam_selesai >= jam_mulai THEN TIME_TO_SEC(TIMEDIFF(jam_selesai, jam_mulai))
                                     ELSE TIME_TO_SEC(jam_selesai) + 86400 - TIME_TO_SEC(jam_mulai)
                                 END
                             ) / 3600 AS total_jam
                      FROM hr_lembur
                      WHERE status = 'approved' AND tanggal BETWEEN ? AND ?
                      GROUP BY karyawan_id";
        $stmtLembur = $this->conn->prepare($sqlLembur);
        $stmtLembur->bind_param('ss', $monthStart, $monthEnd);
        $stmtLembur->execute();
        $resLembur = $stmtLembur->get_result();
        while ($l = $resLembur->fetch_assoc()) {
            $overtimeMap[(int)$l['karyawan_id']] = round((float)$l['total_jam'], 2);
        }
        $stmtLembur->close();

        // 5. Hitung rekap & matriks harian untuk setiap karyawan
        $recapRows = [];
        $totals = [
            'hari_kerja_wajib'  => 0,
            'hadir'             => 0,
            'sakit'             => 0,
            'izin'              => 0,
            'alpa'              => 0,
            'alpa_tercatat'     => 0,
            'alpa_otomatis'     => 0,
            'terlambat_kali'    => 0,
            'terlambat_menit'   => 0,
            'pulang_cepat_kali' => 0,
            'total_jam_kerja'   => 0.0,
            'total_lembur_jam'  => 0.0,
        ];

        foreach ($employees as $emp) {
            $kId = (int)$emp['id'];
            $joinDate = (!empty($emp['tanggal_masuk']) && self::isValidDate($emp['tanggal_masuk']))
                ? $emp['tanggal_masuk']
                : null;
            $offboardDate = (!empty($emp['offboard_tanggal']) && $emp['offboard_status'] === 'selesai' && self::isValidDate($emp['offboard_tanggal']))
                ? $emp['offboard_tanggal']
                : null;
            $isNonaktif = strtolower((string)$emp['status_karyawan']) === 'nonaktif';

            $hariKerjaWajib = 0;
            $hadir = 0;
            $sakit = 0;
            $izin = 0;
            $alpaTercatat = 0;
            $alpaOtomatis = 0;
            $terlambatKali = 0;
            $terlambatMenit = 0;
            $pulangCepatKali = 0;
            $totalJamKerja = 0.0;
            $dailyMatrix = [];

            for ($day = 1; $day <= $daysInMonth; $day++) {
                $dateStr = sprintf('%04d-%02d-%02d', $tahun, $bulan, $day);
                $dayOfWeek = (int)date('N', strtotime($dateStr));
                $isWeekend = ($dayOfWeek >= 6);
                $isHoliday = isset($holidays[$dateStr]);

                $afterJoin = ($joinDate === null || $dateStr >= $joinDate);
                $beforeOffboard = ($offboardDate === null || $dateStr <= $offboardDate);
                $isEmployedOnDate = $afterJoin && $beforeOffboard;

                $record = $absensiMap[$kId][$dateStr] ?? null;

                if ($record !== null) {
                    $st = strtolower((string)$record['status']);
                    if (!$isWeekend && !$isHoliday) {
                        $hariKerjaWajib++;
                    }
                    switch ($st) {
                        case 'hadir':
                            $hadir++;
                            $dailyMatrix[$day] = 'H';
                            $metrics = self::calculateAttendanceMetrics(
                                $record['jam_masuk'] ?? null,
                                $record['jam_keluar'] ?? null,
                                $emp['jadwal_masuk'] ?? null,
                                $emp['jadwal_pulang'] ?? null,
                                'hadir'
                            );
                            if ($metrics['durasi_jam'] !== null) {
                                $totalJamKerja += $metrics['durasi_jam'];
                            }
                            if ($metrics['terlambat_menit'] !== null && $metrics['terlambat_menit'] > 0) {
                                $terlambatKali++;
                                $terlambatMenit += $metrics['terlambat_menit'];
                            }
                            if ($metrics['pulang_cepat_menit'] !== null && $metrics['pulang_cepat_menit'] > 0) {
                                $pulangCepatKali++;
                            }
                            break;
                        case 'sakit':
                            $sakit++;
                            $dailyMatrix[$day] = 'S';
                            break;
                        case 'izin':
                            $izin++;
                            $dailyMatrix[$day] = 'I';
                            break;
                        case 'alpa':
                        default:
                            $alpaTercatat++;
                            $dailyMatrix[$day] = 'A';
                            break;
                    }
                } else {
                    if (!$isEmployedOnDate) {
                        $dailyMatrix[$day] = '-';
                    } elseif ($isHoliday || $isWeekend) {
                        $dailyMatrix[$day] = 'L';
                    } elseif ($isNonaktif && $offboardDate === null) {
                        // Karyawan nonaktif tanpa tanggal offboarding pasti tidak otomatis divonis Alpa
                        $dailyMatrix[$day] = '-';
                    } elseif ($dateStr < $today) {
                        // Hari kerja wajib yang sudah terlewat tanpa catatan absensi -> otomatis Alpa
                        $hariKerjaWajib++;
                        $alpaOtomatis++;
                        $dailyMatrix[$day] = 'A*';
                    } else {
                        // Hari ini (belum absen) atau masa depan
                        $dailyMatrix[$day] = '-';
                    }
                }
            }

            $alpaTotal = $alpaTercatat + $alpaOtomatis;
            $lemburJam = $overtimeMap[$kId] ?? 0.0;
            $totalJamKerja = round($totalJamKerja, 2);
            $persentaseRasio = $hariKerjaWajib > 0 ? round($hadir / $hariKerjaWajib, 4) : 0.0;

            $jadwalLabel = '-';
            if (!empty($emp['nama_jadwal'])) {
                $inShort = !empty($emp['jadwal_masuk']) ? substr($emp['jadwal_masuk'], 0, 5) : '--:--';
                $outShort = !empty($emp['jadwal_pulang']) ? substr($emp['jadwal_pulang'], 0, 5) : '--:--';
                $jadwalLabel = $emp['nama_jadwal'] . " ({$inShort}-{$outShort})";
            }

            $recapRows[] = [
                'karyawan_id'       => $kId,
                'nip'               => $emp['nip'] ?: '-',
                'nama_lengkap'      => $emp['nama_lengkap'],
                'status_karyawan'   => ucfirst((string)$emp['status_karyawan']),
                'divisi'            => $emp['nama_divisi'] ?: '-',
                'jabatan'           => $emp['nama_jabatan'] ?: '-',
                'kantor'            => $emp['nama_kantor'] ?: '-',
                'jadwal_kerja'      => $jadwalLabel,
                'hari_kerja_wajib'  => $hariKerjaWajib,
                'hadir'             => $hadir,
                'sakit'             => $sakit,
                'izin'              => $izin,
                'alpa'              => $alpaTotal,
                'alpa_tercatat'     => $alpaTercatat,
                'alpa_otomatis'     => $alpaOtomatis,
                'terlambat_kali'    => $terlambatKali,
                'terlambat_menit'   => $terlambatMenit,
                'pulang_cepat_kali' => $pulangCepatKali,
                'total_jam_kerja'   => $totalJamKerja,
                'total_lembur_jam'  => $lemburJam,
                'persentase_rasio'  => $persentaseRasio,
                'daily_matrix'      => $dailyMatrix,
            ];

            $totals['hari_kerja_wajib'] += $hariKerjaWajib;
            $totals['hadir'] += $hadir;
            $totals['sakit'] += $sakit;
            $totals['izin'] += $izin;
            $totals['alpa'] += $alpaTotal;
            $totals['alpa_tercatat'] += $alpaTercatat;
            $totals['alpa_otomatis'] += $alpaOtomatis;
            $totals['terlambat_kali'] += $terlambatKali;
            $totals['terlambat_menit'] += $terlambatMenit;
            $totals['pulang_cepat_kali'] += $pulangCepatKali;
            $totals['total_jam_kerja'] += $totalJamKerja;
            $totals['total_lembur_jam'] += $lemburJam;
        }

        $totals['total_jam_kerja'] = round($totals['total_jam_kerja'], 2);
        $totals['total_lembur_jam'] = round($totals['total_lembur_jam'], 2);
        $totals['persentase_rasio'] = $totals['hari_kerja_wajib'] > 0
            ? round($totals['hadir'] / $totals['hari_kerja_wajib'], 4)
            : 0.0;

        // Hitung hari kerja standar di bulan ini (sampai kemarin jika bulan berjalan)
        $standardWorkdays = 0;
        for ($d = 1; $d <= $daysInMonth; $d++) {
            $ds = sprintf('%04d-%02d-%02d', $tahun, $bulan, $d);
            if ($ds >= $today) {
                break;
            }
            $n = (int)date('N', strtotime($ds));
            if ($n < 6 && !isset($holidays[$ds])) {
                $standardWorkdays++;
            }
        }

        return [
            'company'           => $this->getCompanyInfo(),
            'bulan'             => $bulan,
            'tahun'             => $tahun,
            'days_in_month'     => $daysInMonth,
            'period_label'      => self::getMonthName($bulan) . ' ' . $tahun,
            'divisi_label'      => $this->getDivisiName($divisiId),
            'search_label'      => $search !== '' ? $search : null,
            'karyawan_label'    => $this->getKaryawanLabel($karyawanId),
            'holidays'          => $holidays,
            'standard_workdays' => $standardWorkdays,
            'rows'              => $recapRows,
            'totals'            => $totals,
        ];
    }

    /**
     * Membangun file Excel (.xlsx) untuk Laporan Log Kehadiran Harian.
     */
    public function buildDailyLogXlsx(array $report): SimpleXlsxWriter
    {
        $writer = new SimpleXlsxWriter();
        $headers = [
            'No',
            'Tanggal',
            'Hari',
            'NIP',
            'Nama Karyawan',
            'Divisi',
            'Jabatan',
            'Kantor',
            'Golongan',
            'Jadwal Kerja',
            'Jam Masuk',
            'Jam Keluar',
            'Durasi Kerja',
            'Total Jam',
            'Status',
            'Ketepatan Waktu',
            'Terlambat (Mnt)',
            'Pulang Cepat (Mnt)',
            'Metode',
            'Lokasi / Jarak GPS',
            'Keterangan',
        ];
        $colCount = count($headers);
        $lastCol = SimpleXlsxWriter::colIndexToLetter($colCount - 1);

        $filterParts = [
            $report['period_label'],
            'Divisi: ' . $report['divisi_label'],
            'Status: ' . $report['status_label'],
        ];
        if (!empty($report['karyawan_label'])) {
            $filterParts[] = 'Karyawan: ' . $report['karyawan_label'];
        }
        if (!empty($report['search_label'])) {
            $filterParts[] = 'Pencarian: "' . $report['search_label'] . '"';
        }
        $filterParts[] = 'Dicetak: ' . date('d-m-Y H:i');

        $rows = [
            [SimpleXlsxWriter::stringCell($report['company']['company_name'], SimpleXlsxWriter::STYLE_TITLE)],
            [SimpleXlsxWriter::stringCell('LAPORAN LOG KEHADIRAN HARIAN (DETAIL CLOCK-IN / CLOCK-OUT)', SimpleXlsxWriter::STYLE_TITLE)],
            [SimpleXlsxWriter::stringCell(implode('  |  ', $filterParts), SimpleXlsxWriter::STYLE_SUBTITLE)],
            [], // Spacer baris 4
            array_map(fn($h) => SimpleXlsxWriter::stringCell($h, SimpleXlsxWriter::STYLE_HEADER), $headers),
        ];

        $merges = [
            "A1:{$lastCol}1",
            "A2:{$lastCol}2",
            "A3:{$lastCol}3",
        ];

        $rowHeights = [
            1 => 24,
            2 => 24,
            3 => 18,
            5 => 28,
        ];

        if (empty($report['rows'])) {
            $rows[] = [SimpleXlsxWriter::stringCell('Tidak ada data log kehadiran untuk filter yang dipilih.', SimpleXlsxWriter::STYLE_TEXT_CENTER)];
            $emptyRowNum = count($rows);
            $merges[] = "A{$emptyRowNum}:{$lastCol}{$emptyRowNum}";
        } else {
            foreach ($report['rows'] as $idx => $item) {
                $statusStyle = SimpleXlsxWriter::STYLE_TEXT_CENTER;
                switch ($item['status']) {
                    case 'hadir':
                        $statusStyle = SimpleXlsxWriter::STYLE_BADGE_GREEN;
                        break;
                    case 'sakit':
                        $statusStyle = SimpleXlsxWriter::STYLE_BADGE_BLUE;
                        break;
                    case 'izin':
                        $statusStyle = SimpleXlsxWriter::STYLE_BADGE_AMBER;
                        break;
                    case 'alpa':
                        $statusStyle = SimpleXlsxWriter::STYLE_BADGE_RED;
                        break;
                }

                $ketepatanStyle = SimpleXlsxWriter::STYLE_TEXT_CENTER;
                if ($item['ketepatan_label'] === 'Tepat Waktu') {
                    $ketepatanStyle = SimpleXlsxWriter::STYLE_BADGE_GREEN;
                } elseif ($item['ketepatan_label'] !== '-') {
                    $ketepatanStyle = SimpleXlsxWriter::STYLE_BADGE_AMBER;
                }

                $rows[] = [
                    SimpleXlsxWriter::numberCell($idx + 1, SimpleXlsxWriter::STYLE_TEXT_CENTER),
                    SimpleXlsxWriter::stringCell($item['tanggal_formatted'], SimpleXlsxWriter::STYLE_TEXT_CENTER),
                    SimpleXlsxWriter::stringCell($item['hari'], SimpleXlsxWriter::STYLE_TEXT_CENTER),
                    SimpleXlsxWriter::stringCell($item['nip'], SimpleXlsxWriter::STYLE_TEXT_CENTER),
                    SimpleXlsxWriter::stringCell($item['nama_lengkap'], SimpleXlsxWriter::STYLE_TEXT_LEFT),
                    SimpleXlsxWriter::stringCell($item['divisi'], SimpleXlsxWriter::STYLE_TEXT_LEFT),
                    SimpleXlsxWriter::stringCell($item['jabatan'], SimpleXlsxWriter::STYLE_TEXT_LEFT),
                    SimpleXlsxWriter::stringCell($item['kantor'], SimpleXlsxWriter::STYLE_TEXT_LEFT),
                    SimpleXlsxWriter::stringCell($item['golongan'], SimpleXlsxWriter::STYLE_TEXT_CENTER),
                    SimpleXlsxWriter::stringCell($item['jadwal_kerja'], SimpleXlsxWriter::STYLE_TEXT_LEFT),
                    SimpleXlsxWriter::stringCell($item['jam_masuk'], SimpleXlsxWriter::STYLE_TEXT_CENTER),
                    SimpleXlsxWriter::stringCell($item['jam_keluar'], SimpleXlsxWriter::STYLE_TEXT_CENTER),
                    SimpleXlsxWriter::stringCell($item['durasi_label'], SimpleXlsxWriter::STYLE_TEXT_CENTER),
                    $item['durasi_jam'] !== null
                        ? SimpleXlsxWriter::numberCell($item['durasi_jam'], SimpleXlsxWriter::STYLE_DEC_RIGHT)
                        : SimpleXlsxWriter::stringCell('-', SimpleXlsxWriter::STYLE_TEXT_CENTER),
                    SimpleXlsxWriter::stringCell($item['status_label'], $statusStyle),
                    SimpleXlsxWriter::stringCell($item['ketepatan_label'], $ketepatanStyle),
                    $item['terlambat_menit'] !== null
                        ? SimpleXlsxWriter::numberCell($item['terlambat_menit'], SimpleXlsxWriter::STYLE_INT_RIGHT)
                        : SimpleXlsxWriter::stringCell('-', SimpleXlsxWriter::STYLE_TEXT_CENTER),
                    $item['pulang_cepat_menit'] !== null
                        ? SimpleXlsxWriter::numberCell($item['pulang_cepat_menit'], SimpleXlsxWriter::STYLE_INT_RIGHT)
                        : SimpleXlsxWriter::stringCell('-', SimpleXlsxWriter::STYLE_TEXT_CENTER),
                    SimpleXlsxWriter::stringCell($item['metode'], SimpleXlsxWriter::STYLE_TEXT_CENTER),
                    SimpleXlsxWriter::stringCell($item['gps_info'], SimpleXlsxWriter::STYLE_TEXT_LEFT),
                    SimpleXlsxWriter::stringCell($item['keterangan'], SimpleXlsxWriter::STYLE_TEXT_WRAP),
                ];
            }

            // Baris Ringkasan Total
            $s = $report['summary'];
            $summaryText = "TOTAL ({$s['total_log']} log  |  Hadir: {$s['hadir']}, Sakit: {$s['sakit']}, Izin: {$s['izin']}, Alpa: {$s['alpa']})";
            $totalRow = array_fill(0, $colCount, SimpleXlsxWriter::stringCell('', SimpleXlsxWriter::STYLE_TOTAL_LABEL));
            $totalRow[0] = SimpleXlsxWriter::stringCell($summaryText, SimpleXlsxWriter::STYLE_TOTAL_LABEL);
            $totalRow[13] = SimpleXlsxWriter::numberCell($s['total_jam_kerja'], SimpleXlsxWriter::STYLE_TOTAL_DEC);
            $totalRow[16] = SimpleXlsxWriter::numberCell($s['total_terlambat_menit'], SimpleXlsxWriter::STYLE_TOTAL_INT);
            $rows[] = $totalRow;
            $totalRowNum = count($rows);
            $merges[] = "A{$totalRowNum}:M{$totalRowNum}";
        }

        $colWidths = [
            0 => 6,   // No
            1 => 13,  // Tanggal
            2 => 10,  // Hari
            3 => 13,  // NIP
            4 => 24,  // Nama
            5 => 18,  // Divisi
            6 => 18,  // Jabatan
            7 => 18,  // Kantor
            8 => 14,  // Golongan
            9 => 22,  // Jadwal Kerja
            10 => 12, // Jam Masuk
            11 => 12, // Jam Keluar
            12 => 13, // Durasi Label
            13 => 12, // Total Jam
            14 => 11, // Status
            15 => 22, // Ketepatan Waktu
            16 => 14, // Terlambat (Mnt)
            17 => 16, // Pulang Cepat (Mnt)
            18 => 11, // Metode
            19 => 22, // GPS
            20 => 30, // Keterangan
        ];

        $lastDataRow = !empty($report['rows']) ? (5 + count($report['rows'])) : 5;

        $writer->addSheet('Log Kehadiran Harian', [
            'rows'       => $rows,
            'merges'     => $merges,
            'colWidths'  => $colWidths,
            'rowHeights' => $rowHeights,
            'freezePane' => 'A6',
            'autoFilter' => "A5:{$lastCol}{$lastDataRow}",
            'landscape'  => true,
            'fitToWidth' => true,
        ]);

        return $writer;
    }

    /**
     * Membangun file Excel (.xlsx) untuk Laporan Rekapitulasi Bulanan (2 Sheet: Summary & Matriks 1-31).
     */
    public function buildMonthlyRecapXlsx(array $report): SimpleXlsxWriter
    {
        $writer = new SimpleXlsxWriter();

        // =====================================================================
        // SHEET 1: REKAPITULASI BULANAN
        // =====================================================================
        $headers1 = [
            'No',
            'NIP',
            'Nama Karyawan',
            'Status Karyawan',
            'Divisi',
            'Jabatan',
            'Kantor',
            'Jadwal Kerja',
            'Hari Kerja',
            'Hadir',
            'Sakit',
            'Izin / Cuti',
            'Alpa',
            'Terlambat (Kali)',
            'Terlambat (Mnt)',
            'Pulang Cepat (Kali)',
            'Total Jam Kerja',
            'Lembur (Jam)',
            'Kehadiran (%)',
        ];
        $colCount1 = count($headers1);
        $lastCol1 = SimpleXlsxWriter::colIndexToLetter($colCount1 - 1);

        $metaParts1 = [
            'Periode: ' . $report['period_label'],
            'Divisi: ' . $report['divisi_label'],
            'Hari Kerja Berjalan: ' . $report['standard_workdays'] . ' hari',
        ];
        if (!empty($report['karyawan_label'])) {
            $metaParts1[] = 'Karyawan: ' . $report['karyawan_label'];
        }
        if (!empty($report['search_label'])) {
            $metaParts1[] = 'Pencarian: "' . $report['search_label'] . '"';
        }
        $metaParts1[] = 'Dicetak: ' . date('d-m-Y H:i');

        $rows1 = [
            [SimpleXlsxWriter::stringCell($report['company']['company_name'], SimpleXlsxWriter::STYLE_TITLE)],
            [SimpleXlsxWriter::stringCell('LAPORAN REKAPITULASI KEHADIRAN BULANAN', SimpleXlsxWriter::STYLE_TITLE)],
            [SimpleXlsxWriter::stringCell(implode('  |  ', $metaParts1), SimpleXlsxWriter::STYLE_SUBTITLE)],
            [],
            array_map(fn($h) => SimpleXlsxWriter::stringCell($h, SimpleXlsxWriter::STYLE_HEADER), $headers1),
        ];

        $merges1 = [
            "A1:{$lastCol1}1",
            "A2:{$lastCol1}2",
            "A3:{$lastCol1}3",
        ];
        $rowHeights1 = [1 => 24, 2 => 24, 3 => 18, 5 => 28];

        if (empty($report['rows'])) {
            $rows1[] = [SimpleXlsxWriter::stringCell('Tidak ada data karyawan untuk filter yang dipilih.', SimpleXlsxWriter::STYLE_TEXT_CENTER)];
            $emptyNum = count($rows1);
            $merges1[] = "A{$emptyNum}:{$lastCol1}{$emptyNum}";
        } else {
            foreach ($report['rows'] as $idx => $emp) {
                $statusEmpStyle = SimpleXlsxWriter::STYLE_BADGE_GRAY;
                switch (strtolower($emp['status_karyawan'])) {
                    case 'aktif':
                        $statusEmpStyle = SimpleXlsxWriter::STYLE_BADGE_GREEN;
                        break;
                    case 'probation':
                        $statusEmpStyle = SimpleXlsxWriter::STYLE_BADGE_AMBER;
                        break;
                    case 'kontrak':
                        $statusEmpStyle = SimpleXlsxWriter::STYLE_BADGE_BLUE;
                        break;
                }

                $alpaStyle = $emp['alpa'] > 0
                    ? SimpleXlsxWriter::STYLE_BADGE_RED
                    : SimpleXlsxWriter::STYLE_INT_RIGHT;

                $rows1[] = [
                    SimpleXlsxWriter::numberCell($idx + 1, SimpleXlsxWriter::STYLE_TEXT_CENTER),
                    SimpleXlsxWriter::stringCell($emp['nip'], SimpleXlsxWriter::STYLE_TEXT_CENTER),
                    SimpleXlsxWriter::stringCell($emp['nama_lengkap'], SimpleXlsxWriter::STYLE_TEXT_LEFT),
                    SimpleXlsxWriter::stringCell($emp['status_karyawan'], $statusEmpStyle),
                    SimpleXlsxWriter::stringCell($emp['divisi'], SimpleXlsxWriter::STYLE_TEXT_LEFT),
                    SimpleXlsxWriter::stringCell($emp['jabatan'], SimpleXlsxWriter::STYLE_TEXT_LEFT),
                    SimpleXlsxWriter::stringCell($emp['kantor'], SimpleXlsxWriter::STYLE_TEXT_LEFT),
                    SimpleXlsxWriter::stringCell($emp['jadwal_kerja'], SimpleXlsxWriter::STYLE_TEXT_LEFT),
                    SimpleXlsxWriter::numberCell($emp['hari_kerja_wajib'], SimpleXlsxWriter::STYLE_INT_RIGHT),
                    SimpleXlsxWriter::numberCell($emp['hadir'], SimpleXlsxWriter::STYLE_INT_RIGHT),
                    SimpleXlsxWriter::numberCell($emp['sakit'], SimpleXlsxWriter::STYLE_INT_RIGHT),
                    SimpleXlsxWriter::numberCell($emp['izin'], SimpleXlsxWriter::STYLE_INT_RIGHT),
                    SimpleXlsxWriter::numberCell($emp['alpa'], $alpaStyle),
                    SimpleXlsxWriter::numberCell($emp['terlambat_kali'], SimpleXlsxWriter::STYLE_INT_RIGHT),
                    SimpleXlsxWriter::numberCell($emp['terlambat_menit'], SimpleXlsxWriter::STYLE_INT_RIGHT),
                    SimpleXlsxWriter::numberCell($emp['pulang_cepat_kali'], SimpleXlsxWriter::STYLE_INT_RIGHT),
                    SimpleXlsxWriter::numberCell($emp['total_jam_kerja'], SimpleXlsxWriter::STYLE_DEC_RIGHT),
                    SimpleXlsxWriter::numberCell($emp['total_lembur_jam'], SimpleXlsxWriter::STYLE_DEC_RIGHT),
                    SimpleXlsxWriter::numberCell($emp['persentase_rasio'], SimpleXlsxWriter::STYLE_PCT_RIGHT),
                ];
            }

            $t = $report['totals'];
            $empCount = count($report['rows']);
            $rows1[] = [
                SimpleXlsxWriter::stringCell("TOTAL ({$empCount} Karyawan)", SimpleXlsxWriter::STYLE_TOTAL_LABEL),
                SimpleXlsxWriter::stringCell('', SimpleXlsxWriter::STYLE_TOTAL_LABEL),
                SimpleXlsxWriter::stringCell('', SimpleXlsxWriter::STYLE_TOTAL_LABEL),
                SimpleXlsxWriter::stringCell('', SimpleXlsxWriter::STYLE_TOTAL_LABEL),
                SimpleXlsxWriter::stringCell('', SimpleXlsxWriter::STYLE_TOTAL_LABEL),
                SimpleXlsxWriter::stringCell('', SimpleXlsxWriter::STYLE_TOTAL_LABEL),
                SimpleXlsxWriter::stringCell('', SimpleXlsxWriter::STYLE_TOTAL_LABEL),
                SimpleXlsxWriter::stringCell('', SimpleXlsxWriter::STYLE_TOTAL_LABEL),
                SimpleXlsxWriter::numberCell($t['hari_kerja_wajib'], SimpleXlsxWriter::STYLE_TOTAL_INT),
                SimpleXlsxWriter::numberCell($t['hadir'], SimpleXlsxWriter::STYLE_TOTAL_INT),
                SimpleXlsxWriter::numberCell($t['sakit'], SimpleXlsxWriter::STYLE_TOTAL_INT),
                SimpleXlsxWriter::numberCell($t['izin'], SimpleXlsxWriter::STYLE_TOTAL_INT),
                SimpleXlsxWriter::numberCell($t['alpa'], SimpleXlsxWriter::STYLE_TOTAL_INT),
                SimpleXlsxWriter::numberCell($t['terlambat_kali'], SimpleXlsxWriter::STYLE_TOTAL_INT),
                SimpleXlsxWriter::numberCell($t['terlambat_menit'], SimpleXlsxWriter::STYLE_TOTAL_INT),
                SimpleXlsxWriter::numberCell($t['pulang_cepat_kali'], SimpleXlsxWriter::STYLE_TOTAL_INT),
                SimpleXlsxWriter::numberCell($t['total_jam_kerja'], SimpleXlsxWriter::STYLE_TOTAL_DEC),
                SimpleXlsxWriter::numberCell($t['total_lembur_jam'], SimpleXlsxWriter::STYLE_TOTAL_DEC),
                SimpleXlsxWriter::numberCell($t['persentase_rasio'], SimpleXlsxWriter::STYLE_TOTAL_PCT),
            ];
            $totalRowNum1 = count($rows1);
            $merges1[] = "A{$totalRowNum1}:H{$totalRowNum1}";
        }

        // Catatan kaki
        $rows1[] = [];
        $rows1[] = [SimpleXlsxWriter::stringCell('Catatan: Rekap mencakup karyawan status Aktif, Probation, dan Kontrak (serta Nonaktif yang memiliki histori absensi pada periode ini).', SimpleXlsxWriter::STYLE_NOTE)];
        $noteRow1 = count($rows1);
        $merges1[] = "A{$noteRow1}:{$lastCol1}{$noteRow1}";

        $rows1[] = [SimpleXlsxWriter::stringCell('Hari kerja (Senin-Jumat, di luar Hari Libur Nasional) yang telah terlewat tanpa catatan absensi otomatis dihitung sebagai Alpa.', SimpleXlsxWriter::STYLE_NOTE)];
        $noteRow2 = count($rows1);
        $merges1[] = "A{$noteRow2}:{$lastCol1}{$noteRow2}";

        $colWidths1 = [
            0 => 6,   // No
            1 => 13,  // NIP
            2 => 24,  // Nama
            3 => 15,  // Status Karyawan
            4 => 18,  // Divisi
            5 => 18,  // Jabatan
            6 => 18,  // Kantor
            7 => 22,  // Jadwal
            8 => 12,  // Hari Kerja
            9 => 10,  // Hadir
            10 => 10, // Sakit
            11 => 11, // Izin
            12 => 10, // Alpa
            13 => 14, // Terlambat Kali
            14 => 15, // Terlambat Mnt
            15 => 16, // Pulang Cepat Kali
            16 => 15, // Total Jam Kerja
            17 => 13, // Lembur
            18 => 14, // Persentase
        ];

        $lastDataRow1 = max(5, 5 + count($report['rows']));

        $writer->addSheet('Rekapitulasi Bulanan', [
            'rows'       => $rows1,
            'merges'     => $merges1,
            'colWidths'  => $colWidths1,
            'rowHeights' => $rowHeights1,
            'freezePane' => 'D6',
            'autoFilter' => "A5:{$lastCol1}{$lastDataRow1}",
            'landscape'  => true,
            'fitToWidth' => true,
        ]);

        // =====================================================================
        // SHEET 2: MATRIKS HARIAN 1 - 31
        // =====================================================================
        $daysInMonth = $report['days_in_month'];
        $headers2 = ['No', 'NIP', 'Nama Karyawan', 'Divisi'];
        for ($d = 1; $d <= $daysInMonth; $d++) {
            $headers2[] = (string)$d;
        }
        $headers2 = array_merge($headers2, ['HK', 'H', 'S', 'I', 'A', '% Hadir']);
        $colCount2 = count($headers2);
        $lastCol2 = SimpleXlsxWriter::colIndexToLetter($colCount2 - 1);

        $rows2 = [
            [SimpleXlsxWriter::stringCell($report['company']['company_name'], SimpleXlsxWriter::STYLE_TITLE)],
            [SimpleXlsxWriter::stringCell('MATRIKS KEHADIRAN HARIAN - ' . strtoupper($report['period_label']), SimpleXlsxWriter::STYLE_TITLE)],
            [SimpleXlsxWriter::stringCell('Divisi: ' . $report['divisi_label'] . '  |  Legenda: H=Hadir, S=Sakit, I=Izin/Cuti, A=Alpa (Tercatat), A*=Alpa (Tanpa Keterangan), L=Libur/Akhir Pekan, -=Belum Masuk/Berjalan', SimpleXlsxWriter::STYLE_SUBTITLE)],
            [],
            array_map(fn($h) => SimpleXlsxWriter::stringCell($h, SimpleXlsxWriter::STYLE_HEADER), $headers2),
        ];

        $merges2 = [
            "A1:{$lastCol2}1",
            "A2:{$lastCol2}2",
            "A3:{$lastCol2}3",
        ];
        $rowHeights2 = [1 => 24, 2 => 24, 3 => 18, 5 => 26];

        if (empty($report['rows'])) {
            $rows2[] = [SimpleXlsxWriter::stringCell('Tidak ada data karyawan untuk filter yang dipilih.', SimpleXlsxWriter::STYLE_TEXT_CENTER)];
            $emptyNum2 = count($rows2);
            $merges2[] = "A{$emptyNum2}:{$lastCol2}{$emptyNum2}";
        } else {
            foreach ($report['rows'] as $idx => $emp) {
                $rowCells = [
                    SimpleXlsxWriter::numberCell($idx + 1, SimpleXlsxWriter::STYLE_TEXT_CENTER),
                    SimpleXlsxWriter::stringCell($emp['nip'], SimpleXlsxWriter::STYLE_TEXT_CENTER),
                    SimpleXlsxWriter::stringCell($emp['nama_lengkap'], SimpleXlsxWriter::STYLE_TEXT_LEFT),
                    SimpleXlsxWriter::stringCell($emp['divisi'], SimpleXlsxWriter::STYLE_TEXT_LEFT),
                ];

                for ($d = 1; $d <= $daysInMonth; $d++) {
                    $code = $emp['daily_matrix'][$d] ?? '-';
                    $cellStyle = SimpleXlsxWriter::STYLE_TEXT_CENTER;
                    switch ($code) {
                        case 'H':
                            $cellStyle = SimpleXlsxWriter::STYLE_BADGE_GREEN;
                            break;
                        case 'S':
                            $cellStyle = SimpleXlsxWriter::STYLE_BADGE_BLUE;
                            break;
                        case 'I':
                            $cellStyle = SimpleXlsxWriter::STYLE_BADGE_AMBER;
                            break;
                        case 'A':
                        case 'A*':
                            $cellStyle = SimpleXlsxWriter::STYLE_BADGE_RED;
                            break;
                        case 'L':
                        case '-':
                            $cellStyle = SimpleXlsxWriter::STYLE_BADGE_GRAY;
                            break;
                    }
                    $rowCells[] = SimpleXlsxWriter::stringCell($code, $cellStyle);
                }

                $rowCells[] = SimpleXlsxWriter::numberCell($emp['hari_kerja_wajib'], SimpleXlsxWriter::STYLE_INT_RIGHT);
                $rowCells[] = SimpleXlsxWriter::numberCell($emp['hadir'], SimpleXlsxWriter::STYLE_INT_RIGHT);
                $rowCells[] = SimpleXlsxWriter::numberCell($emp['sakit'], SimpleXlsxWriter::STYLE_INT_RIGHT);
                $rowCells[] = SimpleXlsxWriter::numberCell($emp['izin'], SimpleXlsxWriter::STYLE_INT_RIGHT);
                $rowCells[] = SimpleXlsxWriter::numberCell($emp['alpa'], $emp['alpa'] > 0 ? SimpleXlsxWriter::STYLE_BADGE_RED : SimpleXlsxWriter::STYLE_INT_RIGHT);
                $rowCells[] = SimpleXlsxWriter::numberCell($emp['persentase_rasio'], SimpleXlsxWriter::STYLE_PCT_RIGHT);

                $rows2[] = $rowCells;
            }

            $t2 = $report['totals'];
            $empCount2 = count($report['rows']);
            $totalRow2 = array_fill(0, $colCount2, SimpleXlsxWriter::stringCell('', SimpleXlsxWriter::STYLE_TOTAL_LABEL));
            $totalRow2[0] = SimpleXlsxWriter::stringCell("TOTAL ({$empCount2} Karyawan)", SimpleXlsxWriter::STYLE_TOTAL_LABEL);
            $baseRight2 = 4 + $daysInMonth;
            $totalRow2[$baseRight2]     = SimpleXlsxWriter::numberCell($t2['hari_kerja_wajib'], SimpleXlsxWriter::STYLE_TOTAL_INT);
            $totalRow2[$baseRight2 + 1] = SimpleXlsxWriter::numberCell($t2['hadir'], SimpleXlsxWriter::STYLE_TOTAL_INT);
            $totalRow2[$baseRight2 + 2] = SimpleXlsxWriter::numberCell($t2['sakit'], SimpleXlsxWriter::STYLE_TOTAL_INT);
            $totalRow2[$baseRight2 + 3] = SimpleXlsxWriter::numberCell($t2['izin'], SimpleXlsxWriter::STYLE_TOTAL_INT);
            $totalRow2[$baseRight2 + 4] = SimpleXlsxWriter::numberCell($t2['alpa'], SimpleXlsxWriter::STYLE_TOTAL_INT);
            $totalRow2[$baseRight2 + 5] = SimpleXlsxWriter::numberCell($t2['persentase_rasio'], SimpleXlsxWriter::STYLE_TOTAL_PCT);
            $rows2[] = $totalRow2;
            $totalRowNum2 = count($rows2);
            $endDayColLetter = SimpleXlsxWriter::colIndexToLetter(3 + $daysInMonth);
            $merges2[] = "A{$totalRowNum2}:{$endDayColLetter}{$totalRowNum2}";
        }

        if (!empty($report['holidays'])) {
            $rows2[] = [];
            $holItems = [];
            foreach ($report['holidays'] as $tgl => $ket) {
                $holItems[] = date('d-m-Y', strtotime($tgl)) . ': ' . $ket;
            }
            $rows2[] = [SimpleXlsxWriter::stringCell('Hari Libur Nasional Bulan Ini: ' . implode('  |  ', $holItems), SimpleXlsxWriter::STYLE_NOTE)];
            $holRowNum = count($rows2);
            $merges2[] = "A{$holRowNum}:{$lastCol2}{$holRowNum}";
        }

        $colWidths2 = [
            0 => 5,
            1 => 12,
            2 => 22,
            3 => 16,
        ];
        for ($d = 1; $d <= $daysInMonth; $d++) {
            $colWidths2[3 + $d] = 4.5;
        }
        $baseRight = 4 + $daysInMonth;
        $colWidths2[$baseRight]     = 6;
        $colWidths2[$baseRight + 1] = 6;
        $colWidths2[$baseRight + 2] = 6;
        $colWidths2[$baseRight + 3] = 6;
        $colWidths2[$baseRight + 4] = 6;
        $colWidths2[$baseRight + 5] = 10;

        $writer->addSheet('Matriks Harian', [
            'rows'       => $rows2,
            'merges'     => $merges2,
            'colWidths'  => $colWidths2,
            'rowHeights' => $rowHeights2,
            'freezePane' => 'E6',
            'landscape'  => true,
            'fitToWidth' => true,
        ]);

        return $writer;
    }
}
