<?php
/**
 * "Ready for the job" — who is qualified, not who clicked through (Product Definition,
 * section 08).
 *
 * A WIC director does not ask "who ticked the boxes", they ask "who can I put on the
 * front desk tomorrow". This view answers that per person by putting every kind of
 * evidence side by side and giving one verdict:
 *
 *   - required courses complete and in date (the completion records, which already include
 *     classroom attendance, observed competency, outside training and test-out),
 *   - compliance requirements held (the requirement crosswalk and its gap rule),
 *   - observed competency checklists passed (latest observation per checklist),
 *   - classroom sessions attended where the course is taught in a classroom,
 *   - the Training Videos series and its confirmation, when that module is installed,
 *   - supervisor sign-off, only when the agency turns that on.
 *
 * Verdict: Ready, Not yet (with the exact missing items), or Expiring soon (ready now but
 * something runs out inside the warning window). Nothing is stored; it is derived on
 * every view, like every other status on the platform.
 */

defined( 'ABSPATH' ) || exit;

add_filter(
	'wic_agency_defaults',
	function ( $d ) {
		$d['ready_expiring_days']   = 30;
		$d['ready_include_videos']  = 1;
		$d['ready_require_signoff'] = 0;
		return $d;
	}
);

add_filter(
	'wic_agency_fields',
	function ( $f ) {
		$f['ready_expiring_days']   = array( __( 'Ready for the job: warn when something expires within (days)', 'wic-tp' ), 'number' );
		$f['ready_include_videos']  = array( __( 'Ready for the job: the Training Videos series and its confirmation count', 'wic-tp' ), 'checkbox' );
		$f['ready_require_signoff'] = array( __( 'Ready for the job: required online courses also need a supervisor sign-off', 'wic-tp' ), 'checkbox' );
		return $f;
	}
);

add_action( 'wic_init', array( 'WIC_Readiness', 'init' ) );

class WIC_Readiness {

	public static function init() {
		add_filter( 'wic_portal_views', array( __CLASS__, 'views' ) );
		add_filter( 'wic_portal_icon', array( __CLASS__, 'icon' ), 10, 2 );
		add_action( 'admin_post_wic_ready_export', array( __CLASS__, 'export' ) );
		add_action( 'wic_person_record_sections', array( __CLASS__, 'person_section' ), 5, 2 );
	}

	public static function views( $views ) {
		$views['ready'] = array(
			'label'    => __( 'Ready for the job', 'wic-tp' ),
			'group'    => 'team',
			'cap'      => 'wic_view_team',
			'callback' => array( __CLASS__, 'view' ),
			'order'    => 12,
		);
		return $views;
	}

	public static function icon( $icon, $key ) {
		return 'ready' === $key ? 'award' : $icon;
	}

	public static function verdict_label( $v ) {
		$l = array(
			'ready'    => __( 'Ready', 'wic-tp' ),
			'not_yet'  => __( 'Not yet', 'wic-tp' ),
			'expiring' => __( 'Expiring soon', 'wic-tp' ),
		);
		return isset( $l[ $v ] ) ? $l[ $v ] : $v;
	}

	public static function verdict_badge( $v ) {
		$cls = array( 'ready' => 'complete', 'not_yet' => 'overdue', 'expiring' => 'in_progress' );
		return '<span class="wic-badge wic-badge--' . esc_attr( isset( $cls[ $v ] ) ? $cls[ $v ] : 'not_started' ) . '">' . esc_html( self::verdict_label( $v ) ) . '</span>';
	}

	/** GMT expiry of a completion from the course's validity (null = never expires). */
	private static function course_expiry( $completion ) {
		$months = (int) get_post_meta( $completion->course_id, '_wic_validity_months', true );
		return $months > 0 ? gmdate( 'Y-m-d H:i:s', strtotime( $completion->completed_at . ' UTC +' . $months . ' months' ) ) : null;
	}

