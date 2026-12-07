<?php
/**
 * Notice settings (the reminder → alert → escalation chain, the weekly digest) and the
 * "Notices sent" log: every queued notice with its recipient and send result.
 */

defined( 'ABSPATH' ) || exit;

add_filter(
	'wic_agency_defaults',
	function ( $d ) {
		return $d + array(
			'email_delivery'           => 'summary',
			'chain_alert_days'         => 3,
			'chain_escalate_days'      => 10,
			'decision_retention_years' => 0,
		);
	}
);

add_filter(
	'wic_agency_fields',
	function ( $f ) {
		return $f + array(
			'email_delivery'           => array( __( 'Email delivery', 'wic-tp' ), array( 'select', array( 'summary' => __( 'Weekly summary (default)', 'wic-tp' ), 'each' => __( 'Every event', 'wic-tp' ) ) ), __( 'Weekly summary: due-soon, overdue and alert emails are gathered into one email each Monday. Every event: an email for each as it happens. Each person can change this for themselves under Notifications. Set-password links, registration and approval notices always go at once, and portal notifications always appear straight away.', 'wic-tp' ) ),
			'chain_alert_days'         => array( __( 'Alert the supervisor this many days after a due date is missed', 'wic-tp' ), 'number', __( 'The learner is reminded on the due date. 0 = never alert.', 'wic-tp' ) ),
			'chain_escalate_days'      => array( __( 'Escalate to administrators this many days after a missed due date', 'wic-tp' ), 'number', __( '0 = never escalate.', 'wic-tp' ) ),
			'decision_retention_years' => array( __( 'Records retention period (years after an account is closed)', 'wic-tp' ), 'number', __( 'Open decision: how long records are kept is agency policy, not a technical choice. 0 = keep everything. When set, closed accounts past the period are listed for review and can be anonymised one at a time; completion records are never deleted.', 'wic-tp' ) ),
		);
	}
);

add_action(
	'wic_init',
	function () {
		WIC_Notice_Log::init();
	}
);

class WIC_Notice_Log {

	const TYPES = array( 'due_soon', 'overdue', 'reminder', 'overdue_alert', 'overdue_escalate', 'escalation', 'approval_waiting', 'weekly_digest', 'session_recording', 'help_ticket', 'help_reply' );

	public static function init() {
		add_filter( 'wic_portal_views', array( __CLASS__, 'views' ) );
		add_action( 'admin_post_wic_digest_pref', array( __CLASS__, 'digest_pref' ) );
		add_filter(
			'wic_flash_messages',
			function ( $m ) {
				return $m + array( 'digest_saved' => __( 'Email preference saved.', 'wic-tp' ) );
			}
		);
	}

	public static function views( $views ) {
		$views['notices'] = array(
			'label'    => __( 'Notices sent', 'wic-tp' ),
			'group'    => 'team',
			'cap'      => 'wic_view_team',
			'callback' => array( __CLASS__, 'view' ),
			'order'    => 60,
		);
		return $views;
	}

	public static function type_label( $type ) {
		$labels = array(
			'due_soon'         => __( 'Due soon', 'wic-tp' ),
			'overdue'          => __( 'Overdue — learner', 'wic-tp' ),
			'reminder'         => __( 'Reminder', 'wic-tp' ),
			'overdue_alert'    => __( 'Overdue — supervisor alert', 'wic-tp' ),
			'overdue_escalate' => __( 'Overdue — escalated', 'wic-tp' ),
			'escalation'       => __( 'Approval escalation', 'wic-tp' ),
			'approval_waiting' => __( 'Approval waiting', 'wic-tp' ),
			'weekly_digest'     => __( 'Weekly summary', 'wic-tp' ),
			'session_recording' => __( 'Session recording available', 'wic-tp' ),
			'help_ticket'       => __( 'Problem reported', 'wic-tp' ),
			'help_reply'        => __( 'Reply to a reported problem', 'wic-tp' ),
		);
		return isset( $labels[ $type ] ) ? $labels[ $type ] : ucfirst( str_replace( '_', ' ', $type ) );
	}

	public static function result_label( $e ) {
		if ( ! $e->sent_at ) {
			return __( 'Queued', 'wic-tp' );
		}
		$labels = array(
			'sent'    => __( 'Sent', 'wic-tp' ),
			'failed'  => __( 'Failed', 'wic-tp' ),
			'skipped' => __( 'Skipped (account not active)', 'wic-tp' ),
			'inline'     => __( 'Sent', 'wic-tp' ),
			'summary'    => __( 'Held for the weekly summary', 'wic-tp' ),
			'in_summary' => __( 'Included in a weekly summary', 'wic-tp' ),
		);
		return isset( $labels[ $e->send_result ] ) ? $labels[ $e->send_result ] : (string) $e->send_result;
	}

