<?php
/**
 * Supervisor sign-off on a completed course (Product Definition, sections 02 and 08).
 *
 * A completion says the person got through the course; a sign-off says their supervisor
 * has seen it and is satisfied. The sign-off never changes the completion itself — it is
 * a separate, dated row against that completion, with who signed and an optional note,
 * and it is written to the audit log. Withdrawing one adds another row, so the history of
 * who said what, and when, is never lost.
 *
 * Shown on the person record, the transcript, "Ready for the job" and the "Sign off
 * training" team view.
 */

defined( 'ABSPATH' ) || exit;

add_filter(
	'wic_table_sql',
	function ( $sql, $c ) {
		$sql[] = 'CREATE TABLE ' . wic_table( 'course_signoffs' ) . " (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  completion_id bigint(20) unsigned NOT NULL,
  user_id bigint(20) unsigned NOT NULL,
  course_id bigint(20) unsigned NOT NULL,
  supervisor_id bigint(20) unsigned NOT NULL,
  supervisor_name varchar(200) NOT NULL DEFAULT '',
  status varchar(20) NOT NULL DEFAULT 'signed',
  note text NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY completion_id (completion_id),
  KEY user_id (user_id)
) $c;";
		return $sql;
	},
	10,
	2
);

add_action( 'wic_init', array( 'WIC_Signoff', 'init' ) );

class WIC_Signoff {

	public static function init() {
		add_filter( 'wic_portal_views', array( __CLASS__, 'views' ) );
		add_filter( 'wic_flash_messages', array( __CLASS__, 'messages' ) );
		add_filter( 'wic_portal_icon', array( __CLASS__, 'icon' ), 10, 2 );
		add_filter( 'wic_describe', array( __CLASS__, 'describe' ), 10, 3 );
		add_action( 'admin_post_wic_course_signoff', array( __CLASS__, 'handle' ) );
		add_action( 'wic_person_record_sections', array( __CLASS__, 'person_section' ), 22, 2 );
	}

	/* ------------------------------------------------------------------ */
	/* Records                                                            */
	/* ------------------------------------------------------------------ */

