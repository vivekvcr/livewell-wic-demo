<?php
/**
 * Scheduled sessions with a roster (#104) and attendance that writes a completion (#105).
 *
 * A session is a dated, placed instance with a trainer and a capacity. Booking past the
 * capacity joins the waiting list; a cancellation promotes the first person waiting.
 * Marking someone attended writes a completion for the linked course, so the classroom
 * record lands in the same place as the online one.
 */

defined( 'ABSPATH' ) || exit;

add_filter(
	'wic_table_sql',
	function ( $sql, $c ) {
		$sql[] = 'CREATE TABLE ' . wic_table( 'roster' ) . " (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  session_id bigint(20) unsigned NOT NULL,
  user_id bigint(20) unsigned NOT NULL,
  status varchar(20) NOT NULL DEFAULT 'booked',
  booked_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  marked_by bigint(20) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (id),
  KEY session_user (session_id,user_id),
  KEY user_id (user_id)
) $c;";
		return $sql;
	},
	10,
	2
);

class WIC_Sessions {

	const ACTIVE = array( 'booked', 'waitlist', 'attended', 'no_show' );

	public static function init() {
		add_action( 'init', array( __CLASS__, 'register' ) );
		add_filter( 'wic_portal_views', array( __CLASS__, 'views' ) );
		add_filter( 'wic_flash_messages', array( __CLASS__, 'messages' ) );
		add_action( 'admin_post_wic_session_book', array( __CLASS__, 'handle_book' ) );
		add_action( 'admin_post_wic_session_cancel', array( __CLASS__, 'handle_cancel' ) );
		add_action( 'admin_post_wic_session_attendance', array( __CLASS__, 'handle_attendance' ) );
		add_action( 'wic_person_record_sections', array( __CLASS__, 'person_section' ), 40, 2 );
		// Calendar files (#18): one session, and a private feed of everything the person has booked.
		add_action( 'admin_post_wic_session_ics', array( __CLASS__, 'handle_ics' ) );
		add_action( 'admin_post_wic_sessions_feed', array( __CLASS__, 'handle_feed' ) );
		add_action( 'admin_post_nopriv_wic_sessions_feed', array( __CLASS__, 'handle_feed' ) );
		add_action( 'admin_post_wic_sessions_feed_reset', array( __CLASS__, 'handle_feed_reset' ) );
		// A recording course may be attached as a draft; people are told once it is published.
		add_action( 'transition_post_status', array( __CLASS__, 'course_published' ), 20, 3 );
	}

	public static function register() {
		WIC_E::register_type( 'wic_session', __( 'Sessions', 'wic-tp' ), __( 'Session', 'wic-tp' ) );
	}

	/* ------------------------------------------------------------------ */
	/* Data                                                               */
	/* ------------------------------------------------------------------ */

	public static function meta( $sid ) {
		return array(
			'start'    => (string) get_post_meta( $sid, '_wic_start', true ),
			'end'      => (string) get_post_meta( $sid, '_wic_end', true ),
			'place'    => (string) get_post_meta( $sid, '_wic_place', true ),
			'link'     => (string) get_post_meta( $sid, '_wic_link', true ),
			'trainer'  => (int) get_post_meta( $sid, '_wic_trainer', true ),
			'capacity' => (int) get_post_meta( $sid, '_wic_capacity', true ),
			'course'     => (int) get_post_meta( $sid, '_wic_course', true ),
			// The recording (#18): a course (usually made by "Record a live class") or a plain video link.
			'rec_course' => (int) get_post_meta( $sid, '_wic_recording_course', true ),
			'rec_url'    => (string) get_post_meta( $sid, '_wic_recording_url', true ),
		);
	}

	/** Where to watch the recording, or '' when there is none people can open yet. */
	public static function recording_link( $sid ) {
		$m = self::meta( $sid );
		if ( $m['rec_course'] && 'wic_course' === get_post_type( $m['rec_course'] ) && 'publish' === get_post_status( $m['rec_course'] ) ) {
			return wic_page_url( 'learn', array( 'course' => $m['rec_course'] ) );
		}
		return $m['rec_url'];
	}

	/** Stored as local "Y-m-d H:i" in the site timezone; returns a timestamp. */
	public static function ts( $local ) {
		if ( ! $local ) {
			return 0;
		}
		return (int) strtotime( get_gmt_from_date( $local . ':00' ) . ' UTC' );
	}

	public static function when( $sid ) {
		$m = self::meta( $sid );
		if ( ! $m['start'] ) {
			return __( 'Date to be set', 'wic-tp' );
		}
		$fmt  = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
		$text = wp_date( $fmt, self::ts( $m['start'] ) );
		if ( $m['end'] ) {
			$text .= ' – ' . wp_date( get_option( 'time_format' ), self::ts( $m['end'] ) );
		}
		return $text;
	}

	public static function sessions( $upcoming = true, $course = 0 ) {
		$args  = array(
			'post_type'      => 'wic_session',
			'post_status'    => 'publish',
			'posts_per_page' => -1,
			'meta_key'       => '_wic_start',
			'orderby'        => 'meta_value',
			'order'          => $upcoming ? 'ASC' : 'DESC',
		);
		$now   = current_time( 'Y-m-d H:i' );
		$posts = get_posts( $args );
		return array_values(
			array_filter(
				$posts,
				function ( $p ) use ( $upcoming, $now, $course ) {
					if ( $course && (int) get_post_meta( $p->ID, '_wic_course', true ) !== (int) $course ) {
						return false;
					}
					$start = (string) get_post_meta( $p->ID, '_wic_start', true );
					return null === $upcoming ? true : ( $upcoming ? $start >= $now : $start < $now );
				}
			)
		);
	}