	private static function earliest( $a, $b ) {
		if ( ! $a ) {
			return $b;
		}
		if ( ! $b ) {
			return $a;
		}
		return $a < $b ? $a : $b;
	}

	/**
	 * Everything about one person's readiness.
	 *
	 * @return array verdict, missing (list of strings), expiring (list of strings), counts.
	 */
	public static function evaluate( $user_id ) {
		global $wpdb;
		$user_id  = (int) $user_id;
		$window   = max( 0, (int) wic_setting( 'ready_expiring_days' ) );
		$soon     = gmdate( 'Y-m-d H:i:s', time() + $window * DAY_IN_SECONDS );
		$signoff  = (int) wic_setting( 'ready_require_signoff' ) && class_exists( 'WIC_Signoff' );
		$missing  = array();
		$expiring = array();
		$counts   = array(
			'courses_done'  => 0,
			'courses_total' => 0,
			'reqs_met'      => 0,
			'reqs_total'    => 0,
			'observed_pass' => 0,
			'observed_open' => 0,
			'attended'      => 0,
			'videos'        => '',
			'signed'        => 0,
		);

		// 1. Required courses, complete and in date.
		$required_courses = array();
		foreach ( WIC_Records::user_assignments( $user_id ) as $a ) {
			if ( empty( $a['required'] ) || 'not_applicable' === $a['status'] ) {
				continue;
			}
			$required_courses[ $a['course_id'] ] = $a;
			$counts['courses_total']++;
			if ( 'complete' === $a['status'] ) {
				$counts['courses_done']++;
				$exp = self::course_expiry( $a['completion'] );
				if ( $exp && $exp <= $soon ) {
					/* translators: 1: course, 2: date */
					$expiring[] = sprintf( __( 'Course "%1$s" expires %2$s', 'wic-tp' ), $a['title'], wic_format_date( $exp ) );
				}
				if ( $signoff && 'online' === (string) $a['completion']->source && ! WIC_Signoff::for_completion( $a['completion']->id ) ) {
					/* translators: %s: course */
					$missing[] = sprintf( __( 'Supervisor sign-off for "%s"', 'wic-tp' ), $a['title'] );
				}
			} elseif ( 'expired' === $a['status'] ) {
				/* translators: 1: course, 2: date */
				$missing[] = sprintf( __( 'Course "%1$s" expired %2$s — needs renewing', 'wic-tp' ), $a['title'], wic_format_date( self::course_expiry( $a['completion'] ) ) );
			} else {
				/* translators: 1: course, 2: status */
				$line = sprintf( __( 'Course "%1$s" (%2$s)', 'wic-tp' ), $a['title'], wic_status_label( $a['status'] ) );
				if ( ! empty( $a['progress'] ) ) {
					/* translators: %d: percent */
					$line .= ' ' . sprintf( __( '%d%% through', 'wic-tp' ), (int) $a['progress'] );
				}
				$missing[] = $line;
			}
			if ( class_exists( 'WIC_Signoff' ) && ! empty( $a['completion'] ) && WIC_Signoff::for_completion( $a['completion']->id ) ) {
				$counts['signed']++;
			}
		}

		// 2. Classroom sessions: attendance for required courses taught in a classroom.
		if ( class_exists( 'WIC_Sessions' ) ) {
			$roster = $wpdb->get_results( $wpdb->prepare( 'SELECT session_id, status FROM ' . wic_table( 'roster' ) . ' WHERE user_id = %d', $user_id ) );
			$booked = array();
			foreach ( $roster as $r ) {
				if ( 'attended' === $r->status ) {
					$counts['attended']++;
				}
				$course = (int) get_post_meta( $r->session_id, '_wic_course', true );
				if ( $course && in_array( $r->status, array( 'booked', 'waitlist' ), true ) ) {
					$booked[ $course ] = (int) $r->session_id;
				}
			}
			foreach ( $required_courses as $cid => $a ) {
				if ( in_array( $a['status'], array( 'complete', 'expired' ), true ) ) {
					continue;
				}
				$has_sessions = (bool) $wpdb->get_var( $wpdb->prepare( "SELECT p.ID FROM {$wpdb->posts} p JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = '_wic_course' WHERE p.post_type = 'wic_session' AND p.post_status = 'publish' AND m.meta_value = %d LIMIT 1", $cid ) );
				if ( ! $has_sessions ) {
					continue;
				}
				// A course with online slides can be finished either way; the course line already
				// says it is missing, so only a classroom-only course or a booking is worth adding.
				$online = (bool) WIC_Content::flat_slides( $cid );
				if ( $online && ! isset( $booked[ $cid ] ) ) {
					continue;
				}
				if ( isset( $booked[ $cid ] ) ) {
					/* translators: 1: course, 2: session date */
					$missing[] = sprintf( __( 'Classroom session for "%1$s" — booked for %2$s, not yet attended', 'wic-tp' ), $a['title'], WIC_Sessions::when( $booked[ $cid ] ) );
				} else {
					/* translators: %s: course */
					$missing[] = sprintf( __( 'Classroom session for "%s" — not booked', 'wic-tp' ), $a['title'] );
				}
			}
		}

		// 3. Compliance requirements held now.
		if ( class_exists( 'WIC_Requirements' ) ) {
			foreach ( WIC_Requirements::all() as $req ) {
				if ( ! WIC_Requirements::applies_to( $req->ID, $user_id ) ) {
					continue;
				}
				$counts['reqs_total']++;
				$ev = WIC_Requirements::evidence( $req->ID, $user_id );
				if ( ! $ev ) {
					/* translators: %s: requirement */
					$missing[] = sprintf( __( 'Requirement "%s" not met', 'wic-tp' ), $req->post_title );
					continue;
				}
				$counts['reqs_met']++;
				$months = WIC_Requirements::months( $req->ID );
				$exp    = self::course_expiry( $ev );
				if ( $months > 0 ) {
					$exp = self::earliest( $exp, gmdate( 'Y-m-d H:i:s', strtotime( $ev->completed_at . ' UTC +' . $months . ' months' ) ) );
				}
				if ( $exp && $exp <= $soon ) {
					/* translators: 1: requirement, 2: date */
					$expiring[] = sprintf( __( 'Requirement "%1$s" runs out %2$s', 'wic-tp' ), $req->post_title, wic_format_date( $exp ) );
				}
			}
		}

		// 4. Observed competency: the latest observation on each checklist counts.
		if ( class_exists( 'WIC_Competency' ) ) {
			$latest = array();
			foreach ( WIC_Competency::for_user( $user_id ) as $row ) {
				if ( ! isset( $latest[ (int) $row->checklist_id ] ) ) {
					$latest[ (int) $row->checklist_id ] = $row; // for_user() is newest first.
				}
			}
			foreach ( $latest as $row ) {
				if ( 'pass' === $row->result ) {
					$counts['observed_pass']++;
				} else {
					$counts['observed_open']++;
					/* translators: 1: checklist, 2: date */
					$missing[] = sprintf( __( 'Observed competency "%1$s" — not yet competent (%2$s)', 'wic-tp' ), $row->checklist_title, wic_format_date( $row->created_at ) );
				}
			}
			// A checklist whose pass completes a required course and has never been observed.
			foreach ( $required_courses as $cid => $a ) {
				if ( in_array( $a['status'], array( 'complete' ), true ) ) {
					continue;
				}
				foreach ( get_posts( array( 'post_type' => 'wic_checklist', 'post_status' => 'publish', 'posts_per_page' => 5, 'meta_key' => '_wic_course', 'meta_value' => (int) $cid, 'fields' => 'ids' ) ) as $ck ) {
					if ( ! isset( $latest[ (int) $ck ] ) ) {
						/* translators: %s: checklist */
						$missing[] = sprintf( __( 'Observed competency "%s" — not yet observed', 'wic-tp' ), get_the_title( $ck ) );
					}
				}
			}
		}

		// 5. Training Videos series and its confirmation, if that module is present.
		if ( class_exists( 'WIC_Training_Videos' ) && (int) wic_setting( 'ready_include_videos' ) ) {
			$sum = WIC_Training_Videos::summary( $user_id );
			if ( $sum['total'] > 0 ) {
				$counts['videos'] = $sum['done'] . '/' . $sum['total'];
				if ( ! $sum['all'] ) {
					/* translators: 1: done, 2: total */
					$missing[] = sprintf( __( 'Training videos: %1$d of %2$d complete', 'wic-tp' ), $sum['done'], $sum['total'] );
				}
				if ( (int) wic_setting( 'tv_confirm_on' ) && ! WIC_Training_Videos::confirmation( $user_id ) ) {
					$missing[] = __( 'Training Confirmation form not submitted', 'wic-tp' );
					$counts['videos'] .= ' ' . __( '(not confirmed)', 'wic-tp' );
				}
			}
		}

		$result = array(
			'verdict'  => $missing ? 'not_yet' : ( $expiring ? 'expiring' : 'ready' ),
			'missing'  => array_values( array_unique( $missing ) ),
			'expiring' => $expiring,
			'counts'   => $counts,
		);
		/** Other evidence (licences, background checks) can add missing/expiring items here. */
		$result = apply_filters( 'wic_readiness', $result, $user_id );
		if ( ! empty( $result['missing'] ) ) {
			$result['verdict'] = 'not_yet';
		}
		return $result;
	}

