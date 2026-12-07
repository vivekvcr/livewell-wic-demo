<?php
/**
 * ACF groups on the WP-admin user profile (profile.php and user-edit.php):
 * - "WIC Training": status, group, reports-to, clinic, staff number, mentor, the clinics a
 *   local administrator looks after, leaving date, hidden from the registration list;
 * - "Agency": which agency the person belongs to (platform administrators, several agencies);
 * - "Job role and agency profile fields": the set-up list job role and custom profile fields.
 *
 * Fields are named after the user meta the platform reads (wic_status, wic_group,
 * wic_reports_to, wic_clinic_id, wic_agency_id, wic_job_role, wic_pf_<key>…). ACF never stores
 * them: WIC_ACF_Store takes the posted values and hands them to the platform's own functions,
 * so every rule of the old profile boxes still applies — only people managers see or change
 * them, only platform administrators move people between agencies, changes are audited, the
 * assignment rules re-run on a change of status, group or job role, and clinics are the
 * current agency's (WIC_Clinics::all()).
 */

defined( 'ABSPATH' ) || exit;

add_action(
	'acf/include_fields',
	function () {
		if ( ! WIC_ACF::active() || ! class_exists( 'WIC_ACF_Store' ) ) {
			return;
		}
		// Only people managers see these groups at all, as before; the savers check again.
		if ( ! current_user_can( 'wic_manage_people' ) ) {
			return;
		}
		$s      = 'WIC_ACF_Store';
		$people = function ( $f ) {
			return current_user_can( 'wic_manage_people' ) ? $f : false;
		};

		/* -------------------------------------------------------------- */
		/* WIC Training (class-roles.php)                                 */
		/* -------------------------------------------------------------- */
		$k       = 'acf_user_wic';
		$clinics = class_exists( 'WIC_Clinics' );
		$fields  = array(
			array(
				'name'         => 'wic_status',
				'label'        => __( 'Account status', 'wic-tp' ),
				'type'         => 'select',
				'choices'      => array(
					'active'      => __( 'Active', 'wic-tp' ),
					'pending'     => __( 'Pending', 'wic-tp' ),
					'rejected'    => __( 'Rejected', 'wic-tp' ),
					'deactivated' => __( 'Deactivated', 'wic-tp' ),
				),
				'instructions' => __( 'Closing an account keeps every completion record. Accounts are never deleted.', 'wic-tp' ),
			),
			array(
				'name'         => 'wic_group',
				'label'        => __( 'Learner group', 'wic-tp' ),
				'type'         => 'select',
				'choices'      => array(
					'staff'  => __( 'Staff', 'wic-tp' ),
					'intern' => __( 'Intern', 'wic-tp' ),
				),
				'instructions' => __( 'Changing group keeps all progress and adds any newly required courses.', 'wic-tp' ),
			),
			array(
				'name'    => 'wic_reports_to',
				'label'   => __( 'Reports to', 'wic-tp' ),
				'type'    => 'select',
				'choices' => array(),
			),
			$clinics
				? array(
					'name'    => 'wic_clinic_id',
					'label'   => __( 'Clinic', 'wic-tp' ),
					'type'    => 'select',
					'choices' => array(),
				)
				: array(
					'name'  => 'wic_clinic',
					'label' => __( 'Clinic', 'wic-tp' ),
					'type'  => 'text',
				),
			array(
				'name'         => 'wic_staff_number',
				'label'        => __( 'Staff number', 'wic-tp' ),
				'type'         => 'text',
				'instructions' => __( 'Used to match this person against an HR list.', 'wic-tp' ),
			),
			array(
				'name'    => 'wic_mentor',
				'label'   => __( 'Mentor', 'wic-tp' ),
				'type'    => 'select',
				'choices' => array(),
			),
			array(
				'name'    => 'wic_admin_clinics',
				'label'   => __( 'Clinics they administer', 'wic-tp' ),
				'type'    => 'checkbox',
				'choices' => array(),
			),
			array(
				'name'           => 'wic_deactivate_on',
				'label'          => __( 'Leaving date', 'wic-tp' ),
				'type'           => 'date_picker',
				'display_format' => 'Y-m-d',
				'return_format'  => 'Y-m-d',
				'first_day'      => (int) get_option( 'start_of_week' ),
				'instructions'   => __( 'The account closes itself on this date.', 'wic-tp' ),
			),
			array(
				'name'    => 'wic_hide_from_registration',
				'label'   => __( 'Registration list', 'wic-tp' ),
				'type'    => 'true_false',
				'message' => __( 'Hide from the supervisor list on the registration form (test or service accounts)', 'wic-tp' ),
			),
		);
		$s::user_screen(
			$k,
			__( 'WIC Training', 'wic-tp' ),
			$fields,
			array( 'menu_order' => 10 ),
			function ( $uid ) use ( $clinics ) {
				$out = array(
					'wic_status'                 => wic_user_status( $uid ),
					'wic_group'                  => wic_user_group( $uid ),
					'wic_reports_to'             => (string) (int) wic_reports_to( $uid ),
					'wic_staff_number'           => (string) get_user_meta( $uid, 'wic_staff_number', true ),
					'wic_mentor'                 => (string) (int) get_user_meta( $uid, 'wic_mentor', true ),
					'wic_admin_clinics'          => class_exists( 'WIC_People' ) ? array_map( 'strval', WIC_People::admin_clinics( $uid ) ) : array(),
					'wic_deactivate_on'          => WIC_ACF::date_to_ymd( get_user_meta( $uid, 'wic_deactivate_on', true ) ),
					'wic_hide_from_registration' => get_user_meta( $uid, 'wic_hide_from_registration', true ) ? 1 : 0,
				);
				if ( $clinics ) {
					$out['wic_clinic_id'] = (string) (int) wic_user_clinic_id( $uid );
				} else {
					$out['wic_clinic'] = (string) get_user_meta( $uid, 'wic_clinic', true );
				}
				return $out;
			},
			// WIC_Roles::save_profile(): the same rules, audits and rule re-run as the old box.
			function ( $vals, $uid ) {
				if ( array_key_exists( 'wic_deactivate_on', $vals ) ) {
					$vals['wic_deactivate_on'] = WIC_ACF::ymd_to_date( $vals['wic_deactivate_on'] );
				}
				if ( array_key_exists( 'wic_admin_clinics', $vals ) ) {
					$vals['wic_admin_clinics'] = WIC_ACF_Store::picked( $vals['wic_admin_clinics'] );
				}
				WIC_Roles::save_profile( $uid, $vals );
			}
		);
		foreach ( array( 'wic_status', 'wic_group', 'wic_staff_number', 'wic_clinic', 'wic_deactivate_on', 'wic_hide_from_registration' ) as $n ) {
			$s::prepare( $s::k( $k, $n ), $people );
		}
		$s::prepare(
			$s::k( $k, 'wic_reports_to' ),
			function ( $f ) use ( $people, $s ) {
				if ( ! $people( $f ) ) {
					return false;
				}
				$uid          = $s::user_id();
				$f['choices'] = array( '0' => __( '— Nobody —', 'wic-tp' ) );
				foreach ( WIC_Roles::supervisors() as $u ) {
					if ( (int) $u->ID !== $uid ) {
						$f['choices'][ (string) $u->ID ] = $u->display_name;
					}
				}
				return $f;
			}
		);
		$s::prepare(
			$s::k( $k, 'wic_clinic_id' ),
			function ( $f ) use ( $people ) {
				if ( ! $people( $f ) ) {
					return false;
				}
				$f['choices'] = array( '0' => __( '— No clinic —', 'wic-tp' ) );
				foreach ( WIC_Clinics::all() as $c ) {
					$f['choices'][ (string) (int) $c->id ] = $c->name;
				}
				return $f;
			}
		);
		$s::prepare(
			$s::k( $k, 'wic_mentor' ),
			function ( $f ) use ( $people, $s ) {
				if ( ! $people( $f ) ) {
					return false;
				}
				$uid          = $s::user_id();
				$f['choices'] = array( '0' => __( '— No mentor —', 'wic-tp' ) );
				foreach ( get_users( array( 'role__in' => WIC_Roles::all_roles(), 'orderby' => 'display_name', 'exclude' => array( $uid ) ) ) as $u ) {
					$f['choices'][ (string) $u->ID ] = $u->display_name;
				}
				return $f;
			}
		);
		// Only for a local administrator, as before.
		$s::prepare(
			$s::k( $k, 'wic_admin_clinics' ),
			function ( $f ) use ( $people, $s, $clinics ) {
				$user = get_userdata( $s::user_id() );
				if ( ! $people( $f ) || ! $clinics || ! $user || ! in_array( 'wic_local_admin', (array) $user->roles, true ) ) {
					return false;
				}
				$f['choices'] = array();
				foreach ( WIC_Clinics::all() as $c ) {
					$f['choices'][ (string) (int) $c->id ] = $c->name;
				}
				return $f;
			}
		);

		/* -------------------------------------------------------------- */
		/* Agency (agency-core.php)                                       */
		/* -------------------------------------------------------------- */
		if ( class_exists( 'WIC_Agencies' ) && WIC_Agencies::can_set_user_agency() ) {
			$ka = 'acf_user_agency';
			$s::user_screen(
				$ka,
				__( 'Agency', 'wic-tp' ),
				array(
					array(
						'name'    => 'wic_agency_id',
						'label'   => __( 'Agency', 'wic-tp' ),
						'type'    => 'select',
						'choices' => array(),
					),
				),
				array( 'menu_order' => 20 ),
				function ( $uid ) {
					return array( 'wic_agency_id' => (string) wic_user_agency_id( $uid ) );
				},
				function ( $vals, $uid ) {
					if ( array_key_exists( 'wic_agency_id', $vals ) && WIC_Agencies::can_set_user_agency() ) {
						WIC_Agencies::set_user_agency( $uid, $vals['wic_agency_id'] );
					}
				}
			);
			$s::prepare(
				$s::k( $ka, 'wic_agency_id' ),
				function ( $f ) {
					if ( ! WIC_Agencies::can_set_user_agency() ) {
						return false;
					}
					$f['choices'] = array( '0' => WIC_Agencies::label( 0 ) );
					foreach ( WIC_Agencies::all() as $a ) {
						$f['choices'][ (string) (int) $a->id ] = WIC_Agencies::label( $a->id );
					}
					return $f;
				}
			);
		}

		/* -------------------------------------------------------------- */
		/* Job role and agency profile fields (setup-lists.php)           */
		/* -------------------------------------------------------------- */
		if ( class_exists( 'WIC_Setup' ) ) {
			$kj     = 'acf_user_setup';
			$pf     = WIC_Setup::profile_fields();
			$fields = array(
				array(
					'name'         => 'wic_job_role',
					'label'        => __( 'Job role', 'wic-tp' ),
					'type'         => 'select',
					'choices'      => array(),
					'instructions' => __( 'Courses set to this job role are assigned automatically. Changing it only adds courses.', 'wic-tp' ),
				),
			);
			foreach ( $pf as $f ) {
				$field = array(
					'name'     => 'wic_pf_' . $f['key'],
					'label'    => $f['label'],
					'required' => empty( $f['required'] ) ? 0 : 1,
				);
				if ( 'select' === $f['type'] ) {
					$field += array(
						'type'       => 'select',
						'choices'    => array_combine( array_map( 'strval', (array) $f['options'] ), array_map( 'strval', (array) $f['options'] ) ),
						'allow_null' => 1,
					);
				} elseif ( 'date' === $f['type'] ) {
					$field += array(
						'type'           => 'date_picker',
						'display_format' => 'Y-m-d',
						'return_format'  => 'Y-m-d',
						'first_day'      => (int) get_option( 'start_of_week' ),
					);
				} else {
					$field['type'] = 'text';
				}
				$fields[] = $field;
			}
			$s::user_screen(
				$kj,
				__( 'Job role and agency profile fields', 'wic-tp' ),
				$fields,
				array( 'menu_order' => 30 ),
				function ( $uid ) use ( $pf ) {
					$out = array( 'wic_job_role' => wic_user_job_role( $uid ) );
					foreach ( $pf as $f ) {
						$v                             = WIC_Setup::field_value( $uid, $f['key'] );
						$out[ 'wic_pf_' . $f['key'] ] = 'date' === $f['type'] ? WIC_ACF::date_to_ymd( $v ) : $v;
					}
					return $out;
				},
				// The old save: profile fields through WIC_Setup::save_fields() (audited per field),
				// then the job role through wic_set_user_job_role() (audited, rules re-run).
				function ( $vals, $uid ) use ( $pf ) {
					if ( ! current_user_can( 'wic_manage_people' ) ) {
						return;
					}
					$posted = array();
					foreach ( $pf as $f ) {
						if ( array_key_exists( 'wic_pf_' . $f['key'], $vals ) ) {
							$v                    = (string) $vals[ 'wic_pf_' . $f['key'] ];
							$posted[ $f['key'] ] = 'date' === $f['type'] && '' !== $v ? WIC_ACF::ymd_to_date( $v ) : $v;
						}
					}
					if ( $posted ) {
						WIC_Setup::save_fields( $uid, $posted );
					}
					if ( array_key_exists( 'wic_job_role', $vals ) ) {
						wic_set_user_job_role( $uid, sanitize_key( (string) $vals['wic_job_role'] ), 'wp-admin' );
					}
				}
			);
			$s::prepare(
				$s::k( $kj, 'wic_job_role' ),
				function ( $f ) use ( $people ) {
					if ( ! $people( $f ) ) {
						return false;
					}
					$f['choices'] = array( '' => __( '— Not set —', 'wic-tp' ) ) + wic_job_roles();
					return $f;
				}
			);
			foreach ( $pf as $f ) {
				$s::prepare( $s::k( $kj, 'wic_pf_' . $f['key'] ), $people );
			}
		}
	}
);
