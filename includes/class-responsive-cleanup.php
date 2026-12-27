<?php

namespace WPHeroes\Eidothea;

\defined('ABSPATH') || exit;

/** Ownership and evidence for individually retired responsive sizes. */
final class Responsive_Cleanup
{
    public const WIDTHS = [480, 768, 960, 1280, 1600];

    public static function is_width(int $width): bool
    {
        return \in_array($width, self::WIDTHS, true);
    }

    public static function key(int $width): string
    {
        return '_helios_responsive_' . $width;
    }

    public static function save(int $id, string $key, array $record): bool
    {
        return (bool) \update_post_meta($id, $key, $record) || $record === \get_post_meta($id, $key, true);
    }

    public static function has_sizes(int $id): bool
    {
        $metadata = \wp_get_attachment_metadata($id, true);
        foreach (self::WIDTHS as $width) {
            if (isset($metadata['sizes']['helios-responsive-' . $width]) || \get_post_meta($id, self::key($width), true)) return true;
        }
        return false;
    }

    public static function url(int $id): string
    {
        return \add_query_arg('responsive_attachment', $id, \admin_url('admin.php?page=helios-images')) . '#helios-backups';
    }

    public static function register(): void
    {
        \add_action('admin_post_helios_responsive_cleanup', [self::class, 'submit']);
    }

    public static function submit(): void
    {
        if (!\current_user_can('manage_options')) \wp_die('', '', ['response' => 403]);
        \check_admin_referer('helios_responsive_cleanup');
        $id = \absint(\wp_unslash($_POST['attachment'] ?? 0));
        $width = \absint(\wp_unslash($_POST['width'] ?? 0));
        $action = \sanitize_key(\wp_unslash($_POST['task'] ?? ''));
        $confirmed = 'yes' === \sanitize_text_field(\wp_unslash($_POST['confirmed'] ?? ''));
        $plan = \sanitize_text_field(\wp_unslash($_POST['cleanup_plan'] ?? ''));
        $status = (new Converter())->manage_responsive_size($id, $width, $action, $confirmed, $plan);
        \set_transient('helios_responsive_notice_' . \get_current_user_id(), $status, 60);
        \wp_safe_redirect(self::url($id));
        exit;
    }

    /** Pages already associated with this attachment, or its public parent/homepage. */
    public static function pages(int $id): array
    {
        $pages = [];
        foreach ((array) \get_option(Page_Cache::REFERENCES, []) as $url => $ids) {
            if (\in_array($id, (array) $ids, true) && Delivery_Audit::page($url)) $pages[] = $url;
        }
        $parent = (int) \wp_get_post_parent_id($id);
        if ($parent && ($url = Delivery_Audit::page((string) \get_permalink($parent)))) $pages[] = $url;
        return \array_values(\array_unique($pages ?: [\home_url('/')]));
    }

    public static function record_page(string $page, int $time, array $viewports): void
    {
        $key = 'helios_responsive_checks_' . \get_current_user_id();
        $reports = \get_transient($key);
        $reports = \is_array($reports) ? $reports : [];
        unset($reports[$page]);
        $reports[$page] = ['time' => $time, 'viewports' => $viewports];
        \set_transient($key, \array_slice($reports, -55, null, true), HOUR_IN_SECONDS);
    }

