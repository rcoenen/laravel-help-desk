<?php

namespace JeffersonGoncalves\HelpDesk\Mail;

class AutomaticReplyDetector
{
    /**
     * @var list<string>
     */
    private const BULK_PRECEDENCES = ['bulk', 'junk', 'list', 'auto_reply'];

    /**
     * @var list<string>
     */
    private const SYSTEM_LOCAL_PARTS = ['mailer-daemon', 'postmaster'];

    /**
     * @var list<string>
     */
    private const FALSY_VALUES = ['no', 'false', '0', 'off'];

    /**
     * @param  array<mixed>  $headers
     */
    public static function isAutomatic(array $headers, ?string $from = null): bool
    {
        $bag = HeaderBag::from($headers);

        if (self::hasAutoSubmitted($bag)) {
            return true;
        }

        if (self::hasTruthyHeader($bag, 'x-autoreply') || self::hasTruthyHeader($bag, 'x-autorespond')) {
            return true;
        }

        if (self::hasBulkPrecedence($bag)) {
            return true;
        }

        // X-Auto-Response-Suppress is intentionally NOT treated as proof by itself.

        if (self::hasListHeaderWithPrecedence($bag)) {
            return true;
        }

        if (self::hasEmptyReturnPath($bag)) {
            return true;
        }

        if ($from !== null && self::isSystemSender($from)) {
            return true;
        }

        foreach ($bag->all('from') as $fromHeader) {
            if (self::isSystemSender($fromHeader)) {
                return true;
            }
        }

        return false;
    }

    private static function hasAutoSubmitted(HeaderBag $bag): bool
    {
        foreach ($bag->all('auto-submitted') as $value) {
            $token = self::leadingToken($value);
            if ($token !== '' && $token !== 'no') {
                return true;
            }
        }

        return false;
    }

    private static function hasTruthyHeader(HeaderBag $bag, string $name): bool
    {
        foreach ($bag->all($name) as $value) {
            $normalized = strtolower(trim($value));
            if ($normalized !== '' && ! in_array($normalized, self::FALSY_VALUES, true)) {
                return true;
            }
        }

        return false;
    }

    private static function hasBulkPrecedence(HeaderBag $bag): bool
    {
        foreach ($bag->all('precedence') as $value) {
            $token = self::leadingToken($value);
            if (in_array($token, self::BULK_PRECEDENCES, true)) {
                return true;
            }
        }

        return false;
    }

    private static function hasListHeaderWithPrecedence(HeaderBag $bag): bool
    {
        $hasListHeader = self::hasNonEmptyValue($bag, 'list-id')
            || self::hasNonEmptyValue($bag, 'list-unsubscribe');

        return $hasListHeader && self::hasNonEmptyValue($bag, 'precedence');
    }

    private static function hasNonEmptyValue(HeaderBag $bag, string $name): bool
    {
        foreach ($bag->all($name) as $value) {
            if (trim($value) !== '') {
                return true;
            }
        }

        return false;
    }

    private static function hasEmptyReturnPath(HeaderBag $bag): bool
    {
        foreach ($bag->all('return-path') as $value) {
            if (preg_match('/^<\s*>$/', trim($value)) === 1) {
                return true;
            }
        }

        return false;
    }

    private static function isSystemSender(string $sender): bool
    {
        $address = trim($sender);
        if ($address === '') {
            return false;
        }

        if (str_contains($address, '<') && str_contains($address, '>')) {
            $start = strpos($address, '<');
            $end = strpos($address, '>');
            if ($start !== false && $end !== false && $end > $start) {
                $address = trim(substr($address, $start + 1, $end - $start - 1));
            }
        }

        $atPos = strrpos($address, '@');
        $localPart = $atPos !== false ? substr($address, 0, $atPos) : $address;
        $localPart = strtolower(trim($localPart, " \t\"'"));

        return in_array($localPart, self::SYSTEM_LOCAL_PARTS, true);
    }

    private static function leadingToken(string $value): string
    {
        $parts = preg_split('/[\s;(]/', trim($value), 2);

        return strtolower($parts[0] ?? '');
    }
}
