<?php
/**
 * Shared ZIP / .xlsx reader for tests (SHEETS_PLAN task 2). No test-runner
 * dependency: used by tests/unit/XlsxTest.php and tests/browser/read_xlsx.php.
 *
 * Walks the central directory, checks each local header against it, inflates
 * (raw deflate via gzinflate) or copies (STORE), and verifies size and CRC-32.
 * Any mismatch throws RuntimeException. Returns ['path/in/zip' => bytes].
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

if (!function_exists('bn_zip_read')) {
    function bn_zip_read(string $bytes): array
    {
        $len = strlen($bytes);
        if ($len < 22) {
            throw new RuntimeException('zip: too short');
        }
        // EOCD: scan back over at most a 65535-byte comment.
        $eocd = -1;
        for ($p = $len - 22, $min = max(0, $len - 22 - 65535); $p >= $min; $p--) {
            if (substr($bytes, $p, 4) === "PK\x05\x06") {
                $eocd = $p;
                break;
            }
        }
        if ($eocd < 0) {
            throw new RuntimeException('zip: end of central directory not found');
        }
        $e = unpack('Vsig/vdisk/vcdDisk/vdiskEntries/ventries/VcdSize/VcdOffset/vcommentLen', substr($bytes, $eocd, 22));
        if ($e['disk'] !== 0 || $e['cdDisk'] !== 0 || $e['diskEntries'] !== $e['entries']) {
            throw new RuntimeException('zip: multi-disk archives are not supported');
        }
        if ($e['cdOffset'] + $e['cdSize'] > $eocd) {
            throw new RuntimeException('zip: central directory out of range');
        }

        $parts = [];
        $p = $e['cdOffset'];
        for ($n = 0; $n < $e['entries']; $n++) {
            if (substr($bytes, $p, 4) !== "PK\x01\x02") {
                throw new RuntimeException('zip: bad central directory entry ' . $n);
            }
            $c = unpack('Vsig/vmade/vneed/vflags/vmethod/vtime/vdate/Vcrc/Vcsize/Vsize/vnameLen/vextraLen/vcommentLen/vdisk/vint/Vext/Voffset',
                substr($bytes, $p, 46));
            $name = substr($bytes, $p + 46, $c['nameLen']);
            $p += 46 + $c['nameLen'] + $c['extraLen'] + $c['commentLen'];

            if (isset($parts[$name])) {
                throw new RuntimeException('zip: duplicate part ' . $name);
            }
            if ($c['method'] !== 0 && $c['method'] !== 8) {
                throw new RuntimeException('zip: unsupported method ' . $c['method'] . ' for ' . $name);
            }
            if (($c['flags'] & 0x0001) !== 0) {
                throw new RuntimeException('zip: encrypted part ' . $name);
            }

            $lo = $c['offset'];
            if (substr($bytes, $lo, 4) !== "PK\x03\x04") {
                throw new RuntimeException('zip: bad local header for ' . $name);
            }
            $l = unpack('Vsig/vneed/vflags/vmethod/vtime/vdate/Vcrc/Vcsize/Vsize/vnameLen/vextraLen', substr($bytes, $lo, 30));
            if (substr($bytes, $lo + 30, $l['nameLen']) !== $name || $l['method'] !== $c['method']) {
                throw new RuntimeException('zip: local header does not match central directory for ' . $name);
            }
            if (($l['flags'] & 0x0008) === 0
                && ($l['crc'] !== $c['crc'] || $l['csize'] !== $c['csize'] || $l['size'] !== $c['size'])) {
                throw new RuntimeException('zip: local sizes/crc do not match central directory for ' . $name);
            }
            $start = $lo + 30 + $l['nameLen'] + $l['extraLen'];
            if ($start + $c['csize'] > $len) {
                throw new RuntimeException('zip: data out of range for ' . $name);
            }
            $raw = substr($bytes, $start, $c['csize']);
            if ($c['method'] === 8) {
                $data = @gzinflate($raw);
                if ($data === false) {
                    throw new RuntimeException('zip: inflate failed for ' . $name);
                }
            } else {
                $data = $raw;
            }
            if (strlen($data) !== $c['size']) {
                throw new RuntimeException('zip: size mismatch for ' . $name);
            }
            if (crc32($data) !== $c['crc']) {
                throw new RuntimeException('zip: crc mismatch for ' . $name);
            }
            $parts[$name] = $data;
        }
        return $parts;
    }
}

if (!function_exists('bn_zip_read_file')) {
    function bn_zip_read_file(string $path): array
    {
        $bytes = @file_get_contents($path);
        if ($bytes === false) {
            throw new RuntimeException('zip: cannot read ' . $path);
        }
        return bn_zip_read($bytes);
    }
}
