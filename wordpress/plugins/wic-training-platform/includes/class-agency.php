<?php
/**
 * One agency configuration record. Portal, player, certificates and emails all read it,
 * and every colour is a named token — per-agency theming is a setting, not a rewrite.
 *
 * The option `wic_agency` holds the platform values. With several agencies, each agency
 * record may override any per-agency setting (see WIC_Agencies::setting). The WP-admin
 * screens are ACF options pages (acf-settings.php): the platform values are saved through
 * this class's register_setting() sanitize callback, one agency's overrides through
 * WIC_Agencies::clean_settings().
 */

defined( 'ABSPATH' ) || exit;

class WIC_Agency {

	/** WCAG AA: 4.5:1 for text, 3:1 for non-text such as a focus ring. */
	const AA_TEXT     = 4.5;
	const AA_NON_TEXT = 3.0;

	public static function init() {
		add_action( 'admin_init', array( __CLASS__, 'register' ) );
		add_filter(
			'option_page_capability_wic_agency',
			function () {
				return 'wic_manage_settings';
			}
		);
	}

	public static function register() {
		register_setting(
			'wic_agency',
			'wic_agency',
			array(
				'type'              => 'array',
				'sanitize_callback' => array( __CLASS__, 'sanitize' ),
			)
		);
	}

	/** The platform's own settings, before modules add theirs. */
	private static function core_fields() {
		return array(
			'name'            => array( __( 'Agency name', 'wic-tp' ), 'text' ),
			'logo_url'        => array( __( 'Logo URL', 'wic-tp' ), 'url' ),
			'color_primary'   => array( __( 'Primary colour', 'wic-tp' ), 'color' ),
			'color_accent'    => array( __( 'Accent colour', 'wic-tp' ), 'color' ),
			'color_ink'       => array( __( 'Text colour', 'wic-tp' ), 'color' ),
			'color_surface'   => array( __( 'Surface colour', 'wic-tp' ), 'color' ),
			'cert_prefix'     => array( __( 'Certificate number prefix', 'wic-tp' ), 'text' ),
			'signatory_name'  => array( __( 'Certificate signatory name', 'wic-tp' ), 'text' ),
			'signatory_title' => array( __( 'Certificate signatory title', 'wic-tp' ), 'text' ),
			'sender_name'     => array( __( 'Email sender name', 'wic-tp' ), 'text' ),
			'pass_mark'       => array( __( 'Default pass mark (%)', 'wic-tp' ), 'number' ),
			'reminder_days'   => array( __( 'Send "due soon" reminder this many days before', 'wic-tp' ), 'number' ),
			'escalation_days' => array( __( 'Escalate unapproved registrations after (days)', 'wic-tp' ), 'number' ),
			'announcement'    => array( __( 'Announcement banner', 'wic-tp' ), 'textarea' ),
			'announce_from'   => array( __( 'Show banner from', 'wic-tp' ), 'date' ),
			'announce_until'  => array( __( 'Show banner until', 'wic-tp' ), 'date' ),
		);
	}

	/**
	 * Every declared setting. Modules add settings: $fields['key'] = array( label, type[, help] )
	 * where type is text|url|number|color|date|textarea|checkbox, or array( 'select', array( value => label ) ).
	 * Declare the default in `wic_agency_defaults` too (int default = numeric/checkbox).
	 * Keys starting with "decision_" are listed under "Open decisions" — off until agreed.
	 */
	public static function fields() {
		return apply_filters( 'wic_agency_fields', self::core_fields() );
	}

	/** The field type as a plain string (select fields carry their options alongside). */
	public static function field_type( $f ) {
		return is_array( $f[1] ) ? $f[1][0] : $f[1];
	}

	/** One value, cleaned the way its setting needs. Shared by the platform values and agency overrides. */
	public static function clean_value( $key, $v, $default = null ) {
		if ( null === $default ) {
			$defaults = wic_agency_defaults();
			$default  = isset( $defaults[ $key ] ) ? $defaults[ $key ] : '';
		}
		if ( 0 === strpos( $key, 'color_' ) ) {
			return (string) sanitize_hex_color( is_string( $v ) ? $v : '' );
		}
		if ( 'logo_url' === $key ) {
			return esc_url_raw( (string) $v );
		}
		if ( 'pass_mark' === $key ) {
			return '' === $v ? '' : min( 100, absint( $v ) );
		}
		if ( is_int( $default ) ) {
			return '' === $v ? ( 0 === $default ? 0 : '' ) : absint( $v );
		}
		if ( is_array( $v ) ) {
			return array_map( 'sanitize_text_field', $v );
		}
		// Multi-line settings (announcement, pronunciations, known issues…) keep their line breaks.
		static $textareas = null;
		if ( null === $textareas ) {
			$textareas = array();
			foreach ( self::fields() as $k => $f ) {
				if ( 'textarea' === self::field_type( $f ) ) {
					$textareas[ $k ] = true;
				}
			}
		}
		if ( 'announcement' === $key || isset( $textareas[ $key ] ) ) {
			return sanitize_textarea_field( (string) $v );
		}
		return sanitize_text_field( (string) $v );
	}

