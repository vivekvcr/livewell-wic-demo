<?php
/**
 * Refresher clips (Product Definition, section 08): sixty to ninety seconds on one task,
 * next to the full courses.
 *
 * For the staff member who already did the training and needs reminding of one step. A
 * clip is its own small record — one task, one short video, linked to the course and the
 * slide that teaches it in full — and the library is browsable and searchable on its own,
 * not only inside a refresher round. Watching is recorded per person (one row per watch).
 *
 * Authors are warned, not blocked, when a clip is outside 60–90 seconds: the length is
 * the point of the format, but a 95-second clip is still better than none.
 */

defined( 'ABSPATH' ) || exit;

add_filter(
	'wic_table_sql',
	function ( $sql, $c ) {
		$sql[] = 'CREATE TABLE ' . wic_table( 'clip_views' ) . " (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  user_id bigint(20) unsigned NOT NULL,
  clip_id bigint(20) unsigned NOT NULL,
  how varchar(20) NOT NULL DEFAULT 'ended',
  watched_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY user_clip (user_id,clip_id),
  KEY clip_id (clip_id)
) $c;";
		return $sql;
	},
	10,
	2
);

add_action( 'wic_init', array( 'WIC_Clips', 'init' ) );

class WIC_Clips {

	const CPT = 'wic_clip';
	const MIN = 60;
	const MAX = 90;

	public static function init() {
		add_action( 'init', array( __CLASS__, 'register' ) );
		add_action( 'admin_notices', array( __CLASS__, 'length_notice' ) );
		add_filter( 'manage_' . self::CPT . '_posts_columns', array( __CLASS__, 'columns' ) );
		add_action( 'manage_' . self::CPT . '_posts_custom_column', array( __CLASS__, 'column' ), 10, 2 );
		add_filter( 'wic_portal_views', array( __CLASS__, 'views' ) );
		add_filter( 'wic_portal_icon', array( __CLASS__, 'icon' ), 10, 2 );
		add_filter( 'wic_flash_messages', array( __CLASS__, 'messages' ) );
		add_action( 'admin_post_wic_clip_watched', array( __CLASS__, 'handle_watched' ) );
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
	}

	public static function register() {
		WIC_E::register_type( self::CPT, __( 'Refresher clips', 'wic-tp' ), __( 'Refresher clip', 'wic-tp' ) );
	}

	/* ------------------------------------------------------------------ */
	/* Data                                                               */
	/* ------------------------------------------------------------------ */

	public static function clip( $post ) {
		$post = get_post( $post );
		$id   = (int) $post->ID;
		return array(
			'id'      => $id,
			'title'   => $post->post_title,
			'task'    => (string) get_post_meta( $id, '_wic_clip_task', true ),
			'text'    => $post->post_content,
			'url'     => (string) get_post_meta( $id, '_wic_clip_url', true ),
			'captions' => (string) get_post_meta( $id, '_wic_clip_captions', true ),
			'seconds' => (int) get_post_meta( $id, '_wic_clip_seconds', true ),
			'course'  => (int) get_post_meta( $id, '_wic_clip_course', true ),
			'slide'   => (int) get_post_meta( $id, '_wic_clip_slide', true ),
		);
	}

	/** Published clips, optionally for one course and/or matching a search. */
	public static function all( $course = 0, $q = '' ) {
		$args = array(
			'post_type'      => self::CPT,
			'post_status'    => 'publish',
			'posts_per_page' => -1,
			'orderby'        => 'title',
			'order'          => 'ASC',
		);
		if ( $course ) {
			$args['meta_key']   = '_wic_clip_course';
			$args['meta_value'] = (int) $course;
		}
		$clips = array_map( array( __CLASS__, 'clip' ), get_posts( $args ) );
		if ( '' !== $q ) {
			$needle = wic_fold( $q );
			$clips  = array_values(
				array_filter(
					$clips,
					function ( $c ) use ( $needle ) {
						$hay = wic_fold( $c['title'] . ' ' . $c['task'] . ' ' . $c['text'] . ' ' . ( $c['course'] ? get_the_title( $c['course'] ) : '' ) . ' ' . ( $c['slide'] ? get_the_title( $c['slide'] ) : '' ) );
						return false !== strpos( $hay, $needle );
					}
				)
			);
		}
		return $clips;
	}

	/** Clips linked to a course, in the url/title shape refresher rounds use. */
	public static function for_course( $course_id ) {
		return array_map(
			function ( $c ) {
				return array( 'url' => $c['url'], 'title' => $c['title'], 'clip_id' => $c['id'] );
			},
			array_filter(
				self::all( $course_id ),
				function ( $c ) {
					return '' !== $c['url'];
				}
			)
		);
	}

