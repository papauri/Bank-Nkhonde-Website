<?php
/**
 * SHEETS_PLAN task 2 / D11: the dependency-free .xlsx writer (api/lib/xlsx.php)
 * read back through the shared reader (tests/lib/xlsx_reader.php).
 * Pure: no database. Money is compared as exact strings. Also writes
 * tests/out/sample.xlsx so a person can open it in Excel.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require_once BN_TEST_ROOT . '/api/lib/xlsx.php';
require_once BN_TEST_DIR . '/lib/xlsx_reader.php';

/** Assert $xml is well-formed via XMLReader (libxml errors are the proof). */
function bn_xlsx_assert_wellformed(string $xml, string $label): void
{
    $prev = libxml_use_internal_errors(true);
    libxml_clear_errors();
    $r = new XMLReader();
    $opened = $r->XML($xml);
    if ($opened) {
        while ($r->read()) {
        }
        $r->close();
    }
    $errors = libxml_get_errors();
    libxml_clear_errors();
    libxml_use_internal_errors($prev);
    $msg = $errors === [] ? '' : trim($errors[0]->message);
    bn_assert_true($opened && $errors === [], $label . ' is well-formed' . ($msg !== '' ? ' (' . $msg . ')' : ''));
}

/** One-sheet workbook from columns/rows (+ totals), returned as parts. */
function bn_xlsx_one(array $columns, array $rows, ?array $totals = null, string $name = 'Data'): array
{
    $sheet = ['name' => $name, 'columns' => $columns, 'rows' => $rows];
    if ($totals !== null) {
        $sheet['totals'] = $totals;
    }
    return bn_zip_read(xlsx_build([$sheet]));
}

/** Sheet spec exercising every type, totals, nulls, Unicode, > 26 columns. */
function bn_xlsx_sample_sheets(): array
{
    $wide = [];
    for ($i = 0; $i < 28; $i++) {
        $wide[] = ['header' => 'Col ' . ($i + 1), 'type' => 'int', 'width' => 8];
    }
    return [
        [
            'name' => 'Contributions',
            'columns' => [
                ['header' => 'Member', 'type' => 'text', 'width' => 24],
                ['header' => 'Amount', 'type' => 'money', 'width' => 14],
                ['header' => 'Due date', 'type' => 'date', 'width' => 12],
                ['header' => 'Recorded at', 'type' => 'datetime', 'width' => 18],
                ['header' => 'Month', 'type' => 'int', 'width' => 8],
                ['header' => 'Note', 'type' => 'text', 'width' => 30],
            ],
            'rows' => [
                ['Chikondi Banda', 123450, '2026-12-03', '2026-12-03 12:00:00', 12, '=HYPERLINK("http://x","click")'],
                ['Thoko Phiri', -150, '2024-02-29', '2026-01-01 08:30', 1, "Ctrl\x01chars\x0B gone"],
                ['Kondwani Mwale', 0, null, null, null, 'Malawi kwacha MK - é ü 漢字'],
                ['Bad bytes', 5, '1970-01-01', '1970-01-01 00:00:00', 3, "x\xC3\x28y"],
            ],
            'totals' => ['Total', 123305, null, null, 16, null],
        ],
        ['name' => 'A long sheet name: over thirty-one chars!', 'columns' => $wide, 'rows' => [range(1, 28)]],
        ['name' => 'Empty', 'columns' => [['header' => 'Nothing yet', 'type' => 'text', 'width' => 20]], 'rows' => []],
    ];
}

bn_test('xlsx_required_parts_present_and_every_part_wellformed', function () {
    $parts = bn_zip_read(xlsx_build(bn_xlsx_sample_sheets()));
    foreach (['[Content_Types].xml', '_rels/.rels', 'xl/workbook.xml', 'xl/_rels/workbook.xml.rels', 'xl/styles.xml',
        'xl/worksheets/sheet1.xml', 'xl/worksheets/sheet2.xml', 'xl/worksheets/sheet3.xml'] as $need) {
        bn_assert_true(isset($parts[$need]), $need . ' present');
    }
    bn_assert_same('[Content_Types].xml', array_key_first($parts), 'content types is the first part');
    foreach ($parts as $name => $xml) {
        bn_xlsx_assert_wellformed($xml, $name);
    }
    bn_assert_true(!isset($parts['xl/sharedStrings.xml']), 'no shared strings part (inline strings only)');
});

