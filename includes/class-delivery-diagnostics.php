<?php
namespace WPHeroes\Eidothea;
\defined('ABSPATH') || exit;

/** Explicit administrator-run, bounded public delivery sampling. Never changes delivery or CDN settings. */
class Delivery_Diagnostics
{
    const CACHE = 'helios_delivery_diagnostics';

    public function register_hooks(): void
    {
        \add_action('admin_post_helios_delivery_check', [$this, 'check']);
    }

    public function check(): void
    {
        if (!\current_user_can('manage_options')) { \wp_die('Forbidden', '', ['response' => 403]); }
        \check_admin_referer('helios_delivery_check');
        \set_transient(self::CACHE, $this->sample(), HOUR_IN_SECONDS);
        \wp_safe_redirect(\admin_url('admin.php?page='.Settings::PAGE_SLUG.'#helios-settings'));
        exit;
    }

    public function sample(): array
    {
        $response = \wp_remote_get(\home_url('/'), ['timeout' => 8, 'redirection' => 0, 'limit_response_size' => 524288]);
        $result = ['time' => \time(), 'samples' => [], 'requests' => [], 'explicit' => [], 'readiness' => 'unknown'];
        if (\is_wp_error($response) || 200 !== \wp_remote_retrieve_response_code($response)) { return $result; }
        $tags = new \WP_HTML_Tag_Processor(\wp_remote_retrieve_body($response));
        $uploads = \wp_get_upload_dir();
        $base = \rtrim($uploads['baseurl'], '/').'/';
        while ($tags->next_tag() && \count($result['samples']) < 3) {
            $style = $tags->get_attribute('style');
            if (!\is_string($style) || !\preg_match('/background-image\s*:/i', $style)) { continue; }
            if (!\preg_match_all('~url\(\s*["\']?([^\s()"\']+)["\']?\s*\)~i', $style, $matches)) { continue; }
            foreach ($matches[1] as $url) {
                if (\count($result['samples']) >= 3 || 0 !== \strpos($url, $base) || \preg_match('~\.helios\.(avif|webp)~i', $url)) { continue; }
                $relative = \rawurldecode((string) \strtok(\substr($url, \strlen($base)), '?#'));
                if (\strpos($relative, '..') !== false || \strpos($relative, '\\') !== false || \strpos($relative, "\0") !== false) { continue; }
                $path = $uploads['basedir'].'/'.$relative;
                $result['samples'][$url] = ['bytes' => (int) @\filesize($path), 'inline_modern' => false !== \strpos($style, 'image-set(')];
            }
        }
        if ([] === $result['samples']) { return $result; }
        $url = \array_key_first($result['samples']);
        $accepts = ['avif' => 'image/avif,image/webp,image/png,image/jpeg', 'webp' => 'image/webp,image/png,image/jpeg', 'original' => 'image/png,image/jpeg'];
        // Same URLs and cache keys, both orders. Do not use cache-busting query strings.
        foreach (['avif', 'webp', 'original', 'original', 'webp', 'avif'] as $client) {
            $r = \wp_remote_get($url, ['timeout' => 1, 'redirection' => 0, 'limit_response_size' => 4194304, 'headers' => ['Accept' => $accepts[$client]]]);
            if (\is_wp_error($r)) { $result['requests'][] = ['client' => $client, 'error' => $r->get_error_message()]; continue; }
            $body = \wp_remote_retrieve_body($r);
            $result['requests'][] = ['client' => $client, 'status' => \wp_remote_retrieve_response_code($r), 'type' => \wp_remote_retrieve_header($r, 'content-type'), 'format' => self::format($body), 'sha256' => \hash('sha256', $body), 'complete' => \strlen($body) < 4194304, 'vary' => \wp_remote_retrieve_header($r, 'vary'), 'cache' => \wp_remote_retrieve_header($r, 'cf-cache-status'), 'age' => \wp_remote_retrieve_header($r, 'age'), 'cache_control' => \wp_remote_retrieve_header($r, 'cache-control'), 'server' => \wp_remote_retrieve_header($r, 'server')];
        }
        $result['readiness'] = self::assess($result['requests']);
        $delivery = new Delivery();
        foreach (['webp', 'avif'] as $format) {
            $sidecar = $delivery->disk_variant_url($url, $format);
            if ('' === $sidecar) { continue; }
            foreach (['avif', 'webp', 'original', 'original', 'webp', 'avif'] as $client) {
                $r = \wp_remote_get($sidecar, ['timeout' => 1, 'redirection' => 0, 'limit_response_size' => 4194304, 'headers' => ['Accept' => $accepts[$client]]]);
                $body = \is_wp_error($r) ? '' : \wp_remote_retrieve_body($r);
                $result['explicit'][] = ['url' => $sidecar, 'client' => $client, 'status' => \is_wp_error($r) ? 0 : \wp_remote_retrieve_response_code($r), 'type' => \is_wp_error($r) ? '' : \wp_remote_retrieve_header($r, 'content-type'), 'format' => self::format($body), 'sha256' => \hash('sha256', $body), 'complete' => \strlen($body) < 4194304, 'vary' => \is_wp_error($r) ? '' : \wp_remote_retrieve_header($r, 'vary'), 'cache' => \is_wp_error($r) ? '' : \wp_remote_retrieve_header($r, 'cf-cache-status'), 'expected' => $format];
            }
        }
        $result['explicit_readiness'] = self::assess_explicit($result['explicit']);
        return $result;
    }

