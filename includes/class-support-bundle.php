<?php

namespace WPHeroes\Eidothea;

\defined('ABSPATH') || exit;

/** A deliberately lossy local export. Never pass through paths, URLs or arbitrary strings. */
final class Support_Bundle
{
    private const ACTION = 'helios_download_support_bundle';
    private const MAX_BYTES = 16384;
    private const CHECKS = ['engine', 'imagick', 'gd', 'webp', 'avif', 'imagick_webp', 'imagick_avif',
        'exif', 'fileinfo', 'iconv', 'mbstring', 'worker'];

    public static function register(): void
    {
        \add_action('admin_post_' . self::ACTION, [self::class, 'download']);
    }

    private static function code($value, array $allowed): string
    {
        return \in_array($value, $allowed, true) ? $value : 'unknown';
    }

    private static function number($value, int $maximum): int
    {
        return \is_numeric($value) ? \max(0, \min($maximum, (int) $value)) : 0;
    }

    /** Throws away all fields except the documented export schema. */
    public static function evidence(array $homepage, array $pages, array $history): array
    {
        $delivery = [];
        foreach (['requests', 'explicit'] as $group) {
            $delivery[$group] = [];
            foreach (\array_slice((array) ($homepage[$group] ?? []), 0, 'requests' === $group ? 6 : 12) as $row) {
                if (!\is_array($row)) {
                    continue;
                }
                $observation = [
                    'client' => self::code($row['client'] ?? null, ['avif', 'webp', 'original']),
                    'status' => self::number($row['status'] ?? null, 599),
                    'format' => self::code($row['format'] ?? null, ['avif', 'webp', 'jpeg', 'png', 'gif']),
                    'complete' => true === ($row['complete'] ?? false),
                ];
                if ('explicit' === $group) {
                    $observation['expected'] = self::code($row['expected'] ?? null, ['avif', 'webp']);
                }
                $delivery[$group][] = $observation;
            }
        }
        foreach (['readiness', 'explicit_readiness'] as $key) {
            $delivery[$key] = self::code($homepage[$key] ?? null, ['sample_passed', 'unsafe', 'original_only']);
        }

        $browser = [];
        foreach (\array_slice($pages, 0, 3) as $page) {
            if (!\is_array($page)) {
                continue;
            }
            $observations = [];
            foreach (\array_slice((array) ($page['rows'] ?? []), 0, 12) as $row) {
                if (!\is_array($row)) {
                    continue;
                }
                $http = (array) ($row['http'] ?? []);
                $observations[] = [
                    'viewport' => self::number($row['viewport'] ?? null, 4096),
                    'kind' => self::code($row['kind'] ?? null, ['inline_background', 'img']),
                    'requested' => true === ($row['browser_requested'] ?? false),
                    'encoded_bytes' => isset($row['browser_encoded_bytes']) ? self::number($row['browser_encoded_bytes'], 1073741824) : null,
                    'fallback' => \is_bool($row['fallback'] ?? null) ? $row['fallback'] : null,
                    'freshness' => self::code($http['freshness'] ?? null, ['verified_current_bytes', 'stale_or_negotiated_bytes']),
                ];
            }
            if ($observations) {
                $browser[] = $observations;
            }
        }

        $errors = [];
        foreach (\array_slice($history, 0, Library_Index::PAGE_SIZE) as $row) {
            // Fixed schema from the bounded history query. Ignore oversized or malformed legacy rows.
            $snapshot = \is_array($row) ? ($row['snapshot'] ?? null) : null;
            if (!\is_string($snapshot) || \strlen($snapshot) > 2048) {
                continue;
            }
            $event = \json_decode($snapshot, true, 4);
            $outcome = self::code($event['outcome'] ?? null, ['failed', 'partial']);
            if ('unknown' === $outcome) {
                continue;
            }
            $reason = $event['reason'] ?? '';
            $known = \is_string($reason) && \strlen($reason) <= 32 &&
                (Converter::reason_label($reason) || \in_array($reason, ['pending', 'replacement_file', 'replacement_failed', 'recovery'], true));
            $errors[] = [
                'action' => self::code($event['action'] ?? null, ['optimize', 'restore', 'replace', 'recover']),
                'outcome' => $outcome,
                'reason' => $known ? $reason : 'unknown',
                'seconds' => self::number($event['seconds'] ?? null, 3600),
            ];
        }
        return ['homepage' => $delivery, 'browser_samples' => $browser, 'recent_errors' => $errors];
    }

