<?php
/**
 * ACF edit screens for courses and modules: "Course settings" and "Module settings" (read by
 * class-content.php) and the "Player and retake options" / "Question options" side groups (read
 * by questions-bank.php). Same meta keys and stored formats the meta boxes they replaced used:
 * flags are '1' or '', numbers are digit strings or '', groups an array of slugs.
 *
 * What the old save handlers did beyond storing fields still happens after an ACF save:
 * starting a new course version, giving a new course version 1, only one pre-test module
 * per course, and moving a module or slide under its parent (post_parent, not meta).
 *
 * The shared helpers (WIC_ACF_Content) are also used by the slide screens in acf-slide.php.
 */

defined( 'ABSPATH' ) || exit;

class WIC_ACF_Content {

	/** Field keys shown on the screen but never stored as meta (parent, "start a new version"). */
	private static $unsaved = array();

	public static function init() {
		if ( ! WIC_ACF::active() ) {
			return;
		}
		add_filter( 'acf/pre_update_value', array( __CLASS__, 'skip_unsaved' ), 10, 4 );
		add_filter( 'wp_insert_post_data', array( __CLASS__, 'post_data' ), 10, 2 );
		add_action( 'acf/save_post', array( __CLASS__, 'after_save' ), 20 );
	}

	/* ------------------------------------------------------------ helpers */

	/**
	 * Store a field in exactly the format the old box did. ACF's own storage differs in small
	 * ways that the platform notices ('0' instead of '' for an unticked box, '12.5' in an
	 * integer field), so each field gets the old handler's sanitizer.
	 *
	 * @param string          $key ACF field key.
	 * @param string|callable $how flag | int | float | text | textarea | url, or fn( $value ).
	 */
	public static function clean( $key, $how ) {
		$map = array(
			'flag'     => function ( $v ) {
				return empty( $v ) ? '' : '1';
			},
			'int'      => function ( $v ) {
				return is_scalar( $v ) && '' !== (string) $v ? (string) absint( $v ) : '';
			},
			'float'    => function ( $v ) {
				return is_scalar( $v ) && '' !== (string) $v ? (string) (float) $v : '';
			},
			'text'     => function ( $v ) {
				return sanitize_text_field( (string) $v );
			},
			'textarea' => function ( $v ) {
				return sanitize_textarea_field( (string) $v );
			},
			'url'      => function ( $v ) {
				return esc_url_raw( trim( (string) $v ) );
			},
		);
		$cb  = is_string( $how ) && isset( $map[ $how ] ) ? $map[ $how ] : $how;
		add_filter(
			'acf/update_value/key=' . $key,
			function ( $value ) use ( $cb ) {
				return call_user_func( $cb, $value );
			}
		);
	}

	/** A field that is only an input for a side effect; ACF must not store it. */
	public static function unsaved( $key ) {
		self::$unsaved[ $key ] = true;
	}

	public static function skip_unsaved( $check, $value, $post_id, $field ) {
		return ! empty( $field['key'] ) && isset( self::$unsaved[ $field['key'] ] ) ? true : $check;
	}

	/** Change a field just before it is drawn (choices, placeholders, live status text). */
	public static function prepare( $key, $cb ) {
		add_filter( 'acf/prepare_field/key=' . $key, $cb );
	}

	/** Print markup after a field. Used for buttons and status panels, which wp_kses would strip from a message. */
	public static function after( $key, $cb ) {
		add_action( 'acf/render_field/key=' . $key, $cb, 20 );
	}

	/** The post being edited, while a field is drawn. */
	public static function post() {
		global $post;
		return $post instanceof WP_Post ? $post : null;
	}

	/** True when this request is an ACF post-screen save (ACF's own nonce, checked without using it up). */
	public static function acf_nonce_ok() {
		return isset( $_POST['_acf_nonce'] ) && wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_acf_nonce'] ) ), 'post' );
	}

