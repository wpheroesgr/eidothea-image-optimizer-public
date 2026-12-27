<?php
/**
 * Shared, dependency-free Stoa admin registry.
 *
 * Every Stoa member ships the same file. The first compatible copy loaded owns
 * the registry, so no sixth/core plugin is required.
 *
 * @package WPHeroes\Stoa
 */

namespace WPHeroes\Stoa\Admin;

defined( 'ABSPATH' ) || exit;

/** Registers suite navigation without coupling plugin lifecycles. */
final class Registry {
	const API_VERSION   = 1;
	const ASSET_VERSION = '3.0.0-workspace';
	const PARENT_SLUG   = 'wph-stoa';
	const TEXT_DOMAIN   = 'eidothea-image-optimizer';
	const SUPPORTS_MODULE_BASENAME = true;

	/**
	 * Registered module descriptors.
	 *
	 * @var array
	 */
	private static $modules = array();
	/**
	 * Whether hooks are registered.
	 *
	 * @var bool
	 */
	private static $booted = false;
	/**
	 * Local stylesheet URL.
	 *
	 * @var string
	 */
	private static $asset_url = '';
	/**
	 * Cached installed module descriptors.
	 *
	 * @var array|null
	 */
	private static $installed_modules = null;

	/**
	 * Check the registry API version.
	 *
	 * @param int $version Requested version.
	 * @return bool
	 */
	public static function supports( $version ) {
		return self::API_VERSION === (int) $version;
	}

