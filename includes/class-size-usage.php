<?php
namespace WPHeroes\Eidothea;
\defined('ABSPATH') || exit;

/** Theme-aware observations: absence in a sample is never presented as proof of non-use. */
class Size_Usage
{
    private const OPTION = 'helios_images_size_usage';
    private array $seen = [];

    public function register(): void
    {
        \add_filter('wp_get_attachment_image', [$this, 'observe'], 30, 3);
        \add_filter('wp_calculate_image_srcset', [$this, 'observe_srcset'], 30, 5);
        \add_action('shutdown', [$this, 'save']);
        \add_action('admin_post_helios_size_usage', [$this, 'action']);
    }

    public function observe(string $html, int $id, $size): string
    {
        if (! \is_admin() && \is_string($size) && false !== \strpos($html, '<img')) {
            $this->seen[$size] = true;
        }
        return $html;
    }

    public function observe_srcset($sources, $size, $src, $metadata, $id)
    {
        if (! \is_admin() && \is_array($sources)) {
            foreach ((array) ($metadata['sizes'] ?? []) as $name => $entry) {
                foreach ($sources as $candidate) {
                    if (isset($entry['file'], $candidate['url']) && \rawurldecode(\wp_basename((string) \strtok($candidate['url'], '?'))) === $entry['file']) {
                        $this->seen[$name] = true;
                    }
                }
            }
        }
        return $sources;
    }

    private static function theme(): string
    {
        return \get_stylesheet() . ':' . (string) \wp_get_theme()->get('Version');
    }

    public static function data(): array
    {
        $data = \get_option(self::OPTION, []);
        return \is_array($data) && ($data['theme'] ?? '') === self::theme() ? $data : ['theme' => self::theme(), 'seen' => [], 'samples' => 0];
    }

    public function save(): void
    {
        if ([] === $this->seen) {
            return;
        }
        $data = self::data();
        $data['seen'] = \array_replace($data['seen'], $this->seen);
        $data['samples'] = \min(100000, (int) $data['samples'] + 1);
        $data['updated'] = \time();
        \update_option(self::OPTION, $data, false);
    }

    public static function render(): void
    {
        $data = self::data();
        $sizes = \wp_get_registered_image_subsizes();
        echo '<div class="helios-field"><h3>' . \esc_html__('Sizes in use', 'eidothea-image-optimizer') . '</h3><p>';
        echo \esc_html__('A sample can miss sizes used by cached pages or page builders. Review before excluding. Existing image files remain available.', 'eidothea-image-optimizer');
        echo '</p><ol class="helios-steps"><li>'.\esc_html__('Scan sample pages to see which sizes appear.', 'eidothea-image-optimizer').'</li><li>'.\esc_html__('Review the results, then select sizes to skip.', 'eidothea-image-optimizer').'</li></ol><details class="helios-help"><summary>'.\esc_html__('Size observations and sample count', 'eidothea-image-optimizer').'</summary><ul>';
        foreach ($sizes as $name => $size) {
            echo '<li>' . \esc_html($name . ' (' . $size['width'] . ' × ' . $size['height'] . '): ' . (isset($data['seen'][$name]) ? __('Observed', 'eidothea-image-optimizer') : __('Not observed', 'eidothea-image-optimizer'))) . '</li>';
        }
        /* translators: %d: number of frontend page renders observed for the active theme. */
        echo '</ul><p>' . \esc_html(\sprintf(__('Recorded page renders: %d', 'eidothea-image-optimizer'), $data['samples'])) . '</p>';
        echo '</details>';
        $url = \wp_nonce_url(\admin_url('admin-post.php?action=helios_size_usage&task=scan'), 'helios-size-usage');
        echo '<a class="button" href="' . \esc_url($url) . '">' . \esc_html__('Scan sample pages', 'eidothea-image-optimizer') . '</a> ';
        if ($data['samples'] > 0) {
            $url = \wp_nonce_url(\admin_url('admin-post.php?action=helios_size_usage&task=exclude'), 'helios-size-usage');
            echo '<a class="button" href="' . \esc_url($url) . '">' . \esc_html__('Exclude sizes not observed in sample', 'eidothea-image-optimizer') . '</a>';
        }
        echo '</div>';
    }

    public function action(): void
    {
        if (! \current_user_can('manage_options')) {
            \wp_die('Forbidden', '', ['response' => 403]);
        }
        \check_admin_referer('helios-size-usage');
        $task = isset($_GET['task']) ? \sanitize_key(\wp_unslash($_GET['task'])) : '';
        if ('scan' === $task) {
            // Bounded same-site sample, public pages only. Redirects cannot escape to another host.
            $urls = [\home_url('/')];
            $pages = \get_posts(['post_type' => 'page', 'post_status' => 'publish', 'numberposts' => 3, 'orderby' => 'ID', 'order' => 'DESC']);
            foreach ($pages as $page) {
                $urls[] = \get_permalink($page);
            }
            foreach (\array_unique($urls) as $url) {
                if (\wp_parse_url($url, PHP_URL_HOST) === \wp_parse_url(\home_url('/'), PHP_URL_HOST)) {
                    \wp_safe_remote_get($url, ['timeout' => 3, 'redirection' => 0, 'limit_response_size' => 512000, 'headers' => ['Cache-Control' => 'no-cache']]);
                }
            }
        } elseif ('exclude' === $task) {
            $data = self::data();
            if ($data['samples'] > 0) {
                $options = Settings::get_options();
                $unobserved = \array_diff(\array_keys(\wp_get_registered_image_subsizes()), \array_keys($data['seen']));
                $options['excluded_sizes'] = \array_values(\array_unique(\array_merge($options['excluded_sizes'], $unobserved)));
                \update_option(Settings::OPTION_NAME, $options);
            }
        }
        \wp_safe_redirect(\admin_url('admin.php?page=' . Settings::PAGE_SLUG . '&tab=settings'));
        exit;
    }
}
