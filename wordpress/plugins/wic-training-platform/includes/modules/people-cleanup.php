<?php
/**
 * Remove learners: a one-time clean-up for a site administrator.
 *
 * Permanently deletes every WIC Learner except the ones ticked to keep, together with
 * their progress, answers, certificates and signatures (every platform table with a
 * user_id column). The audit trail is kept, and each deletion is written to it.
 *
 * This is the one exception to "people are deactivated, never deleted" (WIC_Roles::block_delete).
 * It never touches administrators, supervisors, authors or the person running it.
 */

defined( 'ABSPATH' ) || exit;

class WIC_People_Cleanup {

	const ROLE = 'wic_learner';
	const KEEP = 10;

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 32 );
		add_action( 'admin_post_wic_remove_learners', array( __CLASS__, 'handle' ) );
	}

	public static function menu() {
		add_submenu_page( 'wic-platform', __( 'Remove learners', 'wic-tp' ), __( 'Remove learners', 'wic-tp' ), 'manage_options', 'wic-remove-learners', array( __CLASS__, 'page' ) );
	}

	/** A site administrator who is not scoped to one agency. */
	private static function allowed() {
		return current_user_can( 'manage_options' ) && current_user_can( 'delete_users' ) && ! wic_user_agency_id( get_current_user_id() );
	}

	/** Learners that may be removed: never an administrator or the current user. */
	private static function learners() {
		$users = get_users(
			array(
				'role'    => self::ROLE,
				'orderby' => 'display_name',
			)
		);
		return array_values(
			array_filter(
				$users,
				function ( $u ) {
					return (int) $u->ID !== get_current_user_id() && ! user_can( $u, 'manage_options' );
				}
			)
		);
	}

	/** Completions per user, one query. */
	private static function completions( $ids ) {
		global $wpdb;
		if ( ! $ids ) {
			return array();
		}
		$in   = implode( ',', array_map( 'intval', $ids ) );
		$rows = $wpdb->get_results( 'SELECT user_id, COUNT(*) AS n FROM ' . wic_table( 'completions' ) . " WHERE user_id IN ($in) GROUP BY user_id" ); // phpcs:ignore WordPress.DB.PreparedSQL -- integers.
		$out  = array();
		foreach ( (array) $rows as $r ) {
			$out[ (int) $r->user_id ] = (int) $r->n;
		}
		return $out;
	}

	/** Suggested keepers: the preview's staff and new-starter people first, then the learners with the most completions. */
	private static function suggested( $learners, $done ) {
		$ids   = wp_list_pluck( $learners, 'ID' );
		$ids   = array_map( 'intval', $ids );
		$state = get_option( 'wic_demo_state', array() );
		$keep  = array();
		foreach ( array( 'staff', 'new_starter' ) as $k ) {
			$uid = isset( $state['personas'][ $k ] ) ? (int) $state['personas'][ $k ] : 0;
			if ( $uid && in_array( $uid, $ids, true ) ) {
				$keep[] = $uid;
			}
		}
		usort(
			$ids,
			function ( $a, $b ) use ( $done ) {
				return ( isset( $done[ $b ] ) ? $done[ $b ] : 0 ) - ( isset( $done[ $a ] ) ? $done[ $a ] : 0 );
			}
		);
		foreach ( $ids as $id ) {
			if ( count( $keep ) >= self::KEEP ) {
				break;
			}
			if ( ! in_array( $id, $keep, true ) ) {
				$keep[] = $id;
			}
		}
		return $keep;
	}

	/** Every platform table with a user_id column, except the audit trail. */
	private static function people_tables() {
		global $wpdb;
		$out = array();
		foreach ( (array) $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . 'wic_' ) . '%' ) ) as $t ) {
			if ( false !== strpos( $t, 'audit' ) ) {
				continue;
			}
			if ( $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM `$t` LIKE %s", 'user_id' ) ) ) { // phpcs:ignore WordPress.DB.PreparedSQL -- table name from SHOW TABLES.
				$out[] = $t;
			}
		}
		return $out;
	}

	public static function handle() {
		check_admin_referer( 'wic_remove_learners' );
		if ( ! self::allowed() ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'wic-tp' ), '', array( 'response' => 403 ) );
		}
		if ( ! isset( $_POST['confirm'] ) || 'DELETE' !== trim( (string) wp_unslash( $_POST['confirm'] ) ) ) {
			wp_safe_redirect( admin_url( 'admin.php?page=wic-remove-learners&err=confirm' ) );
			exit;
		}
		$keep = isset( $_POST['keep'] ) ? array_map( 'intval', (array) wp_unslash( $_POST['keep'] ) ) : array();
		$gone = array();
		foreach ( self::learners() as $u ) {
			if ( ! in_array( (int) $u->ID, $keep, true ) ) {
				$gone[ (int) $u->ID ] = $u->user_login;
			}
		}
		if ( $gone ) {
			global $wpdb;
			if ( function_exists( 'set_time_limit' ) ) {
				@set_time_limit( 300 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			}
			$in = implode( ',', array_keys( $gone ) );
			foreach ( self::people_tables() as $t ) {
				$wpdb->query( "DELETE FROM `$t` WHERE user_id IN ($in)" ); // phpcs:ignore WordPress.DB.PreparedSQL -- integers and a table name from SHOW TABLES.
			}
			require_once ABSPATH . 'wp-admin/includes/user.php';
			foreach ( $gone as $id => $login ) {
				wp_delete_user( $id );
				wic_audit( 'learner_delete', 'user', $id, array( 'login' => $login ) );
			}
		}
		wic_audit( 'learners_removed', 'user', 0, array( 'removed' => count( $gone ), 'kept' => count( $keep ) ) );
		wp_safe_redirect( admin_url( 'admin.php?page=wic-remove-learners&removed=' . count( $gone ) ) );
		exit;
	}

	public static function page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$learners = self::learners();
		$ids      = array_map( 'intval', wp_list_pluck( $learners, 'ID' ) );
		$done     = self::completions( $ids );
		$keep     = self::suggested( $learners, $done );
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Remove learners', 'wic-tp' ); ?></h1>
			<?php if ( isset( $_GET['removed'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification ?>
				<div class="notice notice-success"><p><?php echo esc_html( sprintf( /* translators: %d: number of people */ __( '%d learners and their records were deleted. Each one is in the audit log.', 'wic-tp' ), (int) $_GET['removed'] ) ); // phpcs:ignore WordPress.Security.NonceVerification ?></p></div>
			<?php endif; ?>
			<?php if ( isset( $_GET['err'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification ?>
				<div class="notice notice-error"><p><?php esc_html_e( 'Nothing was deleted. Type DELETE in the box to confirm.', 'wic-tp' ); ?></p></div>
			<?php endif; ?>
			<p><?php esc_html_e( 'Permanently deletes every WIC Learner that is not ticked below, with their progress, answers, certificates and signatures. Administrators, supervisors and authors are not touched. This cannot be undone: take a backup first.', 'wic-tp' ); ?></p>
			<?php if ( ! $learners ) : ?>
				<p><strong><?php esc_html_e( 'There are no WIC Learners to remove.', 'wic-tp' ); ?></strong></p>
			<?php elseif ( self::allowed() ) : ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="wic_remove_learners">
					<?php wp_nonce_field( 'wic_remove_learners' ); ?>
					<p>
						<?php echo esc_html( sprintf( /* translators: 1: learners, 2: suggested keepers */ __( '%1$d learners. %2$d are ticked to keep: the preview\'s staff member and new starter, then those with the most completions. Change the ticks as you like.', 'wic-tp' ), count( $learners ), count( $keep ) ) ); ?>
						<strong id="wic-rl-count"></strong>
					</p>
					<table class="widefat striped" style="max-width:900px">
						<thead><tr><th style="width:4em"><?php esc_html_e( 'Keep', 'wic-tp' ); ?></th><th><?php esc_html_e( 'Name', 'wic-tp' ); ?></th><th><?php esc_html_e( 'Username', 'wic-tp' ); ?></th><th><?php esc_html_e( 'Email', 'wic-tp' ); ?></th><th><?php esc_html_e( 'Completions', 'wic-tp' ); ?></th></tr></thead>
						<tbody>
						<?php foreach ( $learners as $u ) : ?>
							<tr>
								<td><input type="checkbox" class="wic-rl-keep" name="keep[]" value="<?php echo (int) $u->ID; ?>" <?php checked( in_array( (int) $u->ID, $keep, true ) ); ?> aria-label="<?php echo esc_attr( sprintf( /* translators: %s: name */ __( 'Keep %s', 'wic-tp' ), $u->display_name ) ); ?>"></td>
								<td><?php echo esc_html( $u->display_name ); ?></td>
								<td><code><?php echo esc_html( $u->user_login ); ?></code></td>
								<td><?php echo esc_html( $u->user_email ); ?></td>
								<td><?php echo (int) ( isset( $done[ (int) $u->ID ] ) ? $done[ (int) $u->ID ] : 0 ); ?></td>
							</tr>
						<?php endforeach; ?>
						</tbody>
					</table>
					<p style="margin-top:1.5em">
						<label for="wic-rl-confirm"><?php esc_html_e( 'Type DELETE to confirm:', 'wic-tp' ); ?></label>
						<input type="text" id="wic-rl-confirm" name="confirm" autocomplete="off" style="width:10em">
					</p>
					<?php submit_button( __( 'Delete the unticked learners', 'wic-tp' ), 'delete', 'submit', false ); ?>
				</form>
				<script>
				( function () {
					var boxes = document.querySelectorAll( '.wic-rl-keep' ), out = document.getElementById( 'wic-rl-count' );
					function count() {
						var k = 0;
						boxes.forEach( function ( b ) { if ( b.checked ) { k++; } } );
						out.textContent = <?php echo wp_json_encode( __( 'Keeping %1$d, deleting %2$d.', 'wic-tp' ) ); ?>.replace( '%1$d', k ).replace( '%2$d', boxes.length - k );
					}
					boxes.forEach( function ( b ) { b.addEventListener( 'change', count ); } );
					count();
				} )();
				</script>
			<?php else : ?>
				<p><?php esc_html_e( 'Only a site administrator who is not limited to one agency can remove learners.', 'wic-tp' ); ?></p>
			<?php endif; ?>
		</div>
		<?php
	}
}

add_action( 'wic_init', array( 'WIC_People_Cleanup', 'init' ) );
