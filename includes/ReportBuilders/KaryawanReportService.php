<?php

require_once __DIR__ . '/../SimpleXlsxWriter.php';

/**
 * Service untuk menyusun data dan workbook Excel (.xlsx)
 * Laporan Data Karyawan (Master Employee Report).
 */
class KaryawanReportService
{
    private mysqli $conn;

    public const VALID_STATUSES = ['aktif', 'nonaktif', 'probation', 'kontrak'];

    public function __construct(mysqli $conn)
    {
        $this->conn = $conn;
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

    /**
     * Format tanggal Y-m-d menjadi d-m-Y.
     */
    public static function formatDateId(?string $date): string
    {
        if (!self::isValidDate($date)) {
            return '-';
        }
        return date('d-m-Y', strtotime((string)$date));
    }

    /**
     * Menghitung masa kerja (tahun & bulan) dari tanggal masuk hingga hari ini.
     *
     * @return array{bulan_total: ?int, label: string}
     */
    public static function calculateTenure(?string $tanggalMasuk, ?string $refDate = null): array
    {
        if (!self::isValidDate($tanggalMasuk)) {
            return ['bulan_total' => null, 'label' => '-'];
        }

        $todayStr = ($refDate !== null && self::isValidDate($refDate)) ? $refDate : date('Y-m-d');
        $start = new DateTime($tanggalMasuk);
        $end = new DateTime($todayStr);

        if ($start > $end) {
            return ['bulan_total' => 0, 'label' => 'Belum Mulai'];
        }

        $diff = $start->diff($end);
        $totalMonths = ($diff->y * 12) + $diff->m;

        $parts = [];
        if ($diff->y > 0) {
            $parts[] = $diff->y . ' thn';
        }
        if ($diff->m > 0) {
            $parts[] = $diff->m . ' bln';
        }
        if (empty($parts)) {
            $parts[] = $diff->d . ' hr';
        }

        return [
            'bulan_total' => $totalMonths,
            'label' => implode(' ', $parts),
        ];
    }

    /**
     * Menghitung usia dalam tahun dari tanggal lahir.
     */
    public static function calculateAge(?string $tanggalLahir, ?string $refDate = null): ?int
    {
        if (!self::isValidDate($tanggalLahir)) {
            return null;
        }
        $todayStr = ($refDate !== null && self::isValidDate($refDate)) ? $refDate : date('Y-m-d');
        $dob = new DateTime($tanggalLahir);
        $now = new DateTime($todayStr);
        if ($dob > $now) {
            return null;
        }
        return (int)$dob->diff($now)->y;
    }

    /**
     * Menghitung status kontrak berdasarkan tanggal berakhir kontrak dan status karyawan.
     *
     * @return array{sisa_hari: ?int, label: string, state: string}
     */
    public static function evaluateContractStatus(?string $tanggalBerakhir, string $status, ?string $refDate = null): array
    {
        if (!self::isValidDate($tanggalBerakhir)) {
            return [
                'sisa_hari' => null,
                'label' => 'Tanpa Batas / Tetap',
                'state' => 'none',
            ];
        }

        if (strtolower($status) === 'nonaktif') {
            return [
                'sisa_hari' => null,
                'label' => 'Nonaktif',
                'state' => 'inactive',
            ];
        }

        $todayStr = ($refDate !== null && self::isValidDate($refDate)) ? $refDate : date('Y-m-d');
        $end = new DateTime($tanggalBerakhir);
        $now = new DateTime($todayStr);
        $diffDays = (int)$now->diff($end)->format('%r%a');

        if ($diffDays < 0) {
            return [
                'sisa_hari' => $diffDays,
                'label' => 'Lewat ' . abs($diffDays) . ' hr',
                'state' => 'expired',
            ];
        }
        if ($diffDays <= 30) {
            return [
                'sisa_hari' => $diffDays,
                'label' => $diffDays === 0 ? 'Berakhir Hari Ini' : "Segera ({$diffDays} hr)",
                'state' => 'expiring',
            ];
        }

        return [
            'sisa_hari' => $diffDays,
            'label' => "Aktif ({$diffDays} hr)",
            'state' => 'ok',
        ];
    }

    /**
     * Mengambil informasi perusahaan dari tabel settings.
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

    private function getLookupName(string $table, string $column, ?int $id, string $default): string
    {
        if (!$id) {
            return $default;
        }
        $allowedTables = [
            'hr_divisi' => 'nama_divisi',
            'hr_jabatan' => 'nama_jabatan',
            'hr_kantor' => 'nama_kantor',
            'hr_golongan_gaji' => 'nama_golongan',
        ];
        if (!isset($allowedTables[$table]) || $allowedTables[$table] !== $column) {
            return $default;
        }

        $stmt = $this->conn->prepare("SELECT {$column} AS label FROM {$table} WHERE id = ?");
        $stmt->bind_param('i', $id);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        return $row ? (string)$row['label'] : "#{$id}";
    }

    /**
     * Mengambil data lengkap Laporan Data Karyawan (Master Employee Report).
     *
     * @param array<string, mixed> $filters
     * @return array<string, mixed>
     */
    public function getMasterEmployeeReport(array $filters = []): array
    {
        $search = trim((string)($filters['search'] ?? ''));
        $status = strtolower(trim((string)($filters['status'] ?? '')));
        if ($status !== '' && !in_array($status, self::VALID_STATUSES, true)) {
            $status = '';
        }

        $divisiId = !empty($filters['divisi_id']) ? (int)$filters['divisi_id'] : null;
        $jabatanId = !empty($filters['jabatan_id']) ? (int)$filters['jabatan_id'] : null;
        $kantorId = !empty($filters['kantor_id']) ? (int)$filters['kantor_id'] : null;
        $golonganGajiId = !empty($filters['golongan_gaji_id']) ? (int)$filters['golongan_gaji_id'] : null;

        $sql = "SELECT k.*,
                       j.nama_jabatan, COALESCE(j.tunjangan, 0) AS tunjangan_jabatan,
                       d.nama_divisi,
                       kt.nama_kantor, kt.jenis_kantor,
                       gg.nama_golongan AS nama_golongan_gaji, COALESCE(gg.gaji_pokok, 0) AS gaji_pokok,
                       jk.nama_jadwal, jk.jam_masuk AS jadwal_masuk, jk.jam_pulang AS jadwal_pulang,
                       atasan.nama_lengkap AS nama_atasan, atasan.nip AS nip_atasan,
                       u.username AS username_akun, u.is_active AS akun_aktif
                FROM hr_karyawan k
                LEFT JOIN hr_jabatan j ON k.jabatan_id = j.id
                LEFT JOIN hr_divisi d ON k.divisi_id = d.id
                LEFT JOIN hr_kantor kt ON k.kantor_id = kt.id
                LEFT JOIN hr_golongan_gaji gg ON k.golongan_gaji_id = gg.id
                LEFT JOIN hr_jadwal_kerja jk ON k.jadwal_kerja_id = jk.id
                LEFT JOIN hr_karyawan atasan ON k.atasan_id = atasan.id
                LEFT JOIN users u ON k.user_id = u.id
                WHERE 1=1";

        $params = [];
        $types = '';

        if ($search !== '') {
            $like = '%' . $search . '%';
            $sql .= " AND (k.nip LIKE ? OR k.nama_lengkap LIKE ? OR k.email LIKE ? OR k.no_hp LIKE ?)";
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
            $types .= 'ssss';
        }

        if ($status !== '') {
            $sql .= " AND k.status = ?";
            $params[] = $status;
            $types .= 's';
        }

        if ($divisiId !== null && $divisiId > 0) {
            $sql .= " AND k.divisi_id = ?";
            $params[] = $divisiId;
            $types .= 'i';
        }

        if ($jabatanId !== null && $jabatanId > 0) {
            $sql .= " AND k.jabatan_id = ?";
            $params[] = $jabatanId;
            $types .= 'i';
        }

        if ($kantorId !== null && $kantorId > 0) {
            $sql .= " AND k.kantor_id = ?";
            $params[] = $kantorId;
            $types .= 'i';
        }

        if ($golonganGajiId !== null && $golonganGajiId > 0) {
            $sql .= " AND k.golongan_gaji_id = ?";
            $params[] = $golonganGajiId;
            $types .= 'i';
        }

        $sql .= " ORDER BY COALESCE(d.nama_divisi, 'ZZZ') ASC, k.nama_lengkap ASC";

        $stmt = $this->conn->prepare($sql);
        if (!empty($params)) {
            $stmt->bind_param($types, ...$params);
        }
        $stmt->execute();
        $rawRows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();

        $todayStr = date('Y-m-d');
        $rows = [];
        $summary = [
            'total_karyawan'         => 0,
            'aktif'                  => 0,
            'probation'              => 0,
            'kontrak'                => 0,
            'nonaktif'               => 0,
            'ikut_bpjs_kes'          => 0,
            'ikut_bpjs_tk'           => 0,
            'punya_npwp'             => 0,
            'punya_akun'             => 0,
            'kontrak_segera_berakhir'=> 0,
            'kontrak_lewat'          => 0,
            'total_gaji_pokok'       => 0.0,
            'total_tunjangan'        => 0.0,
            'total_estimasi_payroll' => 0.0,
        ];

        $byDivisi = [];
        $byKantor = [];
        $byJabatan = [];

        foreach ($rawRows as $raw) {
            $normStatus = strtolower((string)($raw['status'] ?? 'aktif'));
            $tenure = self::calculateTenure($raw['tanggal_masuk'] ?? null, $todayStr);
            $age = self::calculateAge($raw['tanggal_lahir'] ?? null, $todayStr);
            $contract = self::evaluateContractStatus($raw['tanggal_berakhir_kontrak'] ?? null, $normStatus, $todayStr);

            $gajiPokok = (float)($raw['gaji_pokok'] ?? 0);
            $tunjangan = (float)($raw['tunjangan_jabatan'] ?? 0);
            $estimasiTotal = $gajiPokok + $tunjangan;

            $jadwalLabel = '-';
            if (!empty($raw['nama_jadwal'])) {
                $inShort = !empty($raw['jadwal_masuk']) ? substr((string)$raw['jadwal_masuk'], 0, 5) : '--:--';
                $outShort = !empty($raw['jadwal_pulang']) ? substr((string)$raw['jadwal_pulang'], 0, 5) : '--:--';
                $jadwalLabel = $raw['nama_jadwal'] . " ({$inShort}-{$outShort})";
            }

            $atasanLabel = '-';
            if (!empty($raw['nama_atasan'])) {
                $atasanLabel = $raw['nama_atasan'] . (!empty($raw['nip_atasan']) ? ' (' . $raw['nip_atasan'] . ')' : '');
            }

            $kantorLabel = '-';
            if (!empty($raw['nama_kantor'])) {
                $kantorLabel = $raw['nama_kantor'] . (!empty($raw['jenis_kantor']) ? ' (' . $raw['jenis_kantor'] . ')' : '');
            }

            $bpjsKes = ((int)($raw['ikut_bpjs_kes'] ?? 0)) === 1;
            $bpjsTk = ((int)($raw['ikut_bpjs_tk'] ?? 0)) === 1;
            $divisiName = !empty($raw['nama_divisi']) ? (string)$raw['nama_divisi'] : 'Belum Ditentukan';
            $kantorName = !empty($raw['nama_kantor']) ? (string)$raw['nama_kantor'] : 'Belum Ditentukan';
            $jabatanName = !empty($raw['nama_jabatan']) ? (string)$raw['nama_jabatan'] : 'Belum Ditentukan';

            $akunLabel = !empty($raw['username_akun'])
                ? $raw['username_akun'] . (((int)($raw['akun_aktif'] ?? 1)) === 1 ? ' (Aktif)' : ' (Nonaktif)')
                : 'Belum Terhubung';

            $item = [
                'id'                              => (int)$raw['id'],
                'nip'                             => (string)($raw['nip'] ?: '-'),
                'nama_lengkap'                    => (string)$raw['nama_lengkap'],
                'status'                          => $normStatus,
                'status_label'                    => ucfirst($normStatus),
                'divisi'                          => !empty($raw['nama_divisi']) ? (string)$raw['nama_divisi'] : '-',
                'jabatan'                         => !empty($raw['nama_jabatan']) ? (string)$raw['nama_jabatan'] : '-',
                'kantor'                          => $kantorLabel,
                'golongan_gaji'                   => !empty($raw['nama_golongan_gaji']) ? (string)$raw['nama_golongan_gaji'] : '-',
                'atasan'                          => $atasanLabel,
                'jadwal_kerja'                    => $jadwalLabel,
                'tanggal_masuk'                   => $raw['tanggal_masuk'],
                'tanggal_masuk_formatted'         => self::formatDateId($raw['tanggal_masuk'] ?? null),
                'masa_kerja_label'                => $tenure['label'],
                'masa_kerja_bulan'                => $tenure['bulan_total'],
                'tanggal_berakhir_kontrak'        => $raw['tanggal_berakhir_kontrak'],
                'tanggal_berakhir_formatted'      => self::formatDateId($raw['tanggal_berakhir_kontrak'] ?? null),
                'status_kontrak_label'            => $contract['label'],
                'status_kontrak_state'            => $contract['state'],
                'tanggal_lahir'                   => $raw['tanggal_lahir'],
                'tanggal_lahir_formatted'         => self::formatDateId($raw['tanggal_lahir'] ?? null),
                'usia'                            => $age,
                'no_hp'                           => !empty($raw['no_hp']) ? (string)$raw['no_hp'] : '-',
                'email'                           => !empty($raw['email']) ? (string)$raw['email'] : '-',
                'npwp'                            => !empty($raw['npwp']) ? (string)$raw['npwp'] : '-',
                'status_ptkp'                     => !empty($raw['status_ptkp']) ? (string)$raw['status_ptkp'] : 'TK/0',
                'ikut_bpjs_kes'                   => $bpjsKes,
                'bpjs_kes_label'                  => $bpjsKes ? 'Ya' : 'Tidak',
                'ikut_bpjs_tk'                    => $bpjsTk,
                'bpjs_tk_label'                   => $bpjsTk ? 'Ya' : 'Tidak',
                'gaji_pokok'                      => $gajiPokok,
                'tunjangan_jabatan'               => $tunjangan,
                'estimasi_gaji'                   => $estimasiTotal,
                'akun_label'                      => $akunLabel,
            ];

            $rows[] = $item;

            // Update summary
            $summary['total_karyawan']++;
            if (isset($summary[$normStatus])) {
                $summary[$normStatus]++;
            }
            if ($bpjsKes) {
                $summary['ikut_bpjs_kes']++;
            }
            if ($bpjsTk) {
                $summary['ikut_bpjs_tk']++;
            }
            if (!empty($raw['npwp'])) {
                $summary['punya_npwp']++;
            }
            if (!empty($raw['user_id'])) {
                $summary['punya_akun']++;
            }
            if ($contract['state'] === 'expiring') {
                $summary['kontrak_segera_berakhir']++;
            } elseif ($contract['state'] === 'expired') {
                $summary['kontrak_lewat']++;
            }

            $summary['total_gaji_pokok'] += $gajiPokok;
            $summary['total_tunjangan'] += $tunjangan;
            $summary['total_estimasi_payroll'] += $estimasiTotal;

            // Group by Divisi
            if (!isset($byDivisi[$divisiName])) {
                $byDivisi[$divisiName] = [
                    'nama' => $divisiName,
                    'total' => 0, 'aktif' => 0, 'probation' => 0, 'kontrak' => 0, 'nonaktif' => 0,
                    'total_payroll' => 0.0,
                ];
            }
            $byDivisi[$divisiName]['total']++;
            if (isset($byDivisi[$divisiName][$normStatus])) {
                $byDivisi[$divisiName][$normStatus]++;
            }
            $byDivisi[$divisiName]['total_payroll'] += $estimasiTotal;

            // Group by Kantor
            if (!isset($byKantor[$kantorName])) {
                $byKantor[$kantorName] = [
                    'nama' => $kantorName,
                    'total' => 0, 'aktif' => 0, 'probation' => 0, 'kontrak' => 0, 'nonaktif' => 0,
                    'total_payroll' => 0.0,
                ];
            }
            $byKantor[$kantorName]['total']++;
            if (isset($byKantor[$kantorName][$normStatus])) {
                $byKantor[$kantorName][$normStatus]++;
            }
            $byKantor[$kantorName]['total_payroll'] += $estimasiTotal;

            // Group by Jabatan
            if (!isset($byJabatan[$jabatanName])) {
                $byJabatan[$jabatanName] = [
                    'nama' => $jabatanName,
                    'total' => 0, 'tunjangan' => 0.0, 'total_payroll' => 0.0,
                ];
            }
            $byJabatan[$jabatanName]['total']++;
            $byJabatan[$jabatanName]['tunjangan'] += $tunjangan;
            $byJabatan[$jabatanName]['total_payroll'] += $estimasiTotal;
        }

        ksort($byDivisi);
        ksort($byKantor);
        ksort($byJabatan);

        return [
            'company'         => $this->getCompanyInfo(),
            'generated_at'    => date('d-m-Y H:i'),
            'filters'         => [
                'search'        => $search !== '' ? $search : null,
                'status_label'  => $status !== '' ? ucfirst($status) : 'Semua Status',
                'divisi_label'  => $this->getLookupName('hr_divisi', 'nama_divisi', $divisiId, 'Semua Divisi'),
                'jabatan_label' => $this->getLookupName('hr_jabatan', 'nama_jabatan', $jabatanId, 'Semua Jabatan'),
                'kantor_label'  => $this->getLookupName('hr_kantor', 'nama_kantor', $kantorId, 'Semua Kantor'),
                'golongan_label'=> $this->getLookupName('hr_golongan_gaji', 'nama_golongan', $golonganGajiId, 'Semua Golongan'),
            ],
            'rows'            => $rows,
            'summary'         => $summary,
            'breakdowns'      => [
                'divisi'  => array_values($byDivisi),
                'kantor'  => array_values($byKantor),
                'jabatan' => array_values($byJabatan),
            ],
        ];
    }

    /**
     * Membangun workbook Excel (.xlsx) untuk Laporan Data Karyawan (Master Employee Report).
     * Berisi 2 worksheet:
     * 1. Master Data Karyawan (data lengkap, status, kontrak, BPJS/Pajak, dan estimasi gaji)
     * 2. Ringkasan Statistik (KPI ringkas & rekapitulasi per Divisi, Kantor, dan Jabatan)
     */
    public function buildMasterEmployeeXlsx(array $report): SimpleXlsxWriter
    {
        $writer = new SimpleXlsxWriter();

        // =====================================================================
        // SHEET 1: MASTER DATA KARYAWAN
        // =====================================================================
        $headers = [
            'No',
            'NIP',
            'Nama Lengkap',
            'Status',
            'Divisi',
            'Jabatan',
            'Kantor',
            'Golongan Gaji',
            'Atasan Langsung',
            'Jadwal Kerja',
            'Tanggal Masuk',
            'Masa Kerja',
            'Tgl Berakhir Kontrak',
            'Status Kontrak',
            'Tanggal Lahir',
            'Usia (Thn)',
            'No. HP',
            'Email',
            'NPWP',
            'Status PTKP',
            'BPJS Kesehatan',
            'BPJS TK',
            'Gaji Pokok (Rp)',
            'Tunjangan Jabatan (Rp)',
            'Estimasi Total Gaji (Rp)',
            'Akun Login',
        ];
        $colCount = count($headers);
        $lastCol = SimpleXlsxWriter::colIndexToLetter($colCount - 1);

        $f = $report['filters'];
        $metaParts = [
            'Status: ' . $f['status_label'],
            'Divisi: ' . $f['divisi_label'],
            'Kantor: ' . $f['kantor_label'],
        ];
        if ($f['jabatan_label'] !== 'Semua Jabatan') {
            $metaParts[] = 'Jabatan: ' . $f['jabatan_label'];
        }
        if ($f['golongan_label'] !== 'Semua Golongan') {
            $metaParts[] = 'Golongan: ' . $f['golongan_label'];
        }
        if (!empty($f['search'])) {
            $metaParts[] = 'Pencarian: "' . $f['search'] . '"';
        }
        $metaParts[] = 'Dicetak: ' . $report['generated_at'];

        $rows = [
            [SimpleXlsxWriter::stringCell($report['company']['company_name'], SimpleXlsxWriter::STYLE_TITLE)],
            [SimpleXlsxWriter::stringCell('LAPORAN DATA KARYAWAN (MASTER EMPLOYEE REPORT)', SimpleXlsxWriter::STYLE_TITLE)],
            [SimpleXlsxWriter::stringCell(implode('  |  ', $metaParts), SimpleXlsxWriter::STYLE_SUBTITLE)],
            [],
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
            5 => 30,
        ];

        if (empty($report['rows'])) {
            $rows[] = [SimpleXlsxWriter::stringCell('Tidak ada data karyawan untuk filter yang dipilih.', SimpleXlsxWriter::STYLE_TEXT_CENTER)];
            $emptyRow = count($rows);
            $merges[] = "A{$emptyRow}:{$lastCol}{$emptyRow}";
        } else {
            foreach ($report['rows'] as $idx => $emp) {
                $statusStyle = SimpleXlsxWriter::STYLE_BADGE_GRAY;
                switch ($emp['status']) {
                    case 'aktif':
                        $statusStyle = SimpleXlsxWriter::STYLE_BADGE_GREEN;
                        break;
                    case 'probation':
                        $statusStyle = SimpleXlsxWriter::STYLE_BADGE_AMBER;
                        break;
                    case 'kontrak':
                        $statusStyle = SimpleXlsxWriter::STYLE_BADGE_BLUE;
                        break;
                    case 'nonaktif':
                        $statusStyle = SimpleXlsxWriter::STYLE_BADGE_RED;
                        break;
                }

                $contractStyle = SimpleXlsxWriter::STYLE_TEXT_CENTER;
                switch ($emp['status_kontrak_state']) {
                    case 'expired':
                        $contractStyle = SimpleXlsxWriter::STYLE_BADGE_RED;
                        break;
                    case 'expiring':
                        $contractStyle = SimpleXlsxWriter::STYLE_BADGE_AMBER;
                        break;
                    case 'ok':
                        $contractStyle = SimpleXlsxWriter::STYLE_BADGE_GREEN;
                        break;
                    case 'inactive':
                        $contractStyle = SimpleXlsxWriter::STYLE_BADGE_GRAY;
                        break;
                }

                $bpjsKesStyle = $emp['ikut_bpjs_kes']
                    ? SimpleXlsxWriter::STYLE_BADGE_GREEN
                    : SimpleXlsxWriter::STYLE_BADGE_GRAY;
                $bpjsTkStyle = $emp['ikut_bpjs_tk']
                    ? SimpleXlsxWriter::STYLE_BADGE_GREEN
                    : SimpleXlsxWriter::STYLE_BADGE_GRAY;

                $rows[] = [
                    SimpleXlsxWriter::numberCell($idx + 1, SimpleXlsxWriter::STYLE_TEXT_CENTER),
                    SimpleXlsxWriter::stringCell($emp['nip'], SimpleXlsxWriter::STYLE_TEXT_CENTER),
                    SimpleXlsxWriter::stringCell($emp['nama_lengkap'], SimpleXlsxWriter::STYLE_TEXT_LEFT),
                    SimpleXlsxWriter::stringCell($emp['status_label'], $statusStyle),
                    SimpleXlsxWriter::stringCell($emp['divisi'], SimpleXlsxWriter::STYLE_TEXT_LEFT),
                    SimpleXlsxWriter::stringCell($emp['jabatan'], SimpleXlsxWriter::STYLE_TEXT_LEFT),
                    SimpleXlsxWriter::stringCell($emp['kantor'], SimpleXlsxWriter::STYLE_TEXT_LEFT),
                    SimpleXlsxWriter::stringCell($emp['golongan_gaji'], SimpleXlsxWriter::STYLE_TEXT_CENTER),
                    SimpleXlsxWriter::stringCell($emp['atasan'], SimpleXlsxWriter::STYLE_TEXT_LEFT),
                    SimpleXlsxWriter::stringCell($emp['jadwal_kerja'], SimpleXlsxWriter::STYLE_TEXT_LEFT),
                    SimpleXlsxWriter::stringCell($emp['tanggal_masuk_formatted'], SimpleXlsxWriter::STYLE_TEXT_CENTER),
                    SimpleXlsxWriter::stringCell($emp['masa_kerja_label'], SimpleXlsxWriter::STYLE_TEXT_CENTER),
                    SimpleXlsxWriter::stringCell($emp['tanggal_berakhir_formatted'], SimpleXlsxWriter::STYLE_TEXT_CENTER),
                    SimpleXlsxWriter::stringCell($emp['status_kontrak_label'], $contractStyle),
                    SimpleXlsxWriter::stringCell($emp['tanggal_lahir_formatted'], SimpleXlsxWriter::STYLE_TEXT_CENTER),
                    $emp['usia'] !== null
                        ? SimpleXlsxWriter::numberCell($emp['usia'], SimpleXlsxWriter::STYLE_INT_RIGHT)
                        : SimpleXlsxWriter::stringCell('-', SimpleXlsxWriter::STYLE_TEXT_CENTER),
                    SimpleXlsxWriter::stringCell($emp['no_hp'], SimpleXlsxWriter::STYLE_TEXT_CENTER),
                    SimpleXlsxWriter::stringCell($emp['email'], SimpleXlsxWriter::STYLE_TEXT_LEFT),
                    SimpleXlsxWriter::stringCell($emp['npwp'], SimpleXlsxWriter::STYLE_TEXT_CENTER),
                    SimpleXlsxWriter::stringCell($emp['status_ptkp'], SimpleXlsxWriter::STYLE_TEXT_CENTER),
                    SimpleXlsxWriter::stringCell($emp['bpjs_kes_label'], $bpjsKesStyle),
                    SimpleXlsxWriter::stringCell($emp['bpjs_tk_label'], $bpjsTkStyle),
                    SimpleXlsxWriter::numberCell($emp['gaji_pokok'], SimpleXlsxWriter::STYLE_INT_RIGHT),
                    SimpleXlsxWriter::numberCell($emp['tunjangan_jabatan'], SimpleXlsxWriter::STYLE_INT_RIGHT),
                    SimpleXlsxWriter::numberCell($emp['estimasi_gaji'], SimpleXlsxWriter::STYLE_INT_RIGHT),
                    SimpleXlsxWriter::stringCell($emp['akun_label'], SimpleXlsxWriter::STYLE_TEXT_LEFT),
                ];
            }

            $s = $report['summary'];
            $summaryLabel = "TOTAL ({$s['total_karyawan']} Karyawan  |  Aktif: {$s['aktif']}, Probation: {$s['probation']}, Kontrak: {$s['kontrak']}, Nonaktif: {$s['nonaktif']})";
            $totalRow = array_fill(0, $colCount, SimpleXlsxWriter::stringCell('', SimpleXlsxWriter::STYLE_TOTAL_LABEL));
            $totalRow[0] = SimpleXlsxWriter::stringCell($summaryLabel, SimpleXlsxWriter::STYLE_TOTAL_LABEL);
            $totalRow[22] = SimpleXlsxWriter::numberCell($s['total_gaji_pokok'], SimpleXlsxWriter::STYLE_TOTAL_INT);
            $totalRow[23] = SimpleXlsxWriter::numberCell($s['total_tunjangan'], SimpleXlsxWriter::STYLE_TOTAL_INT);
            $totalRow[24] = SimpleXlsxWriter::numberCell($s['total_estimasi_payroll'], SimpleXlsxWriter::STYLE_TOTAL_INT);
            $rows[] = $totalRow;
            $totalRowNum = count($rows);
            $merges[] = "A{$totalRowNum}:V{$totalRowNum}";
        }

        $rows[] = [];
        $rows[] = [SimpleXlsxWriter::stringCell('Catatan: Estimasi Total Gaji dihitung dari Gaji Pokok Golongan + Tunjangan Jabatan (belum termasuk komponen lembur, bonus, atau potongan bulanan).', SimpleXlsxWriter::STYLE_NOTE)];
        $noteRowNum = count($rows);
        $merges[] = "A{$noteRowNum}:{$lastCol}{$noteRowNum}";

        $colWidths = [
            0 => 6,   // No
            1 => 13,  // NIP
            2 => 25,  // Nama Lengkap
            3 => 13,  // Status
            4 => 20,  // Divisi
            5 => 20,  // Jabatan
            6 => 24,  // Kantor
            7 => 15,  // Golongan Gaji
            8 => 24,  // Atasan
            9 => 22,  // Jadwal Kerja
            10 => 14, // Tanggal Masuk
            11 => 14, // Masa Kerja
            12 => 16, // Tgl Berakhir Kontrak
            13 => 20, // Status Kontrak
            14 => 14, // Tanggal Lahir
            15 => 10, // Usia
            16 => 16, // No HP
            17 => 26, // Email
            18 => 20, // NPWP
            19 => 12, // PTKP
            20 => 14, // BPJS Kes
            21 => 12, // BPJS TK
            22 => 18, // Gaji Pokok
            23 => 20, // Tunjangan
            24 => 22, // Estimasi Total Gaji
            25 => 22, // Akun Login
        ];

        $lastDataRow = max(5, 5 + count($report['rows']));

        $writer->addSheet('Master Data Karyawan', [
            'rows'       => $rows,
            'merges'     => $merges,
            'colWidths'  => $colWidths,
            'rowHeights' => $rowHeights,
            'freezePane' => 'D6',
            'autoFilter' => "A5:{$lastCol}{$lastDataRow}",
            'landscape'  => true,
            'fitToWidth' => true,
        ]);

        // =====================================================================
        // SHEET 2: RINGKASAN STATISTIK
        // =====================================================================
        $s = $report['summary'];
        $rows2 = [
            [SimpleXlsxWriter::stringCell($report['company']['company_name'], SimpleXlsxWriter::STYLE_TITLE)],
            [SimpleXlsxWriter::stringCell('RINGKASAN & STATISTIK MASTER KARYAWAN', SimpleXlsxWriter::STYLE_TITLE)],
            [SimpleXlsxWriter::stringCell(implode('  |  ', $metaParts), SimpleXlsxWriter::STYLE_SUBTITLE)],
            [],
            [
                SimpleXlsxWriter::stringCell('Indikator Ringkasan', SimpleXlsxWriter::STYLE_HEADER),
                SimpleXlsxWriter::stringCell('Nilai', SimpleXlsxWriter::STYLE_HEADER),
                SimpleXlsxWriter::stringCell('Keterangan', SimpleXlsxWriter::STYLE_HEADER),
            ],
        ];
        $merges2 = ['A1:G1', 'A2:G2', 'A3:G3'];
        $rowHeights2 = [1 => 24, 2 => 24, 3 => 18, 5 => 26];

        $kpiItems = [
            ['Total Karyawan', $s['total_karyawan'], SimpleXlsxWriter::STYLE_INT_RIGHT, 'Jumlah karyawan sesuai filter'],
            ['Karyawan Aktif', $s['aktif'], SimpleXlsxWriter::STYLE_INT_RIGHT, 'Status kepegawaian aktif'],
            ['Karyawan Probation', $s['probation'], SimpleXlsxWriter::STYLE_INT_RIGHT, 'Dalam masa percobaan'],
            ['Karyawan Kontrak', $s['kontrak'], SimpleXlsxWriter::STYLE_INT_RIGHT, 'Status kontrak'],
            ['Karyawan Nonaktif', $s['nonaktif'], SimpleXlsxWriter::STYLE_INT_RIGHT, 'Sudah tidak aktif / offboarding'],
            ['Kontrak Berakhir <= 30 Hari', $s['kontrak_segera_berakhir'], SimpleXlsxWriter::STYLE_INT_RIGHT, 'Perlu perhatian perpanjangan / evaluasi'],
            ['Kontrak Sudah Lewat', $s['kontrak_lewat'], SimpleXlsxWriter::STYLE_INT_RIGHT, 'Tanggal berakhir kontrak sudah terlewati'],
            ['Peserta BPJS Kesehatan', $s['ikut_bpjs_kes'], SimpleXlsxWriter::STYLE_INT_RIGHT, 'Karyawan terdaftar BPJS Kesehatan'],
            ['Peserta BPJS Ketenagakerjaan', $s['ikut_bpjs_tk'], SimpleXlsxWriter::STYLE_INT_RIGHT, 'Karyawan terdaftar BPJS TK'],
            ['Memiliki NPWP', $s['punya_npwp'], SimpleXlsxWriter::STYLE_INT_RIGHT, 'Data NPWP sudah terisi'],
            ['Akun Login Terhubung', $s['punya_akun'], SimpleXlsxWriter::STYLE_INT_RIGHT, 'Terhubung ke akun portal karyawan'],
            ['Total Gaji Pokok (Rp)', $s['total_gaji_pokok'], SimpleXlsxWriter::STYLE_INT_RIGHT, 'Akumulasi gaji pokok golongan'],
            ['Total Tunjangan Jabatan (Rp)', $s['total_tunjangan'], SimpleXlsxWriter::STYLE_INT_RIGHT, 'Akumulasi tunjangan jabatan'],
            ['Total Estimasi Payroll (Rp)', $s['total_estimasi_payroll'], SimpleXlsxWriter::STYLE_TOTAL_INT, 'Estimasi gaji pokok + tunjangan jabatan'],
        ];

        foreach ($kpiItems as $kpi) {
            $rows2[] = [
                SimpleXlsxWriter::stringCell($kpi[0], SimpleXlsxWriter::STYLE_TEXT_LEFT),
                SimpleXlsxWriter::numberCell($kpi[1], $kpi[2]),
                SimpleXlsxWriter::stringCell($kpi[3], SimpleXlsxWriter::STYLE_TEXT_LEFT),
            ];
        }

        // Breakdown per Divisi
        $rows2[] = [];
        $rows2[] = [SimpleXlsxWriter::stringCell('REKAPITULASI PER DIVISI', SimpleXlsxWriter::STYLE_TITLE)];
        $divTitleRow = count($rows2);
        $merges2[] = "A{$divTitleRow}:G{$divTitleRow}";

        $divHeaders = ['No', 'Divisi', 'Total', 'Aktif', 'Probation', 'Kontrak', 'Nonaktif', 'Estimasi Payroll (Rp)'];
        // Adjust merge if 8 cols used
        $merges2[0] = 'A1:H1';
        $merges2[1] = 'A2:H2';
        $merges2[2] = 'A3:H3';
        $merges2[count($merges2) - 1] = "A{$divTitleRow}:H{$divTitleRow}";

        $rows2[] = array_map(fn($h) => SimpleXlsxWriter::stringCell($h, SimpleXlsxWriter::STYLE_HEADER), $divHeaders);
        $rowHeights2[count($rows2)] = 26;

        foreach ($report['breakdowns']['divisi'] as $idx => $d) {
            $rows2[] = [
                SimpleXlsxWriter::numberCell($idx + 1, SimpleXlsxWriter::STYLE_TEXT_CENTER),
                SimpleXlsxWriter::stringCell($d['nama'], SimpleXlsxWriter::STYLE_TEXT_LEFT),
                SimpleXlsxWriter::numberCell($d['total'], SimpleXlsxWriter::STYLE_INT_RIGHT),
                SimpleXlsxWriter::numberCell($d['aktif'], SimpleXlsxWriter::STYLE_INT_RIGHT),
                SimpleXlsxWriter::numberCell($d['probation'], SimpleXlsxWriter::STYLE_INT_RIGHT),
                SimpleXlsxWriter::numberCell($d['kontrak'], SimpleXlsxWriter::STYLE_INT_RIGHT),
                SimpleXlsxWriter::numberCell($d['nonaktif'], SimpleXlsxWriter::STYLE_INT_RIGHT),
                SimpleXlsxWriter::numberCell($d['total_payroll'], SimpleXlsxWriter::STYLE_INT_RIGHT),
            ];
        }

        // Breakdown per Kantor
        $rows2[] = [];
        $rows2[] = [SimpleXlsxWriter::stringCell('REKAPITULASI PER KANTOR', SimpleXlsxWriter::STYLE_TITLE)];
        $kantorTitleRow = count($rows2);
        $merges2[] = "A{$kantorTitleRow}:H{$kantorTitleRow}";

        $kantorHeaders = ['No', 'Kantor', 'Total', 'Aktif', 'Probation', 'Kontrak', 'Nonaktif', 'Estimasi Payroll (Rp)'];
        $rows2[] = array_map(fn($h) => SimpleXlsxWriter::stringCell($h, SimpleXlsxWriter::STYLE_HEADER), $kantorHeaders);
        $rowHeights2[count($rows2)] = 26;

        foreach ($report['breakdowns']['kantor'] as $idx => $k) {
            $rows2[] = [
                SimpleXlsxWriter::numberCell($idx + 1, SimpleXlsxWriter::STYLE_TEXT_CENTER),
                SimpleXlsxWriter::stringCell($k['nama'], SimpleXlsxWriter::STYLE_TEXT_LEFT),
                SimpleXlsxWriter::numberCell($k['total'], SimpleXlsxWriter::STYLE_INT_RIGHT),
                SimpleXlsxWriter::numberCell($k['aktif'], SimpleXlsxWriter::STYLE_INT_RIGHT),
                SimpleXlsxWriter::numberCell($k['probation'], SimpleXlsxWriter::STYLE_INT_RIGHT),
                SimpleXlsxWriter::numberCell($k['kontrak'], SimpleXlsxWriter::STYLE_INT_RIGHT),
                SimpleXlsxWriter::numberCell($k['nonaktif'], SimpleXlsxWriter::STYLE_INT_RIGHT),
                SimpleXlsxWriter::numberCell($k['total_payroll'], SimpleXlsxWriter::STYLE_INT_RIGHT),
            ];
        }

        // Breakdown per Jabatan
        $rows2[] = [];
        $rows2[] = [SimpleXlsxWriter::stringCell('REKAPITULASI PER JABATAN', SimpleXlsxWriter::STYLE_TITLE)];
        $jabTitleRow = count($rows2);
        $merges2[] = "A{$jabTitleRow}:H{$jabTitleRow}";

        $rows2[] = [
            SimpleXlsxWriter::stringCell('No', SimpleXlsxWriter::STYLE_HEADER),
            SimpleXlsxWriter::stringCell('Jabatan', SimpleXlsxWriter::STYLE_HEADER),
            SimpleXlsxWriter::stringCell('Jumlah Karyawan', SimpleXlsxWriter::STYLE_HEADER),
            SimpleXlsxWriter::stringCell('Tunjangan Jabatan (Rp)', SimpleXlsxWriter::STYLE_HEADER),
            SimpleXlsxWriter::stringCell('Estimasi Payroll (Rp)', SimpleXlsxWriter::STYLE_HEADER),
        ];
        $rowHeights2[count($rows2)] = 26;

        foreach ($report['breakdowns']['jabatan'] as $idx => $j) {
            $rows2[] = [
                SimpleXlsxWriter::numberCell($idx + 1, SimpleXlsxWriter::STYLE_TEXT_CENTER),
                SimpleXlsxWriter::stringCell($j['nama'], SimpleXlsxWriter::STYLE_TEXT_LEFT),
                SimpleXlsxWriter::numberCell($j['total'], SimpleXlsxWriter::STYLE_INT_RIGHT),
                SimpleXlsxWriter::numberCell($j['tunjangan'], SimpleXlsxWriter::STYLE_INT_RIGHT),
                SimpleXlsxWriter::numberCell($j['total_payroll'], SimpleXlsxWriter::STYLE_INT_RIGHT),
            ];
        }

        $colWidths2 = [
            0 => 28,
            1 => 26,
            2 => 36,
            3 => 16,
            4 => 18,
            5 => 14,
            6 => 14,
            7 => 22,
        ];

        $writer->addSheet('Ringkasan Statistik', [
            'rows'       => $rows2,
            'merges'     => $merges2,
            'colWidths'  => $colWidths2,
            'rowHeights' => $rowHeights2,
            'landscape'  => true,
            'fitToWidth' => true,
        ]);

        return $writer;
    }
}
