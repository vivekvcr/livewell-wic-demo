<?php
/**
 * Small shared helpers for the forms, classroom, competency, paths and library modules.
 */

defined( 'ABSPATH' ) || exit;

class WIC_E {

	/** People the viewer manages, excluding themself, active only, sorted by name. */
	public static function team( $uid ) {
		$out = array();
		foreach ( array_diff( wic_scope_user_ids( $uid ), array( (int) $uid ) ) as $id ) {
			if ( 'active' !== wic_user_status( $id ) ) {
				continue;
			}
			$u = get_userdata( $id );
			if ( $u ) {
				$out[] = $u;
			}
		}
		usort(
			$out,
			function ( $a, $b ) {
				return strcasecmp( $a->display_name, $b->display_name );
			}
		);
		return $out;
	}

	/** Published posts of a type as id => title. */
	public static function options( $type, $status = 'publish' ) {
		$posts = get_posts(
			array(
				'post_type'      => $type,
				'post_status'    => $status,
				'posts_per_page' => -1,
				'orderby'        => 'title',
				'order'          => 'ASC',
			)
		);
		$out   = array();
		foreach ( $posts as $p ) {
			$out[ $p->ID ] = $p->post_title;
		}
		return $out;
	}

	/** Register a platform content type the way class-content.php does. */
	public static function register_type( $type, $plural, $singular, $supports = array( 'title', 'editor', 'revisions' ), $extra = array() ) {
		register_post_type(
			$type,
			array_merge(
				array(
					'public'          => false,
					'show_ui'         => true,
					'show_in_menu'    => 'wic-platform',
					'show_in_rest'    => false,
					'capability_type' => array( 'wic_item', 'wic_items' ),
					'map_meta_cap'    => true,
					'supports'        => $supports,
					'labels'          => array(
						'name'          => $plural,
						'singular_name' => $singular,
						/* translators: %s: content type name */
						'add_new_item'  => sprintf( __( 'Add %s', 'wic-tp' ), strtolower( $singular ) ),
						/* translators: %s: content type name */
						'edit_item'     => sprintf( __( 'Edit %s', 'wic-tp' ), strtolower( $singular ) ),
					),
				),
				$extra
			)
		);
	}

	/**
	 * Does a person match a "required for" rule? Empty rule matches nobody.
	 *
	 * Job roles from the agency set-up list travel inside $roles as "job:<key>", so every
	 * form, path and document that already targets roles can target job roles too without
	 * a new meta key or any change in the modules that call this.
	 */
	public static function matches( $user_id, $groups, $roles, $agency ) {
		$groups = array_filter( (array) $groups );
		$roles  = array_filter( (array) $roles );
		if ( ! $groups && ! $roles ) {
			return false;
		}
		if ( (int) $agency && (int) $agency !== wic_user_agency_id( $user_id ) ) {
			return false;
		}
		$user = get_userdata( $user_id );
		if ( ! $user ) {
			return false;
		}
		if ( $groups && in_array( wic_user_group( $user_id ), $groups, true ) ) {
			return true;
		}
		$job = function_exists( 'wic_user_job_role' ) ? wic_user_job_role( $user_id ) : '';
		if ( '' !== $job && in_array( 'job:' . $job, $roles, true ) ) {
			return true;
		}
		return (bool) array_intersect( $roles, (array) $user->roles );
	}

	public static function deny() {
		wp_die( esc_html__( 'You do not have permission to do that.', 'wic-tp' ), '', array( 'response' => 403 ) );
	}

	/** A person picker limited to the viewer's scope. */
	public static function person_select( $name, $id, $uid, $selected = 0, $required = true ) {
		echo '<select name="' . esc_attr( $name ) . '" id="' . esc_attr( $id ) . '"' . ( $required ? ' required' : '' ) . '><option value="">' . esc_html__( 'Choose a person', 'wic-tp' ) . '</option>';
		foreach ( self::team( $uid ) as $u ) {
			echo '<option value="' . (int) $u->ID . '" ' . selected( (int) $selected, (int) $u->ID, false ) . '>' . esc_html( $u->display_name . ( wic_user_clinic_name( $u->ID ) ? ' — ' . wic_user_clinic_name( $u->ID ) : '' ) ) . '</option>';
		}
		echo '</select>';
	}

	public static function post_url() {
		return admin_url( 'admin-post.php' );
	}
}
