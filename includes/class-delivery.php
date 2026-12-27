<?php

namespace WPHeroes\Eidothea;

\defined('ABSPATH') || exit;

/** Serves WebP/AVIF copies through <picture> markup or server rewrite rules. */
class Delivery
{
    private const MARKER = 'Helios Image Optimizer';

    /** @var array<int, array<string, mixed>> */
    private array $cache = [];
    private ?array $page_files = null;

    public function register_hooks(): void
    {
        \add_filter('wp_get_attachment_image', [$this, 'filter_attachment_image'], 20, 3);
        \add_filter('wp_content_img_tag', [$this, 'filter_content_image'], 20, 3);
        \add_action('template_redirect', [$this, 'start_page_buffer'], 1);
        \add_action('update_option_' . Settings::OPTION_NAME, [$this, 'sync_rewrite_rules'], 10, 0);
        \add_action('add_option_' . Settings::OPTION_NAME, [$this, 'sync_rewrite_rules'], 10, 0);
    }

    public function filter_attachment_image(string $html, int $attachmentId, $size = 'thumbnail'): string
    {
        return $this->picture($html, $attachmentId);
    }

    public function filter_content_image(string $html, string $context, int $attachmentId): string
    {
        return $this->picture($html, $attachmentId);
    }

    /** Page builders print their own <img> tags, so the finished page is checked once more. */
    public function start_page_buffer(): void
    {
        $editing = \is_preview() || \is_customize_preview() || isset($_GET['elementor-preview']) || isset($_GET['fl_builder']) || isset($_GET['et_fb']) || isset($_GET['bricks']) || isset($_GET['ct_builder']); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Presence check only.
        if ($editing || 'picture' !== Settings::delivery_mode() || \is_feed() || \is_embed() || \is_robots() || \is_trackback() || ! \apply_filters('helios_images_page_buffer', true)) {
            return;
        }
        if (\function_exists('wp_should_output_buffer_template_for_enhancement')) {
            \add_filter('wp_template_enhancement_output_buffer', [$this, 'filter_page']);
        }
    }

    public function filter_page(string $page): string
    {
        $this->page_files = [];
        try {
            return $this->rewrite_page($page);
        } finally {
            $this->page_files = null;
        }
    }

    private function rewrite_page(string $page): string
    {
        if (false === \stripos(\substr($page, 0, 1000), '<html') || false === \stripos($page, '</html>')) {
            return $page; // JSON, XML, partial or streamed output.
        }
        if (Settings::is_enabled('inline_backgrounds')) {
            $page = (new Background_Delivery())->filter_page($page, function (string $url, string $format, ?int &$size = null): string {
                $bytes = 0;
                $variant = $this->disk_variant_url($url, $format, $bytes);
                $size = $bytes;
                return $variant;
            });
        }
        $hasPictures = false;
        // Existing pictures and raw text elements are matched first and left exactly as they are.
        $result = \preg_replace_callback(
            '#<(picture|script|style|textarea|noscript|template|svg)\b.*?</\1\s*>|<!--.*?-->|<img\b(?:[^>"\']++|"[^"]*"|\'[^\']*\')*>#is',
            function (array $match) use (&$hasPictures): string {
                $html = 0 === \stripos($match[0], '<img') ? $this->build_picture($match[0], null) : $match[0];
                if (0 === \strpos($html, '<picture class="helios-picture"')) {
                    $hasPictures = true;
                }
                return $html;
            },
            $page
        );

        if (\is_string($result) && $hasPictures && false !== \stripos($result, '</body>') && false === \strpos($result, 'id="helios-images-picture-js"')) {
            \wp_enqueue_script('helios-images-picture', PLUGIN_URL . 'assets/js/picture.js', [], PLUGIN_VERSION, ['strategy' => 'defer', 'in_footer' => true]);
            // Footer has already been rendered; build its conditional tag through WP so
            // wp_script_attributes filters (including CSP nonces) still apply.
            $script = \wp_get_script_tag(['id' => 'helios-images-picture-js', 'src' => PLUGIN_URL . 'assets/js/picture.js?ver=' . PLUGIN_VERSION, 'defer' => true]);
            $result = (string) \preg_replace_callback('~</body>~i', static function () use ($script): string { return $script . '</body>'; }, $result, 1);
        }
        return \is_string($result) ? $result : $page;
    }

