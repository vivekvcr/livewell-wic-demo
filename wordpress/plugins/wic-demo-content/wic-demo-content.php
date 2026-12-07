<?php
/**
 * Plugin Name:      WIC Sample Data
 * Description:      Loads realistic sample data into the WIC Training Platform for presentations and training: three local agencies, twelve clinics, about 120 staff and eighteen months of training history, plus an administrator-only "View as" switcher. Removable in one click. Do not install on a live site.
 * Version:          1.1.0
 * Requires at least: 6.5
 * Requires PHP:     7.4
 * Requires Plugins: wic-training-platform
 * Text Domain:      wic-demo
 */

defined( 'ABSPATH' ) || exit;

// Folder, file, option, class and function names keep their original wic_demo / WIC_Demo prefix:
// blueprints and other code refer to them.
define( 'WIC_DEMO_VERSION', '1.1.0' );
define( 'WIC_DEMO_DIR', plugin_dir_path( __FILE__ ) );
define( 'WIC_DEMO_URL', plugin_dir_url( __FILE__ ) );

require_once WIC_DEMO_DIR . 'includes/trait-demo-modules.php';
require_once WIC_DEMO_DIR . 'includes/class-demo-seeder.php';
require_once WIC_DEMO_DIR . 'includes/class-demo-switcher.php';

register_activation_hook(
	__FILE__,
	function () {
		// The platform may be activated in the same request; seed once everything is loaded.
		update_option( 'wic_demo_seed_pending', 1, false );
	}
);

add_action(
	'plugins_loaded',
	function () {
		if ( ! class_exists( 'WIC_Records' ) ) {
			add_action(
				'admin_notices',
				function () {
					echo '<div class="notice notice-error"><p>' . esc_html__( 'WIC Sample Data needs the WIC Training Platform plugin to be active.', 'wic-demo' ) . '</p></div>';
				}
			);
			return;
		}
		WIC_Demo_Switcher::init();
		add_action( 'admin_menu', 'wic_demo_menu', 20 );
		add_action( 'admin_post_wic_demo_load', 'wic_demo_handle' );
		add_action( 'admin_post_wic_demo_remove', 'wic_demo_handle' );
		// Seed after activation, once the platform's content types and tables exist.
		add_action(
			'wp_loaded',
			function () {
				if ( get_option( 'wic_demo_seed_pending' ) && is_admin() && current_user_can( 'manage_options' ) ) {
					delete_option( 'wic_demo_seed_pending' );
					WIC_Demo_Seeder::seed();
				}
			}
		);
	},
	20
);

function wic_demo_menu() {
	$parent = menu_page_url( 'wic-platform', false ) ? 'wic-platform' : 'tools.php';
	add_submenu_page( $parent, __( 'Sample data', 'wic-demo' ), __( 'Sample data', 'wic-demo' ), 'manage_options', 'wic-demo', 'wic_demo_page' );
}

function wic_demo_handle() {
	check_admin_referer( 'wic_demo_admin' );
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'You do not have permission to do that.', 'wic-demo' ), '', array( 'response' => 403 ) );
	}
	$action = isset( $_POST['action'] ) ? sanitize_key( $_POST['action'] ) : '';
	if ( 'wic_demo_remove' === $action ) {
		WIC_Demo_Seeder::reset();
		$msg = 'removed';
	} else {
		$r   = WIC_Demo_Seeder::seed();
		$msg = is_wp_error( $r ) ? 'failed' : 'loaded';
	}
	wp_safe_redirect( admin_url( 'admin.php?page=wic-demo&wic_demo=' . $msg ) );
	exit;
}

