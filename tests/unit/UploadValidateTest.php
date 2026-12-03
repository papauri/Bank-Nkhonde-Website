<?php
/**
 * EMAIL_PLAN T10/T11: upload_validate_image() decides the type from the bytes
 * only (finfo AND getimagesize), never the name or extension; logos are PNG/JPG,
 * avatars PNG/JPG/WebP; never GIF or SVG; 1 MB max, checked first.
 * Pure: temp files only, no database. Samples were generated with GD (2x2 px).
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

const BN_UV_PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAIAAAACCAIAAAD91JpzAAAACXBIWXMAAA7EAAAOxAGVKw4bAAAAFklEQVQImWPkqjjBwMDAxMDAwMDAAAAO5AFOI5hpuQAAAABJRU5ErkJggg==';
const BN_UV_JPG = '/9j/4AAQSkZJRgABAQEAYABgAAD//gA7Q1JFQVRPUjogZ2QtanBlZyB2MS4wICh1c2luZyBJSkcgSlBFRyB2ODApLCBxdWFsaXR5ID0gODAK/9sAQwAGBAUGBQQGBgUGBwcGCAoQCgoJCQoUDg8MEBcUGBgXFBYWGh0lHxobIxwWFiAsICMmJykqKRkfLTAtKDAlKCko/9sAQwEHBwcKCAoTCgoTKBoWGigoKCgoKCgoKCgoKCgoKCgoKCgoKCgoKCgoKCgoKCgoKCgoKCgoKCgoKCgoKCgoKCgo/8AAEQgAAgACAwEiAAIRAQMRAf/EAB8AAAEFAQEBAQEBAAAAAAAAAAABAgMEBQYHCAkKC//EALUQAAIBAwMCBAMFBQQEAAABfQECAwAEEQUSITFBBhNRYQcicRQygZGhCCNCscEVUtHwJDNicoIJChYXGBkaJSYnKCkqNDU2Nzg5OkNERUZHSElKU1RVVldYWVpjZGVmZ2hpanN0dXZ3eHl6g4SFhoeIiYqSk5SVlpeYmZqio6Slpqeoqaqys7S1tre4ubrCw8TFxsfIycrS09TV1tfY2drh4uPk5ebn6Onq8fLz9PX29/j5+v/EAB8BAAMBAQEBAQEBAQEAAAAAAAABAgMEBQYHCAkKC//EALURAAIBAgQEAwQHBQQEAAECdwABAgMRBAUhMQYSQVEHYXETIjKBCBRCkaGxwQkjM1LwFWJy0QoWJDThJfEXGBkaJicoKSo1Njc4OTpDREVGR0hJSlNUVVZXWFlaY2RlZmdoaWpzdHV2d3h5eoKDhIWGh4iJipKTlJWWl5iZmqKjpKWmp6ipqrKztLW2t7i5usLDxMXGx8jJytLT1NXW19jZ2uLj5OXm5+jp6vLz9PX29/j5+v/aAAwDAQACEQMRAD8A5Siiiv0M/OD/2Q==';
const BN_UV_WEBP = 'UklGRjwAAABXRUJQVlA4IDAAAAAQAgCdASoCAAIAAUAmJaACdLoB+AH4AAPIAP7u/5/+oLfJnnz2//r0QeIN+dkAAAA=';
const BN_UV_GIF = 'R0lGODdhAgACAIAAAAx6zAAAACwAAAAAAgACAAACAoRRADs=';

/**
 * Write $bytes to a temp file named like the client would (e.g. "logo.png"),
 * run $fn($path, $size), always delete the file.
 */
function bn_uv_with_file(string $bytes, string $clientName, callable $fn)
{
    $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'bn_uv_' . bin2hex(random_bytes(6));
    if (!mkdir($dir, 0700)) {
        throw new RuntimeException('bn_uv: cannot create a temp folder');
    }
    $path = $dir . DIRECTORY_SEPARATOR . $clientName;
    try {
        file_put_contents($path, $bytes);
        return $fn($path, strlen($bytes));
    } finally {
        @unlink($path);
        @rmdir($dir);
    }
}