	public static function view( $uid ) {
		global $wpdb;
		$type   = isset( $_GET['type'] ) ? sanitize_key( $_GET['type'] ) : '';
		$result = isset( $_GET['result'] ) ? sanitize_key( $_GET['result'] ) : '';
		$ids    = array_unique( array_merge( wic_scope_user_ids( $uid ), array( (int) $uid ) ) );
		$where  = 'send_email = 1 AND user_id IN (' . implode( ',', array_map( 'intval', $ids ) ) . ')';
		if ( $type ) {
			$where .= $wpdb->prepare( ' AND type = %s', $type );
		}
		if ( 'queued' === $result ) {
			$where .= ' AND sent_at IS NULL';
		} elseif ( $result ) {
			$where .= $wpdb->prepare( ' AND send_result = %s', $result );
		}
		$rows = $wpdb->get_results( 'SELECT * FROM ' . wic_table( 'events' ) . " WHERE $where ORDER BY id DESC LIMIT 300" ); // phpcs:ignore WordPress.DB.PreparedSQL
		?>
		<h2 class="wic-h"><?php esc_html_e( 'Notices sent', 'wic-tp' ); ?></h2>
		<p class="wic-help"><?php printf( esc_html__( 'Every email notice to you and the people you manage: the reminder on the due date, the alert to the supervisor after %1$d days, and escalation to administrators after %2$d days. Latest 300.', 'wic-tp' ), (int) wic_setting( 'chain_alert_days' ), (int) wic_setting( 'chain_escalate_days' ) ); ?></p>
		<form method="get" class="wic-form wic-form--inline" action="<?php echo esc_url( wic_page_url( 'portal' ) ); ?>">
			<input type="hidden" name="view" value="notices">
			<?php WIC_Reports::page_id_field(); ?>
			<div class="wic-field">
				<label for="wic-nl-type"><?php esc_html_e( 'Type', 'wic-tp' ); ?></label>
				<select id="wic-nl-type" name="type">
					<option value=""><?php esc_html_e( 'All types', 'wic-tp' ); ?></option>
					<?php foreach ( self::TYPES as $t ) : ?>
						<option value="<?php echo esc_attr( $t ); ?>" <?php selected( $type, $t ); ?>><?php echo esc_html( self::type_label( $t ) ); ?></option>
					<?php endforeach; ?>
				</select>
			</div>
			<div class="wic-field">
				<label for="wic-nl-result"><?php esc_html_e( 'Result', 'wic-tp' ); ?></label>
				<select id="wic-nl-result" name="result">
					<option value=""><?php esc_html_e( 'Any result', 'wic-tp' ); ?></option>
					<option value="queued" <?php selected( $result, 'queued' ); ?>><?php esc_html_e( 'Queued', 'wic-tp' ); ?></option>
					<option value="sent" <?php selected( $result, 'sent' ); ?>><?php esc_html_e( 'Sent', 'wic-tp' ); ?></option>
					<option value="failed" <?php selected( $result, 'failed' ); ?>><?php esc_html_e( 'Failed', 'wic-tp' ); ?></option>
					<option value="skipped" <?php selected( $result, 'skipped' ); ?>><?php esc_html_e( 'Skipped', 'wic-tp' ); ?></option>
					<option value="summary" <?php selected( $result, 'summary' ); ?>><?php esc_html_e( 'Held for the weekly summary', 'wic-tp' ); ?></option>
					<option value="in_summary" <?php selected( $result, 'in_summary' ); ?>><?php esc_html_e( 'Included in a weekly summary', 'wic-tp' ); ?></option>
				</select>
			</div>
			<button type="submit" class="wic-btn"><?php esc_html_e( 'Filter', 'wic-tp' ); ?></button>
		</form>
		<?php if ( ! $rows ) : ?>
			<div class="wic-empty"><p><?php esc_html_e( 'No notices match.', 'wic-tp' ); ?></p></div>
			<?php
			return;
		endif;
		?>
		<div class="wic-table-wrap">
		<table class="wic-table" data-wic-sortable>
			<thead><tr>
				<th scope="col"><?php esc_html_e( 'Created', 'wic-tp' ); ?></th>
				<th scope="col"><?php esc_html_e( 'To', 'wic-tp' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Type', 'wic-tp' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Message', 'wic-tp' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Result', 'wic-tp' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Sent', 'wic-tp' ); ?></th>
			</tr></thead>
			<tbody>
			<?php foreach ( $rows as $e ) : ?>
				<?php $to = get_userdata( $e->user_id ); ?>
				<tr>
					<td data-sort="<?php echo esc_attr( $e->created_at ); ?>"><?php echo esc_html( wic_format_date( $e->created_at, true ) ); ?></td>
					<td><?php echo esc_html( $to ? $to->display_name : '#' . $e->user_id ); ?></td>
					<td><?php echo esc_html( self::type_label( $e->type ) ); ?></td>
					<td><?php echo esc_html( wp_trim_words( $e->message, 30 ) ); ?></td>
					<td><?php echo 'failed' === $e->send_result ? '<strong class="wic-late">' . esc_html( self::result_label( $e ) ) . '</strong>' : esc_html( self::result_label( $e ) ); ?></td>
					<td data-sort="<?php echo esc_attr( (string) $e->sent_at ); ?>"><?php echo esc_html( wic_format_date( $e->sent_at, true ) ); ?></td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		</div>
		<?php
	}

