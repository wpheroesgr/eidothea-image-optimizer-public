<?php

namespace WPHeroes\Kirke;

\defined('ABSPATH') || exit;

/** Read-only server diagnostics. Only the image-probe cache can be refreshed. */
class Server_Environment
{
    public function register_hooks(): void
    {
        \add_action('admin_notices', [$this, 'admin_notice']);
        \add_action('admin_post_helios_server_recheck', [$this, 'recheck']);
    }

    /** @return array<string, mixed> */
    public static function report(): array
    {
        $extensions = [];
        foreach (['exif' => 'exif_read_data', 'fileinfo' => 'finfo_open', 'iconv' => 'iconv', 'mbstring' => 'mb_convert_encoding'] as $name => $function) {
            $extensions[$name] = \extension_loaded($name) && \function_exists($function);
        }
        $report = self::assess(Converter::get_capabilities(), $extensions);
        if (\class_exists(Worker::class)) {
            $ready = Worker::environment()['ready'];
            $check = ['label'=>__('Isolated image worker', 'kirke-image-optimizer'), 'available'=>$ready, 'status'=>$ready?'good':'critical', 'impact'=>__('Kirke requires an isolated worker to stop slow encoders safely.', 'kirke-image-optimizer'), 'fix'=>__('Ask the host to provide a matching PHP CLI with the website image extensions, allow proc_open/proc_terminate, and provide the timeout utility or CLI pcntl_alarm. Kirke will not fall back to unbounded image processing.', 'kirke-image-optimizer')];
            $report['checks']['worker']=$check;
            if (!$ready) {$report['issues']['worker']=$check;$report['status']='critical';}
        }
        return $report;
    }

    /** Pure assessment shared by notices, Site Health and the support message.
     * @param array<string, mixed> $capabilities
     * @param array<string, bool> $extensions
     * @return array<string, mixed>
     */
    public static function assess(array $capabilities, array $extensions): array
    {
        $checks = [];
        $add = static function (string $id, string $label, bool $available, string $severity, string $impact, string $fix) use (&$checks): void {
            $checks[$id] = ['label' => $label, 'available' => $available, 'status' => $available ? 'good' : $severity, 'impact' => $impact, 'fix' => $fix];
        };
        $working = ! empty($capabilities['imagick']) || ! empty($capabilities['gd']);
        $add('engine', __('Image engine (Imagick or GD)', 'kirke-image-optimizer'), $working, 'critical', __('Image optimization cannot run without a working image engine.', 'kirke-image-optimizer'), __('Enable the imagick or gd PHP extension for this website. The extension must initialize successfully.', 'kirke-image-optimizer'));
        $add('imagick', 'Imagick', ! empty($capabilities['imagick']), $working ? 'recommended' : 'critical', __('Imagick preserves wide-gamut profiles. GD alone cannot safely convert those photos.', 'kirke-image-optimizer'), __('Install or enable the imagick PHP extension and its ImageMagick system library for the active PHP version.', 'kirke-image-optimizer'));
        $add('gd', 'GD', ! empty($capabilities['gd']), $working ? 'optional' : 'critical', __('GD provides an alternative image engine and codec fallback for ordinary images.', 'kirke-image-optimizer'), __('Enable the gd PHP extension if an alternative image engine is needed.', 'kirke-image-optimizer'));
        foreach (['webp' => 'WebP', 'avif' => 'AVIF'] as $format => $label) {
            /* translators: %s: image format or PHP extension name. */
            $add($format, $label, ! empty($capabilities[$format]), 'recommended', sprintf(__('Kirke cannot create %s copies on this server.', 'kirke-image-optimizer'), $label), sprintf(__('Ask the host for a GD or ImageMagick build with a working %s encoder. Installing the PHP extension alone may not include the codec.', 'kirke-image-optimizer'), $label));
            if (! empty($capabilities['imagick'])) {
                /* translators: %s: image format or PHP extension name. */
                $add('imagick_' . $format, sprintf(__('Imagick %s with colour profiles', 'kirke-image-optimizer'), $label), ! empty($capabilities['imagick_' . $format]), 'recommended', sprintf(__('Standard images can still use GD. Images with wide-gamut colour profiles need Imagick to create %s copies safely.', 'kirke-image-optimizer'), $label), sprintf(__('Ask the host to add %s encoding support to ImageMagick and its delegates, then reload the website PHP service and recheck. For AVIF, the host should check libheif and an AV1 encoder.', 'kirke-image-optimizer'), $label));
            }
        }
        $impacts = [
            'exif' => __('WordPress may not read camera metadata. Kirke still reads JPEG orientation directly.', 'kirke-image-optimizer'),
            'fileinfo' => __('WordPress uses Fileinfo to identify uploaded file types.', 'kirke-image-optimizer'),
            'iconv' => __('WordPress recommends Iconv for character conversion.', 'kirke-image-optimizer'),
            'mbstring' => __('WordPress recommends Mbstring for multibyte text handling.', 'kirke-image-optimizer'),
        ];
        foreach ($impacts as $extension => $impact) {
            /* translators: %s: image format or PHP extension name. */
            $add($extension, 'PHP ' . $extension, ! empty($extensions[$extension]), 'recommended', $impact, sprintf(__('Enable the %s PHP extension for this website. If it is installed already, ask the host whether its functions are disabled.', 'kirke-image-optimizer'), $extension));
        }
        $issues = \array_filter($checks, static function (array $check): bool { return \in_array($check['status'], ['critical', 'recommended'], true); });
        $critical = \array_filter($issues, static function (array $check): bool { return 'critical' === $check['status']; });
        return ['checks' => $checks, 'issues' => $issues, 'status' => $critical ? 'critical' : ($issues ? 'recommended' : 'good')];
    }

