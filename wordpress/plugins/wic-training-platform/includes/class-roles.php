<?php
/**
 * Roles, the reports-to line, and the rule that people are deactivated, never deleted.
 *
 * Staff and Intern are a group on the account, not separate roles — so an intern
 * becoming staff is a field change and keeps every record.
 */

defined( 'ABSPATH' ) || exit;

class WIC_Roles {

	const ROLES = array( 'wic_admin', 'wic_supervisor', 'wic_learner', 'wic_author' );

	/** Content permissions are kept separate from people permissions from the start. */
	const CONTENT_CAPS = array(
		'edit_wic_items',
		'edit_others_wic_items',
		'edit_published_wic_items',
		'edit_private_wic_items',
		'publish_wic_items',
		'read_private_wic_items',
		'delete_wic_items',
		'delete_others_wic_items',
		'delete_published_wic_items',
		'delete_private_wic_items',
		'wic_manage_content',
		'upload_files',
	);

	public static function init() {
		add_filter( 'map_meta_cap', array( __CLASS__, 'block_delete' ), 10, 4 );
		add_filter( 'authenticate', array( __CLASS__, 'block_inactive_login' ), 30 );
		add_filter( 'login_redirect', array( __CLASS__, 'login_redirect' ), 10, 3 );
		add_filter( 'show_admin_bar', array( __CLASS__, 'admin_bar' ) );
		add_filter( 'user_row_actions', array( __CLASS__, 'row_actions' ), 10, 2 );
		add_filter( 'manage_users_columns', array( __CLASS__, 'columns' ) );
		add_filter( 'manage_users_custom_column', array( __CLASS__, 'column_value' ), 10, 3 );
	}

	public static function add_roles() {
		$content = array_fill_keys( self::CONTENT_CAPS, true );

		$learner    = array(
			'read'      => true,
			'wic_learn' => true,
		);
		$supervisor = $learner + array(
			'wic_approve'   => true,
			'wic_view_team' => true,
		);
		$admin      = $supervisor + $content + array(
			'wic_view_all'        => true,
			'wic_manage_people'   => true,
			'wic_manage_settings' => true,
			'list_users'          => true,
			'edit_users'          => true,
			'create_users'        => true,
		);
		$author     = array( 'read' => true ) + $content;

		$defs = array(
			'wic_admin'      => array( __( 'WIC Administrator', 'wic-tp' ), $admin ),
			'wic_supervisor' => array( __( 'WIC Supervisor', 'wic-tp' ), $supervisor ),
			'wic_learner'    => array( __( 'WIC Learner', 'wic-tp' ), $learner ),
			'wic_author'     => array( __( 'WIC Content Author', 'wic-tp' ), $author ),
		);
		/**
		 * Modules add roles (vendor, local administrator) or capabilities here.
		 * Each entry: role => array( label, caps ). Caps added to wic_admin are also given to WP administrators.
		 */
		$defs  = apply_filters( 'wic_role_defs', $defs );
		$admin = $defs['wic_admin'][1];

		foreach ( $defs as $role => $def ) {
			remove_role( $role );
			add_role( $role, $def[0], $def[1] );
		}

		$wp_admin = get_role( 'administrator' );
		if ( $wp_admin ) {
			foreach ( array_keys( $admin ) as $cap ) {
				$wp_admin->add_cap( $cap );
			}
		}
	}

	/** No delete path against a person who holds training records. */
	public static function block_delete( $caps, $cap, $user_id, $args ) {
		if ( in_array( $cap, array( 'delete_user', 'remove_user' ), true ) && ! empty( $args[0] ) && wic_is_wic_user( (int) $args[0] ) ) {
			$caps[] = 'do_not_allow';
		}
		return $caps;
	}

