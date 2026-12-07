<?php
/**
 * The demo agency (Product Definition § 10, "What is the demo"): a permanent example
 * agency used for every sales conversation and never given to a real customer.
 *
 * It is an ordinary agency record, remembered in the option `wic_demo_agency_id`, so it
 * shows the shared library, its own branding and its own people exactly as a customer
 * agency would. It is labelled "(Demo)" wherever an agency can be chosen
 * (WIC_Agencies::label), cannot be suspended, and "Reset demo agency" wipes and
 * re-seeds only its people and their progress. Its settings and courses are kept.
 */

defined( 'ABSPATH' ) || exit;

class WIC_Demo_Agency {

	const OPTION = 'wic_demo_agency_id';

	/** The seeded people: login suffix, first, last, role, group. */
	private static function people() {
		return array(
			array( 'supervisor', 'Dee', 'Demo', 'wic_supervisor', 'staff' ),
			array( 'staff', 'Sol', 'Demo', 'wic_learner', 'staff' ),
			array( 'intern', 'Ivy', 'Demo', 'wic_learner', 'intern' ),
		);
	}

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 31 );
		add_action( 'admin_post_wic_demo_agency', array( __CLASS__, 'handle' ) );
		// Agency pickers built by other modules (id => name) get the same "(Demo)" mark.
		add_filter( 'wic_agency_options', array( __CLASS__, 'mark_options' ) );
	}

	public static function mark_options( $options ) {
		foreach ( (array) $options as $id => $label ) {
			if ( WIC_Agencies::is_demo( (int) $id ) ) {
				$options[ $id ] = WIC_Agencies::label( (int) $id );
			}
		}
		return $options;
	}

	public static function id() {
		$id = (int) get_option( self::OPTION );
		return $id && WIC_Agencies::get( $id ) ? $id : 0;
	}

	public static function menu() {
		add_submenu_page( 'wic-platform', __( 'Demo agency', 'wic-tp' ), __( 'Demo agency', 'wic-tp' ), 'wic_manage_settings', 'wic-demo-agency', array( __CLASS__, 'page' ) );
	}

	private static function allowed() {
		return current_user_can( 'wic_manage_settings' ) && current_user_can( 'wic_manage_people' ) && ! wic_user_agency_id( get_current_user_id() );
	}

	/** Create the demo agency once. A demo is never a customer, so it gets no web address and no invited administrator. */
	public static function ensure() {
		if ( self::id() ) {
			return self::id();
		}
		$slug = 'demo-agency';
		$a    = WIC_Agencies::by_slug( $slug );
		$id   = $a ? (int) $a->id : WIC_Agencies::create( __( 'Demo Agency', 'wic-tp' ), $slug, '', array( 'cert_prefix' => 'DEMO' ) );
		if ( is_wp_error( $id ) || ! $id ) {
			return 0;
		}
		update_option( self::OPTION, (int) $id, false );
		wic_audit( 'demo_agency_create', 'agency', $id );
		return (int) $id;
	}

	/** Tables that hold a person's progress: every platform table with a user_id column, except the audit trail. */
	private static function people_tables() {
		global $wpdb;
		$out = array();
		foreach ( (array) $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . 'wic_' ) . '%' ) ) as $t ) {
			if ( false !== strpos( $t, 'audit' ) ) {
				continue; // The audit trail is a record of what happened, including resets.
			}
			if ( $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM `$t` LIKE %s", 'user_id' ) ) ) { // phpcs:ignore WordPress.DB.PreparedSQL -- table name from SHOW TABLES.
				$out[] = $t;
			}
		}
		return $out;
	}

	/**
	 * Wipe the demo agency's people and progress, then seed them again.
	 *
	 * @return array Logins and one-time passwords of the seeded people.
	 */
	public static function reset() {
		global $wpdb;
		$agency = self::ensure();
		if ( ! $agency ) {
			return array();
		}
		$ids   = WIC_Agencies::user_ids( $agency );
		$keep  = array();
		$logins = array();
		foreach ( self::people() as $p ) {
			$logins[] = 'demo-agency-' . $p[0];
		}
		// 1. Progress, answers, certificates, signatures… for everyone in the demo agency.
		if ( $ids ) {
			$in = implode( ',', array_map( 'intval', $ids ) );
			foreach ( self::people_tables() as $t ) {
				$wpdb->query( "DELETE FROM `$t` WHERE user_id IN ($in)" ); // phpcs:ignore WordPress.DB.PreparedSQL -- integers and a table name from SHOW TABLES.
			}
			$wpdb->query( "DELETE FROM {$wpdb->usermeta} WHERE user_id IN ($in) AND meta_key LIKE '\\_wic\\_pin\\_%'" ); // phpcs:ignore WordPress.DB.PreparedSQL
		}
		// 2. People other than the seeded ones leave. Never a platform administrator or the person resetting.
		require_once ABSPATH . 'wp-admin/includes/user.php';
		foreach ( $ids as $id ) {
			$u = get_userdata( $id );
			if ( ! $u || in_array( $u->user_login, $logins, true ) ) {
				$keep[] = $id;
				continue;
			}
			if ( (int) $id === get_current_user_id() || user_can( $id, 'manage_options' ) ) {
				continue;
			}
			wp_delete_user( $id );
		}
		// 3. Seed again.
		$made = array();
		$sup  = 0;
		foreach ( self::people() as $p ) {
			$login = 'demo-agency-' . $p[0];
			$pass  = wp_generate_password( 16, false );
			$user  = get_user_by( 'login', $login );
			if ( $user ) {
				$id = (int) $user->ID;
				wp_set_password( $pass, $id );
				wp_update_user(
					array(
						'ID'   => $id,
						'role' => $p[3],
					)
				);
			} else {
				$id = wp_insert_user(
					array(
						'user_login'   => $login,
						'user_pass'    => $pass,
						'user_email'   => $login . '@example.invalid',
						'first_name'   => $p[1],
						'last_name'    => $p[2],
						'display_name' => $p[1] . ' ' . $p[2],
						'role'         => $p[3],
					)
				);
				if ( is_wp_error( $id ) ) {
					continue;
				}
			}
			update_user_meta( $id, 'wic_agency_id', $agency );
			update_user_meta( $id, 'wic_status', 'active' );
			update_user_meta( $id, 'wic_group', $p[4] );
			update_user_meta( $id, 'wic_hide_from_registration', '1' );
			update_user_meta( $id, 'wic_reports_to', 'wic_supervisor' === $p[3] ? 0 : $sup );
			if ( 'wic_supervisor' === $p[3] ) {
				$sup = $id;
			}
			WIC_Records::apply_rules( $id );
			$made[ $p[0] ] = array(
				'id'    => $id,
				'login' => $login,
				'pass'  => $pass,
				'role'  => $p[3],
			);
		}
		// 4. Realistic progress: one learner part-way, one with a completion and certificate.
		foreach ( array( 'staff' => 0.5, 'intern' => 1 ) as $who => $share ) {
			if ( empty( $made[ $who ] ) ) {
				continue;
			}
			$uid = $made[ $who ]['id'];
			foreach ( array_slice( WIC_Records::user_assignments( $uid ), 0, 1 ) as $a ) {
				$course = (int) ( is_array( $a ) ? ( $a['course_id'] ?? 0 ) : ( $a->course_id ?? 0 ) );
				if ( ! $course ) {
					continue;
				}
				$slides = array_keys( WIC_Records::learner_flat( $uid, $course ) );
				$upto   = max( 1, (int) ceil( count( $slides ) * $share ) );
				foreach ( array_slice( $slides, 0, $upto ) as $sid ) {
					WIC_Records::touch( $uid, $course, (int) $sid );
				}
				if ( 1 === $share ) {
					WIC_Records::record_completion( $uid, $course, WIC_Records::current_run( $uid, $course ), 90, 900, 'online' );
				}
			}
		}
		wic_audit( 'demo_agency_reset', 'agency', $agency, array( 'people' => count( $made ) ) );
		return array_values( $made );
	}

	public static function handle() {
		check_admin_referer( 'wic_demo_agency' );
		if ( ! self::allowed() ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'wic-tp' ), '', array( 'response' => 403 ) );
		}
		$op = isset( $_POST['op'] ) ? sanitize_key( $_POST['op'] ) : '';
		if ( 'create' === $op ) {
			self::ensure();
			$made = self::reset();
		} else {
			$made = self::reset();
		}
		set_transient( 'wic_demo_agency_made_' . get_current_user_id(), $made, 300 );
		wp_safe_redirect( admin_url( 'admin.php?page=wic-demo-agency&done=1' ) );
		exit;
	}

	public static function page() {
		if ( ! current_user_can( 'wic_manage_settings' ) ) {
			return;
		}
		$id   = self::id();
		$made = get_transient( 'wic_demo_agency_made_' . get_current_user_id() );
		if ( $made ) {
			delete_transient( 'wic_demo_agency_made_' . get_current_user_id() );
		}
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Demo agency', 'wic-tp' ); ?></h1>
			<p><?php esc_html_e( 'A permanent example agency for sales conversations. It uses the shared library and its own branding, like a customer agency, and it is marked "(Demo)" everywhere an agency can be chosen. It is never given to a customer: it has no web address, no invited administrator, and it cannot be suspended.', 'wic-tp' ); ?></p>
			<?php if ( $made ) : ?>
				<div class="notice notice-success"><p><strong><?php esc_html_e( 'Demo agency reset. These passwords are shown once — note them now.', 'wic-tp' ); ?></strong></p>
					<ul><?php foreach ( $made as $d ) : ?><li><code><?php echo esc_html( $d['login'] ); ?></code> / <code><?php echo esc_html( $d['pass'] ); ?></code> — <?php echo esc_html( $d['role'] ); ?></li><?php endforeach; ?></ul></div>
			<?php endif; ?>
			<?php if ( $id ) : ?>
				<?php $u = WIC_Agencies::usage( $id ); ?>
				<table class="widefat striped" style="max-width:560px"><tbody>
					<tr><th scope="row"><?php esc_html_e( 'Agency', 'wic-tp' ); ?></th><td><?php echo esc_html( WIC_Agencies::label( $id ) ); ?></td></tr>
					<tr><th scope="row"><?php esc_html_e( 'People', 'wic-tp' ); ?></th><td><?php echo (int) $u['staff']; ?></td></tr>
					<tr><th scope="row"><?php esc_html_e( 'Completions', 'wic-tp' ); ?></th><td><?php echo (int) $u['completions']; ?></td></tr>
					<tr><th scope="row"><?php esc_html_e( 'Try it', 'wic-tp' ); ?></th><td><a href="<?php echo esc_url( add_query_arg( 'wic_agency', WIC_Agencies::get( $id )->slug, wic_page_url( 'portal' ) ) ); ?>"><?php esc_html_e( 'View the portal as the demo agency', 'wic-tp' ); ?></a></td></tr>
				</tbody></table>
			<?php endif; ?>
			<?php if ( self::allowed() ) : ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-top:1em">
					<input type="hidden" name="action" value="wic_demo_agency">
					<input type="hidden" name="op" value="<?php echo $id ? 'reset' : 'create'; ?>">
					<?php wp_nonce_field( 'wic_demo_agency' ); ?>
					<?php if ( $id ) : ?>
						<p><?php esc_html_e( 'Reset wipes the demo agency\'s people and all their progress, answers and certificates, then seeds a supervisor and two learners again (one part-way through, one complete). Its settings and courses are kept. Nothing outside the demo agency is touched.', 'wic-tp' ); ?></p>
						<?php submit_button( __( 'Reset demo agency', 'wic-tp' ), 'delete', 'submit', false, array( 'onclick' => "return confirm('" . esc_js( __( 'Wipe and re-seed the demo agency\'s people and progress?', 'wic-tp' ) ) . "');" ) ); ?>
					<?php else : ?>
						<?php submit_button( __( 'Create the demo agency', 'wic-tp' ), 'primary', 'submit', false ); ?>
					<?php endif; ?>
				</form>
			<?php endif; ?>
		</div>
		<?php
	}
}

add_action( 'wic_init', array( 'WIC_Demo_Agency', 'init' ) );