	/** Is the length outside the format? Returns a warning or ''. */
	public static function length_warning( $seconds ) {
		$seconds = (int) $seconds;
		if ( ! $seconds ) {
			return __( 'Length not set. Refresher clips should run 60 to 90 seconds.', 'wic-tp' );
		}
		if ( $seconds < self::MIN || $seconds > self::MAX ) {
			/* translators: %d: seconds */
			return sprintf( __( 'This clip runs %d seconds. Refresher clips should run 60 to 90 seconds on one task.', 'wic-tp' ), $seconds );
		}
		return '';
	}

	/** clip_id => last watched (GMT) for one person. */
	public static function watched( $user_id ) {
		global $wpdb;
		$out = array();
		foreach ( $wpdb->get_results( $wpdb->prepare( 'SELECT clip_id, MAX(watched_at) AS at FROM ' . wic_table( 'clip_views' ) . ' WHERE user_id = %d GROUP BY clip_id', $user_id ) ) as $r ) {
			$out[ (int) $r->clip_id ] = $r->at;
		}
		return $out;
	}

	public static function record_watch( $user_id, $clip_id, $how = 'ended' ) {
		global $wpdb;
		$wpdb->insert(
			wic_table( 'clip_views' ),
			array(
				'user_id'    => (int) $user_id,
				'clip_id'    => (int) $clip_id,
				'how'        => 'button' === $how ? 'button' : 'ended',
				'watched_at' => wic_now(),
			)
		);
		do_action( 'wic_clip_watched', (int) $user_id, (int) $clip_id );
	}

	public static function youtube_id( $url ) {
		return preg_match( '~(?:v=|youtu\.be/|embed/|shorts/)([A-Za-z0-9_-]{11})~', (string) $url, $m ) ? $m[1] : '';
	}

	/** Length from the media library when the clip is an uploaded file. */
	public static function detect_seconds( $url ) {
		$att = $url ? attachment_url_to_postid( $url ) : 0;
		if ( ! $att ) {
			return 0;
		}
		$meta = wp_get_attachment_metadata( $att );
		return isset( $meta['length'] ) ? (int) $meta['length'] : 0;
	}

	/* ------------------------------------------------------------------ */
	/* Authoring                                                          */
	/* ------------------------------------------------------------------ */

	/** The warning at the top of the edit screen after saving. */
	public static function length_notice() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || self::CPT !== $screen->post_type || 'post' !== $screen->base || empty( $_GET['post'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			return;
		}
		$warn = self::length_warning( get_post_meta( absint( $_GET['post'] ), '_wic_clip_seconds', true ) ); // phpcs:ignore WordPress.Security.NonceVerification
		if ( $warn ) {
			echo '<div class="notice notice-warning"><p>' . esc_html( $warn ) . '</p></div>';
		}
	}

	public static function columns( $cols ) {
		$cols['wic_clip_len']    = __( 'Length', 'wic-tp' );
		$cols['wic_clip_course'] = __( 'Course', 'wic-tp' );
		return $cols;
	}

	public static function column( $col, $post_id ) {
		if ( 'wic_clip_len' === $col ) {
			$s = (int) get_post_meta( $post_id, '_wic_clip_seconds', true );
			echo $s ? esc_html( sprintf( '%d:%02d', floor( $s / 60 ), $s % 60 ) ) : '—';
			if ( self::length_warning( $s ) ) {
				echo ' <strong style="color:#b32d2e">' . esc_html__( 'outside 60–90 s', 'wic-tp' ) . '</strong>';
			}
		} elseif ( 'wic_clip_course' === $col ) {
			$c = (int) get_post_meta( $post_id, '_wic_clip_course', true );
			echo $c ? esc_html( get_the_title( $c ) ) : '—';
		}
	}

	/* ------------------------------------------------------------------ */
	/* Watching                                                           */
	/* ------------------------------------------------------------------ */

