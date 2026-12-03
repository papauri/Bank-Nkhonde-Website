<?php
/**
 * Proof-of-payment file storage and validation.
 *
 * These are untrusted files uploaded by members as receipt evidence. They land
 * in a PUBLIC directory (uploads/proofs/) served directly by the web server, so
 * this layer is the ONLY line of defence and treats every input as hostile:
 *
 *   - The stored filename is ALWAYS server-generated random hex plus a whitelisted
 *     extension derived from the SNIFFED mime. No byte of the client-supplied name
 *     ever reaches the filesystem path — path traversal, overwrite, and
 *     double-extension attacks all die at that point.
 *   - The real mime is sniffed with finfo; $_FILES['type'] and the client
 *     extension are advisory only and are never trusted for validation.
 *   - is_uploaded_file + move_uploaded_file only — never fopen/rename/copy on the
 *     tmp path, so a caller cannot smuggle an arbitrary server path through.
 *
 * Privacy of the URL rests on the filename being unguessable (128 bits of
 * randomness); the directory itself is hardened against execution and listing by
 * uploads/proofs/.htaccess.
 */

if (!defined('UPLOAD_MAX_BYTES')) {
    define('UPLOAD_MAX_BYTES', 5 * 1024 * 1024); // 5 MB
}

if (!function_exists('upload_allowed_types')) {
    /**
     * Whitelist: sniffed mime => stored extension. The authority for what may be
     * stored and what extension it gets. Anything not a key here is rejected.
     */
    function upload_allowed_types(): array
    {
        return [
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
            'application/pdf' => 'pdf',
        ];
    }
}

if (!function_exists('upload_proofs_dir')) {
    /**
     * Absolute filesystem path to uploads/proofs/, resolved from this file's
     * location (api/lib/ -> repo root -> uploads/proofs). Created 0755 if absent.
     */
    function upload_proofs_dir(): string
    {
        $dir = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'uploads'
            . DIRECTORY_SEPARATOR . 'proofs';

        if (!is_dir($dir)) {
            if (!mkdir($dir, 0755, true) && !is_dir($dir)) {
                throw new RuntimeException('Upload storage is unavailable.');
            }
        }

        return $dir;
    }
}

if (!function_exists('upload_web_url')) {
    /**
     * Web-accessible URL prefix for uploaded files. This returns a path relative
     * to the domain root, NOT an absolute URL — the scheme/host come from the
     * page itself. When the app is at the domain root this is just "/uploads/
     * proofs/". When it's in a subdirectory (e.g. /bank_nkhonde/) the returned
     * value is "/bank_nkhonde/uploads/proofs/".
     */
    function upload_web_url(): string
    {
        $base = defined('APP_BASE_PATH') ? APP_BASE_PATH : '';
        return $base . '/uploads/proofs/';
    }
}

