<?php

namespace WPHeroes\Eidothea;

\defined('ABSPATH') || exit;

final class Library_Review
{
    public static function register(): void
    {
        \add_action('wp_ajax_helios_library_scan', [self::class, 'ajax']);
        \add_action('helios_images_delivery_sample', [Library_Index::class, 'observe']);
        \add_action('delete_attachment', [Library_Index::class, 'remove']);
    }

    public static function url(array $query = []): string
    {
        return \add_query_arg(['page' => Settings::PAGE_SLUG, 'library_review' => 1] + $query, \admin_url('admin.php'));
    }

    public static function selected(): bool
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only admin page routing.
        return isset($_GET['library_review']);
    }

    public static function ajax(): void
    {
        \check_ajax_referer('helios-admin', 'nonce');
        if (!\current_user_can('manage_options')) \wp_send_json_error(['message' => __('You cannot review this library.', 'eidothea-image-optimizer')], 403);
        $restart = isset($_POST['restart']) && 1 === \absint($_POST['restart']);
        $state = Library_Index::advance($restart);
        if (null === $state) {
            \wp_send_json_error(['message' => __('The scan could not continue. Retry, or start a fresh scan if settings changed.', 'eidothea-image-optimizer')], 409);
        }
        // translators: %s: number of inspected attachments.
        \wp_send_json_success(['complete' => $state['complete'], 'message' => \sprintf(__('Images scanned: %s', 'eidothea-image-optimizer'), \number_format_i18n($state['count']))]);
    }

    private static function filters(): array
    {
        return [
            'all' => __('All inspected images', 'eidothea-image-optimizer'),
            'savings' => __('Recorded or estimated savings', 'eidothea-image-optimizer'),
            'large' => __('Large dimensions', 'eidothea-image-optimizer'),
            'formats' => __('Missing modern copies', 'eidothea-image-optimizer'),
            'delivery' => __('Observed delivery gaps', 'eidothea-image-optimizer'),
            'attention' => __('Needs attention', 'eidothea-image-optimizer'),
            'usage' => __('Needs a usage check', 'eidothea-image-optimizer'),
            'outdated' => __('Settings changed or awaiting optimization', 'eidothea-image-optimizer'),
            'duplicates' => __('Exact byte matches on separate files', 'eidothea-image-optimizer'),
            'cleanup' => __('Images with Eidothea-created sizes', 'eidothea-image-optimizer'),
        ];
    }

    public static function render(): void
    {
        if (!\current_user_can('manage_options')) return;
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only filters and cursors. The scan endpoint verifies a nonce.
        $view = isset($_GET['library_view']) ? \sanitize_key(\wp_unslash($_GET['library_view'])) : '';
        $filter = isset($_GET['library_filter']) ? \sanitize_key(\wp_unslash($_GET['library_filter'])) : 'all';
        $id = isset($_GET['library_attachment']) ? \absint($_GET['library_attachment']) : 0;
        $cursor = isset($_GET['library_before']) ? \absint($_GET['library_before']) : PHP_INT_MAX;
        $score = isset($_GET['library_score']) ? \min(200, \absint($_GET['library_score'])) : 200;
        // phpcs:enable
        $state = Library_Index::state();
        $generation = (int) ($state['generation'] ?? 0);
        ?>
        <div class="wrap helios-admin helios-library">
            <h1><?php \esc_html_e('Image library review', 'eidothea-image-optimizer'); ?></h1>
            <p><a href="<?php echo \esc_url(\admin_url('admin.php?page=' . Settings::PAGE_SLUG)); ?>"><?php \esc_html_e('Back to Eidothea overview', 'eidothea-image-optimizer'); ?></a></p>
            <nav class="stoa-settings-nav" aria-label="<?php \esc_attr_e('Library review sections', 'eidothea-image-optimizer'); ?>">
                <a href="<?php echo \esc_url(self::url()); ?>" <?php echo '' === $view ? 'aria-current="page"' : ''; ?>><?php \esc_html_e('Opportunities', 'eidothea-image-optimizer'); ?></a>
                <a href="<?php echo \esc_url(self::url(['library_view' => 'storage'])); ?>" <?php echo 'storage' === $view ? 'aria-current="page"' : ''; ?>><?php \esc_html_e('Storage inventory', 'eidothea-image-optimizer'); ?></a>
                <a href="<?php echo \esc_url(self::url(['library_view' => 'history'])); ?>" <?php echo 'history' === $view ? 'aria-current="page"' : ''; ?>><?php \esc_html_e('Image action history', 'eidothea-image-optimizer'); ?></a>
            </nav>
            <?php
            if ('history' === $view) self::history($id, $cursor);
            elseif ('usage' === $view && $id && \current_user_can('edit_post', $id) && \wp_attachment_is_image($id)) self::usage($id, $generation);
            else {
                self::scan_controls($state);
                if ('storage' === $view) self::storage($generation);
                else self::opportunities($generation, $filter, $score, $cursor);
            }
            ?>
        </div>
        <?php
    }

    private static function scan_controls(array $state): void
    {
        ?>
        <section class="helios-card" data-helios-library-scan>
            <h2><?php \esc_html_e('Review the media library', 'eidothea-image-optimizer'); ?></h2>
            <p><?php \esc_html_e('Scan attachment records and their known local files. The scan only reads media and can resume in batches.', 'eidothea-image-optimizer'); ?></p>
            <?php if ($state) : ?>
                <p><?php
                /* translators: 1: scan start date, 2: number of scanned attachments. */
                echo \esc_html(\sprintf(__('Scan started %1$s. Images inspected: %2$s.', 'eidothea-image-optimizer'),
                    \wp_date(\get_option('date_format') . ' ' . \get_option('time_format'), (int) $state['generation']), \number_format_i18n($state['count'])));
                ?></p>
                <?php if (Library_Index::is_stale($state)) : ?><p><?php \esc_html_e('Settings changed since this scan started. Start a fresh scan for current estimates.', 'eidothea-image-optimizer'); ?></p><?php endif; ?>
            <?php endif; ?>
            <p class="helios-library-actions">
                <button type="button" class="button button-primary" data-helios-scan-next="0" <?php echo !empty($state['complete']) || Library_Index::is_stale($state) ? 'hidden' : ''; ?>><?php
                    echo \esc_html($state ? __('Continue scan', 'eidothea-image-optimizer') : __('Scan image library', 'eidothea-image-optimizer'));
                ?></button>
                <button type="button" class="button" data-helios-scan-next="1" <?php echo !$state ? 'hidden' : ''; ?>><?php \esc_html_e('Start a fresh scan', 'eidothea-image-optimizer'); ?></button>
                <a href="" data-helios-scan-refresh hidden><?php \esc_html_e('Show updated results', 'eidothea-image-optimizer'); ?></a>
                <span data-helios-scan-status role="status"></span>
            </p>
        </section>
        <?php
    }

    private static function opportunities(int $generation, string $filter, int $score, int $cursor): void
    {
        $filters = self::filters();
        if (!isset($filters[$filter])) $filter = 'all';
        $rows = $generation ? Library_Index::rows($generation, $filter, $score, $cursor) : [];
        $more = \count($rows) > Library_Index::PAGE_SIZE;
        if ($more) \array_pop($rows);
        ?>
        <section class="helios-card">
            <h2><?php \esc_html_e('Optimization opportunities', 'eidothea-image-optimizer'); ?></h2>
            <form method="get" class="helios-library-actions">
                <input type="hidden" name="page" value="<?php echo \esc_attr(Settings::PAGE_SLUG); ?>" />
                <input type="hidden" name="library_review" value="1" />
                <label for="helios-library-filter"><?php \esc_html_e('Filter images', 'eidothea-image-optimizer'); ?></label>
                <select id="helios-library-filter" name="library_filter">
                    <?php foreach ($filters as $key => $label) : ?><option value="<?php echo \esc_attr($key); ?>" <?php \selected($filter, $key); ?>><?php echo \esc_html($label); ?></option><?php endforeach; ?>
                </select>
                <button type="submit" class="button"><?php \esc_html_e('Apply filter', 'eidothea-image-optimizer'); ?></button>
            </form>
            <details class="helios-help"><summary><?php \esc_html_e('How ranking works', 'eidothea-image-optimizer'); ?></summary>
                <p><?php \esc_html_e('The larger savings figure contributes up to 40 points on a logarithmic scale. Large dimensions add 20, missing formats add 10, an observed delivery gap adds 35, and an actionable problem adds 50. A recorded format difference is a size comparison. An estimated resize saving is based on a sampled page.', 'eidothea-image-optimizer'); ?></p>
            </details>
            <?php if (!$rows) : ?><p><?php \esc_html_e('No scanned images match this view.', 'eidothea-image-optimizer'); ?></p><?php endif; ?>
            <div class="helios-library-grid">
                <?php foreach ($rows as $row) :
                    $id = (int) $row['attachment_id'];
                    if (!\current_user_can('edit_post', $id)) continue;
                    self::opportunity($id, (int) $row['score'], (int) $row['flags'], (array) \json_decode($row['snapshot'], true));
                endforeach; ?>
            </div>
            <?php if ($more) :
                $last = \end($rows); ?>
                <p><a class="button" href="<?php echo \esc_url(self::url(['library_filter' => $filter, 'library_score' => (int) $last['score'], 'library_before' => (int) $last['attachment_id']])); ?>"><?php \esc_html_e('Next images', 'eidothea-image-optimizer'); ?></a></p>
            <?php endif; ?>
        </section>
        <?php
    }

    private static function opportunity(int $id, int $score, int $flags, array $data): void
    {
        ?>
        <article class="helios-library-record">
            <h3><a href="<?php echo \esc_url(\get_edit_post_link($id, 'raw')); ?>"><?php echo \esc_html(\get_the_title($id)); ?></a></h3>
            <p><?php
            /* translators: 1: rank score, 2: current file size, 3: dimensions. */
            echo \esc_html(\sprintf(__('Score %1$d · Current file %2$s · %3$s', 'eidothea-image-optimizer'), $score,
                self::bytes((int) $data['bytes']), $data['width'] . ' × ' . $data['height']));
            ?></p>
            <?php if ($data['known']) : ?><p><?php
                /* translators: %s: formatted number of bytes. */
                echo \esc_html(\sprintf(__('Recorded modern-copy difference: %s.', 'eidothea-image-optimizer'), self::bytes((int) $data['known'])));
            ?></p><?php endif; ?>
            <?php if ($data['potential']) : ?><p><?php
                /* translators: %s: formatted number of bytes. */
                echo \esc_html(\sprintf(__('Estimated resize saving in the sample: %s.', 'eidothea-image-optimizer'), self::bytes((int) $data['potential'])));
            ?></p><?php endif; ?>
            <?php if ($data['missing']) : ?><p><?php
                /* translators: %s: WebP, AVIF or both. */
                echo \esc_html(\sprintf(__('Missing copies: %s.', 'eidothea-image-optimizer'), \implode(', ', \array_map('strtoupper', $data['missing']))));
            ?></p><?php endif; ?>
            <?php if ($flags & 64) : ?><p><?php \esc_html_e('Waiting for current optimization settings.', 'eidothea-image-optimizer'); ?></p><?php endif; ?>
            <?php if ($data['sample']) : ?>
                <p><a href="<?php echo \esc_url($data['sample']['page']); ?>"><?php \esc_html_e('Open observed page', 'eidothea-image-optimizer'); ?></a>
                    <?php if ($data['sample']['gap']) : ?> · <?php \esc_html_e('Browser selected the original while a modern copy existed.', 'eidothea-image-optimizer'); ?><?php endif; ?>
                    <?php if ($data['sample']['verified']) : ?> · <?php \esc_html_e('Sampled response bytes matched disk.', 'eidothea-image-optimizer'); ?><?php endif; ?>
                </p>
            <?php endif; ?>
            <?php if ($data['reason'] && Converter::reason_label($data['reason'])) : ?><p><?php echo \esc_html(Converter::reason_label($data['reason'])); ?></p><?php endif; ?>
            <?php if ($data['incomplete']) : ?><p><?php \esc_html_e('Some files in this record could not be inspected.', 'eidothea-image-optimizer'); ?></p><?php endif; ?>
            <p class="helios-library-actions">
                <a href="<?php echo \esc_url(self::url(['library_view' => 'usage', 'library_attachment' => $id])); ?>"><?php \esc_html_e('Review usage and duplicates', 'eidothea-image-optimizer'); ?></a>
                <a href="<?php echo \esc_url(self::url(['library_view' => 'history', 'library_attachment' => $id])); ?>"><?php \esc_html_e('View history', 'eidothea-image-optimizer'); ?></a>
                <?php if (Responsive_Cleanup::has_sizes($id)) : ?><a href="<?php echo \esc_url(Responsive_Cleanup::url($id)); ?>"><?php \esc_html_e('Preview size cleanup', 'eidothea-image-optimizer'); ?></a><?php endif; ?>
                <?php if (!empty($data['blocked']) && \get_post_meta($id, Replacement::JOURNAL, true)) : ?>
                    <a href="<?php echo \esc_url(Replacement::url($id)); ?>"><?php \esc_html_e('Open replacement recovery', 'eidothea-image-optimizer'); ?></a>
                <?php elseif (\in_array($data['reason'], ['time_limit','too_large','original_unavailable'], true)) : ?>
                    <a href="<?php echo \esc_url(Replacement::url($id)); ?>"><?php \esc_html_e('Replace image', 'eidothea-image-optimizer'); ?></a>
                <?php elseif (!$data['blocked']) : ?>
                    <a href="<?php echo \esc_url(\get_edit_post_link($id, 'raw')); ?>"><?php \esc_html_e('Open image optimization controls', 'eidothea-image-optimizer'); ?></a>
                <?php endif; ?>
            </p>
        </article>
        <?php
    }

    private static function storage(int $generation): void
    {
        $labels = [
            'public' => __('Full-size public images', 'eidothea-image-optimizer'), 'thumbnail' => __('Thumbnails', 'eidothea-image-optimizer'),
            'webp' => __('WebP copies', 'eidothea-image-optimizer'), 'avif' => __('AVIF copies', 'eidothea-image-optimizer'),
            'private' => __('Verified original backups and retained versions', 'eidothea-image-optimizer'),
            'unknown' => __('Unknown or unowned files', 'eidothea-image-optimizer'),
        ];
        $rows = $generation ? \array_column(Library_Index::storage($generation), null, 'kind') : [];
        ?>
        <section class="helios-card">
            <h2><?php \esc_html_e('Storage inventory', 'eidothea-image-optimizer'); ?></h2>
            <p><?php \esc_html_e('Logical file sizes in the attachment snapshot. Shared paths are counted once. Allocated disk space and files outside the inspected attachment paths are outside this count.', 'eidothea-image-optimizer'); ?></p>
            <?php if (!$generation) : ?><p><?php \esc_html_e('Scan the library to see storage totals.', 'eidothea-image-optimizer'); ?></p><?php else : ?>
            <?php $incomplete = Library_Index::incomplete($generation); if ($incomplete) : ?>
                <p><?php
                /* translators: %s: number of incomplete attachment records. */
                echo \esc_html(\sprintf(__('Incomplete attachment records: %s. Totals cover the files inspected so far.', 'eidothea-image-optimizer'), \number_format_i18n($incomplete)));
                ?></p>
            <?php endif; ?>
            <dl class="helios-library-grid">
                <?php foreach (Library_Index::KINDS as $kind => $index) : $row = $rows[$index] ?? []; ?>
                    <div class="helios-library-record"><dt><?php echo \esc_html($labels[$kind]); ?></dt>
                        <dd><?php echo \esc_html(self::bytes((int) ($row['bytes'] ?? 0))); ?> · <?php echo \esc_html(\number_format_i18n((int) ($row['files'] ?? 0))); ?></dd></div>
                <?php endforeach; ?>
            </dl>
            <?php endif; ?>
            <details class="helios-help"><summary><?php \esc_html_e('Review space you could reclaim', 'eidothea-image-optimizer'); ?></summary>
                <p><?php \esc_html_e('Use Preview size cleanup on an image with Eidothea-created sizes. It lists the exact verified files and bytes before deletion. Backups and copies without ownership evidence stay protected.', 'eidothea-image-optimizer'); ?></p>
                <p><a href="<?php echo \esc_url(self::url(['library_filter' => 'cleanup'])); ?>"><?php \esc_html_e('Review images', 'eidothea-image-optimizer'); ?></a></p>
            </details>
        </section>
        <?php
    }

    private static function usage(int $id, int $generation): void
    {
        $references = Library_References::inspect($id);
        $duplicates = $generation ? Library_Index::duplicates($generation, $id) : [];
        ?>
        <section class="helios-card">
            <h2><?php echo \esc_html(\get_the_title($id)); ?></h2>
            <p><a href="<?php echo \esc_url(\get_edit_post_link($id, 'raw')); ?>"><?php \esc_html_e('Edit image', 'eidothea-image-optimizer'); ?></a></p>
            <h3><?php \esc_html_e('Exact duplicates', 'eidothea-image-optimizer'); ?></h3>
            <p><?php \esc_html_e('Matches compare the public files byte for byte at scan time. Images that merely look alike and attachment records sharing one path are separate cases.', 'eidothea-image-optimizer'); ?></p>
            <?php if ($duplicates) : ?><ul><?php foreach ($duplicates as $candidate) :
                if (!\current_user_can('edit_post', $candidate)) continue; ?>
                    <li><a href="<?php echo \esc_url(\get_edit_post_link($candidate, 'raw')); ?>"><?php echo \esc_html(\get_the_title($candidate)); ?></a></li>
                <?php endforeach; ?></ul><?php else : ?><p><?php \esc_html_e('No exact match found in scanned files with a checksum.', 'eidothea-image-optimizer'); ?></p><?php endif; ?>
            <h3><?php \esc_html_e('Known references and usage clues', 'eidothea-image-optimizer'); ?></h3>
            <?php if (!$references['posts'] && !$references['pages']) : ?><p><?php \esc_html_e('No references found in this sample. Review manually before removing or replacing media.', 'eidothea-image-optimizer'); ?></p><?php endif; ?>
            <ul>
                <?php foreach ($references['posts'] as $post => $signals) :
                    if (!\current_user_can('edit_post', $post)) continue; ?>
                    <li><a href="<?php echo \esc_url(\get_edit_post_link($post, 'raw')); ?>"><?php echo \esc_html(\get_the_title($post)); ?></a>
                        · <?php echo \esc_html(\implode(', ', $signals)); ?></li>
                <?php endforeach; ?>
                <?php foreach ($references['pages'] as $url) : ?><li><a href="<?php echo \esc_url($url); ?>"><?php echo \esc_html($url); ?></a> · <?php \esc_html_e('Observed page', 'eidothea-image-optimizer'); ?></li><?php endforeach; ?>
            </ul>
            <details class="helios-help"><summary><?php \esc_html_e('What was checked', 'eidothea-image-optimizer'); ?></summary>
                <p><?php
                    /* translators: 1: number of content records, 2: number of metadata records. */
                    echo \esc_html(\sprintf(__('Sampled %1$d content records and %2$d featured-image, gallery or Elementor metadata records. Inline CSS can appear in stored content. External stylesheets, dynamic output, custom integrations and links from other sites need separate checks.', 'eidothea-image-optimizer'),
                        $references['post_count'], $references['meta_count']));
                ?></p>
                <?php if ($references['limited']) : ?><p><?php \esc_html_e('Some records exceeded the scan limits or could not be read.', 'eidothea-image-optimizer'); ?></p><?php endif; ?>
            </details>
        </section>
        <?php
    }

    private static function history(int $id, int $cursor): void
    {
        if ($id && !\current_user_can('edit_post', $id)) return;
        $rows = Library_History::rows($id, $cursor);
        $more = \count($rows) > Library_Index::PAGE_SIZE;
        if ($more) \array_pop($rows);
        $actions = ['optimize' => __('Optimize', 'eidothea-image-optimizer'), 'restore' => __('Restore', 'eidothea-image-optimizer'), 'replace' => __('Replace', 'eidothea-image-optimizer'), 'recover' => __('Recover replacement', 'eidothea-image-optimizer')];
        $sources = ['admin' => __('WordPress admin', 'eidothea-image-optimizer'), 'automatic' => __('Automatic upload', 'eidothea-image-optimizer'), 'cli' => 'WP-CLI', 'cron' => 'WP-Cron', 'rest' => 'REST'];
        $outcomes = ['optimized' => __('Optimized', 'eidothea-image-optimizer'), 'partial' => __('Partly optimized', 'eidothea-image-optimizer'), 'skipped' => __('Left unchanged', 'eidothea-image-optimizer'), 'success' => __('Completed', 'eidothea-image-optimizer'), 'failed' => __('Failed', 'eidothea-image-optimizer')];
        ?>
        <section class="helios-card">
            <h2><?php \esc_html_e('Image action history', 'eidothea-image-optimizer'); ?></h2>
            <?php if ($id) : ?><p><?php echo \esc_html(\get_the_title($id)); ?></p><?php endif; ?>
            <p><?php
            /* translators: %d: days of retained action history. */
            echo \esc_html(\sprintf(__('Records new actions for up to %d days and keeps up to 50 entries per image. Earlier events were not imported.', 'eidothea-image-optimizer'), Library_History::retention()));
            ?></p>
            <p><a href="<?php echo \esc_url(\admin_url('admin.php?page=' . Settings::PAGE_SLUG) . '#helios-settings'); ?>"><?php \esc_html_e('Change history retention in Settings', 'eidothea-image-optimizer'); ?></a></p>
            <?php if (!$rows) : ?><p><?php \esc_html_e('No actions recorded in this period.', 'eidothea-image-optimizer'); ?></p><?php endif; ?>
            <?php foreach ($rows as $row) :
                $media = (int) $row['attachment_id'];
                $entry = (array) \json_decode($row['snapshot'], true);
                if (!isset($actions[$entry['action'] ?? '']) || !\current_user_can('edit_post', $media)) continue;
                ?>
                <details class="helios-help helios-library-record">
                    <summary><?php echo \esc_html(\wp_date(\get_option('date_format') . ' ' . \get_option('time_format'), (int) $row['happened']) . ' · ' .
                        $actions[$entry['action']] . ' · ' . ($outcomes[$entry['outcome']] ?? '') . ' · ' . \get_the_title($media)); ?></summary>
                    <p><?php echo \esc_html($sources[$entry['source']] ?? ''); ?><?php if ($entry['actor']) :
                        /* translators: %d: WordPress user ID recorded for this action. */
                        echo ' · ' . \esc_html(\sprintf(__('User #%d', 'eidothea-image-optimizer'), $entry['actor']));
                    endif; ?></p>
                    <p><?php
                    /* translators: 1: file size before, 2: file size after, 3: duration in seconds. */
                    echo \esc_html(\sprintf(__('Full-size file: %1$s → %2$s · %3$s seconds', 'eidothea-image-optimizer'), self::bytes($entry['before']), self::bytes($entry['after']), \number_format_i18n($entry['seconds'], 2)));
                    ?></p>
                    <p><?php
                    $e = $entry['encoding'];
                    $presets = ['balanced' => __('Balanced', 'eidothea-image-optimizer'), 'maximum' => __('Maximum savings', 'eidothea-image-optimizer'),
                        'lossless' => __('Lossless', 'eidothea-image-optimizer'), 'custom' => __('Custom quality', 'eidothea-image-optimizer')];
                    echo \esc_html(($presets[$e['preset']] ?? '') . ' · JPEG ' . $e['jpeg'] . ' · WebP ' . $e['webp'] . ' · AVIF ' . $e['avif']);
                    ?></p>
                    <?php if (Converter::reason_label($entry['reason'])) : ?><p><?php echo \esc_html(Converter::reason_label($entry['reason'])); ?></p><?php endif; ?>
                </details>
            <?php endforeach; ?>
            <?php if ($more) :
                $last = \end($rows); ?>
                <p><a class="button" href="<?php echo \esc_url(self::url(['library_view' => 'history', 'library_attachment' => $id, 'library_before' => (int) $last['id']])); ?>"><?php \esc_html_e('Older actions', 'eidothea-image-optimizer'); ?></a></p>
            <?php endif; ?>
        </section>
        <?php
    }

    private static function bytes(int $bytes): string
    {
        return 0 === $bytes ? '0 B' : (string) \size_format($bytes, 1);
    }
}
