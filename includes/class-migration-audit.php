<?php

namespace WPHeroes\Eidothea;

\defined('ABSPATH') || exit;

/** Read-only, bounded inspection of optimizer evidence in the local library. */
final class Migration_Audit
{
    public const BATCH = 24;
    public const VENDORS = [
        'shortpixel' => ['ShortPixel', 'shortpixel-image-optimiser/wp-shortpixel.php'],
        'imagify' => ['Imagify', 'imagify/imagify.php'],
        'smush' => ['Smush', 'wp-smushit/wp-smush.php'],
    ];

    public static function active(string $vendor): bool
    {
        require_once ABSPATH . 'wp-admin/includes/plugin.php';
        return \is_plugin_active(self::VENDORS[$vendor][1]) ||
            ('smush' === $vendor && \is_plugin_active('wp-smush-pro/wp-smush.php'));
    }

    public static function skipped(int $id): bool
    {
        return '1' === \get_post_meta($id, Settings::MIGRATION_SKIP_META, true);
    }

    public static function page(int $before): array
    {
        global $wpdb;
        [$first, $second, $third, $fourth] = Converter::MIME_TYPES;
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Live keyset page with a bounded result and fixed posts table.
        $ids = $wpdb->get_col($wpdb->prepare(
            "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'attachment' AND post_status = 'inherit'
             AND post_mime_type IN (%s, %s, %s, %s) AND ID < %d ORDER BY ID DESC LIMIT %d",
            $first, $second, $third, $fourth, $before ?: PHP_INT_MAX, self::BATCH + 1
        ));
        // phpcs:enable
        $ids = \array_map('intval', $ids);
        $more = \count($ids) > self::BATCH;
        $ids = \array_slice($ids, 0, self::BATCH);
        return ['rows' => self::inspect($ids), 'before' => $before, 'next' => $more ? (int) \end($ids) : 0];
    }

    /** @param int[] $ids One batch of attachment IDs from the local library. */
    public static function inspect(array $ids): array
    {
        $ids = \array_slice($ids, 0, self::BATCH);
        $shortpixel = self::shortpixel_records($ids);
        $base = \rtrim(\wp_normalize_path((string) \wp_get_upload_dir()['basedir']), '/');
        $rows = [];
        foreach ($ids as $id) {
            if ('attachment' !== \get_post_type($id) || 'inherit' !== \get_post_field('post_status', $id, 'raw') || !\current_user_can('edit_post', $id)) {
                continue;
            }
            $mime = (string) \get_post_mime_type($id);
            if (!\in_array($mime, Converter::MIME_TYPES, true)) {
                continue;
            }
            $file = self::local((string) \get_attached_file($id, true), $base);
            $stat = '' === $file ? false : @\stat($file);
            $relative = '' === $file ? '' : \substr($file, \strlen($base) + 1);
            $meta = \wp_get_attachment_metadata($id, true);
            $records = self::vendor_records($id, \is_array($meta) ? $meta : [], $shortpixel[$id] ?? [], $relative, $base);
            $evidence = [];
            foreach ($records as $vendor => $record) {
                $before = $record['before'];
                $after = $record['after'];
                $matches = $stat && $after > 0 && $before >= $after && $after === (int) $stat['size'];
                $backup = $matches && '' !== $record['backup'] ? self::local($record['backup'], $base) : '';
                // Vendor metadata plus matching bytes and MIME identify a candidate, not an authenticated original.
                $verified = '' !== $backup && $backup !== $file && $before === \wp_filesize($backup) && $mime === \wp_get_image_mime($backup);
                $evidence[$vendor] = $matches ? ($verified ? 'candidate' : 'matched') : 'unverified';
            }
            $rows[$id] = [
                'evidence' => $evidence,
                'skipped' => self::skipped($id),
                'eligible' => \in_array('candidate', $evidence, true) || \in_array('matched', $evidence, true),
                'revision' => $stat ? \hash('sha256', (string) \wp_json_encode([$relative, $stat['size'], $stat['mtime'], $stat['ctime'], $stat['ino']])) : '',
            ];
        }
        return $rows;
    }

    private static function local(string $file, string $base): string
    {
        $file = \wp_normalize_path($file);
        if ('' === $base || 0 !== \strpos($file, $base . '/') || false !== \strpos($file, "\0")) {
            return '';
        }
        $real = \realpath($file);
        return false !== $real && $file === \wp_normalize_path($real) && \is_file($real) && \is_readable($real) ? $file : '';
    }

    private static function vendor_records(int $id, array $meta, array $shortpixel, string $relative, string $base): array
    {
        $records = [];
        if ($shortpixel || (isset($meta['ShortPixel']) && !empty($meta['ShortPixelImprovement']))) {
            $records['shortpixel'] = [
                'before' => (int) ($shortpixel['original_size'] ?? 0),
                'after' => (int) ($shortpixel['compressed_size'] ?? 0),
                'backup' => $base . '/ShortpixelBackups/' . $relative,
            ];
        }
        $imagify = \get_post_meta($id, '_imagify_data', true);
        if ('success' === \get_post_meta($id, '_imagify_status', true)) {
            $full = $imagify['sizes']['full'] ?? [];
            $records['imagify'] = [
                'before' => (int) ($full['original_size'] ?? 0),
                'after' => (int) ($full['optimized_size'] ?? 0),
                'backup' => $base . '/backup/' . $relative,
            ];
        }
        $smush = \get_post_meta($id, 'wp-smpro-smush-data', true);
        $full = !empty($meta['original_image']) ? ($smush['sizes']['wp_scaled'] ?? []) : ($smush['sizes']['full'] ?? $smush['full'] ?? []);
        if (!empty($full['size_after'])) {
            $backups = \get_post_meta($id, '_wp_attachment_backup_sizes', true);
            $name = $backups['smush-full']['file'] ?? '';
            $basename = \is_string($name) && \wp_basename($name) === $name && false === \strpos($name, '\\') ? $name : '';
            $records['smush'] = [
                'before' => (int) ($full['size_before'] ?? 0),
                'after' => (int) $full['size_after'],
                'backup' => '' === $basename || '' === $relative ? '' : \dirname($base . '/' . $relative) . '/' . $basename,
            ];
        }
        return $records;
    }

    private static function shortpixel_records(array $ids): array
    {
        global $wpdb;
        if (!$ids) {
            return [];
        }
        $table = $wpdb->prefix . 'shortpixel_postmeta';
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The table is a fixed suffix and $slots contains only generated %d placeholders for one batch.
        if ($table !== $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table)))) {
            return [];
        }
        $slots = \implode(', ', \array_fill(0, \count($ids), '%d'));
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT attach_id, status, original_size, compressed_size FROM %i
             WHERE image_type = 0 AND parent = 0 AND attach_id IN ($slots) ORDER BY id DESC LIMIT %d",
            \array_merge([$table], $ids, [self::BATCH * 2])
        ), ARRAY_A);
        // phpcs:enable
        $results = \array_fill_keys($ids, []);
        $seen = [];
        foreach ((array) $rows as $record) {
            $id = (int) $record['attach_id'];
            if (isset($seen[$id])) {
                continue;
            }
            $seen[$id] = true;
            if (2 === (int) $record['status']) {
                $results[$id] = $record;
            }
        }
        return $results;
    }
}
