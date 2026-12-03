<?php
/**
 * Dependency-free .xlsx writer (SHEETS_PLAN D11).
 *
 * Money figures land in files people do their accounts from, so:
 *   - money cells take an INT count of minor units and are written with
 *     money_from_minor(), never /100 and never a float;
 *   - every string is an inline string, never a formula element, so formula
 *     injection ("=HYPERLINK(...)") cannot happen in xlsx;
 *   - XML-invalid control characters are stripped and invalid UTF-8 is replaced;
 *   - dates are Excel serials computed from integer day counts (no time zone);
 *   - a row must line up exactly with its columns, or the build throws, so an
 *     amount can never land under the wrong header.
 *
 * The ZIP container is STORE by default; raw deflate (gzdeflate) is used only
 * when asked for AND the function exists. No zip64: > 65535 parts or > 4 GB throws.
 */

require_once __DIR__ . '/money.php';

if (!function_exists('bn_zip_build')) {
    /**
     * Build a ZIP archive from ['path/in/zip' => bytes, ...] (order kept).
     * STORE unless $deflate is true and gzdeflate() exists (raw deflate, method 8).
     * Fixed DOS time/date (1980-01-01 00:00) so the output is deterministic.
     */
    function bn_zip_build(array $files, bool $deflate = false): string
    {
        if (count($files) > 65535) {
            throw new InvalidArgumentException('bn_zip_build: more than 65535 files');
        }
        $useDeflate = $deflate && function_exists('gzdeflate');
        $dosTime = 0;
        $dosDate = 0x0021; // 1980-01-01
        $out = '';
        $central = '';
        $count = 0;

        foreach ($files as $name => $data) {
            $name = (string) $name;
            $data = (string) $data;
            if ($name === '' || $name[0] === '/' || strpos($name, '\\') !== false || strlen($name) > 65535) {
                throw new InvalidArgumentException('bn_zip_build: bad file name');
            }
            $crc = crc32($data);
            $size = strlen($data);
            $method = 0;
            $body = $data;
            if ($useDeflate) {
                $packed = gzdeflate($data, 6);
                if ($packed === false) {
                    throw new RuntimeException('bn_zip_build: deflate failed');
                }
                $method = 8;
                $body = $packed;
            }
            $csize = strlen($body);
            $offset = strlen($out);
            if ($size > 0xFFFFFFFF || $csize > 0xFFFFFFFF || $offset > 0xFFFFFFFF) {
                throw new InvalidArgumentException('bn_zip_build: archive too large (no zip64)');
            }

            $out .= pack('VvvvvvVVVvv', 0x04034b50, 20, 0, $method, $dosTime, $dosDate, $crc, $csize, $size, strlen($name), 0)
                . $name . $body;
            $central .= pack('VvvvvvvVVVvvvvvVV', 0x02014b50, 20, 20, 0, $method, $dosTime, $dosDate, $crc, $csize, $size,
                strlen($name), 0, 0, 0, 0, 0, $offset) . $name;
            $count++;
        }

        $cdOffset = strlen($out);
        $cdSize = strlen($central);
        if ($cdOffset > 0xFFFFFFFF || $cdSize > 0xFFFFFFFF) {
            throw new InvalidArgumentException('bn_zip_build: archive too large (no zip64)');
        }

        return $out . $central . pack('VvvvvVVv', 0x06054b50, 0, 0, $count, $count, $cdSize, $cdOffset, 0);
    }
}

if (!function_exists('bn_xlsx_clean_text')) {
    /**
     * Valid UTF-8 with every XML-invalid character removed (NOT escaped).
     * Invalid UTF-8 byte sequences become U+FFFD.
     */
    function bn_xlsx_clean_text(string $s): string
    {
        if (preg_match('//u', $s) !== 1) {
            $s = htmlspecialchars_decode(
                htmlspecialchars($s, ENT_XML1 | ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8'),
                ENT_XML1 | ENT_NOQUOTES
            );
        }
        $clean = preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $s);
        if ($clean === null) {
            throw new RuntimeException('bn_xlsx_clean_text: text could not be cleaned');
        }
        return $clean;
    }
}

