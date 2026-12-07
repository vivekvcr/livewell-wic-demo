<?php
/**
 * ACF bridge: the shared rules for the WP-admin edit screens, which are all ACF field groups
 * (ACF Pro, or Secure Custom Fields, the WordPress.org fork with the same API).
 *
 * ACF is required for the edit screens. Without it an administrator sees a notice asking for
 * it, and the edit screens show only the title and body. Everything else keeps working: the
 * portal, the player, the portal authoring editor, reports and emails read plain post meta,
 * user meta and options, never ACF.
 *
 * The platform keeps reading the same post meta, user meta and options it always has. ACF is
 * only the editing screen, so:
 * - fields are registered in code (`acf/include_fields`) and named after the existing keys;
 * - values that the platform stores in a shape ACF does not use (JSON, Y-m-d dates) go through
 *   a bridge that converts on load and on save, and the ACF copy is never stored;
 * - ACF post ids are either a post ID or `user_{ID}` for the user profile screens
 *   (WIC_ACF::object_of()); the bridges and WIC_ACF_Store handle both.
 *
 * Field group files: includes/modules/acf-*.php. Each calls WIC_ACF::group() (directly or
 * through WIC_ACF_Store::screen()). Keys come from WIC_ACF::keyed() and must not change.
 */

defined( 'ABSPATH' ) || exit;

class WIC_ACF {

	/** JSON bridges: field key => [ meta key, rows_from_stored, stored_from_rows ]. */
	private static $bridges = array();

	/** Date bridges: field key => meta key (stored as Y-m-d, ACF uses Ymd). */
	private static $dates = array();

	public static function init() {
		if ( ! self::active() ) {
			add_action( 'admin_notices', array( __CLASS__, 'missing_notice' ) );
			add_action( 'network_admin_notices', array( __CLASS__, 'missing_notice' ) );
			return;
		}
		add_action( 'acf/save_post', array( __CLASS__, 'save_bridges' ), 5 );
		add_filter( 'acf/load_value', array( __CLASS__, 'load_bridge' ), 10, 3 );
		add_filter( 'acf/update_value', array( __CLASS__, 'update_date' ), 10, 3 );
		add_filter( 'acf/load_value', array( __CLASS__, 'load_date' ), 10, 3 );
	}

	/** True when ACF's API (ACF Pro or Secure Custom Fields) is loaded. */
	public static function active() {
		return function_exists( 'acf_add_local_field_group' );
	}

	/**
	 * ACF or SCF is missing: the edit screens have no fields. Shown to people who can install
	 * plugins, and to platform administrators, who are told to ask for it.
	 */
	public static function missing_notice() {
		if ( ! current_user_can( 'activate_plugins' ) && ! current_user_can( 'wic_manage_settings' ) ) {
			return;
		}
		echo '<div class="notice notice-error"><p><strong>' . esc_html__( 'WIC Training Platform needs Advanced Custom Fields.', 'wic-tp' ) . '</strong> ';
		echo esc_html__( 'Its edit screens (course, module and slide settings, sessions, forms, documents, paths, clips, training videos, user profiles and the agency settings) are built with ACF Pro or Secure Custom Fields. Until one of them is active those screens show no fields. The portal, the lesson player and the portal authoring editor keep working.', 'wic-tp' );
		echo '</p><p>';
		if ( current_user_can( 'install_plugins' ) ) {
			$url = is_multisite() ? network_admin_url( 'plugin-install.php?s=secure-custom-fields&tab=search&type=term' ) : admin_url( 'plugin-install.php?s=secure-custom-fields&tab=search&type=term' );
			echo '<a class="button button-primary" href="' . esc_url( $url ) . '">' . esc_html__( 'Install Secure Custom Fields', 'wic-tp' ) . '</a> ';
			echo '<span class="description">' . esc_html__( 'Plugins → Add New. ACF Pro works too, if you have a licence.', 'wic-tp' ) . '</span>';
		} else {
			echo esc_html__( 'Ask the site administrator to install and activate Secure Custom Fields (or ACF Pro).', 'wic-tp' );
		}
		echo '</p></div>';
	}

