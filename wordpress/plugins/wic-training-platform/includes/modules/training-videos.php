<?php
/**
 * Training videos (Delaware WIC "All Staff Home" spec, 28 Sep 2026).
 *
 * Videos grouped into days, played one day at a time as a playlist in a popup YouTube player
 * with no seek bar. Progress is stored per person per video on the server. The Training
 * Confirmation form at the end unlocks once every video is complete.
 *
 * The known issues listed in the spec are fixed here from the start:
 * - the confirmation form is locked on the server, not only in the browser;
 * - the day totals and the final tick count videos only, never the confirmation row;
 * - filtering reloads rows but the stepper and the unlock read one state map, so they keep working;
 * - window blur pauses the video as well as a tab switch (agency setting);
 * - the completion threshold is one setting, and the popup shows "3 / 31".
 *
 * Completion is also checked on the server: a video only counts as complete when the time
 * actually spent playing it covers most of its length, so posting "completed" is not enough.
 */

defined( 'ABSPATH' ) || exit;

add_filter(
	'wic_table_sql',
	function ( $sql, $c ) {
		$sql[] = 'CREATE TABLE ' . wic_table( 'video_progress' ) . " (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  user_id bigint(20) unsigned NOT NULL,
  video_id bigint(20) unsigned NOT NULL,
  status varchar(20) NOT NULL DEFAULT 'not_started',
  position int(10) unsigned NOT NULL DEFAULT 0,
  watched int(10) unsigned NOT NULL DEFAULT 0,
  pos_exact double NOT NULL DEFAULT 0,
  credit_ts double NOT NULL DEFAULT 0,
  started_at datetime NULL,
  completed_at datetime NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY user_video (user_id,video_id),
  KEY video (video_id)
) $c;";
		$sql[] = 'CREATE TABLE ' . wic_table( 'video_confirm' ) . " (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  user_id bigint(20) unsigned NOT NULL,
  email varchar(190) NOT NULL DEFAULT '',
  full_name varchar(190) NOT NULL DEFAULT '',
  confirm_date date NOT NULL,
  answer_1 text NULL,
  answer_2 text NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY user_id (user_id)
) $c;";
		return $sql;
	},
	10,
	2
);

add_filter(
	'wic_agency_defaults',
	function ( $d ) {
		$d['tv_complete_pct']   = 99;
		$d['tv_pause_on_blur']  = 1;
		$d['tv_confirm_on']     = 1;
		$d['tv_confirm_q1']     = __( 'What was the most useful part of the training?', 'wic-tp' );
		$d['tv_confirm_q2']     = __( 'Is there anything you would change or add?', 'wic-tp' );
		return $d;
	}
);

add_filter(
	'wic_agency_fields',
	function ( $f ) {
		$f['tv_complete_pct']  = array( __( 'Training videos: count a video as complete at (%)', 'wic-tp' ), 'number', __( 'Checked every 5 seconds and when the video ends. The server also checks that the time actually spent playing covers most of the video.', 'wic-tp' ) );
		$f['tv_pause_on_blur'] = array( __( 'Training videos: pause when the person switches to another window', 'wic-tp' ), 'checkbox', __( 'A tab switch or minimised browser always pauses. This also pauses when another app takes focus while the browser stays visible.', 'wic-tp' ) );
		$f['tv_confirm_on']    = array( __( 'Training videos: show the Training Confirmation form after the last video', 'wic-tp' ), 'checkbox' );
		$f['tv_confirm_q1']    = array( __( 'Training Confirmation: first feedback question', 'wic-tp' ), 'text' );
		$f['tv_confirm_q2']    = array( __( 'Training Confirmation: second feedback question', 'wic-tp' ), 'text' );
		return $f;
	}
);

class WIC_Training_Videos {

	const CPT = 'wic_video';

	public static function init() {
		add_action( 'init', array( __CLASS__, 'register_type' ) );
		add_filter( 'wic_flash_messages', array( __CLASS__, 'messages' ) );
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
		add_filter( 'wic_portal_views', array( __CLASS__, 'views' ) );
		add_filter( 'wic_portal_icon', array( __CLASS__, 'icon' ), 10, 2 );
		add_filter( 'manage_' . self::CPT . '_posts_columns', array( __CLASS__, 'columns' ) );
		add_action( 'manage_' . self::CPT . '_posts_custom_column', array( __CLASS__, 'column' ), 10, 2 );
		add_action( 'admin_notices', array( __CLASS__, 'import_notice' ) );
		add_action( 'admin_post_wic_tv_import', array( __CLASS__, 'handle_import' ) );
		add_action( 'admin_post_wic_tv_import_csv', array( __CLASS__, 'handle_import_csv' ) );
		add_action( 'admin_post_wic_tv_confirm', array( __CLASS__, 'handle_confirm' ) );
		add_action( 'admin_post_wic_tv_export', array( __CLASS__, 'handle_export' ) );
		add_shortcode( 'wic_training_videos', array( __CLASS__, 'shortcode' ) );
		add_action( 'init', array( __CLASS__, 'maybe_seed' ), 30 );
	}

	public static function messages( $m ) {
		$m['tv_saved']        = __( 'Training Confirmation submitted. Thank you.', 'wic-tp' );
		$m['tv_already']      = __( 'You have already submitted your Training Confirmation.', 'wic-tp' );
		$m['err_tv_locked']   = __( 'Complete all training videos before submitting the Training Confirmation.', 'wic-tp' );
		$m['err_tv_invalid']  = __( 'Please enter a valid email, your name and the date.', 'wic-tp' );
		return $m;
	}

	/* ------------------------------------------------------------ content */

	public static function register_type() {
		register_post_type(
			self::CPT,
			array(
				'labels'       => array(
					'name'          => __( 'Training videos', 'wic-tp' ),
					'singular_name' => __( 'Training video', 'wic-tp' ),
					'add_new_item'  => __( 'Add training video', 'wic-tp' ),
					'edit_item'     => __( 'Edit training video', 'wic-tp' ),
					'all_items'     => __( 'Training videos', 'wic-tp' ),
				),
				'public'       => false,
				'show_ui'      => true,
				'show_in_menu' => 'wic-platform',
				'supports'     => array( 'title', 'page-attributes' ),
				'capability_type' => 'post',
				'map_meta_cap' => true,
				'capabilities' => array(
					'edit_posts'         => 'wic_manage_content',
					'edit_others_posts'  => 'wic_manage_content',
					'publish_posts'      => 'wic_manage_content',
					'delete_posts'       => 'wic_manage_content',
					'read_private_posts' => 'wic_manage_content',
				),
			)
		);
	}

	/**
	 * Every published video in order, grouped by day: day => list of video records.
	 * The playlist, the stepper and the unlock all read this, never the page's rows.
	 */
	public static function catalogue() {
		static $cache = null;
		if ( null !== $cache ) {
			return $cache;
		}
		$posts = get_posts(
			array(
				'post_type'      => self::CPT,
				'post_status'    => 'publish',
				'posts_per_page' => -1,
				'orderby'        => array( 'menu_order' => 'ASC', 'ID' => 'ASC' ),
			)
		);
		$days = array();
		foreach ( $posts as $p ) {
			$v = self::video( $p );
			if ( $v['yt'] || $v['file'] ) {
				$days[ $v['day'] ][] = $v;
			}
		}
		ksort( $days );
		$cache = $days;
		return $cache;
	}

	public static function video( $post ) {
		$post = get_post( $post );
		$yt   = (string) get_post_meta( $post->ID, '_wic_tv_youtube', true );
		$th   = (string) get_post_meta( $post->ID, '_wic_tv_thumb', true );
		$file = (string) get_post_meta( $post->ID, '_wic_tv_file', true );
		return array(
			'id'       => (int) $post->ID,
			'title'    => get_the_title( $post ),
			'day'      => max( 1, (int) get_post_meta( $post->ID, '_wic_tv_day', true ) ),
			'module'   => (string) get_post_meta( $post->ID, '_wic_tv_module', true ),
			'yt'       => $yt,
			'file'     => $yt ? '' : $file,
			'duration' => (int) get_post_meta( $post->ID, '_wic_tv_duration', true ),
			'thumb'    => $th ? $th : ( $yt ? 'https://i.ytimg.com/vi/' . rawurlencode( $yt ) . '/mqdefault.jpg' : '' ),
		);
	}

	public static function all_ids() {
		$ids = array();
		foreach ( self::catalogue() as $list ) {
			foreach ( $list as $v ) {
				$ids[] = $v['id'];
			}
		}
		return $ids;
	}