if (!function_exists('bn_xlsx_esc')) {
    /** Clean and XML-escape a string for element text or an attribute value. */
    function bn_xlsx_esc(string $s): string
    {
        return htmlspecialchars(bn_xlsx_clean_text($s), ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}

if (!function_exists('bn_xlsx_col_letter')) {
    /** 0 -> A, 25 -> Z, 26 -> AA ... (max 16384 columns). */
    function bn_xlsx_col_letter(int $index): string
    {
        if ($index < 0 || $index > 16383) {
            throw new InvalidArgumentException('bn_xlsx_col_letter: column out of range');
        }
        $s = '';
        $n = $index + 1;
        while ($n > 0) {
            $r = ($n - 1) % 26;
            $s = chr(65 + $r) . $s;
            $n = intdiv($n - 1, 26);
        }
        return $s;
    }
}

if (!function_exists('bn_xlsx_days_from_civil')) {
    /** Whole days from 1970-01-01 to y-m-d (proleptic Gregorian, integers only). */
    function bn_xlsx_days_from_civil(int $y, int $m, int $d): int
    {
        $y -= $m <= 2 ? 1 : 0;
        $era = intdiv($y >= 0 ? $y : $y - 399, 400);
        $yoe = $y - $era * 400;
        $doy = intdiv(153 * ($m + ($m > 2 ? -3 : 9)) + 2, 5) + $d - 1;
        $doe = $yoe * 365 + intdiv($yoe, 4) - intdiv($yoe, 100) + $doy;
        return $era * 146097 + $doe - 719468;
    }
}

if (!function_exists('bn_xlsx_date_serial')) {
    /**
     * 'Y-m-d' -> Excel serial day (1900 system). 1970-01-01 = 25569.
     * Dates before 1900-03-01 are refused (Excel's 1900 leap-year bug).
     */
    function bn_xlsx_date_serial(string $ymd): int
    {
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $ymd, $m)
            || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            throw new InvalidArgumentException('xlsx: invalid date ' . json_encode($ymd));
        }
        $serial = bn_xlsx_days_from_civil((int) $m[1], (int) $m[2], (int) $m[3]) + 25569;
        if ($serial < 61) {
            throw new InvalidArgumentException('xlsx: date before 1900-03-01');
        }
        return $serial;
    }
}

if (!function_exists('bn_xlsx_datetime_serial')) {
    /**
     * 'Y-m-d H:i[:s]' (or with a 'T') -> Excel serial as an exact decimal string,
     * e.g. '46359.5'. Wall-clock value as given; no time-zone conversion.
     */
    function bn_xlsx_datetime_serial(string $value): string
    {
        if (!preg_match('/^(\d{4}-\d{2}-\d{2})[ T](\d{2}):(\d{2})(?::(\d{2}))?$/', $value, $m)) {
            throw new InvalidArgumentException('xlsx: invalid datetime ' . json_encode($value));
        }
        $h = (int) $m[2];
        $i = (int) $m[3];
        $s = isset($m[4]) && $m[4] !== '' ? (int) $m[4] : 0;
        if ($h > 23 || $i > 59 || $s > 59) {
            throw new InvalidArgumentException('xlsx: invalid datetime ' . json_encode($value));
        }
        $day = bn_xlsx_date_serial($m[1]);
        $secs = $h * 3600 + $i * 60 + $s;
        if ($secs === 0) {
            return (string) $day;
        }
        // Fraction of a day to 10 decimals, rounded half-up, integers only.
        $frac = intdiv($secs * 10000000000 + 43200, 86400);
        $fracStr = rtrim(str_pad((string) $frac, 10, '0', STR_PAD_LEFT), '0');
        return $day . '.' . $fracStr;
    }
}

