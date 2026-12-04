<?php

namespace WPHeroes\Helios;

\defined('ABSPATH') || exit;

/**
 * Original backups may contain location data, so visitors must not open them.
 * Rules alone prove nothing: access is tested with real requests.
 */
class Backup_Access
{
    public const STATUS_OPTION = 'helios_images_backup_access';
    private const VERSION_OPTION = 'helios_images_rules_version';
    private const PROBE = 'helios-access-check';

    private Converter $converter;

    public function __construct(Converter $converter)
    {
        $this->converter = $converter;
    }

    public function register_hooks(): void
    {
        \add_action('admin_init', [$this, 'maybe_upgrade']);
        \add_action('wp_ajax_helios_backup_image', [$this, 'ajax_backup_image']);
    }

    /** Plugin updates do not run the activation hook. */
    public function maybe_upgrade(): void
    {
        if (! \wp_doing_ajax() && \current_user_can('manage_options') && HELIOS_IMAGES_VERSION !== \get_option(self::VERSION_OPTION)) {
            \update_option(self::VERSION_OPTION, HELIOS_IMAGES_VERSION, true);
            (new Delivery())->sync_rewrite_rules();
        }
    }

    /** @return array<int, string> */
    public static function apache_rules(): array
    {
        return [
            '<FilesMatch "(?i)(?:^\\.helios-tmp-|(?:-helios-original\.(?:jpe?g|png|webp|gif)|\.helios-(?:state\.json|lock))$)">',
            '<IfModule mod_authz_core.c>',
            'Require all denied',
            '</IfModule>',
            '<IfModule !mod_authz_core.c>',
            'Order allow,deny',
            'Deny from all',
            '</IfModule>',
            '</FilesMatch>',
        ];
    }

    public static function nginx_rule(): string
    {
        $path = \str_replace('.', '\\.', (string) \wp_parse_url((string) \wp_get_upload_dir()['baseurl'], PHP_URL_PATH));

        return "# server block: place above any other location that matches image extensions\nlocation ~* ^" . $path . "/(?:.*/)?\\.helios-tmp-[^/]+$ {\n    deny all;\n}\nlocation ~* ^" . $path . "/.+(-helios-original\\.(jpe?g|png|webp|gif)|\\.helios-(state\\.json|lock))\$ {\n    deny all;\n}\n";
    }

    /** The rule an owner can add by hand, for the server they are on. */
    public static function manual_rule(): string
    {
        return Delivery::server_supports_htaccess() ? \implode("\n", self::apache_rules()) : self::nginx_rule();
    }

    public static function confirmed(): bool
    {
        $stored = \get_option(self::STATUS_OPTION, []);

        return \is_array($stored) && ! empty($stored['confirmed']);
    }

    public static function status(): string
    {
        $stored = \get_option(self::STATUS_OPTION, []);

        return \is_array($stored) && isset($stored['status']) ? (string) $stored['status'] : 'unknown';
    }

    /**
     * protected, exposed, broken (ordinary uploads fail), unreachable (the site cannot request itself) or unknown.
     */
    public static function check(): string
    {
        $uploads = \wp_get_upload_dir();
        $directory = \rtrim((string) $uploads['basedir'], '/');
        $token = \wp_generate_password(12, false);
        $open = self::PROBE . '-' . $token . '.txt';
        $secret = self::PROBE . '-' . $token . '-helios-original.png';
        $status = 'unknown';
        if (\is_dir($directory) && false !== \file_put_contents($directory . '/' . $open, $token) && false !== \file_put_contents($directory . '/' . $secret, $token)) {
            $base = \rtrim((string) $uploads['baseurl'], '/') . '/';
            $allowed = self::request($base . $open, $token);
            $denied = self::request($base . $secret, $token);
            if (0 === $allowed['code']) {
                $status = 'unreachable';
            } elseif ($allowed['code'] >= 500) {
                $status = 'broken';
            } elseif ($allowed['match']) {
                // Only trust the result when the same route can fetch an ordinary file.
                $status = $denied['match'] ? 'exposed' : (\in_array($denied['code'], [401, 403, 404], true) ? 'protected' : 'unknown');
            }
        }
        foreach ([$open, $secret] as $name) {
            \wp_delete_file($directory . '/' . $name);
        }
        // A confirmed rule stays trusted through outages until a check proves otherwise.
        $confirmed = 'protected' === $status || (\in_array($status, ['unreachable', 'unknown'], true) && self::confirmed());
        \update_option(self::STATUS_OPTION, ['status' => $status, 'confirmed' => $confirmed, 'time' => \time()], false);

        return $status;
    }

    /** @return array{code: int, match: bool} */
    private static function request(string $url, string $token): array
    {
        $response = \wp_remote_get($url, [
            'timeout'     => 3,
            'redirection' => 2,
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core filter for loopback requests.
            'sslverify'   => (bool) \apply_filters('https_local_ssl_verify', false),
        ]);
        if (\is_wp_error($response)) {
            return ['code' => 0, 'match' => false];
        }

        return ['code' => (int) \wp_remote_retrieve_response_code($response), 'match' => \trim((string) \wp_remote_retrieve_body($response)) === $token];
    }

    public static function image_url(int $attachmentId, bool $undecided = false): string
    {
        return \add_query_arg(($undecided ? ['undecided' => 1] : []) + [
            'action'   => 'helios_backup_image',
            'id'       => $attachmentId,
            '_wpnonce' => \wp_create_nonce('helios-backup-' . $attachmentId),
        ], \admin_url('admin-ajax.php'));
    }

    public static function comparison_url(int $id, string $format): string
    {
        return \add_query_arg(['preview' => $format], self::image_url($id));
    }

    /** Streams one original to a signed-in user who may edit that image. */
    public function ajax_backup_image(): void
    {
        $id = isset($_GET['id']) ? \absint($_GET['id']) : 0;
        if (! $id || ! \check_ajax_referer('helios-backup-' . $id, '_wpnonce', false) || ! \current_user_can('edit_post', $id)) {
            \wp_die('', '', ['response' => 403]);
        }
        $preview = isset($_GET['preview']) ? \sanitize_key(\wp_unslash($_GET['preview'])) : '';
        $file = '' !== $preview ? $this->converter->comparison_file($id, $preview)
            : (isset($_GET['undecided']) ? $this->converter->get_undecided_backup_file($id) : $this->converter->get_backup_file($id));
        $type = '' !== $file ? (string) (Encoder::image_info($file)['mime'] ?? '') : '';
        if (! \in_array($type, '' !== $preview ? \array_merge(Converter::MIME_TYPES, ['image/avif']) : Converter::MIME_TYPES, true)) {
            \wp_die('', '', ['response' => 404]);
        }
        while (\ob_get_level() > 0) {
            \ob_end_clean();
        }
        \header('Content-Type: ' . $type);
        \header('Content-Length: ' . (string) \filesize($file));
        \header('Cache-Control: private, no-store');
        \header('X-Content-Type-Options: nosniff');
        \header('Content-Disposition: inline; filename="original"');
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- Streams a verified local image without loading it into memory.
        \readfile($file);
        exit;
    }
}