if (!function_exists('store_proof_upload')) {
    /**
     * Validate and store one $_FILES entry. Returns
     * ['url', 'path', 'fileName', 'fileSize', 'mime'] on success, or throws a
     * RuntimeException with a client-safe message on any failure.
     *
     * @param array $file One entry from $_FILES (e.g. $_FILES['file']).
     */
    function store_proof_upload(array $file): array
    {
        $allowed = upload_allowed_types();

        // 1. A genuine, error-free HTTP upload. is_uploaded_file() defeats any
        //    attempt to pass an arbitrary server path as tmp_name.
        if (!isset($file['error']) || $file['error'] !== UPLOAD_ERR_OK) {
            throw new RuntimeException('File upload failed. Please try again.');
        }
        if (empty($file['tmp_name']) || !is_uploaded_file($file['tmp_name'])) {
            throw new RuntimeException('Invalid upload.');
        }

        // 2. Size bounds. Zero-byte files and oversize files are both rejected.
        $size = isset($file['size']) ? (int) $file['size'] : 0;
        if ($size <= 0) {
            throw new RuntimeException('The file is empty.');
        }
        if ($size > UPLOAD_MAX_BYTES) {
            throw new RuntimeException('The file is too large. Maximum size is 5 MB.');
        }
        // Guard against a spoofed $_FILES['size'] by measuring the real file too.
        $realSize = filesize($file['tmp_name']);
        if ($realSize === false || $realSize <= 0 || $realSize > UPLOAD_MAX_BYTES) {
            throw new RuntimeException('The file is too large. Maximum size is 5 MB.');
        }

        // 3. Sniff the REAL mime. The client's declared type and filename
        //    extension are ignored — a .php renamed to .jpg is caught right here,
        //    because finfo reports its true type (e.g. text/x-php), which is not a
        //    whitelist key.
        // Fail CLOSED if the fileinfo extension is missing: without a real mime
        // sniff we cannot safely accept an upload, so we reject rather than fall
        // back to the (spoofable) client-declared type. (cPanel has fileinfo on
        // by default; this guard turns a fatal into a clean, logged rejection.)
        if (!function_exists('finfo_open')) {
            throw new RuntimeException('File verification is unavailable on the server.');
        }
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        if ($finfo === false) {
            throw new RuntimeException('Could not verify the file.');
        }
        $mime = finfo_file($finfo, $file['tmp_name']);
        finfo_close($finfo);

        if (!is_string($mime) || !isset($allowed[$mime])) {
            throw new RuntimeException('Unsupported file type. Upload a JPG, PNG, WebP, or PDF.');
        }

        // 4. For images, the bytes must actually parse as that image and the
        //    detected image type must agree with the sniffed mime. A text file
        //    that somehow reads as image/png but cannot be decoded is not an image.
        if ($mime !== 'application/pdf') {
            $info = @getimagesize($file['tmp_name']);
            if ($info === false || empty($info['mime']) || $info['mime'] !== $mime) {
                throw new RuntimeException('The image could not be read.');
            }
        }

        // 5. WE generate the name: 128 bits of randomness + a whitelist-derived
        //    extension. No part of the client filename is ever used on disk.
        $ext = $allowed[$mime];
        $storedName = bin2hex(random_bytes(16)) . '.' . $ext;

        // 6. Move into uploads/proofs/ with move_uploaded_file() only.
        $dir = upload_proofs_dir();
        $destination = $dir . DIRECTORY_SEPARATOR . $storedName;

        if (!move_uploaded_file($file['tmp_name'], $destination)) {
            throw new RuntimeException('Could not save the file. Please try again.');
        }

        // Defence in depth: the final realpath MUST be inside the proofs dir.
        $realDir = realpath($dir);
        $realDest = realpath($destination);
        if ($realDir === false || $realDest === false
            || strpos($realDest, $realDir . DIRECTORY_SEPARATOR) !== 0) {
            @unlink($destination);
            throw new RuntimeException('Could not save the file. Please try again.');
        }

        return [
            // 7. Web path is served directly; fs path is for later deletion.
            //    The URL prefix is dynamic — it works at the domain root
            //    AND in a subdirectory (e.g. /bank_nkhonde/uploads/proofs/).
            'url' => upload_web_url() . $storedName,
            'path' => $realDest,
            // Display-only echo of the original name: basename() strips any path,
            // control chars are removed. Never used on disk.
            'fileName' => upload_safe_display_name($file['name'] ?? $storedName),
            'fileSize' => (int) $realSize,
            'mime' => $mime,
        ];
    }
}

if (!function_exists('upload_safe_display_name')) {
    /**
     * Sanitise a client-supplied filename for DISPLAY only: strip any directory
     * component and control characters. The result is never used as a filesystem
     * path — it exists so a member sees "receipt.jpg" rather than random hex.
     */
    function upload_safe_display_name(string $name): string
    {
        $name = basename($name);
        $name = preg_replace('/[\x00-\x1F\x7F]/u', '', $name);
        $name = trim((string) $name);
        if ($name === '') {
            return 'upload';
        }
        if (strlen($name) > 120) {
            $name = substr($name, 0, 120);
        }
        return $name;
    }
}

if (!function_exists('delete_proof_upload')) {
    /**
     * Unlink a previously stored proof file, but ONLY if its realpath resolves
     * inside uploads/proofs/. Nothing outside that directory can ever be deleted
     * through this function. No-op when the file is already gone.
     */
    function delete_proof_upload(string $storedPath): void
    {
        if ($storedPath === '') {
            return;
        }

        $real = realpath($storedPath);
        if ($real === false) {
            return; // Already absent — nothing to do.
        }

        $realDir = realpath(dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'uploads'
            . DIRECTORY_SEPARATOR . 'proofs');
        if ($realDir === false) {
            return;
        }

        // Must be strictly inside the proofs directory.
        if (strpos($real, $realDir . DIRECTORY_SEPARATOR) !== 0) {
            return;
        }

        if (is_file($real)) {
            @unlink($real);
        }
    }
}

