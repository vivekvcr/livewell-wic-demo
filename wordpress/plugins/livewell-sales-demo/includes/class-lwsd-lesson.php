<?php
/**
 * The example lesson and the interactive slide type that powers it.
 *
 * A new slide layout, "lw" (Live Well interactive), is added through the platform's own
 * `wic_slide_layouts` filter. Its design lives in slide meta `_lwsd_block` (JSON) and is
 * drawn by assets/js/player.js inside the normal lesson player — so progress, the transcript,
 * narration, notes, bookmarks, quick checks, scoring, completion and certificates all work
 * exactly as they do for every other course. Each slide also keeps a plain-text version in
 * its content, which the player falls back to, and which print and search use.
 */

defined( 'ABSPATH' ) || exit;

class LWSD_Lesson {

	const LAYOUT = 'lw';

	public static function init() {
		add_filter( 'wic_slide_layouts', array( __CLASS__, 'layouts' ) );
		add_filter( 'wic_player_slide', array( __CLASS__, 'player_slide' ), 20, 2 );
		add_action( 'wic_player_footer', array( __CLASS__, 'player_script' ) );
	}

	public static function layouts( $layouts ) {
		$layouts[] = self::LAYOUT;
		return $layouts;
	}

	public static function player_slide( $slide, $sid ) {
		if ( self::LAYOUT === ( $slide['layout'] ?? '' ) ) {
			$block = json_decode( (string) get_post_meta( $sid, '_lwsd_block', true ), true );
			if ( is_array( $block ) ) {
				$slide['lw'] = self::clean( $block );
			}
		}
		return $slide;
	}

	/** Block text may carry a little inline emphasis; everything else is plain text. */
	private static function clean( $v ) {
		if ( is_array( $v ) ) {
			return array_map( array( __CLASS__, 'clean' ), $v );
		}
		if ( is_string( $v ) ) {
			return wp_kses( $v, array( 'strong' => array(), 'em' => array(), 'br' => array() ) );
		}
		return $v;
	}

	public static function player_script( $data ) {
		echo '<script src="' . esc_url( LWSD_URL . 'assets/js/player.js?ver=' . LWSD_Brand::ver( 'assets/js/player.js' ) ) . '"></script>' . "\n";
	}

	/* ------------------------------------------------------------------ */
	/* Seeding                                                            */
	/* ------------------------------------------------------------------ */

