<?php

namespace WPHeroes\Eidothea;

\defined('ABSPATH') || exit;
require_once __DIR__ . '/class-queue-policy.php';

class Settings
{
    public const OPTION_NAME = 'helios_images_settings';
    public const QUALITY_META = '_helios_quality_override';
    public const MIGRATION_SKIP_META = '_helios_migration_skip';
    public const PAGE_SLUG   = 'helios-images';
    public const BULK_HOOK = 'helios_images_bulk_tick';
    public const BULK_WATCHDOG = 'helios_images_bulk_watchdog';
    private const BULK_STATE_OPTION = 'helios_images_bulk_state';
    private const BULK_QUEUE_OPTION = 'helios_images_bulk_queue';
    private const BULK_PAUSE_OPTION = 'helios_images_bulk_pause';
    private const BULK_BATCH_SIZE   = 15;
    private const BULK_SECONDS      = 15;

    private const PRESETS = [
        'lossless' => ['jpeg' => 100, 'webp' => 90, 'avif' => 80],
        'balanced' => ['jpeg' => 82, 'webp' => 80, 'avif' => 60],
        'maximum'  => ['jpeg' => 72, 'webp' => 70, 'avif' => 48],
    ];
    private const BULK_ERROR_LIMIT  = 8;
    private const MIN_DIMENSION     = 320;
    private const ATTENTION_LIMIT   = 12;

    private Converter $converter;
    private ?array $portable_profile = null;

    public function __construct(Converter $converter)
    {
        $this->converter = $converter;
    }

    public function register_hooks(): void
    {
        \add_action('admin_init', [$this, 'register_settings']);
        \add_action('admin_menu', [$this, 'register_menu']);
        \add_action('admin_enqueue_scripts', [$this, 'enqueue_assets']);
        \add_action('wp_enqueue_media', [$this, 'enqueue_media_assets']);
        \add_action('admin_notices', [$this, 'render_notices']);
        \add_action('wp_ajax_helios_bulk_retry_selected', [$this, 'ajax_bulk_retry_selected']);
        \add_action('wp_ajax_helios_bulk_start', [$this, 'ajax_bulk_start']);
        \add_action('wp_ajax_helios_bulk_process', [$this, 'ajax_bulk_process']);
        \add_action('wp_ajax_helios_bulk_pause', [$this, 'ajax_bulk_pause']);
        \add_action('wp_ajax_helios_bulk_resume', [$this, 'ajax_bulk_resume']);
        \add_action('wp_ajax_helios_bulk_status', [$this, 'ajax_bulk_status']);
        \add_action('wp_ajax_helios_bulk_metrics', [$this, 'ajax_bulk_metrics']);
        \add_action('wp_ajax_helios_optimize_attachment', [$this, 'ajax_optimize_attachment']);
        \add_action('wp_ajax_helios_image_comparison', [$this, 'ajax_image_comparison']);
        \add_action('wp_ajax_helios_quality_sample', [$this, 'ajax_quality_sample']);
        \add_action('wp_ajax_helios_save_image_quality', [$this, 'ajax_save_image_quality']);
        \add_action('wp_ajax_helios_choose_original', [$this, 'ajax_choose_original']);
        \add_action('wp_ajax_helios_prune', [$this, 'ajax_prune']);
        \add_action('wp_ajax_helios_check_access', [$this, 'ajax_check_access']);
        \add_action('wp_ajax_helios_restore_attachment', [$this, 'ajax_restore_attachment']);
        \add_action(self::BULK_HOOK, [$this, 'run_background_batch']);
        \add_action(self::BULK_WATCHDOG, [$this, 'check_bulk_schedule']);
        \add_filter('bulk_actions-upload', [$this, 'add_bulk_actions']);
        \add_filter('handle_bulk_actions-upload', [$this, 'handle_bulk_actions'], 10, 3);
        \add_filter('big_image_size_threshold', [$this, 'filter_max_dimension']);
        \add_filter('plugin_action_links_' . \plugin_basename(PLUGIN_FILE), [$this, 'add_plugin_link']);
        \add_filter('media_row_actions', [$this, 'add_media_row_action'], 10, 2);
        \add_filter('attachment_fields_to_edit', [$this, 'add_attachment_details_field'], 10, 2);
    }

    /**
     * @return array<string, mixed>
     */
    public static function defaults(): array
    {
        return [
            'enable_webp'    => 1,
            'enable_avif'    => 1,
            'efficient_formats' => 0,
            'action_history_days' => 30,
            'preset'         => 'balanced',
            'quality'        => 82,
            'quality_webp'   => 80,
            'quality_avif'   => 60,
            'keep_original'  => 1,
            'delivery_mode'  => 'picture',
            'inline_backgrounds' => 0,
            'upload_mode'    => 'background',
            'max_dimension'  => 2560,
            'optimization_seconds' => 20,
            'queue_window_enabled' => 0, 'queue_window_start' => '00:00', 'queue_window_end' => '00:00',
            'queue_delay' => 0, 'queue_batch_size' => 15, 'queue_batch_seconds' => 15,
            'excluded_sizes' => [],
            'excluded_paths' => [],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function get_options(): array
    {
        $options = \get_option(self::OPTION_NAME, []);

        if (! \is_array($options)) {
            $options = [];
        }
        // Sites configured before presets existed keep the single quality they chose.
        if (isset($options['quality']) && ! isset($options['preset'])) {
            $options['preset'] = 'custom';
            $options += ['quality_webp' => (int) $options['quality'], 'quality_avif' => (int) $options['quality']];
        }

        return \wp_parse_args($options, self::defaults());
    }

    /**
     * Effective encoder settings.
     *
     * @return array<string, mixed>
     */
    public static function encoding(int $attachmentId = 0): array
    {
        $options = self::get_options();
        $override = self::image_quality($attachmentId);
        $preset = (string) ($override['preset'] ?? $options['preset']);
        if ('custom' === ($override['preset'] ?? '')) {
            return $override + ['lossless' => false];
        }
        $quality = self::PRESETS[$preset] ?? [
            'jpeg' => (int) $options['quality'],
            'webp' => (int) $options['quality_webp'],
            'avif' => (int) $options['quality_avif'],
        ];

        return $quality + ['preset' => isset(self::PRESETS[$preset]) ? $preset : 'custom', 'lossless' => 'lossless' === $preset];
    }

    /** @return array<string, int|string> */
    public static function image_quality(int $id): array
    {
        $stored = $id > 0 ? \get_post_meta($id, self::QUALITY_META, true) : [];
        return \is_array($stored) ? (self::parse_image_quality($stored) ?? []) : [];
    }

    /** @return array<string, int|string>|null */
    private static function parse_image_quality(array $input): ?array
    {
        $preset = $input['preset'] ?? '';
        if ('inherit' === $preset) return [];
        if (\is_string($preset) && isset(self::PRESETS[$preset])) return ['preset' => $preset];
        if ('custom' !== $preset) return null;
        $result = ['preset' => 'custom'];
        foreach (['jpeg' => [60, 90], 'webp' => [50, 95], 'avif' => [30, 85]] as $key => [$min, $max]) {
            $value = \filter_var($input[$key] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => $min, 'max_range' => $max]]);
            if (false === $value) return null;
            $result[$key] = $value;
        }
        return $result;
    }

    public static function signature(int $attachmentId = 0): string
    {
        return self::encoding_signature(self::encoding($attachmentId));
    }

    /** An explicit override remains current across changes to global compression quality. */
    public static function profile_marker(int $attachmentId): string
    {
        return self::image_quality($attachmentId) ? self::override_marker() : self::signature();
    }

    private static function override_marker(): string
    {
        return self::encoding_signature(['attachment_override']);
    }

    private static function encoding_signature(array $encoding): string
    {
        $options = self::get_options();
        // Preserve the established output profile. Diagnostic-only fields must not queue every image again.
        $capabilities = Converter::get_capabilities();
        $outputCapabilities = [];
        foreach (['engine', 'imagick', 'gd', 'webp', 'avif'] as $key) {
            if (\array_key_exists($key, $capabilities)) {
                $outputCapabilities[$key] = $capabilities[$key];
            }
        }

        $output = [
            'modern-formats-v2',
            $encoding,
            $options['enable_webp'],
            $options['enable_avif'],
            $options['keep_original'],
            $options['excluded_sizes'],
            $options['excluded_paths'],
            $outputCapabilities,
        ];
        if (!empty($options['efficient_formats'])) $output[] = ['efficient_formats', (int) $options['optimization_seconds']];
        return \substr(\md5((string) \wp_json_encode($output)), 0, 16);
    }

    public static function delivery_mode(): string
    {
        $mode = (string) self::get_option('delivery_mode');

        return \in_array($mode, ['picture', 'rewrite', 'none'], true) ? $mode : 'picture';
    }

    /**
     * @return mixed
     */
    public static function get_option(string $key)
    {
        $options = self::get_options();

        return $options[$key] ?? null;
    }

    public static function is_enabled(string $key): bool
    {
        return ! empty(self::get_option($key));
    }

    public function register_settings(): void
    {
        \register_setting(
            'helios_images',
            self::OPTION_NAME,
            [
                'sanitize_callback' => [$this, 'sanitize_options'],
                'default'           => self::defaults(),
            ]
        );
    }

    public function register_menu(): void
    {
        \add_submenu_page(
            'upload.php',
            __('Eidothea Image Optimizer', 'eidothea-image-optimizer'),
            __('Eidothea Image Optimizer', 'eidothea-image-optimizer'),
            'manage_options',
            self::PAGE_SLUG,
            [$this, 'render_page']
        );
    }

    public function enqueue_assets(string $hook): void
    {
        $screen = \function_exists('get_current_screen') ? \get_current_screen() : null;
        $isMediaSettingsPage = 'media_page_' . self::PAGE_SLUG === $hook;
        $isSettingsPage = $isMediaSettingsPage || 'stoa_page_' . self::PAGE_SLUG === $hook;
        $isMediaLibrary = 'upload.php' === $hook;
        $isAttachmentEdit = 'post.php' === $hook && $screen instanceof \WP_Screen && 'attachment' === $screen->post_type;

        if (! $isSettingsPage && ! $isMediaLibrary && ! $isAttachmentEdit) {
            return;
        }
        if ($isSettingsPage) {
            \wp_enqueue_style('helios-dashboard', PLUGIN_URL . 'assets/css/dashboard.css', [], PLUGIN_VERSION);
        }
        $this->load_assets($hook);
        $screenId = $screen instanceof \WP_Screen ? $screen->id : $hook;
        if ($isSettingsPage && '' === \WPHeroes\Stoa\Admin\Workspace::module_for_screen($screenId)) {
            // WordPress can resolve the shared settings slug to the Media screen.
            \wp_enqueue_style('wph-stoa-workspace', PLUGIN_URL . 'assets/css/stoa-workspace.css', [], PLUGIN_VERSION);
            \add_filter('admin_body_class', static function (string $classes): string {
                return $classes . ' stoa-workspace stoa-workspace--helios';
            });
        }
    }

    /** The image panel appears wherever the media window opens: editors, widgets, page builders. */
    public function enqueue_media_assets(): void
    {
        if (\current_user_can('upload_files')) {
            $this->load_assets('media');
        }
    }

    private function load_assets(string $hook): void
    {
        if (\wp_script_is('helios-images-admin', 'enqueued')) {
            return;
        }

        \wp_enqueue_style(
            'helios-images-admin',
            PLUGIN_URL . 'assets/css/admin.css',
            [],
            PLUGIN_VERSION
        );

        \wp_enqueue_script(
            'helios-images-admin',
            PLUGIN_URL . 'assets/js/admin.js',
            [],
            PLUGIN_VERSION,
            true
        );

        \wp_localize_script(
            'helios-images-admin',
            'HeliosAdmin',
            [
                'ajaxUrl'   => \admin_url('admin-ajax.php'),
                'nonce'     => \wp_create_nonce('helios-admin'),
                'screen'    => $hook,
                'strings'   => [
                    'optimize'       => __('Optimize with Eidothea', 'eidothea-image-optimizer'),
                    'optimizing'     => __('Optimizing...', 'eidothea-image-optimizer'),
                    'optimized'      => __('Optimized', 'eidothea-image-optimizer'),
                    'restore'        => __('Revert to original', 'eidothea-image-optimizer'),
                    'restoring'      => __('Reverting...', 'eidothea-image-optimizer'),
                    'restored'       => __('Original restored', 'eidothea-image-optimizer'),
                    'failed'         => __('Optimization failed', 'eidothea-image-optimizer'),
                    'starting'       => __('Starting queue...', 'eidothea-image-optimizer'),
                    'processing'     => __('Processing queue...', 'eidothea-image-optimizer'),
                    'paused'         => __('Queue paused', 'eidothea-image-optimizer'),
                    'completed'      => __('Queue complete', 'eidothea-image-optimizer'),
                    'idle'           => __('Queue idle', 'eidothea-image-optimizer'),
                    'resume'         => __('Resume queue', 'eidothea-image-optimizer'),
                    'pause'          => __('Pause queue', 'eidothea-image-optimizer'),
                    'start'          => __('Start bulk optimization', 'eidothea-image-optimizer'),
                    'unexpected'     => __('Unexpected response from Eidothea.', 'eidothea-image-optimizer'),
                    'kept'           => __('Kept', 'eidothea-image-optimizer'),
                    'notTouched'     => __('Never touched', 'eidothea-image-optimizer'),
                    'none'           => __('None', 'eidothea-image-optimizer'),
                    'copied'         => __('Copied', 'eidothea-image-optimizer'),
                    'checking'       => __('Checking...', 'eidothea-image-optimizer'),
                    'saveFirst'      => __('You have unsaved changes. Save them before starting.', 'eidothea-image-optimizer'),
                    /* translators: %s: number of days. */
                    'pruneConfirm'   => __('Permanently delete original backups older than %s days? This cannot be undone.', 'eidothea-image-optimizer'),
                    'pruneAll'       => __('Permanently delete ALL original backups? No image can be reverted after this. This cannot be undone.', 'eidothea-image-optimizer'),
                    'useOlder'       => __('Replace the image with the older file? The current image is kept under another name. Existing thumbnails do not change.', 'eidothea-image-optimizer'),
                    'choosing'       => __('Optimizing the chosen image...', 'eidothea-image-optimizer'),
                    'unchanged'      => __('The full-size image was not changed.', 'eidothea-image-optimizer'),
                    'pruneInvalid'   => __('Enter a number of days between 0 and 3650.', 'eidothea-image-optimizer'),
                    'pruneWorking'   => __('Deleting old backups...', 'eidothea-image-optimizer'),
                    /* translators: %s: freed size in megabytes. */
                    'pruneDone'      => __('Finished. Freed %s MB.', 'eidothea-image-optimizer'),
                    'libraryScanWorking' => __('Scanning images…', 'eidothea-image-optimizer'),
                    'libraryScanComplete' => __('Scan complete. Open the updated results.', 'eidothea-image-optimizer'),
                    'workingPreview' => __('Generating preview…', 'eidothea-image-optimizer'),
                    'requestFailed'  => __('The request did not complete. Please try again.', 'eidothea-image-optimizer'),
                ],
            ]
        );
    }

