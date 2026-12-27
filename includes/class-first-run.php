<?php

namespace WPHeroes\Eidothea;

\defined('ABSPATH') || exit;

/** A resumable single-image trial. Normal settings, processing and bulk controls remain authoritative. */
final class First_Run
{
    private const ACTION = 'helios_first_run';
    private const STATE = '_helios_first_run';
    private const SAMPLE_BYTES = 10485760;
    private const SAMPLE_PIXELS = 10000000;
    private const MIME = ['image/jpeg', 'image/png'];

    private Converter $converter;

    public function __construct(Converter $converter)
    {
        $this->converter = $converter;
    }

    public function register(): void
    {
        \add_action('wp_ajax_helios_trial_page', [$this, 'trial_page']);
        \add_action('admin_post_' . self::ACTION, [$this, 'handle']);
    }

    public function trial_page(): void
    {
        \check_ajax_referer('helios_audit', 'nonce');
        $postedTrial = isset($_POST['helios_trial']) && \is_string($_POST['helios_trial'])
            ? \sanitize_key(\wp_unslash($_POST['helios_trial'])) : '';
        $state = self::state();
        $id = (int) ($state['id'] ?? 0);
        if (!\current_user_can('manage_options') || !empty($state['dismissed']) || !self::eligible($id)
            || empty($state['trial']) || $state['trial'] !== $postedTrial) {
            \wp_send_json_error([], 403);
        }
        $input = isset($_POST['page']) && \is_string($_POST['page']) ? \esc_url_raw(\wp_unslash($_POST['page']), ['http', 'https']) : '';
        $url = \strlen($input) <= 2048 ? Delivery_Audit::page($input) : '';
        if (!$url) {
            \wp_send_json_error(['message' => __('Use canonical published page URLs on this site, without queries or passwords.', 'eidothea-image-optimizer')], 400);
        }
        $metadata = \wp_get_attachment_metadata($id);
        $urls = [\wp_get_attachment_url($id)];
        foreach (\array_keys($metadata['sizes'] ?? []) as $size) {
            $urls[] = \wp_get_attachment_image_url($id, $size);
        }
        \wp_send_json_success(['page' => $url, 'images' => \array_values(\array_unique(\array_filter($urls)))]);
    }

    private static function state(): array
    {
        $state = \get_user_meta(\get_current_user_id(), self::STATE, true);
        return \is_array($state) ? $state : [];
    }

