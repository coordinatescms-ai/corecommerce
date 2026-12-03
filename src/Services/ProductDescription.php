<?php

namespace App\Services;

/**
 * The description of a product: a small, safe HTML subset (paragraphs, headings, bold/italic, lists, links) without pictures.
 * Saved sanitized; sanitized again whenever it is shown, so even an old or imported value cannot carry active content.
 * Descriptions written before the editor existed are plain text: they are shown (and loaded into the editor) as escaped paragraphs.
 */
final class ProductDescription
{
    /** The HTML to store. '' when nothing visible is left. */
    public static function sanitize(string $input): string
    {
        $input = str_replace(["\r\n", "\r"], "\n", $input);
        $input = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $input) ?? $input;
        $input = trim($input);

        if ($input === '') {
            return '';
        }

        if (!str_contains($input, '<')) {
            return self::fromPlain($input);
        }

        // Browsers make <div> on Enter: they are paragraphs here, otherwise the sanitizer would glue the lines together.
        $input = preg_replace(['~<div(\s[^>]*)?>~i', '~</div>~i'], ['<p>', '</p>'], $input) ?? $input;
        $html = self::withoutPictures((new RichContentSanitizer())->sanitize($input));
        $html = trim(preg_replace('~(?:<p>\s*(?:<br\s*/?>)?\s*</p>\s*)+$~i', '', preg_replace('~^(?:\s*<p>\s*(?:<br\s*/?>)?\s*</p>)+~i', '', $html) ?? $html) ?? $html);

        return self::plain($html) === '' ? '' : $html;
    }

    /** What to show on the storefront and to load into the editor. */
    public static function toHtml(?string $stored): string
    {
        $stored = (string) $stored;

        if (trim($stored) === '') {
            return '';
        }

        return str_contains($stored, '<') ? self::sanitize($stored) : self::fromPlain(trim($stored));
    }

    /** One line of text for cards and search: no tags, no entities, single spaces. */
    public static function plain(?string $stored): string
    {
        $html = preg_replace('~</(p|li|h[1-6]|blockquote)>|<br\s*/?>~i', ' ', (string) $stored) ?? '';
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
    }

    private static function fromPlain(string $text): string
    {
        $paragraphs = preg_split("/\n{2,}/", trim(str_replace(["\r\n", "\r"], "\n", $text))) ?: [];
        $html = '';

        foreach ($paragraphs as $p) {
            $p = trim($p);

            if ($p !== '') {
                $html .= '<p>' . str_replace("\n", '<br>', htmlspecialchars($p, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')) . '</p>';
            }
        }

        return $html;
    }

    private const BLOCKS = ['p', 'h2', 'h3', 'ul', 'ol'];

    /**
     * The shared sanitizer also allows images, rules and quotes (for articles): a product description has none of them.
     * Loose text and inline tags at the top level (text pasted or typed without a paragraph) are wrapped into paragraphs.
     */
    private static function withoutPictures(string $html): string
    {
        if ($html === '' || !class_exists(\DOMDocument::class)) {
            return $html;
        }

        $previous = libxml_use_internal_errors(true);
        $doc = new \DOMDocument('1.0', 'UTF-8');
        $doc->loadHTML('<?xml encoding="UTF-8"><!DOCTYPE html><html><body><div id="root">' . $html . '</div></body></html>', LIBXML_NONET | LIBXML_HTML_NODEFDTD);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $root = $doc->getElementById('root');

        if (!$root instanceof \DOMElement) {
            return '';
        }

        foreach (['img', 'hr'] as $tag) {
            foreach (iterator_to_array($root->getElementsByTagName($tag)) as $node) {
                $node->parentNode?->removeChild($node);
            }
        }

        foreach (iterator_to_array($root->getElementsByTagName('blockquote')) as $node) {
            while ($node->firstChild !== null) {
                $node->parentNode?->insertBefore($node->firstChild, $node);
            }

            $node->parentNode?->removeChild($node);
        }

        $run = [];
        $flush = function () use (&$run, $doc, $root): void {
            if ($run === []) {
                return;
            }

            $text = '';

            foreach ($run as $n) {
                $text .= $n->textContent;
            }

            if (trim($text) === '') {
                foreach ($run as $n) {
                    $root->removeChild($n);
                }

                $run = [];

                return;
            }

            $p = $doc->createElement('p');
            $root->insertBefore($p, $run[0]);

            foreach ($run as $n) {
                if ($n instanceof \DOMText) {
                    $parts = explode("\n", (string) $n->nodeValue);

                    foreach ($parts as $i => $part) {
                        if ($i > 0) {
                            $p->appendChild($doc->createElement('br'));
                        }

                        if ($part !== '') {
                            $p->appendChild($doc->createTextNode($part));
                        }
                    }

                    $root->removeChild($n);
                } else {
                    $p->appendChild($n);
                }
            }

            if ($p->firstChild instanceof \DOMText) {
                $p->firstChild->nodeValue = ltrim((string) $p->firstChild->nodeValue);
            }

            if ($p->lastChild instanceof \DOMText) {
                $p->lastChild->nodeValue = rtrim((string) $p->lastChild->nodeValue);
            }

            $run = [];
        };

        foreach (iterator_to_array($root->childNodes) as $child) {
            if ($child instanceof \DOMElement && in_array(strtolower($child->tagName), self::BLOCKS, true)) {
                $flush();
            } else {
                $run[] = $child;
            }
        }

        $flush();

        // Chrome leaves empty paragraphs around lists and after Enter on an empty line.
        foreach (iterator_to_array($root->getElementsByTagName('p')) as $p) {
            if (trim(str_replace("\u{00A0}", ' ', $p->textContent)) === '') {
                $p->parentNode?->removeChild($p);
            }
        }

        $out = '';

        foreach ($root->childNodes as $child) {
            $out .= $doc->saveHTML($child);
        }

        return $out;
    }
}
