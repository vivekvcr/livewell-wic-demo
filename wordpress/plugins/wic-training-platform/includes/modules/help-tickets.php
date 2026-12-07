<?php
/**
 * Help area: "Report a problem" (#25).
 *
 * Anyone signed in can raise a problem from the Help page. Each one is a ticket with a
 * reply thread and a status: open (waiting for the agency), answered (waiting for the
 * person) or closed. The person sees their own tickets; agency administrators see a queue
 * for their agency with counts, reply and close. Every new ticket and reply is an event,
 * so it shows in the notification centre and is emailed straight away (help requests are
 * not folded into the weekly summary).
 */

defined( 'ABSPATH' ) || exit;

add_filter(
	'wic_table_sql',
	function ( $sql, $c ) {
		$sql[] = 'CREATE TABLE ' . wic_table( 'help_tickets' ) . " (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  user_id bigint(20) unsigned NOT NULL,
  agency_id bigint(20) unsigned NOT NULL DEFAULT 0,
  subject varchar(200) NOT NULL,
  category varchar(20) NOT NULL DEFAULT 'other',
  body text NULL,
  page_url varchar(500) NOT NULL DEFAULT '',
  browser varchar(500) NOT NULL DEFAULT '',
  status varchar(20) NOT NULL DEFAULT 'open',
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  closed_at datetime NULL,
  PRIMARY KEY  (id),
  KEY user_id (user_id),
  KEY agency_status (agency_id,status)
) $c;";
		$sql[] = 'CREATE TABLE ' . wic_table( 'help_replies' ) . " (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  ticket_id bigint(20) unsigned NOT NULL,
  user_id bigint(20) unsigned NOT NULL,
  body text NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY ticket_id (ticket_id)
) $c;";
		return $sql;
	},
	10,
	2
);

class WIC_Help_Tickets {

	const STATUSES = array( 'open', 'answered', 'closed' );

	public static function init() {
		add_filter( 'wic_portal_views', array( __CLASS__, 'views' ) );
		add_filter( 'wic_flash_messages', array( __CLASS__, 'messages' ) );
		add_filter( 'wic_email_subjects', array( __CLASS__, 'subjects' ) );
		add_action( 'admin_post_wic_help_new', array( __CLASS__, 'handle_new' ) );
		add_action( 'admin_post_wic_help_reply', array( __CLASS__, 'handle_reply' ) );
		add_action( 'admin_post_wic_help_status', array( __CLASS__, 'handle_status' ) );
	}

	public static function categories() {
		return array(
			'signin'      => __( "I can't sign in", 'wic-tp' ),
			'course'      => __( 'A course is not working', 'wic-tp' ),
			'certificate' => __( 'Certificate', 'wic-tp' ),
			'other'       => __( 'Something else', 'wic-tp' ),
		);
	}

	public static function status_label( $s ) {
		$l = array(
			'open'     => __( 'Open', 'wic-tp' ),
			'answered' => __( 'Answered', 'wic-tp' ),
			'closed'   => __( 'Closed', 'wic-tp' ),
		);
		return isset( $l[ $s ] ) ? $l[ $s ] : $s;
	}

	private static function status_badge( $s ) {
		$cls = array(
			'open'     => 'overdue',
			'answered' => 'in_progress',
			'closed'   => 'complete',
		);
		return '<span class="wic-badge wic-badge--' . esc_attr( isset( $cls[ $s ] ) ? $cls[ $s ] : 'not_started' ) . '">' . esc_html( self::status_label( $s ) ) . '</span>';
	}

	/* ------------------------------------------------------------------ */
	/* Who may do what                                                    */
	/* ------------------------------------------------------------------ */

	/** Agency administrators answer help requests: people who manage accounts or see the whole agency. */
	public static function is_agent( $uid ) {
		return $uid && ( user_can( $uid, 'wic_manage_people' ) || user_can( $uid, 'wic_view_all' ) );
	}

	/**
	 * Tickets follow the requester's agency. The default agency's administrators (agency 0)
	 * see the whole platform, matching how people are scoped in agency-core.
	 */
	private static function agent_sees( $uid, $t ) {
		if ( ! self::is_agent( $uid ) ) {
			return false;
		}
		$mine = wic_user_agency_id( $uid );
		return 0 === $mine || (int) $t->agency_id === $mine;
	}