    private static function eligible(int $id): bool
    {
        if (!$id || 'attachment' !== \get_post_type($id) || 'inherit' !== \get_post_field('post_status', $id, 'raw') || !\current_user_can('edit_post', $id)
            || !\in_array((string) \get_post_mime_type($id), self::MIME, true)
            || \get_post_meta($id, Replacement::JOURNAL, true) || Migration_Audit::skipped($id) || Existing_Resize::marked($id)) {
            return false;
        }
        $info = \wp_get_attachment_metadata($id);
        $width = (int) ($info['width'] ?? 0);
        $height = (int) ($info['height'] ?? 0);
        $file = (string) \get_attached_file($id);
        $uploads = \wp_get_upload_dir();
        $base = \realpath((string) ($uploads['basedir'] ?? ''));
        $real = '' === $file ? false : \realpath($file);
        if (!$base || !$real || '' === $file || \wp_normalize_path($file) !== \wp_normalize_path($real) || !\is_file($real)
            || 0 !== \strpos($real, \rtrim($base, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR)) {
            return false;
        }
        $bytes = \wp_filesize($real);
        return $width > 0 && $height > 0 && $width <= \intdiv(self::SAMPLE_PIXELS, $height)
            && $bytes > 0 && $bytes <= self::SAMPLE_BYTES;
    }

    /** Enabled output formats and their server support, kept distinct from raster compression. */
    private static function formats(array $options): array
    {
        return \array_filter(['webp' => 'WebP', 'avif' => 'AVIF'], static function (string $format) use ($options): bool {
            return !empty($options['enable_' . $format]);
        }, ARRAY_FILTER_USE_KEY);
    }

    private static function blocker(array $capabilities, array $options, array $formats): string
    {
        if (empty($capabilities['imagick']) && empty($capabilities['gd'])) {
            return 'image_library';
        }
        if (empty($options['keep_original'])) {
            if (!$formats) {
                return 'no_format';
            }
            if (!\array_filter($formats, static function (string $format) use ($capabilities): bool {
                return !empty($capabilities[$format]);
            }, ARRAY_FILTER_USE_KEY)) {
                return 'format_unavailable';
            }
        }
        return Worker::environment()['ready'] ? '' : 'worker_unavailable';
    }

    private static function blocker_label(string $blocker): string
    {
        switch ($blocker) {
            case 'image_library':
                return __('Enable GD or Imagick in PHP to run this test.', 'eidothea-image-optimizer');
            case 'no_format':
                return __('Enable WebP or AVIF in Settings to test with backups off.', 'eidothea-image-optimizer');
            case 'format_unavailable':
                return __('The server cannot create any of the enabled formats. Check WebP and AVIF support under Server checks.', 'eidothea-image-optimizer');
            case 'worker_unavailable':
                return __('The image worker is unavailable. Open Server checks before testing.', 'eidothea-image-optimizer');
        }
        return '';
    }

    private static function current(int $id): bool
    {
        return Settings::profile_marker($id) === \get_post_meta($id, Converter::PROFILE_META_KEY, true);
    }

    /** Run only an explicitly selected, small image through the standard bounded converter. */
    private function run_sample(int $id): array
    {
        if (!self::eligible($id)) {
            return ['id' => $id, 'outcome' => 'unavailable'];
        }

        $options = Settings::get_options();
        $formats = self::formats($options);
        $result = ['id' => $id, 'backups' => !empty($options['keep_original'])];
        if (self::current($id)) {
            $result['outcome'] = 'current';
        } else {
            $blocker = self::blocker(Converter::get_capabilities(), $options, $formats);
            if ('' !== $blocker) {
                return $result + ['outcome' => 'blocked', 'blocker' => $blocker];
            }
            $this->converter->optimize_attachment($id);
            $result['outcome'] = $this->converter->get_last_outcome();
            $result['reason'] = $this->converter->get_last_reason();
        }

        if ($formats && \in_array($result['outcome'], ['optimized', 'partial', 'skipped', 'current'], true)) {
            // Use the verified, full-size comparison files. Attachment totals also count thumbnails.
            $files = $this->converter->get_comparison($id);
            $fallback = $files['current'] ?? [];
            $copies = [];
            foreach (\array_keys($formats) as $format) {
                $copy = $files[$format] ?? [];
                if ($copy && $fallback && $copy['width'] === $fallback['width'] && $copy['height'] === $fallback['height']
                    && $copy['bytes'] < $fallback['bytes']) {
                    $copies[$format] = $copy['bytes'];
                }
            }
            $result['modern'] = ['fallback' => (int) ($fallback['bytes'] ?? 0), 'copies' => $copies];
        }
        return $result;
    }

    public function handle(): void
    {
        if (!\current_user_can('manage_options')) {
            \wp_die('', '', ['response' => 403]);
        }
        if ('POST' !== \sanitize_text_field(\wp_unslash($_SERVER['REQUEST_METHOD'] ?? ''))) {
            \wp_die('', '', ['response' => 405]);
        }
        \check_admin_referer(self::ACTION);
        $postedTrial = isset($_POST['helios_trial']) && \is_string($_POST['helios_trial'])
            ? \sanitize_key(\wp_unslash($_POST['helios_trial'])) : '';

        $state = self::state();
        $step = isset($_POST['helios_step']) && \is_string($_POST['helios_step']) ? \sanitize_key(\wp_unslash($_POST['helios_step'])) : '';
        $id = (int) ($state['id'] ?? 0);
        if ('dismiss' === $step) {
            $state = ['dismissed' => true] + $state;
        } elseif ('resume' === $step) {
            unset($state['dismissed']);
        } elseif ('reset' === $step) {
            $state = [];
        } elseif ('choose' === $step) {
            $choice = isset($_POST['helios_sample']) && \is_string($_POST['helios_sample']) ? \absint(\wp_unslash($_POST['helios_sample'])) : 0;
            $state = self::eligible($choice) ? ['id' => $choice, 'trial' => \wp_generate_uuid4()] : ['outcome' => 'unavailable'];
        } elseif ('run' === $step && $id && empty($state['dismissed'])) {
            $trial = $state['trial'] ?? '';
            if ($trial && $trial !== $postedTrial) {
                \wp_die('', '', ['response' => 409]);
            }
            $backup_mode = isset($_POST['helios_sample_backups']) && \is_string($_POST['helios_sample_backups'])
                ? \sanitize_key(\wp_unslash($_POST['helios_sample_backups'])) : '';
            $state = $backup_mode === (Settings::is_enabled('keep_original') ? 'on' : 'off')
                ? $this->run_sample($id)
                : ['id' => $id, 'outcome' => 'settings_changed'];
            $state['trial'] = $trial;
        } else {
            \wp_die('', '', ['response' => 400]);
        }
        \update_user_meta(\get_current_user_id(), self::STATE, $state);
        \wp_safe_redirect(\admin_url('admin.php?page=' . Settings::PAGE_SLUG . '#helios-first-run'));
        exit;
    }

    private static function form_start(string $step): void
    {
        ?>
        <form method="post" action="<?php echo \esc_url(\admin_url('admin-post.php')); ?>">
            <input type="hidden" name="action" value="<?php echo \esc_attr(self::ACTION); ?>">
            <input type="hidden" name="helios_step" value="<?php echo \esc_attr($step); ?>">
            <?php \wp_nonce_field(self::ACTION); ?>
        <?php
    }

    private static function image_choices(): array
    {
        $images = \get_posts(['post_type' => 'attachment', 'post_status' => 'inherit', 'post_mime_type' => self::MIME,
            'posts_per_page' => 24, 'no_found_rows' => true, 'update_post_term_cache' => false]);
        return \array_filter($images, static function (\WP_Post $post): bool {
            return self::eligible($post->ID) && !self::current($post->ID);
        });
    }

    private static function render_choice(): void
    {
        $choices = self::image_choices();
        if (!$choices) {
            ?>
            <p><?php \esc_html_e('No eligible recent images. Choose a JPEG or PNG up to 10 MB and 10 megapixels, or upload one to the Media Library.', 'eidothea-image-optimizer'); ?></p>
            <p><a href="<?php echo \esc_url(\admin_url('upload.php')); ?>"><?php \esc_html_e('Media Library', 'eidothea-image-optimizer'); ?></a></p>
            <?php
            return;
        }

        self::form_start('choose');
        ?>
            <p>
                <label for="helios-first-run-image"><?php \esc_html_e('Choose one recent image', 'eidothea-image-optimizer'); ?></label><br>
                <select id="helios-first-run-image" name="helios_sample" required>
                    <option value=""><?php \esc_html_e('Select an image', 'eidothea-image-optimizer'); ?></option>
                    <?php foreach ($choices as $image) : ?>
                        <?php /* translators: 1: image title, 2: attachment number. */ ?>
                        <option value="<?php echo (int) $image->ID; ?>"><?php echo \esc_html(\sprintf(__('%1$s (#%2$d)', 'eidothea-image-optimizer'), \get_the_title($image), $image->ID)); ?></option>
                    <?php endforeach; ?>
                </select>
            </p>
            <p><button class="button" type="submit"><?php \esc_html_e('Review selected image', 'eidothea-image-optimizer'); ?></button></p>
        </form>
        <?php
    }

    private static function render_result(int $id, array $state): void
    {
        $outcome = $state['outcome'] ?? '';
        $labels = [
            'optimized' => __('Sample optimized.', 'eidothea-image-optimizer'),
            'partial' => __('Sample optimized with some limitations.', 'eidothea-image-optimizer'),
            'skipped' => __('Sample left unchanged.', 'eidothea-image-optimizer'),
            'failed' => __('The sample could not be optimized.', 'eidothea-image-optimizer'),
            'busy' => __('Another image job is running. Try again when it finishes.', 'eidothea-image-optimizer'),
            'current' => __('This image already uses the saved settings.', 'eidothea-image-optimizer'),
            'settings_changed' => __('Your backup setting changed. Review the test below before continuing.', 'eidothea-image-optimizer'),
            'unavailable' => __('This image is unavailable for the sample. Choose another.', 'eidothea-image-optimizer'),
        ];
        if (isset($labels[$outcome])) {
            $reason = Converter::reason_label((string) ($state['reason'] ?? ''));
            ?>
            <p role="status"><strong><?php echo \esc_html($labels[$outcome]); ?></strong> <?php echo \esc_html($reason); ?></p>
            <?php
        }
        $report = (array) \get_post_meta($id, Converter::REPORT_META_KEY, true);
        if (!empty($state['backups'] ?? true) && \in_array($outcome, ['optimized', 'partial', 'current'], true)
            && isset($report['source_bytes'], $report['optimized_bytes'])) {
            ?>
            <p><?php
                /* translators: 1: original size, 2: compressed size. */
                echo \esc_html(\sprintf(__('Before: %1$s. After: %2$s.', 'eidothea-image-optimizer'),
                    \size_format((int) $report['source_bytes'], 1), \size_format((int) $report['optimized_bytes'], 1)));
            ?></p>
            <?php
        }
        if (!isset($state['modern'])) {
            return;
        }
        $comparison = $state['modern'];
        if (empty($comparison['copies'])) {
            echo '<p>' . \esc_html__('No smaller full-size WebP or AVIF copy is available for this sample.', 'eidothea-image-optimizer') . '</p>';
            return;
        }
        echo '<ul>';
        foreach (['webp' => 'WebP', 'avif' => 'AVIF'] as $format => $label) {
            if (empty($comparison['copies'][$format])) {
                continue;
            }
            $before = (int) $comparison['fallback'];
            $after = (int) $comparison['copies'][$format];
            /* translators: 1: original/fallback size, 2: modern image format, 3: modern file size, 4: percent smaller. */
            $line = \sprintf(__('At full size, the fallback is %1$s and %2$s is %3$s (%4$s%% smaller).', 'eidothea-image-optimizer'),
                \size_format($before, 1), $label, \size_format($after, 1), \number_format_i18n((1 - $after / $before) * 100, 1));
            echo '<li>' . \esc_html($line) . '</li>';
        }
        echo '</ul>';
    }

    public static function render(array $capabilities, array $options): void
    {
        if (!\current_user_can('manage_options')) {
            return;
        }
        $state = self::state();
        $id = (int) ($state['id'] ?? 0);
        if (!empty($state['dismissed'])) {
            self::form_start('resume');
            ?>
                <p id="helios-first-run" tabindex="-1"><button class="button" type="submit"><?php \esc_html_e('Resume the first image check', 'eidothea-image-optimizer'); ?></button></p>
            </form>
            <?php
            return;
        }
        $formats = self::formats($options);
        $blocker = self::blocker($capabilities, $options, $formats);
        $ready = '' === $blocker;
        $backups = !empty($options['keep_original']);
        $missingFormats = \array_filter($formats, static function (string $format) use ($capabilities): bool {
            return empty($capabilities[$format]);
        }, ARRAY_FILTER_USE_KEY);
        ?>
        <details id="helios-first-run" tabindex="-1" class="helios-card helios-help"<?php echo $state ? ' open' : ''; ?>>
            <summary><?php \esc_html_e('Try Eidothea on one image', 'eidothea-image-optimizer'); ?></summary>
            <ol>
                <li>
                    <strong><?php \esc_html_e('Check your server and settings.', 'eidothea-image-optimizer'); ?></strong>
                    <?php if (!$ready) : ?>
                        <p><?php echo \esc_html(self::blocker_label($blocker)); ?></p>
                    <?php elseif ($missingFormats) : ?>
                        <p><?php
                            /* translators: %s: unsupported image formats. */
                            echo \esc_html(\sprintf(__('This test can run. The server will skip %s.', 'eidothea-image-optimizer'), \implode(', ', $missingFormats)));
                        ?></p>
                    <?php endif; ?>
                    <p><a href="#helios-server"><?php \esc_html_e('Server checks', 'eidothea-image-optimizer'); ?></a> · <a href="#helios-settings"><?php \esc_html_e('Settings', 'eidothea-image-optimizer'); ?></a></p>
                </li>
                <li>
                    <strong><?php \esc_html_e('Optimize one sample.', 'eidothea-image-optimizer'); ?></strong>
                    <p><?php echo \esc_html($backups
                        ? __('Eidothea uses your saved settings and backs up each original before compressing it.', 'eidothea-image-optimizer')
                        : __('Eidothea creates separate WebP or AVIF copies. The original and its thumbnails stay unchanged.', 'eidothea-image-optimizer')); ?></p>
                    <?php /* translators: %s: processing time limit in seconds. */ ?>
                    <p><?php echo \esc_html(\sprintf(__('The time limit is %s seconds, including thumbnails.', 'eidothea-image-optimizer'), \number_format_i18n(Converter::time_limit()))); ?></p>
                    <?php if ($id && self::eligible($id)) : ?>
                        <p><strong><?php echo \esc_html(\get_the_title($id)); ?></strong></p>
                        <?php self::render_result($id, $state); ?>
                        <?php if (!empty($state['trial'])) : ?>
                            <div id="helios-trial-report" role="status" aria-live="polite"
                                data-trial="<?php echo \esc_attr($state['trial']); ?>"
                                data-complete="<?php echo isset($state['outcome']) ? '1' : '0'; ?>"></div>
                            <div id="helios-trial-frame"></div>
                        <?php endif; ?>
                        <?php if ($ready && !self::current($id)) : ?>
                            <?php self::form_start('run'); ?>
                                <?php if (!empty($state['trial'])) : ?>
                                    <input type="hidden" name="helios_trial" value="<?php echo \esc_attr($state['trial']); ?>">
                                    <p class="hide-if-no-js">
                                        <label for="helios-trial-page"><?php \esc_html_e('Compare delivery on a published page (optional)', 'eidothea-image-optimizer'); ?></label><br>
                                        <input type="url" class="regular-text" id="helios-trial-page" maxlength="2048" placeholder="<?php echo \esc_attr(\home_url('/')); ?>">
                                    </p>
                                <?php endif; ?>
                                <input type="hidden" name="helios_sample_backups" value="<?php echo $backups ? 'on' : 'off'; ?>">
                                <p><button class="button button-primary" type="submit"><?php \esc_html_e('Optimize only this image', 'eidothea-image-optimizer'); ?></button></p>
                            </form>
                        <?php endif; ?>
                        <?php self::form_start('reset'); ?>
                            <p><button class="button" type="submit"><?php \esc_html_e('Choose a different image', 'eidothea-image-optimizer'); ?></button></p>
                        </form>
                    <?php elseif ($ready) : ?>
                        <?php if ($state) self::render_result(0, ['outcome' => 'unavailable']); ?>
                        <?php self::render_choice(); ?>
                    <?php endif; ?>
                </li>
                <li>
                    <strong><?php \esc_html_e('Review the result before optimizing the library.', 'eidothea-image-optimizer'); ?></strong>
                    <p><?php \esc_html_e('Review the chosen image on a page that uses it. A single image cannot predict savings for the whole library.', 'eidothea-image-optimizer'); ?></p>
                    <p><a href="#helios-page-audit"><?php \esc_html_e('Check how images are delivered', 'eidothea-image-optimizer'); ?></a> ·
                        <a href="#helios-bulk"><?php \esc_html_e('Open bulk optimization', 'eidothea-image-optimizer'); ?></a></p>
                </li>
            </ol>
            <?php self::form_start('dismiss'); ?>
                <p><button class="button" type="submit"><?php \esc_html_e('Skip the sample for now', 'eidothea-image-optimizer'); ?></button></p>
            </form>
        </details>
        <?php
    }
}