    /**
     * @param mixed $input
     * @return array<string, mixed>
     */
    public function sanitize_options($input, bool $show_warnings = true): array
    {
        if (null !== $this->portable_profile) {
            // The profile was validated and sanitized before confirmation. Keep
            // settings outside its scope exactly as saved on this site.
            $saved = \get_option(self::OPTION_NAME, []);
            return \array_replace(\is_array($saved) ? $saved : [], $this->portable_profile);
        }
        $input = \is_array($input) ? $input : [];
        $capabilities = Converter::get_capabilities();
        // Preserve settings owned by newer compatible builds; only accept the
        // current form fields from input so unknown submitted keys are ignored.
        $clean        = Queue_Policy::sanitize($input, self::get_options());

        $clean['enable_webp']   = empty($input['enable_webp']) ? 0 : 1;
        $clean['enable_avif']   = empty($input['enable_avif']) ? 0 : 1;
        $clean['inline_backgrounds'] = empty($input['inline_backgrounds']) ? 0 : 1;
        if (isset($input['efficient_formats'])) {
            $clean['efficient_formats'] = empty($input['efficient_formats']) ? 0 : 1;
        }
        if (isset($input['action_history_days']) && \in_array((int) $input['action_history_days'], [7, 30, 90], true)) {
            $clean['action_history_days'] = (int) $input['action_history_days'];
        }
        $clean['keep_original'] = empty($input['keep_original']) ? 0 : 1;
        foreach (['quality' => [60, 90], 'quality_webp' => [50, 95], 'quality_avif' => [30, 85], 'max_dimension' => [0, 10000], 'optimization_seconds' => [5, 60]] as $key => [$low, $high]) {
            if (isset($input[$key]) && \is_numeric($input[$key])) { // An emptied field keeps the saved value.
                $clean[$key] = max($low, min($high, (int) $input[$key]));
            }
        }
        if ($clean['max_dimension'] > 0 && $clean['max_dimension'] < self::MIN_DIMENSION) {
            $clean['max_dimension'] = self::MIN_DIMENSION;
            if ($show_warnings) {
                \add_settings_error(
                    self::OPTION_NAME,
                    'helios-max-dimension',
                    /* translators: %d: smallest allowed size in pixels. */
                    sprintf(__('Large uploads cannot be resized below %d pixels. Eidothea used that value.', 'eidothea-image-optimizer'), self::MIN_DIMENSION),
                    'warning'
                );
            }
        }
        foreach (['preset' => ['lossless', 'balanced', 'maximum', 'custom'], 'delivery_mode' => ['picture', 'rewrite', 'none'], 'upload_mode' => ['background', 'immediate', 'manual']] as $key => $allowed) {
            if (isset($input[$key]) && \in_array($input[$key], $allowed, true)) {
                $clean[$key] = $input[$key];
            }
        }
        if (isset($input['preset']) && isset(self::PRESETS[$clean['preset']])) {
            $preset = self::PRESETS[$clean['preset']];
            $clean['quality'] = $preset['jpeg'];
            $clean['quality_webp'] = $preset['webp'];
            $clean['quality_avif'] = $preset['avif'];
        }
        // The form always sends this key, so an empty selection can be told apart from a partial update.
        if (isset($input['excluded_sizes'])) {
            $sizes = \array_filter((array) $input['excluded_sizes'], static function ($size): bool {
                return \is_string($size) && 1 === \preg_match('/^[a-zA-Z0-9_-]+$/D', $size);
            });
            $clean['excluded_sizes'] = \array_values(\array_unique($sizes));
        }

        if (isset($input['excluded_paths'])) {
            // A textarea from the form, or an array from code.
            $lines = \is_array($input['excluded_paths']) ? $input['excluded_paths'] : \preg_split('/\R/', (string) $input['excluded_paths']);
            $paths = [];
            foreach ((array) $lines as $line) {
                $line = \is_scalar($line) ? \str_replace('\\', '/', \wp_strip_all_tags((string) $line)) : '';
                $line = \trim($line, " \t\n\r\0\x0B/");
                if ('' !== $line && ! \in_array('..', \explode('/', $line), true)) {
                    $paths[] = $line;
                }
            }
            $clean['excluded_paths'] = \array_values(\array_unique($paths));
        }
        if ($clean['enable_avif'] && empty($capabilities['avif'])) {
            $clean['enable_avif'] = 0;
            if ($show_warnings) {
                \add_settings_error(
                    self::OPTION_NAME,
                    'helios-avif-support',
                    __('AVIF is not available on this server. Eidothea kept AVIF disabled.', 'eidothea-image-optimizer'),
                    'warning'
                );
            }
        }

        if ($clean['enable_webp'] && empty($capabilities['webp'])) {
            $clean['enable_webp'] = 0;
            if ($show_warnings) {
                \add_settings_error(
                    self::OPTION_NAME,
                    'helios-webp-support',
                    __('WebP is not available on this server. Eidothea kept WebP disabled.', 'eidothea-image-optimizer'),
                    'warning'
                );
            }
        }

        return $clean;
    }

    public function preview_portable_profile(array $profile): array
    {
        return \array_intersect_key($this->sanitize_options($profile + self::get_options(), false), $profile);
    }

    public function save_portable_profile(array $settings): bool
    {
        $this->portable_profile = $settings;
        try {
            return \update_option(self::OPTION_NAME, \array_replace(self::get_options(), $settings));
        } finally {
            $this->portable_profile = null;
        }
    }