/*
 * ------------------------------------------------------------------ images
 * Group logos and user avatars (EMAIL_PLAN T10/T11). Same hostile-input rules as
 * proofs above, but stricter: raster images only (never SVG or GIF), 1 MB max,
 * and each kind lives in its own folder (uploads/logos/, uploads/avatars/) whose
 * .htaccess serves only <32 hex>.<image ext> files. Logos are fetched by email
 * clients, so these folders are publicly readable by design.
 */

if (!defined('IMAGE_UPLOAD_MAX_BYTES')) {
    define('IMAGE_UPLOAD_MAX_BYTES', 1024 * 1024); // 1 MB
}

if (!function_exists('upload_image_types')) {
    /**
     * The ONLY image types that may ever be stored as a logo or avatar: detected
     * mime => stored extension. A caller's allow-list is intersected with this, so
     * passing image/gif or image/svg+xml can never make them acceptable.
     */
    function upload_image_types(): array
    {
        return [
            'image/png' => 'png',
            'image/jpeg' => 'jpg',
            'image/webp' => 'webp',
        ];
    }
}

if (!function_exists('upload_logo_mimes')) {
    /** Group logos: PNG or JPEG (they go into emails; WebP support there is patchy). */
    function upload_logo_mimes(): array
    {
        return ['image/png', 'image/jpeg'];
    }
}

if (!function_exists('upload_avatar_mimes')) {
    /** User avatars: PNG, JPEG or WebP. */
    function upload_avatar_mimes(): array
    {
        return ['image/png', 'image/jpeg', 'image/webp'];
    }
}

if (!function_exists('upload_image_kind')) {
    /** Strict whitelist of image folders. Anything else is a programming error. */
    function upload_image_kind(string $kind): string
    {
        if (!in_array($kind, ['logos', 'avatars'], true)) {
            throw new InvalidArgumentException('Unknown image upload kind.');
        }
        return $kind;
    }
}

if (!function_exists('upload_image_dir')) {
    /** Absolute path to uploads/<kind>/ (created 0755 if absent). */
    function upload_image_dir(string $kind): string
    {
        $dir = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'uploads'
            . DIRECTORY_SEPARATOR . upload_image_kind($kind);

        if (!is_dir($dir)) {
            if (!mkdir($dir, 0755, true) && !is_dir($dir)) {
                throw new RuntimeException('Upload storage is unavailable.');
            }
        }

        return $dir;
    }
}

if (!function_exists('upload_image_web_url')) {
    /** Public URL prefix for uploads/<kind>/, including APP_BASE_PATH (see upload_web_url). */
    function upload_image_web_url(string $kind): string
    {
        $base = defined('APP_BASE_PATH') ? APP_BASE_PATH : '';
        return $base . '/uploads/' . upload_image_kind($kind) . '/';
    }
}

if (!function_exists('upload_validate_image')) {
    /**
     * Pure check of a file on disk. Returns the detected mime, or throws a
     * RuntimeException with a client-safe message. The type comes ONLY from the
     * bytes (finfo AND getimagesize must agree); the client name, extension and
     * declared type are never consulted.
     *
     * @param string $tmpPath      The file to inspect.
     * @param int    $size         The declared size ($_FILES['size']).
     * @param array  $allowedMimes Caller's allow-list, intersected with upload_image_types().
     * @param int    $maxBytes     Maximum size in bytes.
     */
    function upload_validate_image(string $tmpPath, int $size, array $allowedMimes, int $maxBytes): string
    {
        $maxMb = max(1, (int) floor($maxBytes / (1024 * 1024)));
        $tooLarge = 'The image is too large. Maximum size is ' . $maxMb . ' MB.';

        // 1. Size first: the declared size, then the real size on disk (a
        //    spoofed declared size does not get past the second check).
        if ($size <= 0) {
            throw new RuntimeException('The file is empty.');
        }
        if ($size > $maxBytes) {
            throw new RuntimeException($tooLarge);
        }
        $realSize = is_file($tmpPath) ? filesize($tmpPath) : false;
        if ($realSize === false || $realSize <= 0) {
            throw new RuntimeException('The file is empty.');
        }
        if ($realSize > $maxBytes) {
            throw new RuntimeException($tooLarge);
        }

        // 2. Allowed = the caller's list intersected with the hard image whitelist.
        $types = upload_image_types();
        $allowed = [];
        foreach ($allowedMimes as $m) {
            if (is_string($m) && isset($types[$m])) {
                $allowed[$m] = true;
            }
        }
        $badType = 'Unsupported image type. Upload a '
            . (isset($allowed['image/webp']) ? 'PNG, JPG or WebP' : 'PNG or JPG') . ' image.';

        // 3. Sniff the real mime. Fail closed without fileinfo.
        if (!function_exists('finfo_open')) {
            throw new RuntimeException('File verification is unavailable on the server.');
        }
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        if ($finfo === false) {
            throw new RuntimeException('Could not verify the file.');
        }
        $mime = finfo_file($finfo, $tmpPath);
        finfo_close($finfo);

        if (!is_string($mime) || !isset($allowed[$mime])) {
            throw new RuntimeException($badType);
        }

        // 4. The bytes must parse as that same image type, with real dimensions.
        $info = @getimagesize($tmpPath);
        if ($info === false || empty($info['mime']) || $info['mime'] !== $mime
            || (int) ($info[0] ?? 0) <= 0 || (int) ($info[1] ?? 0) <= 0) {
            throw new RuntimeException('The image could not be read.');
        }

        return $mime;
    }
}