	public static function block_inactive_login( $user ) {
		if ( ! ( $user instanceof WP_User ) ) {
			return $user;
		}
		$status = get_user_meta( $user->ID, 'wic_status', true );
		if ( ! $status || 'active' === $status ) {
			return $user;
		}
		$messages = array(
			'pending'     => __( 'Your registration is waiting for your supervisor to approve it.', 'wic-tp' ),
			'rejected'    => __( 'Your registration was not approved. Please contact your agency administrator.', 'wic-tp' ),
			'deactivated' => __( 'This account has been closed. Please contact your agency administrator.', 'wic-tp' ),
		);
		if ( in_array( 'wic_vendor', (array) $user->roles, true ) ) {
			$messages['pending']  = __( 'Your vendor application is waiting for the agency to review it.', 'wic-tp' );
			$messages['rejected'] = __( 'Your vendor application was not approved. Please call the vendor helpline.', 'wic-tp' );
		} elseif ( 'pending' === $status && ! wic_reports_to( $user->ID ) ) {
			$messages['pending'] = __( 'Your registration is waiting for an agency administrator to approve it.', 'wic-tp' );
		}
		return new WP_Error( 'wic_inactive', isset( $messages[ $status ] ) ? $messages[ $status ] : $messages['deactivated'] );
	}

	public static function login_redirect( $redirect_to, $requested, $user ) {
		if ( $user instanceof WP_User && user_can( $user, 'wic_vendor' ) && wic_page_id( 'vendor' ) ) {
			return wic_page_url( 'vendor' );
		}
		if ( $user instanceof WP_User && user_can( $user, 'wic_learn' ) && ! user_can( $user, 'wic_manage_content' ) ) {
			return wic_page_url( 'portal' );
		}
		return $redirect_to;
	}

	public static function admin_bar( $show ) {
		if ( is_user_logged_in() && ! current_user_can( 'wic_manage_content' ) && ! current_user_can( 'edit_posts' ) ) {
			return false;
		}
		return $show;
	}

	/** Every platform role, core plus module roles. */
	public static function all_roles() {
		return array_keys( apply_filters( 'wic_role_defs', array_fill_keys( self::ROLES, array( '', array() ) ) ) );
	}

	public static function supervisors( $for_registration = false ) {
		$args  = array(
			'role__in' => apply_filters( 'wic_supervisor_roles', array( 'wic_supervisor', 'wic_admin' ) ),
			'orderby'  => 'display_name',
		);
		$users = apply_filters( 'wic_supervisors', get_users( $args ), $for_registration );
		return array_values(
			array_filter(
				$users,
				function ( $u ) use ( $for_registration ) {
					if ( 'active' !== wic_user_status( $u->ID ) ) {
						return false;
					}
					// Test and service accounts never appear on the public registration list.
					if ( $for_registration && get_user_meta( $u->ID, 'wic_hide_from_registration', true ) ) {
						return false;
					}
					return true;
				}
			)
		);
	}

	/** Account statuses a profile can be set to. */
	const STATUSES = array( 'active', 'pending', 'rejected', 'deactivated' );

