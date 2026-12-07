<?php
/**
 * ACF edit screens for the smaller content types: sessions, competency checklists,
 * requirements, signed forms, library documents, learning paths, refresher clips and vendor
 * resources. The boxes these types add to the course screen are in acf-course-boxes.php.
 *
 * Every field here is stored by a save callback that repeats the old meta box handler line by
 * line, so the platform keeps reading exactly what it read before (serialized arrays stay
 * arrays, "0" stays "0", ids stay ids) and ACF never keeps a copy of its own. That is also why
 * the side effects (waiting-list promotion, recording notices, form version bumps, audits,
 * course targeting) sit in the same callbacks: they ran inside the old handlers too.
 */

defined( 'ABSPATH' ) || exit;

/**
 * One ACF screen = one group + one loader (meta => values shown) + one saver (posted values
 * => meta, exactly as the old box stored them). Used by acf-types.php, acf-course-boxes.php
 * and acf-users.php (user profile screens, user meta instead of post meta).
 *
 * Unlike WIC_ACF::json_bridge (one field, JSON), a screen stores several fields in one go,
 * which the old handlers need: a version bump depends on a checkbox, the job roles of an
 * audience are merged into the roles array, a slide is only kept if it is in the course.
 */
class WIC_ACF_Store {

	/** Field key => array( screen key, name ). */
	private static $fields = array();

	/** Screen key => array( 'object' => post|user, 'load' => callable, 'save' => callable, 'keys' => name => field key ). */
	private static $screens = array();

	/** Loaded values per screen and post (or user). */
	private static $cache = array();

	private static $booted = false;

	private static function boot() {
		if ( self::$booted ) {
			return;
		}
		self::$booted = true;
		// After ACF's own type/name/key variations (priority 10), so a repeater gets our rows.
		add_filter( 'acf/load_value', array( __CLASS__, 'load' ), 20, 3 );
		// Before ACF writes anything (10) and before the JSON bridges (5): our keys are removed.
		add_action( 'acf/save_post', array( __CLASS__, 'save' ), 4 );
	}

	/** Field key the bridge generates for a name, e.g. field_acf_session_wic_start. */
	public static function k( $prefix, $name ) {
		return 'field_' . $prefix . '_' . trim( $name, '_' );
	}

	/**
	 * Register a screen.
	 *
	 * @param string   $key      Group key (fields become field_<key>_<name>).
	 * @param string   $title    Box title.
	 * @param array    $fields   ACF fields; `name` is the meta key or, for helpers, a wic_ name.
	 * @param string   $type     Post type.
	 * @param array    $args     Extra group args (position…).
	 * @param callable $load     fn( $post_id ) => array( name => value as ACF shows it ).
	 * @param callable $save     fn( array( name => posted value ), $post_id ).
	 */
	public static function screen( $key, $title, $fields, $type, $args, $load, $save ) {
		self::add( 'post', $key, $title, $fields, WIC_ACF::on_type( $type ), $args, $load, $save );
	}

	/**
	 * A screen on the WP-admin user profile (profile.php, user-edit.php). Same contract as
	 * screen(), with the user ID in place of the post ID; ACF's `user_{ID}` post id is
	 * translated here. The saver runs only for the user on the form, and only when the
	 * current user may edit that user; capability rules about single fields stay in the saver.
	 */
	public static function user_screen( $key, $title, $fields, $args, $load, $save ) {
		self::add( 'user', $key, $title, $fields, WIC_ACF::on_user_edit(), $args, $load, $save );
	}

	private static function add( $object, $key, $title, $fields, $location, $args, $load, $save ) {
		if ( ! WIC_ACF::active() ) {
			return;
		}
		self::boot();
		$keys = array();
		foreach ( $fields as $f ) {
			if ( isset( $f['type'] ) && 'message' === $f['type'] ) {
				continue;
			}
			$fk                  = isset( $f['key'] ) ? $f['key'] : self::k( $key, $f['name'] );
			$keys[ $f['name'] ]  = $fk;
			self::$fields[ $fk ] = array( $key, $f['name'] );
		}
		self::$screens[ $key ] = array(
			'object' => $object,
			'load'   => $load,
			'save'   => $save,
			'keys'   => $keys,
		);
		WIC_ACF::group( $key, $title, $fields, $location, $args );
	}

	public static function load( $value, $post_id, $field ) {
		if ( empty( $field['key'] ) || ! isset( self::$fields[ $field['key'] ] ) ) {
			return $value;
		}
		list( $screen, $name ) = self::$fields[ $field['key'] ];
		$o                     = WIC_ACF::object_of( $post_id );
		if ( ! $o || self::$screens[ $screen ]['object'] !== $o[0] ) {
			return $value;
		}
		$ck = $screen . ':' . $o[1];
		if ( ! isset( self::$cache[ $ck ] ) ) {
			self::$cache[ $ck ] = (array) call_user_func( self::$screens[ $screen ]['load'], $o[1] );
		}
		return array_key_exists( $name, self::$cache[ $ck ] ) ? self::$cache[ $ck ][ $name ] : $value;
	}

