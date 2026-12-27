<?php

namespace WPHeroes\Eidothea;

\defined('ABSPATH') || exit;

/** Rebuildable numeric index of recorded sizes; never scans or encodes files. */
class Download_Stats
{
    public const STATE = 'helios_images_download_index';
    public const HOOK = 'helios_images_index_downloads';
    private const INDEX_VERSION = 2;
    private const PREFIX = '_helios_download_';
    private const FIELDS = ['source', 'original', 'webp', 'avif', 'avif_webp', 'efficient_webp', 'efficient_avif', 'efficient_both'];

    public function register_hooks(): void
    {
        \add_action('admin_init', [$this, 'admin_index']);
        \add_action(self::HOOK, [$this, 'index_batch']);
        foreach (['added_post_meta', 'updated_post_meta', 'deleted_post_meta'] as $hook) {
            \add_action($hook, [$this, 'meta_changed'], 10, 4);
        }
    }

    public function admin_index(): void
    {
        if (\current_user_can('manage_options')) $this->index_batch();
    }

    public function meta_changed($metaId, int $id, string $key, $value): void
    {
        if (!\in_array($key, [Converter::REPORT_META_KEY, Converter::VARIANTS_META_KEY], true)) return;
        $this->store($id, \get_post_meta($id, Converter::REPORT_META_KEY, true), \get_post_meta($id, Converter::VARIANTS_META_KEY, true));
    }

    /** At most 100 old reports per request; new reports update through metadata hooks. */
    public function index_batch(): void
    {
        global $wpdb;
        $state = (array) \get_option(self::STATE, []);
        if (($state['version'] ?? 0) !== self::INDEX_VERSION) $state = [];
        if (!empty($state['complete'])) return;
        $cursor = (int) ($state['cursor'] ?? 0);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Bounded keyset migration of existing reports.
        $rows = $wpdb->get_results($wpdb->prepare("SELECT p.ID, r.meta_value AS report, v.meta_value AS variants FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} r ON r.post_id=p.ID AND r.meta_key=%s LEFT JOIN {$wpdb->postmeta} v ON v.post_id=p.ID AND v.meta_key=%s WHERE p.post_type='attachment' AND p.ID>%d ORDER BY p.ID ASC LIMIT 100", Converter::REPORT_META_KEY, Converter::VARIANTS_META_KEY, $cursor), ARRAY_A);
        foreach ($rows as $row) {
            $this->store((int) $row['ID'], $this->decode($row['report']), $this->decode($row['variants'] ?? ''));
            $cursor = (int) $row['ID'];
        }
        $complete = \count($rows) < 100;
        \update_option(self::STATE, ['version' => self::INDEX_VERSION, 'cursor' => $cursor, 'complete' => $complete], false);
        if (!$complete && !\wp_next_scheduled(self::HOOK)) \wp_schedule_single_event(\time() + 10, self::HOOK);
    }

    private function decode(string $value)
    {
        return '' !== $value ? @\unserialize($value, ['allowed_classes' => false]) : [];
    }

    private function store(int $id, $report, $variants): void
    {
        $totals = self::calculate($report, $variants);
        if (null !== $totals) {
            $efficient = self::calculate($report, $variants, true);
            $totals['efficient_webp'] = $totals['original'] - $efficient['webp'];
            $totals['efficient_avif'] = $totals['original'] - $efficient['avif'];
            $totals['efficient_both'] = $totals['original'] - $efficient['avif_webp'];
        }
        foreach (self::FIELDS as $field) {
            if (null === $totals) \delete_post_meta($id, self::PREFIX . $field);
            else \update_post_meta($id, self::PREFIX . $field, $totals[$field]);
        }
    }

    /** Browser format preference; files lacking copies retain their original bytes. */
    public static function calculate($report, $variants, bool $efficient = false): ?array
    {
        if (!\is_array($report) || !isset($report['source_bytes'], $report['optimized_bytes']) || !is_numeric($report['source_bytes']) || !is_numeric($report['optimized_bytes'])) return null;
        $source = (int) $report['source_bytes']; $base = (int) $report['optimized_bytes'];
        if ($source <= 0 || $base <= 0 || $base > $source) return null;
        $totals = ['source' => $source, 'original' => $base, 'webp' => $base, 'avif' => $base, 'avif_webp' => $base];
        $seen = 0;
        $allWebp = true;
        $allAvif = true;
        foreach (\is_array($variants) ? $variants : [] as $entry) {
            if (!\is_array($entry) || !isset($entry['b']) || !is_numeric($entry['b']) || (int) $entry['b'] <= 0) return null;
            $b = (int) $entry['b']; $seen += $b;
            if ($seen > $base) return null;
            $w = isset($entry['webp']) && is_numeric($entry['webp']) && (int) $entry['webp'] > 0 && (int) $entry['webp'] < $b ? (int) $entry['webp'] : $b;
            $a = isset($entry['avif']) && is_numeric($entry['avif']) && (int) $entry['avif'] > 0 && (int) $entry['avif'] < $b ? (int) $entry['avif'] : $b;
            $totals['webp'] -= $b - $w;
            $totals['avif'] -= $b - $a;
            $totals['avif_webp'] -= $b - ($a < $b ? $a : $w);
            $allWebp = $allWebp && $w < $b;
            $allAvif = $allAvif && $a < $b;
        }
        if ($efficient) {
            $totals['webp'] = $allWebp && $seen === $base ? $totals['webp'] : $base;
            $totals['avif'] = $allAvif && $seen === $base ? $totals['avif'] : $base;
            $totals['avif_webp'] = \min($totals['webp'], $totals['avif']);
        }
        return $totals;
    }

