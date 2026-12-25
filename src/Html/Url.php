<?php

namespace File2Markdown\Html;

/**
 * URL resolution.
 */
final class Url
{
    /**
     * Absolute URL of $link relative to $base (RFC 3986, usual cases).
     */
    public static function absolute(string $link, string $base): string
    {
        $link = \trim($link);
        if (\preg_match('#^[a-z][a-z0-9+.\-]*:#i', $link)) {      // already absolute (or mailto:, javascript:...)
            return $link;
        }
        $parts = \parse_url($base);
        $scheme = $parts['scheme'] ?? 'https';
        $root = $scheme . '://' . ($parts['host'] ?? '') . (isset($parts['port']) ? ':' . $parts['port'] : '');
        if (\str_starts_with($link, '//')) {
            return $scheme . ':' . $link;
        }
        if ($link === '' || $link[0] === '#') {
            return \preg_replace('#\#.*$#', '', $base) . $link;
        }
        if ($link[0] === '?') {
            return $root . ($parts['path'] ?? '/') . $link;
        }
        if ($link[0] === '/') {
            $path = $link;
        } else {
            $path = \preg_replace('#/[^/]*$#', '/', $parts['path'] ?? '/') . $link;
        }

        [$path, $rest] = \array_pad(\preg_split('#(?=[?\#])#', $path, 2), 2, '');   // . and .. segments
        $segments = [];
        foreach (\explode('/', $path) as $segment) {
            if ($segment === '..') {
                \array_pop($segments);
            } elseif ($segment !== '.') {
                $segments[] = $segment;
            }
        }
        return $root . '/' . \ltrim(\implode('/', $segments), '/') . $rest;
    }
}