	public static function sanitize( $in ) {
		$out = array();
		foreach ( wic_agency_defaults() as $key => $default ) {
			$v           = isset( $in[ $key ] ) ? wp_unslash( $in[ $key ] ) : '';
			$out[ $key ] = self::clean_value( $key, $v, $default );
		}
		// Colours that would break contrast are refused; the previous colours stay.
		$old  = get_option( 'wic_agency', array() );
		$fail = self::contrast_rejects( $out, is_array( $old ) ? $old : array() );
		if ( $fail ) {
			foreach ( self::COLOR_KEYS as $k ) {
				$out[ $k ] = isset( $old[ $k ] ) ? $old[ $k ] : '';
			}
			add_settings_error( 'wic_agency', 'wic_contrast', self::contrast_message( $fail ), 'error' );
		}
		wic_audit( 'agency_settings', 'settings', 0 );
		return $out;
	}

	/* ------------------------------------------------------------------ */
	/* Contrast, enforced on the server                                   */
	/* ------------------------------------------------------------------ */

	const COLOR_KEYS = array( 'color_primary', 'color_accent', 'color_ink', 'color_surface' );

	private static function luminance( $hex ) {
		$hex = ltrim( (string) $hex, '#' );
		if ( 3 === strlen( $hex ) ) {
			$hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
		}
		if ( ! preg_match( '/^[0-9a-f]{6}$/i', $hex ) ) {
			return null;
		}
		$c = array();
		foreach ( array( 0, 2, 4 ) as $i ) {
			$v   = hexdec( substr( $hex, $i, 2 ) ) / 255;
			$c[] = $v <= 0.03928 ? $v / 12.92 : pow( ( $v + 0.055 ) / 1.055, 2.4 );
		}
		return 0.2126 * $c[0] + 0.7152 * $c[1] + 0.0722 * $c[2];
	}

	public static function contrast_ratio( $a, $b ) {
		$la = self::luminance( $a );
		$lb = self::luminance( $b );
		if ( null === $la || null === $lb ) {
			return null;
		}
		return ( max( $la, $lb ) + 0.05 ) / ( min( $la, $lb ) + 0.05 );
	}

	/**
	 * The pairs the portal and player actually paint (see portal.css / player.css): white
	 * text on the primary and accent colours, body text on the background, links in the
	 * primary colour, and the accent focus ring against the background.
	 *
	 * @param array $c color_primary, color_accent, color_ink, color_surface (empty = platform value).
	 * @return array Each failing pair: array( label, ratio, minimum ).
	 */
	public static function contrast_failures( $c ) {
		$defaults = wic_agency_defaults();
		foreach ( self::COLOR_KEYS as $k ) {
			if ( empty( $c[ $k ] ) ) {
				$c[ $k ] = isset( $defaults[ $k ] ) ? $defaults[ $k ] : '';
			}
		}
		$pairs = array(
			array( __( 'White text on the primary colour', 'wic-tp' ), '#ffffff', $c['color_primary'], self::AA_TEXT ),
			array( __( 'White button text on the accent colour', 'wic-tp' ), '#ffffff', $c['color_accent'], self::AA_TEXT ),
			array( __( 'Text colour on the background colour', 'wic-tp' ), $c['color_ink'], $c['color_surface'], self::AA_TEXT ),
			array( __( 'Links (primary colour) on the background colour', 'wic-tp' ), $c['color_primary'], $c['color_surface'], self::AA_TEXT ),
			array( __( 'Accent focus ring against the background colour', 'wic-tp' ), $c['color_accent'], $c['color_surface'], self::AA_NON_TEXT ),
		);
		$fail = array();
		foreach ( $pairs as $p ) {
			$r = self::contrast_ratio( $p[1], $p[2] );
			if ( null !== $r && $r + 1e-9 < $p[3] ) {
				$fail[] = array( $p[0], $r, $p[3] );
			}
		}
		return $fail;
	}