	public static function routes() {
		register_rest_route(
			WIC_Rest::NS,
			'/clip-watched',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'rest_watched' ),
				'permission_callback' => function () {
					return is_user_logged_in() && current_user_can( 'wic_learn' );
				},
				'args'                => array(
					'clip' => array( 'required' => true, 'sanitize_callback' => 'absint' ),
				),
			)
		);
	}

	public static function rest_watched( WP_REST_Request $req ) {
		$id = (int) $req['clip'];
		if ( self::CPT !== get_post_type( $id ) || 'publish' !== get_post_status( $id ) ) {
			return new WP_Error( 'wic_bad_clip', __( 'That clip does not exist.', 'wic-tp' ), array( 'status' => 400 ) );
		}
		self::record_watch( get_current_user_id(), $id, 'ended' );
		return array( 'ok' => true );
	}

	public static function handle_watched() {
		$id = isset( $_POST['clip'] ) ? absint( $_POST['clip'] ) : 0;
		check_admin_referer( 'wic_clip_watched_' . $id );
		if ( ! current_user_can( 'wic_learn' ) || self::CPT !== get_post_type( $id ) ) {
			WIC_E::deny();
		}
		self::record_watch( get_current_user_id(), $id, 'button' );
		WIC_Portal::back( 'clips', 'clip_watched', array_filter( array( 'q' => isset( $_POST['q'] ) ? sanitize_text_field( wp_unslash( $_POST['q'] ) ) : '', 'course' => isset( $_POST['course'] ) ? absint( $_POST['course'] ) : 0 ) ) );
	}

	/* ------------------------------------------------------------------ */
	/* Portal                                                             */
	/* ------------------------------------------------------------------ */

	public static function views( $views ) {
		$views['clips'] = array(
			'label'    => __( 'Refresher clips', 'wic-tp' ),
			'group'    => 'resources',
			'cap'      => 'wic_learn',
			'callback' => array( __CLASS__, 'view' ),
			'order'    => 25,
		);
		return $views;
	}

	public static function icon( $icon, $key ) {
		return 'clips' === $key ? 'play' : $icon;
	}

	public static function messages( $m ) {
		$m['clip_watched'] = __( 'Marked as watched.', 'wic-tp' );
		return $m;
	}

	private static function player( $c ) {
		$yt = self::youtube_id( $c['url'] );
		if ( $yt ) {
			return '<div class="wic-clip__video"><iframe src="' . esc_url( 'https://www.youtube-nocookie.com/embed/' . $yt . '?rel=0&cc_load_policy=1' ) . '" title="' . esc_attr( $c['title'] ) . '" loading="lazy" allowfullscreen referrerpolicy="strict-origin-when-cross-origin"></iframe></div>';
		}
		if ( preg_match( '/\.(mp4|webm|ogv|ogg|m4v)(\?|$)/i', $c['url'] ) ) {
			$track = $c['captions'] ? '<track kind="captions" src="' . esc_url( $c['captions'] ) . '" srclang="' . esc_attr( substr( get_locale(), 0, 2 ) ) . '" label="' . esc_attr__( 'Captions', 'wic-tp' ) . '" default>' : '';
			return '<div class="wic-clip__video"><video controls preload="metadata" playsinline data-wic-clip="' . (int) $c['id'] . '" src="' . esc_url( $c['url'] ) . '">' . $track . '</video></div>';
		}
		return $c['url'] ? '<p><a class="wic-btn wic-btn--small" href="' . esc_url( $c['url'] ) . '" target="_blank" rel="noopener">' . esc_html__( 'Watch the clip', 'wic-tp' ) . '<span class="screen-reader-text"> ' . esc_html( $c['title'] ) . ' ' . esc_html__( '(opens in a new tab)', 'wic-tp' ) . '</span></a></p>' : '';
	}

	public static function view( $uid ) {
		// phpcs:disable WordPress.Security.NonceVerification
		$q      = isset( $_GET['q'] ) ? sanitize_text_field( wp_unslash( $_GET['q'] ) ) : '';
		$course = isset( $_GET['course'] ) ? absint( $_GET['course'] ) : 0;
		// phpcs:enable
		$clips   = self::all( $course, $q );
		$watched = self::watched( $uid );
		$author  = user_can( $uid, 'edit_posts' ) || user_can( $uid, 'edit_wic_items' );
		$courses = array();
		foreach ( self::all() as $c ) {
			if ( $c['course'] ) {
				$courses[ $c['course'] ] = get_the_title( $c['course'] );
			}
		}
		asort( $courses );
		?>
		<h2 class="wic-h"><?php esc_html_e( 'Refresher clips', 'wic-tp' ); ?></h2>
		<p class="wic-help"><?php esc_html_e( 'Sixty to ninety seconds on one task, for when you have done the training and need reminding of one step. Each clip links to the page of the course that covers it in full.', 'wic-tp' ); ?></p>
		<form method="get" class="wic-form wic-form--inline wic-filterbar" action="<?php echo esc_url( wic_page_url( 'portal' ) ); ?>" role="search">
			<input type="hidden" name="view" value="clips">
			<?php WIC_Reports::page_id_field(); ?>
			<div class="wic-field">
				<label for="wic-clip-q"><?php esc_html_e( 'Search clips', 'wic-tp' ); ?></label>
				<input type="search" id="wic-clip-q" name="q" value="<?php echo esc_attr( $q ); ?>">
			</div>
			<?php if ( $courses ) : ?>
				<div class="wic-field">
					<label for="wic-clip-course"><?php esc_html_e( 'Course', 'wic-tp' ); ?></label>
					<select id="wic-clip-course" name="course">
						<option value="0"><?php esc_html_e( 'All courses', 'wic-tp' ); ?></option>
						<?php foreach ( $courses as $id => $t ) : ?>
							<option value="<?php echo (int) $id; ?>" <?php selected( $course, $id ); ?>><?php echo esc_html( $t ); ?></option>
						<?php endforeach; ?>
					</select>
				</div>
			<?php endif; ?>
			<button type="submit" class="wic-btn"><?php esc_html_e( 'Search', 'wic-tp' ); ?></button>
		</form>
		<?php if ( $author ) : ?>
			<p class="wic-toolbar"><span><a class="wic-btn wic-btn--small" href="<?php echo esc_url( admin_url( 'post-new.php?post_type=' . self::CPT ) ); ?>"><?php esc_html_e( 'Add a clip', 'wic-tp' ); ?></a></span></p>
		<?php endif; ?>

		<?php if ( ! $clips ) : ?>
			<div class="wic-empty"><p><?php echo '' !== $q || $course ? esc_html__( 'No clip matches.', 'wic-tp' ) : esc_html__( 'No refresher clips yet.', 'wic-tp' ); ?></p></div>
			<?php
			return;
		endif;
		?>
		<p class="wic-meta"><?php echo esc_html( sprintf( _n( '%1$d clip, %2$d watched', '%1$d clips, %2$d watched', count( $clips ), 'wic-tp' ), count( $clips ), count( array_intersect_key( $watched, array_flip( wp_list_pluck( $clips, 'id' ) ) ) ) ) ); ?></p>
		<div class="wic-clips">
			<?php foreach ( $clips as $c ) : ?>
				<?php $warn = $author ? self::length_warning( $c['seconds'] ) : ''; ?>
				<article class="wic-clip wic-panel" aria-labelledby="wic-clip-<?php echo (int) $c['id']; ?>">
					<h3 class="wic-h3" id="wic-clip-<?php echo (int) $c['id']; ?>"><?php echo esc_html( $c['title'] ); ?></h3>
					<p class="wic-meta">
						<?php echo $c['seconds'] ? esc_html( sprintf( '%d:%02d', floor( $c['seconds'] / 60 ), $c['seconds'] % 60 ) ) : ''; ?>
						<?php if ( $c['task'] ) : ?> · <?php echo esc_html( $c['task'] ); ?><?php endif; ?>
						<?php if ( isset( $watched[ $c['id'] ] ) ) : ?>
							· <span class="wic-badge wic-badge--complete"><?php echo esc_html( sprintf( __( 'Watched %s', 'wic-tp' ), wic_format_date( $watched[ $c['id'] ] ) ) ); ?></span>
						<?php endif; ?>
					</p>
					<?php if ( $warn ) : ?>
						<p class="wic-notice wic-notice--warn"><?php echo esc_html( $warn ); ?></p>
					<?php endif; ?>
					<?php echo self::player( $c ); // phpcs:ignore -- escaped inside. ?>
					<?php if ( $c['text'] ) : ?>
						<details><summary><?php esc_html_e( 'Steps in writing', 'wic-tp' ); ?></summary><?php echo wp_kses_post( wpautop( $c['text'] ) ); ?></details>
					<?php endif; ?>
					<p class="wic-toolbar">
						<span>
							<?php if ( $c['course'] && 'publish' === get_post_status( $c['course'] ) ) : ?>
								<a class="wic-btn wic-btn--small" href="<?php echo esc_url( wic_page_url( 'learn', array_filter( array( 'course' => $c['course'], 'slide' => $c['slide'] ) ) ) ); ?>">
									<?php echo esc_html( $c['slide'] ? sprintf( __( 'Full page: %s', 'wic-tp' ), get_the_title( $c['slide'] ) ) : sprintf( __( 'Course: %s', 'wic-tp' ), get_the_title( $c['course'] ) ) ); ?>
								</a>
							<?php endif; ?>
						</span>
						<?php if ( ! isset( $watched[ $c['id'] ] ) ) : ?>
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="wic-inline-form">
								<input type="hidden" name="action" value="wic_clip_watched">
								<input type="hidden" name="clip" value="<?php echo (int) $c['id']; ?>">
								<input type="hidden" name="q" value="<?php echo esc_attr( $q ); ?>">
								<input type="hidden" name="course" value="<?php echo (int) $course; ?>">
								<?php wp_nonce_field( 'wic_clip_watched_' . $c['id'] ); ?>
								<button type="submit" class="wic-btn wic-btn--small"><?php esc_html_e( 'I have watched this', 'wic-tp' ); ?><span class="screen-reader-text"> <?php echo esc_html( $c['title'] ); ?></span></button>
							</form>
						<?php endif; ?>
					</p>
				</article>
			<?php endforeach; ?>
		</div>
		<?php
	}
}