    public static function format(string $body): string
    {
        if (0 === \strpos($body, "\x89PNG\r\n\x1a\n")) { return 'png'; }
        if (0 === \strpos($body, "\xff\xd8\xff")) { return 'jpeg'; }
        if ('RIFF' === \substr($body, 0, 4) && 'WEBP' === \substr($body, 8, 4)) { return 'webp'; }
        if ('ftyp' === \substr($body, 4, 4) && \preg_match('/avif|avis/', \substr($body, 8, 40))) { return 'avif'; }
        if (\preg_match('/^GIF8[79]a/', $body)) { return 'gif'; }
        return 'unknown';
    }

    public static function assess(array $rows): string
    {
        if (6 !== \count($rows)) { return 'unknown'; }
        $seen = []; $modern = false;
        foreach ($rows as $row) {
            if (isset($row['complete']) && !$row['complete']) { return 'unknown'; }
            if (!isset($row['format'], $row['type'], $row['status'], $row['sha256']) || 200 !== $row['status'] || 'unknown' === $row['format']) { return 'unknown'; }
            $format = $row['format']; $client = $row['client'];
            if (false === \strpos($row['type'], 'image/'.$format)) { return 'unsafe'; }
            if ('original' === $client && \in_array($format, ['avif', 'webp'], true) || 'webp' === $client && 'avif' === $format) { return 'unsafe'; }
            if (isset($seen[$client]) && $seen[$client] !== $row['sha256']) { return 'unsafe'; }
            $seen[$client] = $row['sha256'];
            if (\in_array($format, ['avif', 'webp'], true)) {
                $modern = true;
                if (false === \stripos($row['vary'] ?? '', 'Accept')) { return 'unsafe'; }
            }
        }
        return $modern ? 'sample_passed' : 'original_only';
    }

    public static function assess_explicit(array $rows): string
    {
        if ([] === $rows) { return 'unknown'; }
        $seen = [];
        foreach ($rows as $row) {
            if (isset($row['complete']) && !$row['complete']) { return 'unknown'; }
            if (200 !== $row['status'] || $row['format'] !== $row['expected'] || false === \strpos($row['type'], 'image/'.$row['expected'])) { return 'unsafe'; }
            if (isset($seen[$row['url']]) && $seen[$row['url']] !== $row['sha256']) { return 'unsafe'; }
            $seen[$row['url']] = $row['sha256'];
        }
        return 'sample_passed';
    }

    private static function status_label(string $status): string
    {
        $labels = [
            'unknown' => __('Unknown or incomplete', 'eidothea-image-optimizer'),
            'original_only' => __('Original format only', 'eidothea-image-optimizer'),
            'sample_passed' => __('Sample passed; hosting configuration still requires verification', 'eidothea-image-optimizer'),
            'unsafe' => __('Delivery mismatch; review request evidence', 'eidothea-image-optimizer'),
        ];
        return $labels[$status] ?? $status;
    }