	/**
	 * Create (or re-create) the example course, assign it to every active learner and tidy the
	 * demo's news so it only mentions pages the simplified portal still has. Safe to run again.
	 */
	public static function seed() {
		$def = include LWSD_DIR . 'includes/lesson-prenatal-m2.php';
		$old = (int) get_option( 'lwsd_course_id' );
		if ( $old && get_post( $old ) ) {
			self::remove( $old );
		}

		$runner = get_current_user_id();
		if ( ! $runner ) {
			$admins = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) );
			$runner = $admins ? (int) $admins[0] : 0;
		}

		$course = wp_insert_post(
			array(
				'post_type'    => 'wic_course',
				'post_status'  => 'publish',
				'post_title'   => $def['title'],
				'post_excerpt' => $def['excerpt'],
				'post_author'  => $runner,
				'menu_order'   => 0,
			)
		);
		$meta = array(
			'_wic_required'        => '1',
			'_wic_due_days'        => '14',
			'_wic_pass_mark'       => '50',
			'_wic_nav_mode'        => 'free',
			'_wic_credit_type'     => $def['credit'],
			'_wic_credit_hours'    => '0.25',
			'_wic_validity_months' => '0',
			'_wic_owner'           => 'Live Well WIC',
			'_wic_version'         => 1,
			'_lwsd_cover'          => $def['cover'],
			'_lwsd_demo'           => 1,
		);
		foreach ( $meta as $k => $v ) {
			update_post_meta( $course, $k, $v );
		}

		$module = wp_insert_post(
			array(
				'post_type'   => 'wic_module',
				'post_status' => 'publish',
				'post_title'  => $def['module'],
				'post_parent' => $course,
				'menu_order'  => 1,
			)
		);
		update_post_meta( $module, '_wic_assessment', '' );

		$ids     = array();
		$explain = array();
		foreach ( $def['slides'] as $i => $s ) {
			$is_q = ! empty( $s['question'] );
			$sid  = wp_insert_post(
				array(
					'post_type'    => 'wic_slide',
					'post_status'  => 'publish',
					'post_title'   => $s['title'],
					'post_content' => $is_q ? '' : $s['html'],
					'post_parent'  => $module,
					'menu_order'   => $i + 1,
				)
			);
			$ids[ $s['key'] ] = $sid;
			update_post_meta( $sid, '_wic_layout', $is_q ? 'question' : self::LAYOUT );
			update_post_meta( $sid, '_wic_script', $s['script'] );
			update_post_meta( $sid, '_wic_seconds', (string) $s['seconds'] );
			if ( ! empty( $s['audio'] ) ) {
				update_post_meta( $sid, '_wic_audio_url', $s['audio'] );
			}
			if ( $is_q ) {
				$q = $s['question'];
				if ( ! empty( $q['explain'] ) ) {
					$explain[ $sid ] = $q['explain'];
					unset( $q['explain'] );
				}
				$q['points']   = 10;
				$q['attempts'] = 2;
				update_post_meta( $sid, '_wic_question', wp_slash( wp_json_encode( $q ) ) );
			} else {
				update_post_meta( $sid, '_lwsd_block', wp_slash( wp_json_encode( $s['block'] ) ) );
			}
		}
		// Feedback that teaches: a wrong answer points back at the slide that explains it.
		foreach ( $explain as $sid => $key ) {
			if ( isset( $ids[ $key ] ) ) {
				$q                  = json_decode( (string) get_post_meta( $sid, '_wic_question', true ), true );
				$q['explain_slide'] = $ids[ $key ];
				update_post_meta( $sid, '_wic_question', wp_slash( wp_json_encode( $q ) ) );
			}
		}
		if ( method_exists( 'WIC_Content', 'flush_tree_cache' ) ) {
			WIC_Content::flush_tree_cache();
		}
		update_option( 'lwsd_course_id', $course, false );

		// Everyone who learns gets the lesson, due in two weeks.
		$due = gmdate( 'Y-m-d 23:59:59', time() + 14 * DAY_IN_SECONDS );
		add_filter( 'pre_wp_mail', '__return_true', 99 );
		foreach ( get_users( array( 'role' => 'wic_learner', 'fields' => 'ID' ) ) as $uid ) {
			if ( 'active' === get_user_meta( $uid, 'wic_status', true ) || '' === get_user_meta( $uid, 'wic_status', true ) ) {
				WIC_Records::assign( (int) $uid, $course, 'manual', $due );
			}
		}
		remove_filter( 'pre_wp_mail', '__return_true', 99 );

		self::tidy_news();
		return $course;
	}

	private static function remove( $course ) {
		global $wpdb;
		foreach ( get_children( array( 'post_parent' => $course, 'post_type' => 'wic_module' ) ) as $m ) {
			foreach ( get_children( array( 'post_parent' => $m->ID, 'post_type' => 'wic_slide' ) ) as $s ) {
				wp_delete_post( $s->ID, true );
			}
			wp_delete_post( $m->ID, true );
		}
		foreach ( array( 'assignments', 'positions', 'attempts', 'completions', 'certificates' ) as $t ) {
			$table = wic_table( $t );
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) === $table ) { // phpcs:ignore WordPress.DB.PreparedSQL
				$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE course_id = %d", $course ) ); // phpcs:ignore WordPress.DB.PreparedSQL
			}
		}
		wp_delete_post( $course, true );
	}

	/**
	 * The sample news in the full demo talks about the library, sessions, refreshers and
	 * Spanish review — pages the simplified portal no longer shows. Those items are set to
	 * draft (never deleted), and one item announces the new lesson.
	 */
	private static function tidy_news() {
		if ( ! post_type_exists( 'wic_news' ) ) {
			return;
		}
		$hide = array( 'library', 'session', 'refresher', 'spanish', 'workshop', 'supervisor' );
		foreach ( get_posts( array( 'post_type' => 'wic_news', 'post_status' => 'publish', 'posts_per_page' => 100 ) ) as $n ) {
			$hay = strtolower( $n->post_title );
			foreach ( $hide as $w ) {
				if ( false !== strpos( $hay, $w ) ) {
					wp_update_post( array( 'ID' => $n->ID, 'post_status' => 'draft' ) );
					update_post_meta( $n->ID, '_lwsd_hidden', 1 );
					break;
				}
			}
		}
		$title = 'New lesson: Prenatal Nutrition — Healthy Eating and Supplements';
		$found = get_posts( array( 'post_type' => 'wic_news', 'title' => $title, 'post_status' => 'any', 'posts_per_page' => 1 ) );
		if ( ! $found ) {
			wp_insert_post(
				array(
					'post_type'    => 'wic_news',
					'post_status'  => 'publish',
					'post_title'   => $title,
					'post_content' => "A new interactive lesson is waiting in My Lessons. In about ten minutes you will explore the pregnancy plate, sort folate foods, compare iron and teen nutrient needs, and practise a real conversation with a participant.\n\nYour place is saved on every slide, and you earn a certificate when you finish.",
				)
			);
		}
	}
}
