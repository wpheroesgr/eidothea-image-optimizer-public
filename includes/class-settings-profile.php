<?php

namespace WPHeroes\Eidothea;

\defined('ABSPATH') || exit;

/** A portable, versioned subset of the site's image policy. */
final class Settings_Profile
{
    private const FORMAT = 'helios-settings-profile';
    private const VERSION = 1;
    private const MAX_BYTES = 16384;
    private const EXPORT = 'helios_profile_export';
    private const PREVIEW = 'helios_profile_preview';
    private const APPLY = 'helios_profile_apply';
    private const EXPORT_NONCE = 'helios_profile_export_nonce';
    private const PREVIEW_NONCE = 'helios_profile_preview_nonce';
    private const APPLY_NONCE = 'helios_profile_apply_nonce';

    private const LIMITS = [
        'quality' => [60, 90],
        'quality_webp' => [50, 95],
        'quality_avif' => [30, 85],
        'enable_webp' => [0, 1],
        'enable_avif' => [0, 1],
        'efficient_formats' => [0, 1],
        'queue_delay' => [0, 300],
        'queue_batch_size' => [1, 15],
        'queue_batch_seconds' => [1, 15],
    ];

    private Settings $settings;

    public function __construct(Settings $settings)
    {
        $this->settings = $settings;
    }

    public function register(): void
    {
        \add_action('admin_post_' . self::EXPORT, [$this, 'download']);
        \add_action('admin_post_' . self::APPLY, [$this, 'apply']);
    }

    private static function url(string $result = ''): string
    {
        $url = \admin_url('admin.php?page=' . Settings::PAGE_SLUG);
        return ('' === $result ? $url : \add_query_arg('helios_profile_result', $result, $url)) . '#helios-settings-profile';
    }

    private static function require_post(): void
    {
        if (!\current_user_can('manage_options')) {
            \wp_die('', '', ['response' => 403]);
        }
        $method = isset($_SERVER['REQUEST_METHOD']) ? \sanitize_text_field(\wp_unslash($_SERVER['REQUEST_METHOD'])) : '';
        if ('POST' !== $method) {
            \wp_die('', '', ['response' => 405]);
        }
    }

    private static function current(): array
    {
        $saved = Settings::get_options();
        $encoding = Settings::encoding();
        $profile = ['preset' => $encoding['preset']];
        $saved = \array_replace($saved, ['quality' => $encoding['jpeg'], 'quality_webp' => $encoding['webp'], 'quality_avif' => $encoding['avif']]);
        foreach (self::LIMITS as $field => [$min, $max]) {
            $profile[$field] = \max($min, \min(self::maximum($field, $max, $profile['preset']), (int) $saved[$field]));
        }
        return $profile;
    }

    private static function maximum(string $field, int $max, string $preset): int
    {
        return 'quality' === $field && 'lossless' === $preset ? 100 : $max;
    }

    private static function encode(array $profile, int $flags = 0): string
    {
        return (string) \wp_json_encode(['format' => self::FORMAT, 'version' => self::VERSION, 'settings' => $profile], $flags);
    }

    /** Strictly validate the whole file before calculating a proposed update. */
    private static function decode(string $json): ?array
    {
        if ('' === $json || \strlen($json) > self::MAX_BYTES) {
            return null;
        }
        $data = \json_decode($json, true, 5);
        if (!\is_array($data) || 3 !== \count($data) || self::FORMAT !== ($data['format'] ?? null) || self::VERSION !== ($data['version'] ?? null)) {
            return null;
        }
        $values = $data['settings'] ?? null;
        if (!\is_array($values) || 1 + \count(self::LIMITS) !== \count($values)
            || !\in_array($values['preset'] ?? null, ['lossless', 'balanced', 'maximum', 'custom'], true)) {
            return null;
        }
        $profile = ['preset' => $values['preset']];
        foreach (self::LIMITS as $field => [$min, $max]) {
            $value = $values[$field] ?? null;
            if (!\is_int($value) || $value < $min || $value > self::maximum($field, $max, $profile['preset'])) {
                return null;
            }
            $profile[$field] = $value;
        }
        return $profile;
    }

    public function download(): void
    {
        self::require_post();
        \check_admin_referer(self::EXPORT, self::EXPORT_NONCE);
        \nocache_headers();
        \header('Content-Type: application/json; charset=utf-8');
        \header('Content-Disposition: attachment; filename="eidothea-settings-profile.json"');
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Versioned JSON download of validated enum and integer fields.
        echo self::encode(self::current(), JSON_PRETTY_PRINT);
        exit;
    }

    private function plan(array $profile): array
    {
        $current = self::current();
        $target = $this->settings->preview_portable_profile($profile);
        $changes = \array_filter($target, static function ($value, $key) use ($current): bool {
            return $current[$key] !== $value;
        }, ARRAY_FILTER_USE_BOTH);
        return ['current' => $current, 'changes' => $changes, 'target' => $target];
    }

