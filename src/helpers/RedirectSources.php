<?php

namespace anvildev\beacon\helpers;

use anvildev\beacon\enums\RedirectType;

/**
 * Brings redirect sources and request URIs into the same form, so that the
 * matcher can compare them.
 */
final class RedirectSources
{
    /**
     * Exact and glob sources get a leading slash and lose a trailing slash.
     * Regex patterns and absolute URLs are left untouched.
     */
    public static function normalize(string $source, string $type = RedirectType::Exact->value): string
    {
        $source = trim($source);
        if ($source === '' || $type === RedirectType::Regex->value || preg_match('#^https?://#i', $source) === 1) {
            return $source;
        }
        if (!str_starts_with($source, '/')) {
            $source = '/' . $source;
        }
        return in_array($type, [RedirectType::Exact->value, RedirectType::Glob->value], true)
            ? self::trimTrailingSlash($source)
            : $source;
    }

    /**
     * Removes the trailing slash from the path and keeps the query string:
     * `/old/?id=5` becomes `/old?id=5`. The root path `/` stays.
     */
    public static function trimTrailingSlash(string $uri): string
    {
        $pathLength = strcspn($uri, '?#');
        $path = rtrim(substr($uri, 0, $pathLength), '/');
        return ($path === '' ? '/' : $path) . substr($uri, $pathLength);
    }
}