	/** A posted ACF value, unslashed; null when the field was not on the form. */
	public static function posted( $key ) {
		if ( empty( $_POST['acf'] ) || ! is_array( $_POST['acf'] ) || ! array_key_exists( $key, $_POST['acf'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification -- callers check the ACF nonce or run inside acf/save_post.
			return null;
		}
		return wp_unslash( $_POST['acf'][ $key ] ); // phpcs:ignore WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput -- sanitized by each caller.
	}

	/** Add to the one-line admin notice WIC_Content::notices() shows after the redirect. */
	public static function notice( $msg ) {
		$key = 'wic_notice_' . get_current_user_id();
		$old = (string) get_transient( $key );
		set_transient( $key, trim( $old . ' ' . $msg ), 60 );
	}

	/** A yes/no field. */
	public static function flag( $name, $label, $message, $extra = array() ) {
		return array_merge(
			array(
				'name'    => $name,
				'label'   => $label,
				'type'    => 'true_false',
				'message' => $message,
				'ui'      => 0,
			),
			$extra
		);
	}

	/** A whole-number field. */
	public static function number( $name, $label, $extra = array() ) {
		return array_merge(
			array(
				'name'  => $name,
				'label' => $label,
				'type'  => 'number',
				'min'   => 0,
				'step'  => 1,
			),
			$extra
		);
	}

	/** Choices for the parent picker: published, draft and scheduled posts of one type. */
	public static function parent_choices( $type ) {
		$out = array( 0 => __( '— Choose —', 'wic-tp' ) );
		$all = get_posts(
			array(
				'post_type'      => $type,
				'post_status'    => array( 'publish', 'draft', 'future' ),
				'posts_per_page' => -1,
				'orderby'        => 'title',
				'order'          => 'ASC',
			)
		);
		foreach ( $all as $o ) {
			$prefix = 'wic_module' === $type && $o->post_parent ? get_the_title( $o->post_parent ) . ' › ' : '';
			$out[ $o->ID ] = $prefix . $o->post_title;
		}
		return $out;
	}

	/**
	 * The parent picker: shown as a field, stored as post_parent (never as meta).
	 * Order within the parent stays under Page attributes.
	 */
	public static function parent_field( $group, $type, $label ) {
		$key = 'field_' . $group . '_wic_parent';
		self::unsaved( $key );
		add_filter(
			'acf/load_value/key=' . $key,
			function ( $value, $post_id ) {
				return is_numeric( $post_id ) ? (int) get_post_field( 'post_parent', (int) $post_id ) : 0;
			},
			10,
			2
		);
		self::prepare(
			$key,
			function ( $field ) use ( $type ) {
				$field['choices'] = self::parent_choices( $type );
				return $field;
			}
		);
		return array(
			'name'         => 'wic_parent',
			'label'        => $label,
			'type'         => 'select',
			'choices'      => array(),
			'ui'           => 0,
			'instructions' => __( 'Order within the parent is set by "Order" in Page Attributes. Leave gaps (10, 20, 30) so inserting does not renumber everything.', 'wic-tp' ),
		);
	}

	/* ------------------------------------------------------ side effects */

	/**
	 * Before the post is written: the parent from the picker, and (slides) the publish-time
	 * alt-text rule (an image needs plausible alt text before the slide can be published).
	 */
	public static function post_data( $data, $postarr ) {
		if ( ! in_array( $data['post_type'], array( 'wic_module', 'wic_slide' ), true ) || ! self::acf_nonce_ok() ) {
			return $data;
		}
		// Only the post on the screen: other posts written in the same request keep their parent.
		if ( empty( $postarr['ID'] ) || ! isset( $_POST['post_ID'] ) || (int) $postarr['ID'] !== absint( $_POST['post_ID'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification -- ACF nonce checked above.
			return $data;
		}
		$group  = 'wic_module' === $data['post_type'] ? 'wic_module' : 'wic_slide';
		$parent = self::posted( 'field_' . $group . '_wic_parent' );
		if ( null !== $parent ) {
			$data['post_parent'] = absint( $parent );
		}
		if ( 'wic_slide' === $data['post_type'] && 'publish' === $data['post_status'] ) {
			$img = self::posted( 'field_wic_slide_wic_image_url' );
			$alt = self::posted( 'field_wic_slide_wic_image_alt' );
			if ( null !== $img && '' !== trim( (string) $img ) && ! wic_alt_is_plausible( (string) $alt ) ) {
				$data['post_status'] = 'draft';
				self::notice( __( 'Slide kept as draft: the image needs meaningful alt text (not empty and not a filename) before it can be published.', 'wic-tp' ) );
			}
		}
		return $data;
	}

	/** After ACF has stored the fields: what the old course and module handlers did next. */
	public static function after_save( $post_id ) {
		if ( ! is_numeric( $post_id ) ) {
			return;
		}
		$post_id = (int) $post_id;
		$type    = get_post_type( $post_id );
		if ( 'wic_course' === $type && null !== self::posted( 'field_wic_course_wic_required' ) ) {
			if ( ! empty( self::posted( 'field_wic_course_wic_bump_version' ) ) ) {
				WIC_Content::bump_version( $post_id );
			} elseif ( ! get_post_meta( $post_id, '_wic_version', true ) ) {
				update_post_meta( $post_id, '_wic_version', 1 );
			}
		}
		if ( 'wic_module' === $type && null !== self::posted( 'field_wic_player_module_wic_pretest' ) ) {
			// Only one pre-test per course: marking this one clears the others.
			if ( get_post_meta( $post_id, '_wic_pretest', true ) ) {
				foreach ( WIC_Content::children( (int) get_post_field( 'post_parent', $post_id ), 'wic_module' ) as $m ) {
					if ( (int) $m->ID !== $post_id ) {
						delete_post_meta( $m->ID, '_wic_pretest' );
					}
				}
				update_post_meta( $post_id, '_wic_pretest', '1' );
			} else {
				delete_post_meta( $post_id, '_wic_pretest' );
			}
		}
	}

	/* ------------------------------------------------------------- groups */

	public static function register() {
		if ( ! WIC_ACF::active() ) {
			return;
		}
		self::course_group();
		self::module_group();
		if ( class_exists( 'WIC_Bank' ) ) {
			self::bank_groups();
		}
	}

	private static function course_group() {
		$k = 'wic_course';
		WIC_ACF::group(
			$k,
			__( 'Course settings', 'wic-tp' ),
			array(
				self::flag( '_wic_required', __( 'Required', 'wic-tp' ), __( 'Required training (drives auto-assignment)', 'wic-tp' ), array( 'wrapper' => array( 'width' => '50' ) ) ),
				array(
					'name'         => '_wic_groups',
					'label'        => __( 'Auto-assign to', 'wic-tp' ),
					'type'         => 'checkbox',
					'layout'       => 'horizontal',
					'choices'      => array(
						'staff'  => __( 'Staff', 'wic-tp' ),
						'intern' => __( 'Interns', 'wic-tp' ),
					),
					'instructions' => __( 'Applied at approval and whenever a person changes group. Required courses only.', 'wic-tp' ),
					'wrapper'      => array( 'width' => '50' ),
				),
				self::number( '_wic_due_days', __( 'Due within (days)', 'wic-tp' ), array( 'default_value' => 30, 'instructions' => __( 'Counted from the date it is assigned. 0 = no due date.', 'wic-tp' ), 'wrapper' => array( 'width' => '33' ) ) ),
				self::number( '_wic_pass_mark', __( 'Default pass mark (%)', 'wic-tp' ), array( 'max' => 100, 'instructions' => __( 'Modules can override this.', 'wic-tp' ), 'wrapper' => array( 'width' => '33' ) ) ),
				array(
					'name'          => '_wic_nav_mode',
					'label'         => __( 'Navigation', 'wic-tp' ),
					'type'          => 'select',
					'choices'       => array(
						'free'   => __( 'Free — jump anywhere in the outline', 'wic-tp' ),
						'linear' => __( 'Linear — cannot skip ahead of slides not yet seen', 'wic-tp' ),
					),
					'default_value' => 'free',
					'wrapper'       => array( 'width' => '34' ),
				),
				self::flag( '_wic_auto_advance', __( 'Auto-advance', 'wic-tp' ), __( 'Move on when narration ends (learner can switch it off)', 'wic-tp' ) ),
				array(
					'name'        => '_wic_credit_type',
					'label'       => __( 'Credit type', 'wic-tp' ),
					'type'        => 'text',
					'placeholder' => __( 'e.g. Continuing education', 'wic-tp' ),
					'wrapper'     => array( 'width' => '33' ),
				),
				self::number( '_wic_credit_hours', __( 'Credit hours', 'wic-tp' ), array( 'step' => 0.25, 'wrapper' => array( 'width' => '33' ) ) ),
				self::number( '_wic_validity_months', __( 'Recertify every (months)', 'wic-tp' ), array( 'default_value' => 0, 'instructions' => __( '0 = does not expire.', 'wic-tp' ), 'wrapper' => array( 'width' => '34' ) ) ),
				array(
					'name'         => '_wic_owner',
					'label'        => __( 'Content owner', 'wic-tp' ),
					'type'         => 'text',
					'instructions' => __( 'Visible to authors only.', 'wic-tp' ),
				),
				self::flag( 'wic_bump_version', __( 'Version', 'wic-tp' ), __( 'Start a new version — learners already part-way through keep the current one. Do this before editing the slides.', 'wic-tp' ) ),
				array(
					'name'      => 'wic_structure',
					'label'     => __( 'Structure', 'wic-tp' ),
					'type'      => 'message',
					'message'   => '',
					'new_lines' => '',
				),
			),
			WIC_ACF::on_type( 'wic_course' ),
			array(
				'position'   => 'acf_after_title',
				'menu_order' => 0,
			)
		);
		$f = function ( $name ) use ( $k ) {
			return 'field_' . $k . '_' . trim( $name, '_' );
		};
		foreach ( array( '_wic_required', '_wic_auto_advance' ) as $n ) {
			self::clean( $f( $n ), 'flag' );
		}
		foreach ( array( '_wic_due_days', '_wic_pass_mark', '_wic_validity_months' ) as $n ) {
			self::clean( $f( $n ), 'int' );
		}
		self::clean( $f( '_wic_credit_hours' ), 'float' );
		self::clean( $f( '_wic_credit_type' ), 'text' );
		self::clean( $f( '_wic_owner' ), 'text' );
		self::clean(
			$f( '_wic_nav_mode' ),
			function ( $v ) {
				return 'linear' === $v ? 'linear' : 'free';
			}
		);
		self::clean(
			$f( '_wic_groups' ),
			function ( $v ) {
				return array_values( array_intersect( (array) $v, array( 'staff', 'intern' ) ) );
			}
		);
		self::unsaved( $f( 'wic_bump_version' ) );

		// An empty value showed (and so saved) these defaults in the old box, not just on new courses.
		foreach ( array( '_wic_due_days' => '30', '_wic_validity_months' => '0' ) as $n => $default ) {
			self::prepare(
				$f( $n ),
				function ( $field ) use ( $default ) {
					if ( ! isset( $field['value'] ) || '' === (string) $field['value'] ) {
						$field['value'] = $default;
					}
					return $field;
				}
			);
		}

		// Live text: the site-wide pass mark, the calculated duration, the version in use.
		self::prepare(
			$f( '_wic_pass_mark' ),
			function ( $field ) {
				$field['placeholder'] = (string) wic_setting( 'pass_mark' );
				return $field;
			}
		);
		self::prepare(
			$f( '_wic_credit_hours' ),
			function ( $field ) {
				$p    = self::post();
				$mins = $p && $p->ID ? round( WIC_Content::course_seconds( $p->ID ) / 60 ) : 0;
				/* translators: %d: minutes */
				$field['instructions'] = sprintf( __( 'Leave empty to use the calculated duration (currently about %d minutes).', 'wic-tp' ), (int) $mins );
				return $field;
			}
		);
		self::prepare(
			$f( 'wic_bump_version' ),
			function ( $field ) {
				$p              = self::post();
				$field['value'] = 0;
				/* translators: %d: version number */
				$field['label'] = sprintf( __( 'Version %d', 'wic-tp' ), $p ? WIC_Content::course_version( $p->ID ) : 1 );
				return $field;
			}
		);
		self::after(
			$f( 'wic_structure' ),
			function () {
				$p = self::post();
				if ( ! $p || ! $p->ID ) {
					return;
				}
				if ( 'publish' === $p->post_status ) {
					echo '<p><a class="button" href="' . esc_url( wic_page_url( 'learn', array( 'course' => $p->ID ) ) ) . '" target="_blank">' . esc_html__( 'Preview as a learner', 'wic-tp' ) . '</a></p>';
				}
				$tree = WIC_Content::tree( $p->ID );
				if ( ! $tree ) {
					echo '<p class="description">' . esc_html__( 'No modules yet.', 'wic-tp' ) . '</p>';
					return;
				}
				echo '<ol>';
				foreach ( $tree as $m ) {
					echo '<li><a href="' . esc_url( get_edit_post_link( $m['id'] ) ) . '">' . esc_html( get_the_title( $m['id'] ) ) . '</a> — ' . count( $m['slides'] ) . ' ' . esc_html__( 'slides', 'wic-tp' ) . ( $m['assessment'] ? ' · ' . esc_html__( 'assessment', 'wic-tp' ) : '' ) . '</li>';
				}
				echo '</ol>';
			}
		);
	}

	private static function module_group() {
		$k = 'wic_module';
		WIC_ACF::group(
			$k,
			__( 'Module settings', 'wic-tp' ),
			array(
				self::parent_field( $k, 'wic_course', __( 'Course', 'wic-tp' ) ),
				self::flag( '_wic_assessment', __( 'Assessment', 'wic-tp' ), __( 'Graded assessment — must be passed for the course to complete', 'wic-tp' ), array( 'wrapper' => array( 'width' => '50' ) ) ),
				self::number( '_wic_pass_mark', __( 'Pass mark (%)', 'wic-tp' ), array( 'max' => 100, 'placeholder' => __( 'Course default', 'wic-tp' ), 'wrapper' => array( 'width' => '50' ) ) ),
			),
			WIC_ACF::on_type( 'wic_module' ),
			array( 'position' => 'acf_after_title' )
		);
		self::clean( 'field_' . $k . '_wic_assessment', 'flag' );
		self::clean( 'field_' . $k . '_wic_pass_mark', 'int' );
	}

	/** The retake / question-bank options, kept in the side column where they were. */
	private static function bank_groups() {
		$decision = function ( $setting, $text ) {
			return function ( $field ) use ( $setting, $text ) {
				if ( (int) wic_setting( $setting ) ) {
					return false;
				}
				$field['message'] = $text;
				return $field;
			};
		};

		$k = 'wic_player_course';
		WIC_ACF::group(
			$k,
			__( 'Player and retake options', 'wic-tp' ),
			array(
				self::flag( '_wic_nav_locked', __( 'Locked navigation', 'wic-tp' ), __( 'Locked navigation: Next is available only once the slide\'s narration has finished and every reveal has been opened', 'wic-tp' ), array( 'instructions' => __( 'Slides already seen stay free to revisit. Overrides Free/Linear for new slides.', 'wic-tp' ) ) ),
				self::number( '_wic_max_attempts', __( 'Maximum attempts at the whole course', 'wic-tp' ), array( 'placeholder' => __( 'Unlimited', 'wic-tp' ) ) ),
				self::number( '_wic_cooloff_hours', __( 'Cooling-off before a retake (hours)', 'wic-tp' ), array( 'placeholder' => '0' ) ),
				array(
					'name'  => 'wic_retake_off',
					'label' => '',
					'type'  => 'message',
				),
			),
			WIC_ACF::on_type( 'wic_course' ),
			array( 'position' => 'side' )
		);
		self::clean( 'field_' . $k . '_wic_nav_locked', 'flag' );
		self::clean( 'field_' . $k . '_wic_max_attempts', 'int' );
		self::clean( 'field_' . $k . '_wic_cooloff_hours', 'int' );
		self::prepare( 'field_' . $k . '_wic_retake_off', $decision( 'decision_retake_rules', __( 'Not applied: retake rules are switched off in Agency settings → Open decisions.', 'wic-tp' ) ) );

		$k = 'wic_player_module';
		WIC_ACF::group(
			$k,
			__( 'Question options', 'wic-tp' ),
			array(
				self::flag( '_wic_shuffle_q', __( 'Shuffle', 'wic-tp' ), __( 'Shuffle the order of question slides for each learner', 'wic-tp' ) ),
				self::number( '_wic_draw', __( 'Question bank: draw this many questions', 'wic-tp' ), array( 'placeholder' => __( 'All', 'wic-tp' ) ) ),
				self::flag( '_wic_pretest', __( 'Pre-test', 'wic-tp' ), __( 'Pre-test: passing it at the pass mark completes the course (test out)', 'wic-tp' ) ),
				array(
					'name'  => 'wic_testout_off',
					'label' => '',
					'type'  => 'message',
				),
			),
			WIC_ACF::on_type( 'wic_module' ),
			array( 'position' => 'side' )
		);
		self::clean( 'field_' . $k . '_wic_shuffle_q', 'flag' );
		self::clean( 'field_' . $k . '_wic_draw', 'int' );
		self::clean( 'field_' . $k . '_wic_pretest', 'flag' );
		self::prepare(
			'field_' . $k . '_wic_draw',
			function ( $field ) {
				$p         = self::post();
				$questions = 0;
				foreach ( $p ? WIC_Content::children( $p->ID, 'wic_slide' ) : array() as $s ) {
					if ( WIC_Content::question( $s->ID ) ) {
						$questions++;
					}
				}
				/* translators: %d: number of question slides */
				$field['instructions'] = sprintf( __( 'of the %d question slides in this module. Each learner gets a fixed draw per attempt at the course.', 'wic-tp' ), (int) $questions );
				return $field;
			}
		);
		self::prepare( 'field_' . $k . '_wic_testout_off', $decision( 'decision_test_out', __( 'Not applied: test out is switched off in Agency settings → Open decisions.', 'wic-tp' ) ) );
	}
}

add_action( 'wic_init', array( 'WIC_ACF_Content', 'init' ) );
add_action( 'acf/include_fields', array( 'WIC_ACF_Content', 'register' ) );