	/** Rows for the viewer's scope, optionally one clinic / one verdict. Not-yet first. */
	public static function rows( $viewer, $clinic = '', $verdict = '' ) {
		$rows = array();
		foreach ( WIC_Assign::people_in_scope( $viewer, $clinic ) as $u ) {
			$e = self::evaluate( $u->ID );
			if ( $verdict && $verdict !== $e['verdict'] ) {
				continue;
			}
			$rows[] = array( 'user' => $u ) + $e;
		}
		$rank = array( 'not_yet' => 0, 'expiring' => 1, 'ready' => 2 );
		usort(
			$rows,
			function ( $a, $b ) use ( $rank ) {
				return $rank[ $a['verdict'] ] - $rank[ $b['verdict'] ] ?: strcasecmp( $a['user']->display_name, $b['user']->display_name );
			}
		);
		return $rows;
	}

	private static function args() {
		// phpcs:disable WordPress.Security.NonceVerification
		$clinic  = isset( $_REQUEST['clinic'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['clinic'] ) ) : '';
		$verdict = isset( $_REQUEST['verdict'] ) ? sanitize_key( $_REQUEST['verdict'] ) : '';
		// phpcs:enable
		return array( $clinic, in_array( $verdict, array( 'ready', 'not_yet', 'expiring' ), true ) ? $verdict : '' );
	}

