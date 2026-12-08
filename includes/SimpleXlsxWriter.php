<?php

/**
 * Generator file Excel (.xlsx) berbasis OOXML tanpa ketergantungan library eksternal.
 * Memanfaatkan ekstensi PHP ZipArchive.
 */
class SimpleXlsxWriter
{
    public const STYLE_DEFAULT     = 0;
    public const STYLE_TITLE       = 1;
    public const STYLE_SUBTITLE    = 2;
    public const STYLE_HEADER      = 3;
    public const STYLE_TEXT_LEFT   = 4;
    public const STYLE_TEXT_CENTER = 5;
    public const STYLE_INT_RIGHT   = 6;
    public const STYLE_DEC_RIGHT   = 7;
    public const STYLE_PCT_RIGHT   = 8;
    public const STYLE_TOTAL_LABEL = 9;
    public const STYLE_TOTAL_INT   = 10;
    public const STYLE_TOTAL_DEC   = 11;
    public const STYLE_TOTAL_PCT   = 12;
    public const STYLE_BADGE_GREEN = 13;
    public const STYLE_BADGE_BLUE  = 14;
    public const STYLE_BADGE_AMBER = 15;
    public const STYLE_BADGE_RED   = 16;
    public const STYLE_BADGE_GRAY  = 17;
    public const STYLE_TEXT_WRAP   = 18;
    public const STYLE_NOTE        = 19;

    /** @var array<int, array<string, mixed>> */
    private array $sheets = [];

    /** @var array<string, int> */
    private array $sharedStringMap = [];

    /** @var array<int, string> */
    private array $sharedStrings = [];

    /** Total number of worksheet cells that reference the shared strings table. */
    private int $sharedStringReferenceCount = 0;

    /**
     * Menambahkan worksheet baru ke workbook.
     *
     * @param string $title Judul tab sheet (maksimal 31 karakter).
     * @param array<string, mixed> $config Konfigurasi rows, merges, colWidths, freezePane, autoFilter, landscape, rowHeights.
     */
    public function addSheet(string $title, array $config = []): void
    {
        $sanitizedTitle = $this->sanitizeSheetTitle($title);
        $this->sheets[] = [
            'title'      => $sanitizedTitle,
            'rows'       => $config['rows'] ?? [],
            'merges'     => $config['merges'] ?? [],
            'colWidths'  => $config['colWidths'] ?? [],
            'rowHeights' => $config['rowHeights'] ?? [],
            'freezePane' => $config['freezePane'] ?? null,
            'autoFilter' => $config['autoFilter'] ?? null,
            'landscape'  => (bool)($config['landscape'] ?? true),
            'fitToWidth' => (bool)($config['fitToWidth'] ?? true),
        ];
    }

    /**
     * Membuat cell bertipe string.
     */
    public static function stringCell($value, int $style = self::STYLE_TEXT_LEFT): array
    {
        return [
            'value' => $value === null ? '' : (string)$value,
            'type'  => 'string',
            'style' => $style,
        ];
    }

    /**
     * Membuat cell bertipe numerik (int/float).
     */
    public static function numberCell($value, int $style = self::STYLE_INT_RIGHT): array
    {
        if ($value === null || $value === '' || !is_numeric($value)) {
            return self::stringCell('-', self::STYLE_TEXT_CENTER);
        }
        return [
            'value' => 0 + $value,
            'type'  => 'number',
            'style' => $style,
        ];
    }

    /**
     * Mengubah indeks kolom berbasis 0 (0 -> A, 25 -> Z, 26 -> AA).
     */
    public static function colIndexToLetter(int $index): string
    {
        $letter = '';
        $num = $index + 1;
        while ($num > 0) {
            $mod = ($num - 1) % 26;
            $letter = chr(65 + $mod) . $letter;
            $num = intdiv($num - 1, 26);
        }
        return $letter;
    }