	/**
	 * Register shared hooks once.
	 *
	 * @param string $asset_url Local stylesheet URL.
	 * @return bool
	 */
	public static function boot( $asset_url = '' ) {
		if ( ! self::supports( 1 ) ) {
			return false;
		}

		if ( '' === self::$asset_url && is_string( $asset_url ) ) {
			self::$asset_url = $asset_url;
		}

		if ( self::$booted ) {
			return true;
		}

		self::$booted = true;
		add_action( 'init', array( __CLASS__, 'load_translations' ), 0 );
		add_action( 'admin_menu', array( __CLASS__, 'register_menu' ), 99 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ) );
		return true;
	}

	/**
	 * Load bundled suite translations.
	 *
	 * @return void
	 */
	public static function load_translations() {
		$locale  = function_exists( 'get_user_locale' ) ? get_user_locale() : determine_locale();
		$locales = array( $locale );
		if ( false !== strpos( $locale, '_' ) ) {
			$locales[] = strstr( $locale, '_', true );
		}

		foreach ( array_unique( $locales ) as $candidate ) {
			$mofile = dirname( __DIR__, 2 ) . '/languages/' . self::TEXT_DOMAIN . '-' . sanitize_file_name( $candidate ) . '.mo';
			if ( is_readable( $mofile ) ) {
				load_textdomain( self::TEXT_DOMAIN, $mofile );
				break;
			}
		}
	}

	/**
	 * Register a callable module descriptor.
	 *
	 * @param array $module Module descriptor.
	 * @return bool
	 */
	public static function register( array $module ) {
		$required = array( 'id', 'label', 'description', 'capability', 'page_slug', 'settings_url', 'render_callback' );
		if ( ! isset( $module['api_version'] ) || ! self::supports( $module['api_version'] ) ) {
			return false;
		}

		foreach ( $required as $key ) {
			if ( ! isset( $module[ $key ] ) || '' === $module[ $key ] ) {
				return false;
			}
		}

		$id = sanitize_key( $module['id'] );
		if ( '' === $id || isset( self::$modules[ $id ] ) || ! is_callable( $module['render_callback'] ) ) {
			return false;
		}

		$module['id']            = $id;
		$module['menu_title']    = isset( $module['menu_title'] ) && '' !== $module['menu_title'] ? $module['menu_title'] : $module['label'];
		$module['order']         = isset( $module['order'] ) ? (int) $module['order'] : 100;
		$module['legacy_parent'] = isset( $module['legacy_parent'] ) ? (string) $module['legacy_parent'] : '';
		$module['legacy_slug']   = isset( $module['legacy_slug'] ) ? (string) $module['legacy_slug'] : '';
		self::$modules[ $id ]    = $module;
		return true;
	}

	/**
	 * Return modules in navigation order.
	 *
	 * @return array
	 */
	public static function get_modules() {
		$modules = array_values( self::$modules );
		usort(
			$modules,
			static function ( $left, $right ) {
				$order = $left['order'] <=> $right['order'];
				return 0 !== $order ? $order : strcmp( $left['id'], $right['id'] );
			}
		);
		return $modules;
	}

	/**
	 * Return modules accessible to the current user.
	 *
	 * @return array
	 */
	public static function get_accessible_modules() {
		return array_values(
			array_filter(
				self::get_modules(),
				static function ( $module ) {
					return current_user_can( $module['capability'] );
				}
			)
		);
	}

	/**
	 * Return supported installed plugin basenames.
	 *
	 * @return array
	 */
	private static function known_modules() {
		return array(
			'papyron'  => array(
				'id'       => 'papyron',
				'basename' => 'papyron-pdf/papyron-pdf.php',
				'label'    => 'Papyron PDF',
				'order'    => 10,
			),
			'argus'    => array(
				'id'       => 'argus',
				'basename' => 'argus-seo/argus-seo.php',
				'label'    => 'Argus SEO',
				'order'    => 20,
			),
			'calliope' => array(
				'id'       => 'calliope',
				'basename' => 'calliope-product-writer/calliope.php',
				'label'    => 'Calliope Content Assistant',
				'order'    => 30,
				'requires' => 'woocommerce/woocommerce.php',
			),
			'hermes'   => array(
				'id'       => 'hermes',
				'basename' => 'hermes-notifications/woocommerce-order-cancellation-notifier.php',
				'label'    => 'Hermes Notifications',
				'order'    => 40,
				'requires' => 'woocommerce/woocommerce.php',
			),
			'helios'   => array(
				'id'       => 'helios',
				'basename' => 'eidothea-image-optimizer/eidothea-image-optimizer.php',
				'label'    => 'Eidothea Image Optimizer',
				'order'    => 50,
			),
		);
	}

	/**
	 * Discover installed suite modules.
	 *
	 * @return array
	 */
	private static function installed_modules() {
		if ( null !== self::$installed_modules ) {
			return self::$installed_modules;
		}
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$plugins   = get_plugins();
		$installed = array();
		foreach ( self::known_modules() as $id => $known ) {
			$module   = isset( self::$modules[ $id ] ) ? array_merge( $known, self::$modules[ $id ] ) : $known;
			$basename = $module['basename'];
			if ( ! isset( $plugins[ $basename ] ) ) {
				continue;
			}
			$module['active']  = is_plugin_active( $basename );
			$module['version'] = (string) ( $plugins[ $basename ]['Version'] ?? '' );
			$installed[]       = $module;
		}
		usort(
			$installed,
			static function ( $left, $right ) {
				return $left['order'] <=> $right['order'];
			}
		);
		self::$installed_modules = $installed;
		return $installed;
	}

	/**
	 * Check current-user access to a module.
	 *
	 * @param array $module Module descriptor.
	 * @return bool
	 */
	private static function can_access_module( array $module ) {
		if ( ! empty( $module['active'] ) && isset( $module['capability'] ) ) {
			return current_user_can( $module['capability'] );
		}
		return current_user_can( 'activate_plugins' );
	}

	/**
	 * Describe an unmet activation dependency.
	 *
	 * @param array $module Module descriptor.
	 * @return string
	 */
	private static function activation_blocker( array $module ) {
		if ( empty( $module['requires'] ) ) {
			return '';
		}
		if ( ! function_exists( 'is_plugin_active' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		if ( is_plugin_active( $module['requires'] ) || ( is_multisite() && is_plugin_active_for_network( $module['requires'] ) ) ) {
			return '';
		}
		return self::text( 'requires_woocommerce' );
	}

	/**
	 * Build the inactive module route.
	 *
	 * @param string $id Module identifier.
	 * @return string
	 */
	private static function inactive_page_slug( $id ) {
		return self::PARENT_SLUG . '-inactive-' . sanitize_key( $id );
	}

	/**
	 * Register suite and module admin routes.
	 *
	 * @return void
	 */
	public static function register_menu() {
		$modules = array_values( array_filter( self::installed_modules(), array( __CLASS__, 'can_access_module' ) ) );
		if ( empty( $modules ) ) {
			return;
		}

		add_menu_page( 'Stoa', 'Stoa', 'read', self::PARENT_SLUG, array( __CLASS__, 'render_overview' ), self::menu_icon(), 58 );
		add_submenu_page( self::PARENT_SLUG, 'Stoa', self::text( 'overview' ), 'read', self::PARENT_SLUG, array( __CLASS__, 'render_overview' ) );

		foreach ( $modules as $module ) {
			if ( empty( $module['active'] ) || empty( $module['render_callback'] ) ) {
				$id = $module['id'];
				add_submenu_page(
					self::PARENT_SLUG,
					$module['label'],
					$module['label'],
					'activate_plugins',
					self::inactive_page_slug( $id ),
					static function () use ( $id ) {
						self::render_inactive_module_page( $id );
					}
				);
				continue;
			}
			$hook = add_submenu_page(
				self::PARENT_SLUG,
				$module['label'],
				self::module_menu_title( $module ),
				$module['capability'],
				$module['page_slug'],
				$module['render_callback']
			);
			if ( false !== $hook && '' !== $module['legacy_parent'] && '' !== $module['legacy_slug'] ) {
				remove_submenu_page( $module['legacy_parent'], $module['legacy_slug'] );
			}
		}
	}

	/**
	 * Load assets only on the suite overview.
	 *
	 * @param string $hook Admin screen hook.
	 * @return void
	 */
	public static function enqueue_assets( $hook ) {
		if ( false === strpos( (string) $hook, self::PARENT_SLUG ) || '' === self::$asset_url ) {
			return;
		}
		wp_enqueue_style( 'wph-stoa-admin', self::$asset_url, array(), self::ASSET_VERSION );
	}

	/**
	 * Render accessible installed module cards.
	 *
	 * @return void
	 */
	public static function render_overview() {
		$modules = array_values( array_filter( self::installed_modules(), array( __CLASS__, 'can_access_module' ) ) );
		if ( empty( $modules ) ) {
			wp_die( esc_html( self::text( 'not_allowed' ) ) );
		}

		echo '<div class="wrap wph-stoa"><h1 class="screen-reader-text">Stoa</h1><header class="wph-stoa__header"><div class="wph-stoa__brand">';
		// The suite artwork is bundled locally; no external image request.
		$art_url = str_replace( '/css/stoa-admin.css', '/branding/stoa-hangout.png', self::$asset_url );
		if ( defined( 'WPHeroes\Eidothea\PLUGIN_VERSION' ) ) {
			$art_url = add_query_arg( 'ver', \WPHeroes\Eidothea\PLUGIN_VERSION, $art_url );
		}
		echo '<div class="wph-stoa__brand-copy"><p class="wph-stoa__eyebrow">' . esc_html( self::text( 'suite' ) ) . '</p><span class="wph-stoa__title" aria-hidden="true">Stoa</span><p class="wph-stoa__lede">' . esc_html( self::text( 'tagline' ) ) . '</p></div></div>';
		echo '<div class="wph-stoa__principle"><span>' . esc_html( self::text( 'coherent_home' ) ) . '</span><p>' . esc_html( self::text( 'independence' ) ) . '</p></div><img class="wph-stoa__art" src="' . esc_url( $art_url ) . '" alt="" width="1536" height="1024"></header>';
		$active_count   = count(
			array_filter(
				$modules,
				static function ( $module ) {
					return ! empty( $module['active'] );
				}
			)
		);
		$inactive_count = count( $modules ) - $active_count;
		/* translators: %d: number of active Stoa tools. */
		$active_label = sprintf( _n( '%d active', '%d active', $active_count, 'eidothea-image-optimizer' ), $active_count );
		/* translators: %d: number of inactive Stoa tools. */
		$inactive_label = sprintf( _n( '%d inactive', '%d inactive', $inactive_count, 'eidothea-image-optimizer' ), $inactive_count );
		/* translators: 1: localized active count, 2: localized inactive count. */
		$count_label = sprintf( self::text( 'module_count' ), $active_label, $inactive_label );
		echo '<section class="wph-stoa__intro" aria-labelledby="wph-stoa-tools"><div><p class="wph-stoa__eyebrow">' . esc_html( self::text( 'installed_modules' ) ) . '</p><h2 id="wph-stoa-tools">' . esc_html( self::text( 'your_tools' ) ) . '</h2><p>' . esc_html( self::text( 'tools_help' ) ) . '</p></div><span class="wph-stoa__count">' . esc_html( $count_label ) . '</span></section>';
		echo '<div class="wph-stoa__grid">';
		foreach ( $modules as $module ) {
			$active   = ! empty( $module['active'] );
			$icon_url = self::module_icon_url( $module );
			echo '<section class="wph-stoa__card' . ( $active ? '' : ' wph-stoa__card--inactive' ) . '"><div class="wph-stoa__card-head">';
			if ( '' !== $icon_url ) {
				echo '<img class="wph-stoa__module-icon" src="' . esc_url( $icon_url ) . '" alt="" width="56" height="56">';
			}
			echo '<div><span class="wph-stoa__status"><span aria-hidden="true"></span>' . esc_html( self::text( $active ? 'active' : 'inactive' ) ) . '</span><h3>' . esc_html( $module['label'] ) . '</h3></div></div>';
			echo '<p class="wph-stoa__description">' . esc_html( self::module_description( $module ) ) . '</p><div class="wph-stoa__actions">';
			foreach ( $active ? self::module_actions( $module ) : self::inactive_actions( $module ) as $action ) {
				$class = ! empty( $action['primary'] ) ? 'button button-primary' : 'button';
				echo '<a class="' . esc_attr( $class ) . '" href="' . esc_url( $action['url'] ) . '">' . esc_html( $action['label'] ) . '</a>';
			}
			echo '</div></section>';
		}
		echo '</div></div>';
	}

	/**
	 * Render the activation page for an installed module.
	 *
	 * @param string $id Module identifier.
	 * @return void
	 */
	public static function render_inactive_module_page( $id ) {
		foreach ( self::installed_modules() as $module ) {
			if ( $id !== $module['id'] ) {
				continue;
			}
			if ( ! empty( $module['active'] ) ) {
				wp_safe_redirect( admin_url( 'admin.php?page=' . rawurlencode( self::PARENT_SLUG ) ) );
				exit;
			}
			if ( ! current_user_can( 'activate_plugins' ) ) {
				wp_die( esc_html( self::text( 'not_allowed' ) ) );
			}
			echo '<div class="wrap wph-stoa"><h1>' . esc_html( $module['label'] ) . '</h1><div class="wph-stoa__card wph-stoa__card--inactive"><p class="wph-stoa__eyebrow">' . esc_html( self::text( 'inactive' ) ) . '</p><p>' . esc_html( self::text( 'inactive_help' ) ) . '</p><div class="wph-stoa__actions">';
			foreach ( self::inactive_actions( $module ) as $action ) {
				$class = ! empty( $action['primary'] ) ? 'button button-primary' : 'button';
				echo '<a class="' . esc_attr( $class ) . '" href="' . esc_url( $action['url'] ) . '">' . esc_html( $action['label'] ) . '</a>';
			}
			echo '</div></div></div>';
			return;
		}
		wp_die( esc_html( self::text( 'module_not_installed' ) ) );
	}

	/**
	 * Render the historical inline logo.
	 *
	 * @return void
	 */
	private static function render_logo() {
		echo '<svg class="wph-stoa__logo" viewBox="0 0 120 88" role="img" aria-label="' . esc_attr( self::text( 'logo_label' ) ) . '"><rect width="120" height="88" rx="6" fill="#173934"/><path d="M14 30 60 8l46 22H14Z" fill="#d5b66f"/><path d="M22 31h76v7H22zM18 73h84v7H18z" fill="#fff6df"/><path d="M29 39h9v33h-9zm18 0h9v33h-9zm18 0h9v33h-9zm18 0h9v33h-9z" fill="#f3ddb0"/><path d="M24 38h72M23 72h74" stroke="#d5b66f" stroke-width="2"/></svg>';
	}

	/**
	 * Resolve a translated suite label.
	 *
	 * @param string $key Label key.
	 * @return string
	 */
	public static function text( $key ) {
		$strings = array(
			'overview'             => __( 'Overview', 'eidothea-image-optimizer' ),
			'not_allowed'          => __( 'Sorry, you are not allowed to access this page.', 'eidothea-image-optimizer' ),
			'suite'                => __( 'WP Heroes suite', 'eidothea-image-optimizer' ),
			'tagline'              => __( 'A shared workspace inspired by the roofed colonnades of the Greek agora.', 'eidothea-image-optimizer' ),
			'coherent_home'        => __( 'One coherent home', 'eidothea-image-optimizer' ),
			'independence'         => __( 'Each tool remains independent. Stoa simply brings their settings and everyday actions into one calm, consistent place.', 'eidothea-image-optimizer' ),
			'active_modules'       => __( 'Active modules', 'eidothea-image-optimizer' ),
			'installed_modules'    => __( 'Installed modules', 'eidothea-image-optimizer' ),
			'your_tools'           => __( 'Your Stoa tools', 'eidothea-image-optimizer' ),
			'tools_help'           => __( 'All installed Stoa tools appear here. Inactive tools remain off until you choose to activate them.', 'eidothea-image-optimizer' ),
			'active'               => __( 'Active', 'eidothea-image-optimizer' ),
			'inactive'             => __( 'Inactive', 'eidothea-image-optimizer' ),
			'activate'             => __( 'Activate', 'eidothea-image-optimizer' ),
			'inactive_help'        => __( 'This installed Stoa tool is currently inactive. Activating it enables its workspace and settings.', 'eidothea-image-optimizer' ),
			'module_not_installed' => __( 'This Stoa tool is not installed.', 'eidothea-image-optimizer' ),
			'requires_woocommerce' => __( 'WooCommerce must be active before this tool can be activated.', 'eidothea-image-optimizer' ),
			/* translators: 1: localized active count label, 2: localized inactive count label. */
			'module_count'         => __( '%1$s · %2$s', 'eidothea-image-optimizer' ),
			'logo_label'           => __( 'Stoa colonnade', 'eidothea-image-optimizer' ),
			'library'              => __( 'Library', 'eidothea-image-optimizer' ),
			'add_new'              => __( 'Add New', 'eidothea-image-optimizer' ),
			'categories'           => __( 'Categories', 'eidothea-image-optimizer' ),
			'migration'            => __( 'Migration', 'eidothea-image-optimizer' ),
			'dashboard'            => __( 'Dashboard', 'eidothea-image-optimizer' ),
			'suggestions'          => __( 'Suggestions', 'eidothea-image-optimizer' ),
			'scan_history'         => __( 'Scan History', 'eidothea-image-optimizer' ),
			'logs'                 => __( 'Logs', 'eidothea-image-optimizer' ),
			'debug'                => __( 'Debug', 'eidothea-image-optimizer' ),
			'settings'             => __( 'Settings', 'eidothea-image-optimizer' ),
			'papyron_navigation'   => __( 'Papyron navigation', 'eidothea-image-optimizer' ),
			'argus_navigation'     => __( 'Argus navigation', 'eidothea-image-optimizer' ),
			'papyron_settings'     => __( 'Papyron · Settings', 'eidothea-image-optimizer' ),
			'papyron_library'      => __( 'Papyron · Library', 'eidothea-image-optimizer' ),
			'papyron_add_new'      => __( 'Papyron · Add New', 'eidothea-image-optimizer' ),
			'papyron_categories'   => __( 'Papyron · Categories', 'eidothea-image-optimizer' ),
			'papyron_migration'    => __( 'Papyron · Migration', 'eidothea-image-optimizer' ),
			'argus_suggestions'    => __( 'Argus · Suggestions', 'eidothea-image-optimizer' ),
			'argus_history'        => __( 'Argus · Scan History', 'eidothea-image-optimizer' ),
			'argus_settings'       => __( 'Argus · Settings', 'eidothea-image-optimizer' ),
			'argus_logs'           => __( 'Argus · Logs', 'eidothea-image-optimizer' ),
			'argus_debug'          => __( 'Argus · Debug', 'eidothea-image-optimizer' ),
		);
		return isset( $strings[ $key ] ) ? $strings[ $key ] : '';
	}

	/**
	 * Return the module navigation label.
	 *
	 * @param array $module Module descriptor.
	 * @return string
	 */
	private static function module_menu_title( array $module ) {
		return $module['label'];
	}

	/**
	 * Return a localized module description.
	 *
	 * @param array $module Module descriptor.
	 * @return string
	 */
	private static function module_description( array $module ) {
		$descriptions = array(
			'papyron'  => __( 'PDF books, reader defaults, and library presentation.', 'eidothea-image-optimizer' ),
			'argus'    => __( 'SEO scans, analysis scope, automation, and optional AI connections.', 'eidothea-image-optimizer' ),
			'calliope' => __( 'Writing preferences, document overrides, provider settings, and usage context.', 'eidothea-image-optimizer' ),
			'hermes'   => __( 'WooCommerce cancellation-notification controls and message context.', 'eidothea-image-optimizer' ),
			'helios'   => __( 'Local image conversion, delivery modes, and optimization controls.', 'eidothea-image-optimizer' ),
		);
		return isset( $descriptions[ $module['id'] ] ) ? $descriptions[ $module['id'] ] : $module['description'];
	}

	/**
	 * Resolve the best available bundled icon.
	 *
	 * @param array $module Module descriptor.
	 * @return string
	 */
	private static function module_icon_url( array $module ) {
		$id        = $module['id'];
		$directory = ! empty( $module['basename'] ) ? WP_PLUGIN_DIR . '/' . dirname( $module['basename'] ) . '/' : '';
		$icon      = 'assets/plugin-details/icon-128x128.png';
		if ( '' !== $directory && is_file( $directory . 'assets/plugin-details/icon-256x256.png' ) ) {
			$icon = 'assets/plugin-details/icon-256x256.png';
		}
		// Content-based versions survive packaging timestamps and change with the artwork.
		// Only the digest is public, never a local filesystem path.
		$version = 'stoa-icon-1';
		if ( '' !== $directory && is_file( $directory . $icon ) && is_readable( $directory . $icon ) ) {
			$digest = hash_file( 'sha256', $directory . $icon );
			if ( is_string( $digest ) && '' !== $digest ) {
				$version = substr( $digest, 0, 12 );
			}
		}
		$constants = array(
			'papyron'  => 'PAPYRON_PDF_URL',
			'argus'    => 'ARGUS_PANOPTES_URL',
			'calliope' => 'CALLIOPE_URL',
			'hermes'   => 'HERMES_NOTIFICATIONS_URL',
			'helios'   => 'WPHeroes\Eidothea\PLUGIN_URL',
		);
		if ( isset( $constants[ $id ] ) && defined( $constants[ $id ] ) ) {
			return constant( $constants[ $id ] ) . $icon . '?ver=' . $version;
		}
		if ( ! empty( $module['basename'] ) ) {
			return plugins_url( $icon, WP_PLUGIN_DIR . '/' . $module['basename'] ) . '?ver=' . $version;
		}
		return '';
	}
	/**
	 * Return active module actions.
	 *
	 * @param array $module Module descriptor.
	 * @return array
	 */
	private static function module_actions( array $module ) {
		$actions = array();
		if ( 'papyron' === $module['id'] ) {
			$actions[] = array(
				'label'   => self::text( 'library' ),
				'url'     => admin_url( 'edit.php?post_type=papyron_pdf' ),
				'primary' => true,
			);
		} elseif ( 'argus' === $module['id'] ) {
			$actions[] = array(
				'label'   => self::text( 'dashboard' ),
				'url'     => admin_url( 'admin.php?page=argus-seo' ),
				'primary' => true,
			);
		}
		$actions[] = array(
			'label'   => self::text( 'settings' ),
			'url'     => $module['settings_url'],
			'primary' => empty( $actions ),
		);
		return $actions;
	}

	/**
	 * Return authorized inactive-module actions.
	 *
	 * @param array $module Module descriptor.
	 * @return array
	 */
	private static function inactive_actions( array $module ) {
		$blocker = self::activation_blocker( $module );
		if ( '' !== $blocker ) {
			return array(
				array(
					'label'   => $blocker,
					'url'     => admin_url( 'plugins.php' ),
					'primary' => false,
				),
			);
		}
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return array();
		}
		$url = wp_nonce_url(
			self_admin_url( 'plugins.php?action=activate&plugin=' . rawurlencode( $module['basename'] ) ),
			'activate-plugin_' . $module['basename']
		);
		return array(
			array(
				'label'   => self::text( 'activate' ),
				'url'     => $url,
				'primary' => true,
			),
		);
	}

	/**
	 * Encode a static SVG admin icon.
	 *
	 * @return string
	 */
	private static function menu_icon() {
		$svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20"><path fill="black" d="M3 3h14v2H3V3Zm1 3h12l-1 2h-1v6h2v2H4v-2h2V8H5L4 6Zm4 2v6h1V8H8Zm3 0v6h1V8h-1ZM3 17h14v1H3v-1Z"/></svg>';
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Static SVG image data, not executable code.
		return 'data:image/svg+xml;base64,' . base64_encode( $svg );
	}
}
