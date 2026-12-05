<?php

namespace WPHeroes\Helios;

\defined('ABSPATH') || exit;

/** A separate scope for explicitly approved local folders under wp-content. */
final class External_Paths
{
    private const PROTECTED = [
        'uploads', 'plugins', 'mu-plugins', 'themes', 'languages', 'upgrade', 'upgrade-temp-backup',
        'cache', 'caches', 'backup', 'backups', 'private', 'secret', 'secrets', 'tmp', 'temp',
        'logs', 'log', 'updraft', 'wpvividbackups', 'ai1wm-backups', 'wflogs', 'vendor', 'node_modules', 'wp-admin', 'wp-includes',
    ];
    private const MAX_DEPTH = 6;

    public static function segment(string $name): bool
    {
        if (\strlen($name) > 160 || !\preg_match('/^[\p{L}\p{N}][\p{L}\p{N}_. -]*$/uD', $name)) {
            return false;
        }
        $lower = \strtolower($name);
        foreach (self::PROTECTED as $protected) {
            if ($lower === $protected || 0 === \strpos($lower, $protected . '-') || 0 === \strpos($lower, $protected . '_')) {
                return false;
            }
        }
        return $name === \rtrim($name, '. ') && false === \strpos($lower, 'helios-original') && false === \strpos($lower, '.helios.');
    }

    private static function expand(string $relative, bool $directory): string
    {
        $parts = \explode('/', $relative);
        if (\count($parts) > self::MAX_DEPTH || \strlen($relative) > 500) {
            return '';
        }
        $base = \rtrim(\wp_normalize_path((string) \realpath(WP_CONTENT_DIR)), '/');
        if ('' === $base) {
            return '';
        }
        $baseStat = \stat($base);
        $path = $base;
        foreach ($parts as $part) {
            if (!self::segment($part)) {
                return '';
            }
            $path .= '/' . $part;
            \clearstatcache(true, $path);
            if (\is_link($path)) {
                return '';
            }
            $stat = @\stat($path);
            if (!$stat || !$baseStat || $baseStat['dev'] !== $stat['dev']) {
                return '';
            }
            if (\is_dir($path)) {
                foreach (['.htaccess', '.user.ini', 'web.config'] as $accessFile) {
                    if (\file_exists($path . '/' . $accessFile) || \is_link($path . '/' . $accessFile)) {
                        return ''; // Treat an unrecognized per-directory access policy as private.
                    }
                }
            }
        }
        if (\wp_normalize_path((string) \realpath($path)) !== $path) {
            return '';
        }
        return ($directory ? \is_dir($path) : \is_file($path)) ? $path : '';
    }

    public static function contains(string $root, string $path): bool
    {
        return $root === $path || 0 === \strpos($path, $root . '/');
    }

    public static function root(string $relative): string
    {
        $root = self::expand($relative, true);
        if ('' === $root) {
            return '';
        }
        $protected = [(string) (\wp_get_upload_dir()['basedir'] ?? ''), WP_PLUGIN_DIR, WPMU_PLUGIN_DIR, \get_theme_root()];
        foreach ($protected as $path) {
            $actual = \wp_normalize_path((string) \realpath($path));
            if ('' !== $actual && (self::contains($actual, $root) || self::contains($root, $actual))) {
                return '';
            }
        }
        return $root;
    }

    public static function directory(string $root, string $relative): string
    {
        return self::root($root) && self::contains($root, $relative) ? self::root($relative) : '';
    }

    public static function file(string $root, string $relative): string
    {
        if ($root === $relative || !self::contains($root, $relative) || !self::root($root)
            || !self::directory($root, \dirname($relative))) {
            return '';
        }
        $path = self::expand($relative, false);
        if ('' === $path) {
            return '';
        }
        $stat = @\stat($path);
        // Reject hard links so one approved name never changes other owners' data.
        return $stat && 1 === $stat['nlink'] ? $path : '';
    }
}