	public static function view( $uid ) {
		list( $clinic, $verdict ) = self::args();
		$all   = self::rows( $uid, $clinic );
		$tally = array_count_values( wp_list_pluck( $all, 'verdict' ) );
		$rows  = $verdict ? array_values(
			array_filter(
				$all,
				function ( $r ) use ( $verdict ) {
					return $r['verdict'] === $verdict;
				}
			)
		) : $all;
		$export = wp_nonce_url( add_query_arg( array( 'action' => 'wic_ready_export', 'clinic' => $clinic, 'verdict' => $verdict ), admin_url( 'admin-post.php' ) ), 'wic_ready_export' );
		?>
		<h2 class="wic-h"><?php esc_html_e( 'Ready for the job', 'wic-tp' ); ?></h2>
		<p class="wic-help"><?php echo esc_html( sprintf( __( 'Who is qualified to do the work, not who clicked through. Each person is checked against their required courses (in date), the requirements that apply to them, observed competency, classroom attendance and the training videos. "Expiring soon" means ready now, but something runs out within %d days.', 'wic-tp' ), (int) wic_setting( 'ready_expiring_days' ) ) ); ?></p>

		<div class="wic-stats">
			<div class="wic-stat"><span class="wic-stat__n"><?php echo (int) ( isset( $tally['ready'] ) ? $tally['ready'] : 0 ); ?></span><span class="wic-stat__l"><?php esc_html_e( 'Ready', 'wic-tp' ); ?></span></div>
			<div class="wic-stat"><span class="wic-stat__n"><?php echo (int) ( isset( $tally['expiring'] ) ? $tally['expiring'] : 0 ); ?></span><span class="wic-stat__l"><?php esc_html_e( 'Expiring soon', 'wic-tp' ); ?></span></div>
			<div class="wic-stat"><span class="wic-stat__n"><?php echo (int) ( isset( $tally['not_yet'] ) ? $tally['not_yet'] : 0 ); ?></span><span class="wic-stat__l"><?php esc_html_e( 'Not yet', 'wic-tp' ); ?></span></div>
		</div>

		<form method="get" class="wic-form wic-form--inline wic-filterbar" action="<?php echo esc_url( wic_page_url( 'portal' ) ); ?>">
			<input type="hidden" name="view" value="ready">
			<?php WIC_Reports::page_id_field(); ?>
			<?php WIC_Reports::clinic_field( $clinic, 'wic-ready-clinic' ); ?>
			<div class="wic-field">
				<label for="wic-ready-verdict"><?php esc_html_e( 'Show', 'wic-tp' ); ?></label>
				<select id="wic-ready-verdict" name="verdict">
					<option value=""><?php esc_html_e( 'Everyone', 'wic-tp' ); ?></option>
					<?php foreach ( array( 'not_yet', 'expiring', 'ready' ) as $v ) : ?>
						<option value="<?php echo esc_attr( $v ); ?>" <?php selected( $verdict, $v ); ?>><?php echo esc_html( self::verdict_label( $v ) ); ?></option>
					<?php endforeach; ?>
				</select>
			</div>
			<button type="submit" class="wic-btn"><?php esc_html_e( 'Filter', 'wic-tp' ); ?></button>
		</form>
		<p class="wic-toolbar"><span><a class="wic-btn wic-btn--small" href="<?php echo esc_url( $export ); ?>"><?php esc_html_e( 'Download spreadsheet (CSV)', 'wic-tp' ); ?></a> <a class="wic-btn wic-btn--small" href="<?php echo esc_url( WIC_Actions::grid_url( $clinic ) ); ?>"><?php esc_html_e( 'Download grid: everyone × every course (CSV)', 'wic-tp' ); ?></a></span></p>

		<?php if ( ! $rows ) : ?>
			<div class="wic-empty"><p><?php esc_html_e( 'Nobody matches.', 'wic-tp' ); ?></p></div>
			<?php
			return;
		endif;
		?>
		<div class="wic-table-wrap">
		<table class="wic-table wic-ready" data-wic-sortable>
			<thead><tr>
				<th scope="col"><?php esc_html_e( 'Name', 'wic-tp' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Clinic', 'wic-tp' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Verdict', 'wic-tp' ); ?></th>
				<th scope="col"><?php esc_html_e( 'What is missing or running out', 'wic-tp' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Required courses', 'wic-tp' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Requirements', 'wic-tp' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Observed', 'wic-tp' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Signed off', 'wic-tp' ); ?></th>
			</tr></thead>
			<tbody>
			<?php foreach ( $rows as $r ) : ?>
				<?php $c = $r['counts']; ?>
				<tr>
					<td><?php echo WIC_Reports::person_link( $r['user'] ); // phpcs:ignore ?></td>
					<td><?php echo esc_html( wic_user_clinic_name( $r['user']->ID ) ); ?></td>
					<td data-sort="<?php echo esc_attr( $r['verdict'] ); ?>"><?php echo self::verdict_badge( $r['verdict'] ); // phpcs:ignore ?></td>
					<td>
						<?php if ( $r['missing'] || $r['expiring'] ) : ?>
							<ul class="wic-ready-list">
								<?php foreach ( $r['missing'] as $m ) : ?><li><?php echo esc_html( $m ); ?></li><?php endforeach; ?>
								<?php foreach ( $r['expiring'] as $m ) : ?><li class="wic-meta"><?php echo esc_html( $m ); ?></li><?php endforeach; ?>
							</ul>
						<?php else : ?>
							—
						<?php endif; ?>
					</td>
					<td data-sort="<?php echo (int) $c['courses_done']; ?>"><?php echo (int) $c['courses_done']; ?> / <?php echo (int) $c['courses_total']; ?></td>
					<td><?php echo (int) $c['reqs_met']; ?> / <?php echo (int) $c['reqs_total']; ?></td>
					<td><?php echo (int) $c['observed_pass']; ?><?php echo $c['observed_open'] ? ' <span class="wic-meta">(' . esc_html( sprintf( __( '%d not yet', 'wic-tp' ), $c['observed_open'] ) ) . ')</span>' : ''; ?></td>
					<td><?php echo (int) $c['signed']; ?></td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		</div>
		<?php
	}

