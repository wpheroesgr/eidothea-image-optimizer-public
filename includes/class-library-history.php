<?php

namespace WPHeroes\Eidothea;

\defined('ABSPATH') || exit;

/** A bounded audit trail. It never writes to media, ownership records or recovery journals. */
final class Library_History
{
    public const HOOK = 'helios_images_trim_history';
    public const DAYS = [7, 30, 90];

    public static function register(): void
    {
        \add_action('helios_images_media_action', [self::class, 'record'], 10, 4);
        \add_action(self::HOOK, [self::class, 'trim']);
        \add_action('delete_attachment', [self::class, 'remove']);
    }

    public static function source(bool $automatic = false): string
    {
        if (\defined('WP_CLI') && WP_CLI) return 'cli';
        if (\wp_doing_cron()) return 'cron';
        if (\defined('REST_REQUEST') && REST_REQUEST) return 'rest';
        return $automatic ? 'automatic' : 'admin';
    }

    /** Dispatch a fixed lifecycle record from a normal media operation. */
    public static function emit(string $action, int $id, array $result, string $attempt): void
    {
        \do_action('helios_images_media_action', $action, $id, $result, $attempt);
    }

    public static function record(string $action, int $id, array $result, string $attempt): void
    {
        if (!\in_array($action, ['optimize', 'restore', 'replace', 'recover'], true) || !$id || '' === $attempt
            || !\in_array($result['outcome'] ?? '', ['optimized', 'skipped', 'partial', 'success', 'failed'], true)
            || 'attachment' !== \get_post_type($id) || !Library_Index::install()) return;

        global $wpdb;
        $reason = \sanitize_key((string) ($result['reason'] ?? ''));
        if (!Converter::reason_label($reason) && !\in_array($reason, ['missing', 'pending', 'replacement_file', 'replacement_failed', 'recovery'], true)) $reason = '';
        $safe = [
            'action' => $action, 'actor' => (int) \get_current_user_id(),
            'source' => \in_array($result['source'] ?? '', ['admin', 'automatic', 'cli', 'cron', 'rest'], true) ? $result['source'] : 'admin',
            'outcome' => $result['outcome'],
            'reason' => $reason,
            'seconds' => \round(\max(0, \min(3600, (float) ($result['seconds'] ?? 0))), 3),
            'before' => \max(0, (int) ($result['before'] ?? 0)),
            'after' => \max(0, (int) ($result['after'] ?? 0)),
        ];
        $encoding = Settings::encoding($id);
        $safe['encoding'] = [
            'preset' => $encoding['preset'], 'jpeg' => (int) $encoding['jpeg'], 'webp' => (int) $encoding['webp'],
            'avif' => (int) $encoding['avif'], 'keep_original' => Settings::is_enabled('keep_original'),
            'make_webp' => Settings::is_enabled('enable_webp'), 'make_avif' => Settings::is_enabled('enable_avif'),
            'efficient' => Settings::is_enabled('efficient_formats'),
        ];
        $table = Library_Index::table('events');
        $key = \hash('sha256', $id . ':' . $action . ':' . $attempt);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Unique event keys make repeated hook dispatch safe across requests.
        $wpdb->query($wpdb->prepare("INSERT IGNORE INTO %i (attachment_id,event_key,happened,snapshot) VALUES (%d,%s,%d,%s)", $table,
            $id, $key, \time(), (string) \wp_json_encode($safe)));

        // phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Indexed, per-attachment row cap; independent of media recovery.
        $cutoff = (int) $wpdb->get_var($wpdb->prepare(
            'SELECT id FROM %i WHERE attachment_id = %d ORDER BY id DESC LIMIT 1 OFFSET 49', $table, $id
        ));
        if ($cutoff) $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE attachment_id = %d AND id < %d LIMIT 25', $table, $id, $cutoff));
        // phpcs:enable
        if (!\wp_next_scheduled(self::HOOK)) \wp_schedule_single_event(\time() + DAY_IN_SECONDS, self::HOOK);
    }

    public static function retention(): int
    {
        $days = (int) Settings::get_option('action_history_days');
        return \in_array($days, self::DAYS, true) ? $days : 30;
    }

    private static function minimum_time(): int
    {
        return \time() - self::retention() * DAY_IN_SECONDS;
    }

    public static function trim(): void
    {
        if ('1' !== \get_option(Library_Index::SCHEMA)) return;
        global $wpdb;
        $table = Library_Index::table('events');
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Bounded deletion of audit rows only.
        $removed = $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE happened < %d ORDER BY happened LIMIT 200', $table, self::minimum_time()));
        if (!\wp_next_scheduled(self::HOOK)) \wp_schedule_single_event(\time() + ($removed === 200 ? 60 : DAY_IN_SECONDS), self::HOOK);
    }

    public static function rows(int $id, int $before): array
    {
        if (!\current_user_can('manage_options') || ($id && !\current_user_can('edit_post', $id)) || '1' !== \get_option(Library_Index::SCHEMA)) return [];
        global $wpdb;
        $table = Library_Index::table('events');
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Paginated audit reads ordered by immutable event ID.
        return (array) $wpdb->get_results($wpdb->prepare(
            "SELECT id,attachment_id,happened,snapshot FROM %i WHERE id < %d AND happened >= %d
                AND (%d = 0 OR attachment_id = %d) ORDER BY id DESC LIMIT %d",
            $table, $before, self::minimum_time(), $id, $id, Library_Index::PAGE_SIZE + 1
        ), ARRAY_A);
    }

    public static function remove(int $id): void
    {
        if ('1' !== \get_option(Library_Index::SCHEMA)) return;
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Delete audit data for the removed attachment, never recovery state.
        $wpdb->delete(Library_Index::table('events'), ['attachment_id' => $id], ['%d']);
    }
}
