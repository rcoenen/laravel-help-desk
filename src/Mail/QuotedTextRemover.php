<?php

namespace JeffersonGoncalves\HelpDesk\Mail;

class QuotedTextRemover
{
    private const MAX_MARKER_LINE_LENGTH = 500;

    private const MAX_HEADER_SCAN_LINES = 8;

    private const SEPARATOR_PATTERN = '/^-{2,}[\s\x{00A0}]*(?:original message|oorspronkelijk bericht|urspr[uü]ngliche nachricht|message d[\'’]origine|message original|mensaje original|mensagem original)[\s\x{00A0}]*-{2,}$/iu';

    private const DIVIDER_LINE_PATTERN = '/^_{10,}$/';

    private const DATE_TIME_PATTERN = '/\b(?:19|20)\d{2}\b|\b\d{1,2}[\/\-.]\d{1,2}[\/\-.]\d{2,4}\b|\b\d{1,2}:\d{2}\b/';

    private const INTRO_PATTERN = '/^(?:on|op|am|le|el|em|no[\s\x{00A0}]+dia)[\s\x{00A0}]+/iu';

    private const OUTLOOK_FROM_PATTERN = '/^(?:from|van|von|de|da)[\s\x{00A0}]*:[\s\x{00A0}]*\S/iu';

    private const OUTLOOK_SENT_PATTERN = '/^(?:sent|verzonden|gesendet|envoy[eé]|enviado(?:[\s\x{00A0}]+(?:el|em))?|enviada)[\s\x{00A0}]*:[\s\x{00A0}]*\S/iu';

    private const OUTLOOK_DATE_PATTERN = '/^(?:date|datum|fecha|data)[\s\x{00A0}]*:[\s\x{00A0}]*\S/iu';

    private const OUTLOOK_OTHER_HEADER_PATTERN = '/^(?:to|aan|an|à|a|cc|kopien|copie|c[oó]pia|subject|onderwerp|betreff|objet|asunto|assunto)[\s\x{00A0}]*:[\s\x{00A0}]*\S/iu';

    public static function strip(string $text): string
    {
        if (trim($text) === '') {
            return $text;
        }

        $normalized = str_replace(["\r\n", "\r"], "\n", $text);
        $lines = explode("\n", $normalized);
        $count = count($lines);
        [$lastQuotedIndex, $lastUnquotedIndex] = self::indexTailBoundaries($lines);
        $cutIndex = null;

        for ($i = 0; $i < $count; $i++) {
            $trimmed = trim($lines[$i]);

            if ($trimmed === '') {
                continue;
            }

            if (strlen($trimmed) > self::MAX_MARKER_LINE_LENGTH) {
                if (self::isQuotedLine($trimmed) && self::isTailAllQuoted($i, $lastQuotedIndex, $lastUnquotedIndex)) {
                    $cutIndex = $i;
                    break;
                }

                continue;
            }

            // 1. Classic "-----Original Message-----" / localized banner.
            if (self::isOriginalMessageSeparator($trimmed)) {
                $next = self::nextNonBlankIndex($lines, $i + 1);
                if ($next !== null && (
                    self::startsOutlookHeaderBlock($lines, $next, hasSeparator: true)
                    || self::isTailAllQuoted($next, $lastQuotedIndex, $lastUnquotedIndex)
                )) {
                    $cutIndex = $i;
                    break;
                }
            }

            // 2. Outlook underscore divider immediately before a header block.
            if (preg_match(self::DIVIDER_LINE_PATTERN, $trimmed) === 1) {
                $next = self::nextNonBlankIndex($lines, $i + 1);
                if ($next !== null && self::startsOutlookHeaderBlock($lines, $next, hasSeparator: true)) {
                    $cutIndex = $i;
                    break;
                }
            }

            // 3. Outlook header block without a separator line.
            if (self::startsOutlookHeaderBlock($lines, $i, hasSeparator: false)) {
                $cutIndex = $i;
                break;
            }

            // 4. Single-line attribution ("On ... wrote:", "Op ... schreef ...:", etc.).
            if (self::isAttributionLine($trimmed)) {
                if (self::isTailAllQuoted($i + 1, $lastQuotedIndex, $lastUnquotedIndex)) {
                    $cutIndex = $i;
                    break;
                }
            }

            // 5. Two-line wrapped attribution.
            if (! str_ends_with($trimmed, ':') && self::startsWithIntro($trimmed) && $i + 1 < $count) {
                $nextTrimmed = trim($lines[$i + 1]);
                if (
                    $nextTrimmed !== ''
                    && ! self::isQuotedLine($nextTrimmed)
                    && str_ends_with($nextTrimmed, ':')
                    && strlen($trimmed) + 1 + strlen($nextTrimmed) <= self::MAX_MARKER_LINE_LENGTH
                ) {
                    $joined = $trimmed.' '.$nextTrimmed;
                    if (self::isAttributionLine($joined) && self::isTailAllQuoted($i + 2, $lastQuotedIndex, $lastUnquotedIndex)) {
                        $cutIndex = $i;
                        break;
                    }
                }
            }

            // 6. Trailing '>' quoted block without a recognized attribution header.
            if (self::isQuotedLine($trimmed) && self::isTailAllQuoted($i, $lastQuotedIndex, $lastUnquotedIndex)) {
                $cutIndex = $i;
                break;
            }
        }

        if ($cutIndex === null) {
            return $text;
        }

        $remaining = trim(implode("\n", array_slice($lines, 0, $cutIndex)));

        return $remaining === '' ? $text : $remaining;
    }

    private static function isOriginalMessageSeparator(string $trimmed): bool
    {
        return str_starts_with($trimmed, '--')
            && preg_match(self::SEPARATOR_PATTERN, $trimmed) === 1;
    }

