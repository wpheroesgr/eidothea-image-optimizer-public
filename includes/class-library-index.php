<?php

namespace WPHeroes\Eidothea;

\defined('ABSPATH') || exit;

/** A rebuildable, read-only snapshot of attachment ownership and optimization evidence. */
final class Library_Index
{
    public const STATE = 'helios_images_library_scan';
    public const SCHEMA = 'helios_images_library_schema';
    public const SAMPLE = '_helios_library_delivery_sample';
    public const PAGE_SIZE = 20;
    public const KINDS = ['public' => 1, 'thumbnail' => 2, 'webp' => 3, 'avif' => 4, 'private' => 5, 'unknown' => 6];
    public const FILTERS = ['all' => 0, 'savings' => 1, 'large' => 2, 'formats' => 4, 'delivery' => 8, 'attention' => 16, 'usage' => 32, 'outdated' => 64, 'cleanup' => 256, 'duplicates' => 0];

    public static function table(string $type): string
    {
        global $wpdb;
        return $wpdb->prefix . [
            'images' => 'helios_library_images',
            'files' => 'helios_library_files',
            'events' => 'helios_library_events',
        ][$type];
    }

    /** Install on explicit review or when recording the first real event after an upgrade. */
    public static function install(): bool
    {
        if ('1' === \get_option(self::SCHEMA)) return true;

        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $images = self::table('images');
        $files = self::table('files');
        $events = self::table('events');
        $collation = $wpdb->get_charset_collate();
        \dbDelta([
            "CREATE TABLE $images (
                attachment_id bigint(20) unsigned NOT NULL,
                generation bigint(20) unsigned NOT NULL,
                score smallint(5) unsigned NOT NULL,
                flags smallint(5) unsigned NOT NULL,
                digest char(64) NOT NULL,
                path_key char(64) NOT NULL,
                snapshot text NOT NULL,
                PRIMARY KEY  (attachment_id),
                KEY ranking (generation,score,attachment_id),
                KEY duplicates (generation,digest,path_key)
            ) $collation;",
            "CREATE TABLE $files (
                attachment_id bigint(20) unsigned NOT NULL,
                path_key char(64) NOT NULL,
                generation bigint(20) unsigned NOT NULL,
                kind tinyint(3) unsigned NOT NULL,
                bytes bigint(20) unsigned NOT NULL,
                PRIMARY KEY  (attachment_id,path_key),
                KEY storage (generation,path_key)
            ) $collation;",
            "CREATE TABLE $events (
                id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                attachment_id bigint(20) unsigned NOT NULL,
                event_key char(64) NOT NULL,
                happened bigint(20) unsigned NOT NULL,
                snapshot text NOT NULL,
                PRIMARY KEY  (id),
                UNIQUE KEY event_key (event_key),
                KEY history (attachment_id,id),
                KEY retention (happened)
            ) $collation;",
        ]);
        // phpcs:disable WordPress.DB.DirectDatabaseQuery -- Check the three private tables after installation; a failed DDL request is retriable.
        foreach ([$images, $files, $events] as $table) {
            if ($table !== $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table)))) return false;
        }
        // phpcs:enable
        \update_option(self::SCHEMA, '1', false);
        return true;
    }

    public static function state(): array
    {
        return (array) \get_option(self::STATE, []);
    }

    /** One bounded batch. Serialize competing tabs without leaving a stale option lock after a killed process. */
    public static function advance(bool $restart): ?array
    {
        global $wpdb;
        if (!self::install()) return null;

        $lock = 'helios-library-' . \md5(self::table('images'));
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- A connection-scoped nonblocking lock serializes scan publication.
        if (1 !== (int) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 0)', $lock))) return null;

        try {
            return self::batch($restart);
        } finally {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Release the named scan lock on the same connection.
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
        }
    }

    private static function batch(bool $restart): ?array
    {
        global $wpdb;
        $state = self::state();

        // phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed local table names, indexed keyset scan and bounded writes to rebuildable tables.
        if ($restart || !$state) {
            $state = [
                'generation' => \max(\time(), 1 + (int) ($state['generation'] ?? 0)),
                'upper' => (int) $wpdb->get_var("SELECT MAX(ID) FROM {$wpdb->posts}"),
                'cursor' => 0, 'count' => 0, 'complete' => false,
                'profile' => self::scope_profile(),
            ];
            if ($wpdb->last_error || !\update_option(self::STATE, $state, false)) return null;
        }
        if ($state['complete']) return $state;
        if (!\hash_equals($state['profile'], self::scope_profile())) return null;

        $mimes = Converter::MIME_TYPES;
        $ids = $wpdb->get_col($wpdb->prepare(
            "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'attachment' AND post_status = 'inherit'
                AND post_mime_type IN (%s,%s,%s,%s) AND ID > %d AND ID <= %d ORDER BY ID ASC LIMIT 8",
            $mimes[0], $mimes[1], $mimes[2], $mimes[3], $state['cursor'], $state['upper']
        ));
        if ($wpdb->last_error) return null;
        $deadline = \microtime(true) + 2.0;
        $converter = new Converter();
        foreach ($ids as $candidate) {
            $id = (int) $candidate;
            $attachment = $converter->library_inventory($id);
            if (!self::write($id, (int) $state['generation'], $attachment)) return null;
            $state['cursor'] = $id;
            $state['count']++;
            if (\microtime(true) >= $deadline) break;
        }
        $state['complete'] = !$ids || (\count($ids) < 8 && (int) \end($ids) === $state['cursor']);
        $files = self::table('files');
        $images = self::table('images');
        $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE generation <> %d LIMIT 500', $files, $state['generation']));
        $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE generation <> %d LIMIT 500', $images, $state['generation']));
        // phpcs:enable

        if (!\update_option(self::STATE, $state, false) && self::state() !== $state) return null;
        return $state;
    }

    private static function scope_profile(): string
    {
        return Settings::signature() . ':' . Settings::delivery_mode();
    }

    public static function is_stale(array $state): bool
    {
        return !empty($state['profile']) && $state['profile'] !== self::scope_profile();
    }

    private static function write(int $id, int $generation, array $inventory): bool
    {
        global $wpdb;
        $files = self::table('files');
        $images = self::table('images');
        // phpcs:disable WordPress.DB.DirectDatabaseQuery -- Indexed per-attachment snapshot. Publish the attachment last; retry replaces the same rows.
        if (false === $wpdb->delete($images, ['attachment_id' => $id], ['%d'])
            || false === $wpdb->delete($files, ['attachment_id' => $id], ['%d'])) return false;

        foreach ($inventory['files'] as $entry) {
            if (false === $wpdb->insert($files, $entry + ['attachment_id' => $id, 'generation' => $generation],
                ['%s', '%d', '%d', '%d', '%d'])) return false;
        }
        $flags = self::classify($id, $inventory);
        return false !== $wpdb->insert($images, [
            'attachment_id' => $id, 'generation' => $generation, 'score' => $flags['score'], 'flags' => $flags['flags'],
            'digest' => $inventory['digest'], 'path_key' => $inventory['path_key'],
            'snapshot' => (string) \wp_json_encode($flags['snapshot']),
        ], ['%d', '%d', '%d', '%d', '%s', '%s', '%s']);
        // phpcs:enable
    }

    private static function classify(int $id, array $inventory): array
    {
        $meta = (array) \wp_get_attachment_metadata($id, true);
        $width = (int) ($meta['width'] ?? 0);
        $height = (int) ($meta['height'] ?? 0);
        $reason = (string) \get_post_meta($id, Converter::ERROR_META_KEY, true);
        $sample = (array) \get_post_meta($id, self::SAMPLE, true);
        if (\time() - (int) ($sample['time'] ?? 0) > WEEK_IN_SECONDS || !Page_Cache::public_url((string) ($sample['page'] ?? ''))) $sample = [];
        $report = (array) \get_post_meta($id, Converter::REPORT_META_KEY, true);
        $variants = (array) \get_post_meta($id, Converter::VARIANTS_META_KEY, true);
        $mode = Settings::delivery_mode();
        $capabilities = Converter::get_capabilities();
        $webp = Settings::is_enabled('enable_webp') && !empty($capabilities['webp']);
        $avif = Settings::is_enabled('enable_avif') && !empty($capabilities['avif']);
        $downloads = Download_Stats::calculate($report, $variants, 'picture' === $mode && Settings::is_enabled('efficient_formats'));
        $format = $avif ? ($webp ? 'avif_webp' : 'avif') : ($webp ? 'webp' : 'original');
        $knownSavings = $mode !== 'none' && $downloads ? \max(0, $downloads['original'] - $downloads[$format]) : 0;
        $potential = (int) ($sample['estimate'] ?? 0);
        $large = \max($width, $height) >= 1920 || $potential > 0;
        $missing = [];
        foreach (['webp' => $webp, 'avif' => $avif] as $kind => $enabled) {
            if ($enabled && 'image/' . $kind !== \get_post_mime_type($id) && !\in_array($kind, $inventory['formats'], true) && !\in_array($kind, $inventory['skipped_formats'], true)) $missing[] = $kind;
        }
        $gap = !empty($sample['gap']) && 'none' !== $mode;
        $attention = $inventory['blocked'] || ('' !== $reason && !\in_array($reason, \array_merge(Converter::SKIP_REASONS, ['excluded']), true));
        $usage = !$sample && !(int) \wp_get_post_parent_id($id);
        $outdated = Settings::profile_marker($id) !== \get_post_meta($id, Converter::PROFILE_META_KEY, true);
        $score = \min(40, (int) \floor(\log(1 + \max($knownSavings, $potential) / 65536, 2) * 8))
            + ($large ? 20 : 0) + ($missing ? 10 : 0) + ($gap ? 35 : 0) + ($attention ? 50 : 0);
        return [
            'score' => $score,
            'flags' => ($knownSavings || $potential ? 1 : 0) | ($large ? 2 : 0) | ($missing ? 4 : 0)
                | ($gap ? 8 : 0) | ($attention ? 16 : 0) | ($usage ? 32 : 0) | ($outdated ? 64 : 0) | ($inventory['incomplete'] ? 128 : 0) | ($inventory['cleanup'] ? 256 : 0),
            'snapshot' => [
                'width' => $width, 'height' => $height, 'bytes' => $inventory['main_bytes'], 'known' => $knownSavings,
                'potential' => $potential, 'missing' => $missing, 'sample' => $sample, 'reason' => $reason,
                'blocked' => $inventory['blocked'], 'incomplete' => $inventory['incomplete'],
                'hash_checked' => '' !== $inventory['digest'],
            ],
        ];
    }

    /** Store only positive browser observations from the existing authorized delivery sampler. */
    public static function observe(array $report): void
    {
        if (!Page_Cache::public_url((string) ($report['page'] ?? ''))) return;
        $observed = [];
        foreach (\array_slice($report['rows'] ?? [], 0, 12) as $row) {
            $id = (int) ($row['attachment'] ?? 0);
            if (!$id || empty($row['browser_requested']) || empty($row['browser_url'])) continue;
            $sample = [
                'page' => $report['page'], 'time' => (int) $report['time'],
                'gap' => !empty($row['fallback']) && !empty($row['disk']),
                'estimate' => (int) ($row['sizing']['estimate'] ?? 0),
                'verified' => !empty($row['http']['matches_current_disk']),
            ];
            // Preserve a stronger signal when two viewports show different outcomes.
            $previous = $observed[$id] ?? [];
            $sample['gap'] = $sample['gap'] || !empty($previous['gap']);
            $sample['verified'] = $sample['verified'] || !empty($previous['verified']);
            $sample['estimate'] = \max($sample['estimate'], (int) ($previous['estimate'] ?? 0));
            $observed[$id] = $sample;
        }
        foreach ($observed as $id => $sample) \update_post_meta($id, self::SAMPLE, $sample);
    }

    public static function incomplete(int $generation): int
    {
        global $wpdb;
        $images = self::table('images');
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Count incomplete rows within the indexed snapshot.
        return (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i WHERE generation = %d AND (flags & 128) <> 0', $images, $generation));
    }

    public static function storage(int $generation): array
    {
        global $wpdb;
        $files = self::table('files');
        $images = self::table('images');
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Dedupe physical paths across attachments in the current snapshot.
        return (array) $wpdb->get_results($wpdb->prepare(
            "SELECT kind, COUNT(*) AS files, SUM(bytes) AS bytes
             FROM (SELECT CASE WHEN MAX(f.kind) = 6 THEN 6 ELSE MIN(f.kind) END AS kind, MAX(f.bytes) AS bytes
                   FROM %i f INNER JOIN %i i ON i.attachment_id = f.attachment_id AND i.generation = f.generation
                   WHERE f.generation = %d GROUP BY f.path_key) physical GROUP BY kind", $files, $images, $generation
        ), ARRAY_A);
    }

    public static function rows(int $generation, string $filter, int $score, int $before): array
    {
        global $wpdb;
        $images = self::table('images');
        // phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Keyset pagination on indexed rank; duplicate lookup is constrained by generation and digest.
        return (array) $wpdb->get_results($wpdb->prepare(
            "SELECT i.attachment_id, i.score, i.flags, i.snapshot, i.digest, i.path_key
             FROM %i i WHERE i.generation = %d AND (i.score < %d OR (i.score = %d AND i.attachment_id < %d))
                AND (%d = 0 OR (i.flags & %d) <> 0) AND
                (%d = 0 OR (i.digest <> '' AND EXISTS (SELECT 1 FROM %i d
                    WHERE d.generation = i.generation AND d.digest = i.digest AND d.path_key <> i.path_key)))
             ORDER BY i.score DESC, i.attachment_id DESC LIMIT %d",
            $images, $generation, $score, $score, $before, self::FILTERS[$filter] ?? 0, self::FILTERS[$filter] ?? 0,
            'duplicates' === $filter ? 1 : 0, $images, self::PAGE_SIZE + 1
        ), ARRAY_A);
        // phpcs:enable
    }

    public static function duplicates(int $generation, int $id): array
    {
        global $wpdb;
        $images = self::table('images');
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Indexed exact byte matches on distinct paths only.
        return \array_map('intval', (array) $wpdb->get_col($wpdb->prepare(
            "SELECT d.attachment_id FROM %i i INNER JOIN %i d ON d.generation = i.generation
               AND d.digest = i.digest AND d.path_key <> i.path_key
             WHERE i.attachment_id = %d AND i.generation = %d AND i.digest <> '' ORDER BY d.attachment_id ASC LIMIT 20",
            $images, $images, $id, $generation
        )));
    }

    public static function remove(int $id): void
    {
        if ('1' !== \get_option(self::SCHEMA)) return;
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Remove only cached library rows for a deleted attachment.
        foreach (['images', 'files'] as $type) $wpdb->delete(self::table($type), ['attachment_id' => $id], ['%d']);
    }
}