    public static function instructions_url(): string
    {
        return \admin_url('admin.php?page=helios-images#helios-server');
    }

    public static function issues_html(array $report): string
    {
        if (! $report['issues']) {
            return '';
        }
        $html = '<ul class="helios-server-issues">';
        foreach ($report['issues'] as $check) {
            $html .= '<li><strong>' . \esc_html($check['label']) . '</strong><p>' . \esc_html($check['impact']) . '</p><details><summary>' . \esc_html__('Technical details for your host', 'kirke-image-optimizer') . '</summary><p>' . \esc_html($check['fix']) . '</p></details></li>';
        }
        return $html . '</ul>';
    }

    public static function render_summary(bool $inline = true): void
    {
        $report = self::report();
        if (! $report['issues']) {
            return;
        }
        $tone = 'critical' === $report['status'] ? 'error' : 'warning';
        $missing = \implode(', ', \array_column($report['issues'], 'label'));
        $classes = 'notice is-dismissible notice-' . $tone . ($inline ? ' inline' : '');
        echo '<div class="' . \esc_attr($classes) . '"><p><strong>' . \esc_html__('Kirke found server features that need attention.', 'kirke-image-optimizer') . '</strong> ' . \esc_html($missing) . '. <a href="' . \esc_url(self::instructions_url()) . '">' . \esc_html__('See what is missing and how to enable it', 'kirke-image-optimizer') . '</a></p></div>';
    }

    public function admin_notice(): void
    {
        if (! \current_user_can('manage_options')) {
            return;
        }
        $screen = \get_current_screen();
        if (! $screen || ! \in_array($screen->base, ['dashboard', 'plugins', 'upload'], true)) {
            return;
        }
        self::render_summary(false);
    }

    public function recheck(): void
    {
        if (! \current_user_can('manage_options')) {
            \wp_die(\esc_html__('You are not allowed to check this server.', 'kirke-image-optimizer'), '', ['response' => 403]);
        }
        \check_admin_referer('helios_server_recheck');
        Converter::get_capabilities(true);
        if (\class_exists(Worker::class)) Worker::environment(true);
        \wp_safe_redirect(self::instructions_url());
        exit;
    }

