<?php
/**
 * ACF edit screens for the settings (WIC Platform → Agency settings): the platform values,
 * and one agency's overrides.
 *
 * The fields are built from `wic_agency_fields` every time, so a module that declares a new
 * setting shows up here with no change to this file. Storage does not move, and ACF itself
 * never writes a row:
 *
 * - Platform values (admin.php?page=wic-agency-settings, post_id `wic_platform_settings`):
 *   every load is answered from the `wic_agency` option and every save is written back into
 *   it through WIC_Agency::sanitize() (the same cleaning, contrast backstop and audit entry as
 *   the old form). The platform keeps reading that option through wic_setting().
 * - One agency (admin.php?page=wic-agency&agency=ID, post_id `wic_agency_ov_<ID>`): values
 *   come from the agency record and are saved through WIC_Agency_Settings::save_overrides(),
 *   i.e. WIC_Agencies::clean_settings(), the contrast guard and the audit entry the portal
 *   form uses. A setting either inherits the platform value (a "Platform value" choice for
 *   switches and lists, an empty box for text) or has the agency's own. Stored credentials are
 *   never sent back to the browser. An agency's own administrator sees its values read-only.
 *   The page is reached through the agency chooser; without an agency it opens the platform
 *   values.
 *
 * The portal's agency settings view (agency-settings.php) is unchanged.
 *
 * The set-up lists (setup-lists.php) have no WP-admin editor — they are edited in the portal
 * per agency — so they are not moved here.
 */

defined( 'ABSPATH' ) || exit;

class WIC_ACF_Settings {

	const SLUG    = 'wic-agency-settings';
	const POST_ID = 'wic_platform_settings';
	const GROUP   = 'wic_agency';

	/** One agency's overrides: page slug (the old URL), post_id prefix, field group key. */
	const OV_SLUG   = 'wic-agency';
	const OV_PREFIX = 'wic_agency_ov_';
	const OV_GROUP  = 'wic_agency_ov';

	/** Set when an agency save refused colours, for the notice after the redirect. */
	const OV_REFUSED = 'wic_acf_ov_refused_';

	public static function init() {
		if ( ! WIC_ACF::active() || ! function_exists( 'acf_add_options_sub_page' ) ) {
			return;
		}
		add_action( 'acf/init', array( __CLASS__, 'page' ) );
		add_action( 'acf/include_fields', array( __CLASS__, 'fields' ) );
		add_filter( 'acf/pre_load_value', array( __CLASS__, 'load' ), 10, 3 );
		add_filter( 'acf/pre_update_value', array( __CLASS__, 'block_write' ), 10, 4 );
		add_action( 'acf/validate_save_post', array( __CLASS__, 'validate' ), 20 );
		add_action( 'acf/save_post', array( __CLASS__, 'save' ), 1 );
		add_action( 'admin_menu', array( __CLASS__, 'screens' ), 100 );
		add_action( 'admin_head', array( __CLASS__, 'hide_agency_item' ) );
		add_filter( 'submenu_file', array( __CLASS__, 'highlight' ) );
		if ( self::multi() ) {
			add_action( 'acf/include_fields', array( __CLASS__, 'ov_fields' ) );
			add_filter( 'acf/pre_load_value', array( __CLASS__, 'ov_load' ), 10, 3 );
			add_filter( 'acf/prepare_field', array( __CLASS__, 'ov_prepare' ) );
			add_action( 'acf/save_post', array( __CLASS__, 'ov_save' ), 1 );
		}
	}

	/** The multi-agency modules are loaded (agency-core.php, agency-settings.php). */
	private static function multi() {
		return class_exists( 'WIC_Agencies' ) && class_exists( 'WIC_Agency_Settings' );
	}