function bn_uv_validate(string $bytes, string $clientName, array $mimes, ?int $declared = null, int $max = IMAGE_UPLOAD_MAX_BYTES): string
{
    return bn_uv_with_file($bytes, $clientName, fn ($p, $size) =>
        upload_validate_image($p, $declared ?? $size, $mimes, $max));
}

bn_test('upload_png_passes_for_logo_and_avatar', function () {
    $png = base64_decode(BN_UV_PNG);
    bn_assert_same('image/png', bn_uv_validate($png, 'logo.png', upload_logo_mimes()), 'png as logo');
    bn_assert_same('image/png', bn_uv_validate($png, 'me.png', upload_avatar_mimes()), 'png as avatar');
    bn_assert_same('png', upload_image_types()['image/png'], 'png stored extension');
});

bn_test('upload_jpg_passes_for_logo', function () {
    bn_assert_same('image/jpeg', bn_uv_validate(base64_decode(BN_UV_JPG), 'logo.jpeg', upload_logo_mimes()), 'jpg as logo');
});

bn_test('upload_type_comes_from_bytes_not_name', function () {
    // A real PNG named .gif is still a PNG; a JPEG named .png is still a JPEG.
    bn_assert_same('image/png', bn_uv_validate(base64_decode(BN_UV_PNG), 'x.gif', upload_logo_mimes()), 'png named .gif');
    bn_assert_same('image/jpeg', bn_uv_validate(base64_decode(BN_UV_JPG), 'x.png', upload_logo_mimes()), 'jpg named .png');
});

bn_test('upload_gif_fails_even_if_the_caller_allows_it', function () {
    $gif = base64_decode(BN_UV_GIF);
    bn_assert_throws(RuntimeException::class, fn () => bn_uv_validate($gif, 'a.gif', upload_avatar_mimes()), 'gif as avatar');
    bn_assert_throws(RuntimeException::class, fn () => bn_uv_validate($gif, 'a.png', upload_logo_mimes()), 'gif named .png');
    bn_assert_throws(RuntimeException::class, fn () => bn_uv_validate($gif, 'a.gif', ['image/gif', 'image/png']), 'gif with image/gif in caller list');
});

bn_test('upload_svg_fails_even_if_the_caller_allows_it', function () {
    $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="2" height="2"><script>alert(1)</script></svg>';
    bn_assert_throws(RuntimeException::class, fn () => bn_uv_validate($svg, 'a.png', ['image/svg+xml', 'image/png']), 'svg named .png');
});

bn_test('upload_php_renamed_png_fails', function () {
    bn_assert_throws(RuntimeException::class, fn () => bn_uv_validate('<?php echo "x"; ?>', 'shell.png', upload_avatar_mimes()), 'php as .png');
    // PNG magic followed by PHP: finfo may say image/png, getimagesize must refuse it.
    $fake = "\x89PNG\r\n\x1a\n" . '<?php system($_GET["c"]); ?>';
    bn_assert_throws(RuntimeException::class, fn () => bn_uv_validate($fake, 'shell.png', upload_logo_mimes()), 'png magic + php');
});

bn_test('upload_webp_fails_for_logo_passes_for_avatar', function () {
    $webp = base64_decode(BN_UV_WEBP);
    bn_assert_throws(RuntimeException::class, fn () => bn_uv_validate($webp, 'logo.webp', upload_logo_mimes()), 'webp as logo');
    bn_assert_same('image/webp', bn_uv_validate($webp, 'me.webp', upload_avatar_mimes()), 'webp as avatar');
});

