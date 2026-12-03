<?php

declare(strict_types=1);

// php tests/Security/sanitizers.php : the HTML sanitizers must never let active content through (no database, no browser needed).
// What is checked on the OUTPUT (parsed again): only allowed tags, only allowed attributes, only safe addresses,
// and no comment / processing instruction / CDATA left (a browser reads them differently from libxml: "<!-->" and "--!>").
require dirname(__DIR__, 2) . '/vendor/autoload.php';

// modules are loaded by the module mechanism, not by Composer
spl_autoload_register(static function (string $class): void {
    $prefix = 'Modules\\Mailer\\';

    if (str_starts_with($class, $prefix)) {
        $file = dirname(__DIR__, 2) . '/modules/Mailer/src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        is_file($file) && require $file;
    }
});

use App\Services\ProductDescription;
use App\Services\RichContentSanitizer;
use Modules\Mailer\Marketing\HtmlSanitizer;

$payloads = [
    '<script>x()</script>', '<img src=x onerror=x()>', '<a href="javascript:x()">a</a>', "<a href=\"java\tscript:x()\">a</a>",
    '<a href="&#106;avascript:x()">a</a>', '<a href="data:text/html,<script>x()</script>">a</a>', '<svg onload=x()></svg>',
    '<math><mtext><table><mglyph><style><img src=x onerror=x()>', '<iframe srcdoc="<script>x()</script>"></iframe>',
    '<object data="javascript:x()"></object>', '<p onmouseover=x()>a</p>', '<p style="background:url(javascript:x())">a</p>',
    '<!-- a --!><img src=x onerror=x()> -->', '<!--><img src=x onerror=x()>-->', '<!---><script>x()</script>-->',
    '<p>t<!--><script>x()</script>--></p>', '<!--><a href="javascript:x()">c</a>-->', '<?xml x "><img src=x onerror=x()>?>',
    '<![CDATA[><img src=x onerror=x()>]]>', '<noscript><p title="</noscript><img src=x onerror=x()>">', '<b title="</b><img src=x onerror=x()>">x</b>',
    '<form action="javascript:x()"><button formaction="javascript:x()">x</button></form>', '<base href="//evil.example/"><a href="/x">x</a>',
    '<IMG SRC=x ONERROR=x()>', '<img/src=x/onerror=x()>', '<table><caption><a title="</caption><img src=x onerror=x()>">x</a></caption></table>',
    '<select><template><style><img src=x onerror=x()></style></template></select>', '<details open ontoggle=x()>x</details>',
];

$allowed = [
    'RichContentSanitizer' => ['p', 'h2', 'h3', 'strong', 'b', 'em', 'i', 'u', 'ul', 'ol', 'li', 'a', 'img', 'br', 'blockquote', 'hr'],
    'ProductDescription' => ['p', 'h2', 'h3', 'strong', 'b', 'em', 'i', 'u', 'ul', 'ol', 'li', 'a', 'br'],
    'MailerHtmlSanitizer' => ['p', 'br', 'hr', 'div', 'span', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'strong', 'b', 'em', 'i', 'u', 's', 'small', 'sup', 'sub', 'ul', 'ol', 'li', 'a', 'img', 'blockquote', 'pre', 'code', 'table', 'thead', 'tbody', 'tfoot', 'tr', 'td', 'th', 'center'],
];
$attrs = ['href', 'src', 'alt', 'title', 'loading', 'rel', 'target', 'style', 'align', 'dir', 'lang', 'width', 'height', 'colspan', 'rowspan', 'valign', 'bgcolor', 'cellpadding', 'cellspacing', 'border', 'role'];

/** @return list<string> what is wrong with the output */
function problems(string $out, array $tags, array $attrs): array
{
    $bad = [];

    if (preg_match('/<!|<\?/', $out)) {
        $bad[] = 'comment/PI/CDATA left';
    }

    $dom = new DOMDocument();
    libxml_use_internal_errors(true);
    $dom->loadHTML('<?xml encoding="UTF-8"><!DOCTYPE html><html><body><div id="r">' . $out . '</div></body></html>', LIBXML_NONET | LIBXML_HTML_NODEFDTD);
    libxml_clear_errors();

    foreach ((new DOMXPath($dom))->query('//div[@id="r"]//*') as $el) {
        if (!in_array(strtolower($el->nodeName), $tags, true)) {
            $bad[] = 'tag ' . $el->nodeName;
        }

        foreach ($el->attributes as $a) {
            $v = preg_replace('/[\x00-\x20]+/', '', html_entity_decode($a->value)) ?? '';

            if (!in_array(strtolower($a->name), $attrs, true) || preg_match('/^(javascript|data|vbscript):/i', $v)) {
                $bad[] = 'attribute ' . $a->name . '=' . substr($a->value, 0, 30);
            }
        }
    }

    return $bad;
}

$fail = 0;

foreach ($payloads as $i => $html) {
    $runs = [
        'RichContentSanitizer' => (new RichContentSanitizer())->sanitize($html),
        'ProductDescription' => ProductDescription::sanitize($html),
        'MailerHtmlSanitizer' => HtmlSanitizer::clean($html),
    ];

    foreach ($runs as $name => $out) {
        $bad = problems($out, $allowed[$name], $attrs);

        if ($bad !== []) {
            $fail++;
            echo "FAIL $name payload #$i " . substr(str_replace("\n", ' ', $html), 0, 60) . ' -> ' . implode(', ', array_unique($bad)) . "\n";
        }
    }
}

$ok = (new RichContentSanitizer())->sanitize('<p>Hello <strong>bold</strong> <a href="https://example.com/a?b=1&c=2" title="T">link</a></p><ul><li>a</li></ul>');
$keeps = str_contains($ok, '<strong>bold</strong>') && str_contains($ok, 'href="https://example.com/a?b=1&amp;c=2"') && str_contains($ok, '<li>a</li>');
echo ($keeps ? 'ok   ' : 'FAIL ') . "allowed formatting is kept\n";
$fail += $keeps ? 0 : 1;

echo $fail === 0 ? "\n" . count($payloads) . " payloads x 3 sanitizers: all clean\n" : "\n$fail problems\n";
exit($fail === 0 ? 0 : 1);
