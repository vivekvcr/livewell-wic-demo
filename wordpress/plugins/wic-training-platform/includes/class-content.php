<?php
/**
 * Course → module → slide, built on WordPress content types so ordering,
 * revisions, preview, scheduling and permissions come free.
 *
 * Slides are addressed by post ID (a stable identifier), never by position.
 * Layers are named states inside a slide, not extra slides.
 */

defined( 'ABSPATH' ) || exit;

class WIC_Content {

	const LAYOUTS        = array( 'text', 'image', 'callout', 'question' );
	const QUESTION_TYPES = array( 'mc', 'mr', 'tf', 'sort', 'match' );

	private static $tree_cache = array();

	/** Slide layouts, extensible by modules (video, signing step) through `wic_slide_layouts`. */
	public static function layouts() {
		return array_values( array_unique( (array) apply_filters( 'wic_slide_layouts', self::LAYOUTS ) ) );
	}

	/** Forget cached course trees, e.g. after an editor reorders slides in the same request. */
	public static function flush_tree_cache( $course_id = 0 ) {
		if ( $course_id ) {
			unset( self::$tree_cache[ (int) $course_id ] );
		} else {
			self::$tree_cache = array();
		}
	}

	public static function init() {
		add_action( 'init', array( __CLASS__, 'register_types' ) );
		add_action( 'admin_notices', array( __CLASS__, 'notices' ) );
		add_filter( 'manage_wic_slide_posts_columns', array( __CLASS__, 'slide_columns' ) );
		add_action( 'manage_wic_slide_posts_custom_column', array( __CLASS__, 'slide_column_value' ), 10, 2 );
		add_filter( 'manage_wic_module_posts_columns', array( __CLASS__, 'slide_columns' ) );
		add_action( 'manage_wic_module_posts_custom_column', array( __CLASS__, 'slide_column_value' ), 10, 2 );
	}

	public static function register_types() {
		$common = array(
			'public'          => false,
			'show_ui'         => true,
			'show_in_menu'    => 'wic-platform',
			'show_in_rest'    => false,
			'capability_type' => array( 'wic_item', 'wic_items' ),
			'map_meta_cap'    => true,
			'supports'        => array( 'title', 'editor', 'revisions', 'page-attributes' ),
		);
		register_post_type(
			'wic_course',
			$common + array(
				'labels' => array(
					'name'          => __( 'Courses', 'wic-tp' ),
					'singular_name' => __( 'Course', 'wic-tp' ),
					'add_new_item'  => __( 'Add course', 'wic-tp' ),
					'edit_item'     => __( 'Edit course', 'wic-tp' ),
				),
			)
		);
		register_post_type(
			'wic_module',
			$common + array(
				'labels' => array(
					'name'          => __( 'Modules', 'wic-tp' ),
					'singular_name' => __( 'Module', 'wic-tp' ),
					'add_new_item'  => __( 'Add module', 'wic-tp' ),
					'edit_item'     => __( 'Edit module', 'wic-tp' ),
				),
			)
		);
		register_post_type(
			'wic_slide',
			$common + array(
				'labels' => array(
					'name'          => __( 'Slides', 'wic-tp' ),
					'singular_name' => __( 'Slide', 'wic-tp' ),
					'add_new_item'  => __( 'Add slide', 'wic-tp' ),
					'edit_item'     => __( 'Edit slide', 'wic-tp' ),
				),
			)
		);
		// Retired: out of the catalogue and every picker, but completions and certificates stay readable.
		register_post_status(
			'wic_retired',
			array(
				'label'                     => _x( 'Retired', 'course status', 'wic-tp' ),
				'public'                    => false,
				'internal'                  => false,
				'protected'                 => true,
				'exclude_from_search'       => true,
				'show_in_admin_all_list'    => true,
				'show_in_admin_status_list' => true,
				/* translators: %s: number of courses */
				'label_count'               => _n_noop( 'Retired <span class="count">(%s)</span>', 'Retired <span class="count">(%s)</span>', 'wic-tp' ),
			)
		);
	}

	/* ------------------------------------------------------------------ */
	/* Reading the structure                                              */
	/* ------------------------------------------------------------------ */