	public static function export() {
		check_admin_referer( 'wic_ready_export' );
		if ( ! current_user_can( 'wic_view_team' ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'wic-tp' ), '', array( 'response' => 403 ) );
		}
		list( $clinic, $verdict ) = self::args();
		$out = array( array( 'Name', 'Email', 'Staff number', 'Clinic', 'Group', 'Verdict', 'Missing', 'Expiring soon', 'Required courses complete', 'Required courses', 'Requirements met', 'Requirements applying', 'Competencies passed', 'Competencies not yet', 'Sessions attended', 'Training videos', 'Courses signed off' ) );
		foreach ( self::rows( get_current_user_id(), $clinic, $verdict ) as $r ) {
			$u     = $r['user'];
			$c     = $r['counts'];
			$out[] = array( $u->display_name, $u->user_email, get_user_meta( $u->ID, 'wic_staff_number', true ), wic_user_clinic_name( $u->ID ), wic_group_label( wic_user_group( $u->ID ) ), self::verdict_label( $r['verdict'] ), implode( '; ', $r['missing'] ), implode( '; ', $r['expiring'] ), $c['courses_done'], $c['courses_total'], $c['reqs_met'], $c['reqs_total'], $c['observed_pass'], $c['observed_open'], $c['attended'], $c['videos'], $c['signed'] );
		}
		wic_audit( 'export', 'report', 0, array( 'type' => 'ready', 'clinic' => $clinic, 'verdict' => $verdict ) );
		wic_send_csv( 'ready-for-the-job-' . gmdate( 'Y-m-d' ) . '.csv', $out );
	}

	/** Top of the person record: the verdict and what is missing. */
	public static function person_section( $user_id, $viewer_id ) {
		if ( ! user_can( $viewer_id, 'wic_view_team' ) || ! wic_can_see_user( $viewer_id, $user_id ) || ! user_can( $user_id, 'wic_learn' ) ) {
			return;
		}
		$e = self::evaluate( $user_id );
		?>
		<section class="wic-section" aria-labelledby="wic-pr-ready-h">
			<h3 class="wic-h3" id="wic-pr-ready-h"><?php esc_html_e( 'Ready for the job', 'wic-tp' ); ?> <?php echo self::verdict_badge( $e['verdict'] ); // phpcs:ignore ?></h3>
			<?php if ( $e['missing'] || $e['expiring'] ) : ?>
				<ul class="wic-list">
					<?php foreach ( $e['missing'] as $m ) : ?><li><?php echo esc_html( $m ); ?></li><?php endforeach; ?>
					<?php foreach ( $e['expiring'] as $m ) : ?><li class="wic-meta"><?php echo esc_html( $m ); ?></li><?php endforeach; ?>
				</ul>
			<?php else : ?>
				<p class="wic-help"><?php esc_html_e( 'Everything required is complete and in date.', 'wic-tp' ); ?></p>
			<?php endif; ?>
		</section>
		<?php
	}
}