    private function picture(string $html, int $attachmentId): string
    {
        if (
            $attachmentId < 1
            || '' === $html
            || 'picture' !== Settings::delivery_mode()
            || false !== \strpos($html, '<picture')
            || false !== \strpos($html, ' data-helios=')
            || \is_admin()
            || \is_feed()
            || (\defined('REST_REQUEST') && REST_REQUEST)
        ) {
            return $html;
        }
        $variants = $this->variants($attachmentId);

        $result = [] === $variants ? $html : $this->build_picture($html, $variants);
        if ($result !== $html && \function_exists('wp_enqueue_script')) {
            // Attachment markup can render even when the template buffer is disabled.
            \wp_enqueue_script('helios-images-picture', PLUGIN_URL . 'assets/js/picture.js', [], PLUGIN_VERSION, ['strategy' => 'defer', 'in_footer' => true]);
        }
        return $result;
    }

    /** @param array<string, mixed>|null $variants Null reads availability from disk. */
    private function build_picture(string $html, ?array $variants): string
    {
        // Builders may sanitise our <picture> away and leave the marked <img> behind.
        $original = $html;
        $html = (string) \preg_replace('/\sdata-helios="[^"]*"/', '', $html);
        $candidates = $this->attribute($html, 'srcset');
        if ('' === $candidates) {
            $candidates = $this->attribute($html, 'src');
        }
        $sizes = $this->attribute($html, 'sizes');
        $sources = [];
        $bytes = [];
        $efficient = Settings::is_enabled('efficient_formats');
        foreach (['avif', 'webp'] as $format) {
            if (! Settings::is_enabled('enable_' . $format)) {
                continue;
            }
            $size = 0;
            $srcset = $this->variant_srcset($candidates, $variants, $format, $efficient, $size);
            if ('' !== $srcset) {
                $bytes[$format] = $size;
                $sources[$format] = \sprintf(
                    '<source type="image/%1$s" srcset="%2$s"%3$s />',
                    $format,
                    \esc_attr($srcset),
                    '' !== $sizes ? ' sizes="' . \esc_attr($sizes) . '"' : ''
                );
            }
        }
        if ([] === $sources) {
            return $original;
        }

        if ($efficient) {
            \asort($bytes, SORT_NUMERIC);
            $sources = \array_replace($bytes, $sources);
        }
        $sources = \implode('', $sources);

        // Shortcode and block output passes through the content filter again as a bare <img>.
        $name = \wp_basename((string) \strtok($this->attribute($html, 'src'), '?#'));
        $html = (string) \preg_replace_callback('/<img\b/i', static function () use ($name): string {
            return '<img data-helios="' . \esc_attr($name) . '"';
        }, $html, 1);

        // display:contents keeps theme selectors and flex/grid layouts working as if unwrapped.
        return '<picture class="helios-picture" style="display:contents">' . $sources . $html . '</picture>';
    }

    /**
     * Keep every responsive candidate. Sizes without a smaller copy keep their
     * original URL: browsers sniff the bytes, so mixing formats is safe.
     *
     * @param array<string, mixed>|null $variants
     */
    private function variant_srcset(string $candidates, ?array $variants, string $format, bool $efficient, int &$total): string
    {
        $output = [];
        $found = false;
        foreach (\preg_split('/,\s+/', \trim($candidates)) ?: [] as $candidate) {
            $parts = \preg_split('/\s+/', \trim($candidate), 2) ?: [];
            $url = (string) ($parts[0] ?? '');
            if ('' === $url) {
                continue;
            }
            $size = 0;
            $variant = $this->candidate_url($url, $variants, $format, $size);
            if ('' !== $variant) {
                $found = true;
                $total += $size;
            } elseif ($efficient) {
                // A typed source must have that format for every responsive candidate.
                return '';
            } elseif ('avif' === $format && Settings::is_enabled('enable_webp')) {
                // Keep a modern fallback for sizes without an AVIF copy.
                $variant = $this->candidate_url($url, $variants, 'webp');
            }
            $output[] = \trim(('' !== $variant ? $variant : $url) . ' ' . ($parts[1] ?? ''));
        }

        return $found ? \implode(', ', $output) : '';
    }

    /** @param array<string, mixed>|null $variants Null reads availability from disk. */
    private function candidate_url(string $url, ?array $variants, string $format, int &$bytes = 0): string
    {
        return null === $variants ? $this->disk_variant_url($url, $format, $bytes) : $this->variant_url($url, $variants, $format, $bytes);
    }

    /** @param array<string, mixed> $variants */
    private function variant_url(string $url, array $variants, string $format, int &$bytes): string
    {
        $path = (string) \strtok($url, '?#');
        $name = \rawurldecode(\wp_basename($path));
        $entry = $variants['files'][$name] ?? null;
        $withoutScheme = (string) \preg_replace('#^https?:#i', '', $path);
        if (! \is_array($entry) || empty($entry[$format]) || 0 !== \strpos($withoutScheme, $variants['url']) || false !== \strpos(\substr($withoutScheme, \strlen($variants['url'])), '/')) {
            return '';
        }
        $file = $variants['dir'] . $name;
        // Two cheap stats guard against regenerated thumbnails and removed copies.
        if (@\filesize($file) !== (int) $entry['b'] || @\filesize($file . '.helios.' . $format) !== (int) $entry[$format]) {
            return '';
        }

        $bytes = (int) $entry[$format];
        return $path . '.helios.' . $format . \substr($url, \strlen($path));
    }