	public static function children( $parent_id, $type ) {
		return apply_filters( 'wic_children', get_posts(
			array(
				'post_type'      => $type,
				'post_parent'    => (int) $parent_id,
				'post_status'    => 'publish',
				'orderby'        => array(
					'menu_order' => 'ASC',
					'ID'         => 'ASC',
				),
				'posts_per_page' => -1,
			)
		), $parent_id, $type );
	}

	/** Never assume a fixed module or slide count; derive everything from what exists. */
	public static function tree( $course_id ) {
		$course_id = (int) $course_id;
		if ( isset( self::$tree_cache[ $course_id ] ) ) {
			return self::$tree_cache[ $course_id ];
		}
		$modules = array();
		foreach ( self::children( $course_id, 'wic_module' ) as $m ) {
			$slides = self::children( $m->ID, 'wic_slide' );
			$modules[] = array(
				'id'         => $m->ID,
				'title'      => $m->post_title,
				'assessment' => (bool) get_post_meta( $m->ID, '_wic_assessment', true ),
				'pass_mark'  => self::module_pass_mark( $m->ID, $course_id ),
				'slides'     => array_map( 'intval', wp_list_pluck( $slides, 'ID' ) ),
			);
		}
		/** Version pinning and question banks can reshape the tree a learner sees. */
		$modules                        = apply_filters( 'wic_course_tree', $modules, $course_id );
		self::$tree_cache[ $course_id ] = $modules;
		return $modules;
	}

	public static function flat_slides( $course_id ) {
		$flat = array();
		foreach ( self::tree( $course_id ) as $m ) {
			foreach ( $m['slides'] as $sid ) {
				$flat[ $sid ] = $m['id'];
			}
		}
		return $flat; // slide_id => module_id, in order.
	}

	public static function module_pass_mark( $module_id, $course_id ) {
		$m = get_post_meta( $module_id, '_wic_pass_mark', true );
		if ( '' !== $m ) {
			return (int) $m;
		}
		$c = get_post_meta( $course_id, '_wic_pass_mark', true );
		return '' !== $c ? (int) $c : (int) wic_setting( 'pass_mark' );
	}

	public static function slide_seconds( $slide_id ) {
		$s = (int) get_post_meta( $slide_id, '_wic_seconds', true );
		return $s > 0 ? $s : 45; // Per-slide reading allowance when no narration length is recorded.
	}

	/** Auto duration: sum of narration lengths plus reading allowance, never typed by hand. */
	public static function course_seconds( $course_id ) {
		$total = 0;
		foreach ( array_keys( self::flat_slides( $course_id ) ) as $sid ) {
			$total += self::slide_seconds( $sid );
		}
		return $total;
	}

	public static function course_hours( $course_id ) {
		$set = get_post_meta( $course_id, '_wic_credit_hours', true );
		if ( '' !== $set && (float) $set > 0 ) {
			return (float) $set;
		}
		return round( self::course_seconds( $course_id ) / 3600 * 4 ) / 4; // Nearest quarter hour.
	}

	public static function course_version( $course_id ) {
		$v = (int) get_post_meta( $course_id, '_wic_version', true );
		return $v > 0 ? $v : 1;
	}

	/**
	 * Start a new version. The content as it stands is frozen as the outgoing version first
	 * (`wic_course_version_closing`), so learners mid-course keep what they started on.
	 * Start the new version before editing, not after.
	 */
	public static function bump_version( $course_id ) {
		$old = self::course_version( $course_id );
		do_action( 'wic_course_version_closing', $course_id, $old );
		$v = $old + 1;
		update_post_meta( $course_id, '_wic_version', $v );
		wic_audit( 'course_version', 'course', $course_id, array( 'version' => $v ) );
		do_action( 'wic_course_version_saved', $course_id, $v );
		return $v;
	}