	/**
	 * Email preferences, shown at the top of everyone's notifications view: one weekly summary
	 * (the default) or an email for every event, and for people who manage others, whether the
	 * summary includes their team. Portal notifications are unaffected by either choice.
	 */
	public static function digest_form( $uid ) {
		if ( ! class_exists( 'WIC_Notify' ) || ! method_exists( 'WIC_Notify', 'delivery' ) ) {
			return;
		}
		$mode    = WIC_Notify::delivery( $uid );
		$default = 'each' === wic_setting( 'email_delivery' ) ? 'each' : 'summary';
		$team    = user_can( $uid, 'wic_view_team' );
		$off     = (bool) get_user_meta( $uid, 'wic_digest_optout', true );
		$user    = get_userdata( $uid );
		$preview = $user ? WIC_Notify::summary_lines( $user, false ) : array();
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="wic-form wic-panel" style="margin-top:1.5rem">
			<input type="hidden" name="action" value="wic_digest_pref">
			<?php wp_nonce_field( 'wic_digest_pref' ); ?>
			<fieldset>
				<legend><strong><?php esc_html_e( 'Email me', 'wic-tp' ); ?></strong></legend>
				<label><input type="radio" name="delivery" value="summary" <?php checked( $mode, 'summary' ); ?>> <?php esc_html_e( 'One summary a week, on Monday (due soon, overdue, newly assigned and other reminders)', 'wic-tp' ); ?><?php echo 'summary' === $default ? ' — ' . esc_html__( 'agency default', 'wic-tp' ) : ''; ?></label><br>
				<label><input type="radio" name="delivery" value="each" <?php checked( $mode, 'each' ); ?>> <?php esc_html_e( 'An email for every reminder as it happens', 'wic-tp' ); ?><?php echo 'each' === $default ? ' — ' . esc_html__( 'agency default', 'wic-tp' ) : ''; ?></label>
			</fieldset>
			<?php if ( $team ) : ?>
				<p><label><input type="checkbox" name="digest" value="1" <?php checked( ! $off ); ?>> <?php esc_html_e( 'Include a summary of my team every Monday (overdue, due this week, completed last week)', 'wic-tp' ); ?></label></p>
			<?php endif; ?>
			<p class="wic-help"><?php esc_html_e( 'Either way, notifications still appear here in the portal as they happen. Set-password links and registration or approval notices are always emailed straight away.', 'wic-tp' ); ?></p>
			<button type="submit" class="wic-btn wic-btn--small"><?php esc_html_e( 'Save', 'wic-tp' ); ?></button>
			<?php if ( $preview ) : ?>
				<details style="margin-top:1rem">
					<summary><?php esc_html_e( 'Preview my next weekly summary', 'wic-tp' ); ?></summary>
					<div class="wic-meta"><?php echo nl2br( esc_html( implode( "\n", $preview ) ) ); ?></div>
				</details>
			<?php endif; ?>
		</form>
		<?php
	}

	public static function digest_pref() {
		check_admin_referer( 'wic_digest_pref' );
		$uid = get_current_user_id();
		if ( ! $uid ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'wic-tp' ), '', array( 'response' => 403 ) );
		}
		$delivery = isset( $_POST['delivery'] ) ? sanitize_key( $_POST['delivery'] ) : '';
		if ( in_array( $delivery, array( 'summary', 'each' ), true ) ) {
			update_user_meta( $uid, 'wic_email_delivery', $delivery );
		}
		// The team part only exists for people who manage others; leave the stored choice alone otherwise.
		if ( current_user_can( 'wic_view_team' ) ) {
			update_user_meta( $uid, 'wic_digest_optout', empty( $_POST['digest'] ) ? '1' : '' );
		}
		wic_audit( 'email_delivery', 'user', $uid, array( 'delivery' => $delivery ) );
		WIC_Portal::back( 'notifications', 'digest_saved' );
	}
}