function wic_demo_page() {
	global $wpdb;
	$state  = WIC_Demo_Seeder::state();
	$loaded = WIC_Demo_Seeder::is_loaded();
	$msg    = isset( $_GET['wic_demo'] ) ? sanitize_key( $_GET['wic_demo'] ) : '';
	$notes  = array(
		'loaded'  => array( 'success', __( 'Sample data loaded.', 'wic-demo' ) ),
		'removed' => array( 'success', __( 'Sample data removed.', 'wic-demo' ) ),
		'failed'  => array( 'error', __( 'The sample data could not be loaded. Is the WIC Training Platform active?', 'wic-demo' ) ),
	);

	?>
	<div class="wrap">
		<h1><?php esc_html_e( 'Sample data', 'wic-demo' ); ?></h1>
		<?php if ( isset( $notes[ $msg ] ) ) : ?>
			<div class="notice notice-<?php echo esc_attr( $notes[ $msg ][0] ); ?>"><p><?php echo esc_html( $notes[ $msg ][1] ); ?></p></div>
		<?php endif; ?>
		<p><?php esc_html_e( 'Every person, clinic, store and record loaded here is invented. Removing it deletes the sample accounts directly from the database — something the platform itself never does to real people — and removes only what it created.', 'wic-demo' ); ?></p>

		<?php if ( $loaded ) : ?>
			<?php
			$users = array_values( array_filter( array_map( 'intval', $state['users'] ) ) );
			$in    = $users ? implode( ',', $users ) : '0';
			$count = function ( $table, $where = '' ) use ( $wpdb, $in ) {
				$wpdb->suppress_errors( true );
				$n = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . wic_table( $table ) . " WHERE user_id IN ($in)" . $where ); // phpcs:ignore WordPress.DB.PreparedSQL -- integer list and fixed clauses.
				$wpdb->suppress_errors( false );
				return $n;
			};
			$roles = array();
			foreach ( $users as $uid ) {
				$u = get_userdata( $uid );
				if ( $u ) {
					foreach ( (array) $u->roles as $r ) {
						$roles[ $r ] = isset( $roles[ $r ] ) ? $roles[ $r ] + 1 : 1;
					}
				}
			}
			$names = wp_roles()->get_names();
			$role_text = array();
			foreach ( $roles as $r => $n ) {
				$role_text[] = ( isset( $names[ $r ] ) ? translate_user_role( $names[ $r ] ) : $r ) . ': ' . $n;
			}
			$rows = array(
				__( 'People', 'wic-demo' )              => count( $users ),
				__( 'Local agencies', 'wic-demo' )      => count( WIC_Demo_Seeder::regions() ),
				__( 'Clinics', 'wic-demo' )             => count( (array) $state['clinics'] ) + ( isset( $state['clinics_kept'] ) ? count( $state['clinics_kept'] ) : 0 ),
				__( 'Courses', 'wic-demo' )             => count( (array) $state['courses'] ),
				__( 'Assignments', 'wic-demo' )         => $count( 'assignments' ),
				__( 'Completions', 'wic-demo' )         => $count( 'completions' ),
				__( 'Certificates', 'wic-demo' )        => $count( 'certificates' ),
				__( 'Revoked certificates', 'wic-demo' ) => $count( 'certificates', " AND status = 'revoked'" ),
				__( 'Answers recorded', 'wic-demo' )    => $count( 'attempts' ),
				__( 'Signatures', 'wic-demo' )          => $count( 'signatures' ),
				__( 'Session places', 'wic-demo' )      => $count( 'roster' ),
				__( 'Refreshers', 'wic-demo' )          => $count( 'boost_rounds' ),
				__( 'Help tickets', 'wic-demo' )        => $count( 'help_tickets' ),
				__( 'Notifications', 'wic-demo' )       => $count( 'events' ),
			);
			?>
			<p>
				<?php
				/* translators: 1: date and time, 2: seconds */
				echo esc_html( sprintf( __( 'Loaded %1$s in %2$s seconds.', 'wic-demo' ), $state['seeded_at'], isset( $state['timings']['total'] ) ? $state['timings']['total'] : '?' ) );
				?>
			</p>
			<table class="widefat striped" style="max-width:520px"><tbody>
				<?php foreach ( $rows as $label => $n ) : ?>
					<tr><td><?php echo esc_html( $label ); ?></td><td><strong><?php echo (int) $n; ?></strong></td></tr>
				<?php endforeach; ?>
				<tr><td><?php esc_html_e( 'By role', 'wic-demo' ); ?></td><td><?php echo esc_html( implode( ' · ', $role_text ) ); ?></td></tr>
			</tbody></table>
			<?php if ( ! empty( $state['db_notes'] ) ) : ?>
				<p class="description"><?php echo esc_html( implode( ' | ', array_slice( (array) $state['db_notes'], 0, 3 ) ) ); ?></p>
			<?php endif; ?>

			<h2><?php esc_html_e( 'View as', 'wic-demo' ); ?></h2>
			<p><?php esc_html_e( 'See the portal as one of these people. Only administrators can do this; the "View as" item in the toolbar brings you back.', 'wic-demo' ); ?></p>
			<table class="widefat striped" style="max-width:720px"><tbody>
				<?php foreach ( WIC_Demo_Switcher::personas() as $key => $p ) : ?>
					<?php
					if ( empty( $state['personas'][ $key ] ) ) {
						continue;
					}
					$u = get_userdata( (int) $state['personas'][ $key ] );
					?>
					<tr>
						<td><strong><?php echo esc_html( $p[0] ); ?></strong><br><span class="description"><?php echo esc_html( $p[1] ); ?></span></td>
						<td><?php echo esc_html( $u ? $u->display_name : '' ); ?></td>
						<td><a class="button" href="<?php echo esc_url( WIC_Demo_Switcher::url( $key ) ); ?>"><?php esc_html_e( 'View as', 'wic-demo' ); ?></a></td>
					</tr>
				<?php endforeach; ?>
			</tbody></table>
		<?php else : ?>
			<p><?php esc_html_e( 'No sample data is loaded.', 'wic-demo' ); ?></p>
		<?php endif; ?>

		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-top:20px;display:flex;gap:8px">
			<?php wp_nonce_field( 'wic_demo_admin' ); ?>
			<button class="button button-primary" name="action" value="wic_demo_load" onclick="return confirm('<?php echo esc_js( $loaded ? __( 'Remove the current sample data and load it fresh?', 'wic-demo' ) : __( 'Load the sample data?', 'wic-demo' ) ); ?>')"><?php echo $loaded ? esc_html__( 'Reset sample data', 'wic-demo' ) : esc_html__( 'Load sample data', 'wic-demo' ); ?></button>
			<?php if ( $loaded ) : ?>
				<button class="button" name="action" value="wic_demo_remove" onclick="return confirm('<?php echo esc_js( __( 'Remove all sample data?', 'wic-demo' ) ); ?>')"><?php esc_html_e( 'Remove sample data', 'wic-demo' ); ?></button>
			<?php endif; ?>
		</form>
	</div>
	<?php
}