	public static function row( $sid, $uid ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . wic_table( 'roster' ) . " WHERE session_id = %d AND user_id = %d AND status <> 'cancelled' ORDER BY id DESC LIMIT 1", $sid, $uid ) );
	}

	public static function roster( $sid ) {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . wic_table( 'roster' ) . " WHERE session_id = %d AND status <> 'cancelled' ORDER BY booked_at ASC, id ASC", $sid ) );
		// People with a place first, the waiting list last, each in booking order.
		$rank = array( 'booked' => 0, 'attended' => 0, 'no_show' => 0, 'waitlist' => 1 );
		usort(
			$rows,
			function ( $a, $b ) use ( $rank ) {
				$d = ( isset( $rank[ $a->status ] ) ? $rank[ $a->status ] : 2 ) - ( isset( $rank[ $b->status ] ) ? $rank[ $b->status ] : 2 );
				return $d ? $d : (int) $a->id - (int) $b->id;
			}
		);
		return $rows;
	}

	public static function booked_count( $sid ) {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . wic_table( 'roster' ) . " WHERE session_id = %d AND status IN ('booked','attended','no_show')", $sid ) );
	}

	public static function waiting_count( $sid ) {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . wic_table( 'roster' ) . " WHERE session_id = %d AND status = 'waitlist'", $sid ) );
	}

	/** Has this person attended any session linked to the course, or this session? */
	public static function attended( $uid, $sid ) {
		global $wpdb;
		return (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . wic_table( 'roster' ) . " WHERE session_id = %d AND user_id = %d AND status = 'attended' LIMIT 1", $sid, $uid ) );
	}

	public static function book( $sid, $uid ) {
		global $wpdb;
		if ( self::row( $sid, $uid ) ) {
			return self::row( $sid, $uid )->status;
		}
		$m      = self::meta( $sid );
		$status = ( ! $m['capacity'] || self::booked_count( $sid ) < $m['capacity'] ) ? 'booked' : 'waitlist';
		$wpdb->insert(
			wic_table( 'roster' ),
			array(
				'session_id' => $sid,
				'user_id'    => $uid,
				'status'     => $status,
				'booked_at'  => wic_now(),
				'updated_at' => wic_now(),
			)
		);
		wic_audit( 'session_' . $status, 'session', $sid, array( 'user' => $uid ) );
		return $status;
	}

	/** Cancelling a booked place promotes the first person on the waiting list. */
	public static function cancel( $sid, $uid ) {
		global $wpdb;
		$row = self::row( $sid, $uid );
		if ( ! $row || in_array( $row->status, array( 'attended', 'no_show' ), true ) ) {
			return false;
		}
		$wpdb->update( wic_table( 'roster' ), array( 'status' => 'cancelled', 'updated_at' => wic_now() ), array( 'id' => $row->id ) );
		wic_audit( 'session_cancel', 'session', $sid, array( 'user' => $uid ) );
		if ( 'booked' === $row->status ) {
			self::promote( $sid );
		}
		return true;
	}

	public static function promote( $sid ) {
		global $wpdb;
		$m = self::meta( $sid );
		while ( ( ! $m['capacity'] || self::booked_count( $sid ) < $m['capacity'] ) ) {
			$next = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . wic_table( 'roster' ) . " WHERE session_id = %d AND status = 'waitlist' ORDER BY booked_at ASC, id ASC LIMIT 1", $sid ) );
			if ( ! $next ) {
				break;
			}
			$wpdb->update( wic_table( 'roster' ), array( 'status' => 'booked', 'updated_at' => wic_now() ), array( 'id' => $next->id ) );
			wic_audit( 'session_promoted', 'session', $sid, array( 'user' => $next->user_id ) );
			/* translators: 1: session title, 2: date */
			WIC_Notify::event( $next->user_id, 'session_place', $sid, sprintf( __( 'A place opened up: you are now booked on "%1$s" (%2$s).', 'wic-tp' ), get_the_title( $sid ), self::when( $sid ) ), true );
		}
	}

	public static function can_manage( $viewer, $sid ) {
		return user_can( $viewer, 'wic_view_all' ) || (int) self::meta( $sid )['trainer'] === (int) $viewer || user_can( $viewer, 'wic_view_team' );
	}

	/* ------------------------------------------------------------------ */
	/* Authoring                                                          */
	/* ------------------------------------------------------------------ */

	/**
	 * Courses offered as a recording: the ones made by "Record a live class" in the course
	 * resources module first (marked with their source there), then every other course.
	 */
	private static function recording_courses() {
		$all  = WIC_E::options( 'wic_course', array( 'publish', 'draft' ) );
		$live = array();
		foreach ( $all as $id => $t ) {
			if ( 'live_class' === get_post_meta( $id, '_wic_source', true ) ) {
				$live[ $id ] = sprintf( __( '%s (recorded class)', 'wic-tp' ), $t ) . ( 'publish' !== get_post_status( $id ) ? ' — ' . __( 'draft', 'wic-tp' ) : '' );
				unset( $all[ $id ] );
			}
		}
		return $live + $all;
	}

	/** The same list for the ACF edit screen (acf-types.php). */
	public static function recording_course_options() {
		return self::recording_courses();
	}

	/* ------------------------------------------------------------------ */
	/* Recordings                                                         */
	/* ------------------------------------------------------------------ */

	/**
	 * Tell everyone on the roster that the recording can be watched: people who attended, and
	 * people who missed it (did not attend, never marked, or stuck on the waiting list). Once
	 * per person per session, so re-saving the session does not repeat it.
	 */
	public static function notify_recording( $sid ) {
		$link = self::recording_link( $sid );
		if ( ! $link ) {
			return 0;
		}
		$sent = 0;
		$seen = array();
		foreach ( self::roster( $sid ) as $r ) {
			$uid = (int) $r->user_id;
			if ( isset( $seen[ $uid ] ) || 'active' !== wic_user_status( $uid ) || WIC_Notify::has_event( $uid, 'session_recording', $sid ) ) {
				continue;
			}
			$seen[ $uid ] = true;
			if ( 'attended' === $r->status ) {
				/* translators: 1: session title, 2: date, 3: link */
				$msg = sprintf( __( 'The recording of "%1$s" (%2$s) is now available if you want to watch it again: %3$s', 'wic-tp' ), get_the_title( $sid ), self::when( $sid ), $link );
			} else {
				/* translators: 1: session title, 2: date, 3: link */
				$msg = sprintf( __( 'The recording of "%1$s" (%2$s) is now available, so you can catch up on what you missed: %3$s', 'wic-tp' ), get_the_title( $sid ), self::when( $sid ), $link );
			}
			WIC_Notify::event( $uid, 'session_recording', $sid, $msg, true );
			++$sent;
		}
		wic_audit( 'session_recording', 'session', $sid, array( 'notified' => $sent ) );
		return $sent;
	}

	/**
	 * A recording course published after it was attached, or a draft session with a recording
	 * published: tell the people on those sessions now.
	 */
	public static function course_published( $new, $old, $post ) {
		if ( 'publish' !== $new || 'publish' === $old ) {
			return;
		}
		if ( 'wic_session' === $post->post_type ) {
			self::notify_recording( (int) $post->ID );
			return;
		}
		if ( 'wic_course' !== $post->post_type ) {
			return;
		}
		$sids = get_posts(
			array(
				'post_type'      => 'wic_session',
				'post_status'    => 'publish',
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'meta_key'       => '_wic_recording_course',
				'meta_value'     => (int) $post->ID,
			)
		);
		foreach ( $sids as $sid ) {
			self::notify_recording( (int) $sid );
		}
	}

	/* ------------------------------------------------------------------ */
	/* Portal                                                             */
	/* ------------------------------------------------------------------ */

	public static function views( $views ) {
		$views['sessions'] = array(
			'label'    => __( 'Sessions', 'wic-tp' ),
			'group'    => 'learn',
			'cap'      => 'wic_learn',
			'callback' => array( __CLASS__, 'view_sessions' ),
			'order'    => 45,
		);
		$views['rosters']  = array(
			'label'    => __( 'Session rosters', 'wic-tp' ),
			'group'    => 'team',
			'cap'      => function ( $uid ) {
				if ( user_can( $uid, 'wic_view_team' ) ) {
					return true;
				}
				return (bool) get_posts( array( 'post_type' => 'wic_session', 'meta_key' => '_wic_trainer', 'meta_value' => (int) $uid, 'posts_per_page' => 1, 'fields' => 'ids' ) );
			},
			'callback' => array( __CLASS__, 'view_rosters' ),
			'order'    => 40,
		);
		return $views;
	}

	public static function messages( $m ) {
		$m['session_booked']     = __( 'You are booked on the session.', 'wic-tp' );
		$m['session_waitlist']   = __( 'The session is full, so you are on the waiting list. You will be told if a place opens up.', 'wic-tp' );
		$m['session_cancelled']  = __( 'Your booking is cancelled.', 'wic-tp' );
		$m['feed_reset']         = __( 'You have a new calendar address. Subscribe to it again in your calendar app; the old one no longer works.', 'wic-tp' );
		$m['attendance_saved']   = __( 'Attendance saved. Completions were recorded for everyone marked attended.', 'wic-tp' );
		return $m;
	}

	private static function status_badge( $status ) {
		$labels = array(
			'booked'   => array( 'in_progress', __( 'Booked', 'wic-tp' ) ),
			'waitlist' => array( 'not_started', __( 'Waiting list', 'wic-tp' ) ),
			'attended' => array( 'complete', __( 'Attended', 'wic-tp' ) ),
			'no_show'  => array( 'overdue', __( 'Did not attend', 'wic-tp' ) ),
		);
		$l      = isset( $labels[ $status ] ) ? $labels[ $status ] : array( 'not_started', $status );
		return '<span class="wic-badge wic-badge--' . esc_attr( $l[0] ) . '">' . esc_html( $l[1] ) . '</span>';
	}

	/**
	 * Sessions as cards (the list) or as a month calendar (#18). The calendar is a real table
	 * with column headers, and the same month's sessions follow it as a list, which is what
	 * narrow screens get instead of the grid.
	 */
	public static function view_sessions( $uid ) {
		$layout = isset( $_GET['layout'] ) && 'calendar' === $_GET['layout'] ? 'calendar' : 'list';
		?>
		<div class="wic-toolbar">
			<h2 class="wic-h"><?php esc_html_e( 'Classroom and live sessions', 'wic-tp' ); ?></h2>
			<nav class="wic-seg" aria-label="<?php esc_attr_e( 'How to show sessions', 'wic-tp' ); ?>">
				<a class="wic-btn wic-btn--small<?php echo 'list' === $layout ? ' is-current' : ''; ?>" href="<?php echo esc_url( wic_portal_url( 'sessions' ) ); ?>"<?php echo 'list' === $layout ? ' aria-current="page"' : ''; ?>><?php esc_html_e( 'List', 'wic-tp' ); ?></a>
				<a class="wic-btn wic-btn--small<?php echo 'calendar' === $layout ? ' is-current' : ''; ?>" href="<?php echo esc_url( wic_portal_url( 'sessions', array( 'layout' => 'calendar' ) ) ); ?>"<?php echo 'calendar' === $layout ? ' aria-current="page"' : ''; ?>><?php esc_html_e( 'Month calendar', 'wic-tp' ); ?></a>
			</nav>
		</div>
		<?php
		if ( 'calendar' === $layout ) {
			self::calendar( $uid );
		} else {
			$upcoming = self::sessions( true );
			if ( ! $upcoming ) {
				echo '<div class="wic-empty"><p>' . esc_html__( 'No sessions are scheduled at the moment.', 'wic-tp' ) . '</p></div>';
			} else {
				echo '<div class="wic-grid">';
				foreach ( $upcoming as $s ) {
					self::card( $s, $uid );
				}
				echo '</div>';
			}
		}
		self::feed_box( $uid );
		self::history( $uid );
	}

	/** One session card: details, join link, recording, calendar file and the booking button. */
	private static function card( $s, $uid ) {
		$m    = self::meta( $s->ID );
		$row  = self::row( $s->ID, $uid );
		$left = $m['capacity'] ? max( 0, $m['capacity'] - self::booked_count( $s->ID ) ) : null;
		$tr   = $m['trainer'] ? get_userdata( $m['trainer'] ) : null;
		$past = $m['start'] && $m['start'] < current_time( 'Y-m-d H:i' );
		$rec  = self::recording_link( $s->ID );
		?>
		<article class="wic-card" id="wic-session-<?php echo (int) $s->ID; ?>">
			<div class="wic-card__top">
				<h3><?php echo esc_html( $s->post_title ); ?></h3>
				<?php echo $row ? self::status_badge( $row->status ) : ''; // phpcs:ignore WordPress.Security.EscapeOutput ?>
			</div>
			<dl class="wic-dl">
				<dt><?php esc_html_e( 'When', 'wic-tp' ); ?></dt><dd><?php echo esc_html( self::when( $s->ID ) ); ?></dd>
				<?php if ( $m['place'] ) : ?><dt><?php esc_html_e( 'Where', 'wic-tp' ); ?></dt><dd><?php echo esc_html( $m['place'] ); ?></dd><?php endif; ?>
				<?php if ( $tr ) : ?><dt><?php esc_html_e( 'Trainer', 'wic-tp' ); ?></dt><dd><?php echo esc_html( $tr->display_name ); ?></dd><?php endif; ?>
				<?php if ( $m['course'] ) : ?><dt><?php esc_html_e( 'Counts towards', 'wic-tp' ); ?></dt><dd><?php echo esc_html( get_the_title( $m['course'] ) ); ?></dd><?php endif; ?>
				<?php if ( ! $past ) : ?>
					<dt><?php esc_html_e( 'Places', 'wic-tp' ); ?></dt><dd><?php echo null === $left ? esc_html__( 'No limit', 'wic-tp' ) : esc_html( sprintf( __( '%1$d of %2$d left', 'wic-tp' ), $left, $m['capacity'] ) ); ?><?php echo self::waiting_count( $s->ID ) ? esc_html( ' · ' . sprintf( __( '%d waiting', 'wic-tp' ), self::waiting_count( $s->ID ) ) ) : ''; ?></dd>
				<?php endif; ?>
			</dl>
			<?php if ( $s->post_content ) : ?><div class="wic-meta"><?php echo wp_kses_post( wpautop( $s->post_content ) ); ?></div><?php endif; ?>
			<?php if ( $row && 'booked' === $row->status && $m['link'] && ! $past ) : ?>
				<p><a href="<?php echo esc_url( $m['link'] ); ?>" rel="noopener"><?php esc_html_e( 'Join link', 'wic-tp' ); ?></a></p>
			<?php endif; ?>
			<?php if ( $rec ) : ?>
				<p><a href="<?php echo esc_url( $rec ); ?>"><?php esc_html_e( 'Watch the recording', 'wic-tp' ); ?><span class="screen-reader-text"> <?php echo esc_html( $s->post_title ); ?></span></a></p>
			<?php endif; ?>
			<div class="wic-card__actions">
				<?php if ( $m['start'] ) : ?>
					<a class="wic-btn wic-btn--small" href="<?php echo esc_url( self::ics_url( $s->ID ) ); ?>" download><?php esc_html_e( 'Add to calendar (.ics)', 'wic-tp' ); ?><span class="screen-reader-text"> <?php echo esc_html( $s->post_title ); ?></span></a>
				<?php endif; ?>
				<?php if ( ! $past ) : ?>
				<form method="post" action="<?php echo esc_url( WIC_E::post_url() ); ?>" class="wic-inline-form">
					<input type="hidden" name="session" value="<?php echo (int) $s->ID; ?>">
					<?php wp_nonce_field( 'wic_session_' . $s->ID ); ?>
					<?php if ( $row && ! in_array( $row->status, array( 'attended', 'no_show' ), true ) && ! $past ) : ?>
						<input type="hidden" name="action" value="wic_session_cancel">
						<button type="submit" class="wic-btn" data-wic-confirm="<?php esc_attr_e( 'Cancel this booking?', 'wic-tp' ); ?>"><?php echo 'waitlist' === $row->status ? esc_html__( 'Leave the waiting list', 'wic-tp' ) : esc_html__( 'Cancel booking', 'wic-tp' ); ?><span class="screen-reader-text"> <?php echo esc_html( $s->post_title ); ?></span></button>
					<?php elseif ( ! $row && ! $past ) : ?>
						<input type="hidden" name="action" value="wic_session_book">
						<button type="submit" class="wic-btn wic-btn--primary"><?php echo 0 === $left ? esc_html__( 'Join the waiting list', 'wic-tp' ) : esc_html__( 'Book a place', 'wic-tp' ); ?><span class="screen-reader-text"> <?php echo esc_html( $s->post_title ); ?></span></button>
					<?php endif; ?>
				</form>
				<?php endif; ?>
			</div>
		</article>
		<?php
	}

	/** Month grid plus the month's sessions as a list. `?month=YYYY-MM`, in the site timezone. */
	private static function calendar( $uid ) {
		$month = isset( $_GET['month'] ) && preg_match( '/^\d{4}-(0[1-9]|1[0-2])$/', $_GET['month'] ) ? sanitize_text_field( wp_unslash( $_GET['month'] ) ) : current_time( 'Y-m' );
		$first = $month . '-01';
		$days  = (int) gmdate( 't', strtotime( $first . ' UTC' ) );
		$prev  = gmdate( 'Y-m', strtotime( $first . ' UTC -1 month' ) );
		$next  = gmdate( 'Y-m', strtotime( $first . ' UTC +1 month' ) );
		$today = current_time( 'Y-m-d' );
		$title = date_i18n( 'F Y', strtotime( $first . ' 12:00:00' ) );

		// Sessions this month, grouped by local day.
		$by_day = array();
		$list   = array();
		foreach ( self::sessions( null ) as $s ) {
			$start = (string) get_post_meta( $s->ID, '_wic_start', true );
			if ( 0 === strpos( $start, $month ) ) {
				$by_day[ (int) substr( $start, 8, 2 ) ][] = $s;
				$list[]                                   = $s;
			}
		}
		usort(
			$list,
			function ( $a, $b ) {
				return strcmp( (string) get_post_meta( $a->ID, '_wic_start', true ), (string) get_post_meta( $b->ID, '_wic_start', true ) );
			}
		);

		// Columns follow the site's first day of the week.
		global $wp_locale;
		$sow   = (int) get_option( 'start_of_week', 1 );
		$order = array();
		for ( $i = 0; $i < 7; $i++ ) {
			$order[] = ( $sow + $i ) % 7;
		}
		$lead = ( (int) gmdate( 'w', strtotime( $first . ' UTC' ) ) - $sow + 7 ) % 7;
		?>
		<div class="wic-cal-nav">
			<a class="wic-btn wic-btn--small" href="<?php echo esc_url( wic_portal_url( 'sessions', array( 'layout' => 'calendar', 'month' => $prev ) ) ); ?>">← <?php echo esc_html( date_i18n( 'F', strtotime( $prev . '-01 12:00:00' ) ) ); ?><span class="screen-reader-text"> <?php esc_html_e( '(previous month)', 'wic-tp' ); ?></span></a>
			<a class="wic-btn wic-btn--small" href="<?php echo esc_url( wic_portal_url( 'sessions', array( 'layout' => 'calendar' ) ) ); ?>"><?php esc_html_e( 'This month', 'wic-tp' ); ?></a>
			<a class="wic-btn wic-btn--small" href="<?php echo esc_url( wic_portal_url( 'sessions', array( 'layout' => 'calendar', 'month' => $next ) ) ); ?>"><?php echo esc_html( date_i18n( 'F', strtotime( $next . '-01 12:00:00' ) ) ); ?> →<span class="screen-reader-text"> <?php esc_html_e( '(next month)', 'wic-tp' ); ?></span></a>
		</div>
		<div class="wic-table-wrap wic-cal-wrap">
		<table class="wic-table wic-cal">
			<caption><?php echo esc_html( sprintf( __( 'Sessions in %s', 'wic-tp' ), $title ) ); ?></caption>
			<thead><tr>
				<?php foreach ( $order as $d ) : ?>
					<th scope="col"><abbr title="<?php echo esc_attr( $wp_locale->get_weekday( $d ) ); ?>"><?php echo esc_html( $wp_locale->get_weekday_abbrev( $wp_locale->get_weekday( $d ) ) ); ?></abbr></th>
				<?php endforeach; ?>
			</tr></thead>
			<tbody>
			<?php
			$cell = 0;
			echo '<tr>';
			for ( $i = 0; $i < $lead; $i++, $cell++ ) {
				echo '<td class="is-out"></td>';
			}
			for ( $day = 1; $day <= $days; $day++, $cell++ ) {
				if ( $cell && 0 === $cell % 7 ) {
					echo '</tr><tr>';
				}
				$date = sprintf( '%s-%02d', $month, $day );
				$here = isset( $by_day[ $day ] ) ? $by_day[ $day ] : array();
				$cls  = trim( ( $date === $today ? 'is-today' : '' ) . ( $here ? ' has-sessions' : '' ) );
				echo '<td' . ( $cls ? ' class="' . esc_attr( $cls ) . '"' : '' ) . ( $date === $today ? ' aria-current="date"' : '' ) . '>';
				echo '<span class="wic-cal__n"><time datetime="' . esc_attr( $date ) . '">' . (int) $day . '</time></span>';
				if ( $here ) {
					echo '<ul class="wic-cal__list">';
					foreach ( $here as $s ) {
						$row  = self::row( $s->ID, $uid );
						$time = wp_date( get_option( 'time_format' ), self::ts( (string) get_post_meta( $s->ID, '_wic_start', true ) ) );
						echo '<li><a href="#wic-session-' . (int) $s->ID . '"><span class="wic-cal__t">' . esc_html( $time ) . '</span> ' . esc_html( $s->post_title ) . '</a>' . ( $row ? ' ' . self::status_badge( $row->status ) : '' ) . '</li>'; // phpcs:ignore WordPress.Security.EscapeOutput
					}
					echo '</ul>';
				}
				echo '</td>';
			}
			while ( $cell % 7 ) {
				echo '<td class="is-out"></td>';
				++$cell;
			}
			echo '</tr>';
			?>
			</tbody>
		</table>
		</div>
		<h3 class="wic-h3"><?php echo esc_html( sprintf( __( 'All sessions in %s', 'wic-tp' ), $title ) ); ?></h3>
		<?php if ( ! $list ) : ?>
			<div class="wic-empty"><p><?php esc_html_e( 'No sessions this month.', 'wic-tp' ); ?></p></div>
		<?php else : ?>
			<div class="wic-grid">
				<?php
				foreach ( $list as $s ) {
					self::card( $s, $uid );
				}
				?>
			</div>
		<?php endif; ?>
		<?php
	}

	/** The person's private calendar feed: subscribe once and bookings appear in their own calendar. */
	private static function feed_box( $uid ) {
		$url = self::feed_url( $uid );
		?>
		<section class="wic-section wic-panel wic-cal-feed" aria-labelledby="wic-cal-feed-h">
			<h3 class="wic-h3" id="wic-cal-feed-h"><?php esc_html_e( 'Add all my booked sessions to my calendar', 'wic-tp' ); ?></h3>
			<p class="wic-help"><?php esc_html_e( 'Subscribe to this address in Outlook, Google Calendar or your phone. Sessions you book appear there, and cancelled ones disappear. The address is private to you: do not share it.', 'wic-tp' ); ?></p>
			<div class="wic-field">
				<label for="wic-cal-feed-url"><?php esc_html_e( 'Your calendar address', 'wic-tp' ); ?></label>
				<input type="text" id="wic-cal-feed-url" value="<?php echo esc_attr( $url ); ?>" readonly onfocus="this.select()">
			</div>
			<p class="wic-card__actions">
				<a class="wic-btn wic-btn--small" href="<?php echo esc_url( preg_replace( '#^https?://#', 'webcal://', $url ), array( 'webcal', 'http', 'https' ) ); ?>"><?php esc_html_e( 'Subscribe', 'wic-tp' ); ?></a>
				<a class="wic-btn wic-btn--small" href="<?php echo esc_url( $url ); ?>" download="sessions.ics"><?php esc_html_e( 'Download now (.ics)', 'wic-tp' ); ?></a>
			</p>
			<form method="post" action="<?php echo esc_url( WIC_E::post_url() ); ?>" class="wic-inline-form">
				<input type="hidden" name="action" value="wic_sessions_feed_reset">
				<?php wp_nonce_field( 'wic_sessions_feed_reset' ); ?>
				<button type="submit" class="wic-btn wic-btn--small" data-wic-confirm="<?php esc_attr_e( 'Make a new address? The old one stops working and you will need to subscribe again.', 'wic-tp' ); ?>"><?php esc_html_e( 'Make a new address', 'wic-tp' ); ?></button>
			</form>
		</section>
		<?php
	}

	private static function history( $uid ) {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . wic_table( 'roster' ) . " WHERE user_id = %d AND status IN ('attended','no_show') ORDER BY updated_at DESC", $uid ) );
		if ( ! $rows ) {
			return;
		}
		echo '<h3 class="wic-h3">' . esc_html__( 'Sessions you have been to', 'wic-tp' ) . '</h3><div class="wic-table-wrap"><table class="wic-table"><thead><tr><th scope="col">' . esc_html__( 'Session', 'wic-tp' ) . '</th><th scope="col">' . esc_html__( 'When', 'wic-tp' ) . '</th><th scope="col">' . esc_html__( 'Attendance', 'wic-tp' ) . '</th><th scope="col">' . esc_html__( 'Recording', 'wic-tp' ) . '</th></tr></thead><tbody>';
		foreach ( $rows as $r ) {
			$rec = self::recording_link( $r->session_id );
			echo '<tr><td>' . esc_html( get_the_title( $r->session_id ) ) . '</td><td>' . esc_html( self::when( $r->session_id ) ) . '</td><td>' . self::status_badge( $r->status ) . '</td><td>' . ( $rec ? '<a href="' . esc_url( $rec ) . '">' . esc_html__( 'Watch', 'wic-tp' ) . '<span class="screen-reader-text"> ' . esc_html( get_the_title( $r->session_id ) ) . '</span></a>' : '<span class="wic-meta">' . esc_html__( 'None yet', 'wic-tp' ) . '</span>' ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput
		}
		echo '</tbody></table></div>';
	}

	/* ------------------------------------------------------------------ */
	/* Calendar files (.ics)                                              */
	/* ------------------------------------------------------------------ */

	public static function ics_url( $sid ) {
		return add_query_arg( array( 'action' => 'wic_session_ics', 'session' => (int) $sid ), admin_url( 'admin-post.php' ) );
	}

	/** Per-person secret, so a calendar app can fetch the feed without signing in. */
	public static function feed_token( $uid, $reset = false ) {
		$token = (string) get_user_meta( $uid, 'wic_ics_token', true );
		if ( $reset || strlen( $token ) < 32 ) {
			$token = wp_generate_password( 40, false, false );
			update_user_meta( $uid, 'wic_ics_token', $token );
		}
		return $token;
	}

	public static function feed_url( $uid ) {
		return add_query_arg(
			array(
				'action' => 'wic_sessions_feed',
				'u'      => (int) $uid,
				'k'      => self::feed_token( $uid ),
			),
			admin_url( 'admin-post.php' )
		);
	}

	/** RFC 5545 text: escape, then fold at 75 octets. */
	private static function ics_line( $name, $value, $is_text = true ) {
		if ( $is_text ) {
			$value = str_replace( array( '\\', ';', ',', "\r\n", "\n", "\r" ), array( '\\\\', '\\;', '\\,', '\\n', '\\n', '' ), wp_strip_all_tags( html_entity_decode( (string) $value, ENT_QUOTES, 'UTF-8' ) ) );
		}
		$line = $name . ':' . $value;
		$out  = '';
		while ( strlen( $line ) > 75 ) {
			$cut = 75;
			// Do not split a multi-byte character.
			while ( $cut > 1 && ( ord( $line[ $cut ] ) & 0xC0 ) === 0x80 ) {
				--$cut;
			}
			$out .= substr( $line, 0, $cut ) . "\r\n ";
			$line = substr( $line, $cut );
		}
		return $out . $line . "\r\n";
	}

	private static function ics_event( $sid, $uid ) {
		$m = self::meta( $sid );
		if ( ! $m['start'] ) {
			return '';
		}
		$start = self::ts( $m['start'] );
		$end   = $m['end'] ? self::ts( $m['end'] ) : $start + HOUR_IN_SECONDS;
		$row   = self::row( $sid, $uid );
		$desc  = wp_strip_all_tags( (string) get_post_field( 'post_content', $sid ) );
		// The join link is for people with a place, as in the portal.
		if ( $m['link'] && ( ( $row && 'booked' === $row->status ) || self::can_manage( $uid, $sid ) ) ) {
			$desc .= "\n\n" . __( 'Join link:', 'wic-tp' ) . ' ' . $m['link'];
		}
		$tr = $m['trainer'] ? get_userdata( $m['trainer'] ) : null;
		if ( $tr ) {
			$desc .= "\n" . __( 'Trainer:', 'wic-tp' ) . ' ' . $tr->display_name;
		}
		$desc .= "\n" . wic_portal_url( 'sessions' );
		$host  = wp_parse_url( home_url(), PHP_URL_HOST );
		$out   = "BEGIN:VEVENT\r\n";
		$out  .= self::ics_line( 'UID', 'wic-session-' . (int) $sid . '@' . $host, false );
		$out  .= self::ics_line( 'DTSTAMP', gmdate( 'Ymd\THis\Z', strtotime( get_post_field( 'post_modified_gmt', $sid ) . ' UTC' ) ), false );
		$out  .= self::ics_line( 'DTSTART', gmdate( 'Ymd\THis\Z', $start ), false );
		$out  .= self::ics_line( 'DTEND', gmdate( 'Ymd\THis\Z', max( $end, $start ) ), false );
		$out  .= self::ics_line( 'SUMMARY', get_the_title( $sid ) );
		if ( $m['place'] || $m['link'] ) {
			$out .= self::ics_line( 'LOCATION', $m['place'] ? $m['place'] : __( 'Online', 'wic-tp' ) );
		}
		$out .= self::ics_line( 'DESCRIPTION', trim( $desc ) );
		$out .= self::ics_line( 'URL', wic_portal_url( 'sessions' ), false );
		$out .= self::ics_line( 'STATUS', $row && 'waitlist' === $row->status ? 'TENTATIVE' : 'CONFIRMED', false );
		return $out . "END:VEVENT\r\n";
	}

	private static function send_ics( $events, $filename, $name ) {
		nocache_headers();
		header( 'Content-Type: text/calendar; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . sanitize_file_name( $filename ) . '"' );
		echo "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//WIC Training Platform//Sessions//EN\r\nCALSCALE:GREGORIAN\r\nMETHOD:PUBLISH\r\n"; // phpcs:ignore WordPress.Security.EscapeOutput
		echo self::ics_line( 'X-WR-CALNAME', $name ); // phpcs:ignore WordPress.Security.EscapeOutput -- calendar text, escaped for iCalendar.
		echo $events . "END:VCALENDAR\r\n"; // phpcs:ignore WordPress.Security.EscapeOutput
		exit;
	}

	/** One session as a calendar file, for anyone signed in who can see sessions. */
	public static function handle_ics() {
		$sid = isset( $_GET['session'] ) ? absint( $_GET['session'] ) : 0;
		$uid = get_current_user_id();
		if ( ! current_user_can( 'wic_learn' ) || 'wic_session' !== get_post_type( $sid ) || 'publish' !== get_post_status( $sid ) ) {
			WIC_E::deny();
		}
		self::send_ics( self::ics_event( $sid, $uid ), sanitize_title( get_the_title( $sid ) ) . '.ics', get_the_title( $sid ) );
	}

	/**
	 * Everything the person has a place on (booked, attended, or waiting — marked tentative),
	 * from 90 days back. Reached by a calendar app without cookies, so the secret decides.
	 */
	public static function handle_feed() {
		global $wpdb;
		$uid   = isset( $_GET['u'] ) ? absint( $_GET['u'] ) : 0;
		$key   = isset( $_GET['k'] ) ? sanitize_text_field( wp_unslash( $_GET['k'] ) ) : '';
		$token = $uid ? (string) get_user_meta( $uid, 'wic_ics_token', true ) : '';
		if ( ! $uid || strlen( $token ) < 32 || ! hash_equals( $token, $key ) || 'active' !== wic_user_status( $uid ) || ! user_can( $uid, 'wic_learn' ) ) {
			status_header( 404 );
			exit;
		}
		$sids   = $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT session_id FROM ' . wic_table( 'roster' ) . " WHERE user_id = %d AND status IN ('booked','attended','waitlist')", $uid ) );
		$since  = wp_date( 'Y-m-d H:i', time() - 90 * DAY_IN_SECONDS );
		$events = '';
		foreach ( $sids as $sid ) {
			if ( 'publish' === get_post_status( $sid ) && (string) get_post_meta( $sid, '_wic_start', true ) >= $since ) {
				$events .= self::ics_event( (int) $sid, $uid );
			}
		}
		self::send_ics( $events, 'sessions.ics', sprintf( __( '%s training sessions', 'wic-tp' ), wic_setting( 'name' ) ) );
	}

	public static function handle_feed_reset() {
		check_admin_referer( 'wic_sessions_feed_reset' );
		if ( ! current_user_can( 'wic_learn' ) ) {
			WIC_E::deny();
		}
		self::feed_token( get_current_user_id(), true );
		wic_audit( 'ics_feed_reset', 'user', get_current_user_id() );
		WIC_Portal::back( 'sessions', 'feed_reset' );
	}

	public static function handle_book() {
		$sid = isset( $_POST['session'] ) ? absint( $_POST['session'] ) : 0;
		check_admin_referer( 'wic_session_' . $sid );
		$uid = get_current_user_id();
		if ( ! current_user_can( 'wic_learn' ) || 'wic_session' !== get_post_type( $sid ) || 'publish' !== get_post_status( $sid ) ) {
			WIC_E::deny();
		}
		$status = self::book( $sid, $uid );
		WIC_Portal::back( 'sessions', 'waitlist' === $status ? 'session_waitlist' : 'session_booked' );
	}

	public static function handle_cancel() {
		$sid = isset( $_POST['session'] ) ? absint( $_POST['session'] ) : 0;
		check_admin_referer( 'wic_session_' . $sid );
		if ( ! current_user_can( 'wic_learn' ) ) {
			WIC_E::deny();
		}
		self::cancel( $sid, get_current_user_id() );
		WIC_Portal::back( 'sessions', 'session_cancelled' );
	}

	public static function view_rosters( $uid ) {
		$sid = isset( $_GET['session'] ) ? absint( $_GET['session'] ) : 0;
		if ( $sid && 'wic_session' === get_post_type( $sid ) && self::can_manage( $uid, $sid ) ) {
			self::view_roster( $uid, $sid );
			return;
		}
		$list = array_merge( self::sessions( true ), array_slice( self::sessions( false ), 0, 20 ) );
		if ( ! user_can( $uid, 'wic_view_team' ) ) {
			$list = array_filter(
				$list,
				function ( $s ) use ( $uid ) {
					return (int) get_post_meta( $s->ID, '_wic_trainer', true ) === (int) $uid;
				}
			);
		}
		?>
		<h2 class="wic-h"><?php esc_html_e( 'Session rosters', 'wic-tp' ); ?></h2>
		<?php if ( ! $list ) : ?>
			<div class="wic-empty"><p><?php esc_html_e( 'No sessions yet. Sessions are scheduled under WIC Platform → Sessions.', 'wic-tp' ); ?></p></div>
			<?php
			return;
		endif;
		?>
		<div class="wic-table-wrap">
		<table class="wic-table">
			<thead><tr><th scope="col"><?php esc_html_e( 'Session', 'wic-tp' ); ?></th><th scope="col"><?php esc_html_e( 'When', 'wic-tp' ); ?></th><th scope="col"><?php esc_html_e( 'Booked', 'wic-tp' ); ?></th><th scope="col"><?php esc_html_e( 'Waiting', 'wic-tp' ); ?></th><th scope="col"><span class="screen-reader-text"><?php esc_html_e( 'Action', 'wic-tp' ); ?></span></th></tr></thead>
			<tbody>
			<?php foreach ( $list as $s ) : ?>
				<?php $m = self::meta( $s->ID ); ?>
				<tr>
					<td><?php echo esc_html( $s->post_title ); ?></td>
					<td><?php echo esc_html( self::when( $s->ID ) ); ?></td>
					<td><?php echo (int) self::booked_count( $s->ID ); ?><?php echo $m['capacity'] ? ' / ' . (int) $m['capacity'] : ''; ?></td>
					<td><?php echo (int) self::waiting_count( $s->ID ); ?></td>
					<td><a class="wic-btn wic-btn--small" href="<?php echo esc_url( wic_portal_url( 'rosters', array( 'session' => $s->ID ) ) ); ?>"><?php esc_html_e( 'Roster and attendance', 'wic-tp' ); ?><span class="screen-reader-text"> <?php echo esc_html( $s->post_title ); ?></span></a></td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		</div>
		<?php
	}

	private static function view_roster( $uid, $sid ) {
		$m    = self::meta( $sid );
		$rows = self::roster( $sid );
		?>
		<p><a href="<?php echo esc_url( wic_portal_url( 'rosters' ) ); ?>">← <?php esc_html_e( 'All sessions', 'wic-tp' ); ?></a></p>
		<h2 class="wic-h"><?php echo esc_html( get_the_title( $sid ) ); ?></h2>
		<p class="wic-meta"><?php echo esc_html( self::when( $sid ) ); ?><?php echo $m['place'] ? ' · ' . esc_html( $m['place'] ) : ''; ?><?php echo $m['course'] ? ' · ' . esc_html( sprintf( __( 'Attendance completes "%s"', 'wic-tp' ), get_the_title( $m['course'] ) ) ) : ' · ' . esc_html__( 'No linked course — attendance is recorded but writes no completion', 'wic-tp' ); ?></p>
		<?php if ( ! $rows ) : ?>
			<div class="wic-empty"><p><?php esc_html_e( 'Nobody has booked yet.', 'wic-tp' ); ?></p></div>
			<?php
			return;
		endif;
		?>
		<form method="post" action="<?php echo esc_url( WIC_E::post_url() ); ?>">
			<input type="hidden" name="action" value="wic_session_attendance">
			<input type="hidden" name="session" value="<?php echo (int) $sid; ?>">
			<?php wp_nonce_field( 'wic_attendance_' . $sid ); ?>
			<div class="wic-table-wrap">
			<table class="wic-table">
				<thead><tr><th scope="col"><?php esc_html_e( 'Name', 'wic-tp' ); ?></th><th scope="col"><?php esc_html_e( 'Clinic', 'wic-tp' ); ?></th><th scope="col"><?php esc_html_e( 'Status', 'wic-tp' ); ?></th><th scope="col"><?php esc_html_e( 'Attendance', 'wic-tp' ); ?></th></tr></thead>
				<tbody>
				<?php foreach ( $rows as $r ) : ?>
					<?php $u = get_userdata( $r->user_id ); ?>
					<tr>
						<td><?php echo esc_html( $u ? $u->display_name : '#' . $r->user_id ); ?></td>
						<td><?php echo esc_html( wic_user_clinic_name( $r->user_id ) ); ?></td>
						<td><?php echo self::status_badge( $r->status ); // phpcs:ignore WordPress.Security.EscapeOutput ?></td>
						<td>
							<?php if ( 'waitlist' === $r->status ) : ?>
								<span class="wic-meta"><?php esc_html_e( 'On the waiting list', 'wic-tp' ); ?></span>
							<?php else : ?>
								<fieldset class="wic-inline-form">
									<legend class="screen-reader-text"><?php echo esc_html( sprintf( __( 'Attendance for %s', 'wic-tp' ), $u ? $u->display_name : '' ) ); ?></legend>
									<label><input type="radio" name="att[<?php echo (int) $r->id; ?>]" value="attended" <?php checked( $r->status, 'attended' ); ?>> <?php esc_html_e( 'Attended', 'wic-tp' ); ?></label>
									<label><input type="radio" name="att[<?php echo (int) $r->id; ?>]" value="no_show" <?php checked( $r->status, 'no_show' ); ?>> <?php esc_html_e( 'Did not attend', 'wic-tp' ); ?></label>
									<label><input type="radio" name="att[<?php echo (int) $r->id; ?>]" value="booked" <?php checked( $r->status, 'booked' ); ?>> <?php esc_html_e( 'Not marked', 'wic-tp' ); ?></label>
								</fieldset>
							<?php endif; ?>
						</td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
			</div>
			<p><button type="submit" class="wic-btn wic-btn--primary"><?php esc_html_e( 'Save attendance', 'wic-tp' ); ?></button></p>
		</form>
		<?php
	}

	public static function handle_attendance() {
		global $wpdb;
		$sid = isset( $_POST['session'] ) ? absint( $_POST['session'] ) : 0;
		check_admin_referer( 'wic_attendance_' . $sid );
		$uid = get_current_user_id();
		if ( 'wic_session' !== get_post_type( $sid ) || ! self::can_manage( $uid, $sid ) ) {
			WIC_E::deny();
		}
		$m        = self::meta( $sid );
		$is_admin = user_can( $uid, 'wic_view_all' ) || $m['trainer'] === $uid;
		$att      = isset( $_POST['att'] ) ? (array) wp_unslash( $_POST['att'] ) : array();
		foreach ( $att as $rid => $status ) {
			$status = sanitize_key( $status );
			if ( ! in_array( $status, array( 'attended', 'no_show', 'booked' ), true ) ) {
				continue;
			}
			$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . wic_table( 'roster' ) . ' WHERE id = %d AND session_id = %d', absint( $rid ), $sid ) );
			if ( ! $row || 'waitlist' === $row->status || $row->status === $status ) {
				continue;
			}
			// Supervisors who are not the trainer may only mark their own people.
			if ( ! $is_admin && ! wic_can_see_user( $uid, $row->user_id ) ) {
				continue;
			}
			$wpdb->update( wic_table( 'roster' ), array( 'status' => $status, 'updated_at' => wic_now(), 'marked_by' => $uid ), array( 'id' => $row->id ) );
			wic_audit( 'session_attendance', 'session', $sid, array( 'user' => $row->user_id, 'status' => $status ) );
			if ( 'attended' === $status && $m['course'] && 'wic_course' === get_post_type( $m['course'] ) ) {
				WIC_Records::record_completion( (int) $row->user_id, $m['course'], WIC_Records::current_run( (int) $row->user_id, $m['course'] ), 100, 0, 'attendance' );
			}
			do_action( 'wic_session_attendance', (int) $row->user_id, $sid, $status );
		}
		WIC_Portal::back( 'rosters', 'attendance_saved', array( 'session' => $sid ) );
	}

	public static function person_section( $user_id, $viewer_id ) {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . wic_table( 'roster' ) . " WHERE user_id = %d AND status <> 'cancelled' ORDER BY booked_at DESC", $user_id ) );
		echo '<section class="wic-section"><h3 class="wic-h3">' . esc_html__( 'Sessions', 'wic-tp' ) . '</h3>';
		if ( ! $rows ) {
			echo '<p class="wic-meta">' . esc_html__( 'No session bookings.', 'wic-tp' ) . '</p></section>';
			return;
		}
		echo '<div class="wic-table-wrap"><table class="wic-table"><thead><tr><th scope="col">' . esc_html__( 'Session', 'wic-tp' ) . '</th><th scope="col">' . esc_html__( 'When', 'wic-tp' ) . '</th><th scope="col">' . esc_html__( 'Status', 'wic-tp' ) . '</th></tr></thead><tbody>';
		foreach ( $rows as $r ) {
			echo '<tr><td>' . esc_html( get_the_title( $r->session_id ) ) . '</td><td>' . esc_html( self::when( $r->session_id ) ) . '</td><td>' . self::status_badge( $r->status ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput
		}
		echo '</tbody></table></div></section>';
	}
}

add_action( 'wic_init', array( 'WIC_Sessions', 'init' ) );
add_action( 'wic_register_types', array( 'WIC_Sessions', 'register' ) );