	/**
	 * What an ACF post id points at: array( 'post', ID ), array( 'user', ID ), or null for
	 * anything else (options pages, terms, the settings screens' own ids).
	 */
	public static function object_of( $post_id ) {
		if ( is_numeric( $post_id ) && (int) $post_id > 0 ) {
			return array( 'post', (int) $post_id );
		}
		if ( is_string( $post_id ) && preg_match( '/^user_(\d+)$/', $post_id, $m ) && (int) $m[1] > 0 ) {
			return array( 'user', (int) $m[1] );
		}
		return null;
	}

	/** Read / write one platform meta value for an ACF post id (post meta or user meta). */
	public static function get_meta( $post_id, $key ) {
		$o = self::object_of( $post_id );
		if ( ! $o ) {
			return '';
		}
		return 'user' === $o[0] ? get_user_meta( $o[1], $key, true ) : get_post_meta( $o[1], $key, true );
	}

	/** $value is unslashed; it is slashed here, as update_*_meta() expects. */
	public static function update_meta( $post_id, $key, $value ) {
		$o = self::object_of( $post_id );
		if ( $o ) {
			'user' === $o[0] ? update_user_meta( $o[1], $key, wp_slash( $value ) ) : update_post_meta( $o[1], $key, wp_slash( $value ) );
		}
	}

	public static function delete_meta( $post_id, $key ) {
		$o = self::object_of( $post_id );
		if ( $o ) {
			'user' === $o[0] ? delete_user_meta( $o[1], $key ) : delete_post_meta( $o[1], $key );
		}
	}

	/**
	 * Register a field group. $fields use ACF's normal arrays; a missing 'key' is made from the
	 * group key and the field name, so keys stay stable between releases.
	 */
	public static function group( $key, $title, $fields, $location, $args = array() ) {
		if ( ! self::active() ) {
			return;
		}
		$fields = self::keyed( $key, $fields );
		acf_add_local_field_group(
			array_merge(
				array(
					'key'                   => 'group_' . $key,
					'title'                 => $title,
					'fields'                => $fields,
					'location'              => $location,
					'position'              => 'normal',
					'style'                 => 'default',
					'label_placement'       => 'top',
					'instruction_placement' => 'label',
					'active'                => true,
				),
				$args
			)
		);
	}

	private static function keyed( $prefix, $fields ) {
		foreach ( $fields as $i => $f ) {
			if ( empty( $f['key'] ) ) {
				$fields[ $i ]['key'] = 'field_' . $prefix . '_' . trim( $f['name'], '_' );
			}
			foreach ( array( 'sub_fields', 'layouts' ) as $child ) {
				if ( ! empty( $f[ $child ] ) ) {
					if ( 'layouts' === $child ) {
						foreach ( $f['layouts'] as $li => $layout ) {
							$fields[ $i ]['layouts'][ $li ]['key']        = isset( $layout['key'] ) ? $layout['key'] : 'layout_' . $prefix . '_' . $layout['name'];
							$fields[ $i ]['layouts'][ $li ]['sub_fields'] = self::keyed( $prefix . '_' . $layout['name'], isset( $layout['sub_fields'] ) ? $layout['sub_fields'] : array() );
						}
					} else {
						$fields[ $i ]['sub_fields'] = self::keyed( $prefix . '_' . trim( $f['name'], '_' ), $f['sub_fields'] );
					}
				}
			}
		}
		return $fields;
	}

	/** Location rule for one post type. */
	public static function on_type( $post_type ) {
		return array( array( array( 'param' => 'post_type', 'operator' => '==', 'value' => $post_type ) ) );
	}

	/** Location rule for the WP-admin user profile screens (profile.php and user-edit.php). */
	public static function on_user_edit() {
		return array( array( array( 'param' => 'user_form', 'operator' => '==', 'value' => 'edit' ) ) );
	}

	/**
	 * Store a field the platform keeps as JSON (questions, layers, credits…). The ACF field
	 * (usually a repeater) is filled from the JSON on load; on save its rows are turned back
	 * into the JSON meta, and ACF's own copy is dropped.
	 *
	 * @param string   $field_key  The ACF field key.
	 * @param string   $meta_key   The platform's meta key.
	 * @param callable $to_rows    fn( decoded stored value, $object_id ) => ACF value.
	 * @param callable $from_rows  fn( ACF value as posted, $object_id ) => value to store (array/scalar; arrays are JSON-encoded).
	 */
	public static function json_bridge( $field_key, $meta_key, $to_rows, $from_rows ) {
		self::$bridges[ $field_key ] = array( $meta_key, $to_rows, $from_rows );
	}