    /**
     * Menyimpan workbook ke path file lokal.
     */
    public function saveToFile(string $filePath): void
    {
        if (!class_exists('ZipArchive')) {
            throw new RuntimeException('Ekstensi PHP ZipArchive tidak tersedia di server.');
        }

        if (empty($this->sheets)) {
            $this->addSheet('Sheet1');
        }

        // Reset shared strings agar idempotent jika save/output dipanggil ulang
        $this->sharedStringMap = [];
        $this->sharedStrings = [];
        $this->sharedStringReferenceCount = 0;

        $sheetXmlList = [];
        foreach ($this->sheets as $index => $sheet) {
            $sheetXmlList[] = $this->buildSheetXml($sheet, $index === 0);
        }

        $zip = new ZipArchive();
        $res = $zip->open($filePath, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        if ($res !== true) {
            throw new RuntimeException("Gagal membuat file XLSX sementara (kode: {$res}).");
        }

        $zip->addFromString('[Content_Types].xml', $this->buildContentTypesXml());
        $zip->addFromString('_rels/.rels', $this->buildRootRelsXml());
        $zip->addFromString('xl/workbook.xml', $this->buildWorkbookXml());
        $zip->addFromString('xl/_rels/workbook.xml.rels', $this->buildWorkbookRelsXml());
        $zip->addFromString('xl/styles.xml', $this->buildStylesXml());
        $zip->addFromString('xl/sharedStrings.xml', $this->buildSharedStringsXml());

        foreach ($sheetXmlList as $index => $sheetXml) {
            $sheetNum = $index + 1;
            $zip->addFromString("xl/worksheets/sheet{$sheetNum}.xml", $sheetXml);
        }

        if (!$zip->close()) {
            throw new RuntimeException('Gagal menutup arsip XLSX.');
        }
    }

    /**
     * Mengirim file XLSX langsung ke HTTP response sebagai download.
     */
    public function output(string $filename): void
    {
        $safeFilename = preg_replace('/[^A-Za-z0-9._-]/', '_', $filename);
        if (!preg_match('/\.xlsx$/i', $safeFilename)) {
            $safeFilename .= '.xlsx';
        }

        $tmpDir = sys_get_temp_dir();
        $tmpFile = tempnam($tmpDir, 'xlsx_');
        if ($tmpFile === false) {
            throw new RuntimeException('Gagal mengalokasikan file sementara untuk export XLSX.');
        }

        try {
            $this->saveToFile($tmpFile);
            $fileSize = filesize($tmpFile);

            // Bersihkan semua output buffer (termasuk HTML minifier dari index.php)
            while (ob_get_level() > 0) {
                ob_end_clean();
            }

            header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
            header('Content-Disposition: attachment; filename="' . $safeFilename . '"');
            header('Content-Transfer-Encoding: binary');
            if ($fileSize !== false) {
                header('Content-Length: ' . $fileSize);
            }
            header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
            header('Pragma: no-cache');
            header('Expires: 0');

            readfile($tmpFile);
        } finally {
            if (file_exists($tmpFile)) {
                @unlink($tmpFile);
            }
        }
    }

    private function sanitizeSheetTitle(string $title): string
    {
        $clean = str_replace(['\\', '/', '?', '*', '[', ']', ':'], ' ', $title);
        $clean = trim(preg_replace('/\s+/', ' ', $clean) ?? 'Sheet');
        if ($clean === '') {
            $clean = 'Sheet';
        }
        $clean = mb_substr($clean, 0, 31, 'UTF-8');

        $existing = array_column($this->sheets, 'title');
        if (!in_array($clean, $existing, true)) {
            return $clean;
        }

        $counter = 2;
        while (true) {
            $suffix = ' (' . $counter . ')';
            $candidate = mb_substr($clean, 0, 31 - mb_strlen($suffix, 'UTF-8'), 'UTF-8') . $suffix;
            if (!in_array($candidate, $existing, true)) {
                return $candidate;
            }
            $counter++;
        }
    }

    private function sanitizeXmlText(string $text): string
    {
        // Hapus karakter kontrol ilegal pada XML 1.0 selain \t (0x09), \n (0x0A), \r (0x0D)
        $clean = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $text);
        if ($clean === null) {
            $clean = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $text) ?? '';
        }
        return $clean;
    }

    private function escapeXml(string $text): string
    {
        return htmlspecialchars($this->sanitizeXmlText($text), ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    private function internSharedString(string $value): int
    {
        $clean = $this->sanitizeXmlText($value);
        $this->sharedStringReferenceCount++;
        if (isset($this->sharedStringMap[$clean])) {
            return $this->sharedStringMap[$clean];
        }
        $idx = count($this->sharedStrings);
        $this->sharedStrings[] = $clean;
        $this->sharedStringMap[$clean] = $idx;
        return $idx;
    }

    private function buildContentTypesXml(): string
    {
        $overrides = '';
        foreach ($this->sheets as $index => $_) {
            $num = $index + 1;
            $overrides .= '<Override PartName="/xl/worksheets/sheet' . $num . '.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
            . '<Override PartName="/xl/sharedStrings.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sharedStrings+xml"/>'
            . $overrides
            . '</Types>';
    }

    private function buildRootRelsXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            . '</Relationships>';
    }

    private function buildWorkbookXml(): string
    {
        $sheetsXml = '';
        foreach ($this->sheets as $index => $sheet) {
            $sheetId = $index + 1;
            $rId = 'rId' . $sheetId;
            $sheetsXml .= '<sheet name="' . $this->escapeXml($sheet['title']) . '" sheetId="' . $sheetId . '" r:id="' . $rId . '"/>';
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" '
            . 'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<bookViews><workbookView xWindow="0" yWindow="0" windowWidth="24000" windowHeight="12000"/></bookViews>'
            . '<sheets>' . $sheetsXml . '</sheets>'
            . '</workbook>';
    }

    private function buildWorkbookRelsXml(): string
    {
        $rels = '';
        $sheetCount = count($this->sheets);
        foreach ($this->sheets as $index => $_) {
            $num = $index + 1;
            $rels .= '<Relationship Id="rId' . $num . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet' . $num . '.xml"/>';
        }
        $stylesId = $sheetCount + 1;
        $stringsId = $sheetCount + 2;
        $rels .= '<Relationship Id="rId' . $stylesId . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>';
        $rels .= '<Relationship Id="rId' . $stringsId . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/sharedStrings" Target="sharedStrings.xml"/>';

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . $rels
            . '</Relationships>';
    }

    private function buildSharedStringsXml(): string
    {
        $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" count="' . $this->sharedStringReferenceCount . '" uniqueCount="' . count($this->sharedStrings) . '">';

        foreach ($this->sharedStrings as $str) {
            $escaped = $this->escapeXml($str);
            $preserve = (preg_match('/^\s|\s$|\n/', $str) === 1) ? ' xml:space="preserve"' : '';
            $xml .= '<si><t' . $preserve . '>' . $escaped . '</t></si>';
        }

        $xml .= '</sst>';
        return $xml;
    }

    private function buildStylesXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<numFmts count="3">'
            . '<numFmt numFmtId="164" formatCode="#,##0"/>'
            . '<numFmt numFmtId="165" formatCode="#,##0.00"/>'
            . '<numFmt numFmtId="166" formatCode="0.0%"/>'
            . '</numFmts>'
            . '<fonts count="11">'
            // 0: Default 10pt
            . '<font><sz val="10"/><color rgb="FF0F172A"/><name val="Calibri"/></font>'
            // 1: Title 14pt Bold
            . '<font><b/><sz val="14"/><color rgb="FF0F172A"/><name val="Calibri"/></font>'
            // 2: Subtitle 10pt Italic Slate
            . '<font><i/><sz val="10"/><color rgb="FF475569"/><name val="Calibri"/></font>'
            // 3: Header 10pt Bold White
            . '<font><b/><sz val="10"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font>'
            // 4: Bold 10pt Dark Slate
            . '<font><b/><sz val="10"/><color rgb="FF0F172A"/><name val="Calibri"/></font>'
            // 5: Green Bold 10pt
            . '<font><b/><sz val="10"/><color rgb="FF166534"/><name val="Calibri"/></font>'
            // 6: Blue Bold 10pt
            . '<font><b/><sz val="10"/><color rgb="FF1E40AF"/><name val="Calibri"/></font>'
            // 7: Amber Bold 10pt
            . '<font><b/><sz val="10"/><color rgb="FF92400E"/><name val="Calibri"/></font>'
            // 8: Red Bold 10pt
            . '<font><b/><sz val="10"/><color rgb="FF991B1B"/><name val="Calibri"/></font>'
            // 9: Gray Muted 10pt
            . '<font><sz val="10"/><color rgb="FF64748B"/><name val="Calibri"/></font>'
            // 10: Note Italic 9pt
            . '<font><i/><sz val="9"/><color rgb="FF64748B"/><name val="Calibri"/></font>'
            . '</fonts>'
            . '<fills count="10">'
            // 0 & 1 wajib di OOXML
            . '<fill><patternFill patternType="none"/></fill>'
            . '<fill><patternFill patternType="gray125"/></fill>'
            // 2: Header Navy
            . '<fill><patternFill patternType="solid"><fgColor rgb="FF1E3A8A"/></patternFill></fill>'
            // 3: Total Row Light Slate
            . '<fill><patternFill patternType="solid"><fgColor rgb="FFF1F5F9"/></patternFill></fill>'
            // 4: Green Badge
            . '<fill><patternFill patternType="solid"><fgColor rgb="FFDCFCE7"/></patternFill></fill>'
            // 5: Blue Badge
            . '<fill><patternFill patternType="solid"><fgColor rgb="FFDBEAFE"/></patternFill></fill>'
            // 6: Amber Badge
            . '<fill><patternFill patternType="solid"><fgColor rgb="FFFEF3C7"/></patternFill></fill>'
            // 7: Red Badge
            . '<fill><patternFill patternType="solid"><fgColor rgb="FFFEE2E2"/></patternFill></fill>'
            // 8: Gray Badge
            . '<fill><patternFill patternType="solid"><fgColor rgb="FFF8FAFC"/></patternFill></fill>'
            // 9: Zebra / Light Info
            . '<fill><patternFill patternType="solid"><fgColor rgb="FFEFF6FF"/></patternFill></fill>'
            . '</fills>'
            . '<borders count="3">'
            // 0: No border
            . '<border><left/><right/><top/><bottom/><diagonal/></border>'
            // 1: Thin Slate border
            . '<border>'
            . '<left style="thin"><color rgb="FFCBD5E1"/></left>'
            . '<right style="thin"><color rgb="FFCBD5E1"/></right>'
            . '<top style="thin"><color rgb="FFCBD5E1"/></top>'
            . '<bottom style="thin"><color rgb="FFCBD5E1"/></bottom>'
            . '<diagonal/>'
            . '</border>'
            // 2: Total Row top thin + bottom double
            . '<border>'
            . '<left style="thin"><color rgb="FFCBD5E1"/></left>'
            . '<right style="thin"><color rgb="FFCBD5E1"/></right>'
            . '<top style="thin"><color rgb="FF64748B"/></top>'
            . '<bottom style="medium"><color rgb="FF64748B"/></bottom>'
            . '<diagonal/>'
            . '</border>'
            . '</borders>'
            . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            . '<cellXfs count="20">'
            // 0: STYLE_DEFAULT
            . '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"><alignment vertical="center"/></xf>'
            // 1: STYLE_TITLE
            . '<xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1" applyAlignment="1"><alignment horizontal="left" vertical="center"/></xf>'
            // 2: STYLE_SUBTITLE
            . '<xf numFmtId="0" fontId="2" fillId="0" borderId="0" xfId="0" applyFont="1" applyAlignment="1"><alignment horizontal="left" vertical="center"/></xf>'
            // 3: STYLE_HEADER
            . '<xf numFmtId="0" fontId="3" fillId="2" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center" wrapText="1"/></xf>'
            // 4: STYLE_TEXT_LEFT
            . '<xf numFmtId="0" fontId="0" fillId="0" borderId="1" xfId="0" applyFont="1" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="center"/></xf>'
            // 5: STYLE_TEXT_CENTER
            . '<xf numFmtId="0" fontId="0" fillId="0" borderId="1" xfId="0" applyFont="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>'
            // 6: STYLE_INT_RIGHT
            . '<xf numFmtId="164" fontId="0" fillId="0" borderId="1" xfId="0" applyNumberFormat="1" applyFont="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>'
            // 7: STYLE_DEC_RIGHT
            . '<xf numFmtId="165" fontId="0" fillId="0" borderId="1" xfId="0" applyNumberFormat="1" applyFont="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>'
            // 8: STYLE_PCT_RIGHT
            . '<xf numFmtId="166" fontId="4" fillId="0" borderId="1" xfId="0" applyNumberFormat="1" applyFont="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>'
            // 9: STYLE_TOTAL_LABEL
            . '<xf numFmtId="0" fontId="4" fillId="3" borderId="2" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>'
            // 10: STYLE_TOTAL_INT
            . '<xf numFmtId="164" fontId="4" fillId="3" borderId="2" xfId="0" applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>'
            // 11: STYLE_TOTAL_DEC
            . '<xf numFmtId="165" fontId="4" fillId="3" borderId="2" xfId="0" applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>'
            // 12: STYLE_TOTAL_PCT
            . '<xf numFmtId="166" fontId="4" fillId="3" borderId="2" xfId="0" applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>'
            // 13: STYLE_BADGE_GREEN
            . '<xf numFmtId="0" fontId="5" fillId="4" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>'
            // 14: STYLE_BADGE_BLUE
            . '<xf numFmtId="0" fontId="6" fillId="5" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>'
            // 15: STYLE_BADGE_AMBER
            . '<xf numFmtId="0" fontId="7" fillId="6" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>'
            // 16: STYLE_BADGE_RED
            . '<xf numFmtId="0" fontId="8" fillId="7" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>'
            // 17: STYLE_BADGE_GRAY
            . '<xf numFmtId="0" fontId="9" fillId="8" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>'
            // 18: STYLE_TEXT_WRAP
            . '<xf numFmtId="0" fontId="0" fillId="0" borderId="1" xfId="0" applyFont="1" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="center" wrapText="1"/></xf>'
            // 19: STYLE_NOTE
            . '<xf numFmtId="0" fontId="10" fillId="0" borderId="0" xfId="0" applyFont="1" applyAlignment="1"><alignment horizontal="left" vertical="center" wrapText="1"/></xf>'
            . '</cellXfs>'
            . '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>'
            . '</styleSheet>';
    }

    private function parseCellRef(string $ref): ?array
    {
        if (!preg_match('/^([A-Z]+)(\d+)$/', strtoupper($ref), $m)) {
            return null;
        }
        $letters = $m[1];
        $row = (int)$m[2];
        $col = 0;
        $len = strlen($letters);
        for ($i = 0; $i < $len; $i++) {
            $col = $col * 26 + (ord($letters[$i]) - 64);
        }
        return ['col' => $col - 1, 'row' => $row];
    }

    /**
     * @param array<string, mixed> $sheet
     */
    private function buildSheetXml(array $sheet, bool $isFirstSheet): string
    {
        $rows = $sheet['rows'];
        $colWidths = $sheet['colWidths'];
        $rowHeights = $sheet['rowHeights'];
        $merges = $sheet['merges'];
        $freezePane = $sheet['freezePane'];
        $autoFilter = $sheet['autoFilter'];
        $landscape = $sheet['landscape'];
        $fitToWidth = $sheet['fitToWidth'];

        $sheetPrXml = $fitToWidth
            ? '<sheetPr><pageSetUpPr fitToPage="1"/></sheetPr>'
            : '';

        // SheetViews + Freeze Pane
        $paneXml = '';
        if (is_string($freezePane) && $freezePane !== '') {
            $parsed = $this->parseCellRef($freezePane);
            if ($parsed !== null) {
                $xSplit = $parsed['col'];
                $ySplit = max(0, $parsed['row'] - 1);
                if ($xSplit > 0 || $ySplit > 0) {
                    $activePane = ($xSplit > 0 && $ySplit > 0) ? 'bottomRight' : ($ySplit > 0 ? 'bottomLeft' : 'topRight');
                    $xAttr = $xSplit > 0 ? ' xSplit="' . $xSplit . '"' : '';
                    $yAttr = $ySplit > 0 ? ' ySplit="' . $ySplit . '"' : '';
                    $paneXml = '<pane' . $xAttr . $yAttr . ' topLeftCell="' . strtoupper($freezePane) . '" activePane="' . $activePane . '" state="frozen"/>';
                }
            }
        }
        $tabSelected = $isFirstSheet ? ' tabSelected="1"' : '';
        $sheetViewsXml = '<sheetViews><sheetView' . $tabSelected . ' workbookViewId="0">' . $paneXml . '</sheetView></sheetViews>';

        // Column widths
        $colsXml = '';
        if (!empty($colWidths)) {
            $colsXml .= '<cols>';
            ksort($colWidths);
            foreach ($colWidths as $colIdx => $width) {
                $colNum = (int)$colIdx + 1;
                $w = max(4.0, (float)$width);
                $colsXml .= '<col min="' . $colNum . '" max="' . $colNum . '" width="' . $w . '" customWidth="1"/>';
            }
            $colsXml .= '</cols>';
        }

        // SheetData
        $sheetDataXml = '<sheetData>';
        $maxRow = count($rows);
        for ($r = 0; $r < $maxRow; $r++) {
            $rowNum = $r + 1;
            $rowCells = $rows[$r] ?? [];
            $htAttr = '';
            if (isset($rowHeights[$rowNum])) {
                $htAttr = ' ht="' . (float)$rowHeights[$rowNum] . '" customHeight="1"';
            }
            $sheetDataXml .= '<row r="' . $rowNum . '"' . $htAttr . '>';

            foreach ($rowCells as $cIdx => $cell) {
                if ($cell === null) {
                    continue;
                }
                if (!is_array($cell)) {
                    $cell = is_int($cell) || is_float($cell)
                        ? self::numberCell($cell)
                        : self::stringCell((string)$cell);
                }

                $colLetter = self::colIndexToLetter((int)$cIdx);
                $cellRef = $colLetter . $rowNum;
                $style = (int)($cell['style'] ?? self::STYLE_DEFAULT);
                $type = $cell['type'] ?? 'string';
                $value = $cell['value'] ?? '';

                if ($type === 'number' && is_numeric($value)) {
                    $numVal = is_int($value) ? (string)$value : rtrim(rtrim(sprintf('%.6F', (float)$value), '0'), '.');
                    if ($numVal === '' || $numVal === '-0') {
                        $numVal = '0';
                    }
                    $sheetDataXml .= '<c r="' . $cellRef . '" s="' . $style . '"><v>' . $numVal . '</v></c>';
                } else {
                    $ssIdx = $this->internSharedString((string)$value);
                    $sheetDataXml .= '<c r="' . $cellRef . '" s="' . $style . '" t="s"><v>' . $ssIdx . '</v></c>';
                }
            }

            $sheetDataXml .= '</row>';
        }
        $sheetDataXml .= '</sheetData>';

        $autoFilterXml = '';
        if (is_string($autoFilter) && $autoFilter !== '') {
            $autoFilterXml = '<autoFilter ref="' . $this->escapeXml($autoFilter) . '"/>';
        }

        $mergeCellsXml = '';
        if (!empty($merges)) {
            $mergeCellsXml .= '<mergeCells count="' . count($merges) . '">';
            foreach ($merges as $ref) {
                $mergeCellsXml .= '<mergeCell ref="' . $this->escapeXml($ref) . '"/>';
            }
            $mergeCellsXml .= '</mergeCells>';
        }

        $orientation = $landscape ? 'landscape' : 'portrait';
        $fitAttrs = $fitToWidth ? ' fitToWidth="1" fitToHeight="0"' : '';
        $pageXml = '<pageMargins left="0.4" right="0.4" top="0.5" bottom="0.5" header="0.3" footer="0.3"/>'
            . '<pageSetup paperSize="9" orientation="' . $orientation . '"' . $fitAttrs . '/>';

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" '
            . 'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . $sheetPrXml
            . $sheetViewsXml
            . '<sheetFormatPr defaultRowHeight="20"/>'
            . $colsXml
            . $sheetDataXml
            . $autoFilterXml
            . $mergeCellsXml
            . $pageXml
            . '</worksheet>';
    }
}