	public static function can_view( $uid, $t ) {
		return $t && ( (int) $t->user_id === (int) $uid || self::agent_sees( $uid, $t ) );
	}

	/** Administrators who should hear about a ticket. */
	private static function agents_for( $t ) {
		$out = array();
		foreach ( get_users( array( 'role__in' => array( 'wic_admin', 'administrator' ) ) ) as $u ) {
			if ( (int) $u->ID !== (int) $t->user_id && 'active' === wic_user_status( $u->ID ) && self::agent_sees( $u->ID, $t ) ) {
				$out[] = (int) $u->ID;
			}
		}
		return (array) apply_filters( 'wic_help_agents', $out, $t );
	}

	/* ------------------------------------------------------------------ */
	/* Data                                                               */
	/* ------------------------------------------------------------------ */

	public static function get( $id ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . wic_table( 'help_tickets' ) . ' WHERE id = %d', $id ) );
	}

	public static function replies( $id ) {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . wic_table( 'help_replies' ) . ' WHERE ticket_id = %d ORDER BY id ASC', $id ) );
	}

	public static function for_user( $uid ) {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . wic_table( 'help_tickets' ) . ' WHERE user_id = %d ORDER BY updated_at DESC, id DESC LIMIT 100', $uid ) );
	}

	/** The queue an administrator sees, optionally one status. */
	public static function queue( $uid, $status = '' ) {
		global $wpdb;
		$mine  = wic_user_agency_id( $uid );
		$where = '1=1';
		if ( 0 !== $mine ) {
			$where .= $wpdb->prepare( ' AND agency_id = %d', $mine );
		}
		if ( $status ) {
			$where .= $wpdb->prepare( ' AND status = %s', $status );
		}
		return $wpdb->get_results( 'SELECT * FROM ' . wic_table( 'help_tickets' ) . " WHERE $where ORDER BY FIELD(status, 'open', 'answered', 'closed'), updated_at DESC LIMIT 500" ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	public static function counts( $uid ) {
		global $wpdb;
		$mine  = wic_user_agency_id( $uid );
		$where = 0 !== $mine ? $wpdb->prepare( 'WHERE agency_id = %d', $mine ) : '';
		$rows  = $wpdb->get_results( 'SELECT status, COUNT(*) AS n FROM ' . wic_table( 'help_tickets' ) . " $where GROUP BY status" ); // phpcs:ignore WordPress.DB.PreparedSQL
		$out   = array_fill_keys( self::STATUSES, 0 );
		foreach ( $rows as $r ) {
			$out[ $r->status ] = (int) $r->n;
		}
		return $out;
	}

	/* ------------------------------------------------------------------ */
	/* Portal                                                             */
	/* ------------------------------------------------------------------ */

	public static function views( $views ) {
		// Reached from the Help page, so it stays out of the menu.
		$views['help_tickets'] = array(
			'label'    => __( 'Report a problem', 'wic-tp' ),
			'group'    => 'resources',
			'cap'      => 'read',
			'callback' => array( __CLASS__, 'view_mine' ),
			'order'    => 81,
			'hidden'   => true,
		);
		$views['help_queue']   = array(
			'label'    => __( 'Help requests', 'wic-tp' ),
			'group'    => 'agency',
			'cap'      => array( __CLASS__, 'is_agent' ),
			'callback' => array( __CLASS__, 'view_queue' ),
			'order'    => 85,
			'badge'    => function ( $uid ) {
				$c = self::counts( $uid );
				return $c['open'];
			},
		);
		return $views;
	}

	public static function messages( $m ) {
		return $m + array(
			'help_sent'    => __( 'Thank you. Your problem has been sent to the agency administrators. You will get a notification when they reply.', 'wic-tp' ),
			'help_replied' => __( 'Reply sent.', 'wic-tp' ),
			'help_closed'  => __( 'The request is closed.', 'wic-tp' ),
			'help_opened'  => __( 'The request is open again.', 'wic-tp' ),
			'err_help'     => __( 'Please give the problem a short subject and a description.', 'wic-tp' ),
		);
	}

	public static function subjects( $s ) {
		return $s + array(
			'help_ticket' => __( 'A problem was reported in the training portal', 'wic-tp' ),
			'help_reply'  => __( 'A reply to the problem you reported', 'wic-tp' ),
		);
	}

	/** The page the person came from, if it is on this site, so they do not have to paste it. */
	private static function from_url() {
		$from = isset( $_GET['from'] ) ? esc_url_raw( wp_unslash( $_GET['from'] ) ) : '';
		if ( ! $from ) {
			$from = (string) wp_get_referer();
		}
		return wp_validate_redirect( $from, '' );
	}

	/** The "Report a problem" form, also used on the Help page. */
	public static function form( $open = true ) {
		$ua = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="wic-form wic-panel wic-help-form">
			<input type="hidden" name="action" value="wic_help_new">
			<?php wp_nonce_field( 'wic_help_new' ); ?>
			<div class="wic-field">
				<label for="wic-help-subject"><?php esc_html_e( 'Subject', 'wic-tp' ); ?></label>
				<input type="text" id="wic-help-subject" name="subject" maxlength="200" required>
			</div>
			<div class="wic-field">
				<label for="wic-help-cat"><?php esc_html_e( 'What is it about?', 'wic-tp' ); ?></label>
				<select id="wic-help-cat" name="category">
					<?php foreach ( self::categories() as $k => $label ) : ?>
						<option value="<?php echo esc_attr( $k ); ?>" <?php selected( 'other', $k ); ?>><?php echo esc_html( $label ); ?></option>
					<?php endforeach; ?>
				</select>
			</div>
			<div class="wic-field">
				<label for="wic-help-body"><?php esc_html_e( 'What happened?', 'wic-tp' ); ?></label>
				<textarea id="wic-help-body" name="body" rows="6" required aria-describedby="wic-help-body-hint"></textarea>
				<p class="wic-help" id="wic-help-body-hint"><?php esc_html_e( 'What were you trying to do, and what did you see instead? Any error message helps.', 'wic-tp' ); ?></p>
			</div>
			<div class="wic-field">
				<label for="wic-help-url"><?php esc_html_e( 'Page where it happened (optional)', 'wic-tp' ); ?></label>
				<input type="url" id="wic-help-url" name="page_url" value="<?php echo esc_attr( self::from_url() ); ?>">
			</div>
			<input type="hidden" name="browser" value="<?php echo esc_attr( $ua ); ?>" data-wic-help-browser>
			<p class="wic-help"><?php esc_html_e( 'Your browser and device details are sent with the request to help the administrators find the problem.', 'wic-tp' ); ?></p>
			<button type="submit" class="wic-btn wic-btn--primary"><?php esc_html_e( 'Send', 'wic-tp' ); ?></button>
		</form>
		<?php
	}

	/** Requester: their tickets and the form, or one ticket's thread. */
	public static function view_mine( $uid ) {
		$id = isset( $_GET['ticket'] ) ? absint( $_GET['ticket'] ) : 0;
		if ( $id ) {
			$t = self::get( $id );
			if ( self::can_view( $uid, $t ) ) {
				self::thread( $uid, $t, 'help_tickets' );
				return;
			}
		}
		$mine = self::for_user( $uid );
		?>
		<p><a href="<?php echo esc_url( wic_portal_url( 'faq' ) ); ?>">← <?php esc_html_e( 'Help and frequently asked questions', 'wic-tp' ); ?></a></p>
		<h2 class="wic-h"><?php esc_html_e( 'Report a problem', 'wic-tp' ); ?></h2>
		<p class="wic-help"><?php esc_html_e( 'Tell us what is not working. Your agency administrators will reply here and you will get a notification.', 'wic-tp' ); ?></p>
		<?php self::form(); ?>
		<h3 class="wic-h3"><?php esc_html_e( 'Problems you have reported', 'wic-tp' ); ?></h3>
		<?php if ( ! $mine ) : ?>
			<div class="wic-empty"><p><?php esc_html_e( 'You have not reported any problems.', 'wic-tp' ); ?></p></div>
		<?php else : ?>
			<?php self::table( $mine, 'help_tickets', false ); ?>
		<?php endif; ?>
		<?php
	}

	/** Administrators: the queue with counts, filtered by status. */
	public static function view_queue( $uid ) {
		$id = isset( $_GET['ticket'] ) ? absint( $_GET['ticket'] ) : 0;
		if ( $id ) {
			$t = self::get( $id );
			if ( self::can_view( $uid, $t ) ) {
				self::thread( $uid, $t, 'help_queue' );
				return;
			}
		}
		$status = isset( $_GET['status'] ) ? sanitize_key( $_GET['status'] ) : 'open';
		$status = in_array( $status, array_merge( self::STATUSES, array( 'all' ) ), true ) ? $status : 'open';
		$counts = self::counts( $uid );
		$rows   = self::queue( $uid, 'all' === $status ? '' : $status );
		?>
		<h2 class="wic-h"><?php esc_html_e( 'Help requests', 'wic-tp' ); ?></h2>
		<p class="wic-help"><?php esc_html_e( 'Problems people reported from the Help page. Open ones are waiting for a reply; answered ones are waiting for the person.', 'wic-tp' ); ?></p>
		<div class="wic-stats" role="list" aria-label="<?php esc_attr_e( 'Help requests by status', 'wic-tp' ); ?>">
			<?php foreach ( array_merge( self::STATUSES, array( 'all' ) ) as $s ) : ?>
				<a role="listitem" class="wic-stat<?php echo $s === $status ? ' is-current' : ''; ?>" href="<?php echo esc_url( wic_portal_url( 'help_queue', array( 'status' => $s ) ) ); ?>"<?php echo $s === $status ? ' aria-current="true"' : ''; ?>>
					<span class="wic-stat__n"><?php echo (int) ( 'all' === $s ? array_sum( $counts ) : $counts[ $s ] ); ?></span>
					<span class="wic-stat__l"><?php echo esc_html( 'all' === $s ? __( 'All', 'wic-tp' ) : self::status_label( $s ) ); ?></span>
				</a>
			<?php endforeach; ?>
		</div>
		<?php if ( ! $rows ) : ?>
			<div class="wic-empty"><p><?php esc_html_e( 'No help requests here.', 'wic-tp' ); ?></p></div>
		<?php else : ?>
			<?php self::table( $rows, 'help_queue', true ); ?>
		<?php endif; ?>
		<?php
	}

	private static function table( $rows, $view, $show_from ) {
		$cats = self::categories();
		?>
		<div class="wic-table-wrap">
		<table class="wic-table" data-wic-sortable>
			<thead><tr>
				<th scope="col"><?php esc_html_e( 'Subject', 'wic-tp' ); ?></th>
				<?php if ( $show_from ) : ?><th scope="col"><?php esc_html_e( 'From', 'wic-tp' ); ?></th><?php endif; ?>
				<th scope="col"><?php esc_html_e( 'About', 'wic-tp' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Status', 'wic-tp' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Last update', 'wic-tp' ); ?></th>
				<th scope="col"><span class="screen-reader-text"><?php esc_html_e( 'Action', 'wic-tp' ); ?></span></th>
			</tr></thead>
			<tbody>
			<?php foreach ( $rows as $t ) : ?>
				<?php $u = get_userdata( $t->user_id ); ?>
				<tr>
					<td><?php echo esc_html( $t->subject ); ?></td>
					<?php if ( $show_from ) : ?><td><?php echo esc_html( $u ? $u->display_name : '#' . $t->user_id ); ?></td><?php endif; ?>
					<td><?php echo esc_html( isset( $cats[ $t->category ] ) ? $cats[ $t->category ] : $t->category ); ?></td>
					<td><?php echo self::status_badge( $t->status ); // phpcs:ignore WordPress.Security.EscapeOutput ?></td>
					<td data-sort="<?php echo esc_attr( $t->updated_at ); ?>"><?php echo esc_html( wic_format_date( $t->updated_at, true ) ); ?></td>
					<td><a class="wic-btn wic-btn--small" href="<?php echo esc_url( wic_portal_url( $view, array( 'ticket' => $t->id ) ) ); ?>"><?php esc_html_e( 'Open', 'wic-tp' ); ?><span class="screen-reader-text"> <?php echo esc_html( $t->subject ); ?></span></a></td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		</div>
		<?php
	}

	/** One ticket: details, the conversation, and reply / close controls. */
	private static function thread( $uid, $t, $view ) {
		$cats  = self::categories();
		$agent = self::agent_sees( $uid, $t );
		$from  = get_userdata( $t->user_id );
		?>
		<p><a href="<?php echo esc_url( wic_portal_url( $view ) ); ?>">← <?php echo 'help_queue' === $view ? esc_html__( 'All help requests', 'wic-tp' ) : esc_html__( 'Your reported problems', 'wic-tp' ); ?></a></p>
		<div class="wic-toolbar">
			<h2 class="wic-h"><?php echo esc_html( $t->subject ); ?></h2>
			<?php echo self::status_badge( $t->status ); // phpcs:ignore WordPress.Security.EscapeOutput ?>
		</div>
		<dl class="wic-dl">
			<?php if ( $agent ) : ?>
				<dt><?php esc_html_e( 'From', 'wic-tp' ); ?></dt><dd><?php echo esc_html( $from ? $from->display_name . ' <' . $from->user_email . '>' : '#' . $t->user_id ); ?></dd>
			<?php endif; ?>
			<dt><?php esc_html_e( 'About', 'wic-tp' ); ?></dt><dd><?php echo esc_html( isset( $cats[ $t->category ] ) ? $cats[ $t->category ] : $t->category ); ?></dd>
			<dt><?php esc_html_e( 'Reported', 'wic-tp' ); ?></dt><dd><?php echo esc_html( wic_format_date( $t->created_at, true ) ); ?></dd>
			<?php if ( $t->page_url ) : ?><dt><?php esc_html_e( 'Page', 'wic-tp' ); ?></dt><dd><a href="<?php echo esc_url( $t->page_url ); ?>"><?php echo esc_html( $t->page_url ); ?></a></dd><?php endif; ?>
			<?php if ( $t->browser && $agent ) : ?><dt><?php esc_html_e( 'Browser', 'wic-tp' ); ?></dt><dd><code><?php echo esc_html( $t->browser ); ?></code></dd><?php endif; ?>
		</dl>
		<ol class="wic-help-thread">
			<li class="wic-help-msg">
				<p class="wic-meta"><strong><?php echo esc_html( $from ? $from->display_name : '' ); ?></strong> · <?php echo esc_html( wic_format_date( $t->created_at, true ) ); ?></p>
				<div><?php echo wp_kses_post( wpautop( esc_html( $t->body ) ) ); ?></div>
			</li>
			<?php foreach ( self::replies( $t->id ) as $r ) : ?>
				<?php
				$who      = get_userdata( $r->user_id );
				$is_staff = (int) $r->user_id !== (int) $t->user_id;
				?>
				<li class="wic-help-msg<?php echo $is_staff ? ' is-staff' : ''; ?>">
					<p class="wic-meta"><strong><?php echo esc_html( $who ? $who->display_name : '#' . $r->user_id ); ?></strong><?php echo $is_staff ? ' · ' . esc_html__( 'Administrator', 'wic-tp' ) : ''; ?> · <?php echo esc_html( wic_format_date( $r->created_at, true ) ); ?></p>
					<div><?php echo wp_kses_post( wpautop( esc_html( $r->body ) ) ); ?></div>
				</li>
			<?php endforeach; ?>
		</ol>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="wic-form wic-panel">
			<input type="hidden" name="action" value="wic_help_reply">
			<input type="hidden" name="ticket" value="<?php echo (int) $t->id; ?>">
			<input type="hidden" name="back" value="<?php echo esc_attr( $view ); ?>">
			<?php wp_nonce_field( 'wic_help_reply_' . $t->id ); ?>
			<div class="wic-field">
				<label for="wic-help-reply"><?php echo 'closed' === $t->status ? esc_html__( 'Reply (this opens the request again)', 'wic-tp' ) : esc_html__( 'Reply', 'wic-tp' ); ?></label>
				<textarea id="wic-help-reply" name="body" rows="5" required></textarea>
			</div>
			<?php if ( $agent && 'closed' !== $t->status ) : ?>
				<p><label><input type="checkbox" name="close" value="1"> <?php esc_html_e( 'Close the request after replying', 'wic-tp' ); ?></label></p>
			<?php endif; ?>
			<button type="submit" class="wic-btn wic-btn--primary"><?php esc_html_e( 'Send reply', 'wic-tp' ); ?></button>
		</form>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="wic-toolbar">
			<input type="hidden" name="action" value="wic_help_status">
			<input type="hidden" name="ticket" value="<?php echo (int) $t->id; ?>">
			<input type="hidden" name="back" value="<?php echo esc_attr( $view ); ?>">
			<?php wp_nonce_field( 'wic_help_status_' . $t->id ); ?>
			<?php if ( 'closed' === $t->status ) : ?>
				<input type="hidden" name="status" value="open">
				<button type="submit" class="wic-btn"><?php esc_html_e( 'Open again', 'wic-tp' ); ?></button>
			<?php else : ?>
				<input type="hidden" name="status" value="closed">
				<button type="submit" class="wic-btn"><?php echo $agent ? esc_html__( 'Close request', 'wic-tp' ) : esc_html__( 'My problem is solved — close it', 'wic-tp' ); ?></button>
			<?php endif; ?>
		</form>
		<?php
	}

	/* ------------------------------------------------------------------ */
	/* Handlers                                                           */
	/* ------------------------------------------------------------------ */

	private static function back_view( $default ) {
		$v = isset( $_POST['back'] ) ? sanitize_key( $_POST['back'] ) : $default; // phpcs:ignore WordPress.Security.NonceVerification -- checked by the caller.
		return in_array( $v, array( 'help_tickets', 'help_queue' ), true ) ? $v : $default;
	}

	public static function handle_new() {
		global $wpdb;
		check_admin_referer( 'wic_help_new' );
		$uid = get_current_user_id();
		if ( ! $uid || ! current_user_can( 'read' ) ) {
			WIC_E::deny();
		}
		$subject  = isset( $_POST['subject'] ) ? sanitize_text_field( wp_unslash( $_POST['subject'] ) ) : '';
		$body     = isset( $_POST['body'] ) ? sanitize_textarea_field( wp_unslash( $_POST['body'] ) ) : '';
		$category = isset( $_POST['category'] ) ? sanitize_key( $_POST['category'] ) : 'other';
		$category = isset( self::categories()[ $category ] ) ? $category : 'other';
		$page     = isset( $_POST['page_url'] ) ? esc_url_raw( wp_unslash( $_POST['page_url'] ) ) : '';
		$browser  = isset( $_POST['browser'] ) ? sanitize_text_field( wp_unslash( $_POST['browser'] ) ) : '';
		if ( '' === trim( $subject ) || '' === trim( $body ) ) {
			WIC_Portal::back( 'help_tickets', 'err_help' );
		}
		$wpdb->insert(
			wic_table( 'help_tickets' ),
			array(
				'user_id'    => $uid,
				'agency_id'  => wic_user_agency_id( $uid ),
				'subject'    => mb_substr( $subject, 0, 200 ),
				'category'   => $category,
				'body'       => $body,
				'page_url'   => mb_substr( $page, 0, 500 ),
				'browser'    => mb_substr( $browser, 0, 500 ),
				'status'     => 'open',
				'created_at' => wic_now(),
				'updated_at' => wic_now(),
			)
		);
		$id = (int) $wpdb->insert_id;
		$t  = self::get( $id );
		wic_audit( 'help_ticket', 'help_ticket', $id, array( 'category' => $category ) );
		$who = wp_get_current_user()->display_name;
		foreach ( self::agents_for( $t ) as $admin ) {
			/* translators: 1: person, 2: category, 3: subject, 4: link */
			WIC_Notify::event( $admin, 'help_ticket', $id, sprintf( __( '%1$s reported a problem (%2$s): "%3$s". Open it: %4$s', 'wic-tp' ), $who, self::categories()[ $category ], $t->subject, wic_portal_url( 'help_queue', array( 'ticket' => $id ) ) ), true );
		}
		WIC_Portal::back( 'help_tickets', 'help_sent', array( 'ticket' => $id ) );
	}

	public static function handle_reply() {
		global $wpdb;
		$id = isset( $_POST['ticket'] ) ? absint( $_POST['ticket'] ) : 0;
		check_admin_referer( 'wic_help_reply_' . $id );
		$uid = get_current_user_id();
		$t   = self::get( $id );
		if ( ! self::can_view( $uid, $t ) ) {
			WIC_E::deny();
		}
		$view = self::back_view( 'help_tickets' );
		$body = isset( $_POST['body'] ) ? sanitize_textarea_field( wp_unslash( $_POST['body'] ) ) : '';
		if ( '' === trim( $body ) ) {
			WIC_Portal::back( $view, 'err_help', array( 'ticket' => $id ) );
		}
		$wpdb->insert(
			wic_table( 'help_replies' ),
			array(
				'ticket_id'  => $id,
				'user_id'    => $uid,
				'body'       => $body,
				'created_at' => wic_now(),
			)
		);
		$from_requester = (int) $t->user_id === (int) $uid;
		// A reply from the agency waits on the person; a reply from the person waits on the agency.
		$status = $from_requester ? 'open' : ( ! empty( $_POST['close'] ) ? 'closed' : 'answered' );
		$wpdb->update(
			wic_table( 'help_tickets' ),
			array(
				'status'     => $status,
				'updated_at' => wic_now(),
				'closed_at'  => 'closed' === $status ? wic_now() : null,
			),
			array( 'id' => $id )
		);
		wic_audit( 'help_reply', 'help_ticket', $id, array( 'status' => $status ) );
		if ( $from_requester ) {
			foreach ( self::agents_for( $t ) as $admin ) {
				WIC_Notify::event( $admin, 'help_ticket', $id, sprintf( __( '%1$s replied to "%2$s". Open it: %3$s', 'wic-tp' ), wp_get_current_user()->display_name, $t->subject, wic_portal_url( 'help_queue', array( 'ticket' => $id ) ) ), true );
			}
		} else {
			WIC_Notify::event( (int) $t->user_id, 'help_reply', $id, sprintf( __( 'An administrator replied to the problem you reported, "%1$s": %2$s Read the reply: %3$s', 'wic-tp' ), $t->subject, wp_trim_words( $body, 40 ), wic_portal_url( 'help_tickets', array( 'ticket' => $id ) ) ), true );
		}
		WIC_Portal::back( $view, 'closed' === $status ? 'help_closed' : 'help_replied', array( 'ticket' => $id ) );
	}

	public static function handle_status() {
		global $wpdb;
		$id = isset( $_POST['ticket'] ) ? absint( $_POST['ticket'] ) : 0;
		check_admin_referer( 'wic_help_status_' . $id );
		$uid = get_current_user_id();
		$t   = self::get( $id );
		if ( ! self::can_view( $uid, $t ) ) {
			WIC_E::deny();
		}
		$status = isset( $_POST['status'] ) && 'closed' === $_POST['status'] ? 'closed' : 'open';
		$wpdb->update(
			wic_table( 'help_tickets' ),
			array(
				'status'     => $status,
				'updated_at' => wic_now(),
				'closed_at'  => 'closed' === $status ? wic_now() : null,
			),
			array( 'id' => $id )
		);
		wic_audit( 'help_' . $status, 'help_ticket', $id );
		if ( 'closed' === $status && (int) $t->user_id !== (int) $uid ) {
			WIC_Notify::event( (int) $t->user_id, 'help_reply', $id, sprintf( __( 'The problem you reported, "%s", has been closed. If it is not solved, reply to open it again.', 'wic-tp' ), $t->subject ), false );
		}
		WIC_Portal::back( self::back_view( 'help_tickets' ), 'closed' === $status ? 'help_closed' : 'help_opened', array( 'ticket' => $id ) );
	}
}

add_action( 'wic_init', array( 'WIC_Help_Tickets', 'init' ) );