	public static function load_bridge( $value, $post_id, $field ) {
		$o = self::object_of( $post_id );
		if ( empty( $field['key'] ) || ! isset( self::$bridges[ $field['key'] ] ) || ! $o ) {
			return $value;
		}
		list( $meta, $to_rows ) = self::$bridges[ $field['key'] ];
		$raw     = self::get_meta( $post_id, $meta );
		$decoded = is_string( $raw ) && '' !== $raw ? json_decode( $raw, true ) : $raw;
		return call_user_func( $to_rows, null === $decoded ? $raw : $decoded, $o[1] );
	}

	/** Runs before ACF writes anything: bridged fields are converted and removed from the post. */
	public static function save_bridges( $post_id ) {
		$o = self::object_of( $post_id );
		if ( ! $o || empty( $_POST['acf'] ) || ! is_array( $_POST['acf'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification -- ACF has verified its own nonce before acf/save_post.
			return;
		}
		foreach ( self::$bridges as $key => $b ) {
			if ( ! array_key_exists( $key, $_POST['acf'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
				continue;
			}
			$posted = wp_unslash( $_POST['acf'][ $key ] ); // phpcs:ignore WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput -- each bridge sanitizes its own shape.
			$stored = call_user_func( $b[2], $posted, $o[1] );
			if ( null === $stored || '' === $stored || array() === $stored ) {
				self::delete_meta( $post_id, $b[0] );
			} else {
				self::update_meta( $post_id, $b[0], is_array( $stored ) ? wp_json_encode( $stored ) : $stored );
			}
			unset( $_POST['acf'][ $key ] ); // phpcs:ignore WordPress.Security.NonceVerification
		}
	}

	/** A date field whose meta the platform keeps as Y-m-d. */
	public static function ymd_date( $field_key, $meta_key ) {
		self::$dates[ $field_key ] = $meta_key;
	}

	public static function update_date( $value, $post_id, $field ) {
		if ( ! empty( $field['key'] ) && isset( self::$dates[ $field['key'] ] ) && preg_match( '/^(\d{4})(\d{2})(\d{2})$/', (string) $value, $m ) ) {
			return $m[1] . '-' . $m[2] . '-' . $m[3];
		}
		return $value;
	}

	public static function load_date( $value, $post_id, $field ) {
		if ( ! empty( $field['key'] ) && isset( self::$dates[ $field['key'] ] ) && preg_match( '/^(\d{4})-(\d{2})-(\d{2})/', (string) $value, $m ) ) {
			return $m[1] . $m[2] . $m[3];
		}
		return $value;
	}

	/** Ymd (as an ACF date picker posts it) → Y-m-d; anything else that is already Y-m-d passes; else ''. */
	public static function ymd_to_date( $v ) {
		$v = trim( (string) $v );
		if ( preg_match( '/^(\d{4})(\d{2})(\d{2})$/', $v, $m ) ) {
			return $m[1] . '-' . $m[2] . '-' . $m[3];
		}
		return preg_match( '/^\d{4}-\d{2}-\d{2}$/', $v ) ? $v : '';
	}

	/** Y-m-d → Ymd for a date picker's value. */
	public static function date_to_ymd( $v ) {
		return preg_match( '/^(\d{4})-(\d{2})-(\d{2})/', (string) $v, $m ) ? $m[1] . $m[2] . $m[3] : '';
	}

	/** Choices for a post-object style select: id => title, for one post type. */
	public static function post_choices( $post_type, $status = 'publish' ) {
		$out = array();
		foreach ( get_posts( array( 'post_type' => $post_type, 'post_status' => $status, 'posts_per_page' => -1, 'orderby' => 'title', 'order' => 'ASC' ) ) as $p ) {
			$out[ $p->ID ] = get_the_title( $p );
		}
		return $out;
	}
}

add_action( 'wic_init', array( 'WIC_ACF', 'init' ) );
