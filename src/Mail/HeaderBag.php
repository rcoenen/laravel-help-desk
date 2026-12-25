<?php

namespace JeffersonGoncalves\HelpDesk\Mail;

use Stringable;

class HeaderBag
{
    /**
     * @var array<string, list<string>>
     */
    private array $headers = [];

    /**
     * @param  array<mixed>  $headers
     */
    public function __construct(array $headers = [])
    {
        if (array_is_list($headers)) {
            foreach ($headers as $entry) {
                $pair = self::extractPair($entry);
                if ($pair !== null) {
                    $this->add($pair[0], $pair[1]);
                }
            }

            return;
        }

        foreach ($headers as $name => $value) {
            if (! is_string($name)) {
                continue;
            }

            if (is_array($value)) {
                foreach ($value as $item) {
                    $this->add($name, $item);
                }
            } else {
                $this->add($name, $value);
            }
        }
    }

    /**
     * @param  array<mixed>  $headers
     */
    public static function from(array $headers): self
    {
        return new self($headers);
    }

    /**
     * @return list<string>
     */
    public function all(string $name): array
    {
        return $this->headers[strtolower(trim($name))] ?? [];
    }

    public function first(string $name): ?string
    {
        return $this->all($name)[0] ?? null;
    }

    public function has(string $name): bool
    {
        return isset($this->headers[strtolower(trim($name))]);
    }

    /**
     * @return array<string, list<string>>
     */
    public function toArray(): array
    {
        return $this->headers;
    }

    private function add(string $name, mixed $value): void
    {
        $normalizedName = strtolower(trim($name));
        if ($normalizedName === '') {
            return;
        }

        if (is_string($value) || is_int($value) || is_float($value) || $value instanceof Stringable) {
            $unfolded = preg_replace('/\r?\n[ \t]+/', ' ', (string) $value) ?? (string) $value;
            $this->headers[$normalizedName][] = trim($unfolded);
        }
    }

    /**
     * @return array{0: string, 1: mixed}|null
     */
    private static function extractPair(mixed $entry): ?array
    {
        if (is_object($entry)) {
            $entry = get_object_vars($entry);
        }

        if (! is_array($entry)) {
            return null;
        }

        $name = null;
        $hasValue = false;
        $value = null;

        foreach ($entry as $key => $val) {
            if (! is_string($key)) {
                continue;
            }

            $lower = strtolower($key);
            if ($lower === 'name' && is_string($val)) {
                $name = $val;
            } elseif ($lower === 'value') {
                $hasValue = true;
                $value = $val;
            }
        }

        if ($name === null || ! $hasValue) {
            return null;
        }

        return [$name, $value];
    }
}