bn_test('xlsx_date_2026_12_03_is_serial_46359', function () {
    bn_assert_same(46359, bn_xlsx_date_serial('2026-12-03'), '2026-12-03');
    bn_assert_same(25569, bn_xlsx_date_serial('1970-01-01'), '1970-01-01');
    bn_assert_same(45351, bn_xlsx_date_serial('2024-02-29'), 'leap day 2024-02-29');
    bn_assert_same(61, bn_xlsx_date_serial('1900-03-01'), '1900-03-01');
    bn_assert_same('46359.5', bn_xlsx_datetime_serial('2026-12-03 12:00:00'), 'noon');
    bn_assert_same('46359', bn_xlsx_datetime_serial('2026-12-03 00:00'), 'midnight');
    bn_assert_same('46023.3541666667', bn_xlsx_datetime_serial('2026-01-01 08:30'), '08:30 rounds half-up');
    foreach (['2026-02-29', '2026-13-01', '03/12/2026', '1900-02-28', '0000-00-00', ''] as $bad) {
        bn_assert_throws(InvalidArgumentException::class, fn () => bn_xlsx_date_serial($bad), "date '{$bad}'");
    }
    bn_assert_throws(InvalidArgumentException::class, fn () => bn_xlsx_datetime_serial('2026-12-03 24:00'), 'hour 24');

    $parts = bn_xlsx_one([['header' => 'D', 'type' => 'date']], [['2026-12-03']]);
    bn_assert_true(strpos($parts['xl/worksheets/sheet1.xml'], '<c r="A2" s="3"><v>46359</v></c>') !== false,
        'date cell holds serial 46359 with the yyyy-mm-dd style');
});

bn_test('xlsx_money_123450_minor_is_v_1234_50', function () {
    $cols = [['header' => 'Amount', 'type' => 'money']];
    $xml = bn_xlsx_one($cols, [[123450], [-150], [0], [5], [null]])['xl/worksheets/sheet1.xml'];
    bn_assert_true(strpos($xml, '<c r="A2" s="2"><v>1234.50</v></c>') !== false, '123450 -> <v>1234.50</v>');
    bn_assert_true(strpos($xml, '<v>-1.50</v>') !== false, '-150 -> -1.50');
    bn_assert_true(strpos($xml, '<c r="A4" s="2"><v>0.00</v></c>') !== false, '0 -> 0.00');
    bn_assert_true(strpos($xml, '<v>0.05</v>') !== false, '5 -> 0.05');
    bn_assert_true(strpos($xml, '<row r="6"></row>') !== false, 'null money is an empty cell');

    foreach ([1234.5, '123450', '1234.50', true] as $bad) {
        bn_assert_throws(InvalidArgumentException::class, fn () => xlsx_build([['name' => 'M', 'columns' => $cols, 'rows' => [[$bad]]]]),
            'money value ' . var_export($bad, true));
    }
    $styles = bn_xlsx_one($cols, [])['xl/styles.xml'];
    bn_assert_true(strpos($styles, '<xf numFmtId="4" fontId="0"') !== false, 'money style uses #,##0.00 (built-in 4)');
    bn_assert_true(strpos($styles, 'formatCode="yyyy-mm-dd"') !== false && strpos($styles, 'formatCode="yyyy-mm-dd hh:mm"') !== false,
        'date formats present');
});

bn_test('xlsx_formula_text_stays_inline_string_never_f', function () {
    $parts = bn_zip_read(xlsx_build(bn_xlsx_sample_sheets()));
    $xml = $parts['xl/worksheets/sheet1.xml'];
    bn_assert_true(strpos($xml, '<c r="F2" t="inlineStr" s="0"><is><t xml:space="preserve">=HYPERLINK(&quot;http://x&quot;,&quot;click&quot;)</t></is></c>') !== false,
        '=HYPERLINK stays an inline string');
    foreach ($parts as $name => $part) {
        bn_assert_true(preg_match('/<f[\s>\/]/', $part) !== 1, $name . ' has no <f> element');
    }
});

