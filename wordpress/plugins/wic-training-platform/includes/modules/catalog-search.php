<?php
/**
 * Finding things (Product Definition 03, 08 row 1, "Answers questions from our content only").
 *
 * - Course catalogue: courses grouped by subject and audience (two taxonomies on wic_course),
 *   with accent-insensitive search and filters for length, language, format and status,
 *   "Recently viewed" and a "New" badge.
 * - Search inside lessons: narration scripts, slide text, layers and captions of every course
 *   the person can open, each hit deep-linking to the exact slide (?course=ID&slide=ID).
 * - Ask the library: extracted passages only, ranked by term overlap, each with its source.
 *   No generation and no external calls, so every answer is traceable to an approved page.
 *
 * The searchable text is folded (accents removed, lower case) once per course and cached in
 * course meta `_wic_search_index`. Any change to a course, module or slide, or to the slide
 * meta that carries wording, drops that cache; it is rebuilt on the next search.
 */

defined( 'ABSPATH' ) || exit;

class WIC_Catalog {

	const INDEX_META    = '_wic_search_index';
	const INDEX_VERSION = 2;
	const INDEX_TTL     = DAY_IN_SECONDS; // Safety net for content written straight to the database.
	const NEW_DAYS      = 30;
	const CHUNK_CHARS   = 320;
	const MAX_HITS      = 60;
	const MAX_ANSWERS   = 5;

	/** Slide meta that carries wording; a change to any of these makes the index stale. */
	const TEXT_KEYS = array( '_wic_script', '_wic_i18n', '_wic_layers', '_wic_vtt', '_wic_question', '_wic_layout' );

	public static function init() {
		add_action( 'init', array( __CLASS__, 'register_taxonomies' ), 11 );
		add_action( 'admin_init', array( __CLASS__, 'seed_terms' ) );
		add_action( 'admin_menu', array( __CLASS__, 'admin_menu' ), 20 );
		add_filter( 'parent_file', array( __CLASS__, 'parent_file' ) );
		add_filter( 'wic_portal_views', array( __CLASS__, 'views' ) );
		add_filter( 'wic_portal_icon', array( __CLASS__, 'icon' ), 10, 2 );
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );

