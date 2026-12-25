<?php

namespace JeffersonGoncalves\HelpDesk\Mail;

use Illuminate\Support\Arr;

class AddressList
{
    /**
     * The bare, lowercase addresses in header values or lists of them, each
     * once: '"Doe, Jane" <Jane@Example.com>, x@example.com' gives two.
     *
     * @return list<string>
     */
    public static function parse(mixed $value): array
    {
        $addresses = [];

        foreach (Arr::flatten(Arr::wrap($value)) as $line) {
            if (! is_string($line)) {
                continue;
            }

            // A display name may hold a comma or even an address of its own.
            $line = preg_replace('/"(?:\\\\.|[^"\\\\])*"/', '', $line) ?? $line;

            foreach (preg_split('/[,;]/', $line) ?: [] as $part) {
                $address = preg_match('/<([^<>]+)>/', $part, $matches) ? $matches[1] : $part;
                $address = mb_strtolower(trim($address));

                if (preg_match('/^[^\s@]+@[^\s@]+$/', $address)) {
                    $addresses[] = $address;
                }
            }
        }

        return array_values(array_unique($addresses));
    }
}