    /** A confirmation is valid only for this file and the destination state just reviewed. */
    private static function confirmation(array $profile, array $plan): string
    {
        return self::APPLY . '-' . \hash('sha256', (string) \wp_json_encode([$profile, $plan]));
    }

    public function apply(): void
    {
        self::require_post();
        // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Strict schema validation provides the input to the state-bound nonce check below.
        $profile = self::decode(isset($_POST['helios_profile']) && \is_string($_POST['helios_profile']) ? \wp_unslash($_POST['helios_profile']) : '');
        if (null === $profile) {
            \wp_safe_redirect(self::url('invalid'));
            exit;
        }
        $plan = $this->plan($profile);
        $nonce = isset($_POST[self::APPLY_NONCE]) && \is_string($_POST[self::APPLY_NONCE]) ? \sanitize_text_field(\wp_unslash($_POST[self::APPLY_NONCE])) : '';
        if (!\wp_verify_nonce($nonce, self::confirmation($profile, $plan))) {
            \wp_safe_redirect(self::url('expired'));
            exit;
        }
        $saved = $plan['changes'] && $this->settings->save_portable_profile($plan['changes']);
        \wp_safe_redirect(self::url($saved ? 'saved' : 'unchanged'));
        exit;
    }

    private static function uploaded_profile(): ?array
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The preview verifies the nonce first. Require a real PHP upload below, then strictly validate its bounded contents.
        $file = $_FILES['helios_profile'] ?? [];
        if (UPLOAD_ERR_OK !== ($file['error'] ?? null) || !\is_string($file['tmp_name'] ?? null) || !\is_uploaded_file($file['tmp_name'])) {
            return null;
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read a bounded temporary PHP upload without copying it to public storage.
        $body = \file_get_contents($file['tmp_name'], false, null, 0, self::MAX_BYTES + 1);
        return \is_string($body) ? self::decode($body) : null;
    }

    public static function render(Settings $settings): void
    {
        if (!\current_user_can('manage_options')) {
            return;
        }
        $transfer = new self($settings);
        $messages = [
            'saved' => __('Settings profile applied.', 'eidothea-image-optimizer'),
            'invalid' => __('Choose a valid Eidothea settings profile (JSON, up to 16 KB).', 'eidothea-image-optimizer'),
            'expired' => __('The preview expired or the settings changed. Preview the file again before applying it.', 'eidothea-image-optimizer'),
            'unchanged' => __('The profile could not be saved. Preview the file again and check the current settings.', 'eidothea-image-optimizer'),
        ];
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only status, selected from the fixed messages above.
        $result = isset($_GET['helios_profile_result']) ? \sanitize_key(\wp_unslash($_GET['helios_profile_result'])) : '';
        $profile = null;
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Only identifies the preview form, whose nonce is verified below.
        $preview = isset($_POST[self::PREVIEW]) ? \sanitize_key(\wp_unslash($_POST[self::PREVIEW])) : '';
        if ('1' === $preview) {
            self::require_post();
            \check_admin_referer(self::PREVIEW, self::PREVIEW_NONCE);
            $profile = self::uploaded_profile();
            $result = null === $profile ? 'invalid' : '';
        }
        ?>
        <details id="helios-settings-profile" tabindex="-1" class="helios-card helios-advanced helios-settings-profile" <?php echo null !== $profile || isset($messages[$result]) ? 'open' : ''; ?>>
            <summary><h2><?php \esc_html_e('Transfer settings between sites', 'eidothea-image-optimizer'); ?></h2></summary>
            <?php if (isset($messages[$result])) : ?>
                <p role="status"><?php echo \esc_html($messages[$result]); ?></p>
            <?php endif; ?>
            <?php if (null !== $profile) : ?>
                <?php $transfer->render_preview($profile); ?>
            <?php else : ?>
                <p><?php \esc_html_e('Export saved compression, format and queue pacing settings. Each site keeps its own backup and delivery settings, exclusions and schedule.', 'eidothea-image-optimizer'); ?></p>
                <form method="post" action="<?php echo \esc_url(\admin_url('admin-post.php')); ?>">
                    <input type="hidden" name="action" value="<?php echo \esc_attr(self::EXPORT); ?>" />
                    <?php \wp_nonce_field(self::EXPORT, self::EXPORT_NONCE); ?>
                    <p><button class="button" type="submit"><?php \esc_html_e('Download settings profile', 'eidothea-image-optimizer'); ?></button></p>
                </form>
                <form method="post" enctype="multipart/form-data" action="<?php echo \esc_url(self::url()); ?>">
                    <input type="hidden" name="<?php echo \esc_attr(self::PREVIEW); ?>" value="1" />
                    <?php \wp_nonce_field(self::PREVIEW, self::PREVIEW_NONCE); ?>
                    <p><label for="helios-profile-file"><?php \esc_html_e('Choose a Eidothea profile (.json)', 'eidothea-image-optimizer'); ?></label><br />
                    <input type="file" id="helios-profile-file" name="helios_profile" accept=".json,application/json" required /></p>
                    <p><button class="button button-secondary" type="submit"><?php \esc_html_e('Preview settings changes', 'eidothea-image-optimizer'); ?></button></p>
                </form>
            <?php endif; ?>
        </details>
        <?php
    }