if (!function_exists('bn_xlsx_sheet_names')) {
    /**
     * Excel-safe, unique (case-insensitive) sheet names: []:*?/\ replaced with
     * '_', control characters stripped, no leading/trailing apostrophe, max 31
     * characters, never empty, never the reserved name "History".
     *
     * @param string[] $names
     * @return string[]
     */
    function bn_xlsx_sheet_names(array $names): array
    {
        $cut = static function (string $s, int $max): string {
            preg_match_all('/./us', $s, $chars);
            return implode('', array_slice($chars[0], 0, $max));
        };
        $out = [];
        $seen = [];
        $n = 0;
        foreach ($names as $raw) {
            $n++;
            $name = bn_xlsx_clean_text((string) $raw);
            $name = preg_replace('/[\x{0}-\x{1F}\x{7F}]/u', '', $name);
            $name = str_replace(['[', ']', ':', '*', '?', '/', '\\'], '_', $name);
            $name = trim($cut($name, 31));
            $name = trim($name, "'");
            if ($name === '') {
                $name = 'Sheet' . $n;
            }
            if (strcasecmp($name, 'History') === 0) {
                $name = $name . '_';
            }
            $base = $name;
            $k = 1;
            while (isset($seen[strtolower($name)])) {
                $k++;
                $suffix = ' (' . $k . ')';
                $name = rtrim($cut($base, 31 - strlen($suffix)), " '") . $suffix;
            }
            $seen[strtolower($name)] = true;
            $out[] = $name;
        }
        return $out;
    }
}

