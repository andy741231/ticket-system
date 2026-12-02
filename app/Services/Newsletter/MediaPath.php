<?php

namespace App\Services\Newsletter;

/**
 * Path helpers for newsletter images on the public disk.
 *
 * Everything here is host-agnostic: stored URLs embed whatever APP_URL did the
 * upload (and possibly a subpath such as /hub), so matching is done on the
 * "/storage/<disk path>" part only.
 */
final class MediaPath
{
    public const PREFIX = 'images/newsletters/';

    /**
     * Clean a disk-relative path, or null when it is unsafe or outside PREFIX.
     */
    public static function normalize(string $path): ?string
    {
        if (str_contains($path, "\0")) {
            return null;
        }
        $path = str_replace('\\', '/', $path);
        // Strip query and fragment (raw form) before decoding.
        $path = preg_replace('/[?#].*$/s', '', $path) ?? '';
        $path = rawurldecode($path);

        if ($path === ''
            || str_contains($path, "\0")
            || str_contains($path, '\\')
            || preg_match('/[\x00-\x1F\x7F]/', $path)
            || str_starts_with($path, '/')
            || str_contains($path, '//')
        ) {
            return null;
        }
        foreach (explode('/', $path) as $segment) {
            if ($segment === '.' || $segment === '..') {
                return null;
            }
        }
        if (! str_starts_with($path, self::PREFIX) || strlen($path) <= strlen(self::PREFIX) || str_ends_with($path, '/')) {
            return null;
        }

        return $path;
    }

    /**
     * Disk path from any URL (absolute, any host, or relative) containing "/storage/".
     */
    public static function fromUrl(string $url): ?string
    {
        $url = trim($url);
        if ($url === '' || str_contains($url, "\0") || str_contains($url, '\\')) {
            return null;
        }
        $path = self::urlPath($url);
        if ($path === null) {
            return null;
        }
        if (str_starts_with($path, 'storage/')) {
            $path = '/'.$path;
        }
        $pos = strrpos($path, '/storage/');
        if ($pos === false) {
            return null;
        }

        return self::normalize(substr($path, $pos + strlen('/storage/')));
    }

    /**
     * Like fromUrl(), but only for relative URLs or URLs on this app's host
     * (config app.url) or the current request host. Never used to protect files.
     */
    public static function fromLocalUrl(string $url, ?string $requestHost = null): ?string
    {
        $url = trim($url);
        $parts = @parse_url($url);
        if ($parts === false) {
            return null;
        }
        if (isset($parts['host'])) {
            $host = self::hostWithPort($parts);
            $allowed = array_filter([
                self::hostWithPort(@parse_url((string) config('app.url')) ?: []),
                $requestHost !== null ? strtolower($requestHost) : null,
            ]);
            if (! in_array($host, $allowed, true)) {
                return null;
            }
        } elseif (isset($parts['scheme'])) {
            // e.g. data: or javascript: URLs
            return null;
        }

        return self::fromUrl($url);
    }

    /**
     * Every newsletter disk path referenced through "/storage/" in the text
     * (JSON with escaped slashes, HTML, CSS url(...)). Unique, normalized.
     *
     * @return string[]
     */
    public static function extractAll(string $haystack): array
    {
        $haystack = str_replace('\\/', '/', $haystack);
        if (! preg_match_all('~/storage/(images/newsletters/[^\s"\'<>()\\\\?#&]+)~', $haystack, $m)) {
            return [];
        }
        $out = [];
        foreach ($m[1] as $raw) {
            $p = self::normalize(rawurldecode($raw));
            if ($p !== null) {
                $out[$p] = true;
            }
        }

        return array_keys($out);
    }

    /**
     * Replace "/storage/<old>" with "/storage/<new>" for every pair in $map,
     * on any host, with a boundary so "x.jpg" does not match "x.jpg.webp".
     * The per-segment URL-encoded form of a path is rewritten too.
     *
     * @param  array<string,string>  $map  old disk path => new disk path
     */
    public static function rewritePaths(string $text, array $map): string
    {
        foreach ($map as $old => $new) {
            $old = (string) $old;
            $new = (string) $new;
            if ($old === '' || $old === $new) {
                continue;
            }
            $text = self::replaceOne($text, $old, $new);
            $encOld = self::encodeSegments($old);
            if ($encOld !== $old) {
                $text = self::replaceOne($text, $encOld, self::encodeSegments($new));
            }
        }

        return $text;
    }

    public static function encodeSegments(string $path): string
    {
        return implode('/', array_map('rawurlencode', explode('/', $path)));
    }

    private static function replaceOne(string $text, string $old, string $new): string
    {
        $pattern = '~(/storage/)'.preg_quote($old, '~').'(?=["\'\s)<>?#&\\\\]|$)~';
        $replacement = '${1}'.str_replace(['\\', '$'], ['\\\\', '\\$'], $new);

        return preg_replace($pattern, $replacement, $text) ?? $text;
    }

    private static function urlPath(string $url): ?string
    {
        $parts = @parse_url($url);
        if ($parts === false) {
            // Fall back to the raw string without query/fragment.
            return preg_replace('/[?#].*$/s', '', $url);
        }
        if (isset($parts['scheme']) && ! isset($parts['host']) && ! in_array(strtolower($parts['scheme']), ['http', 'https'], true)) {
            return null;
        }

        return $parts['path'] ?? null;
    }

    private static function hostWithPort(array $parts): ?string
    {
        if (empty($parts['host'])) {
            return null;
        }
        $host = strtolower($parts['host']);

        return isset($parts['port']) ? $host.':'.$parts['port'] : $host;
    }
}
