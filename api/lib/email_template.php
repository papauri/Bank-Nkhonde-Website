<?php
/**
 * Branded email layout (EMAIL_PLAN T2). Pure: no DB, no output, no sending.
 *
 * bn_email_render() returns ['text' => ..., 'html' => ...] for send_mail().
 * HTML: table layout, inline styles, a solid navy header with the text wordmark
 * "Bank Nkhonde", one gold button, a plain footer. The group logo <img> appears
 * only when groupLogoUrl is a site path, as an absolute http(s) URL on the
 * APP_BASE_URL origin (no data: URIs, no CID). Every value is HTML-escaped.
 */

if (!function_exists('bn_email_esc')) {
    function bn_email_esc(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}

if (!function_exists('bn_app_origin')) {
    /**
     * scheme://host[:port] of APP_BASE_URL, or '' when it is unset or not http(s).
     * The path of APP_BASE_URL is dropped: stored upload paths already carry
     * APP_BASE_PATH.
     */
    function bn_app_origin(): string
    {
        $base = trim((string) getenv('APP_BASE_URL'));
        if ($base === '') {
            return '';
        }
        $p = parse_url($base);
        $scheme = strtolower((string) ($p['scheme'] ?? ''));
        $host = (string) ($p['host'] ?? '');
        if (!in_array($scheme, ['http', 'https'], true) || $host === ''
            || !preg_match('/^[A-Za-z0-9.\-]+$/', $host)) {
            return '';
        }
        $port = isset($p['port']) ? ':' . (int) $p['port'] : '';
        return $scheme . '://' . strtolower($host) . $port;
    }
}

if (!function_exists('bn_absolute_url')) {
    /**
     * The APP_BASE_URL origin + a site path. Only a path that starts with ONE "/"
     * is accepted; "//host", "data:", "javascript:", full URLs, backslashes,
     * whitespace and control characters give ''.
     */
    function bn_absolute_url(string $path): string
    {
        if ($path === '' || $path[0] !== '/' || (isset($path[1]) && ($path[1] === '/' || $path[1] === '\\'))
            || preg_match('/[\x00-\x20\x7F\\\\]/', $path)) {
            return '';
        }
        $origin = bn_app_origin();
        return $origin === '' ? '' : $origin . $path;
    }
}

if (!function_exists('bn_email_is_http_url')) {
    /** True for an absolute http(s) URL with a host and no whitespace/control characters. */
    function bn_email_is_http_url(string $url): bool
    {
        if ($url === '' || preg_match('/[\x00-\x20\x7F]/', $url)) {
            return false;
        }
        $p = parse_url($url);
        $scheme = strtolower((string) ($p['scheme'] ?? ''));
        return in_array($scheme, ['http', 'https'], true) && (string) ($p['host'] ?? '') !== '';
    }
}

if (!function_exists('bn_email_render')) {
    /**
     * @param array $m heading, greetingName, paragraphs (string[]), button
     *                 {label, url}, groupName, groupLogoUrl, footer. All optional.
     * @return array{text:string, html:string}
     * @throws InvalidArgumentException when button.url is not an absolute http(s) URL.
     */
    function bn_email_render(array $m): array
    {
        $font = 'font-family:Arial,Helvetica,sans-serif;';
        $heading = trim((string) ($m['heading'] ?? ''));
        $greetingName = trim((string) ($m['greetingName'] ?? ''));
        $paragraphs = [];
        foreach ((array) ($m['paragraphs'] ?? []) as $p) {
            $p = trim((string) $p);
            if ($p !== '') {
                $paragraphs[] = $p;
            }
        }
        $groupName = trim((string) ($m['groupName'] ?? ''));
        $footer = trim((string) ($m['footer'] ?? ''));
        if ($footer === '') {
            $footer = 'You received this email because of your Bank Nkhonde account.';
        }

        $buttonLabel = '';
        $buttonUrl = '';
        if (isset($m['button']) && is_array($m['button'])) {
            $buttonUrl = trim((string) ($m['button']['url'] ?? ''));
            $buttonLabel = trim((string) ($m['button']['label'] ?? ''));
            if (!bn_email_is_http_url($buttonUrl)) {
                throw new InvalidArgumentException('bn_email_render: button.url must be an absolute http(s) URL.');
            }
            if ($buttonLabel === '') {
                $buttonLabel = 'Open Bank Nkhonde';
            }
        }

        $logoSrc = bn_absolute_url(trim((string) ($m['groupLogoUrl'] ?? '')));
        $greeting = $greetingName === '' ? 'Hello,' : 'Hello ' . $greetingName . ',';

        // ---- plain text ----
        $t = [];
        if ($groupName !== '') {
            $t[] = $groupName;
            $t[] = '';
        }
        if ($heading !== '') {
            $t[] = $heading;
            $t[] = '';
        }
        $t[] = $greeting;
        $t[] = '';
        foreach ($paragraphs as $p) {
            $t[] = $p;
            $t[] = '';
        }
        if ($buttonUrl !== '') {
            $t[] = $buttonLabel . ':';
            $t[] = $buttonUrl;
            $t[] = '';
        }
        $t[] = '--';
        $t[] = $footer;
        $t[] = 'Bank Nkhonde';
        $text = implode("\n", $t) . "\n";

        // ---- HTML ----
        $body = '';
        if ($logoSrc !== '' || $groupName !== '') {
            $body .= '<tr><td style="padding:24px 24px 0 24px;' . $font . '">';
            if ($logoSrc !== '') {
                $alt = $groupName !== '' ? $groupName : 'Group logo';
                $body .= '<img src="' . bn_email_esc($logoSrc) . '" alt="' . bn_email_esc($alt) . '" width="120"'
                    . ' style="display:block;width:120px;max-width:120px;height:auto;border:0;">';
            }
            if ($groupName !== '') {
                $body .= '<p style="margin:' . ($logoSrc !== '' ? '12px' : '0') . ' 0 0 0;font-size:14px;'
                    . 'font-weight:bold;color:#0A1628;">' . bn_email_esc($groupName) . '</p>';
            }
            $body .= '</td></tr>';
        }

        $body .= '<tr><td style="padding:24px;' . $font . 'font-size:15px;line-height:1.5;color:#1F2937;">';
        if ($heading !== '') {
            $body .= '<h1 style="margin:0 0 16px 0;font-size:20px;line-height:1.3;color:#0A1628;">'
                . bn_email_esc($heading) . '</h1>';
        }
        $body .= '<p style="margin:0 0 16px 0;">' . bn_email_esc($greeting) . '</p>';
        foreach ($paragraphs as $p) {
            $body .= '<p style="margin:0 0 16px 0;">' . nl2br(bn_email_esc($p)) . '</p>';
        }
        if ($buttonUrl !== '') {
            $href = bn_email_esc($buttonUrl);
            $body .= '<table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin:8px 0 24px 0;">'
                . '<tr><td style="background-color:#C9A227;border-radius:4px;">'
                . '<a href="' . $href . '" style="display:inline-block;padding:12px 24px;' . $font
                . 'font-size:15px;font-weight:bold;color:#0A1628;text-decoration:none;">'
                . bn_email_esc($buttonLabel) . '</a></td></tr></table>'
                . '<p style="margin:0;font-size:13px;color:#6B7280;">If the button does not work, copy this link into your browser:<br>'
                . '<a href="' . $href . '" style="color:#0A1628;word-break:break-all;">' . $href . '</a></p>';
        }
        $body .= '</td></tr>';

        $html = '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<title>' . bn_email_esc($heading !== '' ? $heading : 'Bank Nkhonde') . '</title></head>'
            . '<body style="margin:0;padding:0;background-color:#F3F4F6;">'
            . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color:#F3F4F6;">'
            . '<tr><td align="center" style="padding:24px 12px;">'
            . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"'
            . ' style="max-width:600px;background-color:#FFFFFF;border:1px solid #E5E7EB;">'
            . '<tr><td style="background-color:#0A1628;padding:20px 24px;' . $font
            . 'font-size:20px;font-weight:bold;color:#FFFFFF;">Bank Nkhonde</td></tr>'
            . $body
            . '<tr><td style="padding:16px 24px;border-top:1px solid #E5E7EB;' . $font
            . 'font-size:12px;line-height:1.5;color:#6B7280;">' . nl2br(bn_email_esc($footer))
            . '<br>Bank Nkhonde</td></tr>'
            . '</table></td></tr></table></body></html>';

        // Break lines between tags: the part goes out as 8bit, and a line over 998
        // characters (RFC 5322) gets refolded or rejected by real MTAs, which can
        // cut through a link. Escaped values never contain a raw "<", so only real
        // tags match here.
        $html = str_replace(
            ['</head>', '</tr>', '</table>', '</h1>', '</p>', 'browser:<br>', '#F3F4F6;">'],
            ["</head>\n", "</tr>\n", "</table>\n", "</h1>\n", "</p>\n", "browser:<br>\n", "#F3F4F6;\">\n"],
            $html
        );

        return ['text' => $text, 'html' => $html];
    }
}