bn_test('xlsx_control_chars_stripped_and_bad_utf8_replaced', function () {
    $xml = bn_zip_read(xlsx_build(bn_xlsx_sample_sheets()))['xl/worksheets/sheet1.xml'];
    bn_assert_true(strpos($xml, '>Ctrlchars gone<') !== false, 'control chars stripped');
    bn_assert_true(strpos($xml, "x\u{FFFD}(y") !== false, 'invalid UTF-8 byte replaced by U+FFFD');
    bn_assert_true(strpos($xml, 'é ü 漢字') !== false, 'Unicode kept');
});

bn_test('xlsx_sheet_names_cleaned_cut_to_31_and_unique', function () {
    $long = 'Contributions: January to March!'; // 32 chars
    $forty = str_repeat('a', 20) . ':' . str_repeat('b', 19);  // 40 chars with ':'
    $names = bn_xlsx_sheet_names([$forty, 'Loans', 'loans', '[a]*?/\\b', "'quoted'", '', 'History', $forty, $long]);
    bn_assert_same(str_repeat('a', 20) . '_' . str_repeat('b', 10), $names[0], '40-char name with ":" cleaned and cut');
    bn_assert_same(31, strlen($names[0]), 'cut to 31');
    bn_assert_same('Loans', $names[1], 'first Loans kept');
    bn_assert_same('loans (2)', $names[2], 'case-insensitive duplicate made unique');
    bn_assert_same('_a_____b', $names[3], '[]*?/\\ replaced');
    bn_assert_same('quoted', $names[4], 'leading/trailing apostrophes trimmed');
    bn_assert_same('Sheet6', $names[5], 'empty name gets Sheet<n>');
    bn_assert_same('History_', $names[6], 'reserved History avoided');
    bn_assert_same(str_repeat('a', 20) . '_' . str_repeat('b', 6) . ' (2)', $names[7], 'duplicate long name stays <= 31');
    bn_assert_same(31, strlen($names[7]), 'suffixed name is 31');
    bn_assert_same('Contributions_ January to March', $names[8], 'cut to 31 then trimmed');

    $wb = bn_zip_read(xlsx_build(bn_xlsx_sample_sheets()))['xl/workbook.xml'];
    bn_assert_true(strpos($wb, '<sheet name="A long sheet name_ over thirty-" sheetId="2" r:id="rId2"/>') !== false,
        'workbook uses the cleaned name');
    bn_assert_true(strpos($wb, "&apos;A long sheet name_ over thirty-&apos;!\$A\$1:\$AB\$2") !== false, 'filter name points at the cleaned sheet');
});

bn_test('xlsx_worksheet_layout_frozen_row_filter_and_totals', function () {
    $parts = bn_zip_read(xlsx_build(bn_xlsx_sample_sheets()));
    $xml = $parts['xl/worksheets/sheet1.xml'];
    $order = [strpos($xml, '<sheetViews>'), strpos($xml, '<cols>'), strpos($xml, '<sheetData>'), strpos($xml, '<autoFilter ')];
    bn_assert_true(!in_array(false, $order, true) && $order === array_values(array_unique($order)) && $order[0] < $order[1]
        && $order[1] < $order[2] && $order[2] < $order[3], 'child order sheetViews, cols, sheetData, autoFilter');
    bn_assert_true(strpos($xml, '<pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/>') !== false, 'row 1 frozen');
    bn_assert_true(strpos($xml, '<autoFilter ref="A1:F5"/>') !== false, 'filter covers header + 4 data rows, not totals');
    bn_assert_true(strpos($xml, '<c r="A1" t="inlineStr" s="1"><is><t xml:space="preserve">Member</t></is></c>') !== false, 'bold header');
    bn_assert_true(strpos($xml, '<c r="B6" s="6"><v>1233.05</v></c>') !== false, 'totals row money is bold #,##0.00');
    bn_assert_true(strpos($xml, '<c r="E6" s="7"><v>16</v></c>') !== false, 'totals row int is bold');
    bn_assert_true(strpos($xml, '<c r="A6" t="inlineStr" s="1">') !== false, 'totals label is bold text');
    bn_assert_true(strpos($parts['xl/worksheets/sheet2.xml'], '<c r="AB2" s="5"><v>28</v></c>') !== false, 'column 28 is AB');
});

