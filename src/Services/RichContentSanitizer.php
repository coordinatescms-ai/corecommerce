<?php

namespace App\Services;

/** Keeps the small HTML subset supported by the content editor and drops active content. */
final class RichContentSanitizer
{
    private const ALLOWED = ['p', 'h2', 'h3', 'strong', 'b', 'em', 'i', 'u', 'ul', 'ol', 'li', 'a', 'img', 'br', 'blockquote', 'hr'];
    private const DROP_WITH_CONTENT = ['script', 'style', 'iframe', 'object', 'embed', 'svg', 'math', 'form', 'input', 'button', 'textarea', 'select', 'video', 'audio', 'template'];

    public function sanitize(string $html): string
    {
        if (!class_exists(\DOMDocument::class)) {
            return htmlspecialchars(strip_tags($html), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        }

        $previous = libxml_use_internal_errors(true);
        $document = new \DOMDocument('1.0', 'UTF-8');
        $document->loadHTML('<?xml encoding="UTF-8"><!DOCTYPE html><html><body><div id="content-root">' . $html . '</div></body></html>', LIBXML_NONET | LIBXML_HTML_NODEFDTD);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $root = $document->getElementById('content-root');

        if (!$root instanceof \DOMElement) {
            return '';
        }

        foreach (iterator_to_array($root->childNodes) as $child) {
            $this->clean($child);
        }

        $result = '';

        foreach ($root->childNodes as $child) {
            $result .= $document->saveHTML($child);
        }

        return $result;
    }

    private function clean(\DOMNode $node): void
    {
        // Only elements and text may stay. A comment, a processing instruction or a CDATA block is dropped: its text is never
        // checked, and a browser reads "<!-->" or "--!>" as the end of a comment where libxml does not, so what the sanitizer
        // saw as a comment becomes live HTML on the page.
        if (!$node instanceof \DOMElement && (!$node instanceof \DOMText || $node instanceof \DOMCdataSection)) {
            $node->parentNode?->removeChild($node);

            return;
        }

        if ($node instanceof \DOMElement) {
            $tag = strtolower($node->tagName);

            if (in_array($tag, self::DROP_WITH_CONTENT, true)) {
                $node->parentNode?->removeChild($node);

                return;
            }

            if (!in_array($tag, self::ALLOWED, true)) {
                $parent = $node->parentNode;

                if ($parent !== null) {
                    foreach (iterator_to_array($node->childNodes) as $child) {
                        $this->clean($child);
                    }

                    while ($node->firstChild !== null) {
                        $parent->insertBefore($node->firstChild, $node);
                    }

                    $parent->removeChild($node);
                }

                return;
            }

            $href = $tag === 'a' ? $this->safeHref($node->getAttribute('href')) : null;
            $src = $tag === 'img' ? $this->safeImage($node->getAttribute('src')) : null;
            $alt = $tag === 'img' ? mb_substr(trim($node->getAttribute('alt')), 0, 250) : '';
            $title = $node->hasAttribute('title') ? mb_substr(trim($node->getAttribute('title')), 0, 250) : null;

            while ($node->attributes->length > 0) {
                $node->removeAttributeNode($node->attributes->item(0));
            }

            if ($tag === 'a' && $href !== null) {
                $node->setAttribute('href', $href);
            }

            if ($tag === 'img') {
                if ($src === null) {
                    $node->parentNode?->removeChild($node);

                    return;
                }

                $node->setAttribute('src', $src);
                $node->setAttribute('alt', $alt);
                $node->setAttribute('loading', 'lazy');
            }

            if ($title !== null && $title !== '') {
                $node->setAttribute('title', $title);
            }
        }

        foreach (iterator_to_array($node->childNodes) as $child) {
            $this->clean($child);
        }
    }

    private function safeHref(string $href): ?string
    {
        $href = trim($href);

        if ($href === '' || preg_match('/[\x00-\x20\x7f]/', $href)) {
            return null;
        }

        if (preg_match('#^(https?://|mailto:|tel:)#i', $href) || str_starts_with($href, '#')) {
            return mb_substr($href, 0, 2048);
        }

        return str_starts_with($href, '/') && !str_starts_with($href, '//') ? mb_substr($href, 0, 2048) : null;
    }

    private function safeImage(string $src): ?string
    {
        return preg_match('#^/uploads/content/[a-f0-9]{32}\.(?:jpg|png|webp)$#', $src) ? $src : null;
    }
}
