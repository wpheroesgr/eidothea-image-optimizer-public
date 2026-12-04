<?php
/**
 * Shared presentation only, without writes or external requests.
 *
 * @package WPHeroes\Stoa
 */

namespace WPHeroes\Stoa\Admin;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( __NAMESPACE__ . '\\Workspace', false ) ) {
	/** Shared, independently bundled presentation controller. */
	final class Workspace {
		/** Stylesheet contract version. */
		const VERSION = '1.0.3';
		/**
		 * Bundled stylesheet providers keyed by module ID.
		 *
		 * @var array
		 */
		private static $providers = array();

		/**
		 * Whether shared hooks are installed.
		 *
		 * @var bool
		 */
		private static $booted = false;

		/**
		 * Register a local, plugin-owned asset provider.
		 *
		 * @param string $id Module ID.
		 * @param string $url Plugin base URL.
		 * @return void
		 */
		public static function register( $id, $url ) {
			self::$providers[ $id ] = $url;
			if ( self::$booted ) {
				return;
			}
			self::$booted = true;
			add_filter( 'admin_body_class', array( __CLASS__, 'body_class' ) );
			add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ), 100 );
		}

		/**
		 * Match trusted WP screen IDs, not arbitrary URL substrings.
		 *
		 * @param string $screen_id WordPress screen ID.
		 * @return string
		 */
		public static function module_for_screen( $screen_id ) {
			$routes = array(
				'argus'    => array( 'argus-seo', 'argus-seo-settings', 'argus-seo-history', 'argus-seo-suggestions', 'argus-seo-logs', 'argus-seo-debug' ),
				'papyron'  => array( 'papyron-settings', 'papyron-migration' ),
				'calliope' => array( 'calliope-settings' ),
				'hermes'   => array( 'hermes-notifications' ),
				'helios'   => array( 'helios-images' ),
			);
			foreach ( $routes as $module => $slugs ) {
				if ( ! isset( self::$providers[ $module ] ) ) {
					continue;
				}
				foreach ( $slugs as $slug ) {
					foreach ( array( 'stoa_page_', 'admin_page_', 'settings_page_', 'woocommerce_page_' ) as $prefix ) {
						if ( $screen_id === $prefix . $slug ) {
							return $module;
						}
					}
				}
			}
			if ( 'toplevel_page_wph-stoa' === $screen_id ) {
				return 'suite';
			}
			return '';
		}

		/**
		 * Resolve the current presentation scope.
		 *
		 * @return string
		 */
		private static function current_module() {
			$screen = get_current_screen();
			return $screen ? self::module_for_screen( $screen->id ) : '';
		}

		/**
		 * Preserve existing classes and append scoped presentation classes.
		 *
		 * @param string $classes Existing body classes.
		 * @return string
		 */
		public static function body_class( $classes ) {
			$module = self::current_module();
			return $classes . ( '' !== $module ? ' stoa-workspace stoa-workspace--' . $module : '' );
		}

		/**
		 * Enqueue identical local assets only on suite screens.
		 *
		 * @return void
		 */
		public static function enqueue() {
			if ( '' === self::current_module() || empty( self::$providers ) ) {
				return;
			}
			// All providers bundle identical bytes. Deterministic owner, no load-order choice.
			$providers = self::$providers;
			ksort( $providers );
			$base = reset( $providers );
			if ( 'suite' === self::current_module() ) {
				wp_enqueue_style( 'wph-stoa-workspace-hub', $base . 'assets/css/stoa-admin.css', array(), self::VERSION );
			}
			wp_enqueue_style( 'wph-stoa-workspace', $base . 'assets/css/stoa-workspace.css', array(), self::VERSION );
		}
	}
}
