<?php
/**
 * Plugin Name: Kirke Image Optimizer
 * Plugin URI: https://github.com/wpheroesgr/kirke-image-optimizer-public
 * Description: Advanced WordPress image optimization plugin. Converts images to modern formats (WebP/AVIF), compresses and optimizes media automatically on upload.
 * Version: 1.18.8
 * Requires at least: 6.8
 * Requires PHP: 7.4
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/old-licenses/gpl-2.0.html
 * Author: WPHeroes
 * Text Domain: kirke-image-optimizer
 * Domain Path: /languages
 */

namespace WPHeroes\Kirke;

\defined('ABSPATH') || exit;

const LEGACY_PLUGIN = 'helios-images/helios-images.php';

const PLUGIN_VERSION = '1.18.8';
const PLUGIN_FILE = __FILE__;
const PLUGIN_PATH = __DIR__ . '/';
\define(__NAMESPACE__ . '\\PLUGIN_URL', \plugin_dir_url(__FILE__));

require_once __DIR__ . '/includes/stoa/class-workspace.php';
\WPHeroes\Stoa\Admin\Workspace::register( 'helios', PLUGIN_URL );

if (! \class_exists('\\WPHeroes\\Stoa\\Admin\\Registry')) {
    require_once PLUGIN_PATH . 'includes/stoa/class-registry.php';
}
if (\is_readable(PLUGIN_PATH . 'includes/class-plugin-details.php')) {
    require_once PLUGIN_PATH . 'includes/class-plugin-details.php'; // Not part of the WordPress.org build.
}

require_once PLUGIN_PATH . 'includes/class-encoder.php';
require_once PLUGIN_PATH . 'includes/class-page-cache.php';
require_once PLUGIN_PATH . 'includes/class-backup-access.php';
require_once PLUGIN_PATH . 'includes/class-worker.php';
require_once PLUGIN_PATH . 'includes/class-converter.php';
require_once PLUGIN_PATH . 'includes/class-background-delivery.php';
require_once PLUGIN_PATH . 'includes/class-delivery-diagnostics.php';
require_once PLUGIN_PATH . 'includes/class-delivery-audit.php';
require_once PLUGIN_PATH . 'includes/class-delivery-baseline.php';
require_once PLUGIN_PATH . 'includes/class-responsive-cleanup.php';
require_once PLUGIN_PATH . 'includes/class-delivery.php';
require_once PLUGIN_PATH . 'includes/class-server-environment.php';
require_once PLUGIN_PATH . 'includes/class-support-bundle.php';
require_once PLUGIN_PATH . 'includes/class-site-health.php';
require_once PLUGIN_PATH . 'includes/class-replacement.php';
require_once PLUGIN_PATH . 'includes/class-existing-resize.php';
require_once PLUGIN_PATH . 'includes/class-existing-resize-admin.php';
require_once PLUGIN_PATH . 'includes/class-settings.php';
require_once PLUGIN_PATH . 'includes/class-settings-profile.php';
require_once PLUGIN_PATH . 'includes/class-migration-audit.php';
require_once PLUGIN_PATH . 'includes/class-migration-admin.php';
require_once PLUGIN_PATH . 'includes/class-first-run.php';
require_once PLUGIN_PATH . 'includes/class-external-paths.php';
require_once PLUGIN_PATH . 'includes/class-external-inventory.php';
require_once PLUGIN_PATH . 'includes/class-external-files.php';
require_once PLUGIN_PATH . 'includes/class-external-admin.php';
require_once PLUGIN_PATH . 'includes/class-dashboard.php';
require_once PLUGIN_PATH . 'includes/class-download-stats.php';
require_once PLUGIN_PATH . 'includes/class-library-index.php';
require_once PLUGIN_PATH . 'includes/class-library-history.php';
require_once PLUGIN_PATH . 'includes/class-library-references.php';
require_once PLUGIN_PATH . 'includes/class-library-review.php';
require_once PLUGIN_PATH . 'includes/class-rest.php';
require_once PLUGIN_PATH . 'includes/class-abilities.php';
require_once PLUGIN_PATH . 'includes/class-size-usage.php';

function activate(bool $network_wide = false): void
{
    if (\is_plugin_active(LEGACY_PLUGIN)) {
        stop_legacy_activation();
    }
    if ($network_wide && \is_multisite()) {
        foreach (\get_sites(['fields' => 'ids', 'number' => 0]) as $site_id) {
            if (\in_array(LEGACY_PLUGIN, (array) \get_blog_option((int) $site_id, 'active_plugins', []), true)) {
                stop_legacy_activation();
            }
        }
    }
    if (! \get_option(Settings::OPTION_NAME)) {
        $defaults = Settings::defaults();
        $defaults['enable_avif'] = empty(Converter::get_capabilities()['avif']) ? 0 : 1;
        \add_option(Settings::OPTION_NAME, $defaults);
    }
    (new Delivery())->sync_rewrite_rules();
}

function deactivate(): void
{
    if (\defined('HELIOS_IMAGES_VERSION')) {
        return;
    }
    Delivery::write_rules(Backup_Access::apache_rules()); // Backups stay on disk, so they stay private.
    Page_Cache::purge();
    \wp_unschedule_hook(Settings::BULK_HOOK);
    \wp_unschedule_hook(Settings::BULK_WATCHDOG);
    \wp_unschedule_hook(Converter::UPLOAD_HOOK);
    \wp_unschedule_hook(Download_Stats::HOOK);
    \wp_unschedule_hook(Library_History::HOOK);
}