		add_action( 'save_post', array( __CLASS__, 'on_save' ), 99, 2 );
		add_action( 'transition_post_status', array( __CLASS__, 'on_status' ), 10, 3 );
		add_action( 'deleted_post', array( __CLASS__, 'invalidate_for' ) );
		foreach ( array( 'added_post_meta', 'updated_post_meta', 'deleted_post_meta' ) as $hook ) {
			add_action( $hook, array( __CLASS__, 'on_meta' ), 10, 3 );
		}
	}

	/* ------------------------------------------------------------------ */
	/* Taxonomies                                                         */
	/* ------------------------------------------------------------------ */

	public static function register_taxonomies() {
		$caps = array(
			'manage_terms' => 'wic_manage_content',
			'edit_terms'   => 'wic_manage_content',
			'delete_terms' => 'wic_manage_content',
			'assign_terms' => 'edit_wic_items',
		);
		$common = array(
			'public'            => false,
			'show_ui'           => true,
			'show_in_menu'      => false, // Listed under WIC Platform instead, see admin_menu().
			'show_admin_column' => true,
			'show_in_rest'      => false,
			'hierarchical'      => true,  // Checkbox picker on the course screen, no free typing of near-duplicates.
			'rewrite'           => false,
			'query_var'         => false,
			'capabilities'      => $caps,
		);
		register_taxonomy(
			'wic_subject',
			'wic_course',
			$common + array(
				'labels' => array(
					'name'          => __( 'Subjects', 'wic-tp' ),
					'singular_name' => __( 'Subject', 'wic-tp' ),
					'add_new_item'  => __( 'Add subject', 'wic-tp' ),
					'edit_item'     => __( 'Edit subject', 'wic-tp' ),
					'search_items'  => __( 'Search subjects', 'wic-tp' ),
					'all_items'     => __( 'All subjects', 'wic-tp' ),
				),
			)
		);
		register_taxonomy(
			'wic_audience',
			'wic_course',
			$common + array(
				'labels' => array(
					'name'          => __( 'Audiences', 'wic-tp' ),
					'singular_name' => __( 'Audience', 'wic-tp' ),
					'add_new_item'  => __( 'Add audience', 'wic-tp' ),
					'edit_item'     => __( 'Edit audience', 'wic-tp' ),
					'search_items'  => __( 'Search audiences', 'wic-tp' ),
					'all_items'     => __( 'All audiences', 'wic-tp' ),
				),
			)
		);
	}

	public static function admin_menu() {
		add_submenu_page( 'wic-platform', __( 'Subjects', 'wic-tp' ), __( 'Subjects', 'wic-tp' ), 'wic_manage_content', 'edit-tags.php?taxonomy=wic_subject&post_type=wic_course' );
		add_submenu_page( 'wic-platform', __( 'Audiences', 'wic-tp' ), __( 'Audiences', 'wic-tp' ), 'wic_manage_content', 'edit-tags.php?taxonomy=wic_audience&post_type=wic_course' );
	}

	/** Keep the WIC Platform menu open while editing subjects or audiences. */
	public static function parent_file( $file ) {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( $screen && in_array( $screen->taxonomy, array( 'wic_subject', 'wic_audience' ), true ) ) {
			return 'wic-platform';
		}
		return $file;
	}

	/**
	 * The sample and demo courses arrive untagged, which would leave the catalogue as one
	 * "Other" list. Tag them once from their titles. Runs only while no course has a subject,
	 * so an author's own tagging is never overwritten.
	 */
	public static function seed_terms() {
		if ( get_option( 'wic_catalog_seeded' ) || ! current_user_can( 'wic_manage_content' ) ) {
			return;
		}
		$courses = get_posts(
			array(
				'post_type'        => 'wic_course',
				'post_status'      => array( 'publish', 'draft', 'pending', 'future', 'private' ),
				'posts_per_page'   => -1,
				'fields'           => 'ids',
				'wic_all_agencies' => true,
			)
		);
		if ( ! $courses ) {
			return; // Nothing to tag yet; try again on a later admin load.
		}
		$tagged = get_terms( array( 'taxonomy' => 'wic_subject', 'hide_empty' => true, 'fields' => 'ids' ) );
		if ( $tagged && ! is_wp_error( $tagged ) ) {
			update_option( 'wic_catalog_seeded', 1, false );
			return;
		}
		// Folded title keyword => array( subjects, audiences ). First match wins.
		$rules = array(
			'orientation'   => array( array( __( 'Getting started', 'wic-tp' ) ), array( __( 'All staff', 'wic-tp' ), __( 'New starters', 'wic-tp' ) ) ),
			'training portal' => array( array( __( 'Getting started', 'wic-tp' ) ), array( __( 'All staff', 'wic-tp' ), __( 'New starters', 'wic-tp' ) ) ),
			'welcome'       => array( array( __( 'Getting started', 'wic-tp' ) ), array( __( 'New starters', 'wic-tp' ) ) ),
			'customer'      => array( array( __( 'Customer service', 'wic-tp' ) ), array( __( 'Front desk staff', 'wic-tp' ), __( 'All staff', 'wic-tp' ) ) ),
			'phone'         => array( array( __( 'Customer service', 'wic-tp' ), __( 'Communication and culture', 'wic-tp' ) ), array( __( 'Front desk staff', 'wic-tp' ) ) ),
			'privacy'       => array( array( __( 'Privacy and confidentiality', 'wic-tp' ) ), array( __( 'All staff', 'wic-tp' ) ) ),
			'interpreter'   => array( array( __( 'Communication and culture', 'wic-tp' ) ), array( __( 'All staff', 'wic-tp' ) ) ),
			'cultural'      => array( array( __( 'Communication and culture', 'wic-tp' ) ), array( __( 'All staff', 'wic-tp' ) ) ),
			'safety'        => array( array( __( 'Safety', 'wic-tp' ) ), array( __( 'All staff', 'wic-tp' ) ) ),
			'documentation' => array( array( __( 'Documentation', 'wic-tp' ) ), array( __( 'All staff', 'wic-tp' ) ) ),
			'dashboard'     => array( array( __( 'Data and reporting', 'wic-tp' ) ), array( __( 'Supervisors', 'wic-tp' ) ) ),
			'supervisor'    => array( array( __( 'Data and reporting', 'wic-tp' ) ), array( __( 'Supervisors', 'wic-tp' ) ) ),
			'vendor'        => array( array( __( 'Vendor management', 'wic-tp' ) ), array( __( 'Vendors and store staff', 'wic-tp' ) ) ),
			'nutrition'     => array( array( __( 'Nutrition', 'wic-tp' ) ), array( __( 'Nutrition staff', 'wic-tp' ) ) ),
			'breastfeeding' => array( array( __( 'Breastfeeding', 'wic-tp' ) ), array( __( 'Nutrition staff', 'wic-tp' ) ) ),
		);
		foreach ( $courses as $cid ) {
			$title = wic_fold( get_the_title( $cid ) );
			$pick  = array( array( __( 'General', 'wic-tp' ) ), array( __( 'All staff', 'wic-tp' ) ) );
			foreach ( $rules as $needle => $terms ) {
				if ( false !== strpos( $title, $needle ) ) {
					$pick = $terms;
					break;
				}
			}
			if ( ! wp_get_object_terms( $cid, 'wic_subject', array( 'fields' => 'ids' ) ) ) {
				wp_set_object_terms( $cid, self::term_ids( 'wic_subject', $pick[0] ), 'wic_subject' );
			}
			if ( ! wp_get_object_terms( $cid, 'wic_audience', array( 'fields' => 'ids' ) ) ) {
				wp_set_object_terms( $cid, self::term_ids( 'wic_audience', $pick[1] ), 'wic_audience' );
			}
		}
		update_option( 'wic_catalog_seeded', 1, false );
		wic_audit( 'catalog_seeded', 'course', 0, array( 'courses' => count( $courses ) ) );
	}

	/** Existing or new term IDs for these names (idempotent: a name is created once). */
	private static function term_ids( $tax, $names ) {
		$ids = array();
		foreach ( $names as $name ) {
			$t = term_exists( $name, $tax );
			if ( ! $t ) {
				$t = wp_insert_term( $name, $tax );
			}
			if ( ! is_wp_error( $t ) && $t ) {
				$ids[] = (int) ( is_array( $t ) ? $t['term_id'] : $t );
			}
		}
		return $ids;
	}

	/* ------------------------------------------------------------------ */
	/* Search index                                                       */
	/* ------------------------------------------------------------------ */

	private static function course_of( $post_id ) {
		if ( class_exists( 'WIC_Agencies' ) ) {
			return WIC_Agencies::course_of( $post_id );
		}
		$post = get_post( $post_id );
		for ( $i = 0; $post && $i < 3; $i++ ) {
			if ( 'wic_course' === $post->post_type ) {
				return (int) $post->ID;
			}
			$post = $post->post_parent ? get_post( $post->post_parent ) : null;
		}
		return 0;
	}

	public static function invalidate_for( $post_id ) {
		$type = get_post_type( $post_id );
		if ( ! in_array( $type, array( 'wic_course', 'wic_module', 'wic_slide' ), true ) ) {
			return;
		}
		$cid = self::course_of( $post_id );
		if ( $cid ) {
			delete_post_meta( $cid, self::INDEX_META );
		}
	}

	public static function on_save( $post_id, $post ) {
		if ( $post && in_array( $post->post_type, array( 'wic_course', 'wic_module', 'wic_slide' ), true ) ) {
			self::invalidate_for( $post_id );
		}
	}

	public static function on_status( $new, $old, $post ) {
		if ( $new !== $old && $post ) {
			self::invalidate_for( $post->ID );
		}
	}

	public static function on_meta( $meta_id, $object_id, $meta_key ) {
		if ( in_array( $meta_key, self::TEXT_KEYS, true ) ) {
			self::invalidate_for( $object_id );
		}
	}

	/** HTML or caption text → plain readable text. */
	private static function plain( $text ) {
		$text = (string) $text;
		if ( false !== strpos( $text, '-->' ) || 0 === strpos( ltrim( $text ), 'WEBVTT' ) ) {
			$lines = array();
			foreach ( preg_split( '/\r\n|\r|\n/', $text ) as $line ) {
				$line = trim( $line );
				if ( '' === $line || 'WEBVTT' === $line || false !== strpos( $line, '-->' ) || ctype_digit( $line ) ) {
					continue;
				}
				$lines[] = $line;
			}
			$text = implode( ' ', $lines );
		}
		$text = preg_replace( '/<[^>]+>/', ' ', $text ); // Tags become gaps so words never run together.
		$text = html_entity_decode( $text, ENT_QUOTES, 'UTF-8' );
		return trim( preg_replace( '/\s+/u', ' ', $text ) );
	}

	/** Split text into passages of whole sentences, each short enough to read as an answer. */
	private static function chunks( $text ) {
		$text = self::plain( $text );
		if ( '' === $text ) {
			return array();
		}
		$sentences = preg_split( '/(?<=[.!?])\s+/u', $text );
		$out       = array();
		$cur       = '';
		foreach ( $sentences as $s ) {
			if ( '' !== $cur && ( function_exists( 'mb_strlen' ) ? mb_strlen( $cur . ' ' . $s ) : strlen( $cur . ' ' . $s ) ) > self::CHUNK_CHARS ) {
				$out[] = $cur;
				$cur   = $s;
			} else {
				$cur = '' === $cur ? $s : $cur . ' ' . $s;
			}
		}
		if ( '' !== $cur ) {
			$out[] = $cur;
		}
		return $out;
	}

	/**
	 * The words on one slide, per language. Question slides contribute their prompt only:
	 * options, correct answers and feedback never enter the index.
	 */
	private static function slide_texts( $sid ) {
		$post   = get_post( $sid );
		$layout = (string) get_post_meta( $sid, '_wic_layout', true );
		$parts  = array( $post->post_content, get_post_meta( $sid, '_wic_script', true ), get_post_meta( $sid, '_wic_vtt', true ) );
		$layers = json_decode( (string) get_post_meta( $sid, '_wic_layers', true ), true );
		if ( is_array( $layers ) ) {
			foreach ( $layers as $l ) {
				$parts[] = ( isset( $l['label'] ) ? $l['label'] . '. ' : '' ) . ( isset( $l['content'] ) ? $l['content'] : '' );
			}
		}
		if ( 'question' === $layout ) {
			$q       = json_decode( (string) get_post_meta( $sid, '_wic_question', true ), true );
			$parts[] = is_array( $q ) && isset( $q['prompt'] ) ? $q['prompt'] : '';
		}
		$default = class_exists( 'WIC_I18n' ) ? WIC_I18n::default_lang() : 'en';
		$out     = array(
			$default => array(
				'title' => $post->post_title,
				'parts' => $parts,
			),
		);
		if ( class_exists( 'WIC_I18n' ) ) {
			foreach ( WIC_I18n::get( $sid ) as $lang => $t ) {
				if ( $lang === $default || ! is_array( $t ) ) {
					continue;
				}
				$tparts = array( isset( $t['html'] ) ? $t['html'] : '', isset( $t['script'] ) ? $t['script'] : '', isset( $t['vtt'] ) ? $t['vtt'] : '' );
				if ( 'question' === $layout && ! empty( $t['question'] ) ) {
					$tq       = is_array( $t['question'] ) ? $t['question'] : json_decode( (string) $t['question'], true );
					$tparts[] = is_array( $tq ) && isset( $tq['prompt'] ) ? $tq['prompt'] : '';
				}
				if ( '' === trim( implode( '', array_map( 'strval', $tparts ) ) ) && empty( $t['title'] ) ) {
					continue;
				}
				$out[ sanitize_key( $lang ) ] = array(
					'title' => ! empty( $t['title'] ) ? (string) $t['title'] : $post->post_title,
					'parts' => $tparts,
				);
			}
		}
		foreach ( $out as $lang => $d ) {
			$chunks = array();
			foreach ( $d['parts'] as $p ) {
				foreach ( self::chunks( $p ) as $c ) {
					$chunks[ $c ] = array( $c, wic_fold( $c ) ); // Keyed by text: the script often repeats the slide text.
				}
			}
			$out[ $lang ] = array(
				'title'  => $d['title'],
				'ftitle' => wic_fold( $d['title'] ),
				'kind'   => 'question' === $layout ? 'question' : 'page',
				'chunks' => array_values( $chunks ),
			);
		}
		return $out;
	}

	/** The course's folded index, built on first use after any change. */
	public static function index( $course_id ) {
		$course_id = (int) $course_id;
		$idx       = get_post_meta( $course_id, self::INDEX_META, true );
		if ( is_array( $idx ) && isset( $idx['v'] ) && self::INDEX_VERSION === (int) $idx['v'] && ( time() - (int) $idx['built'] ) < self::INDEX_TTL ) {
			return $idx;
		}
		$default = class_exists( 'WIC_I18n' ) ? WIC_I18n::default_lang() : 'en';
		$langs   = array( $default => true );
		$entries = array();
		$course  = get_post( $course_id );
		if ( $course && '' !== trim( self::plain( $course->post_content ) ) ) {
			$entries[] = array(
				's'      => 0,
				'm'      => 0,
				'mt'     => '',
				'lang'   => $default,
				'title'  => __( 'Course description', 'wic-tp' ),
				'ftitle' => '',
				'kind'   => 'page',
				'chunks' => array_map(
					function ( $c ) {
						return array( $c, wic_fold( $c ) );
					},
					self::chunks( $course->post_content )
				),
			);
		}
		// Raw published structure, not a learner's tree: the index is shared by everyone.
		foreach ( WIC_Content::children( $course_id, 'wic_module' ) as $m ) {
			foreach ( WIC_Content::children( $m->ID, 'wic_slide' ) as $s ) {
				foreach ( self::slide_texts( $s->ID ) as $lang => $d ) {
					$langs[ $lang ] = true;
					$entries[]      = $d + array(
						's'    => (int) $s->ID,
						'm'    => (int) $m->ID,
						'mt'   => $m->post_title,
						'lang' => $lang,
					);
				}
			}
		}
		$idx = array(
			'v'       => self::INDEX_VERSION,
			'built'   => time(),
			'langs'   => array_keys( $langs ),
			'entries' => $entries,
		);
		update_post_meta( $course_id, self::INDEX_META, $idx );
		return $idx;
	}

	/* ------------------------------------------------------------------ */
	/* Courses the person can open, and what the catalogue knows of them  */
	/* ------------------------------------------------------------------ */

	/** Published courses this person may open, by the same rule the player enforces. */
	public static function openable_courses( $uid ) {
		$ids = get_posts(
			array(
				'post_type'      => 'wic_course',
				'post_status'    => 'publish',
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'orderby'        => 'title',
				'order'          => 'ASC',
			)
		);
		return array_values(
			array_filter(
				array_map( 'intval', $ids ),
				function ( $cid ) use ( $uid ) {
					return WIC_Rest::can_open_course( $uid, $cid );
				}
			)
		);
	}

	/** course_id => true for courses with a published classroom session. */
	private static function classroom_courses() {
		static $map = null;
		if ( null !== $map ) {
			return $map;
		}
		$map = array();
		if ( ! post_type_exists( 'wic_session' ) ) {
			return $map;
		}
		foreach ( get_posts( array( 'post_type' => 'wic_session', 'post_status' => 'publish', 'posts_per_page' => -1, 'fields' => 'ids' ) ) as $sid ) {
			$c = (int) get_post_meta( $sid, '_wic_course', true );
			if ( $c ) {
				$map[ $c ] = true;
			}
		}
		return $map;
	}

	public static function format_labels() {
		return array(
			'online'    => __( 'Online course', 'wic-tp' ),
			'video'     => __( 'Video', 'wic-tp' ),
			'classroom' => __( 'Classroom', 'wic-tp' ),
			'document'  => __( 'Document', 'wic-tp' ),
		);
	}

	public static function length_bands() {
		return array(
			'lt15'  => __( 'Under 15 min', 'wic-tp' ),
			'15-30' => __( '15–30 min', 'wic-tp' ),
			'30-60' => __( '30–60 min', 'wic-tp' ),
			'60+'   => __( 'Over an hour', 'wic-tp' ),
		);
	}

	private static function band( $minutes ) {
		if ( $minutes < 15 ) {
			return 'lt15';
		}
		if ( $minutes < 30 ) {
			return '15-30';
		}
		return $minutes < 60 ? '30-60' : '60+';
	}

	/**
	 * Formats derived from what exists: slides make an online course; mostly video slides
	 * (or a recorded class) make it a video; a published session makes it classroom; a
	 * companion document makes it available as a document too.
	 */
	private static function formats( $cid ) {
		$slides = 0;
		$videos = 0;
		foreach ( WIC_Content::children( $cid, 'wic_module' ) as $m ) {
			foreach ( WIC_Content::children( $m->ID, 'wic_slide' ) as $s ) {
				$slides++;
				if ( 'video' === get_post_meta( $s->ID, '_wic_layout', true ) ) {
					$videos++;
				}
			}
		}
		$out = array();
		if ( $slides ) {
			$out[] = 'online';
		}
		if ( ( $slides && $videos * 2 >= $slides ) || 'live_class' === get_post_meta( $cid, '_wic_source', true ) ) {
			$out[] = 'video';
		}
		$classroom = self::classroom_courses();
		if ( isset( $classroom[ $cid ] ) ) {
			$out[] = 'classroom';
		}
		if ( (int) get_post_meta( $cid, '_wic_companion_doc', true ) ) {
			$out[] = 'document';
		}
		return $out;
	}

	/** Assigned / in progress / done / not assigned, from the one status rule in WIC_Records. */
	private static function status_for( $uid, $cid ) {
		$a = WIC_Records::active_assignment( $uid, $cid );
		if ( ! $a ) {
			return array( 'key' => 'none', 'label' => __( 'Not assigned', 'wic-tp' ), 'badge' => 'never_assigned', 'detail' => '' );
		}
		$d = WIC_Records::describe( $uid, $a );
		if ( 'complete' === $d['status'] ) {
			return array( 'key' => 'done', 'label' => __( 'Done', 'wic-tp' ), 'badge' => 'complete', 'detail' => '' );
		}
		if ( 'in_progress' === $d['status'] ) {
			return array( 'key' => 'in_progress', 'label' => __( 'In progress', 'wic-tp' ), 'badge' => 'in_progress', 'detail' => $d['progress'] . '%' );
		}
		$badge = in_array( $d['status'], array( 'overdue', 'coming_due', 'expired', 'not_applicable' ), true ) ? $d['status'] : 'not_started';
		// Overdue, coming due or expired still read as "Assigned", with the detail in words beside it.
		return array( 'key' => 'assigned', 'label' => __( 'Assigned', 'wic-tp' ), 'badge' => $badge, 'detail' => 'not_started' === $badge ? '' : wic_status_label( $d['status'] ) );
	}

	private static function term_names( $cid, $tax ) {
		$t = get_the_terms( $cid, $tax );
		return $t && ! is_wp_error( $t ) ? $t : array();
	}

	/** Everything the catalogue shows and filters on, for one course. */
	public static function describe_course( $uid, $cid ) {
		$post     = get_post( $cid );
		$subjects = self::term_names( $cid, 'wic_subject' );
		$aud      = self::term_names( $cid, 'wic_audience' );
		$minutes  = max( 1, (int) round( WIC_Content::course_seconds( $cid ) / 60 ) );
		$idx      = self::index( $cid );
		$date     = $post->post_date_gmt && '0000-00-00 00:00:00' !== $post->post_date_gmt ? strtotime( $post->post_date_gmt . ' UTC' ) : strtotime( $post->post_date );
		return array(
			'id'       => (int) $cid,
			'title'    => $post->post_title,
			'excerpt'  => wp_trim_words( self::plain( $post->post_content ), 22 ),
			'subjects' => $subjects,
			'audience' => $aud,
			'minutes'  => $minutes,
			'band'     => self::band( $minutes ),
			'langs'    => $idx['langs'],
			'formats'  => self::formats( $cid ),
			'status'   => self::status_for( $uid, $cid ),
			'new'      => $date && ( time() - $date ) < self::NEW_DAYS * DAY_IN_SECONDS,
			'date'     => $date,
			'fold'     => wic_fold( $post->post_title . ' ' . $post->post_content . ' ' . implode( ' ', wp_list_pluck( $subjects, 'name' ) ) . ' ' . implode( ' ', wp_list_pluck( $aud, 'name' ) ) . ' ' . get_post_meta( $cid, '_wic_credit_type', true ) ),
		);
	}

	/** Courses this person opened most recently, newest first. */
	public static function recently_viewed( $uid, $limit = 5 ) {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT course_id, MAX(last_access) AS la FROM ' . wic_table( 'positions' ) . ' WHERE user_id = %d GROUP BY course_id ORDER BY la DESC LIMIT 20', $uid ) );
		$out  = array();
		foreach ( $rows as $r ) {
			if ( WIC_Rest::can_open_course( $uid, (int) $r->course_id ) ) {
				$out[] = array( 'id' => (int) $r->course_id, 'at' => $r->la );
			}
			if ( count( $out ) >= $limit ) {
				break;
			}
		}
		return $out;
	}

	/* ------------------------------------------------------------------ */
	/* Matching                                                           */
	/* ------------------------------------------------------------------ */

	/** Common English and Spanish words that carry no meaning in a question (already folded). */
	private static function stopwords() {
		return array_flip(
			array(
				'a', 'an', 'the', 'and', 'or', 'of', 'to', 'in', 'on', 'at', 'for', 'by', 'with', 'from', 'is', 'are', 'was', 'were', 'be', 'been',
				'do', 'does', 'did', 'can', 'could', 'should', 'would', 'will', 'i', 'me', 'my', 'we', 'our', 'you', 'your', 'it', 'its', 'this', 'that',
				'these', 'those', 'what', 'when', 'where', 'who', 'whom', 'which', 'why', 'how', 'if', 'about', 'into', 'as', 'there', 'their', 'they',
				'them', 'have', 'has', 'had', 'not', 'no', 'so', 'up', 'out', 'any', 'some', 'get', 'need', 'tell', 'please',
				'el', 'la', 'los', 'las', 'un', 'una', 'unos', 'unas', 'y', 'o', 'de', 'del', 'al', 'en', 'con', 'por', 'para', 'es', 'son', 'se', 'que',
				'como', 'cuando', 'donde', 'quien', 'cual', 'por', 'porque', 'mi', 'su', 'sus', 'lo', 'le', 'les', 'me', 'te', 'yo', 'tu', 'usted',
				'hay', 'si', 'mas', 'muy', 'este', 'esta', 'esto', 'ese', 'esa', 'debo', 'puedo',
			)
		);
	}

	/** Folded words of a query. */
	private static function words( $text ) {
		$w = preg_split( '/[^\p{L}\p{N}]+/u', wic_fold( $text ), -1, PREG_SPLIT_NO_EMPTY );
		return array_values( array_unique( $w ) );
	}

	/** Crude plural fold so "clinics" meets "clinic" and "participantes" meets "participante". */
	private static function stem( $w ) {
		if ( strlen( $w ) > 4 && 'es' === substr( $w, -2 ) && ! in_array( substr( $w, -3, 1 ), array( 'a', 'e', 'i', 'o', 'u' ), true ) ) {
			return substr( $w, 0, -2 );
		}
		if ( strlen( $w ) > 3 && 's' === substr( $w, -1 ) && 'ss' !== substr( $w, -2 ) ) {
			return substr( $w, 0, -1 );
		}
		return $w;
	}

	/** Does a folded word from the text match a folded query term? */
	private static function word_matches( $word, $term ) {
		if ( $word === $term ) {
			return true;
		}
		$ws = self::stem( $word );
		$ts = self::stem( $term );
		return $ws === $ts || ( strlen( $ts ) >= 5 && 0 === strpos( $ws, $ts ) );
	}

	/** Original text with matching words wrapped in <mark>. Returns escaped HTML. */
	public static function highlight( $text, $terms ) {
		$parts = preg_split( '/([\p{L}\p{N}]+)/u', $text, -1, PREG_SPLIT_DELIM_CAPTURE );
		$html  = '';
		foreach ( $parts as $i => $p ) {
			if ( 1 === $i % 2 ) {
				$f   = wic_fold( $p );
				$hit = false;
				foreach ( $terms as $t ) {
					if ( self::word_matches( $f, $t ) || ( strlen( $t ) >= 3 && false !== strpos( $f, $t ) ) ) {
						$hit = true;
						break;
					}
				}
				$html .= $hit ? '<mark>' . esc_html( $p ) . '</mark>' : esc_html( $p );
			} else {
				$html .= esc_html( $p );
			}
		}
		return $html;
	}

	/** A window of the passage around its first match, so long passages stay short. */
	private static function snippet( $text, $terms, $words = 30 ) {
		$tokens = preg_split( '/\s+/u', $text );
		if ( count( $tokens ) <= $words ) {
			return $text;
		}
		$at = 0;
		foreach ( $tokens as $i => $tok ) {
			$f = wic_fold( $tok );
			foreach ( $terms as $t ) {
				if ( false !== strpos( $f, $t ) ) {
					$at = $i;
					break 2;
				}
			}
		}
		$start = max( 0, $at - (int) ( $words / 3 ) );
		$slice = array_slice( $tokens, $start, $words );
		return ( $start > 0 ? '… ' : '' ) . implode( ' ', $slice ) . ( $start + $words < count( $tokens ) ? ' …' : '' );
	}

	private static function lang_label( $code ) {
		$langs = class_exists( 'WIC_I18n' ) ? WIC_I18n::languages() : array();
		return isset( $langs[ $code ] ) ? $langs[ $code ] : strtoupper( $code );
	}

	private static function slide_link( $cid, $sid ) {
		return $sid ? wic_page_url( 'learn', array( 'course' => (int) $cid, 'slide' => (int) $sid ) ) : wic_page_url( 'learn', array( 'course' => (int) $cid ) );
	}

	/**
	 * Search inside lessons: every word of the query must appear (accent-insensitively) on the
	 * slide. One hit per slide and language, best-matching passage as the snippet.
	 */
	public static function search_inside( $uid, $q, $course_ids = null ) {
		$terms = self::words( $q );
		if ( ! $terms ) {
			return array();
		}
		$course_ids = null === $course_ids ? self::openable_courses( $uid ) : $course_ids;
		$hits       = array();
		foreach ( $course_ids as $cid ) {
			$idx = self::index( $cid );
			foreach ( $idx['entries'] as $e ) {
				$all = $e['ftitle'] . ' ' . implode( ' ', wp_list_pluck( $e['chunks'], 1 ) );
				foreach ( $terms as $t ) {
					if ( false === strpos( $all, $t ) ) {
						continue 2;
					}
				}
				$best  = '';
				$bestn = -1;
				$score = 0;
				foreach ( $e['chunks'] as $c ) {
					$n = 0;
					foreach ( $terms as $t ) {
						$k      = substr_count( $c[1], $t );
						$n     += $k ? 1 : 0;
						$score += $k;
					}
					if ( $n > $bestn ) {
						$bestn = $n;
						$best  = $c[0];
					}
				}
				foreach ( $terms as $t ) {
					$score += false !== strpos( $e['ftitle'], $t ) ? 5 : 0;
				}
				$hits[] = array(
					'course_id'    => (int) $cid,
					'course'       => get_the_title( $cid ),
					'module'       => $e['mt'],
					'slide_id'     => (int) $e['s'],
					'slide'        => $e['title'],
					'lang'         => $e['lang'],
					'lang_label'   => self::lang_label( $e['lang'] ),
					'kind'         => $e['kind'],
					'snippet'      => '' === $best ? $e['title'] : self::snippet( $best, $terms ),
					'url'          => self::slide_link( $cid, $e['s'] ),
					'score'        => $score,
				);
			}
		}
		usort(
			$hits,
			function ( $a, $b ) {
				return $b['score'] <=> $a['score'] ?: strcmp( $a['course'], $b['course'] );
			}
		);
		return array_slice( $hits, 0, self::MAX_HITS );
	}

	/**
	 * Ask the library: passages ranked by how many of the question's meaningful words they
	 * contain. Nothing is written or paraphrased; question slides are left out so a quiz is
	 * never "answered" from its own prompt.
	 */
	public static function ask( $uid, $question ) {
		$stop  = self::stopwords();
		$terms = array_values(
			array_filter(
				self::words( $question ),
				function ( $w ) use ( $stop ) {
					return ! isset( $stop[ $w ] ) && ( strlen( $w ) > 2 || ctype_digit( $w ) );
				}
			)
		);
		if ( ! $terms ) {
			return array( 'terms' => array(), 'answers' => array() );
		}
		// Rare words decide the answer: "policy" matters more than "ask" (inverse document frequency).
		$units = array();
		foreach ( self::openable_courses( $uid ) as $cid ) {
			$idx = self::index( $cid );
			foreach ( $idx['entries'] as $e ) {
				if ( 'question' === $e['kind'] ) {
					continue;
				}
				$twords = preg_split( '/[^\p{L}\p{N}]+/u', $e['ftitle'], -1, PREG_SPLIT_NO_EMPTY );
				foreach ( $e['chunks'] as $c ) {
					$units[] = array( $cid, $e, $c, $twords, preg_split( '/[^\p{L}\p{N}]+/u', $c[1], -1, PREG_SPLIT_NO_EMPTY ) );
				}
			}
		}
		$df    = array_fill_keys( $terms, 0 );
		$found = array();
		foreach ( $units as $u => $unit ) {
			foreach ( $terms as $t ) {
				$k  = 0;
				$tt = 0;
				foreach ( $unit[4] as $w ) {
					$k += self::word_matches( $w, $t ) ? 1 : 0;
				}
				foreach ( $unit[3] as $w ) {
					$tt += self::word_matches( $w, $t ) ? 1 : 0;
				}
				if ( $k || $tt ) {
					$df[ $t ]++;
					$found[ $u ][ $t ] = array( $k, $tt );
				}
			}
		}
		$total  = max( 1, count( $units ) );
		$weight = array();
		foreach ( $terms as $t ) {
			$weight[ $t ] = log( 1 + $total / max( 1, $df[ $t ] ) );
		}
		$need = count( $terms ) >= 3 ? 2 : 1;
		$rows = array();
		foreach ( $found as $u => $matched ) {
			if ( count( $matched ) < $need ) {
				continue;
			}
			list( $cid, $e, $c ) = $units[ $u ];
			$score               = 0;
			foreach ( $matched as $t => $m ) {
				$score += $weight[ $t ] * ( 10 + min( 3, $m[0] ) + ( $m[1] ? 3 : 0 ) );
			}
			$rows[] = array(
				'score'      => $score,
				'course_id'  => (int) $cid,
				'course'     => get_the_title( $cid ),
				'module'     => $e['mt'],
				'slide_id'   => (int) $e['s'],
				'slide'      => $e['title'],
				'lang'       => $e['lang'],
				'lang_label' => self::lang_label( $e['lang'] ),
				'passage'    => $c[0],
				'url'        => self::slide_link( $cid, $e['s'] ),
			);
		}
		usort(
			$rows,
			function ( $a, $b ) {
				return $b['score'] <=> $a['score'];
			}
		);
		// One passage per slide and language: the slide text and its narration often say the same thing.
		$out  = array();
		$seen = array();
		foreach ( $rows as $r ) {
			$k = $r['course_id'] . ':' . $r['slide_id'] . ':' . $r['lang'];
			if ( isset( $seen[ $k ] ) ) {
				continue;
			}
			$seen[ $k ] = true;
			$out[]      = $r;
			if ( count( $out ) >= self::MAX_ANSWERS ) {
				break;
			}
		}
		return array( 'terms' => $terms, 'answers' => $out );
	}

	/* ------------------------------------------------------------------ */
	/* REST                                                               */
	/* ------------------------------------------------------------------ */

	public static function can_search() {
		$uid = get_current_user_id();
		return $uid && 'active' === wic_user_status( $uid );
	}

	public static function routes() {
		$q = array(
			'q' => array(
				'required'          => true,
				'sanitize_callback' => 'sanitize_text_field',
			),
		);
		register_rest_route(
			WIC_Rest::NS,
			'/catalog/search',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'rest_search' ),
				'permission_callback' => array( __CLASS__, 'can_search' ),
				'args'                => $q,
			)
		);
		register_rest_route(
			WIC_Rest::NS,
			'/catalog/ask',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'rest_ask' ),
				'permission_callback' => array( __CLASS__, 'can_search' ),
				'args'                => $q,
			)
		);
	}

	public static function rest_search( WP_REST_Request $req ) {
		$hits = self::search_inside( get_current_user_id(), (string) $req['q'] );
		foreach ( $hits as &$h ) {
			unset( $h['score'] );
		}
		return array( 'query' => (string) $req['q'], 'count' => count( $hits ), 'hits' => $hits );
	}

	public static function rest_ask( WP_REST_Request $req ) {
		$r = self::ask( get_current_user_id(), (string) $req['q'] );
		foreach ( $r['answers'] as &$a ) {
			unset( $a['score'] );
		}
		return array(
			'question' => (string) $req['q'],
			'source'   => __( 'Answers come only from published course pages.', 'wic-tp' ),
			'answers'  => $r['answers'],
			'message'  => $r['answers'] ? '' : __( 'No answer found in the course library.', 'wic-tp' ),
		);
	}

	/* ------------------------------------------------------------------ */
	/* Portal view                                                        */
	/* ------------------------------------------------------------------ */

	public static function views( $views ) {
		$views['catalog'] = array(
			'label'    => __( 'Course catalogue', 'wic-tp' ),
			'group'    => 'learn',
			'cap'      => function ( $uid ) {
				return user_can( $uid, 'wic_learn' ) || user_can( $uid, 'wic_manage_content' ) || user_can( $uid, 'wic_view_all' );
			},
			'callback' => array( __CLASS__, 'view' ),
			'order'    => 25,
		);
		return $views;
	}

	public static function icon( $icon, $key ) {
		return 'catalog' === $key ? 'list' : $icon;
	}

	private static function get( $key ) {
		return isset( $_GET[ $key ] ) ? sanitize_text_field( wp_unslash( $_GET[ $key ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
	}

	private static function hidden_fields( $mode ) {
		if ( ! get_option( 'permalink_structure' ) ) {
			echo '<input type="hidden" name="page_id" value="' . (int) wic_page_id( 'portal' ) . '">';
		}
		echo '<input type="hidden" name="view" value="catalog"><input type="hidden" name="mode" value="' . esc_attr( $mode ) . '">';
	}

	public static function view( $uid ) {
		$mode  = self::get( 'mode' );
		$mode  = in_array( $mode, array( 'courses', 'inside', 'ask' ), true ) ? $mode : 'courses';
		$modes = array(
			'courses' => __( 'Browse courses', 'wic-tp' ),
			'inside'  => __( 'Search inside lessons', 'wic-tp' ),
			'ask'     => __( 'Ask the library', 'wic-tp' ),
		);
		?>
		<div class="wic-catalog">
		<h2 class="wic-h"><?php esc_html_e( 'Course catalogue', 'wic-tp' ); ?></h2>
		<nav class="wic-catalog__modes" aria-label="<?php esc_attr_e( 'Catalogue mode', 'wic-tp' ); ?>">
			<?php foreach ( $modes as $k => $label ) : ?>
				<a class="wic-chip" href="<?php echo esc_url( wic_portal_url( 'catalog', array( 'mode' => $k ) ) ); ?>" aria-pressed="<?php echo $k === $mode ? 'true' : 'false'; ?>" <?php echo $k === $mode ? 'aria-current="page"' : ''; ?>><?php echo esc_html( $label ); ?></a>
			<?php endforeach; ?>
		</nav>
		<?php
		if ( 'inside' === $mode ) {
			self::view_inside( $uid );
		} elseif ( 'ask' === $mode ) {
			self::view_ask( $uid );
		} else {
			self::view_courses( $uid );
		}
		echo '</div>';
	}

	private static function select( $name, $label, $options, $current, $all ) {
		$id = 'wic-cat-' . $name;
		?>
		<div class="wic-field"><label for="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $label ); ?></label>
			<select id="<?php echo esc_attr( $id ); ?>" name="<?php echo esc_attr( $name ); ?>">
				<option value=""><?php echo esc_html( $all ); ?></option>
				<?php foreach ( $options as $v => $l ) : ?>
					<option value="<?php echo esc_attr( $v ); ?>" <?php selected( (string) $current, (string) $v ); ?>><?php echo esc_html( $l ); ?></option>
				<?php endforeach; ?>
			</select></div>
		<?php
	}

	private static function view_courses( $uid ) {
		$f = array(
			'q'        => self::get( 'q' ),
			'subject'  => absint( self::get( 'subject' ) ),
			'audience' => absint( self::get( 'audience' ) ),
			'length'   => self::get( 'length' ),
			'lang'     => sanitize_key( self::get( 'lang' ) ),
			'format'   => sanitize_key( self::get( 'format' ) ),
			'status'   => sanitize_key( self::get( 'status' ) ),
			'sort'     => sanitize_key( self::get( 'sort' ) ),
		);
		$all     = array_map(
			function ( $cid ) use ( $uid ) {
				return self::describe_course( $uid, $cid );
			},
			self::openable_courses( $uid )
		);
		$needles = self::words( $f['q'] );
		$list    = array_values(
			array_filter(
				$all,
				function ( $c ) use ( $f, $needles ) {
					foreach ( $needles as $n ) {
						if ( false === strpos( $c['fold'], $n ) ) {
							return false;
						}
					}
					if ( $f['subject'] && ! in_array( $f['subject'], array_map( 'intval', wp_list_pluck( $c['subjects'], 'term_id' ) ), true ) ) {
						return false;
					}
					if ( $f['audience'] && ! in_array( $f['audience'], array_map( 'intval', wp_list_pluck( $c['audience'], 'term_id' ) ), true ) ) {
						return false;
					}
					if ( $f['length'] && $f['length'] !== $c['band'] ) {
						return false;
					}
					if ( $f['lang'] && ! in_array( $f['lang'], $c['langs'], true ) ) {
						return false;
					}
					if ( $f['format'] && ! in_array( $f['format'], $c['formats'], true ) ) {
						return false;
					}
					if ( $f['status'] && $f['status'] !== $c['status']['key'] ) {
						return false;
					}
					return true;
				}
			)
		);

		$subjects  = get_terms( array( 'taxonomy' => 'wic_subject', 'hide_empty' => false ) );
		$audiences = get_terms( array( 'taxonomy' => 'wic_audience', 'hide_empty' => false ) );
		$langs     = class_exists( 'WIC_I18n' ) ? WIC_I18n::languages() : array();
		foreach ( $all as $c ) {
			foreach ( $c['langs'] as $l ) {
				$langs[ $l ] = isset( $langs[ $l ] ) ? $langs[ $l ] : strtoupper( $l );
			}
		}
		$recent = self::recently_viewed( $uid );
		?>
		<p class="wic-help"><?php esc_html_e( 'Every course you can open, grouped by subject. Search ignores accents, so "nutricion" finds "Nutrición".', 'wic-tp' ); ?></p>

		<?php if ( $recent ) : ?>
			<section class="wic-section wic-catalog__recent" aria-labelledby="wic-cat-recent">
				<h3 class="wic-h3" id="wic-cat-recent"><?php esc_html_e( 'Recently viewed', 'wic-tp' ); ?></h3>
				<ul class="wic-catalog__recent-list">
					<?php foreach ( $recent as $r ) : ?>
						<li><a href="<?php echo esc_url( wic_page_url( 'learn', array( 'course' => $r['id'] ) ) ); ?>"><?php echo esc_html( get_the_title( $r['id'] ) ); ?></a>
							<span class="wic-meta"><?php echo esc_html( wic_format_date( $r['at'] ) ); ?></span></li>
					<?php endforeach; ?>
				</ul>
			</section>
		<?php endif; ?>

		<form method="get" class="wic-form wic-form--inline wic-catalog__filters" role="search" aria-label="<?php esc_attr_e( 'Find a course', 'wic-tp' ); ?>">
			<?php self::hidden_fields( 'courses' ); ?>
			<div class="wic-field wic-catalog__q"><label for="wic-cat-q"><?php esc_html_e( 'Search courses', 'wic-tp' ); ?></label>
				<input type="search" id="wic-cat-q" name="q" value="<?php echo esc_attr( $f['q'] ); ?>"></div>
			<?php
			if ( $subjects && ! is_wp_error( $subjects ) ) {
				self::select( 'subject', __( 'Subject', 'wic-tp' ), wp_list_pluck( $subjects, 'name', 'term_id' ), $f['subject'] ?: '', __( 'All subjects', 'wic-tp' ) );
			}
			if ( $audiences && ! is_wp_error( $audiences ) ) {
				self::select( 'audience', __( 'Audience', 'wic-tp' ), wp_list_pluck( $audiences, 'name', 'term_id' ), $f['audience'] ?: '', __( 'Everyone', 'wic-tp' ) );
			}
			self::select( 'length', __( 'Length', 'wic-tp' ), self::length_bands(), $f['length'], __( 'Any length', 'wic-tp' ) );
			if ( count( $langs ) > 1 ) {
				self::select( 'lang', __( 'Language', 'wic-tp' ), $langs, $f['lang'], __( 'Any language', 'wic-tp' ) );
			}
			self::select( 'format', __( 'Format', 'wic-tp' ), self::format_labels(), $f['format'], __( 'Any format', 'wic-tp' ) );
			self::select(
				'status',
				__( 'Status', 'wic-tp' ),
				array(
					'assigned'    => __( 'Assigned', 'wic-tp' ),
					'in_progress' => __( 'In progress', 'wic-tp' ),
					'done'        => __( 'Done', 'wic-tp' ),
					'none'        => __( 'Not assigned', 'wic-tp' ),
				),
				$f['status'],
				__( 'Any status', 'wic-tp' )
			);
			self::select(
				'sort',
				__( 'Sort by', 'wic-tp' ),
				array(
					'audience' => __( 'Audience', 'wic-tp' ),
					'title'    => __( 'Title', 'wic-tp' ),
					'new'      => __( 'Newest first', 'wic-tp' ),
					'short'    => __( 'Shortest first', 'wic-tp' ),
				),
				$f['sort'],
				__( 'Subject', 'wic-tp' )
			);
			?>
			<button type="submit" class="wic-btn wic-btn--primary"><?php esc_html_e( 'Apply', 'wic-tp' ); ?></button>
			<a class="wic-btn" href="<?php echo esc_url( wic_portal_url( 'catalog' ) ); ?>"><?php esc_html_e( 'Clear', 'wic-tp' ); ?></a>
		</form>

		<p class="wic-live" aria-live="polite"><?php echo esc_html( sprintf( _n( '%d course', '%d courses', count( $list ), 'wic-tp' ), count( $list ) ) ); ?>
			<?php if ( $needles ) : ?> · <a href="<?php echo esc_url( wic_portal_url( 'catalog', array( 'mode' => 'inside', 'q' => $f['q'] ) ) ); ?>"><?php echo esc_html( sprintf( __( 'Search inside lessons for "%s"', 'wic-tp' ), $f['q'] ) ); ?></a><?php endif; ?></p>

		<?php
		if ( ! $list ) {
			echo '<div class="wic-empty"><p>' . ( $all ? esc_html__( 'No courses match these filters.', 'wic-tp' ) : esc_html__( 'There are no courses you can open yet. Courses appear here once they are assigned to you.', 'wic-tp' ) ) . '</p></div>';
			return;
		}

		// Group headings by subject (default) or audience; a flat list for the other sorts.
		$groups = array();
		if ( in_array( $f['sort'], array( '', 'subject', 'audience' ), true ) ) {
			$tax_key = 'audience' === $f['sort'] ? 'audience' : 'subjects';
			$none    = 'audience' === $f['sort'] ? __( 'No audience set', 'wic-tp' ) : __( 'Other', 'wic-tp' );
			foreach ( $list as $c ) {
				$names = $c[ $tax_key ] ? wp_list_pluck( $c[ $tax_key ], 'name' ) : array( $none );
				foreach ( $names as $name ) {
					$groups[ $name ][] = $c;
				}
			}
			uksort(
				$groups,
				function ( $a, $b ) use ( $none ) {
					return ( $a === $none ) - ( $b === $none ) ?: strcasecmp( $a, $b );
				}
			);
		} else {
			usort(
				$list,
				function ( $a, $b ) use ( $f ) {
					if ( 'new' === $f['sort'] ) {
						return $b['date'] <=> $a['date'];
					}
					if ( 'short' === $f['sort'] ) {
						return $a['minutes'] <=> $b['minutes'];
					}
					return strcasecmp( $a['title'], $b['title'] );
				}
			);
			$groups[''] = $list;
		}
		foreach ( $groups as $heading => $rows ) {
			self::course_table( $heading, $rows, $langs );
		}
	}

	private static function course_table( $heading, $rows, $langs ) {
		$formats = self::format_labels();
		$bands   = self::length_bands();
		?>
		<section class="wic-section">
			<?php if ( '' !== $heading ) : ?><h3 class="wic-h3"><?php echo esc_html( $heading ); ?> <span class="wic-meta">(<?php echo (int) count( $rows ); ?>)</span></h3><?php endif; ?>
			<div class="wic-table-wrap">
			<table class="wic-table wic-catalog__table">
				<?php if ( '' !== $heading ) : ?><caption class="screen-reader-text"><?php echo esc_html( $heading ); ?></caption><?php endif; ?>
				<thead><tr>
					<th scope="col"><?php esc_html_e( 'Course', 'wic-tp' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Audience', 'wic-tp' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Length', 'wic-tp' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Language', 'wic-tp' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Format', 'wic-tp' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Status', 'wic-tp' ); ?></th>
					<th scope="col"><span class="screen-reader-text"><?php esc_html_e( 'Open', 'wic-tp' ); ?></span></th>
				</tr></thead>
				<tbody>
				<?php foreach ( $rows as $c ) : ?>
					<tr>
						<th scope="row" class="wic-catalog__course">
							<?php echo esc_html( $c['title'] ); ?>
							<?php if ( $c['new'] ) : ?> <span class="wic-tag wic-catalog__new"><?php esc_html_e( 'New', 'wic-tp' ); ?></span><?php endif; ?>
							<?php if ( $c['excerpt'] ) : ?><span class="wic-meta wic-catalog__excerpt"><?php echo esc_html( $c['excerpt'] ); ?></span><?php endif; ?>
							<?php if ( $c['subjects'] ) : ?><span class="wic-meta"><?php echo esc_html( implode( ', ', wp_list_pluck( $c['subjects'], 'name' ) ) ); ?></span><?php endif; ?>
						</th>
						<td><?php echo $c['audience'] ? esc_html( implode( ', ', wp_list_pluck( $c['audience'], 'name' ) ) ) : '—'; ?></td>
						<td><?php echo esc_html( sprintf( __( 'About %d min', 'wic-tp' ), $c['minutes'] ) ); ?><span class="screen-reader-text"> (<?php echo esc_html( $bands[ $c['band'] ] ); ?>)</span></td>
						<td><?php echo esc_html( implode( ', ', array_map( function ( $l ) use ( $langs ) { return isset( $langs[ $l ] ) ? $langs[ $l ] : strtoupper( $l ); }, $c['langs'] ) ) ); ?></td>
						<td><?php echo esc_html( implode( ', ', array_map( function ( $k ) use ( $formats ) { return $formats[ $k ]; }, $c['formats'] ) ) ?: '—' ); ?></td>
						<td><span class="wic-badge wic-badge--<?php echo esc_attr( $c['status']['badge'] ); ?>"><?php echo esc_html( $c['status']['label'] ); ?></span>
							<?php if ( $c['status']['detail'] ) : ?><span class="wic-meta"><?php echo esc_html( $c['status']['detail'] ); ?></span><?php endif; ?></td>
						<td><a class="wic-btn wic-btn--small" href="<?php echo esc_url( wic_page_url( 'learn', array( 'course' => $c['id'] ) ) ); ?>"><?php esc_html_e( 'Open', 'wic-tp' ); ?><span class="screen-reader-text"> <?php echo esc_html( $c['title'] ); ?></span></a></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
			</div>
		</section>
		<?php
	}

	private static function view_inside( $uid ) {
		$q = self::get( 'q' );
		?>
		<p class="wic-help"><?php esc_html_e( 'Searches the slide text and narration script of every course you can open, and takes you straight to the slide. Accents do not need to match.', 'wic-tp' ); ?></p>
		<form method="get" class="wic-form wic-form--inline" role="search" aria-label="<?php esc_attr_e( 'Search inside lessons', 'wic-tp' ); ?>">
			<?php self::hidden_fields( 'inside' ); ?>
			<div class="wic-field wic-catalog__q"><label for="wic-cat-inside"><?php esc_html_e( 'Word or phrase', 'wic-tp' ); ?></label>
				<input type="search" id="wic-cat-inside" name="q" value="<?php echo esc_attr( $q ); ?>" required></div>
			<button type="submit" class="wic-btn wic-btn--primary"><?php esc_html_e( 'Search', 'wic-tp' ); ?></button>
		</form>
		<?php
		if ( '' === trim( $q ) ) {
			return;
		}
		$terms = self::words( $q );
		$hits  = self::search_inside( $uid, $q );
		?>
		<p class="wic-live" aria-live="polite"><?php echo esc_html( sprintf( _n( '%d slide found', '%d slides found', count( $hits ), 'wic-tp' ), count( $hits ) ) ); ?></p>
		<?php if ( ! $hits ) : ?>
			<div class="wic-empty"><p><?php esc_html_e( 'No slide in your courses mentions that. Try fewer or different words.', 'wic-tp' ); ?></p></div>
			<?php
			return;
		endif;
		?>
		<ol class="wic-catalog__hits">
			<?php foreach ( $hits as $h ) : ?>
				<li class="wic-catalog__hit">
					<a class="wic-catalog__hit-title" href="<?php echo esc_url( $h['url'] ); ?>" lang="<?php echo esc_attr( $h['lang'] ); ?>"><?php echo self::highlight( $h['slide'], $terms ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in highlight(). ?></a>
					<p class="wic-meta"><?php echo esc_html( $h['course'] . ( $h['module'] ? ' › ' . $h['module'] : '' ) ); ?>
						<?php if ( count( self::lang_labels_in( $hits ) ) > 1 ) : ?> · <?php echo esc_html( $h['lang_label'] ); ?><?php endif; ?>
						<?php if ( 'question' === $h['kind'] ) : ?> · <?php esc_html_e( 'Question', 'wic-tp' ); ?><?php endif; ?></p>
					<p class="wic-catalog__snippet" lang="<?php echo esc_attr( $h['lang'] ); ?>"><?php echo self::highlight( $h['snippet'], $terms ); // phpcs:ignore WordPress.Security.EscapeOutput ?></p>
				</li>
			<?php endforeach; ?>
		</ol>
		<?php
	}

	private static function lang_labels_in( $rows ) {
		return array_unique( wp_list_pluck( $rows, 'lang' ) );
	}

	private static function view_ask( $uid ) {
		$q = self::get( 'question' );
		?>
		<div class="wic-notice wic-notice--ok wic-catalog__source-note"><p><strong><?php esc_html_e( 'Answers come only from published course pages.', 'wic-tp' ); ?></strong>
			<?php esc_html_e( 'Nothing is written or made up: you get the passages from your courses that best match your question, each with a link to the page it came from. Check the page before acting on it.', 'wic-tp' ); ?></p></div>
		<form method="get" class="wic-form wic-form--inline" aria-label="<?php esc_attr_e( 'Ask the library', 'wic-tp' ); ?>">
			<?php self::hidden_fields( 'ask' ); ?>
			<div class="wic-field wic-catalog__q"><label for="wic-cat-ask"><?php esc_html_e( 'Your question', 'wic-tp' ); ?></label>
				<input type="text" id="wic-cat-ask" name="question" value="<?php echo esc_attr( $q ); ?>" placeholder="<?php esc_attr_e( 'e.g. Who do I ask when I am unsure about a policy?', 'wic-tp' ); ?>" required></div>
			<button type="submit" class="wic-btn wic-btn--primary"><?php esc_html_e( 'Ask', 'wic-tp' ); ?></button>
		</form>
		<?php
		if ( '' === trim( $q ) ) {
			return;
		}
		$r = self::ask( $uid, $q );
		if ( ! $r['answers'] ) :
			?>
			<div class="wic-empty" role="status"><p><strong><?php esc_html_e( 'No answer found in the course library.', 'wic-tp' ); ?></strong>
				<?php esc_html_e( 'Try other words, or ask your supervisor.', 'wic-tp' ); ?></p></div>
			<?php
			return;
		endif;
		?>
		<h3 class="wic-h3" role="status"><?php echo esc_html( sprintf( _n( '%d passage from the course library', '%d passages from the course library', count( $r['answers'] ), 'wic-tp' ), count( $r['answers'] ) ) ); ?></h3>
		<ol class="wic-catalog__answers">
			<?php foreach ( $r['answers'] as $a ) : ?>
				<li class="wic-catalog__answer">
					<blockquote lang="<?php echo esc_attr( $a['lang'] ); ?>"><p><?php echo self::highlight( $a['passage'], $r['terms'] ); // phpcs:ignore WordPress.Security.EscapeOutput ?></p></blockquote>
					<p class="wic-meta"><?php esc_html_e( 'Source:', 'wic-tp' ); ?>
						<a href="<?php echo esc_url( $a['url'] ); ?>"><?php echo esc_html( $a['course'] . ( $a['module'] ? ' › ' . $a['module'] : '' ) . ' › ' . $a['slide'] ); ?></a>
						<?php if ( count( self::lang_labels_in( $r['answers'] ) ) > 1 ) : ?> · <?php echo esc_html( $a['lang_label'] ); ?><?php endif; ?></p>
				</li>
			<?php endforeach; ?>
		</ol>
		<?php
	}
}

add_action( 'wic_init', array( 'WIC_Catalog', 'init' ) );
