<?php

namespace Acc\Agent;

class Scrubber
{
    public const FILTERED = '[filtered]';

    /**
     * @param  list<string>  $keys
     */
    public function __construct(private readonly array $keys) {}

    public function sensitive(string|int $key): bool
    {
        $key = strtolower((string) $key);
        foreach ($this->keys as $part) {
            if ($part !== '' && str_contains($key, strtolower($part))) {
                return true;
            }
        }

        return false;
    }

    public function scrub(mixed $value, int $depth = 0): mixed
    {
        if (! is_array($value)) {
            return is_scalar($value) || $value === null ? $value : get_debug_type($value);
        }
        if ($depth > 8) {
            return '[too deep]';
        }

        $clean = [];
        foreach ($value as $key => $item) {
            $clean[$key] = $this->sensitive($key) ? self::FILTERED : $this->scrub($item, $depth + 1);
        }

        return $clean;
    }

    public function url(string $url): string
    {
        $query = parse_url($url, PHP_URL_QUERY);
        if (! is_string($query) || $query === '') {
            return $url;
        }

        parse_str($query, $params);

        return str_replace('?'.$query, '?'.http_build_query($this->scrub($params)), $url);
    }
}
