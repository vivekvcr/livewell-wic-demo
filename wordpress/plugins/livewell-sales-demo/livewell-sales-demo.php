<?php
/**
 * Plugin Name: Live Well Sales Demo
 * Description: Turns the WIC Training Platform into the simplified, Live Well–branded sales demo: a learner-only portal with My Learning and Resources trimmed to the core pages, redesigned Home, Certificates, Forms and Ready messages screens, and a fully designed example lesson (Prenatal Nutrition, Module 2). Nothing in the WIC Training Platform plugin is changed: deactivate this plugin and the full portal is back exactly as it was.
 * Version: 1.0.0
 * Author: Brush Art
 * Requires at least: 6.5
 * Requires PHP: 7.4
 * Requires Plugins: wic-training-platform
 * License: GPL-2.0-or-later
 * Text Domain: lwsd
 */

defined( 'ABSPATH' ) || exit;

define( 'LWSD_VERSION', '1.0.0' );
define( 'LWSD_DIR', plugin_dir_path( __FILE__ ) );
define( 'LWSD_URL', plugin_dir_url( __FILE__ ) );

/**
 * Everything waits for the platform: if the WIC Training Platform is not active this plugin does nothing.
 */
add_action(
	'plugins_loaded',
	function () {
		if ( ! class_exists( 'WIC_Portal' ) ) {
			add_action(
				'admin_notices',
				function () {
					echo '<div class="notice notice-error"><p>' . esc_html__( 'Live Well Sales Demo needs the WIC Training Platform plugin to be active.', 'lwsd' ) . '</p></div>';
				}
			);
			return;
		}
		require_once LWSD_DIR . 'includes/class-lwsd-brand.php';
		require_once LWSD_DIR . 'includes/class-lwsd-menu.php';
		require_once LWSD_DIR . 'includes/class-lwsd-views.php';
		require_once LWSD_DIR . 'includes/class-lwsd-lesson.php';
		LWSD_Brand::init();
		LWSD_Menu::init();
		LWSD_Views::init();
		LWSD_Lesson::init();
	},
	20
);

/** Build the example lesson once, on activation, when the platform is ready. */
register_activation_hook(
	__FILE__,
	function () {
		update_option( 'lwsd_seed_pending', 1, false );
	}
);
add_action(
	'init',
	function () {
		if ( get_option( 'lwsd_seed_pending' ) && class_exists( 'LWSD_Lesson' ) && post_type_exists( 'wic_course' ) ) {
			delete_option( 'lwsd_seed_pending' );
			LWSD_Lesson::seed();
		}
	},
	99
);

/**
 * Hands-free sign-in for the online (WordPress Playground) demo only.
 *
 * Off unless the demo blueprint sets the `lwsd_demo_autologin` option to a learner's user ID —
 * so a sales demo opens straight into the learner's portal without anyone typing a password.
 * Signing out turns it off for that browser. Never set this option on a real site.
 */
add_action(
	'init',
	function () {
		$uid = (int) get_option( 'lwsd_demo_autologin' );
		if ( ! $uid || is_user_logged_in() || wp_doing_ajax() || wp_doing_cron() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ! empty( $_COOKIE['lwsd_no_auto'] ) ) {
			return;
		}
		$user = get_user_by( 'id', $uid );
		if ( ! $user || ! in_array( 'wic_learner', (array) $user->roles, true ) ) {
			return; // Only ever a learner account, never an administrator.
		}
		wp_set_auth_cookie( $uid, true, is_ssl() );
		// Reload once so this page and its security tokens are built with the new sign-in.
		if ( 'GET' === ( $_SERVER['REQUEST_METHOD'] ?? 'GET' ) && empty( $_GET['lwsd_in'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			$here = ( is_ssl() ? 'https://' : 'http://' ) . ( $_SERVER['HTTP_HOST'] ?? '' ) . ( $_SERVER['REQUEST_URI'] ?? '/' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
			wp_safe_redirect( add_query_arg( 'lwsd_in', 1, $here ) );
			exit;
		}
		wp_set_current_user( $uid );
	},
	1
);
add_action(
	'wp_logout',
	function () {
		if ( get_option( 'lwsd_demo_autologin' ) ) {
			setcookie( 'lwsd_no_auto', '1', time() + DAY_IN_SECONDS, COOKIEPATH ? COOKIEPATH : '/', COOKIE_DOMAIN, is_ssl(), true );
		}
	}
);