    /** Uploads only. A copy older than its image belongs to a previous picture and is ignored. */
    public function disk_variant_url(string $url, string $format, int &$bytes = 0): string
    {
        $path = (string) \strtok($url, '?#');
        $uploads = \wp_get_upload_dir();
        $base = (string) \preg_replace('#^https?:#i', '', \rtrim((string) $uploads['baseurl'], '/') . '/');
        $relativeBase = (string) \wp_parse_url((string) $uploads['baseurl'], PHP_URL_PATH) . '/';
        $candidate = (string) \preg_replace('#^https?:#i', '', $path);
        if (0 === \strpos($candidate, $base)) {
            $relative = \substr($candidate, \strlen($base));
        } elseif (0 === \strpos($candidate, $relativeBase) && 0 !== \strpos($candidate, '//')) {
            $relative = \substr($candidate, \strlen($relativeBase));
        } else {
            return '';
        }
        $relative = \rawurldecode($relative);
        if (! \preg_match('/\.(?:jpe?g|png|webp|gif)$/i', $relative) || false !== \strpos($relative, "\0") || false !== \strpos($relative, '\\') || \in_array('..', \explode('/', $relative), true)) {
            return '';
        }
        $file = \rtrim((string) $uploads['basedir'], '/') . '/' . $relative;
        $source = $this->page_files[$file] ?? null;
        if (null === $source) {
            $source = $this->read_delivery_source($file);
            if (null !== $this->page_files && \count($this->page_files) < 512) {
                $this->page_files[$file] = $source;
            }
        }
        if (false === $source) {
            return '';
        }

        $size = $source['variants'][$format] ?? null;
        if (null === $size) {
            $variant = $file . '.helios.' . $format;
            $written = @\filemtime($variant);
            $size = $written && $written >= $source['mtime'] ? (int) @\filesize($variant) : 0;
            if ($size >= $source['bytes']) {
                $size = 0;
            }
            if (isset($this->page_files[$file])) {
                $this->page_files[$file]['variants'][$format] = $size;
            }
        }
        if ($size <= 0) {
            return '';
        }

        $bytes = $size;
        return $path . '.helios.' . $format . \substr($url, \strlen($path));
    }

    /** @return array{mtime:int,bytes:int,variants:array<string,int>}|false */
    private function read_delivery_source(string $file)
    {
        $state_path = Converter::state_path($file);
        if ('' === $state_path || \is_link($state_path)) {
            return false;
        }
        if (\is_file($state_path) && \filesize($state_path) < 65536) {
            $state = \json_decode((string) \file_get_contents($state_path), true);
            if (!empty($state['replacement_pending'])) {
                return false;
            }
        }
        $mtime = @\filemtime($file);
        $bytes = (int) @\filesize($file);
        return $mtime && $bytes > 0 ? ['mtime' => $mtime, 'bytes' => $bytes, 'variants' => []] : false;
    }

    /** @return array<string, mixed> */
    private function variants(int $attachmentId): array
    {
        if (isset($this->cache[$attachmentId])) {
            return $this->cache[$attachmentId];
        }
        if (\get_post_meta($attachmentId, '_helios_replace_journal', true)) return [];
        $files = \get_post_meta($attachmentId, Converter::VARIANTS_META_KEY, true);
        $attached = (string) \get_post_meta($attachmentId, '_wp_attached_file', true);
        $this->cache[$attachmentId] = [];
        if (\is_array($files) && [] !== $files && '' !== $attached && false === \strpos($attached, '..') && '/' !== $attached[0]) {
            $uploads = \wp_get_upload_dir();
            $folder = \dirname($attached);
            $folder = '.' === $folder ? '/' : '/' . $folder . '/';
            $this->cache[$attachmentId] = [
                'files' => $files,
                'dir'   => \rtrim((string) $uploads['basedir'], '/') . $folder,
                'url'   => (string) \preg_replace('#^https?:#i', '', \rtrim((string) $uploads['baseurl'], '/') . $folder),
            ];
        }

        return $this->cache[$attachmentId];
    }

    private function attribute(string $html, string $name): string
    {
        return \preg_match('/<img\b[^>]*\s' . $name . '=(["\'])(.*?)\1/is', $html, $match) ? \html_entity_decode($match[2], ENT_QUOTES) : '';
    }