	public static function page() {
		acf_add_options_sub_page(
			array(
				'page_title'      => __( 'Agency settings', 'wic-tp' ),
				'menu_title'      => __( 'Agency settings', 'wic-tp' ),
				'menu_slug'       => self::SLUG,
				'parent_slug'     => 'wic-platform',
				'capability'      => 'wic_manage_settings',
				'post_id'         => self::POST_ID,
				'autoload'        => false,
				'position'        => 1,
				'updated_message' => __( 'Settings saved.', 'wic-tp' ),
			)
		);
		if ( ! self::multi() ) {
			return;
		}
		$agency = self::chosen_agency();
		acf_add_options_sub_page(
			array(
				/* translators: %s: agency name */
				'page_title'      => $agency ? sprintf( __( 'Agency settings: %s', 'wic-tp' ), WIC_Agencies::label( $agency ) ) : __( 'Agency settings', 'wic-tp' ),
				'menu_title'      => __( 'Agency settings for one agency', 'wic-tp' ),
				'menu_slug'       => self::OV_SLUG,
				'parent_slug'     => 'wic-platform',
				'capability'      => 'wic_manage_settings',
				'post_id'         => self::OV_PREFIX . $agency,
				'autoload'        => false,
				'position'        => 2,
				'update_button'   => __( 'Save agency settings', 'wic-tp' ),
				'updated_message' => __( 'Agency settings saved. Settings left on "platform value" follow the platform.', 'wic-tp' ),
			)
		);
	}