if (!function_exists('xlsx_build')) {
    /**
     * Build an .xlsx workbook.
     *
     * $sheets = [[
     *   'name'    => 'Contributions',
     *   'columns' => [['header' => 'Member', 'type' => 'text|money|date|datetime|int', 'width' => 20], ...],
     *   'rows'    => [[...one value per column, in column order...], ...],
     *   'totals'  => [...one value per column...] (optional),
     * ], ...]
     *
     * Values: text -> any scalar (inline string); money -> int minor units;
     * int -> int; date -> 'Y-m-d'; datetime -> 'Y-m-d H:i[:s]'. null = empty cell.
     * Totals: money/int columns follow their type; other columns are written as
     * bold text (e.g. a "Total" label). The writer never computes a total and
     * never writes a formula; totals come from the caller (summed in minor units).
     * Row 1 (headers) is frozen; autoFilter covers the header + data rows only.
     */
    function xlsx_build(array $sheets, bool $deflate = false): string
    {
        if ($sheets === []) {
            throw new InvalidArgumentException('xlsx_build: at least one sheet is required');
        }
        $sheets = array_values($sheets);
        $names = bn_xlsx_sheet_names(array_map(static fn ($s) => (string) ($s['name'] ?? ''), $sheets));

        // cellXfs indexes (see styles.xml below).
        $style = ['text' => 0, 'money' => 2, 'date' => 3, 'datetime' => 4, 'int' => 5];
        $boldStyle = ['text' => 1, 'money' => 6, 'date' => 1, 'datetime' => 1, 'int' => 7];

        $nl = "\n";
        $files = [];
        $sheetEntries = '';
        $definedNames = '';
        $relEntries = '';
        $ctOverrides = '';

        foreach ($sheets as $i => $sheet) {
            $columns = $sheet['columns'] ?? null;
            if (!is_array($columns) || $columns === [] || !array_is_list($columns)) {
                throw new InvalidArgumentException('xlsx_build: sheet ' . ($i + 1) . ' needs a list of columns');
            }
            $ncol = count($columns);
            if ($ncol > 16384) {
                throw new InvalidArgumentException('xlsx_build: too many columns');
            }
            $types = [];
            $colsXml = '';
            $headerXml = '';
            foreach ($columns as $c => $col) {
                $type = $col['type'] ?? 'text';
                if (!isset($style[$type])) {
                    throw new InvalidArgumentException('xlsx_build: unknown column type ' . json_encode($type));
                }
                $types[$c] = $type;
                $width = $col['width'] ?? null;
                if ($width !== null) {
                    if (!is_int($width) || $width < 1 || $width > 255) {
                        throw new InvalidArgumentException('xlsx_build: width must be an int 1-255');
                    }
                    $colsXml .= '<col min="' . ($c + 1) . '" max="' . ($c + 1) . '" width="' . $width . '" customWidth="1"/>';
                }
                $headerXml .= '<c r="' . bn_xlsx_col_letter($c) . '1" t="inlineStr" s="1"><is><t xml:space="preserve">'
                    . bn_xlsx_esc((string) ($col['header'] ?? '')) . '</t></is></c>';
            }
            if ($colsXml === '') {
                // <cols> may not be empty: give every column the default width.
                $colsXml = '<col min="1" max="' . $ncol . '" width="12" customWidth="1"/>';
            }

            $rows = $sheet['rows'] ?? [];
            if (!is_array($rows) || !array_is_list($rows)) {
                throw new InvalidArgumentException('xlsx_build: rows must be a list');
            }
            $totals = $sheet['totals'] ?? null;
            $lastRow = 1 + count($rows) + ($totals !== null ? 1 : 0);
            if ($lastRow > 1048576) {
                throw new InvalidArgumentException('xlsx_build: too many rows');
            }

            $cellXml = static function (int $c, int $r, $value, string $type, int $s): string {
                $ref = bn_xlsx_col_letter($c) . $r;
                if ($value === null) {
                    return '';
                }
                switch ($type) {
                    case 'money':
                        if (!is_int($value)) {
                            throw new InvalidArgumentException("xlsx_build: money at {$ref} must be int minor units");
                        }
                        return '<c r="' . $ref . '" s="' . $s . '"><v>' . money_from_minor($value) . '</v></c>';
                    case 'int':
                        if (!is_int($value)) {
                            throw new InvalidArgumentException("xlsx_build: int at {$ref} must be an int");
                        }
                        return '<c r="' . $ref . '" s="' . $s . '"><v>' . $value . '</v></c>';
                    case 'date':
                        if (!is_string($value)) {
                            throw new InvalidArgumentException("xlsx_build: date at {$ref} must be a Y-m-d string");
                        }
                        return '<c r="' . $ref . '" s="' . $s . '"><v>' . bn_xlsx_date_serial($value) . '</v></c>';
                    case 'datetime':
                        if (!is_string($value)) {
                            throw new InvalidArgumentException("xlsx_build: datetime at {$ref} must be a string");
                        }
                        return '<c r="' . $ref . '" s="' . $s . '"><v>' . bn_xlsx_datetime_serial($value) . '</v></c>';
                    default:
                        if (!is_scalar($value)) {
                            throw new InvalidArgumentException("xlsx_build: text at {$ref} must be a scalar");
                        }
                        if (is_bool($value)) {
                            $value = $value ? 'TRUE' : 'FALSE';
                        }
                        return '<c r="' . $ref . '" t="inlineStr" s="' . $s . '"><is><t xml:space="preserve">'
                            . bn_xlsx_esc((string) $value) . '</t></is></c>';
                }
            };

            $data = '<row r="1">' . $headerXml . '</row>';
            $r = 1;
            foreach ($rows as $row) {
                $r++;
                if (!is_array($row) || !array_is_list($row) || count($row) !== $ncol) {
                    throw new InvalidArgumentException("xlsx_build: row {$r} must be a list of exactly {$ncol} values");
                }
                $data .= '<row r="' . $r . '">';
                foreach ($row as $c => $value) {
                    $data .= $cellXml($c, $r, $value, $types[$c], $style[$types[$c]]);
                }
                $data .= '</row>';
            }
            $lastDataRow = $r;
            if ($totals !== null) {
                if (!is_array($totals) || !array_is_list($totals) || count($totals) !== $ncol) {
                    throw new InvalidArgumentException("xlsx_build: totals must be a list of exactly {$ncol} values");
                }
                $r++;
                $data .= '<row r="' . $r . '">';
                foreach ($totals as $c => $value) {
                    $t = in_array($types[$c], ['money', 'int'], true) ? $types[$c] : 'text';
                    $data .= $cellXml($c, $r, $value, $t, $boldStyle[$t]);
                }
                $data .= '</row>';
            }

            $lastCol = bn_xlsx_col_letter($ncol - 1);
            $filterRef = 'A1:' . $lastCol . $lastDataRow;
            $n = $i + 1;

            $files['xl/worksheets/sheet' . $n . '.xml'] = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . $nl
                . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"'
                . ' xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
                . '<sheetViews><sheetView' . ($i === 0 ? ' tabSelected="1"' : '') . ' workbookViewId="0">'
                . '<pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/>'
                . '<selection pane="bottomLeft" activeCell="A2" sqref="A2"/>'
                . '</sheetView></sheetViews>'
                . '<cols>' . $colsXml . '</cols>'
                . '<sheetData>' . $data . '</sheetData>'
                . '<autoFilter ref="' . $filterRef . '"/>'
                . '</worksheet>';

            $quoted = "'" . str_replace("'", "''", $names[$i]) . "'";
            $sheetEntries .= '<sheet name="' . bn_xlsx_esc($names[$i]) . '" sheetId="' . $n . '" r:id="rId' . $n . '"/>';
            $definedNames .= '<definedName name="_xlnm._FilterDatabase" localSheetId="' . $i . '" hidden="1">'
                . bn_xlsx_esc($quoted . '!$A$1:$' . $lastCol . '$' . $lastDataRow) . '</definedName>';
            $relEntries .= '<Relationship Id="rId' . $n . '"'
                . ' Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet"'
                . ' Target="worksheets/sheet' . $n . '.xml"/>';
            $ctOverrides .= '<Override PartName="/xl/worksheets/sheet' . $n . '.xml"'
                . ' ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
        }

        $count = count($sheets);
        $head = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . $nl;

        $parts = [];
        $parts['[Content_Types].xml'] = $head
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
            . $ctOverrides
            . '</Types>';
        $parts['_rels/.rels'] = $head
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            . '</Relationships>';
        $parts['xl/workbook.xml'] = $head
            . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"'
            . ' xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<bookViews><workbookView/></bookViews>'
            . '<sheets>' . $sheetEntries . '</sheets>'
            . '<definedNames>' . $definedNames . '</definedNames>'
            . '</workbook>';
        $parts['xl/_rels/workbook.xml.rels'] = $head
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . $relEntries
            . '<Relationship Id="rId' . ($count + 1) . '"'
            . ' Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
            . '</Relationships>';
        // cellXfs: 0 text, 1 bold text, 2 money, 3 date, 4 datetime, 5 int, 6 bold money, 7 bold int.
        $parts['xl/styles.xml'] = $head
            . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<numFmts count="2">'
            . '<numFmt numFmtId="164" formatCode="yyyy-mm-dd"/>'
            . '<numFmt numFmtId="165" formatCode="yyyy-mm-dd hh:mm"/>'
            . '</numFmts>'
            . '<fonts count="2">'
            . '<font><sz val="11"/><name val="Calibri"/><family val="2"/></font>'
            . '<font><b/><sz val="11"/><name val="Calibri"/><family val="2"/></font>'
            . '</fonts>'
            . '<fills count="2"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill></fills>'
            . '<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
            . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            . '<cellXfs count="8">'
            . '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
            . '<xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"/>'
            . '<xf numFmtId="4" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>'
            . '<xf numFmtId="164" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>'
            . '<xf numFmtId="165" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>'
            . '<xf numFmtId="1" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>'
            . '<xf numFmtId="4" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1" applyNumberFormat="1"/>'
            . '<xf numFmtId="1" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1" applyNumberFormat="1"/>'
            . '</cellXfs>'
            . '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>'
            . '</styleSheet>';

        return bn_zip_build($parts + $files, $deflate);
    }
}
