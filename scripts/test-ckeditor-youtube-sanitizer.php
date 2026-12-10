<?php

require_once __DIR__ . '/../src/EcclesiaCRM/utils/InputUtils.php';

use EcclesiaCRM\Utils\InputUtils;

function check($condition, $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function media($url, $inside = ''): string
{
    return '<figure class="media"><div data-oembed-url="' . htmlspecialchars($url, ENT_QUOTES) . '">' . $inside . '</div></figure>';
}

foreach ([
    ['https://www.youtube.com/watch?v=abc-123&t=42', 'abc-123', '42'],
    ['https://m.youtube.com/v/abc-123', 'abc-123', ''],
    ['https://youtube.com/shorts/abc-123?t=9', 'abc-123', '9'],
    ['https://youtube.com/embed/abc-123?start=5', 'abc-123', '5'],
    ['youtu.be/abc-123?t=3', 'abc-123', '3'],
] as [$url, $id, $start]) {
    $html = InputUtils::FilterPresentationHTML(media($url, '<iframe src="https://evil.example"></iframe><script>alert(1)</script>'));
    $src = 'https://www.youtube-nocookie.com/embed/' . $id . ($start !== '' ? '?start=' . $start : '');
    check(strpos($html, $src) !== false, 'YouTube preview was not preserved');
    check(strpos($html, 'data-oembed-url=') !== false && strpos($html, 'class="media"') !== false, 'Media cannot be reopened');
    check(strpos($html, 'evil.example') === false && strpos($html, 'script') === false, 'Untrusted preview was preserved');
    check(InputUtils::FilterRichTextHTML($html) === $html, 'Media does not survive another save');
    check(strpos(InputUtils::FilterHTML($html), '<iframe') === false, 'Plain HTML unexpectedly permits iframes');
}

foreach (['https://youtube.com.evil.example/watch?v=abc', 'https://youtube.com@evil.example/watch?v=abc', 'javascript://youtube.com/watch?v=abc'] as $url) {
    $html = InputUtils::FilterRichTextHTML(media($url, '<iframe src="https://evil.example"></iframe>'));
    check(strpos($html, '<iframe') === false, 'Untrusted media URL was accepted');
}
check(strpos(InputUtils::FilterRichTextHTML('<iframe src="https://www.youtube-nocookie.com/embed/abc"></iframe>'), '<iframe') === false, 'Arbitrary iframe was accepted');
check(InputUtils::FilterRichTextHTML('<p><strong>Hello</strong></p>') === '<p><strong>Hello</strong></p>', 'Ordinary rich text changed');
echo "CKEditor YouTube sanitizer tests passed\n";