	/**
	 * Failures only matter when a colour is being changed: an untouched theme that predates
	 * this check is reported on screen but never blocks saving unrelated settings.
	 *
	 * @param array $new  Effective colours after the save.
	 * @param array $old  Effective colours before it.
	 */
	public static function contrast_rejects( $new, $old ) {
		$changed  = false;
		$defaults = wic_agency_defaults();
		foreach ( self::COLOR_KEYS as $k ) {
			// An empty colour is the default, so saving the default a form shows is not a change.
			$d = isset( $defaults[ $k ] ) ? (string) $defaults[ $k ] : '';
			$n = '' !== (string) ( $new[ $k ] ?? '' ) ? (string) $new[ $k ] : $d;
			$o = '' !== (string) ( $old[ $k ] ?? '' ) ? (string) $old[ $k ] : $d;
			if ( strtolower( $n ) !== strtolower( $o ) ) {
				$changed = true;
			}
		}
		return $changed ? self::contrast_failures( $new ) : array();
	}

	public static function contrast_message( $fail, $lead = null ) {
		$parts = array();
		foreach ( $fail as $f ) {
			/* translators: 1: colour pair, 2: measured ratio, 3: required ratio */
			$parts[] = sprintf( __( '%1$s is %2$s:1 (needs %3$s:1)', 'wic-tp' ), $f[0], number_format_i18n( floor( $f[1] * 100 ) / 100, 2 ), number_format_i18n( $f[2], 1 ) );
		}
		$lead = null === $lead ? __( 'Colours not saved — they fail WCAG AA contrast, so the previous colours were kept.', 'wic-tp' ) : $lead;
		return $lead . ' ' . implode( '; ', $parts ) . '.';
	}

	public static function tokens_css() {
		$tokens = array(
			'--wic-primary' => wic_setting( 'color_primary' ),
			'--wic-accent'  => wic_setting( 'color_accent' ),
			'--wic-ink'     => wic_setting( 'color_ink' ),
			'--wic-surface' => wic_setting( 'color_surface' ),
		);
		$css = ':root{';
		foreach ( $tokens as $k => $v ) {
			$v = sanitize_hex_color( $v );
			if ( $v ) {
				$css .= $k . ':' . $v . ';';
			}
		}
		return $css . '}';
	}

	public static function announcement() {
		$text = trim( (string) wic_setting( 'announcement' ) );
		if ( '' === $text ) {
			return '';
		}
		$today = current_time( 'Y-m-d' );
		$from  = wic_setting( 'announce_from' );
		$until = wic_setting( 'announce_until' );
		if ( ( $from && $today < $from ) || ( $until && $today > $until ) ) {
			return '';
		}
		return $text;
	}

	/** One input for one setting. Used by the portal's agency settings table (agency-settings.php). */
	public static function input( $key, $f, $val, $name, $id, $placeholder = '', $disabled = false ) {
		$type = self::field_type( $f );
		$dis  = $disabled ? ' disabled' : '';
		if ( 'textarea' === $type ) {
			echo '<textarea class="large-text" rows="3" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '"' . $dis . '>' . esc_textarea( is_array( $val ) ? implode( "\n", $val ) : $val ) . '</textarea>'; // phpcs:ignore WordPress.Security.EscapeOutput -- constant.
		} elseif ( 'checkbox' === $type ) {
			echo '<input type="hidden" name="' . esc_attr( $name ) . '" value="0"' . $dis . '>'; // phpcs:ignore WordPress.Security.EscapeOutput
			echo '<input type="checkbox" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" value="1" ' . checked( (int) $val, 1, false ) . $dis . '>'; // phpcs:ignore WordPress.Security.EscapeOutput
		} elseif ( 'select' === $type ) {
			echo '<select id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '"' . $dis . '>'; // phpcs:ignore WordPress.Security.EscapeOutput
			foreach ( $f[1][1] as $ov => $ol ) {
				echo '<option value="' . esc_attr( $ov ) . '" ' . selected( (string) $val, (string) $ov, false ) . '>' . esc_html( $ol ) . '</option>';
			}
			echo '</select>';
		} else {
			$class = 'text' === $type || 'url' === $type ? 'regular-text' : '';
			echo '<input type="' . esc_attr( $type ) . '" class="' . esc_attr( $class ) . '" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( is_array( $val ) ? implode( ',', $val ) : $val ) . '" placeholder="' . esc_attr( $placeholder ) . '"' . $dis . ( 'color' === $type ? ' data-brand="' . esc_attr( $key ) . '"' : '' ) . '>'; // phpcs:ignore WordPress.Security.EscapeOutput
		}
	}
}
