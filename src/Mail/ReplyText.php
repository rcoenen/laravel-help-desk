<?php

namespace JeffersonGoncalves\HelpDesk\Mail;

use Illuminate\Support\HtmlString;

/**
 * Turns the stored HTML of a comment into text that is safe in a mail.
 */
class ReplyText
{
    public static function fromHtml(string $body): string
    {
        $text = (string) preg_replace('#<(script|style)\b.*?</\1\s*>#is', '', $body);

        if ($text !== strip_tags($text)) {
            // In HTML a line break in the source means nothing.
            $text = (string) preg_replace('/\s+/', ' ', $text);
            $text = (string) preg_replace_callback(
                '#<a\b[^>]*\bhref\s*=\s*(["\'])(.*?)\1[^>]*>(.*?)</a\s*>#i',
                function (array $match): string {
                    $label = trim(strip_tags($match[3]));

                    return $label === '' || $label === $match[2] ? $match[2] : "{$label} ({$match[2]})";
                },
                $text,
            );
            $text = (string) preg_replace('#<li\b[^>]*>\s*(<p\b[^>]*>)?#i', "\n- ", $text);
            $text = (string) preg_replace('#</p>\s*</li>#i', '</li>', $text);
            $text = (string) preg_replace('#<br\b[^>]*>|</(div|tr)\s*>#i', "\n", $text);
            $text = (string) preg_replace('#</(p|h[1-6]|ul|ol|blockquote|pre|table)\s*>#i', "\n\n", $text);
        }

        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5);
        $text = str_replace(["\r\n", "\r", "\u{00A0}"], ["\n", "\n", ' '], $text);
        $text = (string) preg_replace('/[ \t]*\n[ \t]*/', "\n", $text);

        return trim((string) preg_replace('/\n{3,}/', "\n\n", $text));
    }

    /**
     * As one line of a mail message. Escaped, and without an empty line in the
     * source, because Markdown would format whatever follows one.
     */
    public static function asMailLine(string $body): HtmlString
    {
        return new HtmlString("<div>\n".nl2br(e(self::fromHtml($body)), false)."\n</div>");
    }
}