bn_test('upload_size_limits', function () {
    $png = base64_decode(BN_UV_PNG);
    // Declared over 1 MB: refused before the bytes are even looked at.
    bn_assert_throws(RuntimeException::class, fn () => bn_uv_validate($png, 'a.png', upload_logo_mimes(), IMAGE_UPLOAD_MAX_BYTES + 1), 'declared 1 MB + 1');
    // Exactly at the limit is fine (the real file is tiny).
    bn_assert_same('image/png', bn_uv_validate($png, 'a.png', upload_logo_mimes(), IMAGE_UPLOAD_MAX_BYTES), 'declared exactly 1 MB');
    // Declared size zero: empty.
    bn_assert_throws(RuntimeException::class, fn () => bn_uv_validate($png, 'a.png', upload_logo_mimes(), 0), 'declared 0');
    // A real file over the max with a small (spoofed) declared size.
    $big = $png . str_repeat("\0", IMAGE_UPLOAD_MAX_BYTES);
    bn_assert_throws(RuntimeException::class, fn () => bn_uv_validate($big, 'a.png', upload_logo_mimes(), 100), 'real file over 1 MB, declared 100');
    // Size is checked FIRST: an oversize GIF reports size, not type.
    try {
        bn_uv_validate(base64_decode(BN_UV_GIF), 'a.gif', upload_logo_mimes(), IMAGE_UPLOAD_MAX_BYTES + 1);
        throw new BnAssertFail('oversize gif: nothing thrown');
    } catch (RuntimeException $e) {
        bn_assert_true(strpos($e->getMessage(), 'too large') !== false, 'oversize gif reports size first');
    }
    // A missing file is refused.
    bn_assert_throws(RuntimeException::class, fn () => upload_validate_image(sys_get_temp_dir() . '/bn_uv_missing_' . bin2hex(random_bytes(4)), 10, upload_logo_mimes(), IMAGE_UPLOAD_MAX_BYTES), 'missing file');
});

bn_test('upload_kind_is_whitelisted', function () {
    bn_assert_throws(InvalidArgumentException::class, fn () => upload_image_web_url('proofs'), 'kind proofs');
    bn_assert_throws(InvalidArgumentException::class, fn () => upload_image_dir('../x'), 'kind ../x');
    $base = defined('APP_BASE_PATH') ? APP_BASE_PATH : '';
    bn_assert_same($base . '/uploads/logos/', upload_image_web_url('logos'), 'logos url');
    bn_assert_same($base . '/uploads/avatars/', upload_image_web_url('avatars'), 'avatars url');
});

bn_test('upload_store_refuses_a_non_uploaded_path', function () {
    // is_uploaded_file() is false for any path not from this request's upload.
    $file = ['name' => 'a.png', 'type' => 'image/png', 'tmp_name' => __FILE__, 'error' => UPLOAD_ERR_OK, 'size' => 100];
    bn_assert_throws(RuntimeException::class, fn () => store_image_upload($file, 'logos', upload_logo_mimes(), IMAGE_UPLOAD_MAX_BYTES), 'smuggled tmp_name');
    $file['error'] = UPLOAD_ERR_INI_SIZE;
    bn_assert_throws(RuntimeException::class, fn () => store_image_upload($file, 'logos', upload_logo_mimes(), IMAGE_UPLOAD_MAX_BYTES), 'upload error');
});

bn_test('upload_own_image_url_prefix_check', function () {
    $base = defined('APP_BASE_PATH') ? APP_BASE_PATH : '';
    $hex = str_repeat('ab12', 8);
    $ok = [
        $base . '/uploads/avatars/' . $hex . '.png',
        $base . '/uploads/avatars/' . $hex . '.webp',
        $base . '/uploads/proofs/' . $hex . '.jpg',
    ];
    foreach ($ok as $u) {
        bn_assert_true(upload_is_own_image_url($u, ['avatars', 'proofs']), "accept {$u}");
    }
    $bad = [
        'https://evil.example/' . $hex . '.png',
        '//evil.example' . $base . '/uploads/avatars/' . $hex . '.png',
        'https://evil.example' . $base . '/uploads/avatars/' . $hex . '.png',
        $base . '/uploads/logos/' . $hex . '.png',
        $base . '/uploads/avatars/../../pages/x.png',
        $base . '/uploads/avatars/' . $hex . '.png?x=1',
        $base . '/uploads/avatars/' . $hex . '.png' . "\n",
        $base . '/uploads/avatars/' . $hex . '.svg',
        $base . '/uploads/avatars/' . $hex . '.php',
        $base . '/uploads/proofs/' . $hex . '.pdf',
        $base . '/uploads/avatars/' . strtoupper($hex) . '.png',
    ];
    foreach ($bad as $u) {
        bn_assert_true(!upload_is_own_image_url($u, ['avatars', 'proofs']), 'refuse ' . json_encode($u));
    }
});
