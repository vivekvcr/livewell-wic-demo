<?php
/**
 * WP-admin screens: overview, certificates, reports, audit log. Agency settings are ACF
 * options pages (acf-settings.php).
 */

defined( 'ABSPATH' ) || exit;

class WIC_Admin {

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_post_wic_demo_accounts', array( __CLASS__, 'demo_accounts' ) );
		add_action( 'admin_post_wic_audit_export', array( __CLASS__, 'audit_export' ) );
	}

	public static function menu() {
		add_menu_page( __( 'WIC Platform', 'wic-tp' ), __( 'WIC Platform', 'wic-tp' ), 'wic_manage_content', 'wic-platform', array( __CLASS__, 'overview' ), 'dashicons-welcome-learn-more', 26 );
		add_submenu_page( 'wic-platform', __( 'Overview', 'wic-tp' ), __( 'Overview', 'wic-tp' ), 'wic_manage_content', 'wic-platform', array( __CLASS__, 'overview' ) );
		add_submenu_page( 'wic-platform', __( 'Certificates', 'wic-tp' ), __( 'Certificates', 'wic-tp' ), 'wic_manage_people', 'wic-certificates', array( __CLASS__, 'certificates' ) );
		add_submenu_page( 'wic-platform', __( 'Reports', 'wic-tp' ), __( 'Reports', 'wic-tp' ), 'wic_view_all', 'wic-reports', array( __CLASS__, 'reports' ) );
		add_submenu_page( 'wic-platform', __( 'Audit log', 'wic-tp' ), __( 'Audit log', 'wic-tp' ), 'wic_manage_people', 'wic-audit', array( __CLASS__, 'audit' ) );
	}

	public static function overview() {
		global $wpdb;
		$counts = array(
			__( 'Courses', 'wic-tp' )       => wp_count_posts( 'wic_course' )->publish,
			__( 'Modules', 'wic-tp' )       => wp_count_posts( 'wic_module' )->publish,
			__( 'Slides', 'wic-tp' )        => wp_count_posts( 'wic_slide' )->publish,
			__( 'Assignments', 'wic-tp' )   => (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . wic_table( 'assignments' ) . " WHERE status = 'active'" ),
			__( 'Completions', 'wic-tp' )   => (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . wic_table( 'completions' ) ),
			__( 'Certificates', 'wic-tp' )  => (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . wic_table( 'certificates' ) ),
		);
		$demo = get_transient( 'wic_demo_accounts_' . get_current_user_id() );
		if ( $demo ) {
			delete_transient( 'wic_demo_accounts_' . get_current_user_id() );
		}
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'WIC Training Platform', 'wic-tp' ); ?></h1>
			<?php if ( $demo ) : ?>
				<div class="notice notice-success"><p><strong><?php esc_html_e( 'Demo accounts created. These passwords are shown once — note them now.', 'wic-tp' ); ?></strong></p>
					<ul><?php foreach ( $demo as $d ) : ?><li><code><?php echo esc_html( $d['login'] ); ?></code> / <code><?php echo esc_html( $d['pass'] ); ?></code> — <?php echo esc_html( $d['role'] ); ?></li><?php endforeach; ?></ul></div>
			<?php endif; ?>
			<table class="widefat striped" style="max-width:520px"><tbody>
				<?php foreach ( $counts as $label => $n ) : ?>
					<tr><td><?php echo esc_html( $label ); ?></td><td><strong><?php echo (int) $n; ?></strong></td></tr>
				<?php endforeach; ?>
			</tbody></table>
			<h2><?php esc_html_e( 'Pages', 'wic-tp' ); ?></h2>
			<ul>
				<?php foreach ( array_keys( WIC_Install::page_defs() ) as $key ) : ?>
					<?php if ( 'learn' === $key || 'certificate' === $key ) { continue; } ?>
					<li><a href="<?php echo esc_url( wic_page_url( $key ) ); ?>" target="_blank"><?php echo esc_html( get_the_title( wic_page_id( $key ) ) ); ?></a></li>
				<?php endforeach; ?>
			</ul>
			<h2><?php esc_html_e( 'Authoring', 'wic-tp' ); ?></h2>
			<p><?php esc_html_e( 'Build a course as Course → Modules → Slides. Set each module\'s course and each slide\'s module in its settings box, and order them with "Order" in Page Attributes.', 'wic-tp' ); ?></p>
			<?php if ( current_user_can( 'wic_manage_people' ) ) : ?>
				<h2><?php esc_html_e( 'Testing', 'wic-tp' ); ?></h2>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="wic_demo_accounts">
					<?php wp_nonce_field( 'wic_demo_accounts' ); ?>
					<p><?php esc_html_e( 'Creates a demo supervisor and two demo learners reporting to them, so every view can be tried. Remove before going live — they are closed, not deleted, like everyone else.', 'wic-tp' ); ?></p>
					<?php submit_button( __( 'Create demo accounts', 'wic-tp' ), 'secondary', 'submit', false ); ?>
				</form>
			<?php endif; ?>
		</div>
		<?php
	}

	public static function demo_accounts() {
		check_admin_referer( 'wic_demo_accounts' );
		if ( ! current_user_can( 'wic_manage_people' ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'wic-tp' ) );
		}
		$made = array();
		$defs = array(
			array( 'demo-supervisor', 'Dana', 'Supervisor', 'wic_supervisor', 'staff', 'North Clinic (Sample)' ),
			array( 'demo-staff', 'Sam', 'Staff', 'wic_learner', 'staff', 'North Clinic (Sample)' ),
			array( 'demo-intern', 'Ira', 'Intern', 'wic_learner', 'intern', 'South Clinic (Sample)' ),
		);
		$sup_id = 0;
		foreach ( $defs as $d ) {
			if ( username_exists( $d[0] ) ) {
				$u = get_user_by( 'login', $d[0] );
				if ( 'wic_supervisor' === $d[3] ) {
					$sup_id = $u->ID;
				}
				continue;
			}
			$pass = wp_generate_password( 16, false );
			$id   = wp_insert_user(
				array(
					'user_login'   => $d[0],
					'user_pass'    => $pass,
					'user_email'   => $d[0] . '@example.invalid',
					'first_name'   => $d[1],
					'last_name'    => $d[2],
					'display_name' => $d[1] . ' ' . $d[2],
					'role'         => $d[3],
				)
			);
			if ( is_wp_error( $id ) ) {
				continue;
			}
			update_user_meta( $id, 'wic_status', 'active' );
			update_user_meta( $id, 'wic_group', $d[4] );
			if ( class_exists( 'WIC_Clinics' ) ) {
				WIC_Clinics::set_user_clinic( $id, (int) WIC_Clinics::ensure( $d[5] ) );
			} else {
				update_user_meta( $id, 'wic_clinic', $d[5] );
			}
			if ( 'wic_supervisor' === $d[3] ) {
				$sup_id = $id;
				update_user_meta( $id, 'wic_reports_to', get_current_user_id() );
			} else {
				update_user_meta( $id, 'wic_reports_to', $sup_id );
			}
			WIC_Records::apply_rules( $id );
			wic_audit( 'demo_account', 'user', $id );
			$made[] = array(
				'login' => $d[0],
				'pass'  => $pass,
				'role'  => $d[3],
			);
		}
		set_transient( 'wic_demo_accounts_' . get_current_user_id(), $made, 300 );
		wp_safe_redirect( admin_url( 'admin.php?page=wic-platform' ) );
		exit;
	}

	public static function certificates() {
		global $wpdb;
		$certs = $wpdb->get_results( 'SELECT * FROM ' . wic_table( 'certificates' ) . ' ORDER BY id DESC LIMIT 200' );
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Certificates', 'wic-tp' ); ?></h1>
			<?php if ( isset( $_GET['revoked'] ) ) : ?><div class="notice notice-success"><p><?php esc_html_e( 'Certificate revoked. The check page now reports it as revoked.', 'wic-tp' ); ?></p></div><?php endif; ?>
			<table class="widefat striped">
				<thead><tr><th><?php esc_html_e( 'Number', 'wic-tp' ); ?></th><th><?php esc_html_e( 'Name', 'wic-tp' ); ?></th><th><?php esc_html_e( 'Course', 'wic-tp' ); ?></th><th><?php esc_html_e( 'Issued', 'wic-tp' ); ?></th><th><?php esc_html_e( 'Status', 'wic-tp' ); ?></th><th><?php esc_html_e( 'Actions', 'wic-tp' ); ?></th></tr></thead>
				<tbody>
				<?php if ( ! $certs ) : ?>
					<tr><td colspan="6"><?php esc_html_e( 'No certificates issued yet.', 'wic-tp' ); ?></td></tr>
				<?php endif; ?>
				<?php foreach ( $certs as $c ) : ?>
					<tr>
						<td><code><?php echo esc_html( $c->cert_number ); ?></code></td>
						<td><?php echo esc_html( $c->learner_name ); ?></td>
						<td><?php echo esc_html( $c->course_title ); ?></td>
						<td><?php echo esc_html( wic_format_date( $c->issued_at ) ); ?></td>
						<td><?php echo esc_html( ucfirst( WIC_Certificates::state( $c ) ) ); ?></td>
						<td>
							<a href="<?php echo esc_url( WIC_Certificates::url( $c ) ); ?>" target="_blank"><?php esc_html_e( 'View', 'wic-tp' ); ?></a>
							<?php if ( 'revoked' !== $c->status ) : ?>
								<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline-flex;gap:4px;margin-left:8px">
									<input type="hidden" name="action" value="wic_revoke">
									<input type="hidden" name="cert" value="<?php echo (int) $c->id; ?>">
									<?php wp_nonce_field( 'wic_revoke_' . $c->id ); ?>
									<input type="text" name="reason" required placeholder="<?php esc_attr_e( 'Reason', 'wic-tp' ); ?>">
									<button class="button button-small" onclick="return confirm('<?php echo esc_js( __( 'Revoke this certificate?', 'wic-tp' ) ); ?>')"><?php esc_html_e( 'Revoke', 'wic-tp' ); ?></button>
								</form>
							<?php endif; ?>
						</td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
		</div>
		<?php
	}

	/** Most-missed questions and completion by clinic: both are plain queries over stored rows. */
	public static function reports() {
		global $wpdb;
		$missed = $wpdb->get_results(
			'SELECT slide_id, COUNT(*) AS answers, SUM(correct = 0) AS wrong FROM ' . wic_table( 'attempts' ) . ' GROUP BY slide_id HAVING answers > 0 ORDER BY (SUM(correct = 0) / COUNT(*)) DESC, answers DESC LIMIT 20'
		);
		$clinics = array();
		foreach ( wic_scope_user_ids( get_current_user_id() ) as $id ) {
			if ( 'active' !== wic_user_status( $id ) ) {
				continue;
			}
			$clinic = wic_user_clinic_name( $id );
			$clinic = $clinic ? $clinic : __( '(no clinic)', 'wic-tp' );
			if ( ! isset( $clinics[ $clinic ] ) ) {
				$clinics[ $clinic ] = array( 'assigned' => 0, 'complete' => 0, 'overdue' => 0 );
			}
			foreach ( WIC_Records::user_assignments( $id ) as $a ) {
				$clinics[ $clinic ]['assigned']++;
				if ( 'complete' === $a['status'] ) {
					$clinics[ $clinic ]['complete']++;
				}
				if ( 'overdue' === $a['status'] ) {
					$clinics[ $clinic ]['overdue']++;
				}
			}
		}
		ksort( $clinics );
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Reports', 'wic-tp' ); ?></h1>
			<p><?php esc_html_e( 'The full reports — compliance, certification gaps, where people stop, transcripts and saved reports, with CSV and PDF downloads — are in the portal:', 'wic-tp' ); ?>
				<a href="<?php echo esc_url( wic_portal_url( 'reports' ) ); ?>"><?php esc_html_e( 'Open portal reports', 'wic-tp' ); ?></a></p>
			<h2><?php esc_html_e( 'Completion by clinic', 'wic-tp' ); ?></h2>
			<table class="widefat striped" style="max-width:720px">
				<thead><tr><th><?php esc_html_e( 'Clinic', 'wic-tp' ); ?></th><th><?php esc_html_e( 'Assigned', 'wic-tp' ); ?></th><th><?php esc_html_e( 'Complete', 'wic-tp' ); ?></th><th><?php esc_html_e( 'Rate', 'wic-tp' ); ?></th><th><?php esc_html_e( 'Overdue', 'wic-tp' ); ?></th></tr></thead>
				<tbody>
				<?php foreach ( $clinics as $name => $c ) : ?>
					<tr><td><?php echo esc_html( $name ); ?></td><td><?php echo (int) $c['assigned']; ?></td><td><?php echo (int) $c['complete']; ?></td><td><?php echo $c['assigned'] ? (int) round( $c['complete'] / $c['assigned'] * 100 ) . '%' : '—'; ?></td><td><?php echo (int) $c['overdue']; ?></td></tr>
				<?php endforeach; ?>
				</tbody>
			</table>
			<h2><?php esc_html_e( 'Most-missed questions', 'wic-tp' ); ?></h2>
			<p><?php esc_html_e( 'Questions answered wrongly most often. A high rate usually means the content needs work, not the staff.', 'wic-tp' ); ?></p>
			<table class="widefat striped" style="max-width:720px">
				<thead><tr><th><?php esc_html_e( 'Question slide', 'wic-tp' ); ?></th><th><?php esc_html_e( 'Answers', 'wic-tp' ); ?></th><th><?php esc_html_e( 'Wrong', 'wic-tp' ); ?></th><th><?php esc_html_e( 'Wrong rate', 'wic-tp' ); ?></th></tr></thead>
				<tbody>
				<?php if ( ! $missed ) : ?>
					<tr><td colspan="4"><?php esc_html_e( 'No answers recorded yet.', 'wic-tp' ); ?></td></tr>
				<?php endif; ?>
				<?php foreach ( $missed as $m ) : ?>
					<tr><td><a href="<?php echo esc_url( get_edit_post_link( $m->slide_id ) ); ?>"><?php echo esc_html( get_the_title( $m->slide_id ) ); ?></a></td><td><?php echo (int) $m->answers; ?></td><td><?php echo (int) $m->wrong; ?></td><td><?php echo (int) round( $m->wrong / $m->answers * 100 ); ?>%</td></tr>
				<?php endforeach; ?>
				</tbody>
			</table>
		</div>
		<?php
	}

	/* ------------------------------------------------------------------ */
	/* Audit log                                                          */
	/* ------------------------------------------------------------------ */

	/** The filters of the audit screen and its export, from the query string. */
	private static function audit_filters() {
		$g = wp_unslash( $_GET ); // phpcs:ignore WordPress.Security.NonceVerification -- read-only filters.
		return array(
			'cat'   => isset( $g['cat'] ) ? sanitize_key( $g['cat'] ) : '',
			'act'   => isset( $g['act'] ) ? sanitize_key( $g['act'] ) : '',
			'actor' => isset( $g['actor'] ) && '' !== $g['actor'] ? absint( $g['actor'] ) : '',
			'otype' => isset( $g['otype'] ) ? sanitize_key( $g['otype'] ) : '',
			'oid'   => isset( $g['oid'] ) && '' !== $g['oid'] ? absint( $g['oid'] ) : '',
			'from'  => isset( $g['from'] ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) $g['from'] ) ? $g['from'] : '',
			'to'    => isset( $g['to'] ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) $g['to'] ) ? $g['to'] : '',
			's'     => isset( $g['s'] ) ? sanitize_text_field( $g['s'] ) : '',
		);
	}

	/** Non-empty filters, for links. */
	private static function audit_active_filters( $f ) {
		return array_filter(
			$f,
			function ( $v ) {
				return '' !== $v;
			}
		);
	}

	/** SQL WHERE for the filters. Dates are the site's local dates; the table holds UTC. */
	private static function audit_where( $f ) {
		global $wpdb;
		$w = array( '1=1' );
		if ( $f['cat'] ) {
			$map    = wic_audit_action_categories();
			$in     = 'portal' === $f['cat'] ? array_keys( $map ) : array_keys( $map, $f['cat'], true );
			$quoted = array();
			foreach ( $in as $a ) {
				$quoted[] = $wpdb->prepare( '%s', $a );
			}
			if ( 'portal' === $f['cat'] ) {
				$w[] = $quoted ? 'action NOT IN (' . implode( ',', $quoted ) . ')' : '1=1';
			} else {
				$w[] = $quoted ? 'action IN (' . implode( ',', $quoted ) . ')' : '1=0';
			}
		}
		if ( $f['act'] ) {
			$w[] = $wpdb->prepare( 'action = %s', $f['act'] );
		}
		if ( '' !== $f['actor'] ) {
			$w[] = $wpdb->prepare( 'actor_id = %d', $f['actor'] );
		}
		if ( $f['otype'] ) {
			$w[] = $wpdb->prepare( 'object_type = %s', $f['otype'] );
		}
		if ( '' !== $f['oid'] ) {
			$w[] = $wpdb->prepare( 'object_id = %d', $f['oid'] );
		}
		if ( $f['from'] ) {
			$w[] = $wpdb->prepare( 'created_at >= %s', get_gmt_from_date( $f['from'] . ' 00:00:00' ) );
		}
		if ( $f['to'] ) {
			$w[] = $wpdb->prepare( 'created_at <= %s', get_gmt_from_date( $f['to'] . ' 23:59:59' ) );
		}
		if ( '' !== $f['s'] ) {
			$like = '%' . $wpdb->esc_like( $f['s'] ) . '%';
			$w[]  = $wpdb->prepare( '(details LIKE %s OR action LIKE %s OR object_type LIKE %s)', $like, $like, $like );
		}
		return implode( ' AND ', $w );
	}

	/** IP addresses and browsers are personal data: site administrators only. */
	private static function audit_show_ip() {
		return current_user_can( 'manage_options' );
	}

	/** Details as readable "key: value" pairs. */
	public static function audit_details_text( $json, $max = 400 ) {
		if ( '' === (string) $json ) {
			return '';
		}
		$d = json_decode( $json, true );
		if ( ! is_array( $d ) ) {
			return (string) $json;
		}
		$parts = array();
		foreach ( $d as $k => $v ) {
			if ( is_array( $v ) ) {
				if ( ! $v ) {
					$v = '—';
				} elseif ( array_keys( $v ) === range( 0, count( $v ) - 1 ) && ! array_filter( $v, 'is_array' ) ) {
					$v = implode( ', ', array_map( array( __CLASS__, 'audit_scalar' ), $v ) );
				} else {
					$sub = array();
					foreach ( $v as $sk => $sv ) {
						if ( is_array( $sv ) && array_key_exists( 'from', $sv ) && array_key_exists( 'to', $sv ) ) {
							$sub[] = $sk . ' "' . self::audit_scalar( $sv['from'] ) . '" → "' . self::audit_scalar( $sv['to'] ) . '"';
						} elseif ( true === $sv ) {
							$sub[] = (string) $sk;
						} else {
							$sub[] = ( is_int( $sk ) ? '' : $sk . ' ' ) . self::audit_scalar( $sv );
						}
					}
					$v = implode( '; ', $sub );
				}
			} else {
				$v = self::audit_scalar( $v );
			}
			$parts[] = str_replace( '_', ' ', (string) $k ) . ': ' . $v;
		}
		$text = implode( ' · ', $parts );
		return strlen( $text ) > $max ? substr( $text, 0, $max - 1 ) . '…' : $text;
	}

	public static function audit_scalar( $v ) {
		if ( is_bool( $v ) ) {
			return $v ? 'yes' : 'no';
		}
		return is_array( $v ) ? (string) wp_json_encode( $v ) : (string) $v;
	}

	/** "user #5 (jsmith)", "page #12 (About us)". */
	private static function audit_object_text( $r ) {
		if ( ! $r->object_type && ! $r->object_id ) {
			return '';
		}
		$text = $r->object_type . ( $r->object_id ? ' #' . $r->object_id : '' );
		if ( 'user' === $r->object_type && $r->object_id ) {
			$u = get_userdata( $r->object_id );
			if ( $u ) {
				$text .= ' (' . $u->user_login . ')';
			}
		} elseif ( $r->object_id && $r->details ) {
			$d = json_decode( $r->details, true );
			if ( is_array( $d ) && ! empty( $d['title'] ) && is_string( $d['title'] ) ) {
				$text .= ' (' . $d['title'] . ')';
			}
		}
		return $text;
	}

	private static function audit_actor_text( $actor_id ) {
		if ( ! $actor_id ) {
			return __( 'System / not signed in', 'wic-tp' );
		}
		$u = get_userdata( $actor_id );
		/* translators: %d: user ID */
		return $u ? $u->display_name : sprintf( __( 'Deleted user #%d', 'wic-tp' ), $actor_id );
	}

	public static function audit() {
		global $wpdb;
		$t         = wic_table( 'audit' );
		$f         = self::audit_filters();
		$active    = self::audit_active_filters( $f );
		$where     = self::audit_where( $f );
		$per       = 50;
		$paged     = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification
		$total     = (int) $wpdb->get_var( "SELECT COUNT(*) FROM $t WHERE $where" ); // phpcs:ignore WordPress.DB.PreparedSQL
		$pages     = max( 1, (int) ceil( $total / $per ) );
		$paged     = min( $paged, $pages );
		$rows      = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $t WHERE $where ORDER BY id DESC LIMIT %d OFFSET %d", $per, ( $paged - 1 ) * $per ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		$actions   = $wpdb->get_col( "SELECT DISTINCT action FROM $t" ); // phpcs:ignore WordPress.DB.PreparedSQL
		$actor_ids = array_map( 'intval', $wpdb->get_col( "SELECT DISTINCT actor_id FROM $t LIMIT 1000" ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		$cats      = wic_audit_categories();
		$show_ip   = self::audit_show_ip();
		$prime     = $actor_ids;
		foreach ( $rows as $r ) {
			if ( 'user' === $r->object_type ) {
				$prime[] = (int) $r->object_id;
			}
		}
		$prime = array_values( array_unique( array_filter( $prime ) ) );
		if ( $prime ) {
			cache_users( $prime );
		}
		$by_cat = array();
		foreach ( $actions as $a ) {
			$by_cat[ wic_audit_category_of( $a ) ][ $a ] = wic_audit_label( $a );
		}
		$actors = array();
		foreach ( $actor_ids as $id ) {
			$u             = $id ? get_userdata( $id ) : null;
			$actors[ $id ] = $u ? $u->display_name . ' (' . $u->user_login . ')' : self::audit_actor_text( $id );
		}
		asort( $actors, SORT_NATURAL | SORT_FLAG_CASE );
		$base   = admin_url( 'admin.php?page=wic-audit' );
		$export = wp_nonce_url( add_query_arg( $active, admin_url( 'admin-post.php?action=wic_audit_export' ) ), 'wic_audit_export' );
		$cols   = $show_ip ? 6 : 5;
		?>
		<div class="wrap">
			<h1 class="wp-heading-inline"><?php esc_html_e( 'Audit log', 'wic-tp' ); ?></h1>
			<a class="page-title-action" href="<?php echo esc_url( $export ); ?>"><?php esc_html_e( 'Export CSV', 'wic-tp' ); ?></a>
			<hr class="wp-header-end">
			<p><?php esc_html_e( 'Who did what, and when: portal activity plus accounts, sign-ins, content, settings, plugins and themes changed anywhere on the site. Entries cannot be edited. The export follows the filters.', 'wic-tp' ); ?></p>
			<form method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>" style="display:flex;flex-wrap:wrap;gap:8px;align-items:flex-end;margin:12px 0">
				<input type="hidden" name="page" value="wic-audit">
				<label><?php esc_html_e( 'Category', 'wic-tp' ); ?><br>
					<select name="cat"><option value=""><?php esc_html_e( 'All', 'wic-tp' ); ?></option>
						<?php foreach ( $cats as $k => $label ) : ?>
							<option value="<?php echo esc_attr( $k ); ?>" <?php selected( $f['cat'], $k ); ?>><?php echo esc_html( $label ); ?></option>
						<?php endforeach; ?>
					</select></label>
				<label><?php esc_html_e( 'Action', 'wic-tp' ); ?><br>
					<select name="act"><option value=""><?php esc_html_e( 'All', 'wic-tp' ); ?></option>
						<?php foreach ( $cats as $k => $label ) : ?>
							<?php
							if ( empty( $by_cat[ $k ] ) ) {
								continue;
							}
							asort( $by_cat[ $k ] );
							?>
							<optgroup label="<?php echo esc_attr( $label ); ?>">
								<?php foreach ( $by_cat[ $k ] as $a => $al ) : ?>
									<option value="<?php echo esc_attr( $a ); ?>" <?php selected( $f['act'], $a ); ?>><?php echo esc_html( $al ); ?></option>
								<?php endforeach; ?>
							</optgroup>
						<?php endforeach; ?>
					</select></label>
				<label><?php esc_html_e( 'Who', 'wic-tp' ); ?><br>
					<select name="actor"><option value=""><?php esc_html_e( 'Anyone', 'wic-tp' ); ?></option>
						<?php foreach ( $actors as $id => $label ) : ?>
							<option value="<?php echo (int) $id; ?>" <?php selected( (string) $f['actor'], (string) $id ); ?>><?php echo esc_html( $label ); ?></option>
						<?php endforeach; ?>
					</select></label>
				<label><?php esc_html_e( 'From', 'wic-tp' ); ?><br><input type="date" name="from" value="<?php echo esc_attr( $f['from'] ); ?>"></label>
				<label><?php esc_html_e( 'To', 'wic-tp' ); ?><br><input type="date" name="to" value="<?php echo esc_attr( $f['to'] ); ?>"></label>
				<label><?php esc_html_e( 'Object type', 'wic-tp' ); ?><br><input type="text" name="otype" size="10" value="<?php echo esc_attr( $f['otype'] ); ?>" placeholder="user, page…"></label>
				<label><?php esc_html_e( 'Object ID', 'wic-tp' ); ?><br><input type="number" name="oid" min="0" style="width:90px" value="<?php echo esc_attr( (string) $f['oid'] ); ?>"></label>
				<label><?php esc_html_e( 'Search details', 'wic-tp' ); ?><br><input type="search" name="s" value="<?php echo esc_attr( $f['s'] ); ?>"></label>
				<span><button type="submit" class="button button-primary"><?php esc_html_e( 'Filter', 'wic-tp' ); ?></button>
				<?php if ( $active ) : ?>
					<a class="button" href="<?php echo esc_url( $base ); ?>"><?php esc_html_e( 'Clear', 'wic-tp' ); ?></a>
				<?php endif; ?></span>
			</form>
			<p class="description">
				<?php
				/* translators: %s: number of entries */
				echo esc_html( sprintf( _n( '%s entry', '%s entries', $total, 'wic-tp' ), number_format_i18n( $total ) ) );
				if ( $pages > 1 ) {
					/* translators: 1: page number, 2: page count */
					echo esc_html( ' — ' . sprintf( __( 'page %1$d of %2$d', 'wic-tp' ), $paged, $pages ) );
				}
				?>
			</p>
			<table class="widefat striped wic-audit-table">
				<thead><tr><th><?php esc_html_e( 'When', 'wic-tp' ); ?></th><th><?php esc_html_e( 'Who', 'wic-tp' ); ?></th><th><?php esc_html_e( 'Action', 'wic-tp' ); ?></th><th><?php esc_html_e( 'Object', 'wic-tp' ); ?></th><th><?php esc_html_e( 'Details', 'wic-tp' ); ?></th><?php if ( $show_ip ) : ?><th><?php esc_html_e( 'IP address', 'wic-tp' ); ?></th><?php endif; ?></tr></thead>
				<tbody>
				<?php if ( ! $rows ) : ?>
					<tr><td colspan="<?php echo (int) $cols; ?>"><?php esc_html_e( 'No entries match.', 'wic-tp' ); ?></td></tr>
				<?php endif; ?>
				<?php foreach ( $rows as $r ) : ?>
					<tr>
						<td><?php echo esc_html( wic_format_date( $r->created_at, true ) ); ?></td>
						<td><?php echo esc_html( self::audit_actor_text( (int) $r->actor_id ) ); ?></td>
						<td><?php echo esc_html( wic_audit_label( $r->action ) ); ?><br><code style="font-size:11px"><?php echo esc_html( $r->action ); ?></code></td>
						<td><?php echo esc_html( self::audit_object_text( $r ) ); ?></td>
						<td><span title="<?php echo esc_attr( $r->details ); ?>"><?php echo esc_html( self::audit_details_text( $r->details ) ); ?></span></td>
						<?php if ( $show_ip ) : ?>
							<td><span title="<?php echo esc_attr( isset( $r->user_agent ) ? $r->user_agent : '' ); ?>"><?php echo esc_html( isset( $r->ip ) ? $r->ip : '' ); ?></span></td>
						<?php endif; ?>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
			<?php if ( $pages > 1 ) : ?>
				<div class="tablenav"><div class="tablenav-pages">
					<?php
					echo wp_kses_post(
						paginate_links(
							array(
								'base'    => add_query_arg( 'paged', '%#%', add_query_arg( $active, $base ) ),
								'format'  => '',
								'current' => $paged,
								'total'   => $pages,
							)
						)
					);
					?>
				</div></div>
			<?php endif; ?>
		</div>
		<?php
	}

	/** CSV of the filtered audit log, newest first. */
	public static function audit_export() {
		if ( ! current_user_can( 'wic_manage_people' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'wic-tp' ), 403 );
		}
		check_admin_referer( 'wic_audit_export' );
		global $wpdb;
		$t       = wic_table( 'audit' );
		$f       = self::audit_filters();
		$where   = self::audit_where( $f );
		$show_ip = self::audit_show_ip();
		$limit   = max( 1, (int) apply_filters( 'wic_audit_export_limit', 50000 ) );
		wic_audit( 'audit_export', 'audit', 0, array( 'filters' => self::audit_active_filters( $f ) ) );

		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="audit-log-' . gmdate( 'Y-m-d' ) . '.csv"' );
		$out  = fopen( 'php://output', 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$head = array( 'id', 'when_utc', 'when_local', 'actor_id', 'actor_login', 'actor_name', 'category', 'action', 'action_label', 'object_type', 'object_id', 'details' );
		if ( $show_ip ) {
			$head[] = 'ip';
			$head[] = 'user_agent';
		}
		fputcsv( $out, $head );
		$cell = function ( $v ) {
			$v = (string) $v;
			// Spreadsheet formula injection: a leading = + - @ is made literal.
			return preg_match( '/^[=+\-@\t\r]/', $v ) ? "'" . $v : $v;
		};
		$done = 0;
		$last = PHP_INT_MAX;
		while ( $done < $limit ) {
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $t WHERE $where AND id < %d ORDER BY id DESC LIMIT %d", $last, min( 1000, $limit - $done ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL
			if ( ! $rows ) {
				break;
			}
			cache_users( array_values( array_unique( array_filter( array_map( 'intval', wp_list_pluck( $rows, 'actor_id' ) ) ) ) ) );
			foreach ( $rows as $r ) {
				$u    = $r->actor_id ? get_userdata( $r->actor_id ) : null;
				$line = array( $r->id, $r->created_at, wic_format_date( $r->created_at, true ), $r->actor_id, $u ? $u->user_login : '', $u ? $u->display_name : '', wic_audit_category_of( $r->action ), $r->action, wic_audit_label( $r->action ), $r->object_type, $r->object_id, $r->details );
				if ( $show_ip ) {
					$line[] = isset( $r->ip ) ? $r->ip : '';
					$line[] = isset( $r->user_agent ) ? $r->user_agent : '';
				}
				fputcsv( $out, array_map( $cell, $line ) );
				$last = (int) $r->id;
				++$done;
			}
		}
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		exit;
	}
}
