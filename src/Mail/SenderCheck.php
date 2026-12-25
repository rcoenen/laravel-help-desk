<?php

namespace JeffersonGoncalves\HelpDesk\Mail;

class SenderCheck
{
    /**
     * @param  array<mixed>  $headers
     * @param  list<string>  $trustedAuthservIds
     */
    public static function evaluate(array $headers, string $fromAddress, array $trustedAuthservIds = []): SenderCheckResult
    {
        $trusted = self::normalizeTrustedIds($trustedAuthservIds);
        if ($trusted === []) {
            return SenderCheckResult::Unknown;
        }

        $fromDomain = self::extractEmailDomain($fromAddress);
        if ($fromDomain === null) {
            return SenderCheckResult::Unknown;
        }

        $bag = HeaderBag::from($headers);

        // Multiple headers with the same trusted authserv-id: only the TOP one counts,
        // so a forged header appended by the sender cannot override our receiving MTA.
        $seenAuthservIds = [];
        $hasPassed = false;
        $hasDmarcFail = false;

        $sources = [
            ['header' => 'authentication-results', 'isArc' => false],
            ['header' => 'arc-authentication-results', 'isArc' => true],
        ];

        foreach ($sources as $source) {
            foreach ($bag->all($source['header']) as $rawHeader) {
                $parsed = self::parseHeader($rawHeader, $source['isArc']);
                if ($parsed === null) {
                    continue;
                }

                $authservId = $parsed['authserv_id'];
                if (! isset($trusted[$authservId]) || isset($seenAuthservIds[$authservId])) {
                    continue;
                }

                $seenAuthservIds[$authservId] = true;

                foreach ($parsed['results'] as $entry) {
                    $method = $entry['method'];
                    $result = $entry['result'];
                    $props = $entry['props'];

                    if ($method === 'dmarc') {
                        if ($result === 'pass' && self::isDmarcAligned($props, $fromDomain)) {
                            $hasPassed = true;
                        } elseif ($result === 'fail') {
                            $hasDmarcFail = true;
                        }
                    } elseif ($method === 'dkim' && $result === 'pass') {
                        if (self::isDkimAligned($props, $fromDomain)) {
                            $hasPassed = true;
                        }
                    }
                    // SPF alone is intentionally ignored because forwarding breaks SPF.
                }
            }
        }

        if ($hasPassed) {
            return SenderCheckResult::Passed;
        }

        if ($hasDmarcFail) {
            return SenderCheckResult::Failed;
        }

        return SenderCheckResult::Unknown;
    }

    /**
     * @param  list<string>  $trustedAuthservIds
     * @return array<string, true>
     */
    private static function normalizeTrustedIds(array $trustedAuthservIds): array
    {
        $map = [];

        foreach ($trustedAuthservIds as $id) {
            $normalized = rtrim(strtolower(trim($id)), '.');
            if ($normalized !== '') {
                $map[$normalized] = true;
            }
        }

        return $map;
    }

    /**
     * Parse an Authentication-Results or ARC-Authentication-Results header value.
     *
     * @return array{authserv_id: string, results: list<array{method: string, result: string, props: array<string, list<string>>}>}|null
     */
    private static function parseHeader(string $rawHeader, bool $isArc): ?array
    {
        $stripped = self::stripComments($rawHeader);
        $clauses = self::splitClauses($stripped);

        if ($clauses === []) {
            return null;
        }

        $index = 0;

        if ($isArc && preg_match('/^i\s*=\s*\d+$/i', trim($clauses[0])) === 1) {
            $index = 1;
        }

        if (! isset($clauses[$index])) {
            return null;
        }

        $authservId = self::extractAuthservId($clauses[$index]);
        if ($authservId === null) {
            return null;
        }

        $results = [];

        for ($i = $index + 1, $count = count($clauses); $i < $count; $i++) {
            $entry = self::parseResultClause($clauses[$i]);
            if ($entry !== null) {
                $results[] = $entry;
            }
        }

        return [
            'authserv_id' => $authservId,
            'results' => $results,
        ];
    }

