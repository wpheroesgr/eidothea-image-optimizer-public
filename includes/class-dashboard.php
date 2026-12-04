<?php

namespace WPHeroes\Helios;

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
            \wp_add_dashboard_widget('helios_images_dashboard', __('Helios · Image optimization', 'helios-images'), [$this, 'render']);
        }
    }

    public function enqueue_assets(string $hook): void
    {
        if ('index.php' === $hook && \current_user_can('manage_options')) {
            \wp_enqueue_style('helios-dashboard', HELIOS_IMAGES_URL . 'assets/css/dashboard.css', [], HELIOS_IMAGES_VERSION);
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
        $current = \max(0, $total - (int) $counts['pending']);
        $reduction = \max(0, \min(100, (float) $counts['average_saved_percent']));
        $percent = $total > 0 ? (int) \round($current / $total * 100) : 0;
        $url = \admin_url('admin.php?page=' . Settings::PAGE_SLUG);
        ?>
        <div class="helios-dashboard">
            <?php if (0 === $total) : ?>
                <p><?php \esc_html_e('Add images to see optimization and savings here.', 'helios-images'); ?></p>
            <?php else : ?>
                <?php echo self::download_summary(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped shared component. ?>
                <div class="helios-dashboard__highlights">
                    <div class="helios-dashboard__reduction">
                        <strong><?php echo \esc_html($source > 0 ? \number_format_i18n($reduction, 1) . '%' : '—'); ?></strong>
                        <span><?php \esc_html_e('Original file reduction', 'helios-images'); ?></span>
                    </div>
                    <div class="helios-dashboard__saved">
                        <strong><?php echo \esc_html(self::bytes($saved)); ?></strong>
                        <span><?php \esc_html_e('Space saved', 'helios-images'); ?></span>
                    </div>
                </div>
                <?php if ($source > 0) : ?>
                    <dl class="helios-dashboard__sizes">
                        <div><dt><?php \esc_html_e('Before compression', 'helios-images'); ?></dt><dd><?php echo \esc_html(self::bytes($source)); ?></dd></div>
                        <div><dt><?php \esc_html_e('After compression', 'helios-images'); ?></dt><dd><?php echo \esc_html(self::bytes(\max(0, $source - $saved))); ?></dd></div>
                    </dl>
                    <p class="description"><?php \esc_html_e('Recorded original images and thumbnails, excluding modern-format copies.', 'helios-images'); ?></p>
                <?php else : ?>
                    <p><?php \esc_html_e('No compression results yet. Open Helios to optimize your library.', 'helios-images'); ?></p>
                <?php endif; ?>
                <?php /* translators: 1: current images, 2: library image count, 3: percentage. */ ?>
                <p class="helios-dashboard__progress-label"><?php echo \esc_html(\sprintf(__('Library up to date: %1$s of %2$s images (%3$s%%)', 'helios-images'), \number_format_i18n($current), \number_format_i18n($total), \number_format_i18n($percent))); ?></p>
                <progress class="helios-dashboard__progress" max="100" value="<?php echo \esc_attr((string) $percent); ?>" aria-label="<?php \esc_attr_e('Library up to date', 'helios-images'); ?>"><?php echo \esc_html($percent . '%'); ?></progress>
                <dl class="helios-dashboard__counts">
                    <div><dt><?php \esc_html_e('Awaiting optimization', 'helios-images'); ?></dt><dd><?php echo \esc_html(\number_format_i18n(\max(0, (int) $counts['pending'] - (int) $counts['attention']))); ?></dd></div>
                    <div><dt><?php \esc_html_e('Need attention', 'helios-images'); ?></dt><dd><?php echo \esc_html(\number_format_i18n((int) $counts['attention'])); ?></dd></div>
                </dl>
                <?php if ((int) $counts['attention'] > 0) : ?>
                    <p class="helios-dashboard__attention"><?php \esc_html_e('Some images need attention. Open Helios to review them.', 'helios-images'); ?></p>
                <?php endif; ?>
            <?php endif; ?>
            <p class="helios-dashboard__actions"><a class="button button-primary" href="<?php echo \esc_url($url); ?>"><?php \esc_html_e('Open Helios', 'helios-images'); ?></a> <a href="<?php echo \esc_url(\admin_url('upload.php')); ?>"><?php \esc_html_e('Media Library', 'helios-images'); ?></a></p>
        </div>
        <?php
    }

    private static function bytes(int $bytes): string
    {
        return $bytes > 0 ? (string) \size_format($bytes, 1) : '0 B';
    }

    /** Escaped shared component for the dashboard widget and Helios Overview. */
    public static function download_summary(): string
    {
        if (! \current_user_can('manage_options')) return '';
        $stats = (new Download_Stats())->totals();
        \ob_start();
        ?>
        <section class="helios-dashboard__downloads" aria-label="<?php \esc_attr_e('Estimated visitor downloads', 'helios-images'); ?>">
            <h3><?php \esc_html_e('Visitor downloads · estimate', 'helios-images'); ?></h3>
            <?php if (!$stats['ready']) : ?>
                <p><?php \esc_html_e('Preparing statistics. Refresh shortly; images are not being recompressed.', 'helios-images'); ?></p>
            <?php elseif (empty($stats['source'])) : ?>
                <p><?php \esc_html_e('Optimize images to see estimated download savings.', 'helios-images'); ?></p>
            <?php else : ?>
                <div class="helios-dashboard__highlights">
                    <div class="helios-dashboard__reduction"><strong><?php echo \esc_html(\number_format_i18n((float) $stats['percent'], 1) . '%'); ?></strong><span><?php \esc_html_e('Smaller downloads vs. before compression', 'helios-images'); ?></span></div>
                    <div class="helios-dashboard__saved"><strong><?php echo \esc_html(self::bytes((int) $stats['saved'])); ?></strong><span><?php \esc_html_e('Download bytes avoided', 'helios-images'); ?></span></div>
                </div>
                <dl class="helios-dashboard__sizes">
                    <div><dt><?php \esc_html_e('Estimated download size', 'helios-images'); ?></dt><dd><?php echo \esc_html(self::bytes((int) $stats['download'])); ?></dd></div>
                    <div><dt><?php \esc_html_e('Extra savings from WebP/AVIF', 'helios-images'); ?></dt><dd><?php echo \esc_html(self::bytes((int) $stats['extra'])); ?></dd></div>
                </dl>
                <?php /* translators: %s: recorded attachment count. */ ?>
                <p class="description"><?php \esc_html_e('Estimated file savings, not measured visitor traffic.', 'helios-images'); ?></p>
                <details class="helios-help"><summary><?php \esc_html_e('How these savings are estimated', 'helios-images'); ?></summary>
                    <?php /* translators: %s: recorded attachment count. */ ?>
                    <p class="description"><?php echo \esc_html(\sprintf(__('Based on %s recorded images and their thumbnails, counted once each. Enabled AVIF is preferred, then WebP/original fallback. Actual traffic depends on browser, page and cache; delivery must be verified.', 'helios-images'), \number_format_i18n((int) $stats['records']))); ?></p>
                </details>
                <?php if (!$stats['active']) : ?><p><?php \esc_html_e('Modern-format delivery is off. This estimate uses original files only.', 'helios-images'); ?></p><?php endif; ?>
            <?php endif; ?>
        </section>
        <?php
        return (string) \ob_get_clean();
    }
}