bn_test('xlsx_empty_rows_sheet_is_still_valid', function () {
    $parts = bn_zip_read(xlsx_build(bn_xlsx_sample_sheets()));
    $xml = $parts['xl/worksheets/sheet3.xml'];
    bn_xlsx_assert_wellformed($xml, 'empty sheet');
    bn_assert_true(strpos($xml, '<autoFilter ref="A1:A1"/>') !== false, 'filter is the header row only');
    bn_assert_true(strpos($xml, '<sheetData><row r="1">') !== false && substr_count($xml, '<row ') === 1, 'header row only');
});

bn_test('xlsx_misaligned_rows_and_bad_specs_throw', function () {
    $cols = [['header' => 'A', 'type' => 'text'], ['header' => 'B', 'type' => 'money']];
    $bad = [
        'short row' => [['name' => 'S', 'columns' => $cols, 'rows' => [['x']]]],
        'long row' => [['name' => 'S', 'columns' => $cols, 'rows' => [['x', 1, 2]]]],
        'assoc row' => [['name' => 'S', 'columns' => $cols, 'rows' => [['b' => 1, 'a' => 'x']]]],
        'short totals' => [['name' => 'S', 'columns' => $cols, 'rows' => [], 'totals' => ['Total']]],
        'string money in totals' => [['name' => 'S', 'columns' => $cols, 'rows' => [], 'totals' => ['Total', '10.00']]],
        'no columns' => [['name' => 'S', 'columns' => [], 'rows' => []]],
        'unknown type' => [['name' => 'S', 'columns' => [['header' => 'X', 'type' => 'float']], 'rows' => []]],
        'no sheets' => [],
    ];
    foreach ($bad as $label => $sheets) {
        bn_assert_throws(InvalidArgumentException::class, fn () => xlsx_build($sheets), $label);
    }
});

bn_test('xlsx_zip_store_and_deflate_both_round_trip', function () {
    $files = [
        '[Content_Types].xml' => '<x/>',
        'a/empty.txt' => '',
        'a/bin.dat' => "\x00\x01\xFF\xFEPK\x03\x04" . random_bytes(300),
        'big.txt' => str_repeat("1234.50,Chikondi\n", 5000),
    ];
    $store = bn_zip_build($files);
    bn_assert_same($files, bn_zip_read($store), 'STORE round trip');
    bn_assert_same(0, unpack('v', substr($store, 8, 2))[1], 'STORE uses method 0');
    bn_assert_same($store, bn_zip_build($files), 'deterministic bytes');
    if (!function_exists('gzdeflate')) {
        bn_skip('gzdeflate not available');
    }
    $deflated = bn_zip_build($files, true);
    bn_assert_same($files, bn_zip_read($deflated), 'deflate round trip');
    bn_assert_same(8, unpack('v', substr($deflated, 8, 2))[1], 'deflate uses method 8');
    bn_assert_true(strlen($deflated) < strlen($store), 'deflate is smaller');
    $wb = bn_xlsx_sample_sheets();
    bn_assert_same(bn_zip_read(xlsx_build($wb)), bn_zip_read(xlsx_build($wb, true)), 'xlsx parts identical STORE vs deflate');

    $corrupt = $store;
    $pos = strpos($corrupt, '<x/>');
    $corrupt[$pos + 1] = 'y';
    bn_assert_throws(RuntimeException::class, fn () => bn_zip_read($corrupt), 'crc mismatch detected');
});

bn_test('xlsx_sample_written_to_tests_out', function () {
    $dir = BN_TEST_DIR . '/out';
    if (!is_dir($dir) && !mkdir($dir, 0775, true)) {
        throw new RuntimeException('cannot create tests/out');
    }
    $bytes = xlsx_build(bn_xlsx_sample_sheets());
    $path = $dir . '/sample.xlsx';
    bn_assert_same(strlen($bytes), file_put_contents($path, $bytes), 'sample.xlsx written');
    bn_assert_same(bn_zip_read($bytes), bn_zip_read_file($path), 'sample.xlsx reads back');
});
