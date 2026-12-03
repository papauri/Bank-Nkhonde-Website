<?php
/**
 * Branded email template (EMAIL_PLAN T2): escaping, the logo <img> only with a
 * logo and only as an absolute http(s) URL on the APP_BASE_URL origin, no data:
 * URIs, the text part always carries the link. Pure: no database, nothing sent.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

/** Run $fn with APP_BASE_URL set to $base (null = unset), then restore it. */
function bn_et_with_base(?string $base, callable $fn): void
{
    $saved = getenv('APP_BASE_URL');
    putenv($base === null ? 'APP_BASE_URL' : "APP_BASE_URL={$base}");
    try {
        $fn();
    } finally {
        putenv($saved === false ? 'APP_BASE_URL' : "APP_BASE_URL={$saved}");
    }
}

function bn_et_msg(array $over = []): array
{
    return array_merge([
        'heading' => 'Confirm your email',
        'greetingName' => 'Chikondi',
        'paragraphs' => ['Please confirm your email address.'],
        'button' => ['label' => 'Confirm my email', 'url' => 'https://bn.example.invalid/app/pages/verify_email.html?token=abc&x=1'],
        'groupName' => 'Tikondane Group',
        'groupLogoUrl' => '',
        'footer' => 'Sent by Bank Nkhonde.',
    ], $over);
}

bn_test('email_origin_and_absolute_url', function () {
    bn_et_with_base('https://BN.example.invalid:8443/app/', function () {
        bn_assert_same('https://bn.example.invalid:8443', bn_app_origin(), 'origin drops path, keeps port');
        bn_assert_same('https://bn.example.invalid:8443/app/uploads/logos/a.png', bn_absolute_url('/app/uploads/logos/a.png'), 'site path');
        foreach (['', 'uploads/a.png', '//evil.example/a.png', '/\\evil.example/a.png', 'data:image/png;base64,AAAA',
                  'javascript:alert(1)', 'https://evil.example/a.png', "/a.png\r\nX: y", '/a b.png'] as $bad) {
            bn_assert_same('', bn_absolute_url($bad), 'rejected: ' . json_encode($bad));
        }
    });
    bn_et_with_base('ftp://bn.example.invalid', function () {
        bn_assert_same('', bn_app_origin(), 'non-http scheme');
        bn_assert_same('', bn_absolute_url('/uploads/logos/a.png'), 'no origin, no url');
    });
    bn_et_with_base(null, function () {
        bn_assert_same('', bn_app_origin(), 'unset');
    });
});

bn_test('email_render_escapes_every_value', function () {
    bn_et_with_base('https://bn.example.invalid', function () {
        $r = bn_email_render(bn_et_msg([
            'heading' => 'Hi <b>there</b>',
            'greetingName' => '"Chi" & <i>',
            'paragraphs' => ['<img src=x onerror=alert(1)>'],
            'groupName' => '<script>alert(1)</script>',
            'groupLogoUrl' => '/uploads/logos/a.png',
            'footer' => '</td><script>x</script>',
        ]));
        $h = $r['html'];
        bn_assert_same(false, stripos($h, '<script'), 'no raw script tag');
        bn_assert_same(false, strpos($h, '<b>'), 'heading escaped');
        bn_assert_same(false, strpos($h, '<i>'), 'name escaped');
        bn_assert_same(false, strpos($h, '<img src=x'), 'paragraph escaped');
        bn_assert_true(strpos($h, '&lt;script&gt;alert(1)&lt;/script&gt;') !== false, 'group name shown escaped');
        bn_assert_true(strpos($h, 'alt="&lt;script&gt;alert(1)&lt;/script&gt;"') !== false, 'alt escaped');
        bn_assert_true(strpos($h, '&quot;Chi&quot; &amp; &lt;i&gt;') !== false, 'quotes and amp escaped');
        bn_assert_true(strpos($h, 'token=abc&amp;x=1') !== false, 'href escaped');
        bn_assert_true(strpos($r['text'], '<script>alert(1)</script>') !== false, 'text part is plain text');
    });
});