if (!function_exists('store_image_upload')) {
    /**
     * Validate and store one $_FILES entry as a logo or avatar. Returns
     * ['url', 'path', 'fileSize', 'mime'] or throws a RuntimeException with a
     * client-safe message.
     *
     * @param array  $file  One entry from $_FILES.
     * @param string $kind  'logos' | 'avatars'.
     * @param array  $mimes Allowed mimes (upload_logo_mimes() / upload_avatar_mimes()).
     * @param int    $max   Maximum size in bytes.
     */
    function store_image_upload(array $file, string $kind, array $mimes, int $max): array
    {
        $kind = upload_image_kind($kind);

        // 1. A genuine, error-free HTTP upload; is_uploaded_file() refuses any
        //    server path smuggled in as tmp_name.
        if (!isset($file['error']) || $file['error'] !== UPLOAD_ERR_OK) {
            throw new RuntimeException('File upload failed. Please try again.');
        }
        if (empty($file['tmp_name']) || !is_string($file['tmp_name'])
            || !is_uploaded_file($file['tmp_name'])) {
            throw new RuntimeException('Invalid upload.');
        }

        // 2. Size, then type from the bytes only.
        $size = isset($file['size']) ? (int) $file['size'] : 0;
        $mime = upload_validate_image($file['tmp_name'], $size, $mimes, $max);

        // 3. Server-made name: 128 random bits + the extension of the DETECTED type.
        $storedName = bin2hex(random_bytes(16)) . '.' . upload_image_types()[$mime];

        // 4. Move with move_uploaded_file() only.
        $dir = upload_image_dir($kind);
        $destination = $dir . DIRECTORY_SEPARATOR . $storedName;
        if (!move_uploaded_file($file['tmp_name'], $destination)) {
            throw new RuntimeException('Could not save the file. Please try again.');
        }

        // 5. The final realpath must be inside uploads/<kind>/.
        $realDir = realpath($dir);
        $realDest = realpath($destination);
        if ($realDir === false || $realDest === false
            || strpos($realDest, $realDir . DIRECTORY_SEPARATOR) !== 0) {
            @unlink($destination);
            throw new RuntimeException('Could not save the file. Please try again.');
        }

        return [
            'url' => upload_image_web_url($kind) . $storedName,
            'path' => $realDest,
            'fileSize' => (int) filesize($realDest),
            'mime' => $mime,
        ];
    }
}

if (!function_exists('upload_is_own_image_url')) {
    /**
     * True when $url is exactly a file name this server mints under one of the
     * given folders: <APP_BASE_PATH>/uploads/<folder>/<32 hex>.<png|jpg|webp>.
     * No query string, no '..', no other host.
     *
     * @param string[] $folders e.g. ['proofs', 'avatars']
     */
    function upload_is_own_image_url(string $url, array $folders): bool
    {
        $base = defined('APP_BASE_PATH') ? APP_BASE_PATH : '';
        foreach ($folders as $folder) {
            $prefix = $base . '/uploads/' . $folder . '/';
            if (strncmp($url, $prefix, strlen($prefix)) === 0
                && preg_match('/^[0-9a-f]{32}\.(png|jpg|webp)$/D', substr($url, strlen($prefix))) === 1) {
                return true;
            }
        }
        return false;
    }
}
