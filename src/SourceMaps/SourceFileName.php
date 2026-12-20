<?php

declare(strict_types=1);

namespace Bliptrace\Core\SourceMaps;

use InvalidArgumentException;

/**
 * How uploaded files are named and matched to stack frames. "~/assets/app.js" matches
 * that path on any host; a full URL matches only itself. Query strings and fragments
 * never take part (cache-busting "?v=3" must not break matching).
 */
final class SourceFileName
{
    public const MAX_LENGTH = 500;

    /** The stored form of an uploaded file's name. */
    public static function normalise(string $name): string
    {
        $name = self::stripQuery(trim($name));
        if ($name === '' || $name === '~/' || preg_match('/[\x00-\x1F\x7F]/', $name)) {
            throw new InvalidArgumentException('Give the file\'s URL or a "~/path" name, as the browser loads it.');
        }

        if (! str_starts_with($name, '~/') && ! self::hasScheme($name)) {
            $name = '~/'.ltrim($name, '/');
        }
        if (mb_strlen($name) > self::MAX_LENGTH) {
            throw new InvalidArgumentException('The file name is longer than '.self::MAX_LENGTH.' characters.');
        }

        return $name;
    }

    /**
     * The names a frame's file may have been uploaded under, most specific first.
     *
     * @return list<string>
     */
    public static function candidates(string $file): array
    {
        $file = self::stripQuery(trim($file));
        if ($file === '') {
            return [];
        }

        $names = [$file];
        if (self::hasScheme($file)) {
            // Everything after the host; done by hand because parse_url() refuses
            // "app:///bundle.js" (React Native, Electron).
            $afterScheme = substr($file, (int) strpos($file, '://') + 3);
            $slash = strpos($afterScheme, '/');
            $path = $slash === false ? '' : substr($afterScheme, $slash);
            if ($path !== '' && $path !== '/') {
                $names[] = '~/'.ltrim($path, '/');
            }
        } elseif (! str_starts_with($file, '~/')) {
            $names[] = '~/'.ltrim($file, '/');
        }

        return array_values(array_unique($names));
    }

    /**
     * Resolves a minified file's sourceMappingURL against the file's own name. Inline
     * (data:) maps are not resolved.
     */
    public static function resolve(string $base, string $reference): ?string
    {
        $reference = self::stripQuery(trim($reference));
        if ($reference === '' || str_starts_with(strtolower($reference), 'data:')) {
            return null;
        }
        if (self::hasScheme($reference) || str_starts_with($reference, '~/')) {
            return $reference;
        }

        if (str_starts_with($reference, '/')) {
            $prefix = self::hasScheme($base) ? self::origin($base) : '~';

            return $prefix.self::dotSegments($reference);
        }

        $dir = substr($base, 0, (int) strrpos($base, '/') + 1);
        if (self::hasScheme($dir)) {
            $origin = self::origin($dir);

            return $origin.self::dotSegments(substr($dir, strlen($origin)).$reference);
        }

        return '~'.self::dotSegments(substr($dir, 1).$reference);
    }

    private static function origin(string $url): string
    {
        $parts = parse_url($url);
        $origin = ($parts['scheme'] ?? 'https').'://'.($parts['host'] ?? '');
        if (isset($parts['port'])) {
            $origin .= ':'.$parts['port'];
        }

        return $origin;
    }

    /** Removes "." and ".." segments from an absolute path. */
    private static function dotSegments(string $path): string
    {
        $out = [];
        foreach (explode('/', $path) as $segment) {
            if ($segment === '..') {
                array_pop($out);
            } elseif ($segment !== '.' && $segment !== '') {
                $out[] = $segment;
            }
        }

        return '/'.implode('/', $out);
    }

    private static function hasScheme(string $name): bool
    {
        return (bool) preg_match('#^[a-z][a-z0-9+.-]*://#i', $name);
    }

    private static function stripQuery(string $name): string
    {
        return (string) preg_replace('/[?#].*$/s', '', $name);
    }
}