	/** Whether the current request may save screens of this object (ACF has verified its nonce). */
	private static function may_save( $o ) {
		if ( 'user' === $o[0] ) {
			// Only the person on the profile form; wp_update_user() for anyone else in the same request is left alone.
			$on_form = isset( $_POST['user_id'] ) ? absint( $_POST['user_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification -- ACF verified its nonce.
			return $on_form === $o[1] && current_user_can( 'edit_user', $o[1] );
		}
		return ! ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) && ! wp_is_post_revision( $o[1] ) && current_user_can( 'edit_post', $o[1] );
	}

	/** ACF has verified its nonce and validated the values before acf/save_post. */
	public static function save( $post_id ) {
		$o = WIC_ACF::object_of( $post_id );
		if ( ! $o || empty( $_POST['acf'] ) || ! is_array( $_POST['acf'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			return;
		}
		$allowed = self::may_save( $o );
		foreach ( self::$screens as $key => $s ) {
			if ( $s['object'] !== $o[0] ) {
				continue;
			}
			$vals = array();
			foreach ( $s['keys'] as $name => $fk ) {
				if ( array_key_exists( $fk, $_POST['acf'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
					$vals[ $name ] = wp_unslash( $_POST['acf'][ $fk ] ); // phpcs:ignore WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput -- each saver sanitizes as the old box did.
					unset( $_POST['acf'][ $fk ] ); // phpcs:ignore WordPress.Security.NonceVerification -- never stored by ACF, whether or not it is saved.
				}
			}
			if ( $vals && $allowed ) {
				unset( self::$cache[ $key . ':' . $o[1] ] );
				call_user_func( $s['save'], $vals, $o[1] );
			}
		}
	}

	/** A posted value, or $default when the field was not on the form. */
	public static function v( $vals, $name, $default = '' ) {
		return array_key_exists( $name, $vals ) ? $vals[ $name ] : $default;
	}

	/** Ticked checkbox values (ACF posts '' when none are ticked). */
	public static function picked( $v ) {
		return array_values(
			array_filter(
				array_map( 'strval', (array) $v ),
				function ( $x ) {
					return '' !== $x;
				}
			)
		);
	}

	/** Posted repeater rows as a list of array( name => value ). */
	public static function rows( $posted, $prefix, $names ) {
		$out = array();
		foreach ( is_array( $posted ) ? $posted : array() as $rid => $row ) {
			if ( 'acfcloneindex' === $rid || ! is_array( $row ) ) {
				continue;
			}
			$r = array();
			foreach ( $names as $n ) {
				$fk      = self::k( $prefix, $n );
				$r[ $n ] = isset( $row[ $fk ] ) ? $row[ $fk ] : '';
			}
			$out[] = $r;
		}
		return $out;
	}

	/** The inverse: a list of array( name => value ) as repeater rows. */
	public static function to_rows( $list, $prefix, $names ) {
		$out = array();
		foreach ( (array) $list as $item ) {
			$r = array();
			foreach ( $names as $n ) {
				$r[ self::k( $prefix, $n ) ] = isset( $item[ $n ] ) ? $item[ $n ] : '';
			}
			$out[] = $r;
		}
		return $out;
	}

	/** Fill a field when it is drawn (choices from the database, messages about this post). */
	public static function prepare( $field_key, $callback ) {
		add_filter( 'acf/prepare_field/key=' . $field_key, $callback );
	}

	/** The post being edited. */
	public static function post_id() {
		return isset( $GLOBALS['post'] ) && is_object( $GLOBALS['post'] ) ? (int) $GLOBALS['post']->ID : 0;
	}

	/** The user on the profile screen being drawn (user-edit.php and profile.php set $profileuser). */
	public static function user_id() {
		return isset( $GLOBALS['profileuser'] ) && $GLOBALS['profileuser'] instanceof WP_User ? (int) $GLOBALS['profileuser']->ID : 0;
	}

	/** Course choices with a "None" first, as the old boxes offered them. */
	public static function none_first( $options, $none = null ) {
		$out = array( '0' => null === $none ? __( '— None —', 'wic-tp' ) : $none );
		foreach ( $options as $id => $t ) {
			$out[ (string) $id ] = $t;
		}
		return $out;
	}

	/* ------------------------------------------------------------------ */
	/* Audience: groups, roles and job roles, read by WIC_E::matches()    */
	/* ------------------------------------------------------------------ */

	/**
	 * Groups, roles, job roles and (optionally) agency. Job roles are a separate checkbox list
	 * here but are stored inside the roles array as "job:<key>", exactly as the old boxes did,
	 * so WIC_E::matches() is unchanged.
	 */
	public static function audience_fields( $key, $meta_prefix, $with_agency ) {
		$fields = array(
			array(
				'name'    => $meta_prefix . '_groups',
				'label'   => __( 'Groups', 'wic-tp' ),
				'type'    => 'checkbox',
				'layout'  => 'horizontal',
				'choices' => array(),
			),
			array(
				'name'    => $meta_prefix . '_roles',
				'label'   => __( 'Roles', 'wic-tp' ),
				'type'    => 'checkbox',
				'layout'  => 'horizontal',
				'choices' => array(),
			),
			array(
				'name'    => 'wic' . $meta_prefix . '_jobs',
				'label'   => __( 'Job roles', 'wic-tp' ),
				'type'    => 'checkbox',
				'layout'  => 'horizontal',
				'choices' => array(),
			),
		);
		if ( $with_agency ) {
			$fields[] = array(
				'name'  => $meta_prefix . '_agency',
				'label' => __( 'Only for agency ID (0 = every agency)', 'wic-tp' ),
				'type'  => 'number',
				'min'   => 0,
			);
		}
		self::prepare(
			self::k( $key, $meta_prefix . '_groups' ),
			function ( $f ) {
				$f['choices'] = array();
				foreach ( array( 'staff', 'intern' ) as $g ) {
					$f['choices'][ $g ] = wic_group_label( $g );
				}
				return $f;
			}
		);
		self::prepare(
			self::k( $key, $meta_prefix . '_roles' ),
			function ( $f ) {
				$f['choices'] = self::wic_roles();
				return $f;
			}
		);
		self::prepare(
			self::k( $key, 'wic' . $meta_prefix . '_jobs' ),
			function ( $f ) {
				$f['choices'] = array();
				foreach ( function_exists( 'wic_job_roles' ) ? wic_job_roles() : array() as $k => $label ) {
					$f['choices'][ 'job:' . $k ] = $label;
				}
				return $f['choices'] ? $f : false; // The old box left the row out when there were none.
			}
		);
		return $fields;
	}

	private static function wic_roles() {
		$out = array();
		foreach ( wp_roles()->roles as $k => $r ) {
			if ( 0 === strpos( $k, 'wic_' ) ) {
				$out[ $k ] = translate_user_role( $r['name'] );
			}
		}
		return $out;
	}

	public static function audience_load( $post_id, $meta_prefix, $with_agency ) {
		$roles = array_map( 'strval', (array) get_post_meta( $post_id, $meta_prefix . '_roles', true ) );
		$out   = array(
			$meta_prefix . '_groups'        => array_map( 'strval', (array) get_post_meta( $post_id, $meta_prefix . '_groups', true ) ),
			$meta_prefix . '_roles'         => array_values(
				array_filter(
					$roles,
					function ( $r ) {
						return 0 !== strpos( $r, 'job:' );
					}
				)
			),
			'wic' . $meta_prefix . '_jobs'  => array_values(
				array_filter(
					$roles,
					function ( $r ) {
						return 0 === strpos( $r, 'job:' );
					}
				)
			),
		);
		if ( $with_agency ) {
			$out[ $meta_prefix . '_agency' ] = (string) (int) get_post_meta( $post_id, $meta_prefix . '_agency', true );
		}
		return $out;
	}

	/** Only wic_ roles and set-up job roles are kept; groups are staff/intern. */
	public static function audience_save( $post_id, $vals, $meta_prefix ) {
		$roles_ok = array_keys( self::wic_roles() );
		foreach ( function_exists( 'wic_job_roles' ) ? array_keys( wic_job_roles() ) : array() as $job ) {
			$roles_ok[] = 'job:' . $job;
		}
		$posted = array_merge( self::picked( self::v( $vals, $meta_prefix . '_roles', array() ) ), self::picked( self::v( $vals, 'wic' . $meta_prefix . '_jobs', array() ) ) );
		update_post_meta( $post_id, $meta_prefix . '_groups', array_values( array_intersect( self::picked( self::v( $vals, $meta_prefix . '_groups', array() ) ), array( 'staff', 'intern' ) ) ) );
		update_post_meta( $post_id, $meta_prefix . '_roles', array_values( array_intersect( $posted, $roles_ok ) ) );
		if ( array_key_exists( $meta_prefix . '_agency', $vals ) ) {
			update_post_meta( $post_id, $meta_prefix . '_agency', absint( $vals[ $meta_prefix . '_agency' ] ) );
		}
	}
}

add_action(
	'acf/include_fields',
	function () {
		if ( ! WIC_ACF::active() ) {
			return;
		}
		$s = 'WIC_ACF_Store';

		/* -------------------------------------------------------------- */
		/* Sessions (classroom-sessions.php, "Session details")           */
		/* -------------------------------------------------------------- */
		if ( class_exists( 'WIC_Sessions' ) ) {
			$k = 'acf_session';
			$s::screen(
				$k,
				__( 'Session details', 'wic-tp' ),
				array(
					array(
						'name'    => 'wic_session_intro',
						'label'   => '',
						'type'    => 'message',
						'message' => __( 'The editor above is the description people see when booking.', 'wic-tp' ),
					),
					array(
						'name'           => '_wic_start',
						'label'          => __( 'Starts', 'wic-tp' ),
						'type'           => 'date_time_picker',
						'display_format' => 'Y-m-d H:i',
						'return_format'  => 'Y-m-d H:i',
						'first_day'      => (int) get_option( 'start_of_week' ),
						'required'       => 1,
						'wrapper'        => array( 'width' => '50' ),
					),
					array(
						'name'           => '_wic_end',
						'label'          => __( 'Ends', 'wic-tp' ),
						'type'           => 'date_time_picker',
						'display_format' => 'Y-m-d H:i',
						'return_format'  => 'Y-m-d H:i',
						'first_day'      => (int) get_option( 'start_of_week' ),
						'wrapper'        => array( 'width' => '50' ),
					),
					array(
						'name'  => '_wic_place',
						'label' => __( 'Place', 'wic-tp' ),
						'type'  => 'text',
					),
					array(
						'name'  => '_wic_link',
						'label' => __( 'Video link (online sessions)', 'wic-tp' ),
						'type'  => 'url',
					),
					array(
						'name'    => '_wic_trainer',
						'label'   => __( 'Trainer', 'wic-tp' ),
						'type'    => 'select',
						'choices' => array(),
						'wrapper' => array( 'width' => '50' ),
					),
					array(
						'name'         => '_wic_capacity',
						'label'        => __( 'Capacity', 'wic-tp' ),
						'type'         => 'number',
						'min'          => 0,
						'instructions' => __( '0 = no limit. Bookings past this join a waiting list.', 'wic-tp' ),
						'wrapper'      => array( 'width' => '50' ),
					),
					array(
						'name'         => '_wic_course',
						'label'        => __( 'Linked course', 'wic-tp' ),
						'type'         => 'select',
						'choices'      => array(),
						'instructions' => __( 'Marking someone attended records a completion of this course.', 'wic-tp' ),
					),
					array(
						'name'    => '_wic_recording_course',
						'label'   => __( 'Recording', 'wic-tp' ),
						'type'    => 'select',
						'choices' => array(),
					),
					array(
						'name'         => '_wic_recording_url',
						'label'        => __( 'or a video link', 'wic-tp' ),
						'type'         => 'url',
						'instructions' => __( 'The course is used when both are set. Everyone who booked, attended or missed the session is told once when the recording can be opened (a draft course counts once it is published).', 'wic-tp' ),
					),
				),
				'wic_session',
				array( 'position' => 'normal' ),
				function ( $id ) {
					$m     = WIC_Sessions::meta( $id );
					$stamp = function ( $v ) {
						return $v ? $v . ':00' : '';
					};
					return array(
						'_wic_start'            => $stamp( $m['start'] ),
						'_wic_end'              => $stamp( $m['end'] ),
						'_wic_place'            => $m['place'],
						'_wic_link'             => $m['link'],
						'_wic_trainer'          => (string) $m['trainer'],
						'_wic_capacity'         => (string) $m['capacity'],
						'_wic_course'           => (string) $m['course'],
						'_wic_recording_course' => (string) $m['rec_course'],
						'_wic_recording_url'    => $m['rec_url'],
					);
				},
				// Stored as "Y-m-d H:i" (ACF posts "Y-m-d H:i:s"); a larger capacity promotes people waiting.
				function ( $vals, $post_id ) use ( $s ) {
					$dt = function ( $v ) {
						$v = sanitize_text_field( (string) $v );
						return preg_match( '/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}/', $v ) ? substr( str_replace( 'T', ' ', $v ), 0, 16 ) : '';
					};
					update_post_meta( $post_id, '_wic_start', $dt( $s::v( $vals, '_wic_start' ) ) );
					update_post_meta( $post_id, '_wic_end', $dt( $s::v( $vals, '_wic_end' ) ) );
					update_post_meta( $post_id, '_wic_place', sanitize_text_field( (string) $s::v( $vals, '_wic_place' ) ) );
					update_post_meta( $post_id, '_wic_link', esc_url_raw( (string) $s::v( $vals, '_wic_link' ) ) );
					update_post_meta( $post_id, '_wic_trainer', absint( $s::v( $vals, '_wic_trainer', 0 ) ) );
					update_post_meta( $post_id, '_wic_capacity', absint( $s::v( $vals, '_wic_capacity', 0 ) ) );
					update_post_meta( $post_id, '_wic_course', absint( $s::v( $vals, '_wic_course', 0 ) ) );
					$before = WIC_Sessions::recording_link( $post_id );
					update_post_meta( $post_id, '_wic_recording_course', absint( $s::v( $vals, '_wic_recording_course', 0 ) ) );
					update_post_meta( $post_id, '_wic_recording_url', esc_url_raw( (string) $s::v( $vals, '_wic_recording_url' ) ) );
					// A larger capacity may make room for people waiting.
					WIC_Sessions::promote( $post_id );
					$after = WIC_Sessions::recording_link( $post_id );
					if ( $after && $after !== $before && 'publish' === get_post_status( $post_id ) ) {
						WIC_Sessions::notify_recording( $post_id );
					}
				}
			);
			$s::prepare(
				$s::k( $k, '_wic_trainer' ),
				function ( $f ) use ( $s ) {
					$users = array();
					foreach ( get_users( array( 'role__in' => array( 'wic_admin', 'wic_supervisor', 'wic_author', 'administrator', 'wic_local_admin' ), 'orderby' => 'display_name' ) ) as $u ) {
						$users[ $u->ID ] = $u->display_name;
					}
					$f['choices'] = $s::none_first( $users );
					return $f;
				}
			);
			$s::prepare(
				$s::k( $k, '_wic_course' ),
				function ( $f ) use ( $s ) {
					$f['choices'] = $s::none_first( WIC_E::options( 'wic_course', array( 'publish', 'draft' ) ) );
					return $f;
				}
			);
			$s::prepare(
				$s::k( $k, '_wic_recording_course' ),
				function ( $f ) use ( $s ) {
					$f['choices'] = $s::none_first( WIC_Sessions::recording_course_options() );
					return $f;
				}
			);
			$s::prepare(
				$s::k( $k, '_wic_recording_url' ),
				function ( $f ) {
					if ( current_user_can( 'wic_manage_content' ) ) {
						$f['instructions'] .= ' <a href="' . esc_url( wic_portal_url( 'record_class' ) ) . '">' . esc_html__( 'Turn a recording into a course', 'wic-tp' ) . '</a>';
					}
					return $f;
				}
			);
		}

		/* -------------------------------------------------------------- */
		/* Competency checklists ("Checklist items")                      */
		/* -------------------------------------------------------------- */
		if ( class_exists( 'WIC_Competency' ) ) {
			$k = 'acf_checklist';
			$p = $k . '_wic_items';
			$s::screen(
				$k,
				__( 'Checklist items', 'wic-tp' ),
				array(
					array(
						'name'         => '_wic_items',
						'label'        => __( 'Items to observe', 'wic-tp' ),
						'type'         => 'repeater',
						'layout'       => 'table',
						'button_label' => __( 'Add item', 'wic-tp' ),
						'instructions' => __( 'Each state writes its own checklist. Write each item as something an observer can see the person do.', 'wic-tp' ),
						'sub_fields'   => array(
							array(
								'name'  => 'item',
								'label' => __( 'Item', 'wic-tp' ),
								'type'  => 'text',
							),
						),
					),
					array(
						'name'    => '_wic_course',
						'label'   => __( 'A pass completes this course', 'wic-tp' ),
						'type'    => 'select',
						'choices' => array(),
						'wrapper' => array( 'width' => '60' ),
					),
					array(
						'name'    => '_wic_agency_id',
						'label'   => __( 'Agency ID this checklist belongs to (0 = all)', 'wic-tp' ),
						'type'    => 'number',
						'min'     => 0,
						'wrapper' => array( 'width' => '40' ),
					),
				),
				'wic_checklist',
				array( 'position' => 'normal' ),
				function ( $id ) use ( $s, $p ) {
					$items = array();
					foreach ( WIC_Competency::items( $id ) as $i ) {
						$items[] = array( 'item' => $i );
					}
					return array(
						'_wic_items'     => $s::to_rows( $items, $p, array( 'item' ) ),
						'_wic_course'    => (string) (int) get_post_meta( $id, '_wic_course', true ),
						'_wic_agency_id' => (string) (int) get_post_meta( $id, '_wic_agency_id', true ),
					);
				},
				// Items: a list of trimmed, non-empty strings.
				function ( $vals, $post_id ) use ( $s, $p ) {
					$items = array();
					foreach ( $s::rows( $s::v( $vals, '_wic_items', array() ), $p, array( 'item' ) ) as $r ) {
						$items[] = trim( sanitize_textarea_field( (string) $r['item'] ) );
					}
					update_post_meta( $post_id, '_wic_items', array_values( array_filter( $items ) ) );
					update_post_meta( $post_id, '_wic_course', absint( $s::v( $vals, '_wic_course', 0 ) ) );
					update_post_meta( $post_id, '_wic_agency_id', absint( $s::v( $vals, '_wic_agency_id', 0 ) ) );
				}
			);
			$s::prepare(
				$s::k( $k, '_wic_course' ),
				function ( $f ) use ( $s ) {
					$f['choices'] = $s::none_first( WIC_E::options( 'wic_course', array( 'publish', 'draft' ) ) );
					return $f;
				}
			);
		}

		/* -------------------------------------------------------------- */
		/* Requirements ("Requirement details")                           */
		/* -------------------------------------------------------------- */
		if ( class_exists( 'WIC_Requirements' ) ) {
			$k = 'acf_requirement';
			$s::screen(
				$k,
				__( 'Requirement details', 'wic-tp' ),
				array(
					array(
						'name'         => '_wic_req_source',
						'label'        => __( 'Source / citation', 'wic-tp' ),
						'type'         => 'text',
						'instructions' => __( 'Where the requirement comes from, as written in the source. Leave empty until it has been checked.', 'wic-tp' ),
					),
					array(
						'name'         => '_wic_req_months',
						'label'        => __( 'Must be renewed every (months)', 'wic-tp' ),
						'type'         => 'number',
						'min'          => 0,
						'placeholder'  => '0',
						'instructions' => __( '0 = once.', 'wic-tp' ),
					),
					array(
						'name'    => '_wic_req_groups',
						'label'   => __( 'Required for groups', 'wic-tp' ),
						'type'    => 'checkbox',
						'layout'  => 'horizontal',
						'choices' => array(),
					),
					array(
						'name'    => '_wic_req_roles',
						'label'   => __( 'Required for roles', 'wic-tp' ),
						'type'    => 'checkbox',
						'layout'  => 'horizontal',
						'choices' => array(),
					),
					array(
						'name'         => '_wic_req_clinics',
						'label'        => __( 'Required at clinics', 'wic-tp' ),
						'type'         => 'checkbox',
						'layout'       => 'horizontal',
						'choices'      => array(),
						'instructions' => __( 'Leave a row empty to mean everyone. All ticked rows must match.', 'wic-tp' ),
					),
					array(
						'name'      => 'wic_req_met_by',
						'label'     => __( 'Met by', 'wic-tp' ),
						'type'      => 'message',
						'message'   => '',
						'new_lines' => '',
						'esc_html'  => 0,
					),
				),
				'wic_requirement',
				array( 'position' => 'normal' ),
				function ( $id ) {
					return array(
						'_wic_req_source'  => (string) get_post_meta( $id, '_wic_req_source', true ),
						'_wic_req_months'  => (string) get_post_meta( $id, '_wic_req_months', true ),
						'_wic_req_groups'  => array_map( 'strval', (array) get_post_meta( $id, '_wic_req_groups', true ) ),
						'_wic_req_roles'   => array_map( 'strval', (array) get_post_meta( $id, '_wic_req_roles', true ) ),
						'_wic_req_clinics' => array_map( 'strval', (array) get_post_meta( $id, '_wic_req_clinics', true ) ),
					);
				},
				// Requirement details, with an audit entry.
				function ( $vals, $post_id ) use ( $s ) {
					$months = (string) $s::v( $vals, '_wic_req_months' );
					update_post_meta( $post_id, '_wic_req_source', sanitize_text_field( (string) $s::v( $vals, '_wic_req_source' ) ) );
					update_post_meta( $post_id, '_wic_req_months', '' !== $months ? (string) absint( $months ) : '0' );
					update_post_meta( $post_id, '_wic_req_groups', array_values( array_intersect( $s::picked( $s::v( $vals, '_wic_req_groups', array() ) ), array( 'staff', 'intern' ) ) ) );
					update_post_meta( $post_id, '_wic_req_roles', array_values( array_intersect( $s::picked( $s::v( $vals, '_wic_req_roles', array() ) ), array_keys( WIC_Assign::role_options() ) ) ) );
					update_post_meta( $post_id, '_wic_req_clinics', array_map( 'sanitize_text_field', $s::picked( $s::v( $vals, '_wic_req_clinics', array() ) ) ) );
					wic_audit( 'requirement_save', 'requirement', $post_id );
				}
			);
			$s::prepare(
				$s::k( $k, '_wic_req_groups' ),
				function ( $f ) {
					$f['choices'] = array(
						'staff'  => wic_group_label( 'staff' ),
						'intern' => wic_group_label( 'intern' ),
					);
					return $f;
				}
			);
			$s::prepare(
				$s::k( $k, '_wic_req_roles' ),
				function ( $f ) {
					$f['choices'] = WIC_Assign::role_options();
					return $f;
				}
			);
			$s::prepare(
				$s::k( $k, '_wic_req_clinics' ),
				function ( $f ) {
					$f['choices'] = array();
					foreach ( wic_clinic_options() as $ck => $label ) {
						$f['choices'][ (string) $ck ] = $label;
					}
					return $f;
				}
			);
			// The old box listed the courses that meet the requirement under its fields.
			$s::prepare(
				$s::k( $k, 'wic_req_met_by' ),
				function ( $f ) use ( $s ) {
					$courses = $s::post_id() ? WIC_Requirements::courses_for( $s::post_id() ) : array();
					if ( ! $courses ) {
						$f['message'] = esc_html__( 'No course meets this requirement yet. Tick it in a course\'s "Requirements this course meets" box.', 'wic-tp' );
						return $f;
					}
					$f['message'] = '<ul>';
					foreach ( $courses as $c ) {
						$f['message'] .= '<li><a href="' . esc_url( get_edit_post_link( $c->ID ) ) . '">' . esc_html( $c->post_title ) . '</a></li>';
					}
					$f['message'] .= '</ul>';
					return $f;
				}
			);
		}

		/* -------------------------------------------------------------- */
		/* Signed forms ("Form settings")                                 */
		/* -------------------------------------------------------------- */
		if ( class_exists( 'WIC_Forms' ) ) {
			$k = 'acf_form';
			$s::screen(
				$k,
				__( 'Form settings', 'wic-tp' ),
				array_merge(
					array(
						array(
							'name'      => 'wic_form_version_note',
							'label'     => '',
							'type'      => 'message',
							'message'   => '',
							'new_lines' => '',
							'esc_html'  => 0,
						),
						array(
							'name'    => 'wic_form_bump',
							'label'   => __( 'New version', 'wic-tp' ),
							'type'    => 'true_false',
							'message' => __( 'Save as a new version — everyone must sign again. Earlier signatures stay on the record.', 'wic-tp' ),
						),
						array(
							'name'         => 'wic_form_required_for',
							'label'        => __( 'Required for', 'wic-tp' ),
							'type'         => 'message',
							'message'      => __( 'Which people must sign this form. Leave everything unticked if it is only required by particular courses.', 'wic-tp' ),
						),
					),
					$s::audience_fields( $k, '_wic_form', true )
				),
				'wic_form',
				array( 'position' => 'normal' ),
				function ( $id ) use ( $s ) {
					return array( 'wic_form_bump' => 0 ) + $s::audience_load( $id, '_wic_form', true );
				},
				// Version 1 on first save, +1 (and an audit entry) when asked.
				// A new version makes every current signature out of date, so people are asked to
				// sign again through WIC_Forms::outstanding(), as before.
				function ( $vals, $post_id ) use ( $s ) {
					if ( ! get_post_meta( $post_id, '_wic_form_version', true ) ) {
						update_post_meta( $post_id, '_wic_form_version', 1 );
					} elseif ( ! empty( $vals['wic_form_bump'] ) ) {
						$v = WIC_Forms::version( $post_id ) + 1;
						update_post_meta( $post_id, '_wic_form_version', $v );
						wic_audit( 'form_version', 'form', $post_id, array( 'version' => $v ) );
					}
					$s::audience_save( $post_id, $vals, '_wic_form' );
				}
			);
			$s::prepare(
				$s::k( $k, 'wic_form_version_note' ),
				function ( $f ) use ( $s ) {
					global $wpdb;
					$id           = $s::post_id();
					$n            = $id ? (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(DISTINCT user_id) FROM ' . wic_table( 'signatures' ) . ' WHERE form_id = %d AND form_version = %d', $id, WIC_Forms::version( $id ) ) ) : 0; // phpcs:ignore WordPress.DB.DirectDatabaseQuery
					$f['message'] = '<p>' . esc_html__( 'The editor above is the text people read before they sign.', 'wic-tp' ) . '</p><p><strong>' . esc_html__( 'Version', 'wic-tp' ) . ':</strong> ' . (int) WIC_Forms::version( $id )
						/* translators: %d: number of people */
						. ' · ' . esc_html( sprintf( _n( '%d person has signed this version', '%d people have signed this version', $n, 'wic-tp' ), $n ) ) . '</p>';
					return $f;
				}
			);
		}

		/* -------------------------------------------------------------- */
		/* Library documents ("Files and versions", "Who sees this")      */
		/* -------------------------------------------------------------- */
		if ( class_exists( 'WIC_Library' ) ) {
			$k = 'acf_doc';
			$s::screen(
				$k,
				__( 'Files and versions', 'wic-tp' ),
				array(
					array(
						'name'    => 'wic_doc_intro',
						'label'   => '',
						'type'    => 'message',
						'message' => __( 'The editor above is a short description shown in the library. Every file you add is kept; choose which one is current.', 'wic-tp' ),
					),
					array(
						'name'    => '_wic_doc_current',
						'label'   => __( 'Current version', 'wic-tp' ),
						'type'    => 'radio',
						'choices' => array(),
					),
					array(
						'name'         => 'wic_doc_new_file',
						'label'        => __( 'Add a new version: upload a file', 'wic-tp' ),
						'type'         => 'file',
						'return_format' => 'id',
						'library'      => 'all',
						'instructions' => __( 'A new version becomes the current one.', 'wic-tp' ),
						'wrapper'      => array( 'width' => '50' ),
					),
					array(
						'name'    => 'wic_doc_new_url',
						'label'   => __( '…or link to a file', 'wic-tp' ),
						'type'    => 'url',
						'wrapper' => array( 'width' => '50' ),
					),
					array(
						'name'    => 'wic_doc_new_label',
						'label'   => __( 'Version label', 'wic-tp' ),
						'type'    => 'text',
						'wrapper' => array( 'width' => '30' ),
					),
					array(
						'name'    => 'wic_doc_new_note',
						'label'   => __( 'What changed', 'wic-tp' ),
						'type'    => 'text',
						'wrapper' => array( 'width' => '70' ),
					),
				),
				'wic_doc',
				array( 'position' => 'normal' ),
				function ( $id ) {
					return array(
						'_wic_doc_current'  => (string) WIC_Library::current_index( $id ),
						'wic_doc_new_file'  => '',
						'wic_doc_new_url'   => '',
						'wic_doc_new_label' => '',
						'wic_doc_new_note'  => '',
					);
				},
				// Versions: the file comes from the media library (already uploaded), or a link.
				function ( $vals, $post_id ) use ( $s ) {
					$versions = WIC_Library::versions( $post_id );
					$url      = '';
					$att      = absint( $s::v( $vals, 'wic_doc_new_file', 0 ) );
					if ( $att && current_user_can( 'upload_files' ) && 'attachment' === get_post_type( $att ) ) {
						$url = (string) wp_get_attachment_url( $att );
					}
					if ( ! $url ) {
						$att = 0;
						$url = esc_url_raw( (string) $s::v( $vals, 'wic_doc_new_url' ) );
					}
					$current = (string) $s::v( $vals, '_wic_doc_current' );
					if ( $url ) {
						$label      = sanitize_text_field( (string) $s::v( $vals, 'wic_doc_new_label' ) );
						$versions[] = array(
							/* translators: %d: version number */
							'label'      => '' !== $label ? $label : sprintf( __( 'Version %d', 'wic-tp' ), count( $versions ) + 1 ),
							'url'        => $url,
							'attachment' => (int) $att,
							'date'       => wic_now(),
							'note'       => sanitize_text_field( (string) $s::v( $vals, 'wic_doc_new_note' ) ),
						);
						update_post_meta( $post_id, '_wic_doc_versions', $versions );
						update_post_meta( $post_id, '_wic_doc_current', count( $versions ) - 1 );
						wic_audit( 'doc_version', 'doc', $post_id, array( 'version' => count( $versions ) ) );
					} elseif ( '' !== $current && isset( $versions[ absint( $current ) ] ) ) {
						update_post_meta( $post_id, '_wic_doc_current', absint( $current ) );
					}
				}
			);
			$s::prepare(
				$s::k( $k, '_wic_doc_current' ),
				function ( $f ) use ( $s ) {
					$versions = $s::post_id() ? WIC_Library::versions( $s::post_id() ) : array();
					if ( ! $versions ) {
						return false;
					}
					$f['choices'] = array();
					foreach ( $versions as $i => $v ) {
						$f['choices'][ (string) $i ] = esc_html( $v['label'] ) . ' · ' . esc_html( wic_format_date( $v['date'] ) ) . ( '' !== (string) $v['note'] ? ' · ' . esc_html( $v['note'] ) : '' )
							. ' · <a href="' . esc_url( $v['url'] ) . '" target="_blank" rel="noopener">' . esc_html__( 'Open', 'wic-tp' ) . '</a>';
					}
					return $f;
				}
			);
			$s::prepare(
				$s::k( $k, 'wic_doc_new_label' ),
				function ( $f ) use ( $s ) {
					/* translators: %d: version number */
					$f['placeholder'] = sprintf( __( 'Version %d', 'wic-tp' ), count( $s::post_id() ? WIC_Library::versions( $s::post_id() ) : array() ) + 1 );
					return $f;
				}
			);

			$ka = 'acf_doc_audience';
			$s::screen(
				$ka,
				__( 'Who sees this document', 'wic-tp' ),
				array_merge(
					$s::audience_fields( $ka, '_wic_doc', false ),
					array(
						array(
							'name'    => 'wic_doc_everyone',
							'label'   => '',
							'type'    => 'message',
							'message' => __( 'Leave all unticked for everyone.', 'wic-tp' ),
						),
					)
				),
				'wic_doc',
				array( 'position' => 'side' ),
				function ( $id ) use ( $s ) {
					return $s::audience_load( $id, '_wic_doc', false );
				},
				function ( $vals, $post_id ) use ( $s ) {
					$s::audience_save( $post_id, $vals, '_wic_doc' );
				}
			);
		}

		/* -------------------------------------------------------------- */
		/* Learning paths ("Phases and steps")                            */
		/* -------------------------------------------------------------- */
		if ( class_exists( 'WIC_Paths' ) ) {
			$k  = 'acf_path';
			$pp = $k . '_wic_phases';
			$ps = $pp . '_steps';
			$s::screen(
				$k,
				__( 'Phases and steps', 'wic-tp' ),
				array_merge(
					array(
						array(
							'name'         => '_wic_phases',
							'label'        => __( 'Phases', 'wic-tp' ),
							'type'         => 'repeater',
							'layout'       => 'block',
							'button_label' => __( 'Add phase', 'wic-tp' ),
							'collapsed'    => $s::k( $pp, 'name' ),
							'instructions' => __( 'Name each phase (for example "First week"), then choose its steps in order. Drag rows to reorder.', 'wic-tp' ),
							'sub_fields'   => array(
								array(
									'name'  => 'name',
									'label' => __( 'Phase name', 'wic-tp' ),
									'type'  => 'text',
								),
								array(
									'name'         => 'steps',
									'label'        => __( 'Steps', 'wic-tp' ),
									'type'         => 'repeater',
									'layout'       => 'table',
									'button_label' => __( 'Add step', 'wic-tp' ),
									'sub_fields'   => array(
										array(
											'name'       => 'step',
											'label'      => __( 'Step', 'wic-tp' ),
											'type'       => 'select',
											'choices'    => array(),
											'allow_null' => 1,
										),
									),
								),
							),
						),
						array(
							'name'    => 'wic_path_assign_to',
							'label'   => __( 'Assign automatically to', 'wic-tp' ),
							'type'    => 'message',
							'message' => __( 'Applied at approval and when someone changes group. Leave unticked to assign by hand from the portal.', 'wic-tp' ),
						),
					),
					$s::audience_fields( $k, '_wic_path', true )
				),
				'wic_path',
				array( 'position' => 'normal' ),
				function ( $id ) use ( $s, $pp, $ps ) {
					$rows = array();
					foreach ( WIC_Paths::phases( $id ) as $ph ) {
						$steps = array();
						foreach ( (array) ( isset( $ph['steps'] ) ? $ph['steps'] : array() ) as $st ) {
							$steps[] = array( 'step' => (string) $st );
						}
						$rows[] = array(
							'name'  => isset( $ph['name'] ) ? $ph['name'] : '',
							'steps' => $s::to_rows( $steps, $ps, array( 'step' ) ),
						);
					}
					return array( '_wic_phases' => $s::to_rows( $rows, $pp, array( 'name', 'steps' ) ) ) + $s::audience_load( $id, '_wic_path', true );
				},
				// Phases with a name or at least one valid step, then the audience.
				function ( $vals, $post_id ) use ( $s, $pp, $ps ) {
					$out = array();
					foreach ( $s::rows( $s::v( $vals, '_wic_phases', array() ), $pp, array( 'name', 'steps' ) ) as $ph ) {
						$name  = sanitize_text_field( (string) $ph['name'] );
						$steps = array();
						foreach ( $s::rows( $ph['steps'], $ps, array( 'step' ) ) as $st ) {
							if ( preg_match( '/^(course|session|form):(\d+)$/', (string) $st['step'] ) ) {
								$steps[] = (string) $st['step'];
							}
						}
						if ( $steps || '' !== $name ) {
							$out[] = array(
								/* translators: %d: phase number */
								'name'  => '' !== $name ? $name : sprintf( __( 'Phase %d', 'wic-tp' ), count( $out ) + 1 ),
								'steps' => $steps,
							);
						}
					}
					update_post_meta( $post_id, '_wic_phases', $out );
					$s::audience_save( $post_id, $vals, '_wic_path' );
				}
			);
			$s::prepare(
				$s::k( $ps, 'step' ),
				function ( $f ) {
					static $choices = null;
					if ( null === $choices ) {
						$choices = array();
						foreach (
							array(
								'course'  => __( 'Courses', 'wic-tp' ),
								'session' => __( 'Sessions', 'wic-tp' ),
								'form'    => __( 'Forms', 'wic-tp' ),
							) as $type => $label
						) {
							foreach ( WIC_E::options( 'wic_' . $type ) as $id => $t ) {
								$choices[ $label ][ $type . ':' . $id ] = $t;
							}
						}
					}
					$f['choices'] = $choices;
					return $f;
				}
			);
		}

		/* -------------------------------------------------------------- */
		/* Refresher clips ("Clip details")                               */
		/* -------------------------------------------------------------- */
		if ( class_exists( 'WIC_Clips' ) ) {
			$k = 'acf_clip';
			$s::screen(
				$k,
				__( 'Clip details', 'wic-tp' ),
				array(
					array(
						'name'        => '_wic_clip_task',
						'label'       => __( 'The one task it shows', 'wic-tp' ),
						'type'        => 'text',
						'placeholder' => __( 'e.g. Issuing a replacement benefit card', 'wic-tp' ),
					),
					array(
						'name'         => '_wic_clip_url',
						'label'        => __( 'Video', 'wic-tp' ),
						'type'         => 'url',
						'placeholder'  => 'https://',
						'instructions' => __( 'A media-library video file (MP4/WebM) or a YouTube link. Captioned video is required for accessibility.', 'wic-tp' ),
					),
					array(
						'name'        => '_wic_clip_captions',
						'label'       => __( 'Captions file (WebVTT)', 'wic-tp' ),
						'type'        => 'url',
						'placeholder' => 'https://….vtt',
					),
					array(
						'name'         => '_wic_clip_seconds',
						'label'        => __( 'Length (m:ss or seconds)', 'wic-tp' ),
						'type'         => 'text',
						'placeholder'  => '1:15',
						'instructions' => __( 'Filled in automatically for media-library files. Aim for 60 to 90 seconds.', 'wic-tp' ),
					),
					array(
						'name'    => '_wic_clip_course',
						'label'   => __( 'Course it refreshes', 'wic-tp' ),
						'type'    => 'select',
						'choices' => array(),
						'wrapper' => array( 'width' => '50' ),
					),
					array(
						'name'    => '_wic_clip_slide',
						'label'   => __( 'Slide that teaches it in full', 'wic-tp' ),
						'type'    => 'select',
						'choices' => array(),
						'wrapper' => array( 'width' => '50' ),
					),
					array(
						'name'    => 'wic_clip_text_note',
						'label'   => '',
						'type'    => 'message',
						'message' => __( 'Use the main text box for a short written version of the steps: it is searchable and it is the text alternative to the video.', 'wic-tp' ),
					),
				),
				WIC_Clips::CPT,
				array( 'position' => 'normal' ),
				function ( $id ) {
					$c = WIC_Clips::clip( $id );
					return array(
						'_wic_clip_task'     => $c['task'],
						'_wic_clip_url'      => $c['url'],
						'_wic_clip_captions' => $c['captions'],
						'_wic_clip_seconds'  => $c['seconds'] ? sprintf( '%d:%02d', floor( $c['seconds'] / 60 ), $c['seconds'] % 60 ) : '',
						'_wic_clip_course'   => (string) $c['course'],
						'_wic_clip_slide'    => (string) $c['slide'],
					);
				},
				// Length parsed or detected, slide kept only inside the course.
				function ( $vals, $post_id ) use ( $s ) {
					$url  = esc_url_raw( (string) $s::v( $vals, '_wic_clip_url' ) );
					$secs = 0;
					$raw  = (string) $s::v( $vals, '_wic_clip_seconds' );
					if ( '' !== trim( $raw ) ) {
						$parts = array_reverse( array_map( 'intval', explode( ':', sanitize_text_field( $raw ) ) ) );
						$secs  = ( isset( $parts[0] ) ? $parts[0] : 0 ) + 60 * ( isset( $parts[1] ) ? $parts[1] : 0 );
					}
					if ( ! $secs ) {
						$secs = WIC_Clips::detect_seconds( $url );
					}
					$course = absint( $s::v( $vals, '_wic_clip_course', 0 ) );
					$slide  = absint( $s::v( $vals, '_wic_clip_slide', 0 ) );
					if ( $slide && ( ! $course || ! isset( WIC_Content::flat_slides( $course )[ $slide ] ) ) ) {
						$slide = 0; // A slide only makes sense inside the linked course.
					}
					update_post_meta( $post_id, '_wic_clip_url', $url );
					update_post_meta( $post_id, '_wic_clip_captions', esc_url_raw( (string) $s::v( $vals, '_wic_clip_captions' ) ) );
					update_post_meta( $post_id, '_wic_clip_task', sanitize_text_field( (string) $s::v( $vals, '_wic_clip_task' ) ) );
					update_post_meta( $post_id, '_wic_clip_seconds', $secs );
					update_post_meta( $post_id, '_wic_clip_course', $course );
					update_post_meta( $post_id, '_wic_clip_slide', $slide );
				}
			);
			// The 60–90 s warning the old box showed above its fields (the admin notice stays too).
			$s::prepare(
				$s::k( $k, '_wic_clip_seconds' ),
				function ( $f ) use ( $s ) {
					$id   = $s::post_id();
					$warn = $id && 'auto-draft' !== get_post_status( $id ) ? WIC_Clips::length_warning( get_post_meta( $id, '_wic_clip_seconds', true ) ) : '';
					if ( $warn ) {
						$f['instructions'] = '<strong style="color:#b32d2e">' . esc_html( $warn ) . '</strong> ' . $f['instructions'];
					}
					return $f;
				}
			);
			$s::prepare(
				$s::k( $k, '_wic_clip_course' ),
				function ( $f ) use ( $s ) {
					$f['choices'] = $s::none_first( WIC_E::options( 'wic_course', array( 'publish', 'draft' ) ) );
					return $f;
				}
			);
			$s::prepare(
				$s::k( $k, '_wic_clip_slide' ),
				function ( $f ) use ( $s ) {
					$id     = $s::post_id();
					$course = $id ? (int) get_post_meta( $id, '_wic_clip_course', true ) : 0;
					$list   = array();
					foreach ( array_keys( $course ? WIC_Content::flat_slides( $course ) : array() ) as $i => $sid ) {
						$list[ $sid ] = ( $i + 1 ) . '. ' . get_the_title( $sid );
					}
					$f['choices'] = $s::none_first( $list, __( '— Whole course —', 'wic-tp' ) );
					if ( ! $list ) {
						$f['instructions'] = __( 'Choose the course and save; the slides of that course are then listed here.', 'wic-tp' );
					}
					return $f;
				}
			);
		}

		/* -------------------------------------------------------------- */
		/* Vendor resources ("File or link")                              */
		/* -------------------------------------------------------------- */
		if ( class_exists( 'WIC_Vendor' ) ) {
			$s::screen(
				'acf_vendor_res',
				__( 'File or link', 'wic-tp' ),
				array(
					array(
						'name'         => '_wic_file_url',
						'label'        => __( 'File or page URL (optional)', 'wic-tp' ),
						'type'         => 'url',
						'instructions' => __( 'Upload a guide or form in Media and paste its URL here. Shown to approved vendors on the vendor portal.', 'wic-tp' ),
					),
				),
				'wic_vendor_res',
				array( 'position' => 'normal' ),
				function ( $id ) {
					return array( '_wic_file_url' => (string) get_post_meta( $id, '_wic_file_url', true ) );
				},
				function ( $vals, $post_id ) use ( $s ) {
					update_post_meta( $post_id, '_wic_file_url', esc_url_raw( (string) $s::v( $vals, '_wic_file_url' ) ) );
				}
			);
		}
	}
);