	/**
	 * Section settings: day number => { label, optional }. Sections are numbered days unless
	 * an import names them ("Additional Education"). Optional sections are shown and tracked
	 * but do not count towards the Training Confirmation or the final tick.
	 */
	public static function sections() {
		$s = get_option( 'wic_tv_sections', array() );
		return is_array( $s ) ? $s : array();
	}

	public static function is_optional( $n ) {
		$s = self::sections();
		return ! empty( $s[ $n ]['optional'] );
	}

	public static function day_label( $n ) {
		$s = self::sections();
		if ( ! empty( $s[ $n ]['label'] ) ) {
			return $s[ $n ]['label'];
		}
		$words = array( 1 => __( 'Day One', 'wic-tp' ), 2 => __( 'Day Two', 'wic-tp' ), 3 => __( 'Day Three', 'wic-tp' ), 4 => __( 'Day Four', 'wic-tp' ), 5 => __( 'Day Five', 'wic-tp' ) );
		/* translators: %d: day number */
		return isset( $words[ $n ] ) ? $words[ $n ] : sprintf( __( 'Day %d', 'wic-tp' ), $n );
	}

	public static function clock( $s, $hours = false ) {
		$s = max( 0, (int) $s );
		$h = floor( $s / 3600 );
		$m = floor( ( $s % 3600 ) / 60 );
		$r = $s % 60;
		return ( $h || $hours ) ? sprintf( '%02d:%02d:%02d', $h, $m, $r ) : sprintf( '%d:%02d', $m, $r );
	}

	/* ----------------------------------------------------------- progress */

