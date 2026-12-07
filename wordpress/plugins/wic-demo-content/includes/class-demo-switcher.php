<?php
/**
 * "View as": an administrator (manage_options) switches to one of the sample people in one
 * click and back again. It lives in the toolbar as a small "View as" menu, visible to
 * administrators only. While viewing as someone, a small corner button leads back; it is
 * shown only to a browser carrying the signed cookie of the administrator who switched.
 * Sample people have unusable passwords; no password is ever created or shown.
 */

defined( 'ABSPATH' ) || exit;

class WIC_Demo_Switcher {

	const COOKIE = 'wic_demo_orig';

	public static function init() {
		add_action( 'admin_post_wic_demo_switch', array( __CLASS__, 'switch_to' ) );
		add_action( 'admin_bar_menu', array( __CLASS__, 'toolbar' ), 90 );
		add_action( 'wp_footer', array( __CLASS__, 'back_button' ) );
		add_action( 'admin_footer', array( __CLASS__, 'back_button' ) );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'wp_logout', array( __CLASS__, 'forget' ) );
	}

	public static function personas() {
		return array(
			'state_admin' => array( __( 'State administrator', 'wic-demo' ), __( 'Whole agency: reports, compliance, settings', 'wic-demo' ) ),
			'local_admin' => array( __( 'Local administrator', 'wic-demo' ), __( 'North Valley region: four clinics', 'wic-demo' ) ),
			'supervisor'  => array( __( 'Supervisor', 'wic-demo' ), __( 'Team progress, overdue list, approvals, sign-offs', 'wic-demo' ) ),
			'staff'       => array( __( 'Staff member', 'wic-demo' ), __( 'Courses in progress, one overdue', 'wic-demo' ) ),
			'new_starter' => array( __( 'New starter', 'wic-demo' ), __( 'First week, learning path, mentor', 'wic-demo' ) ),
			'author'      => array( __( 'Content author', 'wic-demo' ), __( 'Build and edit courses in the portal', 'wic-demo' ) ),
			'vendor'      => array( __( 'Vendor (store)', 'wic-demo' ), __( 'Vendor portal and yearly training', 'wic-demo' ) ),
		);
	}

	/** The administrator this browser started from, if the signed cookie is genuine. */
	public static function original() {
		if ( empty( $_COOKIE[ self::COOKIE ] ) ) {
			return 0;
		}
		$parts = explode( '|', sanitize_text_field( wp_unslash( $_COOKIE[ self::COOKIE ] ) ) );
		if ( 2 !== count( $parts ) ) {
			return 0;
		}
		$id = absint( $parts[0] );
		if ( ! $id || ! hash_equals( wp_hash( 'wic-demo-orig-' . $id ), $parts[1] ) || ! user_can( $id, 'manage_options' ) ) {
			return 0;
		}
		return $id;
	}

	/** An administrator, or an administrator currently viewing as someone else. */
	public static function can_switch() {
		return current_user_can( 'manage_options' ) || self::original();
	}

	private static function set_cookie( $admin_id ) {
		$value = $admin_id ? $admin_id . '|' . wp_hash( 'wic-demo-orig-' . $admin_id ) : '';
		setcookie( self::COOKIE, $value, $admin_id ? 0 : time() - HOUR_IN_SECONDS, COOKIEPATH ? COOKIEPATH : '/', COOKIE_DOMAIN, is_ssl(), true );
	}

	public static function forget() {
		if ( ! self::original() || current_user_can( 'manage_options' ) ) {
			self::set_cookie( 0 );
		}
	}

	public static function switch_to() {
		check_admin_referer( 'wic_demo_switch' );
		if ( ! self::can_switch() ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'wic-demo' ), '', array( 'response' => 403 ) );
		}
		$orig = current_user_can( 'manage_options' ) && ! self::original() ? get_current_user_id() : self::original();
		$to   = isset( $_GET['to'] ) ? sanitize_key( $_GET['to'] ) : '';
		$map  = WIC_Demo_Seeder::state();
		$map  = isset( $map['personas'] ) ? $map['personas'] : array();

		if ( 'back' === $to ) {
			$target = $orig;
		} elseif ( isset( $map[ $to ] ) ) {
			$target = (int) $map[ $to ];
		} else {
			$target = 0;
		}
		if ( ! $target || ! get_userdata( $target ) ) {
			wp_die( esc_html__( 'That person is not in the sample data. Load the sample data first.', 'wic-demo' ), '', array( 'response' => 404, 'back_link' => true ) );
		}
		// Only sample accounts, or the original administrator, can be switched to.
		if ( 'back' !== $to && ! get_user_meta( $target, 'wic_demo', true ) ) {
			wp_die( esc_html__( 'Only sample accounts can be viewed this way.', 'wic-demo' ), '', array( 'response' => 403 ) );
		}

		wp_clear_auth_cookie();
		wp_set_current_user( $target );
		wp_set_auth_cookie( $target, false );
		self::set_cookie( 'back' === $to ? 0 : $orig );
		if ( function_exists( 'wic_audit' ) ) {
			wic_audit( 'view_as', 'user', $target, array( 'as' => $to ) );
		}

		if ( 'back' === $to ) {
			$url = admin_url( 'admin.php?page=wic-demo' );
		} elseif ( 'vendor' === $to && function_exists( 'wic_page_id' ) && wic_page_id( 'vendor' ) ) {
			$url = wic_page_url( 'vendor' );
		} elseif ( 'author' === $to && function_exists( 'wic_portal_url' ) ) {
			$url = wic_portal_url( 'authoring' );
		} else {
			$url = function_exists( 'wic_page_url' ) ? wic_page_url( 'portal' ) : home_url( '/' );
		}
		wp_safe_redirect( $url );
		exit;
	}

	public static function url( $to ) {
		return wp_nonce_url( admin_url( 'admin-post.php?action=wic_demo_switch&to=' . rawurlencode( $to ) ), 'wic_demo_switch' );
	}

	public static function assets() {
		if ( self::can_switch() && WIC_Demo_Seeder::is_loaded() ) {
			wp_enqueue_style( 'wic-view-as', WIC_DEMO_URL . 'assets/demo-panel.css', array(), WIC_DEMO_VERSION );
		}
	}

	/** "View as" in the toolbar, for administrators (and for the way back while viewing as someone). */
	public static function toolbar( $bar ) {
		if ( ! self::can_switch() || ! WIC_Demo_Seeder::is_loaded() ) {
			return;
		}
		$state   = WIC_Demo_Seeder::state();
		$map     = isset( $state['personas'] ) ? $state['personas'] : array();
		$current = get_current_user_id();
		$bar->add_node(
			array(
				'id'    => 'wic-view-as',
				'title' => esc_html__( 'View as', 'wic-demo' ),
				'href'  => admin_url( 'admin.php?page=wic-demo' ),
			)
		);
		if ( self::original() && ! current_user_can( 'manage_options' ) ) {
			$bar->add_node(
				array(
					'parent' => 'wic-view-as',
					'id'     => 'wic-view-as-back',
					'title'  => esc_html__( 'Back to my account', 'wic-demo' ),
					'href'   => self::url( 'back' ),
				)
			);
		}
		foreach ( self::personas() as $key => $p ) {
			if ( empty( $map[ $key ] ) ) {
				continue;
			}
			$u = get_userdata( (int) $map[ $key ] );
			$bar->add_node(
				array(
					'parent' => 'wic-view-as',
					'id'     => 'wic-view-as-' . $key,
					'title'  => esc_html( $p[0] . ( $u ? ' — ' . $u->display_name : '' ) ) . ( (int) $map[ $key ] === (int) $current ? ' ✓' : '' ),
					'href'   => self::url( $key ),
					'meta'   => array( 'title' => $p[1] ),
				)
			);
		}
	}

	/** While viewing as someone: a small corner button back to the administrator's own account. */
	public static function back_button() {
		if ( ! self::original() || current_user_can( 'manage_options' ) ) {
			return;
		}
		$u = wp_get_current_user();
		?>
		<a class="wic-viewas-back" href="<?php echo esc_url( self::url( 'back' ) ); ?>" title="<?php esc_attr_e( 'Back to my account', 'wic-demo' ); ?>">
			<?php
			/* translators: %s: person's name */
			echo esc_html( sprintf( __( 'Viewing as %s', 'wic-demo' ), $u->display_name ) );
			?>
			<span aria-hidden="true">&middot;</span> <strong><?php esc_html_e( 'Back', 'wic-demo' ); ?></strong>
		</a>
		<?php
	}
}