    private static function snapshot(array $report): string
    {
        $capabilities = [];
        foreach (self::CHECKS as $key) {
            if (isset($report['checks'][$key])) {
                $capabilities[$key] = self::code($report['checks'][$key]['status'] ?? null,
                    ['good', 'recommended', 'optional', 'critical']);
            }
        }

        $settings = Settings::get_options();
        $bundle = [
            'schema' => 1,
            'versions' => ['helios' => PLUGIN_VERSION, 'wordpress' => (string) \get_bloginfo('version'),
                'php' => PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . '.' . PHP_RELEASE_VERSION],
            'capabilities' => $capabilities,
            'settings' => [
                'delivery' => self::code(Settings::delivery_mode(), ['none', 'picture', 'rewrite']),
                'preset' => self::code($settings['preset'], ['balanced', 'maximum', 'lossless', 'custom']),
                'webp' => !empty($settings['enable_webp']),
                'avif' => !empty($settings['enable_avif']),
                'keep_original' => !empty($settings['keep_original']),
                'efficient_formats' => !empty($settings['efficient_formats']),
                'limit_seconds' => self::number($settings['optimization_seconds'], 60),
                'max_dimension' => self::number($settings['max_dimension'], 10000),
                'queue_window_enabled' => !empty($settings['queue_window_enabled']),
                'queue_delay' => self::number($settings['queue_delay'], 300),
                'queue_batch_size' => self::number($settings['queue_batch_size'], 15),
            ],
            'replacement_recovery_pending' => 0 !== Replacement::pending_replacement_id(),
        ];
        // Only a numeric version is useful. Drop suffixes and any filtered free text.
        if (!\preg_match('/^\d{1,3}(?:\.\d{1,3}){1,2}$/D', $bundle['versions']['wordpress'])) {
            $bundle['versions']['wordpress'] = 'unknown';
        }
        $bundle += self::evidence(
            (array) \get_transient(Delivery_Diagnostics::CACHE),
            (array) \get_transient(Delivery_Audit::KEY . \get_current_user_id()),
            Library_History::rows(0, PHP_INT_MAX)
        );
        $state = Settings::stored_bulk_state();
        $bulk = \array_values(Settings::bulk_evidence($state));
        $bundle['bulk_without_details'] = \max(0, (int) ($state['errors_total'] ?? 0) - \count($bulk));
        $bundle['recent_errors'] = \array_merge($bulk, $bundle['recent_errors']);
        $json = \wp_json_encode($bundle, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        if (\is_string($json) && \strlen($json) > self::MAX_BYTES) {
            $json = \wp_json_encode($bundle, JSON_UNESCAPED_SLASHES);
        }
        return \is_string($json) && \strlen($json) <= self::MAX_BYTES ? $json : '';
    }

    public static function download(): void
    {
        if (!\current_user_can('manage_options')) {
            \wp_die(\esc_html__('You are not allowed to download this report.', 'eidothea-image-optimizer'), '', ['response' => 403]);
        }
        if ('POST' !== \sanitize_text_field(\wp_unslash($_SERVER['REQUEST_METHOD'] ?? ''))) {
            \wp_die('', '', ['response' => 405]);
        }
        \check_admin_referer(self::ACTION);
        $json = self::snapshot(Server_Environment::report());
        if ('' === $json) {
            \wp_die(\esc_html__('The support report could not be prepared.', 'eidothea-image-optimizer'), '', ['response' => 500]);
        }

        \nocache_headers();
        \header('Content-Type: application/json; charset=UTF-8');
        \header('Content-Disposition: attachment; filename="eidothea-support.json"');
        \header('X-Content-Type-Options: nosniff');
        echo $json; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON attachment with allowlisted values and no HTML context.
        exit;
    }

    public static function render(array $report): void
    {
        if (!\current_user_can('manage_options')) {
            return;
        }
        $json = self::snapshot($report);
        ?>
        <details class="helios-help">
            <summary><?php \esc_html_e('Prepare a support report', 'eidothea-image-optimizer'); ?></summary>
            <ol>
                <li><?php \esc_html_e('If the problem involves delivery, run a delivery check first.', 'eidothea-image-optimizer'); ?></li>
                <li><?php \esc_html_e('Review the preview for settings, recent errors and delivery results.', 'eidothea-image-optimizer'); ?></li>
                <li><?php \esc_html_e('Download the report and share it with support if you choose.', 'eidothea-image-optimizer'); ?></li>
            </ol>
            <?php if ('' === $json) : ?>
                <p><?php \esc_html_e('The support report could not be prepared.', 'eidothea-image-optimizer'); ?></p>
            <?php else : ?>
                <textarea class="large-text code" rows="10" readonly aria-label="<?php \esc_attr_e('Support report preview', 'eidothea-image-optimizer'); ?>"><?php echo \esc_textarea($json); ?></textarea>
                <form method="post" action="<?php echo \esc_url(\admin_url('admin-post.php')); ?>">
                    <input type="hidden" name="action" value="<?php echo \esc_attr(self::ACTION); ?>">
                    <?php \wp_nonce_field(self::ACTION); ?>
                    <p><button class="button" type="submit"><?php \esc_html_e('Download support report', 'eidothea-image-optimizer'); ?></button></p>
                </form>
            <?php endif; ?>
        </details>
        <?php
    }
}