    private static function startsWithIntro(string $trimmed): bool
    {
        return preg_match(self::INTRO_PATTERN, $trimmed) === 1;
    }

    private static function isAttributionLine(string $line): bool
    {
        if (strlen($line) > self::MAX_MARKER_LINE_LENGTH || ! str_ends_with($line, ':')) {
            return false;
        }

        if (! self::startsWithIntro($line)) {
            return false;
        }

        if (preg_match(self::DATE_TIME_PATTERN, $line) !== 1) {
            return false;
        }

        // English: On ... wrote:
        if (preg_match('/^on[\s\x{00A0}]+.+\bwrote[\s\x{00A0}]*:$/iu', $line) === 1) {
            return true;
        }

        // Dutch: Op ... schreef ...: / Op ... heeft ... geschreven:
        if (preg_match('/^op[\s\x{00A0}]+.+\b(?:schreef(?:[\s\x{00A0}]+.{0,200})?|heeft[\s\x{00A0}]+.{1,200}\bgeschreven)[\s\x{00A0}]*:$/iu', $line) === 1) {
            return true;
        }

        // German: Am ... schrieb ...: / ... geschrieben:
        if (preg_match('/^am[\s\x{00A0}]+.+\b(?:schrieb(?:[\s\x{00A0}]+.{0,200})?|geschrieben)[\s\x{00A0}]*:$/iu', $line) === 1) {
            return true;
        }

        // French: Le ... a écrit :
        if (preg_match('/^le[\s\x{00A0}]+.+\ba[\s\x{00A0}]+[eé]crit[\s\x{00A0}]*:$/iu', $line) === 1) {
            return true;
        }

        // Spanish: El ... escribió:
        if (preg_match('/^el[\s\x{00A0}]+.+\bescribi[oó](?:[\s\x{00A0}]+.{0,200})?[\s\x{00A0}]*:$/iu', $line) === 1) {
            return true;
        }

        // Portuguese: Em ... escreveu: / No dia ... escreveu:
        if (preg_match('/^(?:em|no[\s\x{00A0}]+dia)[\s\x{00A0}]+.+\bescreveu(?:[\s\x{00A0}]+.{0,200})?[\s\x{00A0}]*:$/iu', $line) === 1) {
            return true;
        }

        return false;
    }

    /**
     * @param  list<string>  $lines
     */
    private static function startsOutlookHeaderBlock(array $lines, int $startIndex, bool $hasSeparator): bool
    {
        $first = trim($lines[$startIndex] ?? '');
        if ($first === '' || strlen($first) > self::MAX_MARKER_LINE_LENGTH) {
            return false;
        }

        if (preg_match(self::OUTLOOK_FROM_PATTERN, $first) !== 1) {
            return false;
        }

        $hasSent = false;
        $hasDate = false;
        $otherCount = 0;
        $headerCount = 1;
        $fromHasEmail = str_contains($first, '@');

        $limit = min(count($lines), $startIndex + self::MAX_HEADER_SCAN_LINES);

        for ($j = $startIndex + 1; $j < $limit; $j++) {
            $raw = $lines[$j];
            $trimmed = trim($raw);

            if ($trimmed === '') {
                break;
            }

            if (strlen($trimmed) > self::MAX_MARKER_LINE_LENGTH) {
                break;
            }

            if (preg_match(self::OUTLOOK_SENT_PATTERN, $trimmed) === 1) {
                $hasSent = true;
                $headerCount++;
            } elseif (preg_match(self::OUTLOOK_DATE_PATTERN, $trimmed) === 1) {
                $hasDate = true;
                $headerCount++;
            } elseif (preg_match(self::OUTLOOK_OTHER_HEADER_PATTERN, $trimmed) === 1) {
                $otherCount++;
                $headerCount++;
            } elseif ($raw[0] === ' ' || $raw[0] === "\t") {
                // Indented continuation of the previous header line.
                continue;
            } else {
                break;
            }
        }

        if ($hasSent) {
            return $headerCount >= 3 || $hasSeparator || $fromHasEmail;
        }

        if ($hasDate && $otherCount >= 1) {
            return true;
        }

        return false;
    }

    private static function isQuotedLine(string $trimmed): bool
    {
        return str_starts_with($trimmed, '>');
    }

    /**
     * Precompute the last quoted and last unquoted non-blank line indexes so tail checks run in O(1).
     *
     * @param  list<string>  $lines
     * @return array{0: int, 1: int}
     */
    private static function indexTailBoundaries(array $lines): array
    {
        $lastQuotedIndex = -1;
        $lastUnquotedIndex = -1;

        for ($i = count($lines) - 1; $i >= 0; $i--) {
            $trimmed = trim($lines[$i]);
            if ($trimmed === '') {
                continue;
            }

            if (self::isQuotedLine($trimmed)) {
                if ($lastQuotedIndex === -1) {
                    $lastQuotedIndex = $i;
                }
            } elseif ($lastUnquotedIndex === -1) {
                $lastUnquotedIndex = $i;
            }

            if ($lastQuotedIndex !== -1 && $lastUnquotedIndex !== -1) {
                break;
            }
        }

        return [$lastQuotedIndex, $lastUnquotedIndex];
    }

    private static function isTailAllQuoted(int $startIndex, int $lastQuotedIndex, int $lastUnquotedIndex): bool
    {
        return $lastQuotedIndex >= $startIndex && $lastUnquotedIndex < $startIndex;
    }

    /**
     * @param  list<string>  $lines
     */
    private static function nextNonBlankIndex(array $lines, int $startIndex): ?int
    {
        $count = count($lines);

        for ($i = $startIndex; $i < $count; $i++) {
            if (trim($lines[$i]) !== '') {
                return $i;
            }
        }

        return null;
    }
}