	/**
	 * The WIC Training fields of the WP-admin user profile (an ACF group, acf-users.php) are
	 * saved here. $in holds the posted values by user meta key; a key that is missing is left
	 * as it is. Only people managers change these. Changes to status, reports-to and group are
	 * audited, and the assignment rules re-run for an active account (additive only).
	 */
	public static function save_profile( $user_id, $in ) {
		if ( ! current_user_can( 'wic_manage_people' ) ) {
			return;
		}
		$user_id     = (int) $user_id;
		$old_group   = wic_user_group( $user_id );
		$old_reports = wic_reports_to( $user_id );
		$old_status  = wic_user_status( $user_id );

		$status = isset( $in['wic_status'] ) && in_array( sanitize_key( $in['wic_status'] ), self::STATUSES, true ) ? sanitize_key( $in['wic_status'] ) : $old_status;
		$group  = isset( $in['wic_group'] ) && in_array( $in['wic_group'], array( 'staff', 'intern' ), true ) ? sanitize_key( $in['wic_group'] ) : $old_group;
		$report = isset( $in['wic_reports_to'] ) ? absint( $in['wic_reports_to'] ) : $old_reports;
		if ( $report === $user_id ) {
			$report = 0;
		}

		update_user_meta( $user_id, 'wic_status', $status );
		update_user_meta( $user_id, 'wic_group', $group );
		update_user_meta( $user_id, 'wic_reports_to', $report );
		if ( isset( $in['wic_clinic_id'] ) && class_exists( 'WIC_Clinics' ) ) {
			WIC_Clinics::set_user_clinic( $user_id, absint( $in['wic_clinic_id'] ) );
		} elseif ( isset( $in['wic_clinic'] ) ) {
			update_user_meta( $user_id, 'wic_clinic', sanitize_text_field( (string) $in['wic_clinic'] ) );
		}
		if ( isset( $in['wic_staff_number'] ) ) {
			update_user_meta( $user_id, 'wic_staff_number', sanitize_text_field( (string) $in['wic_staff_number'] ) );
		}
		if ( isset( $in['wic_mentor'] ) ) {
			$mentor = absint( $in['wic_mentor'] );
			update_user_meta( $user_id, 'wic_mentor', $mentor === $user_id ? 0 : $mentor );
		}
		if ( array_key_exists( 'wic_admin_clinics', $in ) ) {
			update_user_meta( $user_id, 'wic_admin_clinics', array_values( array_filter( array_map( 'absint', (array) $in['wic_admin_clinics'] ) ) ) );
		}
		if ( array_key_exists( 'wic_deactivate_on', $in ) ) {
			update_user_meta( $user_id, 'wic_deactivate_on', sanitize_text_field( (string) $in['wic_deactivate_on'] ) );
		}
		if ( array_key_exists( 'wic_hide_from_registration', $in ) ) {
			update_user_meta( $user_id, 'wic_hide_from_registration', empty( $in['wic_hide_from_registration'] ) ? '' : '1' );
		}

		if ( $old_status !== $status ) {
			wic_audit( 'user_status', 'user', $user_id, array( 'from' => $old_status, 'to' => $status ) );
		}
		if ( $old_reports !== $report ) {
			wic_audit( 'user_reports_to', 'user', $user_id, array( 'from' => $old_reports, 'to' => $report ) );
		}
		if ( $old_group !== $group ) {
			wic_audit( 'user_group', 'user', $user_id, array( 'from' => $old_group, 'to' => $group ) );
		}
		// Additive only: re-running the rules never removes anything already assigned or completed.
		if ( 'active' === $status ) {
			WIC_Records::apply_rules( $user_id );
		}
	}

	public static function set_status( $user_id, $status ) {
		$old = wic_user_status( $user_id );
		update_user_meta( $user_id, 'wic_status', $status );
		if ( 'deactivated' === $status && class_exists( 'WP_Session_Tokens' ) ) {
			WP_Session_Tokens::get_instance( $user_id )->destroy_all();
		}
		wic_audit( 'user_status', 'user', $user_id, array( 'from' => $old, 'to' => $status ) );
	}

	public static function row_actions( $actions, $user ) {
		if ( ! current_user_can( 'wic_manage_people' ) || ! wic_is_wic_user( $user->ID ) ) {
			return $actions;
		}
		unset( $actions['delete'], $actions['remove'] );
		$status = wic_user_status( $user->ID );
		$target = 'deactivated' === $status ? 'active' : 'deactivated';
		$label  = 'deactivated' === $status ? __( 'Reactivate', 'wic-tp' ) : __( 'Deactivate', 'wic-tp' );
		$url    = wp_nonce_url( admin_url( 'admin-post.php?action=wic_set_status&user=' . $user->ID . '&status=' . $target ), 'wic_set_status_' . $user->ID );
		$actions['wic_status'] = '<a href="' . esc_url( $url ) . '">' . esc_html( $label ) . '</a>';
		return $actions;
	}

	public static function columns( $cols ) {
		$cols['wic_status']  = __( 'WIC status', 'wic-tp' );
		$cols['wic_reports'] = __( 'Reports to', 'wic-tp' );
		return $cols;
	}

	public static function column_value( $value, $column, $user_id ) {
		if ( 'wic_status' === $column ) {
			return wic_is_wic_user( $user_id ) ? esc_html( ucfirst( wic_user_status( $user_id ) ) . ' · ' . wic_group_label( wic_user_group( $user_id ) ) ) : '—';
		}
		if ( 'wic_reports' === $column ) {
			$sup = wic_reports_to( $user_id );
			return $sup && get_userdata( $sup ) ? esc_html( get_userdata( $sup )->display_name ) : '—';
		}
		return $value;
	}
}
