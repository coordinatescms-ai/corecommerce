<?php

declare(strict_types=1);

namespace Modules\Mailer\Marketing;

/**
 * Builds the letter of a campaign: the subject, the plain-text part and the HTML part (always both, so every mail program can show it).
 *  - format "text": the text of the administrator is put into a neat frame of the shop;
 *  - format "html": the HTML of the administrator is cleaned (HtmlSanitizer) and put into the same frame.
 * The unsubscribe line is added to both parts by this class; the administrator cannot remove it.
 */
final class CampaignMail
{
    private ?\Twig\Environment $twig = null;

    /**
     * @param array{subject:string,body:string,format?:string} $campaign
     * @return array{subject:string,text:string,html:string}
     */
    public function build(array $campaign, string $store, string $locale, string $unsubscribeUrl, string $lead, string $label, string $footerText): array
    {
        $isHtml = ($campaign['format'] ?? 'text') === 'html';
        $body = (string) $campaign['body'];

        if ($isHtml) {
            $content = HtmlSanitizer::clean($body);
            $text = self::htmlToText($content);
        } else {
            $text = trim(str_replace("\r", '', $body));
            $content = self::textToHtml($text);
        }

        $html = $this->twig()->render('campaign.twig', [
            'subject' => (string) $campaign['subject'], 'store' => $store, 'content' => $content, 'lead' => $lead, 'unsubscribe_label' => $label,
            'unsubscribe_url' => $unsubscribeUrl, 'lang' => preg_match('/^[a-z]{2}/', $locale) ? substr($locale, 0, 2) : 'en',
        ]);

        return ['subject' => (string) $campaign['subject'], 'text' => $text . "\n\n-- \n" . $footerText, 'html' => $html];
    }

    public static function textToHtml(string $text): string
    {
        $paragraphs = [];

        foreach (preg_split('/\n{2,}/', trim($text)) ?: [] as $block) {
            $safe = htmlspecialchars($block, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $safe = (string) preg_replace('~(https?://[^\s<]+)~', '<a href="$1" style="color:#2563eb;">$1</a>', $safe);
            $paragraphs[] = '<p style="margin:0 0 14px 0;">' . nl2br($safe, false) . '</p>';
        }

        return implode("\n", $paragraphs);
    }

    /** A readable plain-text copy of cleaned HTML: links as "text (address)", list items with bullets. */
    public static function htmlToText(string $html): string
    {
        $t = (string) preg_replace_callback('~<a\s[^>]*href="([^"]*)"[^>]*>(.*?)</a>~is', static function (array $m): string {
            $label = trim(strip_tags($m[2]));
            $url = html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');

            return $label === '' || $label === $url ? $url : $label . ' (' . $url . ')';
        }, $html);
        $t = (string) preg_replace('~<br\s*/?>~i', "\n", $t);
        $t = (string) preg_replace('~<li[^>]*>~i', "\n• ", $t);
        $t = (string) preg_replace('~</(p|div|h[1-6]|tr|ul|ol|table|blockquote)>~i', "\n\n", $t);
        $t = html_entity_decode(strip_tags($t), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $t = (string) preg_replace("/[ \t]+\n/", "\n", $t);

        return trim((string) preg_replace("/\n{3,}/", "\n\n", $t));
    }

    private function twig(): \Twig\Environment
    {
        return $this->twig ??= new \Twig\Environment(new \Twig\Loader\FilesystemLoader(dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'views' . DIRECTORY_SEPARATOR . 'email'), ['autoescape' => 'html', 'strict_variables' => true]);
    }
}