    /** Check newer page reports and literal references in WordPress data. Fail closed on incomplete checks. */
    public static function confirmed_unused(string $name, int $id, int $retiredAt, array $pages): bool
    {
        $reports = \get_transient('helios_responsive_checks_' . \get_current_user_id());
        if ($retiredAt <= 0 || !$pages || !\is_array($reports)) return false;
        foreach ($pages as $page) {
            $report = $reports[$page] ?? [];
            if (($report['time'] ?? 0) <= $retiredAt || \time() - $report['time'] > HOUR_IN_SECONDS) return false;
            foreach ([390, 1366] as $width) {
                $sample = $report['viewports'][$width] ?? [];
                if (empty($sample['reference_scan_complete']) || \in_array($name, $sample['responsive_files'] ?? [], true)) return false;
            }
        }

        global $wpdb;
        $pattern = '%' . $wpdb->esc_like($name) . '%';
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Live reference checks immediately before deletion; cached answers could erase a newly referenced file.
        // Metadata and serialized builder data lack a filename index. Bound the interactive scan.
        $lastPost = $wpdb->get_var("SELECT MAX(ID) FROM {$wpdb->posts}");
        if ($wpdb->last_error || (int) $lastPost > 100000) return false;
        $lastMeta = $wpdb->get_var("SELECT MAX(meta_id) FROM {$wpdb->postmeta}");
        if ($wpdb->last_error || (int) $lastMeta > 300000) return false;
        $lastOption = $wpdb->get_var("SELECT MAX(option_id) FROM {$wpdb->options}");
        if ($wpdb->last_error || (int) $lastOption > 100000) return false;
        $posts = $wpdb->get_var($wpdb->prepare("SELECT ID FROM {$wpdb->posts} WHERE post_content LIKE %s OR post_excerpt LIKE %s LIMIT 1", $pattern, $pattern));
        if ($posts !== null || $wpdb->last_error) return false;
        $meta = $wpdb->get_var($wpdb->prepare("SELECT meta_id FROM {$wpdb->postmeta} WHERE meta_value LIKE %s AND (post_id <> %d OR meta_key NOT LIKE %s) LIMIT 1", $pattern, $id, $wpdb->esc_like('_helios_') . '%'));
        if ($meta !== null || $wpdb->last_error) return false;
        $options = $wpdb->get_var($wpdb->prepare("SELECT option_id FROM {$wpdb->options} WHERE option_value LIKE %s AND option_name NOT LIKE %s AND option_name NOT IN (%s, %s) LIMIT 1", $pattern, $wpdb->esc_like('_transient_') . '%', Page_Cache::STATUS, 'cron'));
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
        if ($options !== null || $wpdb->last_error) return false;
        // Our queued invalidations and dispatch history refer to URLs solely to clear caches.
        foreach ((array) \_get_cron_array() as $hooks) {
            foreach ($hooks as $hook => $jobs) {
                if ($hook === Page_Cache::HOOK) continue;
                $jobsJson = \wp_json_encode($jobs, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                if ($jobsJson === false || \strpos($jobsJson, $name) !== false || \strpos($jobsJson, \rawurlencode($name)) !== false) return false;
            }
        }
        return true;
    }

    public static function render(): void
    {
        if (!\current_user_can('manage_options')) return;
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only attachment selection; mutations use a nonce-protected POST.
        $id = \absint(\wp_unslash($_GET['responsive_attachment'] ?? 0));
        if (!$id || !\current_user_can('edit_post', $id) || !\wp_attachment_is_image($id)) return;
        $notice = \get_transient('helios_responsive_notice_' . \get_current_user_id());
        if ($notice) \delete_transient('helios_responsive_notice_' . \get_current_user_id());
        $messages = [
            'retired' => __('Size withdrawn. Check the pages below before deleting its files.', 'eidothea-image-optimizer'),
            'restored' => __('Size returned to the responsive image list.', 'eidothea-image-optimizer'),
            'deleted' => __('Verified responsive files deleted.', 'eidothea-image-optimizer'),
            'referenced' => __('Deletion blocked. A reference was found or a fresh page check is missing or incomplete.', 'eidothea-image-optimizer'),
            'stale_plan' => __('The file plan changed or expired. Review it again before deleting.', 'eidothea-image-optimizer'),
            'blocked' => __('Action blocked. Check the file, pending image work or ownership record.', 'eidothea-image-optimizer'),
        ];
        $metadata = \wp_get_attachment_metadata($id, true);
        ?>
        <section class="helios-card" aria-label="<?php \esc_attr_e('Manage added image sizes', 'eidothea-image-optimizer'); ?>">
            <h2><?php \esc_html_e('Manage added image sizes', 'eidothea-image-optimizer'); ?></h2>
            <p><?php echo \esc_html(\get_the_title($id)); ?></p>
            <?php if (isset($messages[$notice])) : ?><p role="status"><?php echo \esc_html($messages[$notice]); ?></p><?php endif; ?>
            <ol class="helios-steps">
                <li><?php \esc_html_e('Withdraw a size so WordPress stops offering it to browsers.', 'eidothea-image-optimizer'); ?></li>
                <li><?php \esc_html_e('Refresh affected caches and run a fresh delivery check on the listed pages.', 'eidothea-image-optimizer'); ?></li>
                <li><?php \esc_html_e('Check links in custom code, external sites and access logs. Confirm the file is unused before deleting it.', 'eidothea-image-optimizer'); ?></li>
            </ol>
            <p><a href="#helios-settings"><?php \esc_html_e('Open delivery checks', 'eidothea-image-optimizer'); ?></a></p>
            <?php foreach (self::WIDTHS as $width) :
                $record = \get_post_meta($id, self::key($width), true);
                $size = $metadata['sizes']['helios-responsive-' . $width] ?? null;
                if (!$record && !$size) continue;
                $phase = $record['phase'] ?? '';
                ?>
                <details class="helios-help">
                    <summary><?php echo \esc_html((string) $width . ' px'); ?></summary>
                    <?php if (!$record) : ?>
                        <p><?php \esc_html_e('This older size has no verified ownership record. Deletion is unavailable.', 'eidothea-image-optimizer'); ?></p>
                    <?php else : ?>
                        <p><code><?php echo \esc_html($record['size']['file'] ?? ''); ?></code></p>
                        <?php if (\in_array($phase, ['retired', 'deleting'], true)) : ?>
                            <ul><?php foreach ((array) ($record['pages'] ?? []) as $url) : ?><li><?php echo \esc_html($url); ?></li><?php endforeach; ?></ul>
                            <?php $preview = (new Converter())->responsive_cleanup_preview($id, $width); ?>
                            <?php if ($preview) : ?>
                                <p><?php
                                /* translators: 1: number of files, 2: formatted total file size. */
                                echo \esc_html(\sprintf(__('Deletion preview: %1$d files · %2$s of logical storage.', 'eidothea-image-optimizer'),
                                    \count($preview['files']), \size_format($preview['bytes'], 1) ?: '0 B'));
                                ?></p>
                                <ul><?php foreach ($preview['files'] as $entry) : ?>
                                    <li><code><?php echo \esc_html($entry['path']); ?></code> · <?php echo \esc_html(\size_format($entry['bytes'], 1) ?: '0 B'); ?></li>
                                <?php endforeach; ?></ul>
                                <p><?php \esc_html_e('After deletion this size and its own copies cannot be restored. The full-size original and other sizes are kept.', 'eidothea-image-optimizer'); ?></p>
                                <?php self::form($id, $width, 'delete', __('Permanently delete this size', 'eidothea-image-optimizer'), $preview['nonce']); ?>
                            <?php else : ?><p><?php \esc_html_e('No verified deletion plan is available for this size.', 'eidothea-image-optimizer'); ?></p><?php endif; ?>
                            <?php if ($phase === 'retired') self::form($id, $width, 'restore', __('Offer this size again', 'eidothea-image-optimizer')); ?>
                        <?php else : ?>
                            <?php self::form($id, $width, 'retire', __('Withdraw this size', 'eidothea-image-optimizer')); ?>
                        <?php endif; ?>
                    <?php endif; ?>
                </details>
            <?php endforeach; ?>
        </section>
        <?php
    }

    private static function form(int $id, int $width, string $task, string $title, string $plan = ''): void
    {
        ?>
        <form method="post" action="<?php echo \esc_url(\admin_url('admin-post.php')); ?>">
            <?php \wp_nonce_field('helios_responsive_cleanup'); ?>
            <input type="hidden" name="action" value="helios_responsive_cleanup" />
            <input type="hidden" name="attachment" value="<?php echo (int) $id; ?>" />
            <input type="hidden" name="width" value="<?php echo (int) $width; ?>" />
            <input type="hidden" name="task" value="<?php echo \esc_attr($task); ?>" />
            <?php if ($task === 'delete') : ?>
                <input type="hidden" name="cleanup_plan" value="<?php echo \esc_attr($plan); ?>" />
                <p><label><input type="checkbox" name="confirmed" value="yes" required /> <?php \esc_html_e('I checked that this size and its WebP/AVIF copies are no longer used.', 'eidothea-image-optimizer'); ?></label></p>
            <?php endif; ?>
            <p><button class="button" type="submit"><?php echo \esc_html($title); ?></button></p>
        </form>
        <?php
    }
}
