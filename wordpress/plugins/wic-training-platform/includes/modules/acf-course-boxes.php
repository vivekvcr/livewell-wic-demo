<?php
/**
 * ACF versions of the boxes that feature modules add to the course edit screen: refreshers,
 * requirements, CE credits, forms to sign, lesson resources, job-role targeting and vendor
 * training. The main "Course settings" group is separate (not in this file).
 *
 * Each box is its own small group (acf_course_*) in the side or main column, stored through
 * WIC_ACF_Store (acf-types.php) with the old handler's exact logic: the same meta shapes, and
 * the same side effects (requirement audit, targeting audit and assignment). "Library and
 * versions" is read-only: a message field filled when it is drawn.
 */

defined( 'ABSPATH' ) || exit;

add_action(
	'acf/include_fields',
	function () {
		if ( ! WIC_ACF::active() || ! class_exists( 'WIC_ACF_Store' ) ) {
			return;
		}
		$s    = 'WIC_ACF_Store';
		$side = function ( $order ) {
			return array(
				'position'   => 'side',
				'menu_order' => $order,
			);
		};

		/* -------------------------------------------------------------- */
		/* Refreshers after completion (boost-reinforcement.php)          */
		/* -------------------------------------------------------------- */
		if ( class_exists( 'WIC_Boost' ) ) {
			$k = 'acf_course_boost';
			$p = $k . '_wic_boost_clips';
			$s::screen(
				$k,
				__( 'Refreshers after completion', 'wic-tp' ),
				array(
					array(
						'name'    => '_wic_boost_off',
						'label'   => '',
						'type'    => 'true_false',
						'message' => __( 'No refreshers for this course', 'wic-tp' ),
					),
					array(
						'name'        => '_wic_boost_days',
						'label'       => __( 'Days after completion', 'wic-tp' ),
						'type'        => 'text',
						'placeholder' => WIC_Boost::DEFAULT_DAYS,
					),
					array(
						'name'        => '_wic_boost_count',
						'label'       => __( 'Questions per refresher', 'wic-tp' ),
						'type'        => 'number',
						'min'         => 1,
						'max'         => 20,
						'placeholder' => (string) WIC_Boost::DEFAULT_COUNT,
					),
					array(
						'name'         => '_wic_boost_clips',
						'label'        => __( 'Refresher clips', 'wic-tp' ),
						'type'         => 'repeater',
						'layout'       => 'block',
						'button_label' => __( 'Add clip', 'wic-tp' ),
						'instructions' => __( 'Optional short task videos, shown before the refresher questions. Captioned video is required for accessibility.', 'wic-tp' ),
						'sub_fields'   => array(
							array(
								'name'        => 'url',
								'label'       => __( 'Video URL', 'wic-tp' ),
								'type'        => 'text',
								'placeholder' => 'https://',
							),
							array(
								'name'  => 'title',
								'label' => __( 'Title', 'wic-tp' ),
								'type'  => 'text',
							),
						),
					),
				),
				'wic_course',
				$side( 10 ),
				// The clips stay one "URL | Title" line each, which WIC_Boost::course_clips() reads.
				function ( $id ) use ( $s, $p ) {
					$clips = array();
					foreach ( preg_split( '/\r\n|\r|\n/', (string) get_post_meta( $id, '_wic_boost_clips', true ) ) as $line ) {
						if ( '' === trim( $line ) ) {
							continue;
						}
						$parts   = array_map( 'trim', explode( '|', $line, 2 ) );
						$clips[] = array(
							'url'   => $parts[0],
							'title' => isset( $parts[1] ) ? $parts[1] : '',
						);
					}
					return array(
						'_wic_boost_off'   => get_post_meta( $id, '_wic_boost_off', true ) ? 1 : 0,
						'_wic_boost_days'  => (string) get_post_meta( $id, '_wic_boost_days', true ),
						'_wic_boost_count' => (string) get_post_meta( $id, '_wic_boost_count', true ),
						'_wic_boost_clips' => $s::to_rows( $clips, $p, array( 'url', 'title' ) ),
					);
				},
				// Stored as WIC_Boost reads it: days as "3, 10, 30", count as digits or ''.
				function ( $vals, $post_id ) use ( $s, $p ) {
					$count = (string) $s::v( $vals, '_wic_boost_count' );
					$lines = array();
					foreach ( $s::rows( $s::v( $vals, '_wic_boost_clips', array() ), $p, array( 'url', 'title' ) ) as $r ) {
						$url   = trim( str_replace( '|', '', (string) $r['url'] ) );
						$title = trim( preg_replace( '/[\r\n]+/', ' ', (string) $r['title'] ) );
						if ( '' !== $url ) {
							$lines[] = '' !== $title ? $url . ' | ' . $title : $url;
						}
					}
					update_post_meta( $post_id, '_wic_boost_off', empty( $vals['_wic_boost_off'] ) ? '' : '1' );
					update_post_meta( $post_id, '_wic_boost_days', implode( ', ', array_filter( array_map( 'absint', preg_split( '/[\s,;]+/', sanitize_text_field( (string) $s::v( $vals, '_wic_boost_days' ) ) ) ) ) ) );
					update_post_meta( $post_id, '_wic_boost_count', '' !== $count ? (string) absint( $count ) : '' );
					update_post_meta( $post_id, '_wic_boost_clips', sanitize_textarea_field( implode( "\n", $lines ) ) );
				}
			);
		}

		/* -------------------------------------------------------------- */
		/* Requirements this course meets, CE credits                     */
		/* -------------------------------------------------------------- */
		if ( class_exists( 'WIC_Requirements' ) ) {
			$k = 'acf_course_reqs';
			$s::screen(
				$k,
				__( 'Requirements this course meets', 'wic-tp' ),
				array(
					array(
						'name'         => '_wic_requirements',
						'label'        => '',
						'type'         => 'checkbox',
						'choices'      => array(),
						'instructions' => __( 'Completing this course counts as evidence for each ticked requirement.', 'wic-tp' ),
					),
				),
				'wic_course',
				$side( 20 ),
				function ( $id ) {
					return array( '_wic_requirements' => array_map( 'strval', WIC_Requirements::ids_for_course( $id ) ) );
				},
				// Requirement IDs, with an audit entry when the list changes.
				function ( $vals, $post_id ) use ( $s ) {
					$ids = array_values( array_filter( array_map( 'absint', $s::picked( $s::v( $vals, '_wic_requirements', array() ) ) ) ) );
					if ( WIC_Requirements::ids_for_course( $post_id ) !== $ids ) {
						wic_audit( 'course_requirements', 'course', $post_id, array( 'requirements' => $ids ) );
					}
					update_post_meta( $post_id, '_wic_requirements', $ids );
				}
			);
			$s::prepare(
				$s::k( $k, '_wic_requirements' ),
				function ( $f ) {
					$f['choices'] = array();
					foreach ( WIC_Requirements::all() as $r ) {
						$f['choices'][ (string) $r->ID ] = $r->post_title;
					}
					if ( ! $f['choices'] ) {
						$f['instructions'] = esc_html__( 'No requirements defined yet.', 'wic-tp' ) . ' <a href="' . esc_url( admin_url( 'post-new.php?post_type=wic_requirement' ) ) . '">' . esc_html__( 'Add one', 'wic-tp' ) . '</a>';
					}
					return $f;
				}
			);

			$k = 'acf_course_credits';
			$p = $k . '_wic_credits';
			$s::screen(
				$k,
				__( 'Continuing education credits', 'wic-tp' ),
				array(
					array(
						'name'         => '_wic_credits',
						'label'        => '',
						'type'         => 'repeater',
						'layout'       => 'table',
						'button_label' => __( 'Add credit type', 'wic-tp' ),
						'instructions' => __( 'Each credit type is awarded by a different body, so record each with its own hours. Leave empty to use the single credit type and hours in Course settings.', 'wic-tp' ),
						'sub_fields'   => array(
							array(
								'name'        => 'type',
								'label'       => __( 'Credit type', 'wic-tp' ),
								'type'        => 'text',
								'placeholder' => 'CPEU, CERP, Nursing CE',
							),
							array(
								'name'    => 'hours',
								'label'   => __( 'Hours', 'wic-tp' ),
								'type'    => 'number',
								'min'     => 0,
								'step'    => 0.25,
								'wrapper' => array( 'width' => '25' ),
							),
						),
					),
				),
				'wic_course',
				array( 'position' => 'normal', 'menu_order' => 20 ),
				function ( $id ) use ( $s, $p ) {
					return array( '_wic_credits' => $s::to_rows( WIC_Credits::stored( $id ), $p, array( 'type', 'hours' ) ) );
				},
				// Credits: a JSON list, or '' when there are none.
				function ( $vals, $post_id ) use ( $s, $p ) {
					$out = array();
					foreach ( $s::rows( $s::v( $vals, '_wic_credits', array() ), $p, array( 'type', 'hours' ) ) as $r ) {
						$type = sanitize_text_field( (string) $r['type'] );
						if ( '' === $type ) {
							continue;
						}
						$out[] = array(
							'type'  => $type,
							'hours' => round( (float) $r['hours'], 2 ),
						);
					}
					update_post_meta( $post_id, '_wic_credits', $out ? wp_json_encode( $out ) : '' );
				}
			);
		}

		/* -------------------------------------------------------------- */
		/* Forms to sign before completing (forms-signatures.php)         */
		/* -------------------------------------------------------------- */
		if ( class_exists( 'WIC_Forms' ) ) {
			$k = 'acf_course_forms';
			$s::screen(
				$k,
				__( 'Forms to sign before completing', 'wic-tp' ),
				array(
					array(
						'name'         => '_wic_forms',
						'label'        => '',
						'type'         => 'checkbox',
						'choices'      => array(),
						'instructions' => __( 'The course only completes once these are signed.', 'wic-tp' ),
					),
				),
				'wic_course',
				$side( 30 ),
				function ( $id ) {
					return array( '_wic_forms' => array_map( 'strval', WIC_Forms::course_forms( $id ) ) );
				},
				function ( $vals, $post_id ) use ( $s ) {
					update_post_meta( $post_id, '_wic_forms', array_values( array_filter( array_map( 'absint', $s::picked( $s::v( $vals, '_wic_forms', array() ) ) ) ) ) );
				}
			);
			$s::prepare(
				$s::k( $k, '_wic_forms' ),
				function ( $f ) {
					$f['choices'] = array();
					foreach ( WIC_E::options( 'wic_form' ) as $id => $t ) {
						$f['choices'][ (string) $id ] = $t;
					}
					if ( ! $f['choices'] ) {
						$f['instructions'] = __( 'No published forms yet.', 'wic-tp' );
					}
					return $f;
				}
			);
		}

		/* -------------------------------------------------------------- */
		/* Resources in the lesson (resources-course.php)                 */
		/* -------------------------------------------------------------- */
		if ( class_exists( 'WIC_Course_Resources' ) ) {
			$k = 'acf_course_resources';
			$p = $k . '_wic_links';
			$s::screen(
				$k,
				__( 'Resources in the lesson', 'wic-tp' ),
				array(
					array(
						'name'         => '_wic_companion_doc',
						'label'        => __( 'Companion document', 'wic-tp' ),
						'type'         => 'select',
						'choices'      => array(),
						'instructions' => __( 'From the document library; its current version always opens.', 'wic-tp' ),
					),
					array(
						'name'         => '_wic_links',
						'label'        => __( 'Useful links', 'wic-tp' ),
						'type'         => 'repeater',
						'layout'       => 'table',
						'button_label' => __( 'Add link', 'wic-tp' ),
						'instructions' => __( 'Rows without an address are ignored. Links are checked weekly and broken ones are listed in the portal under Authoring → Broken links.', 'wic-tp' ),
						'sub_fields'   => array(
							array(
								'name'  => 'title',
								'label' => __( 'Title', 'wic-tp' ),
								'type'  => 'text',
							),
							array(
								'name'  => 'url',
								'label' => __( 'Address', 'wic-tp' ),
								'type'  => 'url',
							),
							array(
								'name'  => 'thumb',
								'label' => __( 'Thumbnail image URL', 'wic-tp' ),
								'type'  => 'url',
							),
							array(
								'name'     => 'check',
								'label'    => __( 'Last check', 'wic-tp' ),
								'type'     => 'text',
								'readonly' => 1,
							),
						),
					),
				),
				'wic_course',
				array( 'position' => 'normal', 'menu_order' => 30 ),
				function ( $id ) use ( $s, $p ) {
					$links = array();
					foreach ( WIC_Course_Resources::links( $id ) as $l ) {
						$links[] = array(
							'title' => isset( $l['title'] ) ? $l['title'] : '',
							'url'   => isset( $l['url'] ) ? $l['url'] : '',
							'thumb' => isset( $l['thumb'] ) ? $l['thumb'] : '',
							'check' => WIC_Course_Resources::status_text( $l ),
						);
					}
					return array(
						'_wic_companion_doc' => (string) (int) get_post_meta( $id, '_wic_companion_doc', true ),
						'_wic_links'         => $s::to_rows( $links, $p, array( 'title', 'url', 'thumb', 'check' ) ),
					);
				},
				// A link whose address did not change keeps its last check.
				function ( $vals, $post_id ) use ( $s, $p ) {
					update_post_meta( $post_id, '_wic_companion_doc', absint( $s::v( $vals, '_wic_companion_doc', 0 ) ) );
					$old = array();
					foreach ( WIC_Course_Resources::links( $post_id ) as $l ) {
						$old[ $l['url'] ] = $l;
					}
					$out = array();
					foreach ( $s::rows( $s::v( $vals, '_wic_links', array() ), $p, array( 'title', 'url', 'thumb' ) ) as $row ) {
						$url = esc_url_raw( trim( (string) $row['url'] ) );
						if ( ! $url ) {
							continue;
						}
						$title = sanitize_text_field( (string) $row['title'] );
						$out[] = array(
							'title'   => '' !== $title ? $title : $url,
							'url'     => $url,
							'thumb'   => esc_url_raw( trim( (string) $row['thumb'] ) ),
							'status'  => isset( $old[ $url ] ) ? $old[ $url ]['status'] : 0,
							'checked' => isset( $old[ $url ] ) ? $old[ $url ]['checked'] : 0,
						);
					}
					update_post_meta( $post_id, '_wic_links', $out );
				}
			);
			$s::prepare(
				$s::k( $k, '_wic_companion_doc' ),
				function ( $f ) use ( $s ) {
					$f['choices'] = $s::none_first( WIC_E::options( 'wic_doc' ) );
					return $f;
				}
			);
		}

		/* -------------------------------------------------------------- */
		/* Job roles and participant categories (setup-lists.php)         */
		/* -------------------------------------------------------------- */
		if ( class_exists( 'WIC_Setup' ) ) {
			$k = 'acf_course_targeting';
			$s::screen(
				$k,
				__( 'Job roles and participant categories', 'wic-tp' ),
				array(
					array(
						'name'    => '_wic_job_roles',
						'label'   => __( 'Assign to job roles', 'wic-tp' ),
						'type'    => 'checkbox',
						'choices' => array(),
					),
					array(
						'name'         => '_wic_participant_categories',
						'label'        => __( 'Participant categories', 'wic-tp' ),
						'type'         => 'checkbox',
						'choices'      => array(),
						'instructions' => __( 'Assigned automatically to everyone in these job roles. Only ever adds.', 'wic-tp' ),
					),
				),
				'wic_course',
				$side( 40 ),
				function ( $id ) {
					return array(
						'_wic_job_roles'              => array_map( 'strval', WIC_Setup::course_job_roles( $id ) ),
						'_wic_participant_categories' => array_map( 'strval', WIC_Setup::course_categories( $id ) ),
					);
				},
				// Same whitelist, audit and "assign to people already in the role" as the old box.
				function ( $vals, $post_id ) use ( $s ) {
					WIC_Setup::apply_course_targeting( $post_id, $s::picked( $s::v( $vals, '_wic_job_roles', array() ) ), $s::picked( $s::v( $vals, '_wic_participant_categories', array() ) ) );
				}
			);
			$none = function ( $f ) {
				if ( ! $f['choices'] ) {
					$f['instructions'] = __( 'None set up yet — add them under Set-up lists.', 'wic-tp' ) . ( empty( $f['instructions'] ) ? '' : ' ' . $f['instructions'] );
				}
				return $f;
			};
			$s::prepare(
				$s::k( $k, '_wic_job_roles' ),
				function ( $f ) use ( $none ) {
					$f['choices'] = wic_job_roles();
					return $none( $f );
				}
			);
			$s::prepare(
				$s::k( $k, '_wic_participant_categories' ),
				function ( $f ) use ( $none ) {
					$f['choices'] = WIC_Setup::participant_categories();
					return $none( $f );
				}
			);
		}

		/* -------------------------------------------------------------- */
		/* Library and versions (authoring-editor.php): read-only         */
		/* -------------------------------------------------------------- */
		if ( class_exists( 'WIC_Authoring' ) ) {
			$k = 'acf_course_library';
			WIC_ACF::group(
				$k,
				__( 'Library and versions', 'wic-tp' ),
				array(
					array(
						'name'      => 'wic_course_library',
						'label'     => '',
						'type'      => 'message',
						'message'   => '',
						'new_lines' => '',
						'esc_html'  => 0,
					),
				),
				WIC_ACF::on_type( 'wic_course' ),
				$side( 5 )
			);
			$s::prepare(
				$s::k( $k, 'wic_course_library' ),
				function ( $f ) {
					$f['message'] = WIC_Authoring::library_box_html( get_post( WIC_ACF_Store::post_id() ) );
					return '' === $f['message'] ? false : $f;
				}
			);
		}

		/* -------------------------------------------------------------- */
		/* Vendor training (vendor-portal.php)                            */
		/* -------------------------------------------------------------- */
		if ( class_exists( 'WIC_Vendor' ) ) {
			$s::screen(
				'acf_course_vendor',
				__( 'Vendor training', 'wic-tp' ),
				array(
					array(
						'name'    => '_wic_vendor_course',
						'label'   => '',
						'type'    => 'true_false',
						'message' => __( 'Assign to every approved vendor', 'wic-tp' ),
					),
					array(
						'name'    => '_wic_validity_mode',
						'label'   => '',
						'type'    => 'true_false',
						'message' => __( 'Resets each calendar year (completion valid until 31 December)', 'wic-tp' ),
					),
				),
				'wic_course',
				$side( 50 ),
				function ( $id ) {
					return array(
						'_wic_vendor_course' => '1' === (string) get_post_meta( $id, '_wic_vendor_course', true ) ? 1 : 0,
						'_wic_validity_mode' => 'calendar_year' === get_post_meta( $id, '_wic_validity_mode', true ) ? 1 : 0,
					);
				},
				function ( $vals, $post_id ) {
					update_post_meta( $post_id, '_wic_vendor_course', empty( $vals['_wic_vendor_course'] ) ? '' : '1' );
					update_post_meta( $post_id, '_wic_validity_mode', empty( $vals['_wic_validity_mode'] ) ? '' : 'calendar_year' );
				}
			);
		}
	}
);