bn_test('email_render_logo_img_only_with_logo_absolute_src', function () {
    bn_et_with_base('https://bn.example.invalid/app', function () {
        $none = bn_email_render(bn_et_msg());
        bn_assert_same(false, stripos($none['html'], '<img'), 'no img without a logo');

        $with = bn_email_render(bn_et_msg(['groupLogoUrl' => '/app/uploads/logos/g1.png']));
        bn_assert_same(1, substr_count($with['html'], '<img'), 'exactly one img');
        bn_assert_same(1, preg_match('/<img src="([^"]+)" alt="([^"]*)" width="120"/', $with['html'], $m), 'img shape');
        bn_assert_same('https://bn.example.invalid/app/uploads/logos/g1.png', $m[1], 'absolute src on the origin');
        bn_assert_same('Tikondane Group', $m[2], 'alt = group name');
        bn_assert_true(strpos($with['html'], 'max-width:120px') !== false, 'width-limited');

        foreach (['data:image/png;base64,iVBORw0KGgo=', '//evil.example/x.png', 'https://evil.example/x.png', 'cid:logo'] as $bad) {
            $r = bn_email_render(bn_et_msg(['groupLogoUrl' => $bad]));
            bn_assert_same(false, stripos($r['html'], '<img'), 'no img for ' . $bad);
            bn_assert_same(false, stripos($r['html'], 'data:'), 'no data: for ' . $bad);
            bn_assert_same(false, stripos($r['html'], 'cid:'), 'no cid: for ' . $bad);
        }
    });
    bn_et_with_base(null, function () {
        $r = bn_email_render(bn_et_msg(['groupLogoUrl' => '/uploads/logos/g1.png']));
        bn_assert_same(false, stripos($r['html'], '<img'), 'no origin -> no img');
    });
});

bn_test('email_render_branding_and_text_link', function () {
    bn_et_with_base('https://bn.example.invalid', function () {
        $url = 'https://bn.example.invalid/app/pages/verify_email.html?token=abc&x=1';
        $r = bn_email_render(bn_et_msg());
        $h = $r['html'];
        bn_assert_true(strpos($h, 'background-color:#0A1628') !== false, 'navy header');
        bn_assert_true(strpos($h, '>Bank Nkhonde</td>') !== false, 'text wordmark');
        bn_assert_same(1, substr_count($h, 'background-color:#C9A227'), 'one gold button');
        bn_assert_same(false, stripos($h, 'gradient'), 'no gradient');
        bn_assert_same(0, preg_match('/[\x{1F300}-\x{1FAFF}\x{2600}-\x{27BF}]/u', $h), 'no emoji');
        bn_assert_true(strpos($r['text'], $url) !== false, 'text has the link');
        bn_assert_true(strpos($r['text'], 'Hello Chikondi,') !== false, 'text greeting');
        bn_assert_true(strpos($r['text'], 'Please confirm your email address.') !== false, 'text paragraph');

        $nb = bn_email_render(bn_et_msg(['button' => null, 'greetingName' => '']));
        bn_assert_same(false, strpos($nb['html'], '#C9A227'), 'no button when none given');
        bn_assert_true(strpos($nb['text'], "Hello,\n") !== false, 'generic greeting');
    });
});

bn_test('email_render_lines_stay_under_998_chars', function () {
    bn_et_with_base('https://bn.example.invalid/app', function () {
        $url = 'https://bn.example.invalid/app/pages/verify_email.html?token=' . str_repeat('ab12', 16);
        $r = bn_email_render(bn_et_msg([
            'groupName' => str_repeat('Tikondane & <Co> ', 6),
            'groupLogoUrl' => '/app/uploads/logos/' . str_repeat('f', 40) . '.png',
            'button' => ['label' => 'Confirm my email', 'url' => $url],
        ]));
        foreach (['html', 'text'] as $part) {
            $max = max(array_map('strlen', explode("\n", $r[$part])));
            bn_assert_true($max <= 998, "{$part} longest line {$max} <= 998");
        }
        bn_assert_true(substr_count($r['html'], "\n") >= 10, 'html is broken into lines');
        bn_assert_true(strpos($r['html'], 'href="' . $url . '"') !== false, 'link not split by a line break');
    });
});

bn_test('email_render_refuses_non_http_button_url', function () {
    foreach (['javascript:alert(1)', 'data:text/html,x', '/relative/path', '', "https://bn.example.invalid/a\r\nb"] as $bad) {
        bn_assert_throws(InvalidArgumentException::class, function () use ($bad) {
            bn_email_render(bn_et_msg(['button' => ['label' => 'Go', 'url' => $bad]]));
        }, 'button url ' . json_encode($bad));
    }
});