    public function render_page(): void
    {
        if (Existing_Resize_Admin::selected()) {
            Existing_Resize_Admin::render();
            return;
        }
        if (Migration_Admin::selected()) {
            Migration_Admin::render();
            return;
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only tab selector; the controller separately authorizes and nonces writes.
        if (isset($_GET['external_folders']) && \class_exists(External_Admin::class)) {
            External_Admin::render();
            return;
        }
        if (\class_exists(Library_Review::class) && Library_Review::selected()) {
            Library_Review::render();
            return;
        }
        $options      = self::get_options();
        $capabilities = Converter::get_capabilities();
        $counts       = $this->get_media_counts();
        $bulkState    = $this->get_bulk_state();
        ?>
        <div class="wrap helios-admin">
            <div class="helios-hero">
                <img class="helios-character" src="<?php echo \esc_url(PLUGIN_URL . 'assets/plugin-details/icon-256x256.png?ver=' . PLUGIN_VERSION); ?>" width="88" height="88" alt="" aria-hidden="true" />
                <div class="helios-hero-copy">
                    <h1><?php echo \esc_html__('Eidothea Image Optimizer', 'eidothea-image-optimizer'); ?></h1>
                    <p class="helios-subtitle"><?php echo \esc_html__('Smaller images. Safe originals. The same image URLs.', 'eidothea-image-optimizer'); ?></p>
                </div>
                <ul class="helios-pills" aria-label="<?php \esc_attr_e('Server support', 'eidothea-image-optimizer'); ?>">
                    <?php
                    $this->render_capability('None' === $capabilities['engine'] ? __('Image library', 'eidothea-image-optimizer') : (string) $capabilities['engine'], 'None' !== $capabilities['engine']);
                    $this->render_capability('WebP', ! empty($capabilities['webp']));
                    $this->render_capability('AVIF', ! empty($capabilities['avif']));
                    ?>
                </ul>
            </div>

            <nav class="stoa-settings-nav helios-tabs" aria-label="<?php \esc_attr_e('Settings sections', 'eidothea-image-optimizer'); ?>">
                <a href="#helios-snapshot" data-helios-tab="helios-snapshot"><?php \esc_html_e('Overview', 'eidothea-image-optimizer'); ?></a>
                <a href="#helios-settings" data-helios-tab="helios-settings"><?php \esc_html_e('Settings', 'eidothea-image-optimizer'); ?> <span class="helios-dot" data-helios-dirty hidden><span class="screen-reader-text"><?php \esc_html_e('You have unsaved changes.', 'eidothea-image-optimizer'); ?></span></span></a>
                <a href="#helios-backups" data-helios-tab="helios-backups"><?php \esc_html_e('Original backups', 'eidothea-image-optimizer'); ?></a>
                <a href="#helios-server" data-helios-tab="helios-server"><?php \esc_html_e('Server checks', 'eidothea-image-optimizer'); ?></a>
            </nav>
            <hr class="wp-header-end" />
            <?php \settings_errors(); Server_Environment::render_summary(); Replacement::render_notice(); ?>

            <?php
            $this->render_overview($options, $capabilities, $counts, $bulkState);
            $this->render_settings($options, $capabilities);
            $this->render_backups((int) $counts['backup_total']);
            Server_Environment::render_panel();
            Replacement::render_panel();
            ?>
        </div>
        <?php
    }

    /**
     * @param array<string, mixed> $options
     * @param array<string, mixed> $capabilities
     * @param array<string, int|float> $counts
     * @param array<string, mixed> $state
     */
    private function render_overview(array $options, array $capabilities, array $counts, array $state): void
    {
        $status  = (string) $state['status'];
        $percent = $this->get_current_percent($counts);
        $done    = $this->get_bulk_progress_percent($state);
        $source  = (int) $counts['source_total'];
        $saved   = (int) $counts['saved_total'];
        ?>
        <section id="helios-snapshot" tabindex="-1" class="helios-view" aria-labelledby="helios-bulk-title">
            <div class="helios-card helios-overview">
                <div class="helios-gauge" style="--helios-level: <?php echo \esc_attr((string) $percent); ?>" data-helios-gauge>
                    <svg viewBox="0 0 280 156" aria-hidden="true" focusable="false">
                        <g class="helios-gauge__rays">
                            <?php for ($i = 0; $i <= 12; $i++) : ?>
                                <line x1="20" y1="148" x2="6" y2="148" transform="rotate(<?php echo \esc_attr((string) ($i * 15)); ?> 140 148)" data-helios-ray class="<?php echo $percent > 0 && $percent >= $i / 12 * 100 ? 'is-lit' : ''; ?>" />
                            <?php endfor; ?>
                        </g>
                        <path class="helios-gauge__track" d="M 36 148 A 104 104 0 0 1 244 148" pathLength="100" />
                        <path class="helios-gauge__value" d="M 36 148 A 104 104 0 0 1 244 148" pathLength="100" />
                    </svg>
                    <p class="helios-gauge__text"><strong data-helios-current-percent><?php echo \esc_html($percent . '%'); ?></strong> <span><?php \esc_html_e('of your images are up to date', 'eidothea-image-optimizer'); ?></span></p>
                </div>

                <div id="helios-bulk" tabindex="-1" class="helios-queue" data-helios-bulk-console>
                    <h2 id="helios-bulk-title" data-helios-bulk-label><?php echo \esc_html($this->get_bulk_headline($state, $counts)); ?></h2>
                    <p data-helios-bulk-summary role="status" aria-live="polite"><?php echo \esc_html($this->get_bulk_summary_text($state, $counts)); ?></p>
                    <p data-helios-bulk-last-progress hidden></p>
                    <div class="helios-progress" data-helios-bulk-progress-group <?php echo \in_array($status, ['running', 'paused'], true) ? '' : 'hidden'; ?>>
                        <div class="helios-progress__bar" role="progressbar" aria-labelledby="helios-bulk-title" aria-valuemin="0" aria-valuemax="100" aria-valuenow="<?php echo \esc_attr((string) $done); ?>" data-helios-bulk-progressbar>
                            <span data-helios-bulk-progress style="width: <?php echo \esc_attr((string) $done); ?>%;"></span>
                        </div>
                        <div class="helios-progress__meta">
                            <span data-helios-bulk-counts><?php echo \esc_html($this->get_bulk_counts_text($state)); ?></span>
                        </div>
                    </div>
                    <details data-helios-failures <?php echo empty($state['errors_total']) ? 'hidden' : ''; ?>>
                        <summary data-helios-bulk-errors><?php echo \esc_html($this->get_bulk_error_text($state)); ?></summary>
                        <div data-helios-failure-rows><?php echo \wp_kses(self::failure_html($state), [
                            'p' => [], 'strong' => [], 'br' => [], 'a' => ['href' => true],
                            'label' => [], 'input' => ['type' => true, 'value' => true, 'data-helios-retry-id' => true],
                            'button' => ['type' => true, 'class' => true, 'data-helios-retry-selected' => true, 'disabled' => true],
                        ]); ?></div>
                    </details>
                    <div class="helios-bulk-errors is-hidden" data-helios-bulk-error-list role="alert"></div>
                    <div class="helios-queue__actions">
                        <button type="button" class="button button-primary button-hero" data-helios-bulk-start <?php echo \in_array($status, ['running', 'paused'], true) || 0 === $this->get_remaining($counts) ? 'hidden' : ''; ?>><?php echo \esc_html__('Start bulk optimization', 'eidothea-image-optimizer'); ?></button>
                        <button type="button" class="button button-secondary button-hero" data-helios-bulk-pause <?php echo 'running' === $status ? '' : 'hidden'; ?>><?php echo \esc_html__('Pause queue', 'eidothea-image-optimizer'); ?></button>
                        <button type="button" class="button button-primary button-hero" data-helios-bulk-resume <?php echo 'paused' === $status ? '' : 'hidden'; ?>><?php echo \esc_html__('Resume queue', 'eidothea-image-optimizer'); ?></button>
                        <a class="button button-secondary button-hero" href="<?php echo \esc_url(\admin_url('media-new.php')); ?>" data-helios-upload <?php echo 0 === (int) $counts['total'] ? '' : 'hidden'; ?>><?php \esc_html_e('Upload images', 'eidothea-image-optimizer'); ?></a>
                    </div>
                    <?php $this->render_welcome($capabilities, $options, 0 === (int) $counts['optimized']); ?>
                    <p><a href="<?php echo \esc_url(Migration_Admin::url()); ?>"><?php \esc_html_e('Switching from another image optimizer?', 'eidothea-image-optimizer'); ?></a></p>
                </div>

            </div>
            <div class="helios-card helios-metrics">
                <section class="helios-dashboard__section">
                    <h3><?php \esc_html_e('Storage on your server', 'eidothea-image-optimizer'); ?></h3>
                    <p class="helios-dashboard__headline">
                        <strong data-helios-total-saved><?php echo \esc_html($this->format_bytes($saved)); ?></strong>
                        <?php \esc_html_e('saved by compressing originals', 'eidothea-image-optimizer'); ?>
                    </p>
                    <details class="helios-help">
                        <summary><?php \esc_html_e('File sizes before and after', 'eidothea-image-optimizer'); ?></summary>
                        <dl class="helios-dashboard__comparison">
                            <div><dt><?php \esc_html_e('Before compression', 'eidothea-image-optimizer'); ?></dt><dd data-helios-source-total><?php echo \esc_html($this->format_bytes($source)); ?></dd></div>
                            <div><dt><?php \esc_html_e('After compression', 'eidothea-image-optimizer'); ?></dt><dd data-helios-current-total><?php echo \esc_html($this->format_bytes(\max(0, $source - $saved))); ?></dd></div>
                        </dl>
                        <p class="description"><?php \esc_html_e('Original images and thumbnails only. WebP/AVIF copies and backups are separate.', 'eidothea-image-optimizer'); ?></p>
                    </details>
                </section>
                <div data-helios-download-summary><?php echo Dashboard::download_summary(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped shared component. ?></div>
            </div>
            <?php First_Run::render($capabilities, $options); ?>
            <?php if (\class_exists(Library_Review::class)) : ?>
                <section class="helios-card"><h2><?php \esc_html_e('Image library review', 'eidothea-image-optimizer'); ?></h2>
                    <p><?php \esc_html_e('Find images worth reviewing, inspect storage and check recent actions.', 'eidothea-image-optimizer'); ?></p>
                    <a class="button" href="<?php echo \esc_url(Library_Review::url()); ?>"><?php \esc_html_e('Open library review', 'eidothea-image-optimizer'); ?></a>
                    <?php if (\class_exists(External_Admin::class) && External_Inventory::available()) : ?>
                        <a class="button" href="<?php echo \esc_url(External_Admin::url()); ?>"><?php \esc_html_e('Image folders outside Media Library', 'eidothea-image-optimizer'); ?></a>
                    <?php endif; ?>
                </section>
            <?php endif; ?>
            <div data-helios-attention aria-live="polite"><?php echo $this->render_attention($counts, $status); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped where it is built. ?></div>
        </section>
        <?php
    }

    /**
     * @param array<string, mixed> $options
     * @param array<string, mixed> $capabilities
     */
    private function render_settings(array $options, array $capabilities): void
    {
        $quality = static function (string $preset): string {
            return \sprintf('JPEG %1$d · WebP %2$d · AVIF %3$d', self::PRESETS[$preset]['jpeg'], self::PRESETS[$preset]['webp'], self::PRESETS[$preset]['avif']);
        };
        $excluded = \count((array) $options['excluded_sizes']) + \count((array) $options['excluded_paths']);
        ?>
        <section id="helios-settings" tabindex="-1" class="helios-view" aria-label="<?php \esc_attr_e('Settings', 'eidothea-image-optimizer'); ?>">
            <?php Settings_Profile::render($this); ?>
            <form method="post" action="<?php echo \esc_url(\admin_url('options.php')); ?>" class="helios-settings" data-helios-settings-form>
                <?php \settings_fields('helios_images'); ?>
                <div class="helios-settings__main">
                    <div class="helios-card">
                        <h2 class="helios-settings-step"><?php \esc_html_e('1. Choose how to compress images', 'eidothea-image-optimizer'); ?></h2>
                        <?php
                        $this->render_choices('preset', __('Compression', 'eidothea-image-optimizer'), __('Start with Balanced for most images. You can adjust the quality later.', 'eidothea-image-optimizer'), (string) $options['preset'], [
                            'balanced' => [__('Balanced', 'eidothea-image-optimizer'), __('Looks identical for almost every photo.', 'eidothea-image-optimizer'), $quality('balanced'), true],
                            'maximum'  => [__('Maximum savings', 'eidothea-image-optimizer'), __('Smallest files. Fine detail may soften slightly.', 'eidothea-image-optimizer'), $quality('maximum')],
                            'lossless' => [__('Lossless', 'eidothea-image-optimizer'), __('Only removes invisible data from JPEG and PNG.', 'eidothea-image-optimizer')],
                            'custom'   => [__('Custom quality', 'eidothea-image-optimizer'), __('Set the quality of each format yourself.', 'eidothea-image-optimizer')],
                        ], 'helios-choices--grid');
                        ?>
                        <div class="helios-custom" data-helios-custom-quality>
                            <?php
                            $this->render_range_field('quality', __('JPEG quality', 'eidothea-image-optimizer'), (int) $options['quality'], 60, 90);
                            $this->render_range_field('quality_webp', __('WebP quality', 'eidothea-image-optimizer'), (int) $options['quality_webp'], 50, 95);
                            $this->render_range_field('quality_avif', __('AVIF quality', 'eidothea-image-optimizer'), (int) $options['quality_avif'], 30, 85);
                            ?>
                        </div>
                    </div>

                    <div class="helios-card" role="group" aria-labelledby="helios-group-formats">
                        <h2 id="helios-group-formats"><?php \esc_html_e('Formats and originals', 'eidothea-image-optimizer'); ?></h2>
                        <?php
                        $this->render_toggle_field('enable_webp', 'WebP', __('Create smaller WebP copies of images and thumbnails.', 'eidothea-image-optimizer'), (int) $options['enable_webp'], ! empty($capabilities['webp']));
                        $this->render_toggle_field('enable_avif', 'AVIF', __('Usually smaller than WebP. Takes longer to create; other formats remain as fallback.', 'eidothea-image-optimizer'), (int) $options['enable_avif'], ! empty($capabilities['avif']));
                        echo '<input type="hidden" name="' . \esc_attr(self::OPTION_NAME) . '[efficient_formats]" value="0" />';
                        $this->render_toggle_field('efficient_formats', __('Balance file size and encoding time', 'eidothea-image-optimizer'), __('Keep WebP as a fallback. Eidothea may skip AVIF when WebP is already small or the extra savings do not justify the work. Choose this to reduce encoding work on busy servers.', 'eidothea-image-optimizer'), (int) $options['efficient_formats']);
                        $this->render_toggle_field('keep_original', __('Keep original backup', 'eidothea-image-optimizer'), __('Keep a backup before compressing originals. Turn off to create modern copies only, without changing originals.', 'eidothea-image-optimizer'), (int) $options['keep_original']);
                        ?>
                        <div class="notice notice-warning inline" data-helios-nothing-to-do role="status" hidden><p><?php \esc_html_e('With these settings Eidothea has nothing to do. Turn on WebP, AVIF or original backups.', 'eidothea-image-optimizer'); ?></p></div>
                    </div>

                    <div class="helios-card">
                        <h2 class="helios-settings-step"><?php \esc_html_e('2. Set up optimization and delivery', 'eidothea-image-optimizer'); ?></h2>
                        <?php
                        $this->render_choices('upload_mode', __('New uploads', 'eidothea-image-optimizer'), __('Choose Background to keep uploads fast.', 'eidothea-image-optimizer'), (string) $options['upload_mode'], [
                            'background' => [__('In the background', 'eidothea-image-optimizer'), __('Uploads stay fast.', 'eidothea-image-optimizer'), '', true],
                            'immediate'  => [__('During upload', 'eidothea-image-optimizer'), __('Ready at once, but each upload takes longer.', 'eidothea-image-optimizer')],
                            'manual'     => [__('Manually', 'eidothea-image-optimizer'), __('Only when you start it.', 'eidothea-image-optimizer')],
                        ], 'helios-choices--row');
                        $this->open_field('optimization_seconds', __('Processing time per image (seconds)', 'eidothea-image-optimizer'), __('5–60 seconds for an image and its thumbnails. If time runs out, Eidothea stops and asks for a smaller replacement.', 'eidothea-image-optimizer'));
                        ?>
                        <input id="helios-optimization_seconds" type="number" min="5" max="60" step="1" aria-describedby="helios-optimization_seconds-help" name="<?php echo \esc_attr(self::OPTION_NAME); ?>[optimization_seconds]" value="<?php echo \esc_attr((string) $options['optimization_seconds']); ?>" />
                        <?php $this->close_field(); Queue_Policy::render_fields($options);
                        $this->open_field('max_dimension', __('Resize large uploads', 'eidothea-image-optimizer'), __('Maximum long edge, in pixels. Use 0 for no resize. WordPress keeps the full original.', 'eidothea-image-optimizer'));
                        ?>
                            <span class="helios-unit"><input id="helios-max_dimension" type="number" min="0" max="10000" step="1" aria-describedby="helios-max_dimension-help" name="<?php echo \esc_attr(self::OPTION_NAME); ?>[max_dimension]" value="<?php echo \esc_attr((string) $options['max_dimension']); ?>" /> px</span>
                        <?php $this->close_field(); ?>
                    </div>

                    <div class="helios-card">
                        <?php
                        $this->render_choices('delivery_mode', __('Show WebP and AVIF to visitors', 'eidothea-image-optimizer'), __('Choose Picture tags if you are unsure. Browsers can still load the original format.', 'eidothea-image-optimizer'), self::delivery_mode(), [
                            'picture' => [__('Picture tags', 'eidothea-image-optimizer'), __('Recommended. Uses modern copies with an original fallback.', 'eidothea-image-optimizer'), '', true],
                            'rewrite' => [__('Server rules', 'eidothea-image-optimizer'), __('Can cover CSS backgrounds after hosting and CDN verification.', 'eidothea-image-optimizer')],
                            'none'    => [__('Create files only', 'eidothea-image-optimizer'), __('Visitors keep getting the original formats.', 'eidothea-image-optimizer')],
                        ], 'helios-choices--row');
                        $this->render_toggle_field('inline_backgrounds', __('Optimize inline CSS background images', 'eidothea-image-optimizer'), __('For Picture tags mode. Covers inline background-image URLs, with an original fallback.', 'eidothea-image-optimizer'), (int) $options['inline_backgrounds']);
                        $this->render_delivery_notes();
                        Delivery_Diagnostics::render();
                        Delivery_Audit::render();
                        Recovery_Readiness::render();
                        Page_Cache::render();
                        ?>
                    </div>

                    <details class="helios-card helios-advanced">
                        <summary><h2><?php \esc_html_e('Image action history', 'eidothea-image-optimizer'); ?></h2></summary>
                        <?php $this->open_field('action_history_days', __('Keep action history for', 'eidothea-image-optimizer'), __('This only controls audit records. It does not remove original backups or recovery data.', 'eidothea-image-optimizer')); ?>
                        <select id="helios-action_history_days" name="<?php echo \esc_attr(self::OPTION_NAME); ?>[action_history_days]" aria-describedby="helios-action_history_days-help">
                            <?php foreach ([7, 30, 90] as $days) : ?>
                                <option value="<?php echo \esc_attr((string) $days); ?>" <?php \selected($days, (int) $options['action_history_days']); ?>><?php
                                    /* translators: %d: days of retained action history. */
                                    echo \esc_html(\sprintf(__('%d days', 'eidothea-image-optimizer'), $days));
                                ?></option>
                            <?php endforeach; ?>
                        </select>
                        <?php $this->close_field(); ?>
                    </details>

                    <details class="helios-card helios-advanced" <?php echo $excluded > 0 ? 'open' : ''; ?>>
                        <summary><h2><?php \esc_html_e('Exclusions', 'eidothea-image-optimizer'); ?></h2><span><?php \esc_html_e('Choose images and thumbnail sizes to skip.', 'eidothea-image-optimizer'); ?></span></summary>
                        <?php $this->render_sizes_field((array) $options['excluded_sizes']); Size_Usage::render(); ?>
                        <div class="helios-field helios-field--stack">
                            <div class="helios-field__text">
                                <label class="helios-label" for="helios-excluded_paths"><?php \esc_html_e('Exclude folders or files', 'eidothea-image-optimizer'); ?></label>
                                <span class="helios-description" id="helios-excluded_paths-help"><?php \esc_html_e('One per line, inside uploads. For example 2024/05 or logo.png.', 'eidothea-image-optimizer'); ?></span>
                            </div>
                            <textarea id="helios-excluded_paths" class="code" rows="4" spellcheck="false" aria-describedby="helios-excluded_paths-help" name="<?php echo \esc_attr(self::OPTION_NAME); ?>[excluded_paths]"><?php echo \esc_textarea(\implode("\n", (array) $options['excluded_paths'])); ?></textarea>
                        </div>
                    </details>
                </div>

                <aside class="helios-card helios-summary" aria-label="<?php \esc_attr_e('Your setup', 'eidothea-image-optimizer'); ?>">
                    <h2 class="helios-settings-step"><?php \esc_html_e('3. Review and save', 'eidothea-image-optimizer'); ?></h2>
                    <details class="helios-summary__details">
                        <summary><?php \esc_html_e('Review your selections', 'eidothea-image-optimizer'); ?></summary>
                        <div class="helios-summary__list" data-helios-summary>
                            <dl>
                                <div><dt><?php \esc_html_e('Compression', 'eidothea-image-optimizer'); ?></dt><dd data-helios-sum="preset"></dd></div>
                                <div><dt><?php \esc_html_e('Formats', 'eidothea-image-optimizer'); ?></dt><dd data-helios-sum="formats"></dd></div>
                                <div><dt><?php \esc_html_e('Originals', 'eidothea-image-optimizer'); ?></dt><dd data-helios-sum="originals"></dd></div>
                                <div><dt><?php \esc_html_e('New uploads', 'eidothea-image-optimizer'); ?></dt><dd data-helios-sum="upload_mode"></dd></div>
                                <div><dt><?php \esc_html_e('Delivery', 'eidothea-image-optimizer'); ?></dt><dd data-helios-sum="delivery_mode"></dd></div>
                            </dl>
                        </div>
                    </details>
                    <div class="helios-summary__save">
                        <p class="helios-summary__state" role="status"><span data-helios-dirty hidden><?php \esc_html_e('You have unsaved changes.', 'eidothea-image-optimizer'); ?></span></p>
                        <?php \submit_button(__('Save settings', 'eidothea-image-optimizer'), 'primary button-hero', 'submit', false); ?>
                    </div>
                    <p class="helios-summary__hint"><?php \esc_html_e('After saving, test one image before updating the rest.', 'eidothea-image-optimizer'); ?> <a href="#helios-bulk"><?php \esc_html_e('Update them from the overview', 'eidothea-image-optimizer'); ?></a></p>
                </aside>
            </form>
        </section>
        <?php
    }

    private function render_backups(int $bytes): void
    {
        ?>
        <section id="helios-backups" tabindex="-1" class="helios-view helios-view--narrow" aria-label="<?php \esc_attr_e('Original backups', 'eidothea-image-optimizer'); ?>">
            <div class="helios-card">
                <h2><?php \esc_html_e('Your originals', 'eidothea-image-optimizer'); ?></h2>
                <p data-helios-backup-total><?php echo \esc_html($this->get_backup_text($bytes)); ?></p>
                <div data-helios-access aria-live="polite"><?php $this->render_backup_access(); ?></div>
            </div>
            <div class="helios-card helios-danger">
                <h2><?php \esc_html_e('Delete old backups', 'eidothea-image-optimizer'); ?></h2>
                <p id="helios-prune-help"><?php \esc_html_e('Permanent deletion: these images cannot be restored or recompressed with different settings.', 'eidothea-image-optimizer'); ?></p>
                <ol class="helios-steps">
                    <li><?php \esc_html_e('Choose the backup age in days.', 'eidothea-image-optimizer'); ?></li>
                    <li><?php \esc_html_e('Click Delete old backups and review the confirmation.', 'eidothea-image-optimizer'); ?></li>
                </ol>
                <div class="helios-prune__controls">
                    <label for="helios-prune-days"><?php \esc_html_e('Older than (days)', 'eidothea-image-optimizer'); ?></label>
                    <input id="helios-prune-days" type="number" min="0" max="3650" step="1" required value="90" aria-describedby="helios-prune-help" />
                    <button type="button" class="button helios-button-danger" data-helios-prune><?php \esc_html_e('Delete old backups', 'eidothea-image-optimizer'); ?></button>
                </div>
                <p data-helios-prune-status role="status" aria-live="polite"></p>
            </div>
            <?php Responsive_Cleanup::render(); ?>
        </section>
        <?php
    }

    /**
     * @param array<string, string> $actions
     * @return array<string, string>
     */
    public function add_media_row_action(array $actions, \WP_Post $post): array
    {
        if (! \current_user_can('manage_options')) {
            return $actions;
        }

        if (! \in_array((string) $post->post_mime_type, Converter::MIME_TYPES, true)) {
            return $actions;
        }

        $actions['helios_optimize'] = sprintf(
            '<a href="#" class="helios-row-action" data-helios-optimize-row data-attachment-id="%1$d">%2$s</a>',
            (int) $post->ID,
            \esc_html__('Optimize with Eidothea', 'eidothea-image-optimizer')
        );

        if ($this->converter->has_backup((int) $post->ID)) {
            $actions['helios_restore'] = sprintf(
                '<a href="#" class="helios-row-action" data-helios-restore-row data-attachment-id="%1$d">%2$s</a>',
                (int) $post->ID,
                \esc_html__('Revert to original', 'eidothea-image-optimizer')
            );
        }

        return $actions;
    }

    /**
     * @param array<string, array<string, mixed>> $fields
     * @return array<string, array<string, mixed>>
     */
    public function add_attachment_details_field(array $fields, \WP_Post $post): array
    {
        if (! \in_array((string) $post->post_mime_type, Converter::MIME_TYPES, true)) {
            return $fields;
        }

        $fields['helios_optimization'] = [
            'label' => __('Eidothea', 'eidothea-image-optimizer'),
            'input' => 'html',
            'html'  => $this->render_attachment_panel((int) $post->ID),
        ];

        return $fields;
    }

    private function render_capability(string $label, bool $available): void
    {
        ?>
        <li class="helios-pill<?php echo $available ? '' : ' helios-pill--off'; ?>">
            <span class="dashicons dashicons-<?php echo $available ? 'yes' : 'no-alt'; ?>" aria-hidden="true"></span>
            <?php echo \esc_html($label); ?>
            <span class="screen-reader-text"><?php echo $available ? \esc_html__('Available', 'eidothea-image-optimizer') : \esc_html__('Unavailable', 'eidothea-image-optimizer'); ?></span>
        </li>
        <?php
    }

    private function open_field(string $key, string $label, string $description = ''): void
    {
        ?>
        <div class="helios-field">
            <div class="helios-field__text">
                <label class="helios-label" for="<?php echo \esc_attr('helios-' . $key); ?>"><?php echo \esc_html($label); ?></label>
                <?php if ('' !== $description) : ?>
                    <span class="helios-description" id="<?php echo \esc_attr('helios-' . $key . '-help'); ?>"><?php echo \esc_html($description); ?></span>
                <?php endif; ?>
            </div>
            <div class="helios-field__control">
        <?php
    }

    private function close_field(): void
    {
        echo '</div></div>';
    }

    private function render_toggle_field(string $key, string $label, string $description, int $value, bool $supported = true): void
    {
        $this->open_field($key, $label, $supported ? $description : __('This server cannot create this format. Ask your host to enable it.', 'eidothea-image-optimizer'));
        ?>
            <label class="helios-toggle">
                <input
                    id="<?php echo \esc_attr('helios-' . $key); ?>"
                    type="checkbox"
                    name="<?php echo \esc_attr(self::OPTION_NAME); ?>[<?php echo \esc_attr($key); ?>]"
                    value="1"
                    aria-describedby="<?php echo \esc_attr('helios-' . $key . '-help'); ?>"
                    <?php \checked($supported && 1 === $value); ?>
                    <?php \disabled(! $supported); ?>
                />
                <span aria-hidden="true"></span>
            </label>
        <?php
        $this->close_field();
    }

    /** @param array<string, array<int, mixed>> $choices Value => label, description, detail, recommended. */
    private function render_choices(string $key, string $legend, string $description, string $value, array $choices, string $class): void
    {
        ?>
        <fieldset class="helios-choices-field">
            <legend><?php echo \esc_html($legend); ?></legend>
            <?php if ('' !== $description) : ?>
                <p class="helios-description"><?php echo \esc_html($description); ?></p>
            <?php endif; ?>
            <div class="helios-choices <?php echo \esc_attr($class); ?>">
                <?php foreach ($choices as $choice => $text) : ?>
                    <label class="helios-choice">
                        <input type="radio" name="<?php echo \esc_attr(self::OPTION_NAME . '[' . $key . ']'); ?>" value="<?php echo \esc_attr($choice); ?>" data-helios-label="<?php echo \esc_attr($text[0]); ?>" <?php \checked($value, $choice); ?> />
                        <span class="helios-choice__text">
                            <strong><?php echo \esc_html($text[0]); ?></strong>
                            <?php if (! empty($text[3])) : ?>
                                <em><?php \esc_html_e('Recommended', 'eidothea-image-optimizer'); ?></em>
                            <?php endif; ?>
                            <span><?php echo \esc_html($text[1]); ?></span>
                            <?php if (! empty($text[2])) : ?>
                                <small><?php echo \esc_html($text[2]); ?></small>
                            <?php endif; ?>
                        </span>
                    </label>
                <?php endforeach; ?>
            </div>
        </fieldset>
        <?php
    }

    private function render_range_field(string $key, string $label, int $value, int $min, int $max): void
    {
        $this->open_field($key, $label);
        ?>
            <span class="helios-range-wrap">
                <input id="<?php echo \esc_attr('helios-' . $key); ?>" class="helios-range" type="range" min="<?php echo \esc_attr((string) $min); ?>" max="<?php echo \esc_attr((string) $max); ?>" step="1" name="<?php echo \esc_attr(self::OPTION_NAME . '[' . $key . ']'); ?>" value="<?php echo \esc_attr((string) $value); ?>" oninput="this.nextElementSibling.value = this.value" />
                <output for="<?php echo \esc_attr('helios-' . $key); ?>"><?php echo \esc_html((string) $value); ?></output>
            </span>
        <?php
        $this->close_field();
    }

    /** @param array<int, string> $excluded */
    private function render_sizes_field(array $excluded): void
    {
        $registered = \wp_get_registered_image_subsizes();
        // Keep choices for sizes of an inactive theme: dropping them would queue the whole library again.
        $names = \array_unique(\array_merge(\get_intermediate_image_sizes(), $excluded));
        ?>
        <fieldset class="helios-field helios-field--stack" aria-describedby="helios-excluded_sizes-help">
            <legend class="screen-reader-text"><?php \esc_html_e('Skip these thumbnail sizes', 'eidothea-image-optimizer'); ?></legend>
            <div class="helios-field__text">
                <span class="helios-label" aria-hidden="true"><?php \esc_html_e('Skip these thumbnail sizes', 'eidothea-image-optimizer'); ?></span>
                <span class="helios-description" id="helios-excluded_sizes-help"><?php \esc_html_e('Checked sizes are left as WordPress created them.', 'eidothea-image-optimizer'); ?></span>
            </div>
            <div class="helios-field__control helios-checks">
                <input type="hidden" name="<?php echo \esc_attr(self::OPTION_NAME); ?>[excluded_sizes][]" value="" />
                <?php foreach ($names as $name) : ?>
                    <label>
                        <input type="checkbox" name="<?php echo \esc_attr(self::OPTION_NAME); ?>[excluded_sizes][]" value="<?php echo \esc_attr($name); ?>" <?php \checked(\in_array($name, $excluded, true)); ?> />
                        <span><?php echo \esc_html($name); ?>
                        <?php if (isset($registered[$name])) : ?>
                            <small><?php echo \esc_html(sprintf('%s × %s', $registered[$name]['width'] ?: '–', $registered[$name]['height'] ?: '–')); ?></small>
                        <?php endif; ?></span>
                    </label>
                <?php endforeach; ?>
            </div>
        </fieldset>
        <?php
    }

    private function render_delivery_notes(): void
    {
        $saved = 'rewrite' === self::delivery_mode();
        ?>
        <div class="helios-note" data-helios-rewrite-note <?php echo $saved ? '' : 'hidden'; ?>>
            <p><strong><?php \esc_html_e('Server rules need hosting and cache checks before use. Choose Picture tags if you are unsure.', 'eidothea-image-optimizer'); ?></strong></p>
            <details class="helios-help"><summary><?php \esc_html_e('Server rules: setup and cache requirements', 'eidothea-image-optimizer'); ?></summary>
            <p><?php \esc_html_e('Server rules readiness is unverified until public requests pass the delivery check. Vary: Accept alone does not separate cached formats. Cloudflare Free does not support Vary for Images; Pro, Business and Enterprise require explicit variants configuration. Prefer Picture tags with explicit background URLs unless your host verifies every cache layer.', 'eidothea-image-optimizer'); ?></p>
            <?php if (! $saved) : ?>
                <p><?php \esc_html_e('Save the settings to set up the rules for your server.', 'eidothea-image-optimizer'); ?></p>
            <?php elseif (! Delivery::server_supports_htaccess()) : ?>
                <p><?php \esc_html_e('The PHP server does not identify as Apache/LiteSpeed. A hosting administrator must verify which front server serves static files. For nginx, review these rules above other image rules and reload nginx:', 'eidothea-image-optimizer'); ?></p>
                <?php $this->render_code(Delivery::nginx_rules(), __('nginx rules', 'eidothea-image-optimizer'), 14); ?>
            <?php elseif (Delivery::rules_written()) : ?>
                <p><?php \esc_html_e('Rules exist in uploads/.htaccess. This does not prove that nginx, Engintron or a CDN forwards static requests to Apache. The host must verify mod_rewrite, mod_headers and every upstream cache.', 'eidothea-image-optimizer'); ?></p>
            <?php else : ?>
                <div class="notice notice-warning inline"><p><?php \esc_html_e('The rules are not in the uploads .htaccess file, so visitors still get the original images. Check that the uploads folder is writable, or choose Picture tags.', 'eidothea-image-optimizer'); ?></p></div>
            <?php endif; ?>
            </details>
        </div>
        <?php
    }

    private function render_code(string $code, string $label, int $rows): void
    {
        ?>
        <div class="helios-code">
            <textarea class="code" rows="<?php echo \esc_attr((string) $rows); ?>" readonly spellcheck="false" aria-label="<?php echo \esc_attr($label); ?>"><?php echo \esc_textarea($code); ?></textarea>
            <button type="button" class="button button-secondary" data-helios-copy><?php \esc_html_e('Copy', 'eidothea-image-optimizer'); ?></button>
        </div>
        <?php
    }

    /**
     * @param mixed $threshold
     * @return mixed
     */
    public function filter_max_dimension($threshold)
    {
        $limit = (int) self::get_option('max_dimension');

        // 2560 is the WordPress default: leave other plugins' choices alone.
        return 2560 === $limit ? $threshold : (0 === $limit ? false : $limit);
    }

    /**
     * @param array<string, string> $links
     * @return array<string, string>
     */
    public function add_plugin_link(array $links): array
    {
        return ['settings' => '<a href="' . \esc_url(\admin_url('admin.php?page=' . self::PAGE_SLUG)) . '">' . \esc_html__('Settings', 'eidothea-image-optimizer') . '</a>'] + $links;
    }

    /**
     * @param array<string, string> $actions
     * @return array<string, string>
     */
    public function add_bulk_actions(array $actions): array
    {
        if (\current_user_can('manage_options')) {
            $actions['helios_optimize'] = __('Optimize with Eidothea', 'eidothea-image-optimizer');
            $actions['helios_resize_existing'] = __('Resize existing images', 'eidothea-image-optimizer');
            $actions['helios_resolve_legacy'] = __('Keep current originals (preserve legacy backups)', 'eidothea-image-optimizer');
            $actions['helios_restore'] = __('Revert to original', 'eidothea-image-optimizer');
        }

        return $actions;
    }

    /** @param array<int, int|string> $ids */
    public function handle_bulk_actions(string $redirect, string $action, array $ids): string
    {
        if ('helios_resize_existing' === $action && \current_user_can('manage_options')) {
            return Existing_Resize_Admin::url(\count($ids) <= 5 ? \array_map('intval',$ids) : []);
        }
        if (! \in_array($action, ['helios_optimize', 'helios_restore', 'helios_resolve_legacy'], true) || ! \current_user_can('manage_options')) {
            return $redirect;
        }
        $done = 0;
        $queued = 0;
        $failed = 0;
        $deadline = \microtime(true) + self::BULK_SECONDS;
        foreach (\array_map('intval', $ids) as $id) {
            if ('helios_resolve_legacy' === $action) {
                $choice = $this->converter->get_choice($id);
                if ([] !== $choice) {
                    if ($this->converter->choose_original($id, 'current', ['current' => $choice['current']['hash'], 'older' => ($choice['older']['hash'] ?? '')])) {
                        $done++;
                        \wp_schedule_single_event(\time() + 5, Converter::UPLOAD_HOOK, [$id, 0]);
                    } else {
                        $failed++;
                    }
                }
            } elseif ('helios_restore' === $action) {
                if (! $this->converter->has_backup($id) || Existing_Resize::marked($id)) {
                    continue; // Never rewritten, so there is nothing to revert.
                }
                $this->converter->restore_attachment($id) ? $done++ : $failed++;
            } elseif (\microtime(true) > $deadline) {
                \wp_schedule_single_event(\time() + 5, Converter::UPLOAD_HOOK, [$id, 0]);
                $queued++;
            } elseif (\in_array((string) \get_post_mime_type($id), Converter::MIME_TYPES, true)) {
                $this->converter->reoptimize_attachment($id) ? $done++ : $failed++;
            }
        }

        return \add_query_arg(['helios_done' => $done, 'helios_queued' => $queued, 'helios_failed' => $failed], $redirect);
    }

    public function render_notices(): void
    {
        $screen = \function_exists('get_current_screen') ? \get_current_screen() : null;
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- Display-only integers from our own redirect.
        if (! $screen || 'upload' !== $screen->id || ! isset($_GET['helios_done'])) {
            return;
        }
        $failed = isset($_GET['helios_failed']) ? \absint($_GET['helios_failed']) : 0;
        \printf(
            '<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>',
            $failed > 0 ? 'warning' : 'success',
            \esc_html(\sprintf(
                /* translators: 1: finished count, 2: queued count, 3: failed count. */
                __('Eidothea: %1$d done, %2$d queued, %3$d failed.', 'eidothea-image-optimizer'),
                \absint($_GET['helios_done']),
                isset($_GET['helios_queued']) ? \absint($_GET['helios_queued']) : 0,
                $failed
            ))
        );
        // phpcs:enable
    }

    /**
     * Single-host local-filesystem queue lock; released automatically on process exit.
     *
     * @return resource|null
     */
    private function acquire_bulk_lock()
    {
        $uploads = \wp_get_upload_dir();
        $root = realpath((string) ($uploads['basedir'] ?? ''));
        $path = $root ? $root . '/.helios-bulk.lock' : '';
        if (! $root || is_link($path)) {
            return null;
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Local-filesystem-only safety operation; requires native atomic rename, exclusive creation or flock-compatible resource, not remote WP_Filesystem transports.
        $handle = @fopen($path, 'c');
        if (false === $handle) {
            return null;
        }
        if (! flock($handle, LOCK_EX | LOCK_NB)) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Local-filesystem-only safety operation; requires native atomic rename, exclusive creation or flock-compatible resource, not remote WP_Filesystem transports.
            fclose($handle);
            return null;
        }

        return $handle;
    }

    /** @param resource $handle */
    private function release_bulk_lock($handle): void
    {
        flock($handle, LOCK_UN);
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Local-filesystem-only safety operation; requires native atomic rename, exclusive creation or flock-compatible resource, not remote WP_Filesystem transports.
        fclose($handle);
    }

    private function acquire_bulk_request_lock(): void
    {
        $handle = $this->acquire_bulk_lock();
        if (null === $handle) {
            \wp_send_json_error(['message' => __('Another queue request is active. Retry after it finishes.', 'eidothea-image-optimizer'), 'code' => 'busy'], 409);
        }
        \wp_cache_delete(self::BULK_STATE_OPTION, 'options');
        register_shutdown_function(function () use ($handle): void {
            $this->release_bulk_lock($handle);
        });
    }

    private function schedule_background_batch(int $delay, array $state): void
    {
        if (!\wp_next_scheduled(self::BULK_HOOK)) {
            \wp_schedule_single_event(\max(\time() + $delay, Queue_Policy::status()['next'], (int) ($state['memory_until'] ?? 0)), self::BULK_HOOK);
        }
        if (!\wp_next_scheduled(self::BULK_WATCHDOG)) {
            \wp_schedule_single_event(\time() + 300, self::BULK_WATCHDOG);
        }
    }

    private function clear_bulk_schedule(): void
    {
        \wp_clear_scheduled_hook(self::BULK_HOOK);
        \wp_clear_scheduled_hook(self::BULK_WATCHDOG);
    }

    public function check_bulk_schedule(): void
    {
        $state = $this->get_bulk_state();
        if ('running' !== $state['status']) {
            return;
        }

        $next = \wp_next_scheduled(self::BULK_HOOK);
        if (!$next || $next < \time() - 120) {
            $this->run_background_batch();
            return;
        }
        $this->schedule_background_batch(5, $state);
    }

    /** WP-Cron continuation: the queue can finish even when the browser tab is closed. */
    public function run_background_batch(): void
    {
        $handle = $this->acquire_bulk_lock();
        if (null === $handle) {
            $state = $this->get_bulk_state();
            if ('running' === $state['status']) {
                $this->schedule_background_batch(60, $state);
            }
            return;
        }
        try {
            // Read fresh option values after taking the lock; a worker may have finished meanwhile.
            \wp_cache_delete(self::BULK_STATE_OPTION, 'options');
            $state = $this->get_bulk_state();
            if ('running' !== $state['status']) {
                $this->clear_bulk_schedule();
                return;
            }
            // Leave a continuation in place if PHP exits during an encode.
            $this->schedule_background_batch(60, $state);
            $state = $this->converter->run_as_system(function () use ($state): array {
                return $this->process_batch($state);
            });
            \wp_clear_scheduled_hook(self::BULK_HOOK);
            if ('running' === $state['status']) {
                $this->schedule_background_batch(5, $state);
            } else {
                \wp_clear_scheduled_hook(self::BULK_WATCHDOG);
            }
        } finally {
            $this->release_bulk_lock($handle);
        }
    }

    /** Include the last known IDs of pre-upgrade failures without inventing their causes. */
    private static function visible_failure_ids(array $state): array
    {
        $ids = \array_merge(\array_keys(self::bulk_evidence($state)),
            \array_reverse(\array_slice((array) ($state['error_ids'] ?? []), -self::BULK_ERROR_LIMIT)));
        return \array_slice(\array_unique(\array_map('intval', $ids)), 0, self::BULK_ERROR_LIMIT);
    }

    private static function can_retry(int $id, int $user): bool
    {
        $post = \get_post($id);
        return $id > 0 && $post && 'attachment' === $post->post_type && 'inherit' === $post->post_status
            && \in_array($post->post_mime_type, Converter::MIME_TYPES, true)
            && \user_can($user, 'manage_options') && \user_can($user, 'edit_post', $id)
            && !\get_post_meta($id, self::MIGRATION_SKIP_META, true)
            && self::profile_marker($id) !== \get_post_meta($id, Converter::PROFILE_META_KEY, true);
    }

    private static function retry_action(array $state): string
    {
        return 'eidothea_retry_' . ($state['revision'] ?? $state['started_at'] ?? 0)
            . '_' . \implode('_', self::visible_failure_ids($state));
    }

    public function ajax_bulk_retry_selected(): void
    {
        $this->authorize_ajax();
        $this->acquire_bulk_request_lock();
        $state = $this->get_bulk_state();
        $raw = isset($_POST['ids']) && \is_string($_POST['ids']) ? \sanitize_text_field(\wp_unslash($_POST['ids'])) : '';
        $token = isset($_POST['revision']) && \is_string($_POST['revision']) ? \sanitize_key(\wp_unslash($_POST['revision'])) : '';
        $ids = \explode(',', $raw);
        $user = \get_current_user_id();
        $allowed = self::visible_failure_ids($state);
        $valid = 'completed-with-errors' === $state['status'] && !empty($state['errors_total'])
            && \count($ids) <= self::BULK_ERROR_LIMIT && \count($ids) === \count(\array_unique($ids))
            && \wp_verify_nonce($token, self::retry_action($state));
        foreach ($ids as $id) {
            if (!$valid || (string) (int) $id !== $id || !\in_array((int) $id, $allowed, true)
                || !\in_array((int) $id, (array) ($state['error_ids'] ?? []), true)
                || !self::can_retry((int) $id, $user)) {
                \wp_send_json_error(['message' => __('The selection is no longer available. Reload and select failed images again.', 'eidothea-image-optimizer')], 409);
            }
        }
        // Preserve the original counters and unselected failures. Never reopen the library cursor.
        $state['retry_ids'] = \array_map('intval', $ids);
        $state['retry_user'] = $user;
        $state['retry_total'] = \count($ids);
        $state['revision'] = \wp_generate_uuid4();
        $state['status'] = 'running';
        $state['started_at'] = \time();
        \delete_option(self::BULK_PAUSE_OPTION);
        $this->set_bulk_state($state);
        $this->schedule_background_batch(60, $state);
        \wp_send_json_success($this->prepare_bulk_response($state));
    }

    public function ajax_bulk_start(): void
    {
        $this->authorize_ajax();
        $this->acquire_bulk_request_lock();

        $existing = $this->get_bulk_state();
        if (in_array($existing['status'], ['running', 'paused'], true)) {
            \wp_send_json_success($this->prepare_bulk_response($existing));
        }
        $upper = $this->bulk_upper_id();
        $profile = [self::signature(), self::override_marker()];
        $total = $upper > 0 ? $this->count_bulk_candidates($upper, $profile) : 0;
        $state = [
            'status'       => $total === 0 ? 'completed' : 'running',
            'total'        => $total,
            'upper_id'     => $upper,
            'cursor'       => 0,
            'profile'      => $profile,
            'started_at'   => \time(),
            'processed'    => 0,
            'success'      => 0,
            'skipped'      => 0,
            'errors_total' => 0,
            'errors'       => [],
            'updated_at'   => \current_time('mysql'),
        ];
        \delete_option(self::BULK_QUEUE_OPTION);
        \delete_option(self::BULK_PAUSE_OPTION);
        $this->set_bulk_state($state);
        if ('running' === $state['status']) {
            $this->schedule_background_batch(60, $state);
        }
        \wp_send_json_success($this->prepare_bulk_response($state));
    }

    public function ajax_bulk_process(): void
    {
        $this->authorize_ajax();
        $this->acquire_bulk_request_lock();

        $state = $this->get_bulk_state();
        if ('running' === $state['status']) {
            $this->schedule_background_batch(60, $state);
            $state = $this->process_batch($state);
            if ('running' !== $state['status']) {
                $this->clear_bulk_schedule();
            }
        }
        \wp_send_json_success($this->prepare_bulk_response($state));
    }

    /**
     * Caller must hold the bulk lock.
     *
     * @param array<string, mixed> $state
     * @return array<string, mixed>
     */
    private function process_batch(array $state): array
    {
        if ('running' !== $state['status']) {
            return $state;
        }
        $now = \time();
        $gate = Queue_Policy::status($now);
        if (!$gate['allowed']) {
            if (($state['deferred_until'] ?? 0) !== $gate['next'] || ($state['deferred_reason'] ?? '') !== $gate['reason']) {
                $state['deferred_until'] = $gate['next'];
                $state['deferred_reason'] = $gate['reason'];
                $this->set_bulk_state($state);
            }
            return $state;
        }
        if ((int) ($state['memory_until'] ?? 0) > $now) {
            return $state;
        }
        unset($state['deferred_until'], $state['deferred_reason']);
        if (!Queue_Policy::has_bulk_memory()) {
            return $this->defer_bulk_memory($state, $now);
        }

        $size = (int) self::get_option('queue_batch_size');
        $cursorRun = isset($state['upper_id'], $state['profile']);
        $retry = isset($state['retry_ids']);
        if ($retry) {
            $page = \array_slice($state['retry_ids'], 0, $size);
        } elseif ($cursorRun) {
            $page = (array) ($state['page_ids'] ?? []);
            if (!$page) {
                $page = $this->bulk_candidate_page((int) $state['upper_id'], (int) $state['cursor'], $state['profile'], $size);
                $state['page_ids'] = $page;
                $state['last_page'] = \count($page) < $size;
                // Keep the bounded page on disk before encoding. A profile written during
                // an interrupted encode must not hide that item from the queue's checkpoint.
                $this->set_bulk_state($state);
            }
            $page = \array_slice($page, 0, $size);
        } else {
            // Keep the original order and offset of jobs saved by older releases.
            $queue = ($state['queue_ids'] ?? []) ?: (array) \get_option(self::BULK_QUEUE_OPTION, []);
            if (!$queue && $state['processed'] < $state['total']) {
                // Older releases stored the list separately. Do not silently finish if it disappeared.
                $state['status'] = 'paused';
                $this->set_bulk_state($state);
                return $state;
            }
            $page = \array_slice($queue, (int) $state['processed'], $size);
        }
        $deadline = \microtime(true) + (int) self::get_option('queue_batch_seconds');
        foreach ($page as $attachmentId) {
            if (!Queue_Policy::has_bulk_memory()) {
                return $this->defer_bulk_memory($state, \time());
            }

            $attachmentId = (int) $attachmentId;
            if ($retry && !self::can_retry($attachmentId, (int) $state['retry_user'])) {
                \array_shift($state['retry_ids']);
                $this->set_bulk_state($state);
                continue;
            }
            $post = \get_post($attachmentId);
            $removed = !$post || 'attachment' !== $post->post_type || 'inherit' !== $post->post_status
                || !\in_array($post->post_mime_type, Converter::MIME_TYPES, true);
            $result = $removed || $this->converter->optimize_step($attachmentId);
            $outcome = $removed ? 'skipped' : $this->converter->get_last_outcome();
            if ('busy' === $outcome || 'pending' === $outcome) {
                if ('pending' === $outcome) {
                    $this->mark_bulk_progress($state);
                }
                if ($this->pause_requested()) {
                    $state['status'] = 'paused';
                }
                $this->set_bulk_state($state);
                break; // The same attachment resumes at its next uncommitted encoding operation.
            }

            if ($retry) {
                \array_shift($state['retry_ids']);
                --$state['errors_total'];
                unset($state['failures'][$attachmentId]);
                $state['error_ids'] = \array_values(\array_diff($state['error_ids'], [$attachmentId]));
                $state['errors'] = \array_values(\array_filter($state['errors'], static function ($error) use ($attachmentId): bool {
                    return !\preg_match('/#' . $attachmentId . '(?![0-9])/', $error);
                }));
            } else {
                ++$state['processed'];
            }
            if (!$retry && $cursorRun) {
                $state['cursor'] = $attachmentId;
                \array_shift($state['page_ids']);
                $state['total'] = \max($state['processed'], $state['total']);
            }
            Queue_Policy::finished($attachmentId);
            if ($result) {
                ++$state['success'];
                if ('skipped' === $outcome) {
                    ++$state['skipped'];
                }
            } else {
                $state['event_number'] = 1 + (int) ($state['event_number'] ?? $state['errors_total']);
                $state['revision'] = \wp_generate_uuid4();
                ++$state['errors_total'];
                $state['failures'][$attachmentId] = [
                    'number' => $state['event_number'],
                    'size' => \sanitize_key($this->converter->get_processing_size()),
                    'file' => \wp_basename((string) \get_post_meta($attachmentId, '_wp_attached_file', true)),
                    'reason' => $this->converter->get_last_reason(),
                    'time' => \time(),
                ];
                $state['failures'] = \array_slice($state['failures'], -self::BULK_ERROR_LIMIT, null, true);
                $state['error_ids'][] = $attachmentId;
                $state['errors'][] = \trim(sprintf(
                    /* translators: 1: attachment ID, 2: reason. */
                    __('Attachment #%1$d could not be optimized. %2$s', 'eidothea-image-optimizer'),
                    $attachmentId,
                    $this->converter->get_last_reason_label()
                ));
                $state['errors'] = \array_slice($state['errors'], -self::BULK_ERROR_LIMIT);
            }
            $this->mark_bulk_progress($state);
            // A full disk affects every image: stop and tell the owner instead of failing thousands.
            $paused = $this->pause_requested() || (!$result && \in_array($this->converter->get_last_reason(), ['disk', 'worker_unavailable', 'budget'], true));
            if ($paused) {
                $state['status'] = 'paused';
            }
            $this->set_bulk_state($state);
            if ($paused || !Queue_Policy::status()['allowed'] || \microtime(true) >= $deadline) {
                break;
            }
        }

        $exhausted = $retry ? empty($state['retry_ids']) && 'running' === $state['status'] : ($cursorRun
            ? empty($state['page_ids']) && !empty($state['last_page']) && 'running' === $state['status']
            : $state['processed'] >= $state['total']);
        if ($exhausted) {
            // Removals and images updated outside the run may reduce the final plan.
            $state['total'] = $state['processed'];
            $state['status'] = 0 === (int) $state['errors_total'] ? 'completed' : 'completed-with-errors';
            unset($state['retry_ids'], $state['retry_total'], $state['retry_user'], $state['queue_ids'], $state['page_ids'], $state['last_page']);
            $this->set_bulk_state($state);
            \delete_option(self::BULK_QUEUE_OPTION);
            if ((int) $state['success'] > (int) $state['skipped']) {
                Page_Cache::request_purge();
            }
        }

        return $state;
    }

    private function mark_bulk_progress(array &$state): void
    {
        $state['last_progress_at'] = \time();
        $state['updated_at'] = \current_time('mysql');
        unset($state['memory_until'], $state['memory_attempts']);
    }

    private function defer_bulk_memory(array $state, int $now): array
    {
        $attempt = \min(5, 1 + (int) ($state['memory_attempts'] ?? 0));
        $state['memory_attempts'] = $attempt;
        $state['memory_until'] = $now + \min(300, 30 * (2 ** ($attempt - 1)));
        $this->set_bulk_state($state);
        return $state;
    }

    private function pause_requested(): bool
    {
        // Written by another request while this one runs: bypass the request-level cache.
        \wp_cache_delete(self::BULK_PAUSE_OPTION, 'options');
        \wp_cache_delete('notoptions', 'options');
        if (! \get_option(self::BULK_PAUSE_OPTION, false)) {
            return false;
        }
        \delete_option(self::BULK_PAUSE_OPTION);

        return true;
    }

    public function ajax_bulk_pause(): void
    {
        $this->authorize_ajax();
        $handle = $this->acquire_bulk_lock();
        if (null === $handle) {
            // A batch is running: it stops after the current image.
            \update_option(self::BULK_PAUSE_OPTION, 1, false);
            $state = \array_merge($this->get_bulk_state(), ['status' => 'paused']);
            \wp_send_json_success($this->prepare_bulk_response($state));
        }

        $state = $this->get_bulk_state();
        if ('running' === $state['status']) {
            $state['status'] = 'paused';
            $state['updated_at'] = \current_time('mysql');
            $this->set_bulk_state($state);
        }
        $this->clear_bulk_schedule();
        $this->release_bulk_lock($handle);

        \wp_send_json_success($this->prepare_bulk_response($state));
    }

    public function ajax_bulk_resume(): void
    {
        $this->authorize_ajax();
        $this->acquire_bulk_request_lock();
        \delete_option(self::BULK_PAUSE_OPTION);

        $state = $this->get_bulk_state();
        if (\in_array((string) $state['status'], ['paused', 'idle', 'error'], true)) {
            $state['status'] = !isset($state['upper_id']) && (int) $state['processed'] >= (int) $state['total'] ? 'completed' : 'running';
            $state['updated_at'] = \current_time('mysql');
            $this->set_bulk_state($state);
        }
        if ('running' === $state['status']) {
            $this->schedule_background_batch(60, $state);
        }

        \wp_send_json_success($this->prepare_bulk_response($state));
    }

    public function ajax_bulk_status(): void
    {
        $this->authorize_ajax();

        \wp_send_json_success($this->prepare_bulk_response($this->get_bulk_state()));
    }

    public function ajax_bulk_metrics(): void
    {
        $this->authorize_ajax();
        $state = $this->get_bulk_state();
        if ('completed-with-errors' === $state['status']) {
            $handle = $this->acquire_bulk_lock();
            if (null !== $handle) {
                try {
                    \wp_cache_delete(self::BULK_STATE_OPTION, 'options');
                    $state = $this->reconcile_finished_bulk_errors($this->get_bulk_state());
                } finally {
                    $this->release_bulk_lock($handle);
                }
            }
        }
        $counts = $this->get_media_counts();
        \wp_send_json_success($this->prepare_bulk_response($state, $counts) + [
            'counts' => $this->format_dashboard_counts($counts),
            'attentionHtml' => $this->render_attention($counts, (string) $state['status']),
        ]);
    }

    public function ajax_optimize_attachment(): void
    {
        $this->authorize_ajax();

        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- authorize_ajax validates the named nonce and manage_options before this read.
        $attachmentId = isset($_POST['attachment_id']) ? (int) $_POST['attachment_id'] : 0;

        if (! $attachmentId) {
            \wp_send_json_error(['message' => __('Missing attachment id.', 'eidothea-image-optimizer')], 400);
        }

        $success = $this->converter->reoptimize_attachment($attachmentId);

        if (! $success) {
            $reason = $this->converter->get_last_reason_label();
            // Thumbnails may have succeeded, so the page must not keep showing the old state.
            \wp_send_json_error(
                [
                    'message'    => '' !== $reason ? $reason : __('Eidothea could not optimize this attachment.', 'eidothea-image-optimizer'),
                    'metricHtml' => $this->converter->get_media_metric_markup($attachmentId),
                    'panelHtml'  => $this->render_attachment_panel($attachmentId),
                ],
                500
            );
        }

        \wp_send_json_success(
            [
                'attachmentId' => $attachmentId,
                'metricHtml'   => $this->converter->get_media_metric_markup($attachmentId),
                'panelHtml'    => $this->render_attachment_panel($attachmentId),
                'report'       => $this->converter->get_attachment_report($attachmentId),
                'counts'       => $this->format_dashboard_counts($this->get_media_counts()),
            ]
        );
    }

    public function ajax_image_comparison(): void
    {
        \check_ajax_referer('helios-admin', 'nonce');
        $id = isset($_POST['attachment_id']) ? \absint($_POST['attachment_id']) : 0;
        if (! $id || 'attachment' !== \get_post_type($id) || ! \current_user_can('edit_post', $id)) {
            \wp_send_json_error(['message' => __('You cannot edit this image.', 'eidothea-image-optimizer')], 403);
        }
        $items = $this->converter->get_comparison($id);
        foreach ($items as &$item) {
            $item['description'] = \size_format($item['bytes'], 1) . ' · ' . $item['width'] . ' × ' . $item['height'];
        }
        unset($item);
        \wp_send_json_success(['items' => $items, 'unavailable' => __('Unavailable or too large to preview', 'eidothea-image-optimizer')]);
    }

    public function ajax_quality_sample(): void
    {
        \check_ajax_referer('helios-admin', 'nonce');
        $id = isset($_POST['attachment_id']) ? \absint($_POST['attachment_id']) : 0;
        if (! $id || 'attachment' !== \get_post_type($id) || ! \current_user_can('edit_post', $id)) {
            \wp_send_json_error(['message' => __('You cannot edit this image.', 'eidothea-image-optimizer')], 403);
        }
        $sample = $this->converter->quality_sample($id, [
            'lossless' => self::PRESETS['lossless'] + ['preset' => 'lossless', 'lossless' => true],
            'balanced' => self::PRESETS['balanced'] + ['preset' => 'balanced', 'lossless' => false],
        ]);
        if (! $sample) {
            \wp_send_json_error(['message' => __('A safe preview is unavailable. Try again when the image is idle, or choose quality manually.', 'eidothea-image-optimizer')], 409);
        }
        $reasons = [
            'alpha' => __('The sample has transparency. Start with Lossless to protect edges.', 'eidothea-image-optimizer'),
            'graphic' => __('The sample has flat areas or sharp edges. Start with Lossless for text and graphics.', 'eidothea-image-optimizer'),
            'photo' => __('The sample looks like a continuous-tone photo. Try Balanced and review fine detail.', 'eidothea-image-optimizer'),
            'uncertain' => __('The sample is inconclusive. Start with Lossless and review it before choosing.', 'eidothea-image-optimizer'),
        ];
        \wp_send_json_success($sample + ['reason' => $reasons[$sample['trait']] ?? $reasons['uncertain']]);
    }

    public function ajax_save_image_quality(): void
    {
        \check_ajax_referer('helios-admin', 'nonce');
        $id = isset($_POST['attachment_id']) ? \absint($_POST['attachment_id']) : 0;
        if (! $id || 'attachment' !== \get_post_type($id) || ! \current_user_can('edit_post', $id)) {
            \wp_send_json_error(['message' => __('You cannot edit this image.', 'eidothea-image-optimizer')], 403);
        }
        $quality = self::parse_image_quality([
            'preset' => isset($_POST['preset']) ? \sanitize_key(\wp_unslash($_POST['preset'])) : '',
            'jpeg' => isset($_POST['jpeg']) ? \sanitize_text_field(\wp_unslash($_POST['jpeg'])) : '',
            'webp' => isset($_POST['webp']) ? \sanitize_text_field(\wp_unslash($_POST['webp'])) : '',
            'avif' => isset($_POST['avif']) ? \sanitize_text_field(\wp_unslash($_POST['avif'])) : '',
        ]);
        if (null === $quality) {
            \wp_send_json_error(['message' => __('Choose a preset or enter quality values within the displayed ranges.', 'eidothea-image-optimizer')], 400);
        }
        if (! $this->converter->save_image_quality($id, $quality)) {
            \wp_send_json_error(['message' => __('Image quality could not be saved. Check for pending media work and try again.', 'eidothea-image-optimizer')], 409);
        }
        \wp_send_json_success(['message' => __('Image quality saved. Optimize this image to apply it.', 'eidothea-image-optimizer')]);
    }

    /** The owner compared both files and settled which one is the original. */
    public function ajax_choose_original(): void
    {
        $this->authorize_ajax();
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- authorize_ajax validates the nonce and manage_options.
        $id = isset($_POST['attachment_id']) ? (int) $_POST['attachment_id'] : 0;
        $value = static function (string $key): string {
            return isset($_POST[$key]) && \is_string($_POST[$key]) ? \sanitize_key(\wp_unslash($_POST[$key])) : '';
        };
        // phpcs:enable
        $done = $this->converter->choose_original($id, $value('keep'), ['current' => $value('current'), 'older' => $value('older')]);
        if ($done) {
            $this->converter->reoptimize_attachment($id);
        }
        $reason = $this->converter->get_last_reason_label();
        $data = [
            'attachmentId' => $id,
            'metricHtml'   => $this->converter->get_media_metric_markup($id),
            'panelHtml'    => $this->render_attachment_panel($id),
        ];
        // The choice itself is what was asked for; the panel tells how optimizing went.
        $done
            ? \wp_send_json_success($data)
            : \wp_send_json_error($data + ['message' => '' !== $reason ? $reason : __('Eidothea could not optimize this attachment.', 'eidothea-image-optimizer')], 409);
    }

    private function render_choice(int $attachmentId): string
    {
        $choice = $this->converter->get_choice($attachmentId);
        if ([] === $choice) {
            return '';
        }
        $facts = static function (array $side): string {
            return sprintf('%1$s × %2$s · %3$s · %4$s', \number_format_i18n($side['width']), \number_format_i18n($side['height']), (string) \size_format($side['bytes'], 1), (string) \wp_date((string) \get_option('date_format'), $side['time']));
        };
        $button = static function (string $keep, string $label) use ($attachmentId, $choice): string {
            return sprintf(
                '<button type="button" class="button button-secondary" data-helios-choose="%1$s" data-attachment-id="%2$d" data-current="%3$s" data-older="%4$s">%5$s</button>',
                \esc_attr($keep),
                $attachmentId,
                \esc_attr((string) $choice['current']['hash']),
                \esc_attr((string) ($choice['older']['hash'] ?? '')),
                \esc_html($label)
            );
        };
        $figure = static function (string $title, string $url, array $side, string $action) use ($facts): string {
            return sprintf('<figure><img src="%1$s" alt="" loading="lazy" /><figcaption><strong>%2$s</strong><span>%3$s</span></figcaption>%4$s</figure>', \esc_url($url), \esc_html($title), \esc_html($facts($side)), $action);
        };
        $title = __('Which image is the correct one?', 'eidothea-image-optimizer');
        $hint = __('Choose one and Eidothea optimizes it right away.', 'eidothea-image-optimizer');
        $html = '';
        if (isset($choice['older'])) {
            $url = \add_query_arg('helios', \substr((string) $choice['current']['hash'], 0, 8), (string) \wp_get_attachment_url($attachmentId));
            $html .= '<div class="helios-choose__pair">'
                . $figure(__('Current image', 'eidothea-image-optimizer'), $url, $choice['current'], $button('current', __('Keep and optimize', 'eidothea-image-optimizer')))
                . $figure(__('Older file', 'eidothea-image-optimizer'), Backup_Access::image_url($attachmentId, true), $choice['older'], empty($choice['interchangeable']) ? '<p>' . \esc_html(Converter::reason_label('choice_shape')) . '</p>' : $button('older', __('Use and optimize', 'eidothea-image-optimizer')))
                . '</div>';
        } else {
            $title = __('Some thumbnails have an older file', 'eidothea-image-optimizer');
            $hint = __('The thumbnails in use are kept.', 'eidothea-image-optimizer');
            $html .= '<p>' . $button('current', __('Keep thumbnails and optimize', 'eidothea-image-optimizer')) . '</p>';
        }

        return '<div class="helios-choose" role="group" aria-label="' . \esc_attr($title) . '"><p class="helios-media-note">' . \esc_html(Converter::reason_label('backup_unknown')) . '</p><p class="helios-choose__title">' . \esc_html($title) . '</p><p>' . \esc_html($hint) . '</p>' . $html . '<p>' . \esc_html__('Nothing is deleted. The other file is kept in the same folder under another name.', 'eidothea-image-optimizer') . '</p></div>';
    }

    /** Deletes one page of old backups per request; the browser continues until nothing is left. */
    public function ajax_prune(): void
    {
        $this->authorize_ajax();
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- authorize_ajax validates the nonce and manage_options.
        $days = isset($_POST['days']) && \is_string($_POST['days']) ? \trim(\sanitize_text_field(\wp_unslash($_POST['days']))) : '';
        $after = isset($_POST['after']) ? \max(0, (int) $_POST['after']) : 0;
        // phpcs:enable
        // An empty or partial value must never be read as zero, which means every backup.
        if (! \ctype_digit($days) || (int) $days > 3650) {
            \wp_send_json_error(['message' => __('Enter a number of days between 0 and 3650.', 'eidothea-image-optimizer')], 400);
        }
        $days = (int) $days;
        $ids = $this->find_backup_ids($after, 20);
        $freed = 0;
        foreach ($ids as $id) {
            $freed += $this->converter->prune_backups($id, $days * DAY_IN_SECONDS, false);
        }
        $response = ['after' => [] === $ids ? 0 : (int) \end($ids), 'done' => [] === $ids, 'freed' => $freed];
        if ([] === $ids) {
            $response['backupText'] = $this->get_backup_text((int) $this->get_media_counts()['backup_total']);
        }
        \wp_send_json_success($response);
    }

    /** Saving unchanged settings triggers nothing in WordPress, so the check has its own request. */
    public function ajax_check_access(): void
    {
        $this->authorize_ajax();
        (new Delivery())->sync_rewrite_rules();
        \ob_start();
        $this->render_backup_access();
        \wp_send_json_success(['html' => (string) \ob_get_clean()]);
    }

    private function get_backup_text(int $bytes): string
    {
        /* translators: %s: total size of backups. */
        return sprintf(__('Backups use about %s. They are what makes exact restore possible.', 'eidothea-image-optimizer'), $this->format_bytes($bytes));
    }

    private function format_bytes(int $bytes): string
    {
        return $bytes > 0 ? (string) \size_format($bytes, 1) : '0 B';
    }

    /** @return array<int, int> */
    public function find_backup_ids(int $after, int $limit): array
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Keyset pagination over live data.
        return \array_map('intval', $wpdb->get_col($wpdb->prepare("SELECT DISTINCT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND post_id > %d ORDER BY post_id ASC LIMIT %d", Converter::BACKUP_META_KEY, $after, $limit)));
    }

    public function ajax_restore_attachment(): void
    {
        $this->authorize_ajax();

        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- authorize_ajax validates the named nonce and manage_options before this read.
        $attachmentId = isset($_POST['attachment_id']) ? (int) $_POST['attachment_id'] : 0;

        if (! $attachmentId) {
            \wp_send_json_error(['message' => __('Missing attachment id.', 'eidothea-image-optimizer')], 400);
        }

        $success = $this->converter->restore_attachment($attachmentId);

        if (! $success) {
            \wp_send_json_error(['message' => __('Eidothea could not restore the original image.', 'eidothea-image-optimizer')], 500);
        }

        \wp_send_json_success(
            [
                'attachmentId' => $attachmentId,
                'metricHtml'   => $this->converter->get_media_metric_markup($attachmentId),
                'panelHtml'    => $this->render_attachment_panel($attachmentId),
                'counts'       => $this->format_dashboard_counts($this->get_media_counts()),
            ]
        );
    }

    /**
     * Aggregated in SQL so the dashboard stays fast on libraries of any size.
     *
     * @return array<string, int|float>
     */
    public function get_media_counts(): array
    {
        global $wpdb;

        $harmless = \implode(', ', \array_fill(0, \count(self::harmless_reasons()), '%s'));
        // phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders -- Fixed fragments with placeholders; live aggregate totals.
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT COUNT(DISTINCT p.ID) AS total, COUNT(DISTINCT o.post_id) AS optimized,
                COUNT(DISTINCT CASE WHEN s.post_id IS NULL THEN c.post_id END) AS current_count,
                COUNT(DISTINCT s.post_id) AS migration_skipped,
                COUNT(DISTINCT CASE WHEN s.post_id IS NULL AND c.post_id IS NULL AND e.post_id IS NULL THEN o.post_id END) AS outdated,
                COUNT(DISTINCT CASE WHEN s.post_id IS NULL AND c.post_id IS NULL THEN e.post_id END) AS attention
            FROM {$wpdb->posts} p
            LEFT JOIN {$wpdb->postmeta} o ON o.post_id = p.ID AND o.meta_key = %s
            LEFT JOIN {$wpdb->postmeta} q ON q.post_id = p.ID AND q.meta_key = %s
            LEFT JOIN {$wpdb->postmeta} c ON c.post_id = p.ID AND c.meta_key = %s AND c.meta_value = (CASE WHEN q.post_id IS NULL THEN %s ELSE %s END)
            LEFT JOIN {$wpdb->postmeta} e ON e.post_id = p.ID AND e.meta_key = %s AND e.meta_value NOT IN ({$harmless})
            LEFT JOIN {$wpdb->postmeta} s ON s.post_id = p.ID AND s.meta_key = %s AND s.meta_value = '1'
            WHERE p.post_type = 'attachment' AND p.post_status = 'inherit' AND p.post_mime_type IN (%s, %s, %s, %s)",
            \array_merge([Converter::OPTIMIZED_AT_META_KEY, self::QUALITY_META, Converter::PROFILE_META_KEY, self::signature(), self::override_marker(), Converter::ERROR_META_KEY], self::harmless_reasons(), [self::MIGRATION_SKIP_META], Converter::MIME_TYPES)
        ), ARRAY_A);
        $sums = $wpdb->get_row($wpdb->prepare(
            "SELECT SUM(CASE WHEN meta_key = %s THEN meta_value + 0 ELSE 0 END) AS saved, SUM(CASE WHEN meta_key = %s THEN meta_value + 0 ELSE 0 END) AS source, SUM(CASE WHEN meta_key = %s THEN meta_value + 0 ELSE 0 END) AS backups FROM {$wpdb->postmeta} WHERE meta_key IN (%s, %s, %s)",
            Converter::SAVED_BYTES_META_KEY,
            Converter::SOURCE_BYTES_META_KEY,
            Converter::BACKUP_BYTES_META_KEY,
            Converter::SAVED_BYTES_META_KEY,
            Converter::SOURCE_BYTES_META_KEY,
            Converter::BACKUP_BYTES_META_KEY
        ), ARRAY_A);
        // phpcs:enable
        $saved = (int) ($sums['saved'] ?? 0);
        $source = (int) ($sums['source'] ?? 0);

