<?php

namespace App\Support;

class LocalListReturn
{
    public static function url(?string $value, string $route, ?string $anchor = null): string
    {
        $fallback = route($route);
        if (! is_string($value) || $value === '' || preg_match('/[\\\\\x00-\x1f\x7f]/', $value) || str_starts_with($value, '//')) return $fallback;
        $parts = parse_url($value);
        if ($parts === false || isset($parts['scheme']) || isset($parts['host']) || isset($parts['user']) || ($parts['path'] ?? '') !== parse_url($fallback, PHP_URL_PATH)) return $fallback;
        $fragment = $anchor ?? ($parts['fragment'] ?? null);

        return $fallback.(isset($parts['query']) ? '?'.$parts['query'] : '').($fragment !== null && $fragment !== '' ? '#'.$fragment : '');
    }
}
