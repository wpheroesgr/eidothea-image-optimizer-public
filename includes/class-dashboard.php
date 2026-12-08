<?php

namespace WPHeroes\Kirke;

\defined('ABSPATH') || exit;

/** Read-only snapshot for the main WordPress dashboard. */
class Dashboard
{
    private Settings $settings;

    public function __construct(Settings $settings)
    {
        $this->settings = $settings;
    }

    public function register_hooks(): void
    {
        \add_action('wp_dashboard_setup', [$this, 'register_widget']);
        \add_action('admin_enqueue_scripts', [$this, 'enqueue_assets']);
    }

    public function register_widget(): void
    {
        if (\current_user_can('manage_options')) {
            \wp_add_dashboard_widget('helios_images_dashboard', __('Kirke · Image optimization', 'kirke-image-optimizer'), [$this, 'render']);
        }
    }

    public function enqueue_assets(string $hook): void
    {
        if ('index.php' === $hook && \current_user_can('manage_options')) {
            \wp_enqueue_style('helios-dashboard', PLUGIN_URL . 'assets/css/dashboard.css', [], PLUGIN_VERSION);
        }
    }

    public function render(): void
    {
        if (! \current_user_can('manage_options')) {
            return;
        }
        $counts = $this->settings->get_media_counts();
        $total = (int) $counts['total'];
        $source = (int) $counts['source_total'];
        $saved = (int) $counts['saved_total'];
        $current = \max(0, $total - (int) $counts['pending'] - (int) ($counts['migration_skipped'] ?? 0));
        $reduction = \max(0, \min(100, (float) $counts['average_saved_percent']));
        $percent = $total > 0 ? (int) \round($current / $total * 100) : 0;
        $url = \admin_url('admin.php?page=' . Settings::PAGE_SLUG);
        ?>
        <div class="helios-dashboard">
            <?php if (0 === $total) : ?>
                <p><?php \esc_html_e('Add images to see optimization and savings here.', 'kirke-image-optimizer'); ?></p>
            <?php else : ?>
                <?php echo self::download_summary(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped shared component. ?>
                <section class="helios-dashboard__section">
                    <h3><?php \esc_html_e('Original files on your server', 'kirke-image-optimizer'); ?></h3>
                    <?php if ($source > 0) : ?>
                        <p class="helios-dashboard__headline">
                            <strong><?php echo \esc_html(self::bytes($saved)); ?></strong>
                            <?php
                            /* translators: %s: percentage reduction of original files. */
                            echo \esc_html(\sprintf(__('saved by compressing originals (%s%%)', 'kirke-image-optimizer'), \number_format_i18n($reduction, 1)));
                            ?>
                        </p>
                        <dl class="helios-dashboard__comparison">
                            <div><dt><?php \esc_html_e('Before compression', 'kirke-image-optimizer'); ?></dt><dd><?php echo \esc_html(self::bytes($source)); ?></dd></div>
                            <div><dt><?php \esc_html_e('After compression', 'kirke-image-optimizer'); ?></dt><dd><?php echo \esc_html(self::bytes(\max(0, $source - $saved))); ?></dd></div>
                        </dl>
                        <p class="description"><?php \esc_html_e('Original images and thumbnails only. WebP/AVIF copies and backups are separate.', 'kirke-image-optimizer'); ?></p>
                    <?php else : ?>
                        <p><?php \esc_html_e('No compression results yet. Open Kirke to optimize your library.', 'kirke-image-optimizer'); ?></p>
                    <?php endif; ?>
                </section>
                <?php /* translators: 1: current images, 2: library image count, 3: percentage. */ ?>
                <p class="helios-dashboard__progress-label"><?php echo \esc_html(\sprintf(__('Library up to date: %1$s of %2$s images (%3$s%%)', 'kirke-image-optimizer'), \number_format_i18n($current), \number_format_i18n($total), \number_format_i18n($percent))); ?></p>
                <progress class="helios-dashboard__progress" max="100" value="<?php echo \esc_attr((string) $percent); ?>" aria-label="<?php \esc_attr_e('Library up to date', 'kirke-image-optimizer'); ?>"><?php echo \esc_html($percent . '%'); ?></progress>
                <dl class="helios-dashboard__counts">
                    <div><dt><?php \esc_html_e('Awaiting optimization', 'kirke-image-optimizer'); ?></dt><dd><?php echo \esc_html(\number_format_i18n(\max(0, (int) $counts['pending'] - (int) $counts['attention']))); ?></dd></div>
                    <div><dt><?php \esc_html_e('Need attention', 'kirke-image-optimizer'); ?></dt><dd><?php echo \esc_html(\number_format_i18n((int) $counts['attention'])); ?></dd></div>
                    <?php if (!empty($counts['migration_skipped'])) : ?>
                        <div><dt><?php \esc_html_e('Excluded from optimization', 'kirke-image-optimizer'); ?></dt><dd><?php echo \esc_html(\number_format_i18n((int) $counts['migration_skipped'])); ?></dd></div>
                    <?php endif; ?>
                </dl>
                <?php if ((int) $counts['attention'] > 0) : ?>
                    <p class="helios-dashboard__attention"><?php \esc_html_e('Some images need attention. Open Kirke to review them.', 'kirke-image-optimizer'); ?></p>
                <?php endif; ?>
            <?php endif; ?>
            <p class="helios-dashboard__actions"><a class="button button-primary" href="<?php echo \esc_url($url); ?>"><?php \esc_html_e('Open Kirke', 'kirke-image-optimizer'); ?></a> <a href="<?php echo \esc_url(\admin_url('upload.php')); ?>"><?php \esc_html_e('Media Library', 'kirke-image-optimizer'); ?></a></p>
        </div>
        <?php
    }

    private static function bytes(int $bytes): string
    {
        return $bytes > 0 ? (string) \size_format($bytes, 1) : '0 B';
    }

    /** Escaped shared component for the dashboard widget and Kirke Overview. */
    public static function download_summary(): string
    {
        if (! \current_user_can('manage_options')) return '';
        $stats = (new Download_Stats())->totals();
        \ob_start();
        ?>
        <section class="helios-dashboard__section helios-dashboard__downloads">
            <h3><?php \esc_html_e('Image downloads for visitors', 'kirke-image-optimizer'); ?></h3>
            <?php if (!$stats['ready']) : ?>
                <p><?php \esc_html_e('Preparing statistics. Refresh shortly; images are not being recompressed.', 'kirke-image-optimizer'); ?></p>
            <?php elseif (empty($stats['source'])) : ?>
                <p><?php \esc_html_e('Optimize images to see estimated download savings.', 'kirke-image-optimizer'); ?></p>
            <?php else : ?>
                <p class="helios-dashboard__headline">
                    <strong><?php echo \esc_html(\number_format_i18n((float) $stats['percent'], 1) . '%'); ?></strong>
                    <?php \esc_html_e('less data to download (estimate)', 'kirke-image-optimizer'); ?>
                </p>
                <p class="helios-dashboard__breakdown">
                    <?php if ($stats['active']) : ?>
                        <?php /* translators: %s: additional download savings from WebP and AVIF. */ ?>
                        <?php echo \esc_html(\sprintf(__('WebP/AVIF save an extra %s.', 'kirke-image-optimizer'), self::bytes((int) $stats['extra']))); ?>
                    <?php else : ?>
                        <?php \esc_html_e('WebP/AVIF delivery is off.', 'kirke-image-optimizer'); ?>
                    <?php endif; ?>
                </p>
                <details class="helios-help"><summary><?php \esc_html_e('How these savings are estimated', 'kirke-image-optimizer'); ?></summary>
                    <dl class="helios-dashboard__comparison">
                        <div><dt><?php \esc_html_e('Before optimization', 'kirke-image-optimizer'); ?></dt><dd><?php echo \esc_html(self::bytes((int) $stats['source'])); ?></dd></div>
                        <div><dt><?php \esc_html_e('With Kirke (estimated)', 'kirke-image-optimizer'); ?></dt><dd><?php echo \esc_html(self::bytes((int) $stats['download'])); ?></dd></div>
                    </dl>
                    <?php /* translators: %s: total estimated download savings. */ ?>
                    <p><?php echo \esc_html(\sprintf(__('%s less to download in total.', 'kirke-image-optimizer'), self::bytes((int) $stats['saved']))); ?></p>
                    <?php /* translators: %s: recorded attachment count. */ ?>
                    <p class="description"><?php echo \esc_html(\sprintf(__('Kirke counts each file once across %s recorded images and their thumbnails, using the formats selected in your delivery settings. Actual downloads vary by page, browser and cache.', 'kirke-image-optimizer'), \number_format_i18n((int) $stats['records']))); ?></p>
                </details>
            <?php endif; ?>
        </section>
        <?php
        return (string) \ob_get_clean();
    }
}
