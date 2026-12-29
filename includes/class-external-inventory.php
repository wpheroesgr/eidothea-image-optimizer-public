<?php

namespace WPHeroes\Eidothea;

\defined('ABSPATH') || exit;

/** Separate bounded inventory and ownership journal for files with no attachment ID. */
final class External_Inventory
{
    public const EXCLUSIONS = 'helios_external_exclusions';
    public const ROOTS = 'helios_external_roots';
    public const SCANS = 'helios_external_scan';
    public const SCHEMA = 'helios_external_schema';
    public const MAX_FILE_BYTES = 4194304;
    private const MAX_SCAN_ENTRIES = 1500;
    private const MAX_SCAN_DIRECTORIES = 120;
    private const PAGE = 20;
    private const MAX_ROWS = 7500;

    private static function table(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'helios_external_files';
    }

    public static function available(): bool
    {
        // A network can share custom content folders across sites.
        return !\is_multisite();
    }

    /** Path identities survive rescans and folder revocation, independently of backups. */
    public static function excluded(string $key): bool
    {
        return isset(\get_option(self::EXCLUSIONS, [])[$key]);
    }

    /** Called under the inventory lock after validating the approved file. */
    public static function set_excluded(string $key, bool $exclude): string
    {
        $paths = (array) \get_option(self::EXCLUSIONS, []);
        if ($exclude) {
            $paths[$key] = true;
        } else {
            unset($paths[$key]);
        }
        if (\count($paths) > self::MAX_ROWS ||
            (!\update_option(self::EXCLUSIONS, $paths, false) && self::excluded($key) !== $exclude)) {
            return 'unavailable';
        }
        return $exclude ? 'excluded' : 'included';
    }

    public static function roots(): array
    {
        return self::available() ? (array) \get_option(self::ROOTS, []) : [];
    }

    public static function save_roots(array $input): bool
    {
        $roots = [];
        foreach ($input as $relative) {
            $relative = \trim($relative);
            if ('' === $relative) {
                continue;
            }
            if (!External_Paths::root($relative) || \count($roots) >= 5) {
                return false;
            }
            foreach ($roots as $other) {
                if (External_Paths::contains($relative, $other) || External_Paths::contains($other, $relative)) {
                    return false;
                }
            }
            $roots[\hash('sha256', $relative)] = $relative;
        }
        // Removing a root revokes write authority. Original bytes stay private until the root is reapproved.
        return true === self::locked(static function () use ($roots): bool {
            $removed = \array_diff_key(self::roots(), $roots);
            if (!\update_option(self::ROOTS, $roots, false) && self::roots() !== $roots) {
                return false;
            }
            $states = (array) \get_option(self::SCANS, []);
            \update_option(self::SCANS, \array_intersect_key($states, $roots), false);
            foreach (\array_keys($removed) as $rootKey) {
                self::forget_preview($rootKey, '', self::MAX_SCAN_ENTRIES);
            }
            return true;
        });
    }

    public static function ready(): bool
    {
        return '1' === \get_option(self::SCHEMA);
    }