	/** video_id => row for one person. */
	public static function progress( $uid ) {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . wic_table( 'video_progress' ) . ' WHERE user_id = %d', $uid ) );
		$out  = array();
		foreach ( $rows as $r ) {
			$out[ (int) $r->video_id ] = $r;
		}
		return $out;
	}

	public static function status_of( $progress, $vid ) {
		return isset( $progress[ $vid ] ) ? (string) $progress[ $vid ]->status : 'not_started';
	}

	/** Complete, total and "all done" for one person. Only videos count, never the form. */
	public static function summary( $uid ) {
		$prog  = self::progress( $uid );
		$days  = array();
		$done  = 0;
		$total = 0;
		foreach ( self::catalogue() as $d => $list ) {
			$c = 0;
			foreach ( $list as $v ) {
				$c += 'completed' === self::status_of( $prog, $v['id'] ) ? 1 : 0;
			}
			$days[ $d ] = array( 'done' => $c, 'total' => count( $list ) );
			if ( ! self::is_optional( $d ) ) {
				$done  += $c;
				$total += count( $list );
			}
		}
		return array( 'days' => $days, 'done' => $done, 'total' => $total, 'all' => $total > 0 && $done === $total );
	}

	public static function confirmation( $uid ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . wic_table( 'video_confirm' ) . ' WHERE user_id = %d', $uid ) );
	}

	/* --------------------------------------------------------------- REST */

	public static function routes() {
		register_rest_route(
			WIC_Rest::NS,
			'/video/progress',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'rest_save' ),
				'permission_callback' => array( __CLASS__, 'can_watch' ),
				'args'                => array(
					'video'    => array( 'required' => true, 'sanitize_callback' => 'absint' ),
					'position' => array(
						'sanitize_callback' => function ( $v ) {
							return max( 0, round( (float) $v, 2 ) );
						},
					),
					'duration' => array( 'sanitize_callback' => 'absint' ),
					'status'   => array( 'sanitize_callback' => 'sanitize_key' ),
				),
			)
		);
		register_rest_route(
			WIC_Rest::NS,
			'/video/restart',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'rest_restart' ),
				'permission_callback' => array( __CLASS__, 'can_watch' ),
				'args'                => array( 'video' => array( 'required' => true, 'sanitize_callback' => 'absint' ) ),
			)
		);
		register_rest_route(
			WIC_Rest::NS,
			'/video/rows',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'rest_rows' ),
				'permission_callback' => array( __CLASS__, 'can_watch' ),
				'args'                => array(
					'day'      => array( 'required' => true, 'sanitize_callback' => 'absint' ),
					'statuses' => array( 'sanitize_callback' => 'sanitize_text_field' ),
				),
			)
		);
	}

	public static function can_watch() {
		$uid = get_current_user_id();
		return $uid && 'active' === wic_user_status( $uid ) && user_can( $uid, 'wic_learn' );
	}

	private static function valid_video( $vid ) {
		return $vid && self::CPT === get_post_type( $vid ) && 'publish' === get_post_status( $vid );
	}

	/**
	 * Save a position. Watch time is credited as the smaller of how far the position moved
	 * and how much real time passed since the last save (both to the hundredth of a second),
	 * so the total can never exceed the time that actually went by, however the endpoint is
	 * called. "Completed" is only accepted when the position and the watch time are both far
	 * enough in, and a completed video never goes back to in progress.
	 */
	public static function rest_save( WP_REST_Request $req ) {
		global $wpdb;
		$uid = get_current_user_id();
		$vid = (int) $req['video'];
		if ( ! self::valid_video( $vid ) ) {
			return new WP_Error( 'wic_bad_video', __( 'That video is not available.', 'wic-tp' ), array( 'status' => 400 ) );
		}
		$dur = (int) get_post_meta( $vid, '_wic_tv_duration', true );
		if ( ! $dur && (int) $req['duration'] >= 10 ) {
			// An uploaded file with no length entered: keep the first real reading so later
			// reports cannot shrink it. An author can correct it on the video's edit screen.
			$dur = (int) $req['duration'];
			update_post_meta( $vid, '_wic_tv_duration', $dur );
		}
		// YouTube's own length can be a little shorter than the one entered; never much shorter.
		$cd = (int) $req['duration'];
		if ( ! $dur ) {
			$dur = $cd;
		} elseif ( $cd && $cd < $dur && $cd >= $dur * 0.9 ) {
			$dur = $cd;
		}
		$exact = (float) $req['position'];
		$exact = $dur ? min( $exact, (float) $dur ) : $exact;
		$pos   = (int) floor( $exact );
		$now   = wic_now();
		$ts    = microtime( true );
		$prog  = self::progress( $uid );
		$row   = isset( $prog[ $vid ] ) ? $prog[ $vid ] : null;

		if ( ! $row ) {
			$wpdb->insert(
				wic_table( 'video_progress' ),
				array(
					'user_id'    => $uid,
					'video_id'   => $vid,
					'status'     => 'in_progress',
					'position'   => $pos,
					'pos_exact'  => $exact,
					'credit_ts'  => $ts,
					'watched'    => 0,
					'started_at' => $now,
					'updated_at' => $now,
				),
				array( '%d', '%d', '%s', '%d', '%f', '%f', '%d', '%s', '%s' )
			);
			wic_audit( 'video_started', 'video', $vid );
			$status  = 'in_progress';
			$watched = 0;
		} else {
			$wall    = max( 0, $ts - (float) $row->credit_ts );
			$advance = max( 0, $exact - (float) $row->pos_exact );
			$watched = (float) $row->watched + min( $advance, $wall );
			if ( $dur ) {
				$watched = min( $watched, $dur );
			}
			$status = 'completed' === $row->status ? 'completed' : 'in_progress';
			$wpdb->update(
				wic_table( 'video_progress' ),
				array(
					'status'     => $status,
					'position'   => $pos,
					'pos_exact'  => $exact,
					'credit_ts'  => $ts,
					'watched'    => (int) round( $watched ),
					'updated_at' => $now,
				),
				array( 'id' => $row->id ),
				array( '%s', '%d', '%f', '%f', '%d', '%s' ),
				array( '%d' )
			);
		}

		$just_done = false;
		if ( 'completed' !== $status && 'completed' === $req['status'] && $dur ) {
			$pct = max( 50, min( 100, (int) wic_setting( 'tv_complete_pct' ) ) ) / 100;
			if ( $pos >= floor( $dur * $pct ) - 2 && $watched >= $dur * 0.9 ) {
				$wpdb->update(
					wic_table( 'video_progress' ),
					array( 'status' => 'completed', 'completed_at' => $now ),
					array( 'user_id' => $uid, 'video_id' => $vid )
				);
				$status    = 'completed';
				$just_done = true;
				wic_audit( 'video_completed', 'video', $vid );
			}
		}

		$sum = self::summary( $uid );
		if ( $just_done && $sum['all'] && ! WIC_Notify::has_event( $uid, 'videos_all_complete', 0 ) ) {
			WIC_Notify::event( $uid, 'videos_all_complete', 0, __( 'You have watched every training video. The Training Confirmation form is now open.', 'wic-tp' ) );
		}
		return array(
			'ok'       => true,
			'status'   => $status,
			'position' => $pos,
			'all_done' => $sum['all'],
		);
	}

	/** Restart from 0:00. A completed video stays completed. */
	public static function rest_restart( WP_REST_Request $req ) {
		global $wpdb;
		$vid = (int) $req['video'];
		if ( ! self::valid_video( $vid ) ) {
			return new WP_Error( 'wic_bad_video', __( 'That video is not available.', 'wic-tp' ), array( 'status' => 400 ) );
		}
		$wpdb->update(
			wic_table( 'video_progress' ),
			array( 'position' => 0, 'pos_exact' => 0, 'credit_ts' => microtime( true ), 'updated_at' => wic_now() ),
			array( 'user_id' => get_current_user_id(), 'video_id' => $vid ),
			array( '%d', '%f', '%f', '%s' ),
			array( '%d', '%d' )
		);
		return array( 'ok' => true );
	}

	/** Rows for one day, filtered by status, rendered by the same code as the page. */
	public static function rest_rows( WP_REST_Request $req ) {
		$uid      = get_current_user_id();
		$day      = (int) $req['day'];
		$statuses = array_intersect( array_map( 'sanitize_key', explode( ',', (string) $req['statuses'] ) ), array( 'completed', 'in_progress', 'not_started' ) );
		$cat      = self::catalogue();
		if ( ! isset( $cat[ $day ] ) ) {
			return new WP_Error( 'wic_bad_day', __( 'That day does not exist.', 'wic-tp' ), array( 'status' => 400 ) );
		}
		return array( 'html' => self::rows_html( $uid, $day, $statuses ? $statuses : array( 'completed', 'in_progress', 'not_started' ) ) );
	}

	/* ------------------------------------------------------------ portal */

	public static function views( $views ) {
		$views['videos']         = array(
			'label'    => __( 'Training videos', 'wic-tp' ),
			'group'    => 'learn',
			'cap'      => 'wic_learn',
			'callback' => array( __CLASS__, 'view' ),
			'order'    => 15,
		);
		$views['videos_confirm'] = array(
			'label'    => __( 'Training Confirmation', 'wic-tp' ),
			'group'    => 'learn',
			'cap'      => 'wic_learn',
			'callback' => array( __CLASS__, 'view_confirm' ),
			'order'    => 16,
			'hidden'   => true,
		);
		$views['team_videos']    = array(
			'label'    => __( 'Video progress', 'wic-tp' ),
			'group'    => 'team',
			'cap'      => 'wic_view_team',
			'callback' => array( __CLASS__, 'view_team' ),
			'order'    => 15,
		);
		return $views;
	}

	public static function icon( $icon, $key ) {
		return 0 === strpos( $key, 'videos' ) || 'team_videos' === $key ? 'play' : $icon;
	}

	public static function shortcode() {
		if ( ! is_user_logged_in() ) {
			return '<p class="wic-notice">' . esc_html__( 'Please sign in to watch the training videos.', 'wic-tp' ) . '</p>';
		}
		WIC_Portal::enqueue();
		ob_start();
		echo '<div class="wic-portal">';
		self::view( get_current_user_id() );
		echo '</div>';
		return ob_get_clean();
	}

	private static function enqueue_player( $uid ) {
		WIC_Portal::enqueue();
		wp_enqueue_script( 'wic-tv', WIC_TP_URL . 'assets/js/training-videos.js', array( 'wic-portal' ), WIC_TP_VERSION . '-' . filemtime( WIC_TP_DIR . 'assets/js/training-videos.js' ), true );
		wp_enqueue_style( 'wic-tv', WIC_TP_URL . 'assets/css/training-videos.css', array( 'wic-portal' ), WIC_TP_VERSION . '-' . filemtime( WIC_TP_DIR . 'assets/css/training-videos.css' ) );
		$prog  = self::progress( $uid );
		$state = array();
		$days  = array();
		foreach ( self::catalogue() as $d => $list ) {
			foreach ( $list as $v ) {
				$state[ $v['id'] ] = self::status_of( $prog, $v['id'] );
				$days[ $d ][]      = $v['id'];
			}
		}
		wp_localize_script(
			'wic-tv',
			'WIC_TV',
			array(
				'rest'       => esc_url_raw( rest_url( WIC_Rest::NS . '/video/' ) ),
				'nonce'      => wp_create_nonce( 'wp_rest' ),
				'state'      => (object) $state,
				'days'       => (object) $days,
				'optional'   => array_values( array_filter( array_keys( $days ), array( __CLASS__, 'is_optional' ) ) ),
				'threshold'  => max( 50, min( 100, (int) wic_setting( 'tv_complete_pct' ) ) ) / 100,
				'pauseBlur'  => (bool) wic_setting( 'tv_pause_on_blur' ),
				'i18n'       => array(
					'resuming'   => __( 'Resuming from %s', 'wic-tp' ),
					'restarted'  => __( 'Restarted from the beginning', 'wic-tp' ),
					'paused'     => __( 'Paused because you left the page. Press play to continue.', 'wic-tp' ),
					'completed'  => __( 'Completed', 'wic-tp' ),
					'inProgress' => __( 'In progress', 'wic-tp' ),
					'notStarted' => __( 'Not started', 'wic-tp' ),
					'ready'      => __( 'Ready', 'wic-tp' ),
					'unlocked'   => __( 'All videos complete. The Training Confirmation form is now open.', 'wic-tp' ),
					'saveFailed' => __( 'Your progress could not be saved. Check your connection.', 'wic-tp' ),
					'loadFailed' => __( 'The video list could not be loaded. Please try again.', 'wic-tp' ),
					'noRows'     => __( 'No videos match these filters.', 'wic-tp' ),
				),
			)
		);
	}

	public static function view( $uid ) {
		$cat = self::catalogue();
		?>
		<h2 class="wic-h"><?php esc_html_e( 'Training videos', 'wic-tp' ); ?></h2>
		<?php if ( ! $cat ) : ?>
			<div class="wic-empty"><p><?php esc_html_e( 'No training videos have been published yet.', 'wic-tp' ); ?></p></div>
			<?php
			return;
		endif;
		self::enqueue_player( $uid );
		$sum     = self::summary( $uid );
		$confirm = self::confirmation( $uid );
		// The confirmation sits after the last section that counts towards it.
		$required = array_values( array_filter( array_keys( $cat ), function ( $d ) {
			return ! self::is_optional( $d );
		} ) );
		$last     = $required ? max( $required ) : max( array_keys( $cat ) );
		?>
		<p class="wic-help"><?php esc_html_e( 'Watch each video from start to finish. Your place is saved as you go, on any device. Videos cannot be skipped ahead.', 'wic-tp' ); ?></p>

		<nav class="tv-stepper" aria-label="<?php esc_attr_e( 'Training days', 'wic-tp' ); ?>" data-tv-stepper>
			<ol>
				<?php foreach ( $cat as $d => $list ) : ?>
					<?php $ds = $sum['days'][ $d ]; ?>
					<li class="tv-step<?php echo self::is_optional( $d ) ? ' is-optional' : ''; ?><?php echo $ds['done'] ? ' has-progress' : ''; ?><?php echo $ds['done'] === $ds['total'] ? ' is-complete' : ''; ?>" data-tv-step="<?php echo (int) $d; ?>">
						<a href="#tv-panel-day-<?php echo (int) $d; ?>" class="tv-step__circle" aria-label="<?php echo esc_attr( sprintf( /* translators: 1: day label, 2: done, 3: total */ __( '%1$s: %2$d of %3$d complete', 'wic-tp' ), self::day_label( $d ), $ds['done'], $ds['total'] ) ); ?>"><?php echo (int) $d; ?></a>
						<span class="tv-step__label"><?php echo esc_html( self::day_label( $d ) ); ?></span>
						<span class="tv-step__segs" aria-hidden="true">
							<?php for ( $i = 0; $i < $ds['total']; $i++ ) : ?>
								<span class="tv-seg<?php echo $i < $ds['done'] ? ' is-filled' : ''; ?>"></span>
							<?php endfor; ?>
						</span>
					</li>
				<?php endforeach; ?>
				<li class="tv-step tv-step--final<?php echo $sum['all'] ? ' is-all-done' : ''; ?>" data-tv-step="final">
					<span class="tv-step__circle" role="img" aria-label="<?php echo esc_attr( sprintf( /* translators: 1: done, 2: total */ __( 'All training: %1$d of %2$d videos complete', 'wic-tp' ), $sum['done'], $sum['total'] ) ); ?>">&#10003;</span>
					<span class="tv-step__label"><?php esc_html_e( 'Done', 'wic-tp' ); ?></span>
				</li>
			</ol>
			<p class="tv-stepper__sum" aria-live="polite" data-tv-sum><?php echo esc_html( sprintf( /* translators: 1: done, 2: total */ __( '%1$d of %2$d videos complete', 'wic-tp' ), $sum['done'], $sum['total'] ) ); ?></p>
		</nav>

		<?php foreach ( $cat as $d => $list ) : ?>
			<section class="tv-day wic-section" id="tv-panel-day-<?php echo (int) $d; ?>" data-tv-day="<?php echo (int) $d; ?>">
				<header class="tv-day__head">
					<h3 class="wic-h3" id="tv-day-h-<?php echo (int) $d; ?>"><?php echo esc_html( self::day_label( $d ) ); ?>
						<span class="tv-day__count" data-tv-day-count><?php echo esc_html( sprintf( '%d / %d', $sum['days'][ $d ]['done'], $sum['days'][ $d ]['total'] ) ); ?></span>
					</h3>
					<div class="tv-filters" role="group" aria-label="<?php echo esc_attr( sprintf( /* translators: %s: day label */ __( 'Filter %s by status', 'wic-tp' ), self::day_label( $d ) ) ); ?>">
						<button type="button" class="tv-filter is-on" aria-pressed="true" data-tv-filter="completed"><?php esc_html_e( 'Completed', 'wic-tp' ); ?></button>
						<button type="button" class="tv-filter is-on" aria-pressed="true" data-tv-filter="not_started"><?php esc_html_e( 'Incomplete', 'wic-tp' ); ?></button>
						<button type="button" class="tv-filter is-on" aria-pressed="true" data-tv-filter="in_progress"><?php esc_html_e( 'In Progress', 'wic-tp' ); ?></button>
					</div>
					<button type="button" class="tv-toggle" aria-expanded="true" aria-controls="tv-body-<?php echo (int) $d; ?>" data-tv-toggle>
						<span aria-hidden="true" class="tv-toggle__sign">&minus;</span>
						<span class="screen-reader-text"><?php echo esc_html( sprintf( /* translators: %s: day label */ __( 'Show or hide %s', 'wic-tp' ), self::day_label( $d ) ) ); ?></span>
					</button>
				</header>
				<div class="tv-day__body" id="tv-body-<?php echo (int) $d; ?>" data-tv-body>
					<div class="wic-table-wrap">
						<table class="wic-table tv-table" aria-labelledby="tv-day-h-<?php echo (int) $d; ?>">
							<thead><tr>
								<th scope="col"><span class="screen-reader-text"><?php esc_html_e( 'Video', 'wic-tp' ); ?></span></th>
								<th scope="col" aria-sort="none"><button type="button" class="tv-sort" data-tv-sort="status"><?php esc_html_e( 'Status', 'wic-tp' ); ?></button></th>
								<th scope="col" aria-sort="ascending"><button type="button" class="tv-sort" data-tv-sort="module"><?php esc_html_e( 'Module', 'wic-tp' ); ?></button></th>
								<th scope="col" aria-sort="none"><button type="button" class="tv-sort" data-tv-sort="title"><?php esc_html_e( 'Name', 'wic-tp' ); ?></button></th>
								<th scope="col" aria-sort="none"><button type="button" class="tv-sort" data-tv-sort="duration"><?php esc_html_e( 'Duration', 'wic-tp' ); ?></button></th>
							</tr></thead>
							<tbody data-tv-rows>
								<?php echo self::rows_html( $uid, $d, array( 'completed', 'in_progress', 'not_started' ) ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped while building. ?>
							</tbody>
							<?php if ( $d === $last && wic_setting( 'tv_confirm_on' ) ) : ?>
								<tbody class="tv-confirm-body">
									<?php echo self::confirm_row( $sum, $confirm, $d ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped while building. ?>
								</tbody>
							<?php endif; ?>
						</table>
					</div>
				</div>
			</section>
		<?php endforeach; ?>

		<div class="tv-modal" id="tv-modal" hidden data-tv-modal>
			<div class="tv-modal__backdrop" data-tv-close></div>
			<div class="tv-modal__dialog" tabindex="-1" role="dialog" aria-modal="true" aria-labelledby="tv-modal-title">
				<header class="tv-modal__head">
					<p class="tv-modal__kicker"><span data-tv-module></span> <span class="tv-modal-counter" id="tv-modal-counter" data-tv-counter></span></p>
					<h2 class="tv-modal__title" id="tv-modal-title" data-tv-title></h2>
					<button type="button" class="tv-modal__close" data-tv-close aria-label="<?php esc_attr_e( 'Close video', 'wic-tp' ); ?>">&times;</button>
				</header>
				<div class="tv-stage" data-tv-stage>
					<div class="tv-player" id="tv-player"></div>
					<button type="button" class="tv-poster" data-tv-poster aria-label="<?php esc_attr_e( 'Play video', 'wic-tp' ); ?>">
						<img alt="" data-tv-poster-img>
						<span class="tv-poster__play" aria-hidden="true"></span>
					</button>
					<div class="tv-toast" role="status" aria-live="polite" data-tv-toast hidden></div>
				</div>
				<footer class="tv-controls">
					<button type="button" class="tv-ctl" data-tv-prev aria-label="<?php esc_attr_e( 'Previous video', 'wic-tp' ); ?>"><svg viewBox="0 0 24 24" width="20" height="20" aria-hidden="true" focusable="false"><path d="M15 5l-7 7 7 7" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg></button>
					<button type="button" class="tv-ctl tv-ctl--play" data-tv-play aria-label="<?php esc_attr_e( 'Play', 'wic-tp' ); ?>" data-label-play="<?php esc_attr_e( 'Play', 'wic-tp' ); ?>" data-label-pause="<?php esc_attr_e( 'Pause', 'wic-tp' ); ?>"><svg viewBox="0 0 24 24" width="20" height="20" aria-hidden="true" focusable="false"><path class="i-play" d="M8 5l11 7-11 7z" fill="currentColor"/><path class="i-pause" d="M7 5h4v14H7zM13 5h4v14h-4z" fill="currentColor"/></svg></button>
					<span class="tv-time" data-tv-time aria-live="off">0:00 / 0:00</span>
					<span class="tv-grow"></span>
					<button type="button" class="tv-ctl tv-ctl--text" data-tv-restart><?php esc_html_e( 'Restart', 'wic-tp' ); ?></button>
					<button type="button" class="tv-ctl" data-tv-fs aria-label="<?php esc_attr_e( 'Full screen', 'wic-tp' ); ?>"><svg viewBox="0 0 24 24" width="20" height="20" aria-hidden="true" focusable="false"><path class="i-expand" d="M4 9V4h5M20 9V4h-5M4 15v5h5M20 15v5h-5" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"/><path class="i-compress" d="M9 4v5H4M15 4v5h5M9 20v-5H4M15 20v-5h5" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></button>
					<button type="button" class="tv-ctl" data-tv-next aria-label="<?php esc_attr_e( 'Next video', 'wic-tp' ); ?>"><svg viewBox="0 0 24 24" width="20" height="20" aria-hidden="true" focusable="false"><path d="M9 5l7 7-7 7" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg></button>
				</footer>
			</div>
		</div>
		<div class="screen-reader-text" role="status" aria-live="polite" data-tv-live></div>
		<?php
	}

	private static function badge( $status ) {
		$map = array(
			'completed'   => array( 'complete', __( 'Completed', 'wic-tp' ) ),
			'in_progress' => array( 'in_progress', __( 'In progress', 'wic-tp' ) ),
			'not_started' => array( 'not_started', __( 'Not started', 'wic-tp' ) ),
		);
		$b = isset( $map[ $status ] ) ? $map[ $status ] : $map['not_started'];
		return '<span class="wic-badge wic-badge--' . esc_attr( $b[0] ) . ' tv-badge" data-tv-badge>' . esc_html( $b[1] ) . '</span>';
	}

	public static function rows_html( $uid, $day, $statuses ) {
		$cat  = self::catalogue();
		$prog = self::progress( $uid );
		$html = '';
		foreach ( isset( $cat[ $day ] ) ? $cat[ $day ] : array() as $i => $v ) {
			$st = self::status_of( $prog, $v['id'] );
			if ( ! in_array( $st, $statuses, true ) ) {
				continue;
			}
			$pos   = 'completed' === $st ? 0 : ( isset( $prog[ $v['id'] ] ) ? (int) $prog[ $v['id'] ]->position : 0 );
			$label = sprintf( /* translators: 1: module number, 2: title */ __( 'Play %1$s %2$s', 'wic-tp' ), $v['module'], $v['title'] );
			$html .= sprintf(
				'<tr class="tv-row" tabindex="0" data-vid="%1$d" data-yt="%2$s" data-file="%13$s" data-title="%3$s" data-module="%4$s" data-status="%5$s" data-position="%6$d" data-duration="%7$d" data-order="%8$d" aria-label="%9$s">'
				. '<td class="tv-cell-thumb"><button type="button" class="tv-thumb" tabindex="-1" aria-label="%9$s">%10$s<span class="tv-thumb__play" aria-hidden="true"></span></button></td>'
				. '<td>%11$s</td><td class="tv-cell-module">%4$s</td><td class="tv-cell-title" data-module="%4$s">%3$s</td><td class="tv-cell-dur">%12$s</td></tr>',
				$v['id'],
				esc_attr( $v['yt'] ),
				esc_attr( $v['title'] ),
				esc_attr( $v['module'] ),
				esc_attr( $st ),
				$pos,
				$v['duration'],
				$i,
				esc_attr( $label ),
				$v['thumb'] ? '<img src="' . esc_url( $v['thumb'] ) . '" alt="" width="120" height="67" loading="lazy">' : '<span class="tv-thumb__ph" aria-hidden="true"></span>',
				self::badge( $st ),
				$v['duration'] ? esc_html( self::clock( $v['duration'], true ) ) : '&mdash;',
				esc_url( $v['file'] )
			);
		}
		if ( '' === $html ) {
			$html = '<tr class="tv-empty"><td colspan="5">' . esc_html__( 'No videos match these filters.', 'wic-tp' ) . '</td></tr>';
		}
		return $html;
	}

	private static function confirm_row( $sum, $confirm, $day ) {
		$n      = isset( $sum['days'][ $day ] ) ? $sum['days'][ $day ]['total'] + 1 : 1;
		$module = $day . '.' . $n;
		$locked = ! $sum['all'];
		$url    = wic_portal_url( 'videos_confirm' );
		$tip    = __( 'Complete all training videos to unlock', 'wic-tp' );
		if ( $confirm ) {
			/* translators: %s: date */
			$state = '<span class="wic-badge wic-badge--complete">' . esc_html( sprintf( __( 'Submitted %s', 'wic-tp' ), wic_format_date( $confirm->created_at ) ) ) . '</span>';
		} elseif ( $locked ) {
			$state = '<span class="wic-badge wic-badge--not_started">' . esc_html__( 'Locked', 'wic-tp' ) . '</span>';
		} else {
			$state = '<span class="wic-badge wic-badge--in_progress">' . esc_html__( 'Ready', 'wic-tp' ) . '</span>';
		}
		return sprintf(
			'<tr class="tv-row tv-row--confirm%1$s" data-confirm-url="%2$s" title="%3$s" data-tv-confirm>'
			. '<td class="tv-cell-thumb"><span class="tv-confirm-ico" aria-hidden="true">%4$s</span></td><td data-tv-confirm-state>%5$s</td><td>%6$s</td>'
			. '<td colspan="2"><a class="tv-confirm-link" href="%2$s" %7$s>%8$s</a> <span class="tv-confirm-tip" data-tv-confirm-tip %9$s>%3$s</span></td></tr>',
			$locked ? ' is-locked' : '',
			esc_url( $url ),
			esc_attr( $locked ? $tip : '' ),
			$locked ? '&#128274;' : '&#9998;',
			$state,
			esc_html( $module ),
			$locked ? 'aria-disabled="true" tabindex="-1"' : '',
			esc_html__( 'Training Confirmation', 'wic-tp' ),
			$locked ? '' : 'hidden'
		);
	}

	/* ------------------------------------------------------- confirmation */

	/** The form page checks completion itself, so a direct link cannot open it early. */
	public static function view_confirm( $uid ) {
		$sum     = self::summary( $uid );
		$confirm = self::confirmation( $uid );
		$user    = get_userdata( $uid );
		?>
		<p><a href="<?php echo esc_url( wic_portal_url( 'videos' ) ); ?>">&larr; <?php esc_html_e( 'Back to training videos', 'wic-tp' ); ?></a></p>
		<h2 class="wic-h"><?php esc_html_e( 'Training Confirmation', 'wic-tp' ); ?></h2>
		<?php if ( ! wic_setting( 'tv_confirm_on' ) ) : ?>
			<div class="wic-empty"><p><?php esc_html_e( 'The Training Confirmation form is not in use.', 'wic-tp' ); ?></p></div>
			<?php
			return;
		endif;
		if ( $confirm ) :
			?>
			<div class="wic-notice wic-notice--ok"><p><?php echo esc_html( sprintf( /* translators: %s: date */ __( 'You submitted your Training Confirmation on %s. Thank you.', 'wic-tp' ), wic_format_date( $confirm->created_at ) ) ); ?></p></div>
			<dl class="wic-dl">
				<dt><?php esc_html_e( 'Name', 'wic-tp' ); ?></dt><dd><?php echo esc_html( $confirm->full_name ); ?></dd>
				<dt><?php esc_html_e( 'Email', 'wic-tp' ); ?></dt><dd><?php echo esc_html( $confirm->email ); ?></dd>
				<dt><?php esc_html_e( 'Date', 'wic-tp' ); ?></dt><dd><?php echo esc_html( mysql2date( get_option( 'date_format' ), $confirm->confirm_date ) ); ?></dd>
			</dl>
			<?php
			return;
		endif;
		if ( ! $sum['all'] ) :
			?>
			<div class="wic-notice wic-notice--warn"><p><?php echo esc_html( sprintf( /* translators: 1: done, 2: total */ __( 'Complete all training videos to unlock this form. You have completed %1$d of %2$d.', 'wic-tp' ), $sum['done'], $sum['total'] ) ); ?></p></div>
			<?php
			return;
		endif;
		?>
		<p class="wic-help"><?php esc_html_e( 'You have completed every training video. Confirm your training below.', 'wic-tp' ); ?></p>
		<form class="wic-form wic-form--wide" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="wic_tv_confirm">
			<?php wp_nonce_field( 'wic_tv_confirm' ); ?>
			<p class="wic-field"><label for="tv-c-email"><?php esc_html_e( 'Email', 'wic-tp' ); ?> <span aria-hidden="true">*</span></label>
				<input type="email" id="tv-c-email" name="email" required autocomplete="email" value="<?php echo esc_attr( $user->user_email ); ?>"></p>
			<p class="wic-field"><label for="tv-c-name"><?php esc_html_e( 'Name', 'wic-tp' ); ?> <span aria-hidden="true">*</span></label>
				<input type="text" id="tv-c-name" name="full_name" required autocomplete="name" value="<?php echo esc_attr( trim( $user->first_name . ' ' . $user->last_name ) ? trim( $user->first_name . ' ' . $user->last_name ) : $user->display_name ); ?>"></p>
			<p class="wic-field"><label for="tv-c-date"><?php esc_html_e( 'Date', 'wic-tp' ); ?> <span aria-hidden="true">*</span></label>
				<input type="date" id="tv-c-date" name="confirm_date" required value="<?php echo esc_attr( current_time( 'Y-m-d' ) ); ?>"></p>
			<p class="wic-field"><label for="tv-c-q1"><?php echo esc_html( wic_setting( 'tv_confirm_q1' ) ); ?></label>
				<textarea id="tv-c-q1" name="answer_1" rows="3"></textarea></p>
			<p class="wic-field"><label for="tv-c-q2"><?php echo esc_html( wic_setting( 'tv_confirm_q2' ) ); ?></label>
				<textarea id="tv-c-q2" name="answer_2" rows="3"></textarea></p>
			<p><button type="submit" class="wic-btn wic-btn--primary"><?php esc_html_e( 'Submit confirmation', 'wic-tp' ); ?></button></p>
		</form>
		<?php
	}

	public static function handle_confirm() {
		global $wpdb;
		check_admin_referer( 'wic_tv_confirm' );
		$uid = get_current_user_id();
		if ( ! $uid || ! user_can( $uid, 'wic_learn' ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'wic-tp' ) );
		}
		// The same check as the page: an incomplete set of videos cannot be confirmed.
		if ( ! self::summary( $uid )['all'] || ! wic_setting( 'tv_confirm_on' ) ) {
			WIC_Portal::back( 'videos_confirm', 'err_tv_locked' );
		}
		if ( self::confirmation( $uid ) ) {
			WIC_Portal::back( 'videos_confirm', 'tv_already' );
		}
		$email = sanitize_email( wp_unslash( isset( $_POST['email'] ) ? $_POST['email'] : '' ) );
		$name  = sanitize_text_field( wp_unslash( isset( $_POST['full_name'] ) ? $_POST['full_name'] : '' ) );
		$date  = sanitize_text_field( wp_unslash( isset( $_POST['confirm_date'] ) ? $_POST['confirm_date'] : '' ) );
		if ( ! is_email( $email ) || '' === $name || ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
			WIC_Portal::back( 'videos_confirm', 'err_tv_invalid' );
		}
		$wpdb->insert(
			wic_table( 'video_confirm' ),
			array(
				'user_id'      => $uid,
				'email'        => $email,
				'full_name'    => $name,
				'confirm_date' => $date,
				'answer_1'     => sanitize_textarea_field( wp_unslash( isset( $_POST['answer_1'] ) ? $_POST['answer_1'] : '' ) ),
				'answer_2'     => sanitize_textarea_field( wp_unslash( isset( $_POST['answer_2'] ) ? $_POST['answer_2'] : '' ) ),
				'created_at'   => wic_now(),
			)
		);
		wic_audit( 'video_confirmation', 'user', $uid );
		$sup = wic_reports_to( $uid );
		if ( $sup ) {
			/* translators: %s: person's name */
			WIC_Notify::event( $sup, 'videos_confirmed', $uid, sprintf( __( '%s has completed the training videos and submitted the Training Confirmation.', 'wic-tp' ), $name ) );
		}
		WIC_Portal::back( 'videos_confirm', 'tv_saved' );
	}

	/* --------------------------------------------------------------- team */

	private static function team_rows( $viewer ) {
		$cat  = self::catalogue();
		$rows = array();
		foreach ( wic_scope_user_ids( $viewer ) as $id ) {
			if ( (int) $id === (int) $viewer && ! user_can( $viewer, 'wic_view_all' ) ) {
				continue;
			}
			$u = get_userdata( $id );
			if ( ! $u || ! user_can( $u, 'wic_learn' ) || 'active' !== wic_user_status( $id ) ) {
				continue; // Pending and closed accounts are not watching.
			}
			$sum  = self::summary( $id );
			$conf = self::confirmation( $id );
			global $wpdb;
			$last   = $wpdb->get_var( $wpdb->prepare( 'SELECT MAX(updated_at) FROM ' . wic_table( 'video_progress' ) . ' WHERE user_id = %d', $id ) );
			$rows[] = array(
				'user'    => $u,
				'sum'     => $sum,
				'confirm' => $conf,
				'last'    => $last,
				'clinic'  => wic_user_clinic_name( $id ),
			);
		}
		usort(
			$rows,
			function ( $a, $b ) {
				return $a['sum']['done'] - $b['sum']['done'] ?: strcasecmp( $a['user']->display_name, $b['user']->display_name );
			}
		);
		return array( $cat, $rows );
	}

	public static function view_team( $uid ) {
		list( $cat, $rows ) = self::team_rows( $uid );
		?>
		<h2 class="wic-h"><?php esc_html_e( 'Training video progress', 'wic-tp' ); ?></h2>
		<p class="wic-help"><?php esc_html_e( 'Who has watched which day, and who has sent the Training Confirmation. Fewest videos complete first.', 'wic-tp' ); ?></p>
		<?php if ( ! $cat || ! $rows ) : ?>
			<div class="wic-empty"><p><?php echo $cat ? esc_html__( 'Nobody in your team yet.', 'wic-tp' ) : esc_html__( 'No training videos have been published yet.', 'wic-tp' ); ?></p></div>
			<?php
			return;
		endif;
		?>
		<p><a class="wic-btn wic-btn--small" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=wic_tv_export' ), 'wic_tv_export' ) ); ?>"><?php esc_html_e( 'Export CSV', 'wic-tp' ); ?></a></p>
		<div class="wic-table-wrap">
			<table class="wic-table">
				<thead><tr>
					<th scope="col"><?php esc_html_e( 'Person', 'wic-tp' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Clinic', 'wic-tp' ); ?></th>
					<?php foreach ( $cat as $d => $list ) : ?>
						<th scope="col"><?php echo esc_html( self::day_label( $d ) ); ?></th>
					<?php endforeach; ?>
					<th scope="col"><?php esc_html_e( 'Total', 'wic-tp' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Confirmation', 'wic-tp' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Last watched', 'wic-tp' ); ?></th>
				</tr></thead>
				<tbody>
				<?php foreach ( $rows as $r ) : ?>
					<?php $pct = $r['sum']['total'] ? round( 100 * $r['sum']['done'] / $r['sum']['total'] ) : 0; ?>
					<tr>
						<th scope="row"><?php echo esc_html( $r['user']->display_name ); ?></th>
						<td><?php echo esc_html( $r['clinic'] ); ?></td>
						<?php foreach ( $cat as $d => $list ) : ?>
							<td><?php echo esc_html( $r['sum']['days'][ $d ]['done'] . ' / ' . $r['sum']['days'][ $d ]['total'] ); ?></td>
						<?php endforeach; ?>
						<td><span class="wic-mini-bar" role="img" aria-label="<?php echo esc_attr( $pct . '%' ); ?>"><span style="width:<?php echo (int) $pct; ?>%"></span></span> <?php echo (int) $pct; ?>%</td>
						<td><?php echo $r['confirm'] ? esc_html( wic_format_date( $r['confirm']->created_at ) ) : ( $r['sum']['all'] ? esc_html__( 'Not sent yet', 'wic-tp' ) : '&mdash;' ); ?></td>
						<td><?php echo $r['last'] ? esc_html( wic_format_date( $r['last'], true ) ) : esc_html__( 'Not started', 'wic-tp' ); ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
		</div>
		<?php
	}

	public static function handle_export() {
		check_admin_referer( 'wic_tv_export' );
		$uid = get_current_user_id();
		if ( ! user_can( $uid, 'wic_view_team' ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'wic-tp' ) );
		}
		list( $cat, $rows ) = self::team_rows( $uid );
		$head = array( __( 'Name', 'wic-tp' ), __( 'Email', 'wic-tp' ), __( 'Clinic', 'wic-tp' ) );
		foreach ( $cat as $d => $list ) {
			$head[] = self::day_label( $d );
		}
		$head = array_merge( $head, array( __( 'Videos complete', 'wic-tp' ), __( 'Videos total', 'wic-tp' ), __( 'Confirmation submitted', 'wic-tp' ), __( 'Feedback 1', 'wic-tp' ), __( 'Feedback 2', 'wic-tp' ), __( 'Last watched', 'wic-tp' ) ) );
		$out  = array( $head );
		foreach ( $rows as $r ) {
			$line = array( $r['user']->display_name, $r['user']->user_email, $r['clinic'] );
			foreach ( $cat as $d => $list ) {
				$line[] = $r['sum']['days'][ $d ]['done'] . '/' . $r['sum']['days'][ $d ]['total'];
			}
			$line[] = $r['sum']['done'];
			$line[] = $r['sum']['total'];
			$line[] = $r['confirm'] ? $r['confirm']->created_at : '';
			$line[] = $r['confirm'] ? $r['confirm']->answer_1 : '';
			$line[] = $r['confirm'] ? $r['confirm']->answer_2 : '';
			$line[] = (string) $r['last'];
			$out[]  = $line;
		}
		wic_audit( 'export', 'video_progress', 0, array( 'rows' => count( $rows ) ) );
		wic_send_csv( 'training-video-progress-' . gmdate( 'Y-m-d' ) . '.csv', $out );
	}

	/* -------------------------------------------------------------- admin */

	public static function parse_youtube( $in ) {
		$in = trim( (string) $in );
		if ( preg_match( '~(?:v=|youtu\.be/|embed/|shorts/)([A-Za-z0-9_-]{11})~', $in, $m ) ) {
			return $m[1];
		}
		return preg_match( '~^[A-Za-z0-9_-]{11}$~', $in ) ? $in : '';
	}

	public static function parse_clock( $in ) {
		$parts = array_reverse( array_map( 'intval', explode( ':', trim( (string) $in ) ) ) );
		return ( isset( $parts[0] ) ? $parts[0] : 0 ) + 60 * ( isset( $parts[1] ) ? $parts[1] : 0 ) + 3600 * ( isset( $parts[2] ) ? $parts[2] : 0 );
	}

	public static function columns( $cols ) {
		$new = array();
		foreach ( $cols as $k => $label ) {
			if ( 'title' === $k ) {
				$new['wic_tv_module'] = __( 'Module', 'wic-tp' );
			}
			$new[ $k ] = $label;
			if ( 'title' === $k ) {
				$new['wic_tv_day']      = __( 'Day', 'wic-tp' );
				$new['wic_tv_duration'] = __( 'Duration', 'wic-tp' );
				$new['wic_tv_youtube']  = __( 'YouTube', 'wic-tp' );
			}
		}
		return $new;
	}

	public static function column( $col, $post_id ) {
		$v = self::video( $post_id );
		switch ( $col ) {
			case 'wic_tv_module':
				echo esc_html( $v['module'] );
				break;
			case 'wic_tv_day':
				echo esc_html( self::day_label( $v['day'] ) );
				break;
			case 'wic_tv_duration':
				echo esc_html( self::clock( $v['duration'], true ) );
				break;
			case 'wic_tv_youtube':
				if ( $v['yt'] ) {
					echo '<a href="' . esc_url( 'https://www.youtube.com/watch?v=' . $v['yt'] ) . '" target="_blank" rel="noopener">' . esc_html( $v['yt'] ) . '</a>';
				} else {
					echo $v['file'] ? esc_html__( 'Video file', 'wic-tp' ) : '&mdash;';
				}
				break;
		}
	}

	public static function import_notice() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || 'edit-' . self::CPT !== $screen->id || ! current_user_can( 'wic_manage_content' ) ) {
			return;
		}
		$report = get_transient( 'wic_tv_import_' . get_current_user_id() );
		if ( $report ) {
			delete_transient( 'wic_tv_import_' . get_current_user_id() );
			echo '<div class="notice notice-success"><p>' . esc_html( sprintf( /* translators: 1: added, 2: updated, 3: skipped */ __( 'Video list imported: %1$d added, %2$d updated, %3$d skipped.', 'wic-tp' ), $report['added'], $report['updated'], count( $report['skipped'] ) ) ) . '</p>';
			if ( $report['skipped'] ) {
				echo '<ul style="list-style:disc;margin-left:1.5em">';
				foreach ( $report['skipped'] as $line ) {
					echo '<li>' . esc_html( $line ) . '</li>';
				}
				echo '</ul>';
			}
			echo '</div>';
		}
		$url = wp_nonce_url( admin_url( 'admin-post.php?action=wic_tv_import' ), 'wic_tv_import' );
		?>
		<div class="notice notice-info">
			<p><strong><?php esc_html_e( 'Import a video list (CSV)', 'wic-tp' ); ?></strong> &mdash; <?php esc_html_e( 'Columns: Section, Title, YouTube ID, Watch URL (a YouTube link or an MP4 file). Optional: Module, Duration (hh:mm:ss). "Day 1", "Day 2" and so on become days; any other section name (for example "Additional Education") becomes an optional section that does not count towards the Training Confirmation. Videos already on the list are matched by YouTube ID or file URL and updated, never duplicated, and progress is kept.', 'wic-tp' ); ?></p>
			<form method="post" enctype="multipart/form-data" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin:0 0 .75em">
				<input type="hidden" name="action" value="wic_tv_import_csv">
				<?php wp_nonce_field( 'wic_tv_import_csv' ); ?>
				<input type="file" name="csv" accept=".csv,text/csv" required>
				<button type="submit" class="button button-primary"><?php esc_html_e( 'Import CSV', 'wic-tp' ); ?></button>
				<a class="button" href="<?php echo esc_url( $url ); ?>"><?php esc_html_e( 'Or load the built-in Delaware list', 'wic-tp' ); ?></a>
			</form>
		</div>
		<?php
	}

	/** Upload handler for the CSV import. */
	public static function handle_import_csv() {
		check_admin_referer( 'wic_tv_import_csv' );
		if ( ! current_user_can( 'wic_manage_content' ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'wic-tp' ) );
		}
		$tmp = isset( $_FILES['csv']['tmp_name'] ) ? $_FILES['csv']['tmp_name'] : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- a temp path, checked by is_uploaded_file.
		if ( ! $tmp || ! is_uploaded_file( $tmp ) || filesize( $tmp ) > 2 * MB_IN_BYTES ) {
			wp_die( esc_html__( 'Please choose a CSV file under 2 MB.', 'wic-tp' ) );
		}
		$report = self::import_csv( file_get_contents( $tmp ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		wic_audit( 'video_list_import', 'video', 0, array( 'added' => $report['added'], 'updated' => $report['updated'] ) );
		set_transient( 'wic_tv_import_' . get_current_user_id(), $report, 300 );
		wp_safe_redirect( admin_url( 'edit.php?post_type=' . self::CPT ) );
		exit;
	}

	/**
	 * Import rows from CSV text. Row order becomes display order. A video keeps its module
	 * number when it already has one; a new one gets "section.position".
	 */
	public static function import_csv( $text ) {
		$text   = preg_replace( '/^\xEF\xBB\xBF/', '', (string) $text );
		$lines  = preg_split( '/\r\n|\n|\r/', trim( $text ) );
		$report = array( 'added' => 0, 'updated' => 0, 'skipped' => array() );
		if ( count( $lines ) < 2 ) {
			$report['skipped'][] = __( 'The file has no rows.', 'wic-tp' );
			return $report;
		}
		$head = array_map(
			function ( $h ) {
				return strtolower( trim( preg_replace( '/[^a-z0-9]+/i', ' ', $h ) ) );
			},
			str_getcsv( array_shift( $lines ), ',', '"', '\\' )
		);
		$col  = function ( $row, $names ) use ( $head ) {
			foreach ( (array) $names as $n ) {
				$i = array_search( $n, $head, true );
				if ( false !== $i && isset( $row[ $i ] ) ) {
					return trim( $row[ $i ] );
				}
			}
			return '';
		};

		// Existing videos by YouTube ID and by file URL, so a re-import updates instead of duplicating.
		$by_key = array();
		foreach ( get_posts( array( 'post_type' => self::CPT, 'post_status' => array( 'publish', 'draft', 'pending', 'private' ), 'posts_per_page' => -1 ) ) as $p ) {
			$k = (string) get_post_meta( $p->ID, '_wic_tv_youtube', true );
			$f = (string) get_post_meta( $p->ID, '_wic_tv_file', true );
			if ( $k ) {
				$by_key[ 'yt:' . $k ] = $p->ID;
			}
			if ( $f ) {
				$by_key[ 'file:' . $f ] = $p->ID;
			}
		}

		// Named sections are numbered after the highest "Day N".
		$rows = array();
		$next = 0;
		foreach ( $lines as $n => $line ) {
			if ( '' === trim( $line ) ) {
				continue;
			}
			$row    = str_getcsv( $line, ',', '"', '\\' );
			$rows[] = array( $n + 2, $row );
			if ( preg_match( '/^day\s*(\d+)$/i', $col( $row, 'section' ), $m ) ) {
				$next = max( $next, (int) $m[1] );
			}
		}

		$sections = self::sections();
		$named    = array();
		$pos      = array();
		$order    = 0;
		foreach ( $rows as $r ) {
			list( $line_no, $row ) = $r;
			$sec   = $col( $row, 'section' );
			$title = sanitize_text_field( $col( $row, 'title' ) );
			$watch = $col( $row, array( 'watch url', 'url', 'video url' ) );
			$yt    = self::parse_youtube( $col( $row, array( 'youtube id', 'youtube' ) ) );
			if ( ! $yt ) {
				$yt = self::parse_youtube( $watch . ' ' . $col( $row, 'embed url' ) );
			}
			$file = ( ! $yt && preg_match( '~^https?://\S+\.(mp4|m4v|webm|mov)(\?\S*)?$~i', $watch ) ) ? esc_url_raw( $watch ) : '';
			if ( '' === $title ) {
				/* translators: %d: CSV line number */
				$report['skipped'][] = sprintf( __( 'Line %d: no title.', 'wic-tp' ), $line_no );
				continue;
			}
			if ( ! $yt && ! $file ) {
				/* translators: 1: CSV line number, 2: title */
				$report['skipped'][] = sprintf( __( 'Line %1$d: "%2$s" has no YouTube ID or video file, so it was not imported. (The Training Confirmation row is added automatically.)', 'wic-tp' ), $line_no, $title );
				continue;
			}
			if ( preg_match( '/^day\s*(\d+)$/i', $sec, $m ) ) {
				$day = max( 1, (int) $m[1] );
			} else {
				$label = sanitize_text_field( '' !== $sec ? $sec : __( 'More videos', 'wic-tp' ) );
				if ( ! isset( $named[ $label ] ) ) {
					$found = 0;
					foreach ( $sections as $num => $cfg ) {
						if ( isset( $cfg['label'] ) && $cfg['label'] === $label ) {
							$found = (int) $num;
						}
					}
					$named[ $label ]              = $found ? $found : ++$next;
					$sections[ $named[ $label ] ] = array( 'label' => $label, 'optional' => true );
				}
				$day = $named[ $label ];
			}
			$pos[ $day ] = isset( $pos[ $day ] ) ? $pos[ $day ] + 1 : 1;
			++$order;
			$key = $yt ? 'yt:' . $yt : 'file:' . $file;
			$id  = isset( $by_key[ $key ] ) ? $by_key[ $key ] : 0;
			if ( $id ) {
				wp_update_post( array( 'ID' => $id, 'post_title' => $title, 'menu_order' => $order ) );
				++$report['updated'];
			} else {
				$id = wp_insert_post( array( 'post_type' => self::CPT, 'post_status' => 'publish', 'post_title' => $title, 'menu_order' => $order ) );
				if ( ! $id || is_wp_error( $id ) ) {
					continue;
				}
				$by_key[ $key ] = $id;
				++$report['added'];
			}
			update_post_meta( $id, '_wic_tv_day', $day );
			update_post_meta( $id, '_wic_tv_youtube', $yt );
			update_post_meta( $id, '_wic_tv_file', $file );
			$module = sanitize_text_field( $col( $row, 'module' ) );
			if ( '' !== $module || '' === (string) get_post_meta( $id, '_wic_tv_module', true ) ) {
				update_post_meta( $id, '_wic_tv_module', '' !== $module ? $module : $day . '.' . $pos[ $day ] );
			}
			$dur = self::parse_clock( $col( $row, array( 'duration', 'length' ) ) );
			if ( $dur ) {
				update_post_meta( $id, '_wic_tv_duration', $dur );
			}
		}
		update_option( 'wic_tv_sections', $sections, false );
		return $report;
	}

	public static function handle_import() {
		check_admin_referer( 'wic_tv_import' );
		if ( ! current_user_can( 'wic_manage_content' ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'wic-tp' ) );
		}
		$n = self::seed();
		wp_safe_redirect( add_query_arg( 'wic_tv_added', $n, admin_url( 'edit.php?post_type=' . self::CPT ) ) );
		exit;
	}

	/** Seed the list once on a new site so the page works straight away. */
	public static function maybe_seed() {
		if ( get_option( 'wic_tv_seeded' ) ) {
			return;
		}
		update_option( 'wic_tv_seeded', 1, false );
		self::seed();
	}

	/** The Delaware WIC list from the spec. Returns the number of videos added. */
	public static function seed() {
		$list  = array(
			1 => array(
				array( '1.1', 'What is WIC', '00:45:11', '80P_fiLZP4Y' ),
				array( '1.2', 'WIC Until 5', '00:04:15', 'ahzYQS-rbOQ' ),
				array( '1.3', 'Referrals / 211', '00:07:58', 'i0SqOVaAJzQ' ),
				array( '1.4', 'Referrals / Food Assistance', '00:02:05', 'VYVsiE9-kI0' ),
				array( '1.5', 'Peer Counselor Program', '00:05:07', 'VdHgiRqqDVI' ),
				array( '1.6', 'WIC Food Packages', '00:02:01', 'oS4Da84Y9OQ' ),
				array( '1.7', 'WIC Clinics / Demographics', '00:04:38', 'kp7FrFkiL0s' ),
				array( '1.8', 'Delaware WIC App', '00:01:53', 'OVdO3gdRIRE' ),
				array( '1.9', 'Organizational Charts', '00:06:26', '9xek93lV5mo' ),
				array( '1.10', 'Vendor Unit', '00:00:47', 'X_V6kAtj4O0' ),
				array( '1.11', 'WIC Rights & Responsibilities', '00:04:01', 'Ay_Czuy5U9U' ),
				array( '1.12', 'Prescription Form', '00:04:56', 'IPMXz7DKf8o' ),
				array( '1.13', 'Grocery Store Field Trip', '00:01:44', 'bCTkOEQWd5o' ),
				array( '1.14', '5th Week In-Service Days', '00:02:02', 'X9_okDfKsiY' ),
				array( '1.15', 'In-Service Schedule', '00:01:21', 'XKST_-yNUDw' ),
				array( '1.16', 'Dress Code', '00:03:15', 'H3lPby8tkYc' ),
				array( '1.17', 'Authorized Food List', '00:27:44', '8J1Xy5Up6x4' ),
				array( '1.18', 'WIC Enrollment and Income Eligibility', '00:02:43', 'SHZkXYLo52k' ),
				array( '1.19', 'eWIC', '00:07:37', 'laWCDpgz7sY' ),
				array( '1.20', 'Health Benefits of WIC Participation', '00:01:13', 'oUHy0-p1-hk' ),
				array( '1.21', 'Appointment Resources', '00:02:29', 'BoVUNkYgG-A' ),
				array( '1.22', 'Client Portal', '00:07:47', 'p42Q-iYMEcg' ),
				array( '1.23', 'Types of WIC Appointments & Definitions / Shorthand', '00:10:19', '7NAmPnp0cLk' ),
				array( '1.24', 'Farmers Market', '00:10:05', 'tvDxyitkdKU' ),
				array( '1.25', 'WIC Grocery Stores', '00:02:02', '9SWsr8cUtJ4' ),
				array( '1.26', 'Civil Rights & Nondiscrimination Statement', '00:25:55', 'XDdT3629XlQ' ),
				array( '1.27', 'Complaint Form / Process', '00:06:23', '9wwfb-Ts5ck' ),
				array( '1.28', 'I Speak Statement Cards', '00:01:12', 'apHIpyhBL8o' ),
				array( '1.29', 'Conflict of Interest / Confidentiality', '00:00:29', '2hPxvHh61P4' ),
				array( '1.30', 'Basic Formula Guide for SSTs and Nutritionists', '00:03:54', 'U0Kd4XCUXTk' ),
				array( '1.31', 'Education Modules with Farmers Market Example', '00:11:43', 'XR5gv_9FtuQ' ),
			),
			2 => array(
				array( '2.1', 'Formula Guide', '00:14:18', 'DxY9dhe-GbU' ),
				array( '2.2', 'CAP Formulas', '00:27:30', 's4gnQsK0QFo' ),
				array( '2.3', 'Risk Manual', '00:07:04', '2Qyka-vKgg0' ),
				array( '2.4', 'Implications', '00:01:20', 'hYknhyXWptI' ),
				array( '2.5', 'High Risk', '00:01:08', 'LLRcJpQUjfE' ),
				array( '2.6', 'Care Plan Example', '00:02:26', '2edgtTCCDY8' ),
				array( '2.7', 'State and Federal Monitoring', '00:04:46', 'KRK3PSO7Lx8' ),
				array( '2.8', 'Infant Feeding for Nutritionists', '00:25:53', '1wzFXvTclDU' ),
				array( '2.9', 'Baby Behavior', '00:19:00', 'rsLu0dyay3w' ),
				array( '2.10', 'Picky Eating', '00:30:26', 'Wr1Kj1NPJqo' ),
				array( '2.11', 'VENA Overview and Motivational Interviewing', '00:36:26', 'mD2U6weUe8o' ),
				array( '2.12', 'WIC Counseling Observations and Opportunities', '00:24:07', 'T3DoAZQevik' ),
				array( '2.13', 'VENA in a Nutshell', '00:04:35', 'EU6LO8AIG4k' ),
				array( '2.14', 'Anthropometrics', '00:16:42', 'QkG-Xy5q6Fo' ),
				array( '2.15', 'Growth Chart Interpretation', '00:22:58', 'wxD8yQn8yso' ),
				array( '2.16', 'Lead Education', '00:09:51', 'LsH6fgkH8Uo' ),
				array( '2.17', 'Exit Counseling', '00:07:31', '3s8n42GtXic' ),
				array( '2.18', 'Drugs and Alcohol Education', '00:07:44', 'Gzr_kHmB9Qk' ),
			),
		);
		global $wpdb;
		$have  = $wpdb->get_col( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->postmeta} pm JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE pm.meta_key = %s AND p.post_type = %s AND p.post_status <> 'trash'", '_wic_tv_youtube', self::CPT ) );
		$added = 0;
		$order = 0;
		foreach ( $list as $day => $videos ) {
			foreach ( $videos as $v ) {
				++$order;
				if ( in_array( $v[3], $have, true ) ) {
					continue;
				}
				$id = wp_insert_post(
					array(
						'post_type'   => self::CPT,
						'post_status' => 'publish',
						'post_title'  => $v[1],
						'menu_order'  => $order,
					)
				);
				if ( $id && ! is_wp_error( $id ) ) {
					update_post_meta( $id, '_wic_tv_day', $day );
					update_post_meta( $id, '_wic_tv_module', $v[0] );
					update_post_meta( $id, '_wic_tv_youtube', $v[3] );
					update_post_meta( $id, '_wic_tv_duration', self::parse_clock( $v[2] ) );
					++$added;
				}
			}
		}
		return $added;
	}
}

add_action( 'wic_init', array( 'WIC_Training_Videos', 'init' ) );