    /**
     * Replace RFC 5322 comments (including nested ones) with spaces while respecting quoted strings.
     */
    private static function stripComments(string $input): string
    {
        $length = strlen($input);
        $output = '';
        $inQuotes = false;
        $commentDepth = 0;

        for ($i = 0; $i < $length; $i++) {
            $char = $input[$i];

            if ($inQuotes) {
                $output .= $char;
                if ($char === '\\' && $i + 1 < $length) {
                    $i++;
                    $output .= $input[$i];
                } elseif ($char === '"') {
                    $inQuotes = false;
                }

                continue;
            }

            if ($commentDepth > 0) {
                if ($char === '\\' && $i + 1 < $length) {
                    $i++;
                } elseif ($char === '(') {
                    $commentDepth++;
                } elseif ($char === ')') {
                    $commentDepth--;
                    if ($commentDepth === 0) {
                        $output .= ' ';
                    }
                }

                continue;
            }

            if ($char === '(') {
                $commentDepth = 1;

                continue;
            }

            if ($char === '"') {
                $inQuotes = true;
            }

            $output .= $char;
        }

        return $output;
    }

    /**
     * Split on semicolons outside quoted strings.
     *
     * @return list<string>
     */
    private static function splitClauses(string $input): array
    {
        $length = strlen($input);
        $clauses = [];
        $current = '';
        $inQuotes = false;

        for ($i = 0; $i < $length; $i++) {
            $char = $input[$i];

            if ($inQuotes) {
                $current .= $char;
                if ($char === '\\' && $i + 1 < $length) {
                    $i++;
                    $current .= $input[$i];
                } elseif ($char === '"') {
                    $inQuotes = false;
                }

                continue;
            }

            if ($char === '"') {
                $inQuotes = true;
                $current .= $char;
            } elseif ($char === ';') {
                $trimmed = trim($current);
                if ($trimmed !== '') {
                    $clauses[] = $trimmed;
                }
                $current = '';
            } else {
                $current .= $char;
            }
        }

        $trimmed = trim($current);
        if ($trimmed !== '') {
            $clauses[] = $trimmed;
        }

        return $clauses;
    }

    private static function extractAuthservId(string $clause): ?string
    {
        $tokens = self::tokenize($clause);
        if ($tokens === []) {
            return null;
        }

        $id = rtrim(strtolower(trim($tokens[0])), '.');
        if ($id === '' || str_contains($id, '=')) {
            return null;
        }

        return $id;
    }

    /**
     * @return array{method: string, result: string, props: array<string, list<string>>}|null
     */
    private static function parseResultClause(string $clause): ?array
    {
        $pairs = self::parseKeyValuePairs($clause);
        if ($pairs === []) {
            return null;
        }

        $first = array_shift($pairs);
        $method = strtolower($first[0]);
        $result = strtolower($first[1]);

        // Strip optional RFC 8601 method version suffix, e.g. "dkim/1".
        $slashPos = strpos($method, '/');
        if ($slashPos !== false) {
            $method = trim(substr($method, 0, $slashPos));
        }

        if ($method === '' || $result === '') {
            return null;
        }

        $props = [];
        foreach ($pairs as [$key, $value]) {
            $props[strtolower($key)][] = $value;
        }

        return [
            'method' => $method,
            'result' => $result,
            'props' => $props,
        ];
    }

    /**
     * Linear-time parser for `key = value` pairs allowing quoted values and spaces around `=`.
     *
     * @return list<array{0: string, 1: string}>
     */
    private static function parseKeyValuePairs(string $clause): array
    {
        $length = strlen($clause);
        $pairs = [];
        $i = 0;

        while ($i < $length) {
            while ($i < $length && self::isWhitespace($clause[$i])) {
                $i++;
            }

            if ($i >= $length) {
                break;
            }

            $keyStart = $i;
            while ($i < $length && $clause[$i] !== '=' && ! self::isWhitespace($clause[$i])) {
                $i++;
            }

            $key = substr($clause, $keyStart, $i - $keyStart);

            while ($i < $length && self::isWhitespace($clause[$i])) {
                $i++;
            }

            if ($i >= $length || $clause[$i] !== '=') {
                // Skip token that is not a key=value pair.
                continue;
            }

            $i++; // consume '='

            while ($i < $length && self::isWhitespace($clause[$i])) {
                $i++;
            }

            $value = self::readValue($clause, $i);

            if ($key !== '') {
                $pairs[] = [$key, $value];
            }
        }

        return $pairs;
    }