        return [
            'total'                 => (int) ($row['total'] ?? 0),
            'optimized'             => (int) ($row['optimized'] ?? 0),
            'migration_skipped'     => (int) ($row['migration_skipped'] ?? 0),
            'pending'               => \max(0, (int) ($row['total'] ?? 0) - (int) ($row['current_count'] ?? 0) - (int) ($row['migration_skipped'] ?? 0)),
            'attention'             => (int) ($row['attention'] ?? 0),
            'outdated'              => (int) ($row['outdated'] ?? 0),
            'source_total'          => $source,
            'saved_total'           => $saved,
            'backup_total'          => (int) ($sums['backups'] ?? 0),
            'average_saved_percent' => $source > 0 ? \round($saved / $source * 100, 1) : 0,
        ];
    }

    /**
     * Images Helios leaves alone on purpose. They are processed again without needing the owner.
     *
     * @return array<int, string>
     */
    private static function harmless_reasons(): array
    {
        return \array_merge(Converter::SKIP_REASONS, ['excluded', '']);
    }

    /** @param array<string, int|float> $counts */
    private function render_attention(array $counts, string $status): string
    {
        global $wpdb;

        $total = (int) ($counts['attention'] ?? 0);
        if (0 === $total || 'running' === $status) {
            return '';
        }
        $harmless = \implode(', ', \array_fill(0, \count(self::harmless_reasons()), '%s'));
        // phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders -- Fixed fragments with placeholders; live state.
        $rows = (array) $wpdb->get_results($wpdb->prepare(
            "SELECT DISTINCT p.ID AS id, e.meta_value AS reason FROM {$wpdb->posts} p
            INNER JOIN {$wpdb->postmeta} e ON e.post_id = p.ID AND e.meta_key = %s AND e.meta_value NOT IN ({$harmless})
            LEFT JOIN {$wpdb->postmeta} q ON q.post_id = p.ID AND q.meta_key = %s
            LEFT JOIN {$wpdb->postmeta} c ON c.post_id = p.ID AND c.meta_key = %s AND c.meta_value = (CASE WHEN q.post_id IS NULL THEN %s ELSE %s END)
            LEFT JOIN {$wpdb->postmeta} s ON s.post_id = p.ID AND s.meta_key = %s AND s.meta_value = '1'
            WHERE p.post_type = 'attachment' AND p.post_status = 'inherit' AND p.post_mime_type IN (%s, %s, %s, %s) AND c.post_id IS NULL AND s.post_id IS NULL ORDER BY p.ID DESC LIMIT %d",
            \array_merge([Converter::ERROR_META_KEY], self::harmless_reasons(), [self::QUALITY_META, Converter::PROFILE_META_KEY, self::signature(), self::override_marker(), self::MIGRATION_SKIP_META], Converter::MIME_TYPES, [self::ATTENTION_LIMIT])
        ), ARRAY_A);
        // phpcs:enable
        // One explanation per cause: six images with one problem are one problem.
        $groups = [];
        foreach ($rows as $row) {
            $groups[(string) $row['reason']][] = (int) $row['id'];
        }
        \ob_start();
        ?>
        <div class="helios-card helios-attention">
            <div class="helios-attention__head">
                <?php /* translators: %s: number of images. */ ?>
                <h2><?php echo \esc_html(sprintf(_n('%s image needs attention', '%s images need attention', $total, 'eidothea-image-optimizer'), \number_format_i18n($total))); ?></h2>
                <button type="button" class="button button-secondary" data-helios-bulk-retry><?php \esc_html_e('Start bulk optimization', 'eidothea-image-optimizer'); ?></button>
            </div>
            <?php foreach ($groups as $reason => $ids) : ?>
                <p><?php echo \esc_html(Converter::reason_label($reason) ?: __('Eidothea could not optimize these images.', 'eidothea-image-optimizer')); ?></p>
                <?php if ('backup_unknown' === $reason) : ?>
                    <p><?php \esc_html_e('Open an image, compare the files, then choose which to keep. Neither file is deleted.', 'eidothea-image-optimizer'); ?></p>
                <?php endif; ?>
                <ul>
                    <?php foreach ($ids as $id) : ?>
                        <li>
                            <a href="<?php echo \esc_url(\admin_url('post.php?post=' . $id . '&action=edit')); ?>">
                                <?php echo \wp_get_attachment_image($id, [48, 48], false, ['alt' => '', 'loading' => 'lazy']); ?>
                                <span><?php echo \esc_html(\wp_basename((string) \get_attached_file($id)) ?: '#' . $id); ?></span>
                            </a>
                            <a class="button button-secondary" href="<?php echo \esc_url(Replacement::url($id)); ?>"><?php \esc_html_e('Replace image', 'eidothea-image-optimizer'); ?></a>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endforeach; ?>
            <?php if ($total > \count($rows)) : ?>
                <?php /* translators: %s: number of images not listed. */ ?>
                <p><?php echo \esc_html(sprintf(__('And %s more.', 'eidothea-image-optimizer'), \number_format_i18n($total - \count($rows)))); ?></p>
            <?php endif; ?>
        </div>
        <?php
        return (string) \ob_get_clean();
    }

    /**
     * Images that are new, failed earlier or were processed with other settings.
     *
     * @return array<int, int>
     */
    public function find_attachment_ids(bool $all, bool $respect_migration_skip = true): array
    {
        global $wpdb;

        // phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders -- Fixed fragments with placeholders; the queue needs live data.
        $ids = $wpdb->get_col($wpdb->prepare(
            "SELECT DISTINCT p.ID FROM {$wpdb->posts} p
            LEFT JOIN {$wpdb->postmeta} q ON q.post_id = p.ID AND q.meta_key = %s
            LEFT JOIN {$wpdb->postmeta} c ON c.post_id = p.ID AND c.meta_key = %s AND c.meta_value = (CASE WHEN q.post_id IS NULL THEN %s ELSE %s END)
            LEFT JOIN {$wpdb->postmeta} s ON s.post_id = p.ID AND s.meta_key = %s AND s.meta_value = '1'
            WHERE p.post_type = 'attachment' AND p.post_status = 'inherit' AND p.post_mime_type IN (%s, %s, %s, %s)
              AND (c.post_id IS NULL OR 1 = %d) AND (s.post_id IS NULL OR 0 = %d) ORDER BY p.ID DESC",
            \array_merge([self::QUALITY_META, Converter::PROFILE_META_KEY, self::signature(), self::override_marker(), self::MIGRATION_SKIP_META], Converter::MIME_TYPES, [$all ? 1 : 0, $respect_migration_skip ? 1 : 0])
        ));
        // phpcs:enable

        return \array_map('intval', $ids);
    }

    private function bulk_upper_id(): int
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Capture the upper ID once for this site's bulk run.
        return (int) $wpdb->get_var("SELECT MAX(ID) FROM {$wpdb->posts}");
    }

    private function count_bulk_candidates(int $upper, array $profile): int
    {
        global $wpdb;
        [$jpeg, $png, $webp, $gif] = Converter::MIME_TYPES;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Live snapshot count, only when starting the queue.
        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->posts} p
            WHERE p.post_type = 'attachment' AND p.post_status = 'inherit' AND p.post_mime_type IN (%s, %s, %s, %s)
            AND p.ID <= %d
            AND NOT EXISTS (SELECT 1 FROM {$wpdb->postmeta} s WHERE s.post_id = p.ID AND s.meta_key = %s AND s.meta_value = '1')
            AND NOT EXISTS (SELECT 1 FROM {$wpdb->postmeta} c WHERE c.post_id = p.ID AND c.meta_key = %s
                AND c.meta_value = CASE WHEN EXISTS (SELECT 1 FROM {$wpdb->postmeta} q WHERE q.post_id = p.ID AND q.meta_key = %s)
                    THEN %s ELSE %s END)",
            $jpeg, $png, $webp, $gif, $upper, self::MIGRATION_SKIP_META, Converter::PROFILE_META_KEY, self::QUALITY_META, $profile[1], $profile[0]
        ));
    }

    private function bulk_candidate_page(int $upper, int $cursor, array $profile, int $limit): array
    {
        global $wpdb;
        [$jpeg, $png, $webp, $gif] = Converter::MIME_TYPES;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Live, bounded ID page under the queue lock.
        $ids = $wpdb->get_col($wpdb->prepare(
            "SELECT p.ID FROM {$wpdb->posts} p
            WHERE p.post_type = 'attachment' AND p.post_status = 'inherit' AND p.post_mime_type IN (%s, %s, %s, %s)
            AND p.ID <= %d AND (%d = 0 OR p.ID < %d)
            AND NOT EXISTS (SELECT 1 FROM {$wpdb->postmeta} s WHERE s.post_id = p.ID AND s.meta_key = %s AND s.meta_value = '1')
            AND NOT EXISTS (SELECT 1 FROM {$wpdb->postmeta} c WHERE c.post_id = p.ID AND c.meta_key = %s
                AND c.meta_value = CASE WHEN EXISTS (SELECT 1 FROM {$wpdb->postmeta} q WHERE q.post_id = p.ID AND q.meta_key = %s)
                    THEN %s ELSE %s END)
            ORDER BY p.ID DESC LIMIT %d",
            $jpeg, $png, $webp, $gif, $upper, $cursor, $cursor, self::MIGRATION_SKIP_META, Converter::PROFILE_META_KEY, self::QUALITY_META, $profile[1], $profile[0], $limit
        ));
        return \array_map('intval', $ids);
    }

    private function authorize_ajax(): void
    {
        if (! \current_user_can('manage_options')) {
            \wp_send_json_error(['message' => __('You do not have permission to manage Eidothea.', 'eidothea-image-optimizer')], 403);
        }

        \check_ajax_referer('helios-admin', 'nonce');
    }

    /**
     * @return array<string, mixed>
     */
    private function get_bulk_state(): array
    {
        return \wp_parse_args(
            self::stored_bulk_state(),
            [
                'status'       => 'idle',
                'total'        => 0,
                'processed'    => 0,
                'success'      => 0,
                'skipped'      => 0,
                'errors_total' => 0,
                'queue_ids'    => [],
                'errors'       => [],
                'error_ids'    => [],
                'updated_at'   => '',
            ]
        );
    }

    private function reconcile_finished_bulk_errors(array $state): array
    {
        if ('completed-with-errors' === $state['status'] && !empty($state['errors_total']) && \function_exists('get_post_meta')) {
            $before = $state;
            $ids = (array) ($state['error_ids'] ?? []);
            foreach ((array) ($state['errors'] ?? []) as $error) {
                if (\preg_match('/#([0-9]+)/', $error, $match)) {
                    $ids[] = (int) $match[1];
                }
            }
            $remaining = [];
            foreach (\array_unique($ids) as $id) {
                if ('' === (string) \get_post_meta((int) $id, Converter::ERROR_META_KEY, true)
                    && self::profile_marker((int) $id) === \get_post_meta((int) $id, Converter::PROFILE_META_KEY, true)) {
                    $state['errors_total'] = \max(0, $state['errors_total'] - 1);
                    unset($state['failures'][$id]);
                    $state['success']++;
                    $state['errors'] = \array_values(\array_filter((array) $state['errors'], static function ($error) use ($id): bool {
                        return !\preg_match('/#' . (int) $id . '(?![0-9])/', $error);
                    }));
                } else {
                    $remaining[] = (int) $id;
                }
            }
            $state['error_ids'] = $remaining;
            if (0 === $state['errors_total'] && 'completed-with-errors' === ($state['status'] ?? '')) {
                $state['status'] = 'completed';
            }
            if ($state !== $before) {
                $this->set_bulk_state($state);
            }
        }
        return $state;
    }

    /**
     * @param array<string, mixed> $state
     */
    private function set_bulk_state(array $state): void
    {
        \update_option(self::BULK_STATE_OPTION, $state, false);
    }

    /** Newest first. Never send attachment IDs, filenames or raw messages to support. */
    public static function bulk_evidence(array $state): array
    {
        $rows = [];
        if (empty($state['errors_total'])) {
            return [];
        }
        foreach (\array_slice((array) ($state['failures'] ?? []), -self::BULK_ERROR_LIMIT, null, true) as $id => $event) {
            if (!\is_array($event) || (int) $id < 1) {
                continue;
            }
            $reason = $event['reason'] ?? '';
            $rows[$id] = [
                'bulk_event' => (int) ($event['number'] ?? 0),
                'action' => 'optimize',
                'outcome' => 'failed',
                'reason' => \is_string($reason) && Converter::reason_label($reason) ? $reason : 'unknown',
                'time' => (int) ($event['time'] ?? 0),
            ];
        }
        return \array_reverse($rows, true);
    }

    private static function failure_html(array $state): string
    {
        $rows = self::bulk_evidence($state);
        if (empty($state['errors_total'])) {
            return '';
        }
        $html = '';
        $selectable = false;
        foreach (self::visible_failure_ids($state) as $id) {
            if (!\current_user_can('edit_post', $id)) {
                continue;
            }
            $row = $rows[$id] ?? null;
            $name = '#' . (int) $id . ' ' . (string) ($state['failures'][$id]['file'] ?? \wp_basename((string) \get_post_meta($id, '_wp_attached_file', true)));
            $size = (string) ($state['failures'][$id]['size'] ?? '');
            $url = \get_edit_post_link((int) $id, 'raw');
            $reason = $row ? Converter::reason_label($row['reason']) : '';
            $html .= '<p>';
            if ('completed-with-errors' === $state['status'] && self::can_retry($id, \get_current_user_id())) {
                $selectable = true;
                $html .= '<label><input type="checkbox" data-helios-retry-id value="' . (int) $id . '"> '
                    . \esc_html__('Retry image', 'eidothea-image-optimizer') . ' #' . (int) $id . '</label> · ';
            }
            $html .= '<strong>' . ($url ? '<a href="' . \esc_url($url) . '">' . \esc_html($name) . '</a>' : \esc_html($name))
                . '</strong><br>' . ($row ? \esc_html__('Bulk optimization', 'eidothea-image-optimizer') . ' #' . $row['bulk_event']
                . ('' !== $size ? ' · ' . \esc_html($size) : '')
                . ' · ' . \esc_html(\wp_date('Y-m-d H:i:s T', $row['time'])) . '<br>' : '')
                . \esc_html($reason ?: __('No reason was recorded.', 'eidothea-image-optimizer')) . '</p>';
        }
        if ($selectable) {
            $html .= '<button type="button" class="button button-secondary" disabled data-helios-retry-selected="'
                . \esc_attr(\wp_create_nonce(self::retry_action($state))) . '">'
                . \esc_html__('Retry selected images', 'eidothea-image-optimizer') . '</button>';
        }
        $missing = (int) ($state['errors_total'] ?? 0) - \count($rows);
        if ($missing > 0) {
            /* translators: %d: number of failures without retained details. */
            $html .= '<p>' . \esc_html(\sprintf(__('Failures without details: %d. Only the last eight are kept. Older versions did not record these details.', 'eidothea-image-optimizer'), $missing)) . '</p>';
        }
        return $html;
    }

    /** Read the last saved queue state without reconciling errors or updating it. */
    public static function stored_bulk_state(): array
    {
        $state = \get_option(self::BULK_STATE_OPTION, []);
        return \is_array($state) ? $state : [];
    }

    /**
     * @param array<string, mixed> $state
     * @return array<string, mixed>
     */
    private function prepare_bulk_response(array $state, ?array $counts = null): array
    {
        $now = \time();
        $status = (string) $state['status'];
        $gate = Queue_Policy::status($now);
        $scheduled = (int) \wp_next_scheduled(self::BULK_HOOK);
        $next = 0;
        $phase = $status;
        $summary = null;
        if ('running' === $status) {
            $next = \max($now, $gate['next'], (int) ($state['memory_until'] ?? 0));
            $phase = 'processing';
            if ($next > $now && $next === (int) ($state['memory_until'] ?? 0)) {
                $phase = 'memory_wait';
                /* translators: %s: next attempt in site-local time. */
                $summary = \sprintf(__('Server memory is low. Eidothea will try again at %s (site time).', 'eidothea-image-optimizer'), \wp_date('Y-m-d H:i:s', $next));
            } elseif (!$gate['allowed']) {
                $phase = 'scheduled_wait';
            } elseif ((!$scheduled && $now - (int) ($state['started_at'] ?? 0) > 120) || ($scheduled && $scheduled < $now - 120)) {
                $phase = 'cron_delayed';
                $summary = __('WordPress background processing is late. Keep this page open to continue the queue.', 'eidothea-image-optimizer');
            }
        }

        return [
            'status'          => $status,
            'phase'           => $phase,
            'lastProgressAt'  => (int) ($state['last_progress_at'] ?? 0),
            'lastProgressText' => empty($state['last_progress_at']) ? '' : \sprintf(
                /* translators: %s: last completed work in site-local time. */
                __('Last progress at %s (site time).', 'eidothea-image-optimizer'),
                \wp_date('Y-m-d H:i:s', (int) $state['last_progress_at'])
            ),
            'nextRunAt'       => 'running' === $status ? \max($scheduled, $next) : 0,
            'nextDelay'       => \min(60000, \max(180, ($next - $now) * 1000)),
            'statusLabel'     => null !== $counts || 'running' === $status || 'paused' === $status
                ? $this->get_bulk_headline($state, $counts ?? []) : null,
            'summary'         => $summary ?? (null !== $counts || 'running' === $status || 'paused' === $status
                ? $this->get_bulk_summary_text($state, $counts ?? []) : null),
            'countsText'      => $this->get_bulk_counts_text($state),
            'failureHtml'     => self::failure_html($state),
            'errorText'       => $this->get_bulk_error_text($state),
            'progressPercent' => $this->get_bulk_progress_percent($state),
            'processed'       => (int) $state['processed'],
            'total'           => (int) $state['total'],
            'success'         => (int) $state['success'],
            'skipped'         => (int) $state['skipped'],
            'errorsTotal'     => (int) $state['errors_total'],
            'isComplete'      => \in_array($status, ['completed', 'completed-with-errors'], true),
        ];
    }

    /**
     * @param array<string, int|float> $counts
     * @return array<string, int|string>
     */
    private function format_dashboard_counts(array $counts): array
    {
        return [
            'remaining'         => $this->get_remaining($counts),
            'total'             => (int) $counts['total'],
            'currentPercent'    => $this->get_current_percent($counts),
            'totalLabel'        => \number_format_i18n((int) $counts['total']),
            'sourceTotalLabel'  => $this->format_bytes((int) $counts['source_total']),
            'currentTotalLabel' => $this->format_bytes(\max(0, (int) $counts['source_total'] - (int) $counts['saved_total'])),
            'downloadsHtml'    => Dashboard::download_summary(),
            'savedTotalLabel'   => $this->format_bytes((int) $counts['saved_total']),
            'averageSavedLabel' => \number_format_i18n((float) $counts['average_saved_percent'], 1) . '%',
        ];
    }

    /**
     * @param array<string, mixed> $state
     */
    private function get_bulk_progress_percent(array $state): float
    {
        if (isset($state['retry_ids'])) {
            $state['total'] = $state['retry_total'];
            $state['processed'] = $state['total'] - \count($state['retry_ids']);
        }
        $total = isset($state['total']) ? (int) $state['total'] : 0;
        $processed = isset($state['processed']) ? (int) $state['processed'] : 0;

        if ($total <= 0) {
            return 0.0;
        }

        return round(($processed / $total) * 100, 1);
    }

    /**
     * What matters now, in one line. A finished run is not news when images are waiting again.
     *
     * @param array<string, mixed> $state
     * @param array<string, int|float> $counts
     */
    private function get_bulk_headline(array $state, array $counts): string
    {
        $status = (string) ($state['status'] ?? 'idle');
        if ('running' === $status) {
            return __('Optimizing your images', 'eidothea-image-optimizer');
        }
        if ('paused' === $status) {
            return __('Optimization is paused', 'eidothea-image-optimizer');
        }
        $pending = (int) $counts['pending'];
        if (0 === (int) $counts['total']) {
            return __('Add your first image', 'eidothea-image-optimizer');
        }
        if (0 === $pending && empty($counts['migration_skipped'])) {
            return __('Every image is up to date', 'eidothea-image-optimizer');
        }
        $remaining = $this->get_remaining($counts);
        if (0 === $remaining) {
            return __('Nothing left to optimize', 'eidothea-image-optimizer');
        }

        /* translators: %s: number of images. */
        return sprintf(_n('%s image to optimize', '%s images to optimize', $remaining, 'eidothea-image-optimizer'), \number_format_i18n($remaining));
    }

    /**
     * Waiting images that Helios can handle on its own.
     *
     * @param array<string, int|float> $counts
     */
    private function get_remaining(array $counts): int
    {
        return \max(0, (int) $counts['pending'] - (int) $counts['attention']);
    }

    /** @param array<string, int|float> $counts */
    private function get_current_percent(array $counts): int
    {
        $total = (int) $counts['total'];

        // Never round up to a false 100%.
        return $total > 0 ? (int) \floor(($total - (int) $counts['pending'] - (int) ($counts['migration_skipped'] ?? 0)) / $total * 100) : 0;
    }

    /**
     * @param array<string, mixed> $state
     * @param array<string, int|float> $counts
     */
    private function get_bulk_summary_text(array $state, array $counts): string
    {
        if ('running' === $state['status'] && !Queue_Policy::status()['allowed']) {
            /* translators: %s: next allowed site-local queue timestamp. */
            return \sprintf(__('Queue waiting until %s (site time). Explicit single-image actions remain available.', 'eidothea-image-optimizer'), \wp_date('Y-m-d H:i:s', Queue_Policy::status()['next']));
        }
        $status = (string) ($state['status'] ?? 'idle');
        if ('paused' === $status) {
            return __('The queue is paused and can continue from the current position.', 'eidothea-image-optimizer');
        }
        if ('running' === $status) {
            return __('You can close this page. Eidothea continues in the background.', 'eidothea-image-optimizer');
        }
        $pending = (int) $counts['pending'];
        if (0 === (int) $counts['total']) {
            return __('Your library has no JPEG, PNG or WebP images yet.', 'eidothea-image-optimizer');
        }
        $remaining = $this->get_remaining($counts);
        if ($pending > 0 && 0 === $remaining) {
            return __('The other images are up to date. See below what needs you.', 'eidothea-image-optimizer');
        }
        if ((int) ($state['total'] ?? 0) > 0 && ('completed-with-errors' === $status || 0 === $pending)) {
            return sprintf(
                /* translators: 1: optimized image count, 2: unchanged image count, 3: error count. */
                __('Finished %1$d images, %2$d left unchanged, %3$d errors.', 'eidothea-image-optimizer'),
                (int) ($state['success'] ?? 0) - (int) ($state['skipped'] ?? 0),
                (int) ($state['skipped'] ?? 0),
                (int) ($state['errors_total'] ?? 0)
            );
        }
        if (0 === $pending) {
            return __('New uploads follow your settings.', 'eidothea-image-optimizer');
        }
        $outdated = (int) $counts['outdated'];
        $new = \max(0, $remaining - $outdated);
        if (0 === $outdated) {
            return __('They have not been optimized yet.', 'eidothea-image-optimizer');
        }
        if (0 === $new) {
            return __('They were optimized with earlier settings.', 'eidothea-image-optimizer');
        }

        /* translators: 1: images never optimized, 2: images optimized with earlier settings. */
        return sprintf(__('New: %1$s. Optimized with earlier settings: %2$s.', 'eidothea-image-optimizer'), \number_format_i18n($new), \number_format_i18n($outdated));
    }

    /**
     * @param array<string, mixed> $state
     */
    private function get_bulk_counts_text(array $state): string
    {
        if (isset($state['retry_ids'])) {
            $state['total'] = $state['retry_total'];
            $state['processed'] = $state['total'] - \count($state['retry_ids']);
        }
        return sprintf(
            /* translators: 1: processed image count, 2: total image count. */
            __('%1$d of %2$d processed', 'eidothea-image-optimizer'),
            (int) ($state['processed'] ?? 0),
            (int) ($state['total'] ?? 0)
        );
    }

    /**
     * @param array<string, mixed> $state
     */
    private function get_bulk_error_text(array $state): string
    {
        $errors = (int) ($state['errors_total'] ?? 0);

        /* translators: %d: error count. */
        return sprintf(_n('%d error', '%d errors', $errors, 'eidothea-image-optimizer'), $errors);
    }

    private function render_image_quality(int $id): string
    {
        if (! \current_user_can('edit_post', $id)) return '';
        $saved = self::image_quality($id);
        $effective = self::encoding($id);
        $presets = [
            'inherit' => __('Use global settings', 'eidothea-image-optimizer'),
            'balanced' => __('Balanced', 'eidothea-image-optimizer'),
            'maximum' => __('Maximum savings', 'eidothea-image-optimizer'),
            'lossless' => __('Lossless', 'eidothea-image-optimizer'),
            'custom' => __('Custom quality', 'eidothea-image-optimizer'),
        ];
        \ob_start();
        ?>
        <details class="helios-compare helios-image-quality" data-helios-image-quality>
            <summary><?php \esc_html_e('Quality for this image', 'eidothea-image-optimizer'); ?></summary>
            <div class="helios-compare__controls">
                <p><?php \esc_html_e('Applies to this image and its included thumbnails the next time it is optimized. This setting stays with the image if you replace its file.', 'eidothea-image-optimizer'); ?></p>
                <label><?php \esc_html_e('Compression', 'eidothea-image-optimizer'); ?>
                    <select data-helios-quality-preset>
                    <?php foreach ($presets as $key => $label) : ?>
                        <option value="<?php echo \esc_attr($key); ?>" <?php \selected($saved['preset'] ?? 'inherit', $key); ?>><?php echo \esc_html($label); ?></option>
                    <?php endforeach; ?>
                    </select>
                </label>
                <div data-helios-quality-fields <?php echo 'custom' === ($saved['preset'] ?? '') ? '' : 'hidden'; ?>>
                <?php foreach (['jpeg' => [__('JPEG quality', 'eidothea-image-optimizer'), 60, 90], 'webp' => [__('WebP quality', 'eidothea-image-optimizer'), 50, 95], 'avif' => [__('AVIF quality', 'eidothea-image-optimizer'), 30, 85]] as $key => [$label, $min, $max]) : ?>
                    <label><?php echo \esc_html($label); ?>
                        <input type="number" min="<?php echo \esc_attr((string) $min); ?>" max="<?php echo \esc_attr((string) $max); ?>" data-helios-quality-value="<?php echo \esc_attr($key); ?>" value="<?php echo \esc_attr((string) \max($min, \min($max, $effective[$key]))); ?>" />
                    </label>
                <?php endforeach; ?>
                </div>
                <button class="button" type="button" data-helios-save-quality="<?php echo \esc_attr((string) $id); ?>"><?php \esc_html_e('Save image quality', 'eidothea-image-optimizer'); ?></button>
                <span data-helios-quality-status role="status"></span>
                <p><?php \esc_html_e('Generate a private preview to see a suggested preset before saving.', 'eidothea-image-optimizer'); ?></p>
                <button class="button" type="button" data-helios-quality-sample="<?php echo \esc_attr((string) $id); ?>"><?php \esc_html_e('Preview suggested quality', 'eidothea-image-optimizer'); ?></button>
                <div data-helios-quality-example hidden>
                    <p data-helios-sample-status role="status"></p>
                    <div class="helios-quality-sample" data-helios-sample-images hidden>
                        <figure><img data-helios-sample-original alt="<?php \esc_attr_e('Original', 'eidothea-image-optimizer'); ?>" /><figcaption><?php \esc_html_e('Original', 'eidothea-image-optimizer'); ?></figcaption></figure>
                        <figure><img data-helios-sample-output alt="<?php \esc_attr_e('Suggested compression', 'eidothea-image-optimizer'); ?>" /><figcaption><?php \esc_html_e('Suggested compression', 'eidothea-image-optimizer'); ?></figcaption></figure>
                    </div>
                    <button class="button" type="button" data-helios-select-suggestion hidden><?php \esc_html_e('Select this preset', 'eidothea-image-optimizer'); ?></button>
                </div>
            </div>
        </details>
        <?php
        return (string) \ob_get_clean();
    }

    private function render_comparison(int $id): string
    {
        if (! \current_user_can('edit_post', $id)) return '';
        $labels = [
            'original' => __('Original', 'eidothea-image-optimizer'),
            'current' => __('Current JPEG, PNG or WebP', 'eidothea-image-optimizer'),
            'webp' => __('WebP copy', 'eidothea-image-optimizer'),
            'avif' => __('AVIF copy', 'eidothea-image-optimizer'),
        ];
        \ob_start();
        ?>
        <details class="helios-compare" data-helios-visual-compare="<?php echo \esc_attr((string) $id); ?>">
            <summary><?php \esc_html_e('Compare image formats', 'eidothea-image-optimizer'); ?></summary>
            <div class="helios-compare__controls">
                <p><?php \esc_html_e('Compare two available files. The preview loads files up to 16 MB and keeps their original pixels.', 'eidothea-image-optimizer'); ?></p>
                <p data-helios-compare-status role="status"></p>
            </div>
            <div data-helios-compare-tools hidden>
                <div class="helios-compare__controls">
                    <?php foreach (['left' => __('Left image', 'eidothea-image-optimizer'), 'right' => __('Right image', 'eidothea-image-optimizer')] as $side => $label) : ?>
                        <label><?php echo \esc_html($label); ?>
                            <select data-helios-compare-side="<?php echo \esc_attr($side); ?>">
                                <?php foreach ($labels as $key => $formatLabel) : ?>
                                    <option value="<?php echo \esc_attr($key); ?>" data-label="<?php echo \esc_attr($formatLabel); ?>"><?php echo \esc_html($formatLabel); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </label>
                    <?php endforeach; ?>
                </div>
                <div class="helios-compare__stage">
                    <img data-helios-compare-image="left" alt="" />
                    <div class="helios-compare__after"><img data-helios-compare-image="right" alt="" /></div>
                </div>
                <div class="helios-compare__controls">
                    <label><?php \esc_html_e('Comparison divider', 'eidothea-image-optimizer'); ?><input type="range" min="0" max="100" value="50" data-helios-compare-range="split" /></label>
                    <label><?php \esc_html_e('Zoom', 'eidothea-image-optimizer'); ?><input type="range" min="100" max="400" value="100" step="25" data-helios-compare-range="zoom" /></label>
                    <label><?php \esc_html_e('Horizontal pan', 'eidothea-image-optimizer'); ?><input type="range" min="0" max="100" value="50" data-helios-compare-range="x" /></label>
                    <label><?php \esc_html_e('Vertical pan', 'eidothea-image-optimizer'); ?><input type="range" min="0" max="100" value="50" data-helios-compare-range="y" /></label>
                </div>
            </div>
        </details>
        <?php
        return (string) \ob_get_clean();
    }

    private function render_backup_access(): void
    {
        $status = Backup_Access::status();
        if ('protected' === $status || ('unreachable' === $status && Backup_Access::confirmed())) {
            echo '<p class="helios-ok"><span class="dashicons dashicons-lock" aria-hidden="true"></span> ' . \esc_html__('Visitors cannot open the originals.', 'eidothea-image-optimizer') . '</p>';
            return;
        }
        ?>
        <div class="notice notice-warning inline"><p>
            <?php
            echo 'exposed' === $status || 'broken' === $status
                ? \esc_html__('Original backups are publicly accessible, including location data. Ask your host to protect them.', 'eidothea-image-optimizer')
                : \esc_html__('Backup privacy could not be verified. Ask your host to check access and apply the rule below.', 'eidothea-image-optimizer');
            ?>
        </p></div>
        <ol class="helios-steps">
            <li><?php \esc_html_e('Send the protection rule below to your host.', 'eidothea-image-optimizer'); ?></li>
            <li><?php \esc_html_e('After they apply it, click Check again.', 'eidothea-image-optimizer'); ?></li>
        </ol>
        <details class="helios-help"><summary><?php \esc_html_e('Protection rule for your host', 'eidothea-image-optimizer'); ?></summary>
        <?php $this->render_code(Backup_Access::manual_rule(), __('Server rule that protects the originals', 'eidothea-image-optimizer'), 6); ?>
        </details>
        <button type="button" class="button button-secondary" data-helios-check-access><?php \esc_html_e('Check again', 'eidothea-image-optimizer'); ?></button>
        <?php
    }

    /**
     * @param array<string, mixed> $capabilities
     * @param array<string, mixed> $options
     */
    private function render_welcome(array $capabilities, array $options, bool $firstRun): void
    {
        if ('None' === $capabilities['engine']) {
            echo '<p class="helios-queue__note">' . \esc_html__('This server has no image library. Ask your host to enable Imagick or GD, then come back.', 'eidothea-image-optimizer') . '</p>';
            return;
        }
        $missing = [];
        foreach (['imagick' => 'Imagick', 'webp' => 'WebP', 'avif' => 'AVIF'] as $key => $label) {
            if (empty($capabilities[$key])) {
                $missing[] = $label;
            }
        }
        // Only promise a revert when backups are really kept.
        $notes = [empty($options['keep_original'])
            ? __('Original files stay unchanged.', 'eidothea-image-optimizer')
            : __('Backups are kept for restoring originals.', 'eidothea-image-optimizer')];
        if ($firstRun && [] !== $missing) {
            /* translators: %s: comma separated list of missing server features. */
            $notes[] = sprintf(__('Eidothea works here. For the best results, ask your host to enable: %s.', 'eidothea-image-optimizer'), \implode(', ', $missing));
        }
        echo '<p class="helios-queue__note">' . \esc_html(\implode(' ', $notes)) . '</p>';
    }

    private function render_attachment_panel(int $attachmentId): string
    {
        $report = $this->converter->get_attachment_report($attachmentId);
        $problem = '' !== Converter::reason_label((string) \get_post_meta($attachmentId, Converter::ERROR_META_KEY, true));
        $interrupted = $this->converter->restore_interrupted($attachmentId);
        if ($interrupted) {
            [$tone, $state] = ['warning', __('Restore interrupted', 'eidothea-image-optimizer')];
        } elseif ([] === $report) {
            [$tone, $state] = $problem ? ['warning', __('Left unchanged', 'eidothea-image-optimizer')] : ['idle', __('Not optimized yet', 'eidothea-image-optimizer')];
        } else {
            [$tone, $state] = $problem ? ['warning', __('Partly optimized', 'eidothea-image-optimizer')] : ['good', __('Optimized', 'eidothea-image-optimizer')];
        }

        $actions = '';
        $choice = '';
        if (\current_user_can('manage_options')) { // The actions are refused for everyone else.
            $first = [] === $report && ! $problem && ! $interrupted;
            $replace = '<a class="button button-secondary" href="' . \esc_url(Replacement::url($attachmentId)) . '">' . \esc_html__('Replace image', 'eidothea-image-optimizer') . '</a>';
            $choice = $this->render_choice($attachmentId);
            // Trying again cannot succeed while the owner has not chosen.
            $actions = '' !== $choice ? '' : sprintf(
                '<button type="button" class="button %1$s" data-helios-optimize-row data-attachment-id="%2$d">%3$s</button>',
                $first ? 'button-primary' : 'button-secondary',
                $attachmentId,
                $first ? \esc_html__('Optimize image', 'eidothea-image-optimizer') : ($problem ? \esc_html__('Try again', 'eidothea-image-optimizer') : \esc_html__('Optimize again', 'eidothea-image-optimizer'))
            );
            if (! $first && $this->converter->has_backup($attachmentId) && !Existing_Resize::marked($attachmentId)) { // A restored image is already the original.
                $actions .= sprintf(
                    '<button type="button" class="button button-secondary" data-helios-restore-row data-attachment-id="%1$d">%2$s</button>',
                    $attachmentId,
                    \esc_html__('Revert to original', 'eidothea-image-optimizer')
                );
            }
            if (Existing_Resize::permitted($attachmentId)) {
                $actions .= '<a class="button button-secondary" href="' . \esc_url(Existing_Resize_Admin::url([$attachmentId])) . '">'
                    . \esc_html(Existing_Resize::marked($attachmentId) ? __('Restore previous dimensions', 'eidothea-image-optimizer') : __('Resize existing images', 'eidothea-image-optimizer')) . '</a>';
            }
            $sizes = Responsive_Cleanup::has_sizes($attachmentId)
                ? '<a class="button button-secondary" href="' . \esc_url(Responsive_Cleanup::url($attachmentId)) . '">' . \esc_html__('Manage added image sizes', 'eidothea-image-optimizer') . '</a>'
                : '';
            if (\class_exists(Library_Review::class)) {
                $actions .= '<a class="button button-secondary" href="' . \esc_url(Library_Review::url(['library_view' => 'history', 'library_attachment' => $attachmentId]))
                    . '">' . \esc_html__('View history', 'eidothea-image-optimizer') . '</a>';
            }
            $actions = '<div class="helios-panel__actions">' . $actions . $replace . $sizes . '</div>';
        }

        return sprintf(
            '<div class="helios-panel"><p class="helios-panel__state helios-panel__state--%1$s">%2$s</p>%6$s%3$s%4$s%7$s%5$s<p class="helios-panel__status" data-helios-panel-status role="status"></p></div>',
            \esc_attr($tone),
            \esc_html($state),
            $this->converter->get_media_metric_markup($attachmentId, true, '' !== $choice),
            $this->render_comparison($attachmentId),
            $actions,
            $choice, // A decision comes before the figures.
            $this->render_image_quality($attachmentId)
        );
    }
}
