<?php

namespace WPHeroes\Eidothea;

\defined('ABSPATH') || exit;

/** A separate scope for explicitly approved local folders under wp-content. */
final class External_Paths
{
    // Only the internal packaging step changes this literal in its staging tree.
    public const OWNER_BUILD = false;
    public const MANAGED = 'uploads/eidothea-images';

    /** Require the real uploads directory and leave Media Library trees to WordPress. */
    public static function writable_scope(string $root): bool
    {
        if (!self::root($root)) {
            return false;
        }
        if (!self::contains(self::MANAGED, $root)) {
            return self::OWNER_BUILD;
        }
        global $wpdb;
        $relative = \substr($root, \strlen('uploads/')) . '/';
        $absolute = self::root($root) . '/';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Check current attachment ownership before writing, including thumbnail siblings.
        $found = $wpdb->get_var($wpdb->prepare(
            "SELECT 1 FROM %i WHERE meta_key='_wp_attached_file' AND (meta_value LIKE %s OR meta_value LIKE %s) LIMIT 1",
            $wpdb->postmeta, $wpdb->esc_like($relative) . '%', $wpdb->esc_like($absolute) . '%'
        ));
        return !$wpdb->last_error && null === $found;
    }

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
        foreach ($parts as $index => $part) {
            $uploads = 0 === $index && self::contains(self::MANAGED, $relative);
            if (!$uploads && !self::segment($part)) {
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
            // The standard uploads base carries our own delivery rules. Check private policies below it.
            if (!$uploads && \is_dir($path)) {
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
        $uploads = \wp_normalize_path((string) \realpath((string) (\wp_get_upload_dir()['basedir'] ?? '')));
        $protected = [WP_PLUGIN_DIR, WPMU_PLUGIN_DIR, \get_theme_root()];
        if (self::contains(self::MANAGED, $relative)) {
            $base = \wp_normalize_path((string) \realpath(WP_CONTENT_DIR));
            if ($uploads !== $base . '/uploads' || !self::contains($uploads, $root)) {
                return '';
            }
        } else {
            $protected[] = $uploads;
        }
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