	/** The current sign-off for a completion (latest row), or null when none or withdrawn. */
	public static function for_completion( $completion_id ) {
		global $wpdb;
		static $cache = array();
		$completion_id = (int) $completion_id;
		if ( ! $completion_id ) {
			return null;
		}
		if ( ! array_key_exists( $completion_id, $cache ) ) {
			$row                     = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . wic_table( 'course_signoffs' ) . ' WHERE completion_id = %d ORDER BY id DESC LIMIT 1', $completion_id ) );
			$cache[ $completion_id ] = $row && 'signed' === $row->status ? $row : null;
		}
		return $cache[ $completion_id ];
	}

	/** Every sign-off row a person has, keyed by completion (latest wins). */
	public static function for_user( $user_id ) {
		global $wpdb;
		$out = array();
		foreach ( $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . wic_table( 'course_signoffs' ) . ' WHERE user_id = %d ORDER BY id ASC', $user_id ) ) as $r ) {
			$out[ (int) $r->completion_id ] = $r;
		}
		return array_filter(
			$out,
			function ( $r ) {
				return 'signed' === $r->status;
			}
		);
	}

	public static function completion( $completion_id ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . wic_table( 'completions' ) . ' WHERE id = %d', $completion_id ) );
	}

	/**
	 * Only someone who can see the person, and who is not the person, may sign off.
	 * Supervisors sign for their own people; administrators for anyone in their agency.
	 */
	public static function can_sign( $viewer_id, $user_id ) {
		return (int) $viewer_id !== (int) $user_id && user_can( $viewer_id, 'wic_view_team' ) && wic_can_see_user( $viewer_id, $user_id );
	}

	public static function sign( $completion, $note, $status = 'signed' ) {
		global $wpdb;
		$me = wp_get_current_user();
		$wpdb->insert(
			wic_table( 'course_signoffs' ),
			array(
				'completion_id'   => (int) $completion->id,
				'user_id'         => (int) $completion->user_id,
				'course_id'       => (int) $completion->course_id,
				'supervisor_id'   => (int) $me->ID,
				'supervisor_name' => $me->display_name,
				'status'          => 'withdrawn' === $status ? 'withdrawn' : 'signed',
				'note'            => $note,
				'created_at'      => wic_now(),
			)
		);
		$id = (int) $wpdb->insert_id;
		wic_audit(
			'withdrawn' === $status ? 'course_signoff_withdrawn' : 'course_signoff',
			'completion',
			$completion->id,
			array( 'user' => (int) $completion->user_id, 'course' => (int) $completion->course_id, 'note' => $note )
		);
		if ( 'withdrawn' !== $status ) {
			/* translators: 1: supervisor, 2: course */
			WIC_Notify::event( (int) $completion->user_id, 'signoff', $id, sprintf( __( '%1$s signed off your completion of "%2$s".', 'wic-tp' ), $me->display_name, get_the_title( $completion->course_id ) ), false );
		}
		do_action( 'wic_course_signoff', $id, $completion, $status );
		return $id;
	}

	/** Adds the sign-off to every described assignment, so any view can show it. */
	public static function describe( $d, $user_id, $a ) {
		$d['signoff'] = ! empty( $d['completion'] ) ? self::for_completion( $d['completion']->id ) : null;
		return $d;
	}

	/* ------------------------------------------------------------------ */
	/* Handler                                                            */
	/* ------------------------------------------------------------------ */

	public static function handle() {
		$cid = isset( $_POST['completion'] ) ? absint( $_POST['completion'] ) : 0;
		check_admin_referer( 'wic_course_signoff_' . $cid );
		$c = self::completion( $cid );
		if ( ! $c || ! self::can_sign( get_current_user_id(), $c->user_id ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'wic-tp' ), '', array( 'response' => 403 ) );
		}
		$status = isset( $_POST['withdraw'] ) ? 'withdrawn' : 'signed';
		$note   = isset( $_POST['note'] ) ? sanitize_textarea_field( wp_unslash( $_POST['note'] ) ) : '';
		if ( 'signed' === $status && self::for_completion( $cid ) ) {
			self::back( 'signoff_already' );
		}
		self::sign( $c, $note, $status );
		self::back( 'withdrawn' === $status ? 'signoff_withdrawn' : 'signoff_saved' );
	}

	/** Back to wherever the form was, defaulting to the sign-off list. */
	private static function back( $msg ) {
		$view = isset( $_POST['return'] ) ? sanitize_key( $_POST['return'] ) : 'signoffs';
		$args = array();
		if ( ! empty( $_POST['return_user'] ) ) {
			$args['user'] = absint( $_POST['return_user'] );
		}
		WIC_Portal::back( $view, $msg, $args );
	}

	/* ------------------------------------------------------------------ */
	/* Screens                                                            */
	/* ------------------------------------------------------------------ */

	public static function views( $views ) {
		$views['signoffs'] = array(
			'label'    => __( 'Sign off training', 'wic-tp' ),
			'group'    => 'team',
			'cap'      => 'wic_view_team',
			'callback' => array( __CLASS__, 'view' ),
			'order'    => 13,
			'badge'    => function ( $uid ) {
				return count( self::pending( $uid ) );
			},
		);
		return $views;
	}

	public static function icon( $icon, $key ) {
		return 'signoffs' === $key ? 'check' : $icon;
	}

	public static function messages( $m ) {
		$m['signoff_saved']     = __( 'Signed off. The person has been told, and the sign-off is on their record.', 'wic-tp' );
		$m['signoff_withdrawn'] = __( 'Sign-off withdrawn. The earlier sign-off stays in the history.', 'wic-tp' );
		$m['signoff_already']   = __( 'That completion was already signed off.', 'wic-tp' );
		return $m;
	}

	/**
	 * Online completions in the viewer's scope that nobody has signed off yet, newest first.
	 * Classroom, competency and imported completions already carry a trainer's or
	 * observer's name, so only online ones wait for a supervisor.
	 */
	public static function pending( $viewer ) {
		global $wpdb;
		static $cache = array();
		if ( isset( $cache[ $viewer ] ) ) {
			return $cache[ $viewer ];
		}
		$ids = array_diff( wic_scope_user_ids( $viewer ), array( (int) $viewer ) );
		$out = array();
		if ( $ids ) {
			$in   = implode( ',', array_map( 'intval', $ids ) );
			$rows = $wpdb->get_results( 'SELECT c.* FROM ' . wic_table( 'completions' ) . " c WHERE c.user_id IN ($in) AND c.source = 'online' ORDER BY c.completed_at DESC LIMIT 500" ); // phpcs:ignore WordPress.DB.PreparedSQL
			foreach ( $rows as $c ) {
				if ( 'active' === wic_user_status( $c->user_id ) && ! self::for_completion( $c->id ) ) {
					$out[] = $c;
				}
			}
		}
		$cache[ $viewer ] = $out;
		return $out;
	}

	/** The sign-off control for one completion: a form, or who signed and when. */
	public static function control( $completion, $viewer, $return, $return_user = 0 ) {
		$s = self::for_completion( $completion->id );
		ob_start();
		if ( $s ) {
			echo '<span class="wic-badge wic-badge--complete">' . esc_html__( 'Signed off', 'wic-tp' ) . '</span> ';
			/* translators: 1: supervisor, 2: date */
			echo '<span class="wic-meta">' . esc_html( sprintf( __( '%1$s, %2$s', 'wic-tp' ), $s->supervisor_name, wic_format_date( $s->created_at ) ) ) . '</span>';
			if ( $s->note ) {
				echo '<br><span class="wic-meta">' . esc_html( $s->note ) . '</span>';
			}
			if ( self::can_sign( $viewer, $completion->user_id ) ) {
				?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="wic-inline-form">
					<input type="hidden" name="action" value="wic_course_signoff">
					<input type="hidden" name="completion" value="<?php echo (int) $completion->id; ?>">
					<input type="hidden" name="withdraw" value="1">
					<input type="hidden" name="return" value="<?php echo esc_attr( $return ); ?>">
					<input type="hidden" name="return_user" value="<?php echo (int) $return_user; ?>">
					<?php wp_nonce_field( 'wic_course_signoff_' . $completion->id ); ?>
					<button type="submit" class="wic-btn wic-btn--small" data-wic-confirm="<?php esc_attr_e( 'Withdraw this sign-off? It stays in the history.', 'wic-tp' ); ?>"><?php esc_html_e( 'Withdraw', 'wic-tp' ); ?></button>
				</form>
				<?php
			}
		} elseif ( self::can_sign( $viewer, $completion->user_id ) ) {
			$fid = 'wic-so-' . (int) $completion->id;
			?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="wic-inline-form wic-signoff-form">
				<input type="hidden" name="action" value="wic_course_signoff">
				<input type="hidden" name="completion" value="<?php echo (int) $completion->id; ?>">
				<input type="hidden" name="return" value="<?php echo esc_attr( $return ); ?>">
				<input type="hidden" name="return_user" value="<?php echo (int) $return_user; ?>">
				<?php wp_nonce_field( 'wic_course_signoff_' . $completion->id ); ?>
				<label for="<?php echo esc_attr( $fid ); ?>" class="screen-reader-text"><?php esc_html_e( 'Note (optional)', 'wic-tp' ); ?></label>
				<input type="text" id="<?php echo esc_attr( $fid ); ?>" name="note" maxlength="500" placeholder="<?php esc_attr_e( 'Note (optional)', 'wic-tp' ); ?>">
				<button type="submit" class="wic-btn wic-btn--small wic-btn--primary"><?php esc_html_e( 'Sign off', 'wic-tp' ); ?><span class="screen-reader-text"> <?php echo esc_html( get_the_title( $completion->course_id ) ); ?></span></button>
			</form>
			<?php
		} else {
			echo '<span class="wic-meta">' . esc_html__( 'Not signed off', 'wic-tp' ) . '</span>';
		}
		return ob_get_clean();
	}

	public static function view( $uid ) {
		$rows = self::pending( $uid );
		?>
		<h2 class="wic-h"><?php esc_html_e( 'Sign off training', 'wic-tp' ); ?></h2>
		<p class="wic-help"><?php esc_html_e( 'Online courses your people have completed that nobody has signed off yet. Signing off says you have checked the completion; it does not change the completion itself. Every sign-off is dated, named and kept in the audit log.', 'wic-tp' ); ?></p>
		<?php if ( ! $rows ) : ?>
			<div class="wic-empty wic-empty--good"><p><?php esc_html_e( 'Nothing waiting for your sign-off.', 'wic-tp' ); ?></p></div>
			<?php
			return;
		endif;
		?>
		<div class="wic-table-wrap">
		<table class="wic-table" data-wic-sortable>
			<thead><tr>
				<th scope="col"><?php esc_html_e( 'Name', 'wic-tp' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Course', 'wic-tp' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Completed', 'wic-tp' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Score', 'wic-tp' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Sign-off', 'wic-tp' ); ?></th>
			</tr></thead>
			<tbody>
			<?php foreach ( $rows as $c ) : ?>
				<?php $u = get_userdata( $c->user_id ); ?>
				<?php
				if ( ! $u ) {
					continue;
				}
				?>
				<tr>
					<td><?php echo WIC_Reports::person_link( $u ); // phpcs:ignore ?></td>
					<td><?php echo esc_html( get_the_title( $c->course_id ) ); ?></td>
					<td data-sort="<?php echo esc_attr( $c->completed_at ); ?>"><?php echo esc_html( wic_format_date( $c->completed_at ) ); ?></td>
					<td><?php echo (int) $c->score; ?>%</td>
					<td><?php echo self::control( $c, $uid, 'signoffs' ); // phpcs:ignore -- escaped inside. ?></td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		</div>
		<?php
	}

	/** On the person record: every online completion with its sign-off, and the form. */
	public static function person_section( $user_id, $viewer_id ) {
		global $wpdb;
		if ( ! wic_can_see_user( $viewer_id, $user_id ) ) {
			return;
		}
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . wic_table( 'completions' ) . " WHERE user_id = %d AND source = 'online' ORDER BY completed_at DESC LIMIT 100", $user_id ) );
		if ( ! $rows ) {
			return;
		}
		?>
		<section class="wic-section" aria-labelledby="wic-pr-so-h">
			<h3 class="wic-h3" id="wic-pr-so-h"><?php esc_html_e( 'Supervisor sign-off', 'wic-tp' ); ?></h3>
			<div class="wic-table-wrap">
			<table class="wic-table">
				<thead><tr>
					<th scope="col"><?php esc_html_e( 'Course', 'wic-tp' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Completed', 'wic-tp' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Sign-off', 'wic-tp' ); ?></th>
				</tr></thead>
				<tbody>
				<?php foreach ( $rows as $c ) : ?>
					<tr>
						<td><?php echo esc_html( get_the_title( $c->course_id ) ); ?></td>
						<td><?php echo esc_html( wic_format_date( $c->completed_at ) ); ?></td>
						<td><?php echo self::control( $c, $viewer_id, 'person', $user_id ); // phpcs:ignore -- escaped inside. ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
			</div>
		</section>
		<?php
	}
}