function bootstrap(): void
{
    static $bootstrapped = false;

    if ($bootstrapped || \defined('HELIOS_IMAGES_VERSION')) {
        return;
    }

    $bootstrapped = true;

    $converter = new Converter();
    $settings  = new Settings($converter);

    $converter->register_hooks();
    $settings->register_hooks();
    (new Settings_Profile($settings))->register();
    Migration_Admin::register();
    (new First_Run($converter))->register();
    External_Admin::register();
    (new Dashboard($settings))->register_hooks();
    (new Download_Stats())->register_hooks();
    Library_Review::register();
    Library_History::register();
    (new Size_Usage())->register();
    \add_action('rest_api_init', [new Rest($converter, $settings), 'register']);
    Abilities::register();
    (new Delivery())->register_hooks();
    (new Delivery_Diagnostics())->register_hooks();
    Page_Cache::register();
    Queue_Policy::register();
    (new Delivery_Audit())->register();
    Responsive_Cleanup::register();
    (new Backup_Access($converter))->register_hooks();
    (new Site_Health())->register_hooks();
    (new Server_Environment())->register_hooks();
    Support_Bundle::register();
    (new Replacement())->register_hooks();
    Existing_Resize_Admin::register();
    if (\class_exists(Plugin_Details::class)) {
        (new Plugin_Details())->register_hooks();
    }
    if (\defined('WP_CLI') && \WP_CLI) {
        require_once PLUGIN_PATH . 'includes/class-cli-command.php';
        \WP_CLI::add_command('helios', new Cli_Command($converter, $settings));
        require_once PLUGIN_PATH . 'includes/class-external-cli.php';
        \WP_CLI::add_command('helios folders', new External_CLI());
    }
    \add_action('init', static function () use ($settings): void {
        // Bundle Greek as a fallback in both builds; WordPress language packs can supply other locales.
        $translation = PLUGIN_PATH . 'languages/kirke-image-optimizer-' . \determine_locale() . '.mo';
        if (\is_readable($translation)) {
            \load_textdomain('kirke-image-optimizer', $translation);
        }
        register_stoa_module($settings); // Translated labels must not be built before init.
    }, -1);
}

function register_stoa_module(Settings $settings): void
{
    if (! \class_exists('\\WPHeroes\\Stoa\\Admin\\Registry') || ! \method_exists('\\WPHeroes\\Stoa\\Admin\\Registry', 'supports') || ! \WPHeroes\Stoa\Admin\Registry::supports(1)) {
        return;
    }

    \WPHeroes\Stoa\Admin\Registry::boot(PLUGIN_URL . 'assets/css/stoa-admin.css');
    $supportsBasename = \defined('WPHeroes\Stoa\Admin\Registry::SUPPORTS_MODULE_BASENAME');
    if (!$supportsBasename) {
        // An older companion registered the suite first and only recognizes the legacy basename.
        \add_action('admin_menu', static function () use ($settings): void {
            global $submenu;
            if (! \in_array(Settings::PAGE_SLUG, \array_column($submenu['wph-stoa'] ?? [], 2), true)) {
                $title = __('Kirke Image Optimizer', 'kirke-image-optimizer');
                \add_submenu_page('wph-stoa', $title, $title, 'manage_options', Settings::PAGE_SLUG, [$settings, 'render_page']);
            }
            \remove_submenu_page('wph-stoa', 'wph-stoa-inactive-helios');
        }, 100);
    }
    \WPHeroes\Stoa\Admin\Registry::register([
        'api_version' => 1, 'id' => 'helios', 'label' => 'Kirke Image Optimizer', 'menu_title' => 'Kirke',
        'basename' => \plugin_basename(PLUGIN_FILE),
        'description' => __('Local image conversion, delivery modes, and optimization controls.', 'kirke-image-optimizer'),
        'capability' => 'manage_options', 'page_slug' => Settings::PAGE_SLUG,
        'settings_url' => \admin_url('admin.php?page=' . Settings::PAGE_SLUG),
        'render_callback' => [$settings, 'render_page'], 'order' => 50,
        'legacy_parent' => $supportsBasename ? 'upload.php' : '', 'legacy_slug' => Settings::PAGE_SLUG,
    ]);
}

function stop_legacy_activation(): void
{
    \wp_die(\esc_html__('Deactivate the other installation of Kirke Image Optimizer first. You can switch installations without deleting either plugin.', 'kirke-image-optimizer'));
}

function protect_legacy_data(string $plugin): void
{
    if (LEGACY_PLUGIN === $plugin) {
        \wp_die(\esc_html__('The old installation shares settings and image records with Kirke. Leave it inactive or ask your host to remove only its plugin files.', 'kirke-image-optimizer'));
    }
}

\add_action('activate_' . LEGACY_PLUGIN, __NAMESPACE__ . '\\stop_legacy_activation', 0);
\add_action('pre_uninstall_plugin', __NAMESPACE__ . '\\protect_legacy_data');
\register_deactivation_hook(__FILE__, __NAMESPACE__ . '\\deactivate');
\register_activation_hook(__FILE__, __NAMESPACE__ . '\\activate');
\add_action('plugins_loaded', __NAMESPACE__ . '\\bootstrap');