    private static function install(): bool
    {
        if (self::ready()) {
            return true;
        }
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $table = self::table();
        $collation = $wpdb->get_charset_collate();
        \dbDelta("CREATE TABLE $table (
            file_key char(64) NOT NULL,
            root_key char(64) NOT NULL,
            relative_path varchar(500) NOT NULL,
            scan_key char(32) NOT NULL,
            observed char(64) NOT NULL,
            byte_count int unsigned NOT NULL DEFAULT 0,
            original char(64) NOT NULL DEFAULT '',
            published char(64) NOT NULL DEFAULT '',
            pending char(64) NOT NULL DEFAULT '',
            pending_kind varchar(12) NOT NULL DEFAULT '',
            backup longtext NULL,
            backup_bytes int unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY  (file_key),
            KEY root_scan_file (root_key,scan_key,file_key)
        ) $collation;");
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Check schema existence after the explicit first scan.
        return $table === $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table)))
            && (\update_option(self::SCHEMA, '1', false) || self::ready());
    }

    public static function locked(callable $work)
    {
        if (!self::available()) {
            return null;
        }
        global $wpdb;
        $lock = self::lock_name();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Serializes scans, approval and write transactions; released on connection close.
        if (1 !== (int) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 0)', $lock))) {
            return null;
        }
        try {
            return $work();
        } finally {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Release the nonblocking manifest lock on the same connection.
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
        }
    }

    private static function lock_name(): string
    {
        return 'helios-external-' . \md5(self::table());
    }

    /** Refuse publication if WordPress reconnected and lost its connection-scoped lock. */
    public static function owns_lock(): bool
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Check the ownership of the exact connection lock before file publication.
        return 1 === (int) $wpdb->get_var($wpdb->prepare('SELECT IS_USED_LOCK(%s) = CONNECTION_ID()', self::lock_name()));
    }

    public static function scan_state(string $rootKey): array
    {
        $states = (array) \get_option(self::SCANS, []);
        return (array) ($states[$rootKey] ?? []);
    }

    /** At most 60 entries and six file hashes per request. No implicit media writes. */
    public static function scan(string $rootKey, bool $restart): ?array
    {
        return self::locked(static function () use ($rootKey, $restart): ?array {
            $roots = self::roots();
            $root = $roots[$rootKey] ?? '';
            if ('' === $root || !External_Paths::root($root) || !self::install()) {
                return null;
            }
            $states = \array_intersect_key((array) \get_option(self::SCANS, []), $roots);
            $state = (array) ($states[$rootKey] ?? []);
            if ($restart || !$state) {
                $state = ['scan' => \bin2hex(\random_bytes(16)), 'dirs' => [$root], 'offset' => 0, 'entries' => 0, 'directories' => 1,
                    'complete' => false, 'limited' => false];
            }
            if (empty($state['complete'])) {
                self::forget_preview($rootKey, $state['scan'], 60);
                self::advance($root, $rootKey, $state);
                $states[$rootKey] = $state;
                if (!\update_option(self::SCANS, $states, false) && (array) \get_option(self::SCANS, []) !== $states) {
                    return null;
                }
            }
            return $state;
        });
    }

    private static function advance(string $root, string $rootKey, array &$state): void
    {
        $scanned = 0;
        $hashes = 0;
        $deadline = \microtime(true) + 0.20;
        while ($state['dirs'] && $scanned < 60 && $hashes < 6 && \microtime(true) < $deadline) {
            $next = $state['dirs'][0];
            $path = External_Paths::directory($root, $next);
            if ('' === $path) {
                \array_shift($state['dirs']);
                $state['offset'] = 0;
                continue;
            }
            try {
                $iterator = new \DirectoryIterator($path);
                if ($state['offset']) $iterator->seek($state['offset']);
            } catch (\RuntimeException $error) {
                $state['limited'] = true;
                \array_shift($state['dirs']);
                $state['offset'] = 0;
                continue;
            }
            while ($iterator->valid() && $scanned < 60 && $hashes < 6 && \microtime(true) < $deadline) {
                $relative = $next . '/' . $iterator->getFilename();
                if (External_Paths::segment($iterator->getFilename()) && !$iterator->isLink()) {
                    if ($iterator->isDir()) {
                        if ($state['directories'] < self::MAX_SCAN_DIRECTORIES && External_Paths::directory($root, $relative)) {
                            $state['dirs'][] = $relative;
                            $state['directories']++;
                        } else {
                            $state['limited'] = true;
                        }
                    } elseif (self::mime($relative)) {
                        $file = External_Paths::file($root, $relative);
                        $bytes = '' === $file ? 0 : \wp_filesize($file);
                        if ($bytes > 0 && $bytes <= self::MAX_FILE_BYTES) {
                            $hashes++;
                            $image = \wp_getimagesize($file);
                            $eligible = $image && ($image['mime'] ?? '') === self::mime($relative) && $image[0] * $image[1] <= 12000000;
                            $hash = $eligible ? \hash_file('sha256', $file) : false;
                            if ($hash && !self::observe($rootKey, $relative, $state['scan'], $hash, $bytes)) {
                                $state['limited'] = true;
                            }
                        }
                    }
                }
                $iterator->next();
                ++$scanned;
                ++$state['offset'];
                if (++$state['entries'] >= self::MAX_SCAN_ENTRIES) {
                    $state['dirs'] = [];
                    $state['limited'] = true;
                    break;
                }
            }
            if (!$iterator->valid()) {
                \array_shift($state['dirs']);
                $state['offset'] = 0;
            }
        }
        $state['complete'] = !$state['dirs'];
    }

    /** Forget only read-only observations. Owned originals and interrupted actions are retained. */
    private static function forget_preview(string $root, string $scan, int $limit): void
    {
        if (!self::ready()) {
            return;
        }
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Bounded cleanup of rebuildable preview rows, no filesystem operation.
        $wpdb->query($wpdb->prepare(
            "DELETE FROM %i WHERE root_key=%s AND scan_key<>%s AND backup_bytes=0 AND original='' AND pending='' AND published='' LIMIT %d",
            self::table(), $root, $scan, $limit
        ));
    }

    private static function observe(string $root, string $relative, string $scan, string $hash, int $bytes): bool
    {
        global $wpdb;
        $table = self::table();
        $key = \hash('sha256', $relative);
        // phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Indexed manifest identity; never overwrite backup or publication ownership during a preview.
        if (!$wpdb->get_var($wpdb->prepare('SELECT 1 FROM %i WHERE file_key=%s', $table, $key))) {
            if ((int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i', $table)) >= self::MAX_ROWS) {
                return false;
            }
        }
        return false !== $wpdb->query($wpdb->prepare(
            'INSERT INTO %i (file_key,root_key,relative_path,scan_key,observed,byte_count) VALUES (%s,%s,%s,%s,%s,%d)
             ON DUPLICATE KEY UPDATE root_key=VALUES(root_key),scan_key=VALUES(scan_key),observed=VALUES(observed),byte_count=VALUES(byte_count)',
            $table, $key, $root, $relative, $scan, $hash, $bytes));
        // phpcs:enable
    }

    public static function mime(string $path): string
    {
        $map = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'];
        return $map[\strtolower(\pathinfo($path, PATHINFO_EXTENSION))] ?? '';
    }

    public static function list_files(string $root, string $after): array
    {
        if (!self::ready() || !isset(self::roots()[$root])) {
            return [];
        }
        global $wpdb;
        $state = self::scan_state($root);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Indexed preview, without reading backup bytes.
        return (array) $wpdb->get_results($wpdb->prepare(
            'SELECT file_key,relative_path,byte_count,scan_key,observed,original,published,pending FROM %i
             WHERE root_key=%s AND file_key>%s AND (scan_key=%s OR backup_bytes>0) ORDER BY file_key LIMIT %d',
            self::table(), $root, $after, (string) ($state['scan'] ?? ''), self::PAGE + 1
        ), ARRAY_A);
    }

    public static function page_size(): int
    {
        return self::PAGE;
    }

    public static function file(string $key): array
    {
        if (!self::ready() || !\preg_match('/^[a-f0-9]{64}$/D', $key)) {
            return [];
        }
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Exact private manifest identity; user input is prepared and validated.
        return (array) $wpdb->get_row($wpdb->prepare(
            'SELECT file_key,root_key,relative_path,scan_key,observed,original,published,pending,pending_kind,backup_bytes FROM %i WHERE file_key=%s', self::table(), $key
        ), ARRAY_A);
    }

    public static function backup(string $key): string
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Backup stays in the database with no HTTP serving endpoint.
        $data = $wpdb->get_var($wpdb->prepare('SELECT backup FROM %i WHERE file_key=%s', self::table(), $key));
        return \is_string($data) ? (string) \base64_decode($data, true) : '';
    }

    public static function journal(string $key, string $source, string $original, string $pending, string $kind): bool
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Explicit site-wide backup quota based on small indexed manifest rows.
        $used = (int) $wpdb->get_var($wpdb->prepare('SELECT SUM(backup_bytes) FROM %i', self::table()));
        if ('' !== $source && $used + \strlen($source) > 64 * 1048576) {
            return false;
        }
        $change = ['original' => $original, 'pending' => $pending, 'pending_kind' => $kind];
        if ('' !== $source) {
            $change += ['backup' => \base64_encode($source), 'backup_bytes' => \strlen($source)];
        }
        return self::update($key, $change);
    }

    public static function update(string $key, array $change): bool
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Lock is held by caller; row must already exist.
        return 1 === $wpdb->update(self::table(), $change, ['file_key' => $key]);
    }
}