    private function render_preview(array $profile): void
    {
        $plan = $this->plan($profile);
        $labels = [
            'preset' => __('Compression', 'eidothea-image-optimizer'), 'quality' => __('JPEG quality', 'eidothea-image-optimizer'),
            'quality_webp' => __('WebP quality', 'eidothea-image-optimizer'), 'quality_avif' => __('AVIF quality', 'eidothea-image-optimizer'),
            'enable_webp' => 'WebP', 'enable_avif' => 'AVIF',
            'efficient_formats' => __('Balance file size and encoding time', 'eidothea-image-optimizer'),
            'queue_delay' => __('Pause between images (seconds)', 'eidothea-image-optimizer'),
            'queue_batch_size' => __('Maximum images started per batch', 'eidothea-image-optimizer'),
            'queue_batch_seconds' => __('Stop starting new work after (seconds)', 'eidothea-image-optimizer'),
        ];
        ?>
        <h3><?php \esc_html_e('Review profile changes', 'eidothea-image-optimizer'); ?></h3>
        <?php foreach (['enable_webp' => 'WebP', 'enable_avif' => 'AVIF'] as $field => $format) : ?>
            <?php if ($profile[$field] && !$plan['target'][$field]) : ?>
                <p><?php
                /* translators: %s: image format such as AVIF. */
                echo \esc_html(\sprintf(__('%s was requested by the profile. This server cannot create it, so it will be off.', 'eidothea-image-optimizer'), $format));
                ?></p>
            <?php endif; ?>
        <?php endforeach; ?>
        <?php if (!$plan['changes']) : ?>
            <p><?php \esc_html_e('There are no settings changes to apply.', 'eidothea-image-optimizer'); ?></p>
        <?php else : ?>
            <table class="widefat striped">
                <thead><tr><th scope="col"><?php \esc_html_e('Setting', 'eidothea-image-optimizer'); ?></th><th scope="col"><?php \esc_html_e('Current', 'eidothea-image-optimizer'); ?></th><th scope="col"><?php \esc_html_e('After import', 'eidothea-image-optimizer'); ?></th></tr></thead>
                <tbody>
                    <?php foreach ($plan['changes'] as $field => $value) : ?>
                        <tr><th scope="row"><?php echo \esc_html($labels[$field]); ?></th><td><?php echo \esc_html(self::display($field, $plan['current'][$field])); ?></td><td><?php echo \esc_html(self::display($field, $value)); ?></td></tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            <p><?php \esc_html_e('Applying this profile saves the settings above. It does not start optimization.', 'eidothea-image-optimizer'); ?></p>
        <?php endif; ?>
        <form method="post" action="<?php echo \esc_url(\admin_url('admin-post.php')); ?>">
            <?php if ($plan['changes']) : ?>
                <input type="hidden" name="action" value="<?php echo \esc_attr(self::APPLY); ?>" />
                <input type="hidden" name="helios_profile" value="<?php echo \esc_attr(self::encode($profile)); ?>" />
                <?php \wp_nonce_field(self::confirmation($profile, $plan), self::APPLY_NONCE); ?>
                <button class="button button-primary" type="submit"><?php \esc_html_e('Apply profile settings', 'eidothea-image-optimizer'); ?></button>
            <?php endif; ?>
            <a class="button" href="<?php echo \esc_url(self::url('cancelled')); ?>"><?php \esc_html_e('Cancel', 'eidothea-image-optimizer'); ?></a>
        </form>
        <?php
    }

    private static function display(string $field, $value): string
    {
        if ('preset' === $field) {
            return ['balanced' => __('Balanced', 'eidothea-image-optimizer'), 'maximum' => __('Maximum savings', 'eidothea-image-optimizer'), 'lossless' => __('Lossless', 'eidothea-image-optimizer'), 'custom' => __('Custom quality', 'eidothea-image-optimizer')][$value];
        }
        if ([0, 1] === self::LIMITS[$field]) {
            return $value ? __('On', 'eidothea-image-optimizer') : __('Off', 'eidothea-image-optimizer');
        }
        return \number_format_i18n($value);
    }
}