	public static function question( $slide_id ) {
		if ( 'question' !== get_post_meta( $slide_id, '_wic_layout', true ) ) {
			return null;
		}
		$q = json_decode( (string) get_post_meta( $slide_id, '_wic_question', true ), true );
		if ( ! is_array( $q ) || empty( $q['type'] ) || ! in_array( $q['type'], self::QUESTION_TYPES, true ) ) {
			return null;
		}
		$q['points']   = isset( $q['points'] ) ? (int) $q['points'] : 10;
		$q['attempts'] = isset( $q['attempts'] ) ? max( 1, (int) $q['attempts'] ) : 2;
		if ( 'tf' === $q['type'] && empty( $q['options'] ) ) {
			$answer       = ! empty( $q['answer'] );
			$q['options'] = array(
				array(
					'text'    => __( 'True', 'wic-tp' ),
					'correct' => $answer,
				),
				array(
					'text'    => __( 'False', 'wic-tp' ),
					'correct' => ! $answer,
				),
			);
		}
		/** Question banks, translations and shuffling hook in here. */
		return apply_filters( 'wic_question', $q, $slide_id );
	}

	/** What the browser is allowed to see: never the correct answers or the feedback. */
	public static function public_question( $q ) {
		if ( ! $q ) {
			return null;
		}
		$out = array(
			'type'     => $q['type'],
			'prompt'   => isset( $q['prompt'] ) ? wp_kses_post( $q['prompt'] ) : '',
			'hint'     => isset( $q['hint'] ) ? wp_kses_post( $q['hint'] ) : '',
			'points'   => $q['points'],
			'attempts' => $q['attempts'],
		);
		if ( in_array( $q['type'], array( 'mc', 'mr', 'tf' ), true ) ) {
			$out['options'] = array_map(
				function ( $o ) {
					return array( 'text' => wp_kses_post( isset( $o['text'] ) ? $o['text'] : '' ) );
				},
				isset( $q['options'] ) ? $q['options'] : array()
			);
		} elseif ( 'sort' === $q['type'] ) {
			$out['categories'] = array_map( 'wp_strip_all_tags', isset( $q['categories'] ) ? $q['categories'] : array() );
			$out['items']      = array_map(
				function ( $i ) {
					return wp_strip_all_tags( isset( $i['text'] ) ? $i['text'] : '' );
				},
				isset( $q['items'] ) ? $q['items'] : array()
			);
		} elseif ( 'match' === $q['type'] ) {
			$pairs         = isset( $q['pairs'] ) ? $q['pairs'] : array();
			$out['left']   = array_map(
				function ( $p ) {
					return wp_strip_all_tags( isset( $p['left'] ) ? $p['left'] : '' );
				},
				$pairs
			);
			$out['right']  = array_map(
				function ( $p ) {
					return wp_strip_all_tags( isset( $p['right'] ) ? $p['right'] : '' );
				},
				$pairs
			);
		}
		return $out;
	}

	public static function layers( $slide_id ) {
		$layers = json_decode( (string) get_post_meta( $slide_id, '_wic_layers', true ), true );
		if ( ! is_array( $layers ) ) {
			return array();
		}
		$out = array();
		foreach ( $layers as $i => $l ) {
			if ( empty( $l['label'] ) ) {
				continue;
			}
			$out[] = array(
				'id'    => 'l' . $i,
				'label' => wp_strip_all_tags( $l['label'] ),
				'html'  => wp_kses_post( wpautop( isset( $l['content'] ) ? $l['content'] : '' ) ),
			);
		}
		return $out;
	}

	/* ------------------------------------------------------------------ */
	/* Authoring screens: the fields are ACF groups (acf-content.php,     */
	/* acf-slide.php); this is the one-line notice their saves leave.     */
	/* ------------------------------------------------------------------ */

	public static function notices() {
		$key = 'wic_notice_' . get_current_user_id();
		$msg = get_transient( $key );
		if ( $msg ) {
			delete_transient( $key );
			echo '<div class="notice notice-warning is-dismissible"><p>' . esc_html( $msg ) . '</p></div>';
		}
	}

	public static function slide_columns( $cols ) {
		$new = array();
		foreach ( $cols as $k => $v ) {
			$new[ $k ] = $v;
			if ( 'title' === $k ) {
				$new['wic_parent'] = __( 'Belongs to', 'wic-tp' );
				$new['wic_order']  = __( 'Order', 'wic-tp' );
			}
		}
		return $new;
	}

	public static function slide_column_value( $column, $post_id ) {
		$post = get_post( $post_id );
		if ( 'wic_parent' === $column ) {
			echo $post->post_parent ? esc_html( get_the_title( $post->post_parent ) ) : '—';
		}
		if ( 'wic_order' === $column ) {
			echo (int) $post->menu_order;
		}
	}
}