    public static function render(): void
    {
        if (!\current_user_can('manage_options')) return;
        $data = \get_transient(self::CACHE);
        ?>
        <details class="helios-note helios-help helios-delivery-diagnostics">
            <summary><?php \esc_html_e('Check homepage delivery', 'eidothea-image-optimizer'); ?></summary>
            <p><?php \esc_html_e('Check whether public image URLs return the expected formats. Creating a modern copy does not prove visitors receive it.', 'eidothea-image-optimizer'); ?></p>
            <ol class="helios-steps">
                <li><?php \esc_html_e('Save your delivery settings first.', 'eidothea-image-optimizer'); ?></li>
                <li><?php \esc_html_e('Run the check and review the results below.', 'eidothea-image-optimizer'); ?></li>
            </ol>
            <p><a class="button" href="<?php echo \esc_url(\wp_nonce_url(\admin_url('admin-post.php?action=helios_delivery_check'), 'helios_delivery_check')); ?>"><?php \esc_html_e('Check homepage', 'eidothea-image-optimizer'); ?></a></p>
            <details class="helios-help"><summary><?php \esc_html_e('Coverage, request limits and CDN requirements', 'eidothea-image-optimizer'); ?></summary>
                <p><?php \esc_html_e('Picture tags cover image elements. Inline backgrounds need the setting above. External stylesheets, shorthand backgrounds and script-injected backgrounds are not covered.', 'eidothea-image-optimizer'); ?></p>
                <p><?php \esc_html_e('The homepage sample makes up to 18 image requests. Results are cached for one hour and do not verify every image or cache location.', 'eidothea-image-optimizer'); ?></p>
                <p><?php \esc_html_e('Server rules readiness: unknown until tested. Apache rules on disk do not prove that the front server uses them. Ask your host to verify nginx/Engintron and static caches. A successful sample does not certify every image or cache location.', 'eidothea-image-optimizer'); ?></p>
                <?php // phpcs:ignore PluginCheck.CodeAnalysis.Offloading.OffloadedContent -- Documentation hyperlink only, not a remote script/style/image or image-processing service. ?>
                <p><?php \esc_html_e('Cloudflare Free has no Vary for Images. Paid Pro, Business and Enterprise plans require a configured variants rule. Hosting/CDN configuration is manual; this check does not enable Server rules or change caches.', 'eidothea-image-optimizer'); ?> <a href="https://developers.cloudflare.com/cache/advanced-configuration/vary-for-images/"><?php \esc_html_e('Cloudflare documentation', 'eidothea-image-optimizer'); ?></a></p>
            </details>
            <?php if (\is_array($data)) : ?>
                <p><?php echo \esc_html__('Last public sample (cached for one hour):', 'eidothea-image-optimizer').' '.\esc_html__('Original URL:', 'eidothea-image-optimizer').' '.\esc_html(self::status_label($data['readiness'])).' / '.\esc_html__('Explicit variants:', 'eidothea-image-optimizer').' '.\esc_html(self::status_label($data['explicit_readiness'] ?? 'unknown')).' — '.\esc_html(\gmdate('Y-m-d H:i:s', $data['time'])).' UTC'; ?></p>
                <details class="helios-help"><summary><?php \esc_html_e('Image URLs and request evidence', 'eidothea-image-optimizer'); ?></summary>
                    <?php foreach ($data['samples'] as $url => $sample) : ?>
                        <p><code><?php echo \esc_html($url); ?></code> — <?php echo \esc_html(\size_format($sample['bytes'])); ?> — <?php echo \esc_html($sample['inline_modern'] ? __('explicit modern URLs in sampled HTML', 'eidothea-image-optimizer') : __('original background URL only', 'eidothea-image-optimizer')); ?></p>
                    <?php endforeach; ?>
                    <pre><?php echo \esc_html(\wp_json_encode(['original_url' => $data['requests'], 'explicit_urls' => $data['explicit'] ?? []], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)); ?></pre>
                </details>
            <?php endif; ?>
        </details>
        <?php
    }
}