	/**
	 * The agency whose values the agency page shows: ?agency=ID for a platform administrator,
	 * always their own agency for an agency's administrator. 0 = none.
	 */
	private static function chosen_agency() {
		$uid = get_current_user_id();
		if ( ! $uid || ! self::multi() ) {
			return 0;
		}
		if ( ! WIC_Agency_Settings::is_platform_admin( $uid ) ) {
			return wic_user_agency_id( $uid );
		}
		$agency = isset( $_GET['agency'] ) ? absint( $_GET['agency'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification -- read-only choice of screen.
		return $agency && WIC_Agencies::get( $agency ) ? $agency : 0;
	}

	/* ------------------------------------------------------------------ */
	/* Fields, from wic_agency_fields                                     */
	/* ------------------------------------------------------------------ */

	/** Tab for a key, by prefix. Anything no prefix claims lands in "Other". */
	private static function tab_of( $key ) {
		$map = array(
			'decision_'   => 'decision',
			'tv_'         => 'tv',
			'ready_'      => 'ready',
			'img_'        => 'images',
			'a11y_'       => 'a11y',
			'color_'      => 'brand',
			'logo_'       => 'brand',
			'font_'       => 'brand',
			'cert_'       => 'brand',
			'signatory_'  => 'brand',
			'sender_'     => 'email',
			'reminder_'   => 'email',
			'escalation_' => 'email',
			'email_'      => 'email',
			'chain_'      => 'email',
			'announce'    => 'email',
		);
		if ( 'name' === $key ) {
			return 'brand';
		}
		foreach ( $map as $prefix => $tab ) {
			if ( 0 === strpos( $key, $prefix ) ) {
				return $tab;
			}
		}
		return 'other';
	}

	private static function tabs() {
		return array(
			'brand'    => __( 'Brand & certificates', 'wic-tp' ),
			'email'    => __( 'Reminders & email', 'wic-tp' ),
			'tv'       => __( 'Training videos', 'wic-tp' ),
			'ready'    => __( 'Readiness', 'wic-tp' ),
			'images'   => __( 'Images', 'wic-tp' ),
			'a11y'     => __( 'Accessibility', 'wic-tp' ),
			'decision' => __( 'Open decisions', 'wic-tp' ),
			'other'    => __( 'Other', 'wic-tp' ),
		);
	}

	private static function is_secret( $key ) {
		return class_exists( 'WIC_Agency_Settings' ) ? WIC_Agency_Settings::is_secret( $key ) : (bool) preg_match( '/secret|api_key|password|token|private/i', $key );
	}

	/** One declared setting as an ACF field. */
	private static function field( $key, $f, $defaults ) {
		$type    = WIC_Agency::field_type( $f );
		$default = isset( $defaults[ $key ] ) ? $defaults[ $key ] : '';
		$field   = array(
			'name'         => $key,
			'label'        => $f[0],
			'instructions' => isset( $f[2] ) ? $f[2] : '',
		);
		switch ( $type ) {
			case 'color':
				$field['type'] = 'color_picker';
				break;
			case 'checkbox':
				$field += array( 'type' => 'true_false', 'ui' => 1 );
				break;
			case 'select':
				$field += array( 'type' => 'select', 'choices' => $f[1][1], 'allow_null' => 0, 'ui' => 0 );
				break;
			case 'textarea':
				$field += array( 'type' => 'textarea', 'rows' => 3, 'new_lines' => '' );
				break;
			case 'date':
				$field += array( 'type' => 'date_picker', 'display_format' => 'Y-m-d', 'return_format' => 'Y-m-d', 'first_day' => 1 );
				break;
			case 'number':
				$field += array( 'type' => 'number', 'placeholder' => is_array( $default ) ? '' : (string) $default );
				if ( 'pass_mark' === $key ) {
					$field += array( 'min' => 0, 'max' => 100 );
				}
				break;
			case 'url':
				$field += array( 'type' => 'url', 'placeholder' => is_array( $default ) ? '' : (string) $default );
				break;
			default:
				$field += array( 'type' => 'text', 'placeholder' => is_array( $default ) ? '' : (string) $default );
		}
		if ( self::is_secret( $key ) ) {
			// Credentials are never sent back to the browser — only whether one is stored.
			$field['type']        = 'password';
			$field['placeholder'] = '';
			$stored               = get_option( 'wic_agency', array() );
			$set                  = is_array( $stored ) && isset( $stored[ $key ] ) && '' !== (string) $stored[ $key ];
			$field['instructions'] = trim( $field['instructions'] . ' ' . ( $set ? __( 'A value is stored (hidden). Leave blank to keep it.', 'wic-tp' ) : __( 'Not set.', 'wic-tp' ) ) );
		}
		return $field;
	}

	public static function fields() {
		$tabs     = self::tabs();
		$defaults = wic_agency_defaults();
		$by_tab   = array_fill_keys( array_keys( $tabs ), array() );
		foreach ( WIC_Agency::fields() as $key => $f ) {
			$by_tab[ self::tab_of( $key ) ][] = self::field( $key, $f, $defaults );
		}
		$notes = array(
			'brand'    => __( 'Colours are checked on save against WCAG AA: white text on the primary and accent colours, text on the background and links need 4.5:1; the accent focus ring needs 3:1. A failing combination is refused and the previous colours are kept.', 'wic-tp' ),
			'decision' => __( 'These features are built but switched off, because the functionality list marks them "Decision first". Turn one on only once it has been agreed.', 'wic-tp' ),
		);
		$out = array();
		foreach ( $tabs as $tab => $label ) {
			if ( ! $by_tab[ $tab ] ) {
				continue;
			}
			$out[] = array( 'name' => 'tab_' . $tab, 'label' => $label, 'type' => 'tab', 'placement' => 'top' );
			if ( isset( $notes[ $tab ] ) ) {
				$out[] = array( 'name' => 'note_' . $tab, 'label' => '', 'type' => 'message', 'message' => $notes[ $tab ], 'new_lines' => '' );
			}
			foreach ( $by_tab[ $tab ] as $field ) {
				$out[] = $field;
			}
		}
		WIC_ACF::group(
			self::GROUP,
			__( 'Platform values', 'wic-tp' ),
			$out,
			array( array( array( 'param' => 'options_page', 'operator' => '==', 'value' => self::SLUG ) ) ),
			array( 'label_placement' => 'left', 'style' => 'seamless' )
		);
	}

	/** The ACF field key of one setting (WIC_ACF::group builds keys the same way). */
	private static function field_key( $key ) {
		return 'field_' . self::GROUP . '_' . $key;
	}

	/** The setting key behind an ACF field of this page, or null. */
	private static function key_of( $field ) {
		$prefix = 'field_' . self::GROUP . '_';
		if ( empty( $field['key'] ) || 0 !== strpos( $field['key'], $prefix ) ) {
			return null;
		}
		$key    = substr( $field['key'], strlen( $prefix ) );
		$fields = WIC_Agency::fields();
		return isset( $fields[ $key ] ) ? $key : null;
	}

	/* ------------------------------------------------------------------ */
	/* Storage: the wic_agency option, nothing else                        */
	/* ------------------------------------------------------------------ */

	/** What the old form showed: the stored platform value (never through an agency), else the default for colours, switches and selects. */
	public static function load( $value, $post_id, $field ) {
		if ( self::POST_ID !== $post_id ) {
			return $value;
		}
		$key = self::key_of( $field );
		if ( null === $key ) {
			return $value;
		}
		if ( self::is_secret( $key ) ) {
			return '';
		}
		$opts     = get_option( 'wic_agency', array() );
		$defaults = wic_agency_defaults();
		$type     = $field['type'];
		if ( is_array( $opts ) && isset( $opts[ $key ] ) && '' !== $opts[ $key ] ) {
			$v = $opts[ $key ];
		} elseif ( in_array( $type, array( 'color_picker', 'true_false', 'select' ), true ) && isset( $defaults[ $key ] ) ) {
			$v = $defaults[ $key ];
		} else {
			$v = '';
		}
		if ( is_array( $v ) ) {
			$v = implode( 'textarea' === $type ? "\n" : ',', $v );
		}
		if ( 'date_picker' === $type && preg_match( '/^(\d{4})-(\d{2})-(\d{2})/', (string) $v, $m ) ) {
			$v = $m[1] . $m[2] . $m[3];
		}
		return (string) $v;
	}

	/** Belt and braces: nothing on either page ever becomes an ACF options row. */
	public static function block_write( $check, $value, $post_id, $field ) {
		return self::POST_ID === $post_id || self::ov_agency( $post_id ) ? true : $check;
	}

	/** The posted values as setting => value, unslashed once like options.php did. */
	private static function posted() {
		$acf = isset( $_POST['acf'] ) && is_array( $_POST['acf'] ) ? $_POST['acf'] : array(); // phpcs:ignore WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput -- ACF verified its nonce; values are cleaned by WIC_Agency::sanitize().
		$out = array();
		foreach ( WIC_Agency::fields() as $key => $f ) {
			if ( ! array_key_exists( self::field_key( $key ), $acf ) ) {
				continue;
			}
			$v = wp_unslash( $acf[ self::field_key( $key ) ] );
			// Date pickers post Ymd; the platform stores Y-m-d.
			if ( 'date' === WIC_Agency::field_type( $f ) && is_string( $v ) && preg_match( '/^(\d{4})(\d{2})(\d{2})$/', $v, $m ) ) {
				$v = $m[1] . '-' . $m[2] . '-' . $m[3];
			}
			$out[ $key ] = $v;
		}
		return $out;
	}

	private static function is_this_page() {
		return self::POST_ID === acf_request_arg( '_acf_post_id', '' );
	}

	/**
	 * Refuse colours that fail contrast before anything is saved (same check and message as
	 * WIC_Agency::sanitize). Untouched colours never block a save of other settings.
	 */
	public static function validate() {
		if ( ! self::is_this_page() ) {
			return;
		}
		$posted = self::posted();
		$old    = get_option( 'wic_agency', array() );
		$old    = is_array( $old ) ? $old : array();
		$new    = $old;
		foreach ( WIC_Agency::COLOR_KEYS as $k ) {
			if ( array_key_exists( $k, $posted ) ) {
				$new[ $k ] = WIC_Agency::clean_value( $k, $posted[ $k ] );
			}
		}
		$fail = WIC_Agency::contrast_rejects( $new, $old );
		if ( $fail ) {
			acf_add_validation_error( '', WIC_Agency::contrast_message( $fail ) );
		}
	}

	/**
	 * Runs before ACF's own save (priority 10): the whole option is written once through
	 * register_setting's sanitize callback, then ACF is left nothing to store.
	 */
	public static function save( $post_id ) {
		if ( self::POST_ID !== $post_id || ! current_user_can( 'wic_manage_settings' ) ) {
			return;
		}
		$old = get_option( 'wic_agency', array() );
		$old = is_array( $old ) ? $old : array();
		// Settings not on the form (or kept secrets) pass through unchanged; slashed because sanitize() unslashes.
		$in = wp_slash( $old );
		foreach ( self::posted() as $key => $v ) {
			if ( self::is_secret( $key ) && '' === $v ) {
				continue; // Blank keeps the stored credential.
			}
			$in[ $key ] = $v;
		}
		if ( ! has_filter( 'sanitize_option_wic_agency' ) ) {
			WIC_Agency::register();
		}
		update_option( 'wic_agency', $in );
		$errors = get_settings_errors( 'wic_agency' );
		if ( $errors ) {
			set_transient( 'wic_acf_settings_err_' . get_current_user_id(), wp_list_pluck( $errors, 'message' ), 300 );
		}
		$_POST['acf'] = array();
	}

	/* ------------------------------------------------------------------ */
	/* The two screens                                                    */
	/* ------------------------------------------------------------------ */

	/** Notices on both pages; the agency page without an agency opens the platform values. */
	public static function screens() {
		add_action( 'load-' . get_plugin_page_hookname( self::SLUG, 'wic-platform' ), array( __CLASS__, 'screen' ) );
		if ( ! self::multi() ) {
			return;
		}
		add_action(
			'load-' . get_plugin_page_hookname( self::OV_SLUG, 'wic-platform' ),
			function () {
				if ( ! self::chosen_agency() || ! WIC_Agencies::all() ) {
					wp_safe_redirect( admin_url( 'admin.php?page=' . self::SLUG ) );
					exit;
				}
				add_action( 'admin_notices', array( __CLASS__, 'ov_notices' ) );
			},
			5 // Before ACF's own load handler (10) saves anything.
		);
	}

	/** Removed only from the drawn menu (after the access check), so the agency URL still opens. */
	public static function hide_agency_item() {
		remove_submenu_page( 'wic-platform', self::OV_SLUG );
	}

	public static function highlight( $file ) {
		global $plugin_page;
		return self::OV_SLUG === $plugin_page ? self::SLUG : $file;
	}

	/* ------------------------------------------------------------------ */
	/* Notices on the platform page                                       */
	/* ------------------------------------------------------------------ */

	public static function screen() {
		add_action( 'admin_notices', array( __CLASS__, 'notices' ) );
	}

	public static function notices() {
		$multi = self::multi() && WIC_Agencies::all();
		echo '<div class="notice notice-info"><p>';
		echo $multi ? esc_html__( 'These are the platform values. Every agency uses them unless it overrides a setting — choose an agency below to see and change its own values.', 'wic-tp' ) : esc_html__( 'One record drives the portal, the lesson player, certificates and emails.', 'wic-tp' );
		echo ' <a href="' . esc_url( admin_url( 'admin.php?page=wic-settings-register' ) ) . '">' . esc_html__( 'Settings list', 'wic-tp' ) . '</a></p>';
		if ( $multi ) {
			WIC_Agency_Settings::admin_switcher( 0 );
		}
		echo '</div>';
		$errors = get_transient( 'wic_acf_settings_err_' . get_current_user_id() );
		if ( $errors ) {
			delete_transient( 'wic_acf_settings_err_' . get_current_user_id() );
			foreach ( (array) $errors as $e ) {
				echo '<div class="notice notice-error"><p>' . esc_html( $e ) . '</p></div>';
			}
		}
		$now_fail = WIC_Agency::contrast_failures(
			array(
				'color_primary' => wic_setting( 'color_primary' ),
				'color_accent'  => wic_setting( 'color_accent' ),
				'color_ink'     => wic_setting( 'color_ink' ),
				'color_surface' => wic_setting( 'color_surface' ),
			)
		);
		if ( $now_fail ) {
			echo '<div class="notice notice-warning"><p>' . esc_html( WIC_Agency::contrast_message( $now_fail, __( 'The current colours fail WCAG AA contrast. New colours are only accepted when every pair passes:', 'wic-tp' ) ) ) . '</p></div>';
		}
	}

	/* ------------------------------------------------------------------ */
	/* One agency's overrides                                             */
	/* ------------------------------------------------------------------ */

	/** The agency behind an ACF post id of the agency page, or 0. */
	private static function ov_agency( $post_id ) {
		return is_string( $post_id ) && 0 === strpos( $post_id, self::OV_PREFIX ) ? absint( substr( $post_id, strlen( self::OV_PREFIX ) ) ) : 0;
	}

	private static function ov_key( $name ) {
		return 'field_' . self::OV_GROUP . '_' . $name;
	}

	/** The setting behind a field of the agency page: array( key, 'value'|'clear' ), or null. */
	private static function ov_key_of( $field ) {
		$prefix = 'field_' . self::OV_GROUP . '_';
		if ( empty( $field['key'] ) || 0 !== strpos( $field['key'], $prefix ) ) {
			return null;
		}
		$name = substr( $field['key'], strlen( $prefix ) );
		$role = 'value';
		if ( 0 === strpos( $name, 'clear__' ) ) {
			$name = substr( $name, 7 );
			$role = 'clear';
		}
		$settings = self::ov_settings();
		return isset( $settings[ $name ] ) ? array( $name, $role ) : null;
	}

	/** The settings an agency can override, in declaration order. */
	private static function ov_settings() {
		$out  = array();
		$keys = WIC_Agencies::overridable_keys();
		foreach ( WIC_Agency::fields() as $key => $f ) {
			if ( in_array( $key, $keys, true ) ) {
				$out[ $key ] = $f;
			}
		}
		return $out;
	}

	/** One setting as an override field: "inherit" is an explicit choice, or an empty box. */
	private static function ov_field( $key, $f ) {
		$field = array(
			'name'         => $key,
			'label'        => $f[0],
			'instructions' => '',
		);
		switch ( WIC_Agency::field_type( $f ) ) {
			case 'checkbox':
				$field += array(
					'type'       => 'select',
					'choices'    => array(
						''  => __( 'Platform value', 'wic-tp' ),
						'1' => __( 'On', 'wic-tp' ),
						'0' => __( 'Off', 'wic-tp' ),
					),
					'allow_null' => 0,
					'ui'         => 0,
				);
				break;
			case 'select':
				$field += array(
					'type'       => 'select',
					'choices'    => array( '' => __( 'Platform value', 'wic-tp' ) ) + $f[1][1],
					'allow_null' => 0,
					'ui'         => 0,
				);
				break;
			case 'color':
				$field['type'] = 'color_picker';
				break;
			case 'textarea':
				$field += array( 'type' => 'textarea', 'rows' => 3, 'new_lines' => '' );
				break;
			case 'date':
				$field += array( 'type' => 'date_picker', 'display_format' => 'Y-m-d', 'return_format' => 'Y-m-d', 'first_day' => 1 );
				break;
			case 'number':
				$field['type'] = 'number';
				break;
			case 'url':
				$field['type'] = 'url';
				break;
			default:
				$field['type'] = 'text';
		}
		if ( self::is_secret( $key ) ) {
			$field['type'] = 'password';
		}
		return $field;
	}

	public static function ov_fields() {
		$tabs   = self::tabs();
		$by_tab = array_fill_keys( array_keys( $tabs ), array() );
		foreach ( self::ov_settings() as $key => $f ) {
			$by_tab[ self::tab_of( $key ) ][] = self::ov_field( $key, $f );
			if ( self::is_secret( $key ) ) {
				// A blank secret keeps the stored one, so going back to the platform value is its own tick.
				$by_tab[ self::tab_of( $key ) ][] = array(
					'name'    => 'clear__' . $key,
					'label'   => '',
					'type'    => 'true_false',
					/* translators: %s: setting name */
					'message' => sprintf( __( 'Remove this agency\'s own %s and use the platform value', 'wic-tp' ), $f[0] ),
				);
			}
		}
		$out = array(
			array(
				'name'      => 'ov_readonly',
				'label'     => '',
				'type'      => 'message',
				'message'   => '',
				'new_lines' => '',
			),
		);
		foreach ( $tabs as $tab => $label ) {
			if ( ! $by_tab[ $tab ] ) {
				continue;
			}
			$out[] = array( 'name' => 'tab_' . $tab, 'label' => $label, 'type' => 'tab', 'placement' => 'top' );
			if ( 'brand' === $tab ) {
				$out[] = array( 'name' => 'note_brand', 'label' => '', 'type' => 'message', 'message' => __( 'Colours are checked against WCAG AA before they are saved, with the platform colours standing in for any this agency does not set. A failing combination is refused and the previous colours are kept.', 'wic-tp' ), 'new_lines' => '' );
			}
			foreach ( $by_tab[ $tab ] as $field ) {
				$out[] = $field;
			}
		}
		WIC_ACF::group(
			self::OV_GROUP,
			__( 'This agency\'s values', 'wic-tp' ),
			$out,
			array( array( array( 'param' => 'options_page', 'operator' => '==', 'value' => self::OV_SLUG ) ) ),
			array( 'label_placement' => 'left', 'style' => 'seamless' )
		);
	}

	/** The agency's own value as the field shows it; '' (inherit) when it has none. Secrets never. */
	public static function ov_load( $value, $post_id, $field ) {
		$agency = self::ov_agency( $post_id );
		if ( ! $agency ) {
			return $value;
		}
		$k = self::ov_key_of( $field );
		if ( ! $k ) {
			// Anything else on this page (tabs, messages) has no stored value.
			return ! empty( $field['key'] ) && 0 === strpos( $field['key'], 'field_' . self::OV_GROUP . '_' ) ? '' : $value;
		}
		list( $key, $role ) = $k;
		if ( 'clear' === $role ) {
			return 0;
		}
		if ( self::is_secret( $key ) ) {
			return '';
		}
		$own = WIC_Agency_Settings::agency_value( $agency, $key );
		if ( 'name' === $key && null === $own ) {
			$a   = WIC_Agencies::get( $agency );
			$own = $a ? $a->name : null; // The record's own name always stands for the agency.
		}
		if ( null === $own ) {
			return '';
		}
		$type = WIC_Agency::field_type( WIC_Agency::fields()[ $key ] );
		if ( 'checkbox' === $type ) {
			return (int) $own ? '1' : '0';
		}
		if ( is_array( $own ) ) {
			$own = implode( 'textarea' === $type ? "\n" : ',', $own );
		}
		return 'date' === $type ? WIC_ACF::date_to_ymd( $own ) : (string) $own;
	}

	/**
	 * While a field of the agency page is drawn: the platform value and where this agency's
	 * value comes from go in the instructions. Read-only people see the table instead.
	 */
	public static function ov_prepare( $field ) {
		if ( empty( $field['key'] ) || 0 !== strpos( $field['key'], 'field_' . self::OV_GROUP . '_' ) ) {
			return $field;
		}
		$agency = self::chosen_agency();
		$admin  = WIC_Agency_Settings::is_platform_admin( get_current_user_id() );
		if ( self::ov_key( 'ov_readonly' ) === $field['key'] ) {
			if ( $admin ) {
				return false;
			}
			ob_start();
			echo '<p>' . esc_html__( 'Read only. Your look and feel is changed under "Look and feel" in the portal; other settings are changed by the platform team, so every agency stays on one product.', 'wic-tp' ) . '</p>';
			WIC_Agency_Settings::readonly_table( $agency );
			$field['message'] = (string) ob_get_clean();
			return $field;
		}
		if ( ! $admin ) {
			return false;
		}
		$k = self::ov_key_of( $field );
		if ( ! $k ) {
			return $field;
		}
		list( $key, $role ) = $k;
		$f   = WIC_Agency::fields()[ $key ];
		$own = WIC_Agency_Settings::agency_value( $agency, $key );
		if ( 'clear' === $role ) {
			return null === $own ? false : $field;
		}
		$type     = WIC_Agency::field_type( $f );
		$platform = WIC_Agency_Settings::display( $key, $f, WIC_Agency_Settings::platform_value( $key ) );
		$from     = null === $own ? __( 'Now: inherits the platform value.', 'wic-tp' ) : __( 'Now: this agency\'s own value.', 'wic-tp' );
		/* translators: %s: the platform value in words */
		$lead = sprintf( __( 'Platform value: %s.', 'wic-tp' ), $platform );
		$hint = '';
		if ( in_array( $type, array( 'checkbox', 'select' ), true ) ) {
			/* translators: %s: the platform value in words */
			$field['choices'][''] = sprintf( __( 'Platform value (%s)', 'wic-tp' ), $platform );
		} elseif ( self::is_secret( $key ) ) {
			$hint = null !== $own ? __( 'This agency has its own value (hidden). Leave blank to keep it.', 'wic-tp' ) : __( 'Leave blank to use the platform value.', 'wic-tp' );
		} else {
			$hint = __( 'Leave empty to use the platform value.', 'wic-tp' );
			if ( ! in_array( $type, array( 'color', 'date' ), true ) ) {
				$pv                   = WIC_Agency_Settings::platform_value( $key );
				$field['placeholder'] = is_array( $pv ) ? implode( ', ', $pv ) : (string) $pv;
			}
		}
		$field['instructions'] = trim( $lead . ' ' . $from . ' ' . $hint . ( empty( $f[2] ) ? '' : ' ' . $f[2] ) );
		return $field;
	}

	/**
	 * Runs before ACF's own save: each posted setting becomes "own value" or "inherit" and
	 * goes through WIC_Agency_Settings::save_overrides(). ACF stores nothing.
	 */
	public static function ov_save( $post_id ) {
		$agency = self::ov_agency( $post_id );
		if ( ! $agency ) {
			return;
		}
		$acf          = isset( $_POST['acf'] ) && is_array( $_POST['acf'] ) ? wp_unslash( $_POST['acf'] ) : array(); // phpcs:ignore WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput -- ACF verified its nonce; cleaned in clean_settings().
		$_POST['acf'] = array();
		if ( ! WIC_Agency_Settings::is_platform_admin( get_current_user_id() ) || self::chosen_agency() !== $agency ) {
			return;
		}
		$mode = array();
		$in   = array();
		foreach ( self::ov_settings() as $key => $f ) {
			$fk = self::ov_key( $key );
			if ( ! array_key_exists( $fk, $acf ) ) {
				continue;
			}
			$v = is_array( $acf[ $fk ] ) ? $acf[ $fk ] : trim( (string) $acf[ $fk ] );
			if ( self::is_secret( $key ) ) {
				// Blank keeps a stored value (save_overrides), and inherits when there is none.
				$mode[ $key ] = empty( $acf[ self::ov_key( 'clear__' . $key ) ] ) ? 'own' : 'inherit';
				$in[ $key ]   = $v;
				continue;
			}
			if ( 'date' === WIC_Agency::field_type( $f ) && '' !== $v ) {
				$v = WIC_ACF::ymd_to_date( $v );
			}
			$mode[ $key ] = '' === $v || array() === $v ? 'inherit' : 'own';
			$in[ $key ]   = $v;
		}
		if ( true === WIC_Agency_Settings::save_overrides( $agency, $mode, $in ) ) {
			set_transient( self::OV_REFUSED . get_current_user_id(), 1, 300 );
		}
	}

	public static function ov_notices() {
		$agency = self::chosen_agency();
		$admin  = WIC_Agency_Settings::is_platform_admin( get_current_user_id() );
		$keys   = WIC_Agencies::overridable_keys();
		$count  = 0;
		foreach ( $keys as $k ) {
			if ( null !== WIC_Agency_Settings::agency_value( $agency, $k ) ) {
				$count++;
			}
		}
		echo '<div class="notice notice-info"><p>';
		/* translators: 1: agency name, 2: number of settings */
		echo esc_html( sprintf( _n( '%1$s overrides %2$d setting. Every other setting inherits the platform value, and follows it when the platform value changes.', '%1$s overrides %2$d settings. Every other setting inherits the platform value, and follows it when the platform value changes.', $count, 'wic-tp' ), WIC_Agencies::label( $agency ), $count ) );
		echo ' <a href="' . esc_url( admin_url( 'admin.php?page=wic-settings-register' ) ) . '">' . esc_html__( 'Settings list', 'wic-tp' ) . '</a></p>';
		$only = array();
		foreach ( WIC_Agency::fields() as $key => $f ) {
			if ( ! in_array( $key, $keys, true ) ) {
				$only[] = $f[0];
			}
		}
		if ( $admin && $only ) {
			/* translators: %s: list of setting names */
			echo '<p class="description">' . esc_html( sprintf( __( 'Platform only, because they are about the relationship between agencies: %s.', 'wic-tp' ), implode( ', ', $only ) ) ) . '</p>';
		}
		WIC_Agency_Settings::admin_switcher( $agency );
		echo '</div>';
		if ( get_transient( self::OV_REFUSED . get_current_user_id() ) ) {
			delete_transient( self::OV_REFUSED . get_current_user_id() );
			$detail = get_transient( 'wic_contrast_err_' . get_current_user_id() );
			echo '<div class="notice notice-error"><p>' . esc_html( $detail ? $detail : __( 'Colours not saved — they fail WCAG AA contrast, so the previous colours were kept.', 'wic-tp' ) ) . '</p></div>';
		}
	}
}

add_action( 'wic_init', array( 'WIC_ACF_Settings', 'init' ) );
