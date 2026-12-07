<?php
/**
 * Live Well look and feel.
 *
 * The platform already themes itself from agency settings (colours, logo, fonts), so the
 * brand is applied by answering those settings through the `wic_setting` filter. On top of
 * that, one stylesheet for the portal and one for the lesson player add the Live Well
 * details: pastel tiles, serif headings, warm photography.
 *
 * Brand source: livewell.wicresources.org (checked 7 Dec 2026) — slate #314E63, plum #895577,
 * Libre Baskerville headings, Gotham body text (Montserrat stands in until BrushArt supplies Gotham).
 */

defined( 'ABSPATH' ) || exit;

class LWSD_Brand {

	const SLATE = '#314E63';
	const PLUM  = '#895577';
	const INK   = '#2F3337';

	/** Pastel label colours from the Live Well home-page tiles. */
	public static function pastels() {
		return array( 'peach' => '#FFD6C2', 'sky' => '#DFF1FD', 'butter' => '#FBF2B7', 'sage' => '#D2E6DD', 'blush' => '#F6DCE7' );
	}

	public static function init() {
		add_filter( 'wic_setting', array( __CLASS__, 'setting' ), 20, 2 );
		add_action( 'wic_portal_enqueue', array( __CLASS__, 'portal_assets' ) );
		add_action( 'wic_player_head', array( __CLASS__, 'player_head' ), 30 );
		add_action( 'wic_certificate_head', array( __CLASS__, 'fonts_link' ), 30 );
		add_action( 'wp_head', array( __CLASS__, 'favicon' ), 1 );
		add_action( 'admin_head', array( __CLASS__, 'favicon' ), 1 );
		add_filter( 'body_class', array( __CLASS__, 'body_class' ) );
	}

	public static function img( $file ) {
		return LWSD_URL . 'assets/img/' . $file;
	}

	public static function fonts_url() {
		return 'https://fonts.googleapis.com/css2?family=Libre+Baskerville:ital,wght@0,400;0,700;1,400&family=Montserrat:wght@400;500;600;700;800&display=swap';
	}

	public static function setting( $value, $key ) {
		switch ( $key ) {
			case 'name':
				return 'Live Well WIC';
			case 'logo_url':
				return self::img( 'logo-slate.svg' );
			case 'logo_inverse_url':
				return self::img( 'logo-white.svg' );
			case 'color_primary':
				return self::SLATE;
			case 'color_accent':
				return self::PLUM;
			case 'color_ink':
				return self::INK;
			case 'color_surface':
				return '#ffffff';
			case 'font_css_url':
				return self::fonts_url();
			case 'font_heading':
				return '"Libre Baskerville", Georgia, serif';
			case 'font_body':
				return '"Montserrat", "Gotham", Arial, sans-serif';
			case 'font_heading_stretch':
				return '';
			case 'announcement':
				return ''; // A clean screen for demos; the announcement banner still works in the full portal.
			case 'cert_prefix':
				return 'LW';
		}
		return $value;
	}

	public static function portal_assets() {
		wp_enqueue_style( 'lwsd-fonts', self::fonts_url(), array(), null ); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion
		$deps = array( 'wic-portal' );
		foreach ( wp_styles()->queue as $handle ) {
			if ( 0 === strpos( $handle, 'wic-mod-' ) ) {
				$deps[] = $handle;
			}
		}
		wp_enqueue_style( 'lwsd-portal', LWSD_URL . 'assets/css/portal.css', $deps, self::ver( 'assets/css/portal.css' ) );
		wp_enqueue_script( 'lwsd-portal', LWSD_URL . 'assets/js/portal.js', array( 'wic-portal' ), self::ver( 'assets/js/portal.js' ), true );
	}

	public static function fonts_link() {
		echo '<link rel="stylesheet" href="' . esc_url( self::fonts_url() ) . '">' . "\n";
	}

	public static function player_head() {
		echo '<link rel="stylesheet" href="' . esc_url( LWSD_URL . 'assets/css/player.css?ver=' . self::ver( 'assets/css/player.css' ) ) . '">' . "\n";
		echo '<link rel="icon" href="' . esc_url( self::img( 'favicon.png' ) ) . '">' . "\n";
	}

	public static function favicon() {
		echo '<link rel="icon" href="' . esc_url( self::img( 'favicon.png' ) ) . '">' . "\n";
	}

	public static function body_class( $classes ) {
		$classes[] = 'lwsd';
		return $classes;
	}

	/** Cache-busting version from the file's modified time. */
	public static function ver( $rel ) {
		$file = LWSD_DIR . $rel;
		return LWSD_VERSION . ( file_exists( $file ) ? '-' . filemtime( $file ) : '' );
	}
}