    public static function render_panel(): void
    {
        if (! \current_user_can('manage_options')) {
            return;
        }
        $report = self::report();
        $labels = ['good' => __('Available', 'kirke-image-optimizer'), 'recommended' => __('Recommended improvement', 'kirke-image-optimizer'), 'critical' => __('Required', 'kirke-image-optimizer'), 'optional' => __('Optional fallback', 'kirke-image-optimizer')];
        ?>
        <section id="helios-server" class="helios-view helios-card helios-server" tabindex="-1" aria-labelledby="helios-server-title">
            <h2 id="helios-server-title"><?php \esc_html_e('Server checks', 'kirke-image-optimizer'); ?></h2>
            <p><?php \esc_html_e('What your server supports and what needs attention.', 'kirke-image-optimizer'); ?></p>
            <p><strong><?php echo \esc_html('PHP ' . PHP_VERSION . ' · ' . PHP_SAPI); ?></strong></p>
            <?php if (! $report['issues']) : ?><p><?php \esc_html_e('Required and recommended server checks passed.', 'kirke-image-optimizer'); ?></p><?php endif; ?>
            <?php // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- issues_html() escapes every label, impact and instruction and returns only fixed list markup. ?>
            <?php echo self::issues_html($report); // All dynamic values escaped by issues_html(). ?>
            <details><summary><?php \esc_html_e('All detected features', 'kirke-image-optimizer'); ?></summary>
                <table class="widefat striped"><thead><tr><th><?php \esc_html_e('Feature', 'kirke-image-optimizer'); ?></th><th><?php \esc_html_e('Status', 'kirke-image-optimizer'); ?></th></tr></thead><tbody>
                <?php foreach ($report['checks'] as $check) : ?><tr><td><?php echo \esc_html($check['label']); ?></td><td><?php echo \esc_html($labels[$check['status']]); ?></td></tr><?php endforeach; ?>
                </tbody></table>
            </details>
            <?php if ($report['issues']) : ?>
            <div class="helios-server-next">
                <h3><?php \esc_html_e('What to do next', 'kirke-image-optimizer'); ?></h3>
                <ol>
                    <li><?php \esc_html_e('Send the message below to your hosting support. They need to enable the missing features for this website.', 'kirke-image-optimizer'); ?></li>
                    <li><?php \esc_html_e('When they confirm the changes, click Recheck server.', 'kirke-image-optimizer'); ?></li>
                    <li><?php \esc_html_e('If a new image format becomes available, optimize the affected images again to create the missing copies.', 'kirke-image-optimizer'); ?></li>
                </ol>
                <details>
                    <summary><?php \esc_html_e('Ready-to-send support message', 'kirke-image-optimizer'); ?></summary>
                    <label class="screen-reader-text" for="helios-host-message"><?php \esc_html_e('Message to hosting support', 'kirke-image-optimizer'); ?></label>
                    <textarea id="helios-host-message" class="large-text code" rows="7" readonly><?php echo \esc_textarea(self::support_message($report)); ?></textarea>
                </details>
            </div>
            <details class="helios-server-help">
                <summary><?php \esc_html_e('Managing the server yourself?', 'kirke-image-optimizer'); ?></summary>
                <p><?php \esc_html_e('Use the PHP version assigned to this website. The command line may use a different version. Kirke cannot install server packages.', 'kirke-image-optimizer'); ?></p>
                <details><summary>cPanel / WHM</summary>
                    <ol>
                        <li><?php \esc_html_e('Check the domain PHP version in MultiPHP Manager.', 'kirke-image-optimizer'); ?></li>
                        <li><?php \esc_html_e('In WHM → EasyApache 4 → Customize → PHP Extensions, install the required extensions for that version.', 'kirke-image-optimizer'); ?></li>
                        <li><?php \esc_html_e('For Imagick, also check WHM → Module Installers → PHP PECL. ImageMagick and its WebP/AVIF libraries may need installation by your host.', 'kirke-image-optimizer'); ?></li>
                    </ol>
                </details>
                <details><summary>Plesk</summary>
                    <ol>
                        <li><?php \esc_html_e('Open Tools & Settings → PHP Settings and select the website PHP version and handler.', 'kirke-image-optimizer'); ?></li>
                        <li><?php \esc_html_e('Enable the required extensions. If an extension or codec is not listed, ask your host to install it.', 'kirke-image-optimizer'); ?></li>
                    </ol>
                </details>
                <details><summary><?php \esc_html_e('Shared hosting', 'kirke-image-optimizer'); ?></summary>
                    <p><?php \esc_html_e('Use your PHP extension selector, if available. Otherwise, send the support message above to your host.', 'kirke-image-optimizer'); ?></p>
                </details>
                <p><?php \esc_html_e('After changing packages, reload the website PHP service if needed, then recheck here.', 'kirke-image-optimizer'); ?></p>
                <p><a href="https://make.wordpress.org/hosting/handbook/server-environment/#php-extensions"><?php \esc_html_e('WordPress PHP extension recommendations', 'kirke-image-optimizer'); ?></a> · <a href="https://docs.cpanel.net/ea4/php/how-to-locate-and-install-a-php-version-or-extension/">cPanel/WHM</a> · <a href="https://docs.plesk.com/en-US/obsidian/administrator-guide/web-hosting/php-management/php-extensions-and-settings.75811/">Plesk</a></p>
            </details>
            <?php endif; ?>
            <form method="post" action="<?php echo \esc_url(\admin_url('admin-post.php')); ?>">
                <input type="hidden" name="action" value="helios_server_recheck" />
                <?php \wp_nonce_field('helios_server_recheck'); ?>
                <p><button class="button button-secondary" type="submit"><?php \esc_html_e('Recheck server', 'kirke-image-optimizer'); ?></button></p>
            </form>
            <?php Support_Bundle::render($report); ?>
        </section>
        <?php
    }

    public static function support_message(array $report): string
    {
        /* translators: 1: website URL, 2: PHP version, 3: PHP handler. */
        $lines = [sprintf(__('Please check the PHP environment serving %1$s (PHP %2$s, handler %3$s).', 'kirke-image-optimizer'), \home_url('/'), PHP_VERSION, PHP_SAPI)];
        foreach ($report['issues'] as $check) {
            $lines[] = $check['label'] . ': ' . $check['fix'];
        }
        $lines[] = __('Please apply changes to this domain PHP version, reload its PHP service if needed, and confirm the extensions and codecs work in web requests. Preserve existing site settings.', 'kirke-image-optimizer');
        return \implode("\n", $lines);
    }
}
