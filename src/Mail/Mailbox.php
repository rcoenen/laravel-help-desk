<?php

namespace JeffersonGoncalves\HelpDesk\Mail;

/**
 * One mailbox of RFC 5322, as a From header has it: `jane@example.com` or
 * `"Doe, Jane" <jane@example.com>`.
 */
class Mailbox
{
    // Dots are not checked: some providers gave out addresses like a..b@.
    private const LOCAL_PART = '[^\s\p{Cc}()<>\[\]:;@\\\\,"]+';

    private const DOMAIN_LABEL = '[\p{L}\p{N}](?:[\p{L}\p{M}\p{N}-]*[\p{L}\p{M}\p{N}])?';

    public function __construct(
        public readonly string $address,
        public readonly ?string $name = null,
    ) {}

    /**
     * Null for anything that is not exactly one mailbox. Which address to take
     * is never guessed: another reader, such as the server that checked the
     * sender, may guess differently.
     */
    public static function parse(string $value): ?self
    {
        $value = trim(preg_replace('/\r?\n(?=[ \t])/', '', $value) ?? '');
        $words = '';
        $unquoted = '';
        $quoted = false;
        $address = null;

        for ($i = 0, $length = strlen($value); $i < $length; $i++) {
            $char = $value[$i];

            if ($char === '(') {
                $end = self::endOfComment($value, $i);

                if ($end === null) {
                    return null;
                }

                $i = $end;
                $words .= ' ';

                continue;
            }

            if ($address !== null) {
                if ($char !== ' ' && $char !== "\t") {
                    return null;
                }

                continue;
            }

            if ($char === '"') {
                if (! preg_match('/\G"((?:\\\\.|[^"\\\\])*)"/s', $value, $matches, 0, $i)) {
                    return null;
                }

                $quoted = true;
                $words .= preg_replace('/\\\\(.)/s', '$1', $matches[1]);
                $i += strlen($matches[0]) - 1;
            } elseif ($char === '<') {
                $end = strpos($value, '>', $i);
                $address = $end === false ? null : self::address(substr($value, $i + 1, $end - $i - 1));

                if ($address === null) {
                    return null;
                }

                $i = $end;
            } elseif (str_contains('>,;:)', $char)) {
                return null;
            } else {
                $words .= $char;
                $unquoted .= $char;
            }
        }

        $words = trim(preg_replace('/\s+/', ' ', $words) ?? '');

        if ($address === null) {
            $address = $quoted ? null : self::address($words);

            return $address === null ? null : new self($address);
        }

        // Many programs write the address as the name too. A different one
        // there is only a name when it is in quotes.
        if (str_contains($unquoted, '@') && strcasecmp(trim($unquoted, " \t'"), $address) !== 0) {
            return null;
        }

        return new self($address, $words === '' ? null : $words);
    }

    private static function address(string $value): ?string
    {
        $value = trim($value);
        $pattern = '/^'.self::LOCAL_PART.'@'.self::DOMAIN_LABEL.'(?:\.'.self::DOMAIN_LABEL.')*$/Du';

        return strlen($value) <= 254 && preg_match($pattern, $value) === 1 ? $value : null;
    }

    /** Comments may hold comments. */
    private static function endOfComment(string $value, int $start): ?int
    {
        for ($i = $start, $depth = 0, $length = strlen($value); $i < $length; $i++) {
            if ($value[$i] === '\\') {
                $i++;
            } elseif ($value[$i] === '(') {
                $depth++;
            } elseif ($value[$i] === ')' && --$depth === 0) {
                return $i;
            }
        }

        return null;
    }
}
