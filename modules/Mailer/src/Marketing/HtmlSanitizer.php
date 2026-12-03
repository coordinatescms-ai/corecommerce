<?php

declare(strict_types=1);

namespace Modules\Mailer\Marketing;

/**
 * Cleans the HTML of a mailing before it is sent or previewed. Only a short list of harmless tags, attributes and style properties
 * stays; scripts, forms, frames, event handlers (onclick ...), "javascript:" and "data:" addresses are removed. A tag that is not in the
 * list is dropped but its text stays. Letters are not browsers: CSS in <style> blocks is removed too (mail programs ignore it); use style="...".
 */
final class HtmlSanitizer
{
    private const DROP = ['script', 'style', 'iframe', 'object', 'embed', 'form', 'input', 'button', 'textarea', 'select', 'option', 'link', 'meta', 'base', 'svg', 'math', 'noscript', 'template', 'video', 'audio', 'canvas', 'head', 'title'];
    private const TAGS = ['p', 'br', 'hr', 'div', 'span', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'strong', 'b', 'em', 'i', 'u', 's', 'small', 'sup', 'sub', 'ul', 'ol', 'li', 'a', 'img', 'blockquote', 'pre', 'code', 'table', 'thead', 'tbody', 'tfoot', 'tr', 'td', 'th', 'center'];
    private const ATTRS = [
        '*' => ['style', 'title', 'align', 'dir', 'lang'],
        'a' => ['href', 'target'],
        'img' => ['src', 'alt', 'width', 'height'],
        'td' => ['colspan', 'rowspan', 'width', 'height', 'valign', 'bgcolor'],
        'th' => ['colspan', 'rowspan', 'width', 'height', 'valign', 'bgcolor'],
        'table' => ['width', 'cellpadding', 'cellspacing', 'border', 'bgcolor', 'role'],
    ];
    private const STYLE = ['color', 'background', 'background-color', 'font', 'font-size', 'font-weight', 'font-family', 'font-style', 'text-align', 'text-decoration', 'line-height', 'letter-spacing', 'vertical-align', 'width', 'max-width', 'height', 'border', 'border-top', 'border-right', 'border-bottom', 'border-left', 'border-collapse', 'border-radius', 'border-color', 'border-width', 'border-style', 'margin', 'margin-top', 'margin-right', 'margin-bottom', 'margin-left', 'padding', 'padding-top', 'padding-right', 'padding-bottom', 'padding-left', 'display', 'list-style-type'];

    public static function clean(string $html): string
    {
        $html = trim(str_replace("\0", '', $html));

        if ($html === '') {
            return '';
        }

        $previous = libxml_use_internal_errors(true);
        $dom = new \DOMDocument('1.0', 'UTF-8');
        $dom->loadHTML('<?xml encoding="UTF-8"><div id="cc-root">' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD | LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $roots = (new \DOMXPath($dom))->query('//div[@id="cc-root"]');
        $root = $roots !== false ? $roots->item(0) : null;

        if (!$root instanceof \DOMElement) {
            return '';
        }

        self::walk($root);
        $out = '';

        foreach (iterator_to_array($root->childNodes) as $child) {
            $out .= $dom->saveHTML($child);
        }

        return trim($out);
    }

    private static function walk(\DOMNode $parent): void
    {
        foreach (iterator_to_array($parent->childNodes) as $node) {
            if ($node instanceof \DOMComment || $node instanceof \DOMProcessingInstruction || $node instanceof \DOMCdataSection) {
                $parent->removeChild($node);
                continue;
            }

            if (!$node instanceof \DOMElement) {
                continue;
            }

            $name = strtolower($node->nodeName);

            if (in_array($name, self::DROP, true)) {
                $parent->removeChild($node);
                continue;
            }

            if (!in_array($name, self::TAGS, true)) {
                // unknown tag: keep its content, drop the tag
                while ($node->firstChild !== null) {
                    $parent->insertBefore($node->firstChild, $node);
                }

                $parent->removeChild($node);
                self::walk($parent);

                return;
            }

            self::attributes($node, $name);
            self::walk($node);
        }
    }

    private static function attributes(\DOMElement $el, string $tag): void
    {
        $allowed = array_merge(self::ATTRS['*'], self::ATTRS[$tag] ?? []);

        foreach (iterator_to_array($el->attributes) as $attr) {
            $name = strtolower($attr->nodeName);
            $value = $attr->nodeValue ?? '';

            if (!in_array($name, $allowed, true)) {
                $el->removeAttribute($attr->nodeName);
                continue;
            }

            if ($name === 'href' && !self::url($value, ['http', 'https', 'mailto', 'tel'])) {
                $el->removeAttribute($attr->nodeName);
            } elseif ($name === 'src' && !self::url($value, ['http', 'https'])) {
                $el->removeAttribute($attr->nodeName);
            } elseif ($name === 'style') {
                $clean = self::style($value);
                $clean === '' ? $el->removeAttribute('style') : $el->setAttribute('style', $clean);
            } elseif ($name === 'target') {
                $el->setAttribute('target', '_blank');
            }
        }

        if ($tag === 'a' && $el->hasAttribute('href')) {
            $el->setAttribute('rel', 'noopener noreferrer');
        }
    }

    /** @param list<string> $schemes */
    private static function url(string $value, array $schemes): bool
    {
        $v = preg_replace('/[\x00-\x20\x7F]+/', '', $value) ?? '';

        return preg_match('/^([a-z][a-z0-9+.\-]*):/i', $v, $m) === 1 && in_array(strtolower($m[1]), $schemes, true) && strlen($v) <= 2000;
    }

    private static function style(string $value): string
    {
        $out = [];

        foreach (explode(';', $value) as $decl) {
            $parts = explode(':', $decl, 2);

            if (count($parts) !== 2) {
                continue;
            }

            $prop = strtolower(trim($parts[0]));
            $val = trim($parts[1]);

            if (!in_array($prop, self::STYLE, true) || $val === '' || strlen($val) > 200 || preg_match('/url\s*\(|expression|javascript|@import|behavio|binding|[\\\\<>]/i', $val)) {
                continue;
            }

            $out[] = $prop . ':' . $val;
        }

        return implode(';', $out);
    }
}
