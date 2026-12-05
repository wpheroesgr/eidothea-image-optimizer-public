<?php

namespace WPHeroes\Helios;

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
        \add_action('admin_post_' . self::ACTION, [$this, 'handle']);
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

    private static function ready(array $capabilities): bool
    {
        return !empty($capabilities['imagick']) || !empty($capabilities['gd']);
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
        if (self::current($id)) {
            return ['id' => $id, 'outcome' => 'current'];
        }
        if (!self::ready(Converter::get_capabilities()) || !Worker::environment()['ready']
            || !Settings::is_enabled('keep_original')) {
            return ['id' => $id, 'outcome' => 'blocked'];
        }

        $this->converter->optimize_attachment($id);
        return ['id' => $id, 'outcome' => $this->converter->get_last_outcome(), 'reason' => $this->converter->get_last_reason()];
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
            $state = self::eligible($choice) ? ['id' => $choice] : ['outcome' => 'unavailable'];
        } elseif ('run' === $step && $id && empty($state['dismissed'])) {
            $state = $this->run_sample($id);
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
            <p><?php \esc_html_e('No eligible recent images. Choose a JPEG or PNG up to 10 MB and 10 megapixels, or upload one to the Media Library.', 'helios-images'); ?></p>
            <p><a href="<?php echo \esc_url(\admin_url('upload.php')); ?>"><?php \esc_html_e('Media Library', 'helios-images'); ?></a></p>
            <?php
            return;
        }

        self::form_start('choose');
        ?>
            <p>
                <label for="helios-first-run-image"><?php \esc_html_e('Choose one recent image', 'helios-images'); ?></label><br>
                <select id="helios-first-run-image" name="helios_sample" required>
                    <option value=""><?php \esc_html_e('Select an image', 'helios-images'); ?></option>
                    <?php foreach ($choices as $image) : ?>
                        <?php /* translators: 1: image title, 2: attachment number. */ ?>
                        <option value="<?php echo (int) $image->ID; ?>"><?php echo \esc_html(\sprintf(__('%1$s (#%2$d)', 'helios-images'), \get_the_title($image), $image->ID)); ?></option>
                    <?php endforeach; ?>
                </select>
            </p>
            <p><button class="button" type="submit"><?php \esc_html_e('Review selected image', 'helios-images'); ?></button></p>
        </form>
        <?php
    }

    private static function render_result(int $id, array $state): void
    {
        $outcome = $state['outcome'] ?? '';
        $labels = [
            'optimized' => __('Sample optimized.', 'helios-images'),
            'partial' => __('Sample optimized with some limitations.', 'helios-images'),
            'skipped' => __('Sample left unchanged.', 'helios-images'),
            'failed' => __('The sample could not be optimized.', 'helios-images'),
            'busy' => __('Another image job is running. Try again when it finishes.', 'helios-images'),
            'current' => __('This image already uses the saved settings.', 'helios-images'),
            'blocked' => __('The sample requires a working image worker and original backups.', 'helios-images'),
            'unavailable' => __('This image is unavailable for the sample. Choose another.', 'helios-images'),
        ];
        if (isset($labels[$outcome])) {
            $reason = Converter::reason_label((string) ($state['reason'] ?? ''));
            ?>
            <p role="status"><strong><?php echo \esc_html($labels[$outcome]); ?></strong> <?php echo \esc_html($reason); ?></p>
            <?php
        }
        $report = (array) \get_post_meta($id, Converter::REPORT_META_KEY, true);
        if (\in_array($outcome, ['optimized', 'partial', 'current'], true) && isset($report['source_bytes'], $report['optimized_bytes'])) {
            ?>
            <p><?php
                /* translators: 1: original size, 2: compressed size. */
                echo \esc_html(\sprintf(__('Before: %1$s. After: %2$s.', 'helios-images'),
                    \size_format((int) $report['source_bytes'], 1), \size_format((int) $report['optimized_bytes'], 1)));
            ?></p>
            <?php
        }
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
                <p id="helios-first-run" tabindex="-1"><button class="button" type="submit"><?php \esc_html_e('Resume the first image check', 'helios-images'); ?></button></p>
            </form>
            <?php
            return;
        }
        $ready = self::ready($capabilities) && Worker::environment()['ready'];
        $backups = !empty($options['keep_original']);
        $missingFormats = [];
        foreach (['webp' => 'WebP', 'avif' => 'AVIF'] as $format => $label) {
            if (empty($capabilities[$format])) {
                $missingFormats[] = $label;
            }
        }
        ?>
        <details id="helios-first-run" tabindex="-1" class="helios-card helios-help"<?php echo $state ? ' open' : ''; ?>>
            <summary><?php \esc_html_e('Try Helios on one image', 'helios-images'); ?></summary>
            <ol>
                <li>
                    <strong><?php \esc_html_e('Check your server and settings.', 'helios-images'); ?></strong>
                    <p><?php \esc_html_e('Balanced compression is a good starting point. Keep original backups and enable WebP or AVIF if your server supports them.', 'helios-images'); ?></p>
                    <?php if (!$ready) : ?><p><?php \esc_html_e('Your server is not ready to process images safely.', 'helios-images'); ?></p><?php endif; ?>
                    <?php if ($missingFormats) : ?>
                        <p><?php
                            /* translators: %s: unsupported image formats. */
                            echo \esc_html(\sprintf(__('Unavailable formats: %s. Open Server checks for help.', 'helios-images'), \implode(', ', $missingFormats)));
                        ?></p>
                    <?php endif; ?>
                    <p><a href="#helios-server"><?php \esc_html_e('Server checks', 'helios-images'); ?></a> · <a href="#helios-settings"><?php \esc_html_e('Settings', 'helios-images'); ?></a></p>
                </li>
                <li>
                    <strong><?php \esc_html_e('Optimize one sample.', 'helios-images'); ?></strong>
                    <?php /* translators: %s: processing time limit in seconds. */ ?>
                    <p><?php echo \esc_html(\sprintf(__('The trial uses your saved settings and keeps an original backup. The time limit is %s seconds, including thumbnails.', 'helios-images'), \number_format_i18n(Converter::time_limit()))); ?></p>
                    <?php if ($id && self::eligible($id)) : ?>
                        <p><strong><?php echo \esc_html(\get_the_title($id)); ?></strong></p>
                        <?php self::render_result($id, $state); ?>
                        <?php if ($ready && $backups && !self::current($id)) : ?>
                            <?php self::form_start('run'); ?>
                                <p><button class="button button-primary" type="submit"><?php \esc_html_e('Optimize only this image', 'helios-images'); ?></button></p>
                            </form>
                        <?php endif; ?>
                        <?php self::form_start('reset'); ?>
                            <p><button class="button" type="submit"><?php \esc_html_e('Choose a different image', 'helios-images'); ?></button></p>
                        </form>
                    <?php elseif ($ready && $backups) : ?>
                        <?php if ($state) self::render_result(0, ['outcome' => 'unavailable']); ?>
                        <?php self::render_choice(); ?>
                    <?php else : ?>
                        <p><?php \esc_html_e('Enable original backups and resolve required server checks before running a sample.', 'helios-images'); ?></p>
                    <?php endif; ?>
                </li>
                <li>
                    <strong><?php \esc_html_e('Review the result before optimizing the library.', 'helios-images'); ?></strong>
                    <p><?php \esc_html_e('Review the chosen image on a page that uses it. A single image cannot predict savings for the whole library.', 'helios-images'); ?></p>
                    <p><a href="#helios-page-audit"><?php \esc_html_e('Check how images are delivered', 'helios-images'); ?></a> ·
                        <a href="#helios-bulk"><?php \esc_html_e('Open bulk optimization', 'helios-images'); ?></a></p>
                </li>
            </ol>
            <?php self::form_start('dismiss'); ?>
                <p><button class="button" type="submit"><?php \esc_html_e('Skip the sample for now', 'helios-images'); ?></button></p>
            </form>
        </details>
        <?php
    }
}