    private static function readValue(string $input, int &$index): string
    {
        $length = strlen($input);
        if ($index >= $length) {
            return '';
        }

        if ($input[$index] === '"') {
            $index++;
            $value = '';

            while ($index < $length) {
                $char = $input[$index];
                $index++;

                if ($char === '\\' && $index < $length) {
                    $value .= $input[$index];
                    $index++;
                } elseif ($char === '"') {
                    break;
                } else {
                    $value .= $char;
                }
            }

            return $value;
        }

        $start = $index;
        while ($index < $length && ! self::isWhitespace($input[$index])) {
            $index++;
        }

        return substr($input, $start, $index - $start);
    }

    /**
     * @return list<string>
     */
    private static function tokenize(string $input): array
    {
        $length = strlen($input);
        $tokens = [];
        $i = 0;

        while ($i < $length) {
            while ($i < $length && self::isWhitespace($input[$i])) {
                $i++;
            }

            if ($i >= $length) {
                break;
            }

            $tokens[] = self::readValue($input, $i);
        }

        return $tokens;
    }

    private static function isWhitespace(string $char): bool
    {
        return $char === ' ' || $char === "\t" || $char === "\r" || $char === "\n";
    }

    /**
     * @param  array<string, list<string>>  $props
     */
    private static function isDmarcAligned(array $props, string $fromDomain): bool
    {
        $values = $props['header.from'] ?? [];
        if (count($values) !== 1) {
            return false;
        }

        $candidate = self::extractDomainOrEmailDomain($values[0]);

        return $candidate !== null && self::isEqualOrParentDomain($candidate, $fromDomain);
    }

    /**
     * @param  array<string, list<string>>  $props
     */
    private static function isDkimAligned(array $props, string $fromDomain): bool
    {
        $dValues = $props['header.d'] ?? [];
        $iValues = $props['header.i'] ?? [];

        if ($dValues === [] && $iValues === []) {
            return false;
        }

        if (count($dValues) > 1 || count($iValues) > 1) {
            return false;
        }

        if ($dValues !== []) {
            $dDomain = self::normalizeDomain($dValues[0]);
            if ($dDomain === null || ! self::isEqualOrParentDomain($dDomain, $fromDomain)) {
                return false;
            }
        }

        if ($iValues !== []) {
            $iDomain = self::extractDomainFromAuid($iValues[0]);
            if ($iDomain === null || ! self::isEqualOrParentDomain($iDomain, $fromDomain)) {
                return false;
            }
        }

        return true;
    }

    private static function isEqualOrParentDomain(string $candidate, string $fromDomain): bool
    {
        if ($candidate === $fromDomain) {
            return true;
        }

        // Prevent a bare TLD (e.g. header.d=com) from matching every domain beneath it.
        if (! str_contains($candidate, '.')) {
            return false;
        }

        return str_ends_with($fromDomain, '.'.$candidate);
    }

    private static function extractEmailDomain(string $address): ?string
    {
        $trimmed = trim($address);
        if ($trimmed === '') {
            return null;
        }

        if (str_contains($trimmed, '<') || str_contains($trimmed, '>')) {
            if (substr_count($trimmed, '<') !== 1 || substr_count($trimmed, '>') !== 1) {
                return null;
            }

            $start = strpos($trimmed, '<');
            $end = strpos($trimmed, '>');
            if ($start === false || $end === false || $end <= $start) {
                return null;
            }

            $trimmed = trim(substr($trimmed, $start + 1, $end - $start - 1));
        }

        if (substr_count($trimmed, '@') !== 1) {
            return null;
        }

        [$local, $domain] = explode('@', $trimmed, 2);
        if (trim($local) === '') {
            return null;
        }

        return self::normalizeDomain($domain);
    }

    private static function extractDomainOrEmailDomain(string $value): ?string
    {
        if (str_contains($value, '@')) {
            return self::extractEmailDomain($value);
        }

        return self::normalizeDomain($value);
    }

    private static function extractDomainFromAuid(string $value): ?string
    {
        $trimmed = trim($value);
        if (substr_count($trimmed, '@') !== 1) {
            return null;
        }

        [, $domain] = explode('@', $trimmed, 2);

        return self::normalizeDomain($domain);
    }

    private static function normalizeDomain(string $domain): ?string
    {
        $normalized = strtolower(trim($domain));

        if (str_ends_with($normalized, '.')) {
            $normalized = substr($normalized, 0, -1);
        }

        if ($normalized === '' || strlen($normalized) > 253 || str_contains($normalized, '..')) {
            return null;
        }

        if (preg_match('/^[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?$/', $normalized) !== 1) {
            return null;
        }

        return $normalized;
    }
}
