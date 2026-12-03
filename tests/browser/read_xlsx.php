<?php
/**
 * Reads a downloaded .xlsx for the browser pass: php tests/browser/read_xlsx.php <file.xlsx>
 * Prints JSON {sheets:[{name, rows, headers, members, uids}]}: rows = data rows (header row excluded),
 * members = distinct values of the "Member" / "Name" column, uids = distinct values of the "Member ID" column.
 * Pure file read, no database, no network.
 */
require __DIR__ . '/../lib/xlsx_reader.php';

$path = (string) ($argv[1] ?? '');
if ($path === '' || !is_file($path)) {
    fwrite(STDERR, "usage: php read_xlsx.php <file.xlsx>\n");
    exit(2);
}

/** Cell text: inline string, else the <v> value. */
function rx_cell_text(DOMElement $cell): string
{
    if ($cell->getAttribute('t') === 'inlineStr') {
        $text = '';
        foreach ($cell->getElementsByTagName('t') as $t) {
            $text .= $t->textContent;
        }
        return $text;
    }
    $v = $cell->getElementsByTagName('v');
    return $v->length > 0 ? $v->item(0)->textContent : '';
}

try {
    $parts = bn_zip_read_file($path);
    $wb = new DOMDocument();
    $wb->loadXML((string) ($parts['xl/workbook.xml'] ?? ''));
    $names = [];
    foreach ($wb->getElementsByTagName('sheet') as $s) {
        $names[] = $s->getAttribute('name');
    }

    $sheets = [];
    foreach ($names as $i => $name) {
        $doc = new DOMDocument();
        $doc->loadXML((string) ($parts['xl/worksheets/sheet' . ($i + 1) . '.xml'] ?? ''));
        $rows = [];
        foreach ($doc->getElementsByTagName('row') as $row) {
            $cells = [];
            foreach ($row->getElementsByTagName('c') as $cell) {
                $cells[preg_replace('/\d+$/', '', $cell->getAttribute('r'))] = rx_cell_text($cell);
            }
            $rows[] = $cells;
        }
        $header = array_shift($rows) ?? [];
        $members = [];
        $uids = [];
        foreach ($header as $col => $h) {
            foreach ($rows as $r) {
                $val = trim((string) ($r[$col] ?? ''));
                if ($val === '') {
                    continue;
                }
                if ($h === 'Member' || $h === 'Name') {
                    $members[$val] = true;
                } elseif ($h === 'Member ID') {
                    $uids[$val] = true;
                }
            }
        }
        $sheets[] = [
            'name' => $name,
            'rows' => count($rows),
            'headers' => array_values($header),
            'members' => array_keys($members),
            'uids' => array_keys($uids),
        ];
    }
    echo json_encode(['sheets' => $sheets], JSON_UNESCAPED_SLASHES), "\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'read_xlsx failed: ' . $e->getMessage() . "\n");
    exit(1);
}