    public function totals(): array
    {
        global $wpdb;
        // A fixed query keeps every metadata key visible to prepare() and avoids dynamic SQL fragments.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Numeric aggregate over indexed metadata keys; no serialized report or file reads.
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT
                SUM(CASE WHEN m.meta_key=%s THEN m.meta_value+0 ELSE 0 END) AS source,
                SUM(CASE WHEN m.meta_key=%s THEN m.meta_value+0 ELSE 0 END) AS original,
                SUM(CASE WHEN m.meta_key=%s THEN m.meta_value+0 ELSE 0 END) AS webp,
                SUM(CASE WHEN m.meta_key=%s THEN m.meta_value+0 ELSE 0 END) AS avif,
                SUM(CASE WHEN m.meta_key=%s THEN m.meta_value+0 ELSE 0 END) AS avif_webp,
                SUM(CASE WHEN m.meta_key=%s THEN m.meta_value+0 ELSE 0 END) AS efficient_webp,
                SUM(CASE WHEN m.meta_key=%s THEN m.meta_value+0 ELSE 0 END) AS efficient_avif,
                SUM(CASE WHEN m.meta_key=%s THEN m.meta_value+0 ELSE 0 END) AS efficient_both,
                COUNT(DISTINCT CASE WHEN m.meta_key=%s THEN p.ID END) AS records
             FROM {$wpdb->postmeta} m INNER JOIN {$wpdb->posts} p ON p.ID=m.post_id
             WHERE p.post_type='attachment' AND p.post_status='inherit'
               AND m.meta_key IN (%s,%s,%s,%s,%s,%s,%s,%s)
               AND NOT EXISTS (SELECT 1 FROM {$wpdb->postmeta} j WHERE j.post_id=p.ID AND j.meta_key=%s)",
            self::PREFIX.'source', self::PREFIX.'original', self::PREFIX.'webp', self::PREFIX.'avif', self::PREFIX.'avif_webp',
            self::PREFIX.'efficient_webp', self::PREFIX.'efficient_avif', self::PREFIX.'efficient_both',
            self::PREFIX.'source',
            self::PREFIX.'source', self::PREFIX.'original', self::PREFIX.'webp', self::PREFIX.'avif', self::PREFIX.'avif_webp',
            self::PREFIX.'efficient_webp', self::PREFIX.'efficient_avif', self::PREFIX.'efficient_both',
            '_helios_replace_journal'
        ), ARRAY_A);
        $result = \array_map('intval', (array) $row);
        $options = Settings::get_options();
        $active = 'none' !== Settings::delivery_mode();
        $avif = $active && !empty($options['enable_avif']); $webp = $active && !empty($options['enable_webp']);
        $selected = $avif ? ($webp ? 'avif_webp' : 'avif') : ($webp ? 'webp' : 'original');
        $efficient = !empty($options['efficient_formats']) && 'picture' === Settings::delivery_mode();
        $savingsKey = $avif && $webp ? 'efficient_both' : ($avif ? 'efficient_avif' : ($webp ? 'efficient_webp' : ''));
        $result['download'] = $efficient ? ($result['original'] ?? 0) - ($result[$savingsKey] ?? 0) : ($result[$selected] ?? 0);
        $result['saved'] = \max(0, ($result['source'] ?? 0) - $result['download']);
        $result['extra'] = \max(0, ($result['original'] ?? 0) - $result['download']);
        $result['percent'] = !empty($result['source']) ? \round($result['saved'] / $result['source'] * 100, 1) : 0;
        $result['active'] = $active && ($avif || $webp);
        $state = (array) \get_option(self::STATE, []);
        $result['ready'] = !empty($state['complete']) && (!$efficient || ($state['version'] ?? 0) === self::INDEX_VERSION);
        return $result;
    }
}