    public static function server_supports_htaccess(): bool
    {
        $software = isset($_SERVER['SERVER_SOFTWARE']) ? \strtolower(\sanitize_text_field(\wp_unslash($_SERVER['SERVER_SOFTWARE']))) : '';

        return false !== \strpos($software, 'apache') || false !== \strpos($software, 'litespeed');
    }

    /** Keep uploads/.htaccess in line with the chosen mode; other rules in the file are preserved. */
    public function sync_rewrite_rules(bool $probe = true): bool
    {
        \wp_cache_delete(Settings::OPTION_NAME, 'options');
        Page_Cache::request_purge();

        $privacy = Backup_Access::apache_rules();
        $delivery = 'rewrite' === Settings::delivery_mode() ? self::apache_rules() : self::mime_rules();
        $written = self::write_rules(\array_merge($privacy, $delivery));
        if ($probe && 'broken' === Backup_Access::check() && $written) {
            // Recover from a server rejecting optional delivery rules while retaining backup protection.
            self::write_rules($privacy);
            Backup_Access::check();
            return false;
        }

        return $written;
    }

    /** True only when the delivery rules are really in the file, not merely requested. */
    public static function rules_written(): bool
    {
        if (!\function_exists('extract_from_markers') && \is_admin()) {
            require_once ABSPATH . 'wp-admin/includes/misc.php';
        }
        if (!\function_exists('extract_from_markers')) {
            return false;
        }
        $file = \rtrim((string) \wp_get_upload_dir()['basedir'], '/') . '/.htaccess';

        return (bool) \preg_grep('/^RewriteCond %\{HTTP_ACCEPT\} image\//', \extract_from_markers($file, self::MARKER));
    }

    /** @param array<int, string> $rules */
    public static function write_rules(array $rules): bool
    {
        $uploads = \wp_get_upload_dir();
        $file = \rtrim((string) $uploads['basedir'], '/') . '/.htaccess';
        if (! \file_exists($file) && [] === $rules) {
            return true;
        }
        if (\is_link($file)) {
            return false;
        }
        if (!\function_exists('insert_with_markers') && \is_admin()) {
            require_once ABSPATH . 'wp-admin/includes/misc.php';
        }
        if (!\function_exists('insert_with_markers')) {
            return false;
        }
        if ([] === $rules && [] === \extract_from_markers($file, self::MARKER)) {
            return true;
        }

        return (bool) \insert_with_markers($file, self::MARKER, $rules);
    }

    /** @return array<int, string> */
    public static function mime_rules(): array
    {
        return ['<IfModule mod_mime.c>', 'AddType image/webp .webp', 'AddType image/avif .avif', '</IfModule>'];
    }

    public static function apache_rules(): array
    {
        $rules = \array_merge(self::mime_rules(), ['<IfModule mod_rewrite.c>', 'RewriteEngine On']);
        foreach (['avif', 'webp'] as $format) {
            if (Settings::is_enabled('enable_' . $format)) {
                $rules[] = 'RewriteCond %{HTTP_ACCEPT} image/' . $format;
                $rules[] = 'RewriteCond %{REQUEST_FILENAME}.helios.' . $format . ' -f';
                $rules[] = 'RewriteRule ^(.+\.(?:jpe?g|png|webp|gif))$ $1.helios.' . $format . ' [NC,T=image/' . $format . ',L]';
            }
        }

        return \array_merge($rules, ['</IfModule>', '<IfModule mod_headers.c>', '<FilesMatch "\.(?i:jpe?g|png|webp|gif|avif)$">', 'Header merge Vary Accept', '</FilesMatch>', '</IfModule>']);
    }

    public static function nginx_rules(): string
    {
        $path = \str_replace('.', '\\.', (string) \wp_parse_url((string) \wp_get_upload_dir()['baseurl'], PHP_URL_PATH));
        $avif = Settings::is_enabled('enable_avif') ? "    \"~image/avif\" \".helios.avif\";\n" : '';
        $webp = Settings::is_enabled('enable_webp') ? "    \"~image/webp\" \".helios.webp\";\n" : '';
        $fallback = Settings::is_enabled('enable_webp') ? "map \$http_accept \$helios_second {\n    default \"\";\n{$webp}}\n" : "map \$http_accept \$helios_second {\n    default \"\";\n}\n";

        return Backup_Access::nginx_rule() . "\n# http block\nmap \$http_accept \$helios_first {\n    default \"\";\n{$avif}{$webp}}\n{$fallback}\n# server block: place above any other location that matches image extensions, because nginx uses the first match\nlocation ~* ^" . $path . "/.+\\.(jpe?g|png|webp|gif)\$ {\n    expires 30d;\n    add_header Vary Accept;\n    try_files \$uri\$helios_first \$uri\$helios_second \$uri =404;\n}";
    }
}
