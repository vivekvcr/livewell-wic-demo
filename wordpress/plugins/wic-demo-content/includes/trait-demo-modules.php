<?php
/**
 * Everything around the courses: requirements and rules, signed forms, classroom sessions,
 * learning paths, observed checklists, outside training, the library, messages, reference
 * tables, news, FAQs, vendor resources, help tickets, notifications and training videos.
 *
 * Used by WIC_Demo_Seeder, so `self::` here is the seeder and its helpers.
 */

defined( 'ABSPATH' ) || exit;

trait WIC_Demo_Seed_Modules {

	private static function modules() {
		self::requirements();
		self::rules();
		self::forms();
		self::sessions();
		self::paths();
		self::competency();
		self::external();
		self::library();
		self::news();
		self::vendor_resources();
		self::tickets();
		self::misc();
		self::clips();
	}

	/* ------------------------------------------------------------------ */
	/* Refresher clips                                                    */
	/* ------------------------------------------------------------------ */

	/**
	 * Five 60–90 second clips cut from the recorded walkthrough of this portal
	 * (assets/clips/c1–c5.mp4, narration burned in as captions). The written steps are the
	 * narration script itself. Some learners have already watched some of them.
	 */
	private static function clips() {
		if ( ! post_type_exists( 'wic_clip' ) ) {
			return;
		}
		$portal = self::cid( 'portal' );
		$player = isset( self::$s['slides']['u_player'] ) ? (int) self::$s['slides']['u_player'] : 0;
		$defs   = array(
			array(
				'c1',
				'Approving a new staff member',
				'Supervisors: approvals, team progress, overdue list and sign-off',
				78,
				0,
				0.25,
				array(
					'A new worker called Taylor opens the Register page, types a name, a work email and a clinic, and picks Dana Whitfield as supervisor. Then Taylor presses Send registration.',
					'Taylor cannot sign in yet. The new account is pending, waiting for someone to say yes. Dana gets a notification.',
					'Under My team → Approvals, Taylor is waiting. Dana chooses the group Staff and presses Approve.',
					'Taylor gets an email with a one-time link to set a password, and the assignment rules give Taylor the required courses straight away. On Team progress, Dana sees everyone on the team.',
					'The Overdue list shows who is late, and by how many days. Dana can nudge one person, give more time with a reason, or press Remind everyone.',
					'Ready for the job gives a simple answer for each person: Ready, Not yet, or Expiring soon. Sign off training lets Dana confirm finished courses.',
				),
			),
			array(
				'c2',
				'Finding your courses and finishing one',
				'Learners: home page, My training, the lesson player, quizzes and certificates',
				74,
				$player,
				0.55,
				array(
					'Home shows where you left off, and coloured tiles count your courses: overdue, coming due, not started, in progress and complete.',
					'My training has one card for every course you must do, with the status, how long it takes, the due date and a progress bar. The button says Start, Continue, Review or Certificate.',
					'In the lesson player the outline is on the left. Move with Next and Back, or the arrow keys. Every page you reach is saved, so you can carry on later, even on a phone.',
					'In a knowledge check, pick an answer and press Check answer. Each question is worth ten points, with two tries.',
					'When every page is seen and the graded quiz is passed, the course is complete and you get a certificate with a number, a secret code and a QR code.',
				),
			),
			array(
				'c3',
				'Checking a certificate, videos and your learning path',
				'Verify a certificate, Training videos, Refreshers, Sessions, Forms, Help and My path',
				68,
				0,
				0.4,
				array(
					'Anyone can open the front page of the training website.',
					'Anyone can check a certificate on the Verify page, without an account. Type the code, press Check, and the page says if it is valid, expired or revoked.',
					'Training videos are grouped into Day One and Day Two. A video only counts when you really watch it. After all videos, the Training Confirmation form unlocks.',
					'Refreshers are short quizzes that help you remember. Sessions lets you book a live class. Forms are read and signed online. Help answers common questions, with a Report a problem button.',
					'For a new starter, My path shows the steps for the first weeks, in phases. Each step is marked done, next, or to do, all by itself.',
				),
			),
			array(
				'c4',
				'Adding people, assignment rules and reports',
				'Administrators: add a person, agency overview, rules, staff import, reports and settings',
				76,
				0,
				0.1,
				array(
					'A Local Administrator can add a person to their clinics. The account is active straight away, and the person gets a set-password link.',
					'The Agency overview shows how many approvals each supervisor has waiting, and a training matrix of everyone against every course.',
					'Assignment rules decide who gets which course automatically — for example, every Intern gets the privacy course within thirty days. Rules only ever add courses.',
					'Import staff adds many people at once from a spreadsheet. You always see a preview first. Nobody is ever removed by an import.',
					'Reports show completion by clinic and by course, the questions people get wrong most, and where people stop. Every report can be downloaded.',
					'Administrators also approve vendor stores, change the logo and colours in Look and feel, and control every setting. Colours that are hard to read are refused.',
				),
			),
			array(
				'c5',
				'Building a course, the vendor portal and the audit log',
				'Authors, vendors and administrators: courses and slides, vendor training, audit log',
				65,
				0,
				0.1,
				array(
					'A Content Author builds courses from modules and slides, previews them and publishes them.',
					'On each slide, set the layout, the text, a picture with its description, and the narration script. A picture without a description cannot be published.',
					'Stores that accept WIC have their own Vendor Portal, with yearly vendor training, certificates and guides from the agency.',
					'Administrators can open the audit log in WordPress. Every action is written down: who did it, and when.',
					'Nobody is ever deleted. People who leave are switched off, and their records stay safe.',
				),
			),
		);

		$learners = self::learners();
		foreach ( $defs as $i => $d ) {
			list( $file, $title, $task, $secs, $slide, $share, $steps ) = $d;
			$id = self::post( 'wic_clip', $title, '<ol><li>' . implode( '</li><li>', array_map( 'esc_html', $steps ) ) . '</li></ol>', array( 'days' => 150 - 20 * $i ) );
			if ( ! $id ) {
				continue;
			}
			self::meta( $id, '_wic_clip_url', WIC_DEMO_URL . 'assets/clips/' . $file . '.mp4' );
			self::meta( $id, '_wic_clip_task', $task );
			self::meta( $id, '_wic_clip_seconds', $secs );
			self::meta( $id, '_wic_clip_course', $portal );
			self::meta( $id, '_wic_clip_slide', $slide );

			if ( ! self::has_table( 'clip_views' ) ) {
				continue;
			}
			$from = self::days_ago_ts( 150 - 20 * $i );
			foreach ( $learners as $uid => $u ) {
				if ( mt_rand( 1, 100 ) > $share * 100 ) {
					continue;
				}
				$start = max( $from, (int) $u['approved'] );
				if ( $start >= self::$now - DAY_IN_SECONDS ) {
					continue;
				}
				self::add(
					'clip_views',
					array(
						'user_id'    => (int) $uid,
						'clip_id'    => $id,
						'how'        => mt_rand( 1, 4 ) > 1 ? 'ended' : 'button',
						'watched_at' => self::dt( self::workday( mt_rand( $start, self::$now - DAY_IN_SECONDS ) ) ),
					)
				);
			}
		}
	}

	/** Active learners (not vendors, not the presenter), optionally only those who had joined by $ts. */
	private static function learners( $ts = null, $include_leads = true ) {
		$out = array();
		foreach ( self::$u as $uid => $u ) {
			if ( '__runner' === $u['key'] || 'wic_vendor' === $u['role'] || 'active' !== $u['status'] || ! $u['approved'] ) {
				continue;
			}
			if ( ! $include_leads && 'wic_learner' !== $u['role'] ) {
				continue;
			}
			if ( null !== $ts && $u['approved'] > $ts ) {
				continue;
			}
			$out[ $uid ] = $u;
		}
		return $out;
	}

	/* ------------------------------------------------------------------ */
	/* Requirements and rules                                             */
	/* ------------------------------------------------------------------ */

	private static function requirements() {
		if ( ! post_type_exists( 'wic_requirement' ) ) {
			return;
		}
		$defs = array(
			array( 'Annual privacy training', 12, array( 'privacy' ), 'Every clinic team member completes privacy training when they join and every twelve months after that.' ),
			array( 'Annual civil rights training', 12, array( 'wic_civil_rights' ), 'Everyone who works with WIC applicants or participants completes civil rights training every year.' ),
			array( 'New staff orientation', 0, array( 'welcome', 'portal', 'wic_basics' ), 'Completed in the first three weeks.' ),
			array( 'Customer service standards', 24, array( 'service' ), 'Renewed every two years.' ),
			array( 'Workplace safety awareness', 12, array( 'safety' ), 'Renewed every twelve months.' ),
			// Role-based: applies to supervisors only.
			array( 'Supervisor data skills', 0, array( 'dashboards' ), 'For supervisors and local administrators.', array(), array( 'wic_supervisor', 'wic_local_admin' ) ),
		);
		$req_of = array();
		foreach ( $defs as $d ) {
			if ( ! self::cid( $d[2][0] ) ) {
				continue;
			}
			$id = self::post( 'wic_requirement', $d[0], '<p>' . esc_html( $d[3] ) . ' Set by the State WIC Training Unit.</p>', array( 'days' => self::LAUNCH + 12 ) );
			self::meta( $id, '_wic_req_source', 'State WIC Training Unit policy' );
			self::meta( $id, '_wic_req_months', (string) $d[1] );
			self::meta( $id, '_wic_req_groups', isset( $d[4] ) ? $d[4] : array( 'staff', 'intern' ) );
			self::meta( $id, '_wic_req_roles', isset( $d[5] ) ? $d[5] : array() );
			self::meta( $id, '_wic_req_clinics', array() );
			foreach ( $d[2] as $ck ) {
				$req_of[ self::cid( $ck ) ][] = $id;
			}
			self::audit( self::uid( 'morgan' ), 'requirement_save', 'requirement', $id, array(), self::days_ago_ts( self::LAUNCH + 11 ) );
		}
		foreach ( $req_of as $cid => $ids ) {
			self::meta( $cid, '_wic_requirements', array_values( array_unique( $ids ) ) );
		}
	}

	private static function rules() {
		if ( ! self::has_table( 'assign_rules' ) ) {
			return;
		}
		$rows = array(
			array( 'portal', '', '', '', 7, self::LAUNCH + 5 ),
			array( 'privacy', 'intern', '', '', 30, self::LAUNCH + 5 ),
			array( 'interpreter', 'staff', (string) self::clinic_id( 'c5' ), '', 45, 380 ),
			array( 'wic_breastfeeding', '', '', 'peer_counselor', 45, 295 ),
			array( 'wic_vena', '', '', 'nutritionist', 60, 195 ),
			array( 'wic_food_packages', '', '', 'clerk', 45, 295 ),
		);
		foreach ( $rows as $r ) {
			if ( ! self::cid( $r[0] ) ) {
				continue;
			}
			$at  = self::days_ago_ts( $r[5] );
			$row = array(
				'course_id'  => self::cid( $r[0] ),
				'grp'        => $r[1],
				'clinic'     => $r[2],
				'role'       => '',
				'job_role'   => $r[3],
				'due_days'   => $r[4],
				'active'     => 1,
				'created_by' => self::uid( 'morgan' ),
				'created_at' => self::dt( $at ),
			);
			$id  = self::add( 'assign_rules', $row );
			self::audit( self::uid( 'morgan' ), 'rule_add', 'rule', $id, array( 'course' => self::cid( $r[0] ), 'job_role' => $r[3] ), $at );
		}
	}

	/* ------------------------------------------------------------------ */
	/* Forms                                                              */
	/* ------------------------------------------------------------------ */

	private static function forms() {
		if ( ! post_type_exists( 'wic_form' ) || ! self::has_table( 'signatures' ) ) {
			return;
		}
		$sign_line = '<p>By signing below you confirm that you have read this form, understood it, and will follow it. Your signature, the date and the version of the form are kept with your training record.</p>';
		$defs      = array(
			'confidentiality' => array( 'Confidentiality Acknowledgement', '<p>Information about WIC applicants and participants is confidential. I will use it only to do my job, share it only with colleagues who need it for WIC purposes, and keep paper and screens out of public view. I will tell my supervisor the same day if I think information may have been seen or shared by mistake.</p>', array( 'staff', 'intern' ) ),
			'equipment'       => array( 'Equipment Use Agreement', '<p>Laptops, tablets, phones and badges issued to me are for WIC work. I will keep them locked when unattended, report a loss or theft within 24 hours, and return everything on my last working day.</p>', array( 'staff' ) ),
			'civil_rights'    => array( 'Civil Rights Acknowledgement', '<p>I understand that WIC must be offered to everyone who is eligible without discrimination. I know how to accept a discrimination complaint, and that I pass it on the same day using the agency procedure.</p>', array( 'staff', 'intern' ) ),
			'workstation'     => array( 'Workstation Safety Acknowledgement', '<p>I have set up my chair, screen and keyboard as shown during orientation, keep walkways and cables clear, and report any hazard to the clinic lead on duty.</p>', array( 'staff', 'intern' ) ),
		);
		foreach ( $defs as $k => $d ) {
			$id = self::post( 'wic_form', $d[0], $d[1] . $sign_line, array( 'days' => 'workstation' === $k ? 420 : self::LAUNCH + 12 ) );
			self::meta( $id, '_wic_form_version', 'confidentiality' === $k ? 2 : 1 );
			self::meta( $id, '_wic_form_groups', $d[2] );
			self::meta( $id, '_wic_form_roles', array() );
			self::meta( $id, '_wic_form_agency', 0 );
			self::$s['forms'][ $k ] = $id;
		}
		$titles = array();
		foreach ( $defs as $k => $d ) {
			$titles[ $k ] = $d[0];
		}
		$sign = function ( $uid, $k, $version, $ts ) use ( $titles ) {
			$fid = self::$s['forms'][ $k ];
			self::add(
				'signatures',
				array(
					'user_id'      => $uid,
					'form_id'      => $fid,
					'form_version' => $version,
					'form_title'   => $titles[ $k ],
					'signed_name'  => self::name( $uid ),
					'signed_at'    => self::dt( $ts ),
					'ip'           => '192.0.2.' . mt_rand( 10, 200 ), // Documentation address range.
					'course_id'    => 0,
				)
			);
			self::audit( $uid, 'form_signed', 'form', $fid, array( 'user' => $uid, 'version' => $version ), $ts );
		};
		$v2 = self::$now - 64 * DAY_IN_SECONDS;
		self::audit( self::uid( 'morgan' ), 'form_version', 'form', self::$s['forms']['confidentiality'], array( 'version' => 2 ), $v2 );
		$ws = self::$now - 420 * DAY_IN_SECONDS;
		foreach ( self::learners() as $uid => $u ) {
			$at = self::workday( min( self::$now - HOUR_IN_SECONDS, $u['approved'] + mt_rand( 0, 6 ) * DAY_IN_SECONDS ) );
			if ( $at < $v2 ) {
				$sign( $uid, 'confidentiality', 1, $at );
				// Version 2: about two thirds have signed it again.
				if ( 'sam' !== $u['key'] && mt_rand( 1, 100 ) <= 68 ) {
					$sign( $uid, 'confidentiality', 2, self::workday( $v2 + mt_rand( 1, 60 ) * DAY_IN_SECONDS ) );
				}
			} else {
				$sign( $uid, 'confidentiality', 2, $at );
			}
			if ( mt_rand( 1, 100 ) <= 94 ) {
				$sign( $uid, 'civil_rights', 1, $at + 600 );
			}
			if ( 'intern' !== $u['group'] && mt_rand( 1, 100 ) <= 82 ) {
				$sign( $uid, 'equipment', 1, $at + 1200 );
			}
			if ( 'sam' !== $u['key'] && mt_rand( 1, 100 ) <= 76 ) {
				$sign( $uid, 'workstation', 1, self::workday( max( $at, $ws + mt_rand( 1, 45 ) * DAY_IN_SECONDS ) ) );
			}
		}
	}

	/* ------------------------------------------------------------------ */
	/* Classroom and online sessions                                      */
	/* ------------------------------------------------------------------ */

	private static function session( $title, $days, $hours, $place, $link, $trainer, $capacity, $course = '', $about = '' ) {
		$start = gmdate( 'Y-m-d', current_time( 'timestamp' ) - (int) round( $days * DAY_IN_SECONDS ) ) . ' ' . $hours[0];
		$end   = substr( $start, 0, 10 ) . ' ' . $hours[1];
		$id    = self::post( 'wic_session', $title, '<p>' . esc_html( $about ? $about : 'Bring questions from your own clinic.' ) . '</p>', array( 'days' => max( $days + 21, 1 ) ) );
		self::meta( $id, '_wic_start', $start );
		self::meta( $id, '_wic_end', $end );
		self::meta( $id, '_wic_place', $place );
		self::meta( $id, '_wic_link', $link );
		self::meta( $id, '_wic_trainer', self::uid( $trainer ) );
		self::meta( $id, '_wic_capacity', $capacity );
		self::meta( $id, '_wic_course', $course ? self::cid( $course ) : 0 );
		self::$s['sessions'][] = $id;
		return array( $id, $days, self::uid( $trainer ) );
	}

	/** Roster rows. $who: user IDs or keys; past sessions get attendance marked by the trainer. */
	private static function roster( $sess, $who, $status, $booked_days = 10 ) {
		list( $sid, $days, $trainer ) = $sess;
		foreach ( $who as $w ) {
			$uid = is_int( $w ) ? $w : self::uid( $w );
			if ( ! $uid ) {
				continue;
			}
			$booked = self::workday( self::$now - ( max( 0, $days ) + $booked_days + mt_rand( 0, 5 ) ) * DAY_IN_SECONDS );
			self::add(
				'roster',
				array(
					'session_id' => $sid,
					'user_id'    => $uid,
					'status'     => $status,
					'booked_at'  => self::dt( $booked ),
					'updated_at' => self::dt( in_array( $status, array( 'attended', 'no_show' ), true ) ? self::$now - $days * DAY_IN_SECONDS + 8 * HOUR_IN_SECONDS : $booked ),
					'marked_by'  => in_array( $status, array( 'attended', 'no_show' ), true ) ? $trainer : 0,
				)
			);
			if ( in_array( $status, array( 'booked', 'waitlist' ), true ) ) {
				self::audit( $uid, 'session_' . $status, 'session', $sid, array( 'user' => $uid ), $booked );
			}
		}
		if ( 'attended' === $status && $days > 0 ) {
			self::audit( $trainer, 'session_attendance', 'session', $sid, array( 'count' => count( $who ) ), self::$now - $days * DAY_IN_SECONDS + 9 * HOUR_IN_SECONDS );
		}
	}

	private static function sessions() {
		if ( ! post_type_exists( 'wic_session' ) || ! self::has_table( 'roster' ) ) {
			return;
		}
		$regions = self::regions();
		$rooms   = array(
			'nv' => array( 'Riverside Clinic — Training Room', 'priya' ),
			'ce' => array( 'Northgate Clinic — Community Room', 'hector' ),
			'co' => array( 'Lakeside Clinic — Training Room', 'adaeze' ),
		);
		// Orientation days for new staff in each region, roughly every three months.
		$prev = self::LAUNCH;
		foreach ( array( 505, 415, 325, 235, 145, 55 ) as $days ) {
			foreach ( $regions as $rk => $r ) {
				$d    = $days + ( 'ce' === $rk ? 7 : ( 'co' === $rk ? 14 : 0 ) );
				$sess = self::session( 'New Staff Orientation Day — ' . $r[0], $d, array( '09:00', '15:00' ), $rooms[ $rk ][0], '', $rooms[ $rk ][1], 14, '', 'A day together for everyone who has joined the ' . $r[0] . ' clinics recently: the portal, privacy, civil rights and a walk-through of a clinic day.' );
				$att  = array();
				$ns   = array();
				foreach ( self::learners( null, false ) as $uid => $u ) {
					if ( self::region_of( $u['clinic'] ) !== $rk ) {
						continue;
					}
					$age = ( self::$now - $u['approved'] ) / DAY_IN_SECONDS;
					if ( $age <= $d + 2 || $age > $prev + 7 || $u['approved'] <= self::$now - self::LAUNCH * DAY_IN_SECONDS + DAY_IN_SECONDS ) {
						continue;
					}
					if ( mt_rand( 1, 100 ) <= 8 ) {
						$ns[] = $uid;
					} else {
						$att[] = $uid;
					}
				}
				self::roster( $sess, $att, 'attended', 12 );
				self::roster( $sess, $ns, 'no_show', 12 );
			}
			$prev = $days;
		}
		// The next orientation days, with the newest starters booked.
		foreach ( $regions as $rk => $r ) {
			$d      = 'nv' === $rk ? -9 : ( 'ce' === $rk ? -16 : -23 );
			$sess   = self::session( 'New Staff Orientation Day — ' . $r[0], $d, array( '09:00', '15:00' ), $rooms[ $rk ][0], '', $rooms[ $rk ][1], 14, '', 'A day together for everyone who has joined the ' . $r[0] . ' clinics recently: the portal, privacy, civil rights and a walk-through of a clinic day.' );
			$booked = array();
			foreach ( self::learners( null, false ) as $uid => $u ) {
				if ( self::region_of( $u['clinic'] ) === $rk && $u['approved'] > self::$now - 60 * DAY_IN_SECONDS ) {
					$booked[] = $uid;
				}
			}
			self::roster( $sess, $booked, 'booked', -1 * $d - 3 );
		}

		$s = self::session( 'Front Desk Practice Workshop', 45, array( '13:00', '16:00' ), 'Maple Street Clinic — Meeting Room', '', 'luis', 10, 'service' );
		self::roster( $s, array( 'jamal', 'olivia', 'tyler', 'nadia', 'emily' ), 'attended', 55 );
		$s = self::session( 'Phone Skills Practice', 62, array( '10:00', '12:00' ), 'Northgate Clinic — Community Room', '', 'grace', 8, 'phone' );
		self::roster( $s, array( 'tyler', 'nadia', 'emily', 'marcus', 'lily', 'diego' ), 'attended', 75 );
		self::roster( $s, array( 'jamal' ), 'no_show', 75 );
		$s = self::session( 'Safety Walk-through — Lakeside', 110, array( '08:30', '09:30' ), 'Lakeside Clinic — Front Entrance', '', 'tom', 12, 'safety' );
		self::roster( $s, array( 'sarah', 'andre', 'megan', 'ruth', 'noah', 'kim' ), 'attended', 120 );

		// A yearly live Q&A on civil rights, and this year's, which is coming up.
		$s   = self::session( 'Civil Rights in WIC — Live Q&A', 355, array( '15:00', '16:00' ), 'Online', 'https://meet.brushart-wic.test/civil-rights-qa', 'denise', 60, 'wic_civil_rights', 'An hour with the State WIC Training Coordinator: complaints, the nondiscrimination statement and your questions.' );
		$att = array();
		foreach ( self::learners( self::$now - 360 * DAY_IN_SECONDS ) as $uid => $u ) {
			if ( mt_rand( 1, 100 ) <= 45 ) {
				$att[] = $uid;
			}
		}
		self::roster( $s, array_slice( $att, 0, 55 ), 'attended', 20 );
		$s   = self::session( 'Civil Rights in WIC — Live Q&A', -20, array( '15:00', '16:00' ), 'Online', 'https://meet.brushart-wic.test/civil-rights-qa', 'denise', 60, 'wic_civil_rights', 'An hour with the State WIC Training Coordinator: complaints, the nondiscrimination statement and your questions.' );
		$bk  = array();
		foreach ( self::learners() as $uid => $u ) {
			if ( mt_rand( 1, 100 ) <= 22 ) {
				$bk[] = $uid;
			}
		}
		self::roster( $s, array_slice( $bk, 0, 30 ), 'booked', 4 );

		// Skills days for particular roles.
		$pc = array();
		foreach ( self::learners( self::$now - 210 * DAY_IN_SECONDS, false ) as $uid => $u ) {
			if ( 'peer_counselor' === $u['job'] ) {
				$pc[] = $uid;
			}
		}
		$s = self::session( 'Breastfeeding Peer Counselor Skills Day', 200, array( '09:30', '15:30' ), 'Kestrel Bay Clinic — Community Room', '', 'adaeze', 20, 'wic_breastfeeding', 'Practice conversations, referral routes and documentation for peer counselors from every region.' );
		self::roster( $s, array_slice( $pc, 0, 18 ), 'attended', 30 );
		$nu = array();
		foreach ( self::learners( self::$now - 160 * DAY_IN_SECONDS, false ) as $uid => $u ) {
			if ( in_array( $u['job'], array( 'nutritionist', 'cpa' ), true ) && 'ce' === self::region_of( $u['clinic'] ) ) {
				$nu[] = $uid;
			}
		}
		$s = self::session( 'VENA Practice Session — Central', 150, array( '13:00', '16:00' ), 'Millbrook Clinic — Meeting Room', '', 'monique', 12, 'wic_vena', 'Springboard questions and participant-centered goal setting, practised in pairs.' );
		self::roster( $s, array_slice( $nu, 0, 12 ), 'attended', 25 );

		// Coming up.
		$s = self::session( 'Customer Service Practice Workshop', -9, array( '10:00', '12:30' ), 'Lakeside Clinic — Community Room', '', 'tom', 6, 'service' );
		self::roster( $s, array( 'sam', 'andre', 'megan', 'noah', 'kim', 'lily' ), 'booked', 6 );
		self::roster( $s, array( 'diego', 'sarah' ), 'waitlist', 2 );
		$s = self::session( 'Working with Interpreters — Live Q&A', -16, array( '15:00', '16:00' ), 'Online', 'https://meet.brushart-wic.test/interpreters-qa', 'grace', 20, 'interpreter' );
		self::roster( $s, array( 'aisha', 'chloe', 'ben', 'marcus' ), 'booked', 3 );
		$s = self::session( 'Supervisor Dashboards Clinic — Online', -5, array( '14:00', '15:00' ), 'Online', 'https://meet.brushart-wic.test/dashboards-clinic', 'morgan', 15, 'dashboards' );
		self::roster( $s, array( 'dana', 'luis', 'grace', 'tom', 'priya', 'tuan', 'colleen' ), 'booked', 4 );
		self::$s['session_ids']['dashboards'] = $s[0];
		$s = self::session( 'Cultural Humility Conversation Circle', -23, array( '13:30', '15:00' ), 'Hillcrest Clinic — Community Room', '', 'leilani', 10, 'humility' );
		self::roster( $s, array( 'ruth', 'noah', 'kim', 'sam', 'olivia' ), 'booked', 6 );
		self::$s['session_ids']['workshop'] = self::$s['sessions'][ count( self::$s['sessions'] ) - 4 ];
	}

	/* ------------------------------------------------------------------ */
	/* Learning paths                                                     */
	/* ------------------------------------------------------------------ */

	private static function paths() {
		if ( ! post_type_exists( 'wic_path' ) || ! self::has_table( 'path_assign' ) ) {
			return;
		}
		$f  = self::$s['forms'];
		$ss = isset( self::$s['session_ids'] ) ? self::$s['session_ids'] : array();
		$c  = function ( $k ) {
			return self::cid( $k ) ? 'course:' . self::cid( $k ) : '';
		};
		$paths = array(
			'new' => array(
				'New Staff: First 30 Days',
				'The order a new starter works through their first month, with a named mentor alongside.',
				240,
				array(
					array( 'Week 1 — Getting started', array( $c( 'portal' ), $c( 'welcome' ), isset( $f['confidentiality'] ) ? 'form:' . $f['confidentiality'] : '' ) ),
					array( 'Weeks 2–3 — Working with participants', array( $c( 'wic_basics' ), $c( 'service' ), $c( 'privacy' ), isset( $ss['workshop'] ) ? 'session:' . $ss['workshop'] : '' ) ),
					array( 'Week 4 — Rounding out', array( $c( 'wic_civil_rights' ), $c( 'safety' ), isset( $f['civil_rights'] ) ? 'form:' . $f['civil_rights'] : '' ) ),
				),
			),
			'sup' => array(
				'Supervisor Onboarding',
				'The order a new supervisor works through their first month in the role.',
				400,
				array(
					array( 'Week 1 — Your team and your tools', array( $c( 'dashboards' ), isset( $f['confidentiality'] ) ? 'form:' . $f['confidentiality'] : '' ) ),
					array( 'Weeks 2–3 — Leading well', array( $c( 'humility' ), isset( $ss['dashboards'] ) ? 'session:' . $ss['dashboards'] : '' ) ),
					array( 'Week 4 — Records that hold up', array( $c( 'docs' ) ) ),
				),
			),
		);
		foreach ( $paths as $pk => $p ) {
			$pid    = self::post( 'wic_path', $p[0], '<p>' . esc_html( $p[1] ) . '</p>', array( 'days' => $p[2] ) );
			$phases = array();
			foreach ( $p[3] as $ph ) {
				$phases[] = array( 'name' => $ph[0], 'steps' => array_values( array_filter( $ph[1] ) ) );
			}
			self::meta( $pid, '_wic_phases', $phases );
			self::meta( $pid, '_wic_path_groups', array() );
			self::meta( $pid, '_wic_path_roles', array() );
			self::meta( $pid, '_wic_path_agency', 0 );
			$who = array();
			if ( 'new' === $pk ) {
				foreach ( self::learners( null, false ) as $uid => $u ) {
					if ( $u['approved'] > self::$now - 45 * DAY_IN_SECONDS ) {
						$who[ $uid ] = $u['sup'];
					}
				}
			} else {
				foreach ( array( 'luis', 'tom', 'colleen', 'tuan' ) as $k ) {
					if ( self::uid( $k ) ) {
						$who[ self::uid( $k ) ] = self::uid( 'morgan' );
					}
				}
			}
			foreach ( $who as $uid => $by ) {
				$at = in_array( self::$u[ $uid ]['key'], array( 'luis', 'tom' ), true ) ? self::days_ago_ts( 30 ) : max( self::$u[ $uid ]['approved'], self::$now - $p[2] * DAY_IN_SECONDS ) + 900;
				self::add( 'path_assign', array( 'path_id' => $pid, 'user_id' => $uid, 'assigned_by' => $by, 'assigned_at' => self::dt( $at ), 'status' => 'active' ) );
				self::audit( $by, 'path_assign', 'path', $pid, array( 'user' => $uid, 'source' => 'manual' ), $at );
				self::event( $uid, 'path_assigned', $pid, sprintf( __( 'You have been given the learning path "%s".', 'wic-tp' ), $p[0] ), $at );
				foreach ( $phases as $ph ) {
					foreach ( $ph['steps'] as $step ) {
						if ( 0 === strpos( $step, 'course:' ) ) {
							$ck = array_search( (int) substr( $step, 7 ), self::$s['courses'], true );
							if ( $ck && ! isset( self::$amap[ $uid . ':' . substr( $step, 7 ) ] ) ) {
								self::auto( $uid, $ck, 'path' );
							}
						}
					}
				}
			}
		}
	}

	/* ------------------------------------------------------------------ */
	/* Observed checklists                                                */
	/* ------------------------------------------------------------------ */

	private static function competency() {
		if ( ! post_type_exists( 'wic_checklist' ) || ! self::has_table( 'competency' ) ) {
			return;
		}
		$lists = array(
			'desk'  => array(
				'Front Desk Check-in — Observed',
				array(
					'Greets the participant and introduces self by name',
					'Confirms identity using the agency procedure',
					'Keeps the screen and paperwork out of public view',
					'Explains what happens next and how long it will take',
					'Checks the participant has no further questions before they leave',
				),
				60,
			),
			'phone' => array(
				'Phone Call Handling — Observed',
				array(
					'Answers with the clinic name and own first name',
					'Confirms who they are speaking to using the agency procedure',
					'Takes a message with who, what, when and who it is for',
					'Asks before placing the caller on hold',
					'Summarises the next step before ending the call',
				),
				40,
			),
		);
		$notes_ok  = array( 'Confident and warm with every participant.', 'Clear and friendly; great messages.', 'Calm on a busy morning.', '', '', '', 'Good use of the interpreter line.', '' );
		$notes_bad = array(
			array( 2, 'Left the screen facing the waiting area twice — re-observe next week.' ),
			array( 3, 'Placed a caller on hold without asking — practise and re-observe.' ),
			array( 1, 'Skipped the identity check with a returning family — reviewed the procedure together.' ),
		);
		foreach ( $lists as $lk => $l ) {
			$id = self::post( 'wic_checklist', $l[0], '<p>Observed by a supervisor during a normal clinic session. Each item is marked met, not yet or not applicable.</p>', array( 'days' => 'desk' === $lk ? self::LAUNCH : 420 ) );
			self::meta( $id, '_wic_items', $l[1] );
			self::meta( $id, '_wic_course', 'phone' === $lk ? self::cid( 'phone' ) : 0 );
			self::meta( $id, '_wic_agency_id', 0 );
			$rec = function ( $uid, $by, $marks, $note, $ts, $batch ) use ( $id, $l ) {
				$out = array();
				foreach ( $l[1] as $i => $it ) {
					$out[] = array( 'item' => $it, 'mark' => isset( $marks[ $i ] ) ? $marks[ $i ] : 'met', 'note' => '' );
				}
				$result = in_array( 'not_met', array_column( $out, 'mark' ), true ) ? 'not_yet' : 'pass';
				$cid    = self::add(
					'competency',
					array(
						'user_id'         => $uid,
						'checklist_id'    => $id,
						'checklist_title' => $l[0],
						'evaluator_id'    => $by,
						'signed_name'     => self::name( $by ),
						'items'           => wp_json_encode( $out ),
						'result'          => $result,
						'notes'           => $note,
						'batch_id'        => $batch,
						'created_at'      => self::dt( $ts ),
					)
				);
				self::audit( $by, 'competency_evaluated', 'competency', $cid, array( 'user' => $uid, 'checklist' => $id, 'result' => $result ), $ts );
			};
			$start = self::$now - ( 'desk' === $lk ? self::LAUNCH - 20 : 400 ) * DAY_IN_SECONDS;
			foreach ( self::learners( self::$now - 21 * DAY_IN_SECONDS, false ) as $uid => $u ) {
				if ( 'sam' === $u['key'] || 'intern' === $u['group'] || ! $u['sup'] || mt_rand( 1, 100 ) > $l[2] ) {
					continue;
				}
				$ts    = self::workday( min( self::$now - 2 * DAY_IN_SECONDS, max( $start, $u['approved'] ) + mt_rand( 14, 90 ) * DAY_IN_SECONDS ) );
				$batch = mt_rand( 1, 100 ) <= 30 ? 'obs-' . gmdate( 'Ymd', $ts ) . '-' . $u['clinic'] : '';
				if ( mt_rand( 1, 100 ) <= 12 ) {
					$b = $notes_bad[ mt_rand( 0, count( $notes_bad ) - 1 ) ];
					$rec( $uid, $u['sup'], array( $b[0] => 'not_met' ), $b[1], $ts, '' );
					$ts = self::workday( min( self::$now - HOUR_IN_SECONDS, $ts + mt_rand( 7, 21 ) * DAY_IN_SECONDS ) );
				}
				$rec( $uid, $u['sup'], mt_rand( 1, 100 ) <= 10 ? array( 4 => 'na' ) : array(), $notes_ok[ mt_rand( 0, count( $notes_ok ) - 1 ) ], $ts, $batch );
			}
			if ( 'desk' === $lk && self::uid( 'sam' ) ) {
				$rec( self::uid( 'sam' ), self::uid( 'dana' ), array( 2 => 'not_met' ), 'Left the screen facing the waiting area twice — re-observe next week.', self::days_ago_ts( 12 ), '' );
			}
		}
	}

	/* ------------------------------------------------------------------ */
	/* Outside training                                                   */
	/* ------------------------------------------------------------------ */

	private static function external() {
		if ( ! self::has_table( 'external' ) ) {
			return;
		}
		$catalogue = array(
			array( 'Workplace First Aid and CPR', 'Marlow Springs Community College', 4, 'Safety' ),
			array( 'De-escalation Skills Workshop', 'Harlow County Health Department', 3, 'Continuing education' ),
			array( 'Plain Language Writing', 'Marlow Springs Community College', 2, 'Professional development' ),
			array( 'Breastfeeding Peer Counselor Training, Level 1', 'Regional WIC Breastfeeding Coordinators', 12, 'Continuing education' ),
			array( 'Motivational Interviewing Basics', 'Kestrel Bay Adult Education', 6, 'Continuing education' ),
			array( 'Spreadsheet Basics', 'Larkspur Public Library', 2, 'Professional development' ),
			array( 'Food Safety Handler Card', 'Harlow County Health Department', 1.5, 'Safety' ),
			array( 'Customer Experience Webinar', 'Cedar Bend Chamber of Commerce', 1, 'Customer service' ),
			array( 'Time Management Basics', 'Larkspur Public Library', 1.5, 'Professional development' ),
			array( 'Infant Feeding Cues Refresher', 'Regional WIC Breastfeeding Coordinators', 2, 'Continuing education' ),
		);
		$people = array_keys( self::learners( self::$now - 30 * DAY_IN_SECONDS, false ) );
		shuffle( $people );
		$rows = array();
		foreach ( array_slice( $people, 0, 26 ) as $i => $uid ) {
			$rows[] = array( $uid, $catalogue[ $i % count( $catalogue ) ], mt_rand( 20, 480 ) );
		}
		// The newest ones wait for approval, and one was sent back.
		$rows[] = array( self::uid( 'olivia' ), array( 'Spreadsheet Basics', 'Larkspur Public Library', 2, 'Professional development' ), 8 );
		$rows[] = array( self::uid( 'tyler' ), array( 'Motivational Interviewing Basics', 'Kestrel Bay Adult Education', 6, 'Continuing education' ), 5 );
		$rows[] = array( self::uid( 'rosa' ), array( 'Time Management Basics', 'Larkspur Public Library', 1.5, 'Professional development' ), 3 );
		foreach ( $rows as $j => $r ) {
			list( $uid, $c, $days ) = $r;
			if ( ! $uid || ! isset( self::$u[ $uid ] ) ) {
				continue;
			}
			$days   = min( $days, (int) floor( ( self::$now - self::$u[ $uid ]['approved'] ) / DAY_IN_SECONDS ) - 2 );
			if ( $days < 1 ) {
				continue;
			}
			$status = $days <= 10 ? 'pending' : ( 7 === $j ? 'rejected' : 'approved' );
			$sub    = self::days_ago_ts( max( 0, $days - mt_rand( 1, 4 ) ) );
			$rev    = 'pending' === $status ? null : self::dt( min( self::$now - HOUR_IN_SECONDS, $sub + mt_rand( 1, 6 ) * DAY_IN_SECONDS ) );
			$id     = self::add(
				'external',
				array(
					'user_id'         => $uid,
					'title'           => $c[0],
					'provider'        => $c[1],
					'hours'           => $c[2],
					'credit_type'     => $c[3],
					'completed_on'    => gmdate( 'Y-m-d', self::$now - $days * DAY_IN_SECONDS ),
					'certificate_url' => '',
					'attachment_id'   => 0,
					'status'          => $status,
					'source'          => 'self',
					'reviewed_by'     => 'pending' === $status ? 0 : self::$u[ $uid ]['sup'],
					'reviewed_at'     => $rev,
					'review_note'     => 'approved' === $status ? 'Certificate seen.' : ( 'rejected' === $status ? 'The certificate does not show the date or hours. Please add the full certificate and send it again.' : '' ),
					'created_at'      => self::dt( $sub ),
				)
			);
			self::audit( $uid, 'external_submitted', 'external', $id, array( 'title' => $c[0] ), $sub );
		}
	}

	/* ------------------------------------------------------------------ */
	/* Library, messages and reference tables                             */
	/* ------------------------------------------------------------------ */

	private static function library() {
		if ( post_type_exists( 'wic_doc' ) ) {
			$cats = array(
				'proc'   => self::term( 'Procedures', 'wic_doc_cat' ),
				'forms'  => self::term( 'Forms & templates', 'wic_doc_cat' ),
				'quick'  => self::term( 'Quick references', 'wic_doc_cat' ),
				'comm'   => self::term( 'Communication', 'wic_doc_cat' ),
				'safety' => self::term( 'Safety', 'wic_doc_cat' ),
				'sup'    => self::term( 'Supervisor toolkit', 'wic_doc_cat' ),
			);
			// key => title, category, file, summary, second version note, companion course, first issued (days ago).
			$defs = array(
				'opening'  => array( 'Clinic Opening and Closing Checklist', 'proc', 'opening-closing-checklist.html', 'A one-page checklist for the start and end of a clinic day.', 'Added the end-of-day screen check.', 'service', 530 ),
				'first'    => array( 'New Starter First-Week Checklist', 'forms', 'first-week-checklist.html', 'What to do, read and ask in your first five days.', '', 'welcome', 530 ),
				'interp'   => array( 'Requesting an Interpreter — Quick Guide', 'quick', 'interpreter-quick-guide.html', 'The four habits for a clear conversation through an interpreter.', '', 'interpreter', 500 ),
				'privacy'  => array( 'Privacy Do\'s and Don\'ts — Quick Reference', 'quick', 'privacy-quick-reference.html', 'Everyday habits for screens, paper and conversations.', 'Updated for the new shredding contractor.', 'privacy', 520 ),
				'phonemsg' => array( 'Phone Message Template', 'comm', 'phone-message-template.html', 'A fill-in template for messages that the next person can act on.', '', 'phone', 420 ),
				'email'    => array( 'Before You Send an Email — Checklist', 'comm', 'email-checklist.html', 'Five checks before you press send.', 'Wording simplified after staff feedback.', '', 420 ),
				'walk'     => array( 'Building Safety Walk-through', 'safety', 'building-safety-walk.html', 'What to find in your first week: exits, the plan, alarms and equipment.', 'Added the Pine Hollow evacuation point.', 'safety', 425 ),
				'hazard'   => array( 'Reporting a Hazard or Near Miss', 'safety', 'hazard-report-guide.html', 'The steps to make an area safe and report it.', '', '', 425 ),
				'routine'  => array( 'Supervisor Weekly Ten-Minute Routine', 'sup', 'supervisor-weekly-routine.html', 'A short weekly routine for keeping your team on track.', '', 'dashboards', 415 ),
				'report'   => array( 'Reading the Compliance Report', 'sup', 'reading-the-compliance-report.html', 'How to read and print the compliance view.', '', '', 300 ),
				'notes'    => array( 'Writing Useful Notes — Quick Tips', 'quick', 'note-writing-tips.html', 'Four habits that make any note more useful.', '', 'docs', 400 ),
				'welcome'  => array( 'Welcoming Every Visitor', 'comm', 'welcoming-every-visitor.html', 'Asking rather than assuming, at the desk and on the phone.', '', 'humility', 380 ),
			);
			$docs = array();
			foreach ( $defs as $k => $d ) {
				$id = self::post( 'wic_doc', $d[0], '<p>' . esc_html( $d[3] ) . '</p>', array( 'days' => $d[6] ) );
				if ( ! $id ) {
					continue;
				}
				if ( $cats[ $d[1] ] ) {
					wp_set_object_terms( $id, array( $cats[ $d[1] ] ), 'wic_doc_cat' );
				}
				$versions = array( array( 'label' => 'Version 1', 'url' => self::doc_url( $d[2] ), 'attachment' => 0, 'date' => self::ago( $d[6] ), 'note' => 'First issue.' ) );
				if ( $d[4] ) {
					$versions[] = array( 'label' => 'Version 2', 'url' => self::doc_url( $d[2] ) . '?v=2', 'attachment' => 0, 'date' => self::ago( mt_rand( 12, 90 ) ), 'note' => $d[4] );
				}
				self::meta( $id, '_wic_doc_versions', $versions );
				self::meta( $id, '_wic_doc_current', count( $versions ) - 1 );
				self::meta( $id, '_wic_doc_groups', array() );
				self::meta( $id, '_wic_doc_roles', 'sup' === $d[1] ? array( 'wic_supervisor', 'wic_admin', 'wic_local_admin' ) : array() );
				if ( $d[5] && self::cid( $d[5] ) ) {
					self::meta( self::cid( $d[5] ), '_wic_companion_doc', $id );
				}
				$docs[ $k ] = array( $id, count( $versions ), $d[6], 'sup' === $d[1] );
			}
			if ( self::has_table( 'doc_opens' ) ) {
				foreach ( self::learners() as $uid => $u ) {
					$is_sup = 'wic_learner' !== $u['role'];
					foreach ( $docs as $k => $doc ) {
						if ( $doc[3] && ! $is_sup ) {
							continue;
						}
						$from = max( $u['approved'], self::$now - $doc[2] * DAY_IN_SECONDS );
						$n    = mt_rand( 1, 100 ) <= ( 'opening' === $k ? 75 : 35 ) ? mt_rand( 1, 3 ) : 0;
						for ( $i = 0; $i < $n; $i++ ) {
							$at = self::workday( $from + mt_rand( 0, max( 1, (int) ( ( self::$now - $from ) / DAY_IN_SECONDS ) ) ) * DAY_IN_SECONDS );
							self::add( 'doc_opens', array( 'doc_id' => $doc[0], 'user_id' => $uid, 'version' => 'Version ' . $doc[1], 'opened_at' => self::dt( $at ) ) );
						}
					}
				}
			}
		}
		if ( self::cid( 'service' ) ) {
			self::meta(
				self::cid( 'service' ),
				'_wic_links',
				array(
					array( 'title' => 'Opening and closing checklist', 'url' => self::doc_url( 'opening-closing-checklist.html' ), 'thumb' => '', 'status' => 200, 'checked' => self::$now - DAY_IN_SECONDS ),
					array( 'title' => 'Privacy quick reference', 'url' => self::doc_url( 'privacy-quick-reference.html' ), 'thumb' => '', 'status' => 200, 'checked' => self::$now - DAY_IN_SECONDS ),
				)
			);
		}

		if ( post_type_exists( 'wic_message' ) ) {
			$rem   = self::term( 'Appointment reminders', 'wic_message_cat' );
			$fol   = self::term( 'Follow-up', 'wic_message_cat' );
			$bring = self::term( 'What to bring', 'wic_message_cat' );
			$upd   = self::term( 'Clinic updates', 'wic_message_cat' );
			$msgs  = array(
				array( 'Appointment Reminder — Text Message', $rem, 'Hi [first name], this is [clinic name]. A reminder of your appointment on [date] at [time]. Reply or call [clinic phone] if you need to change it.' ),
				array( 'Appointment Reminder — Email', $rem, "Hello [first name],\n\nThis is a friendly reminder of your appointment at [clinic name] on [date] at [time]. If you need to change it, please call us on [clinic phone].\n\nThank you,\n[staff name]" ),
				array( 'Appointment Tomorrow — Short Text', $rem, 'Hi [first name], see you tomorrow at [time] at [clinic name]. Need to change? Call [clinic phone].' ),
				array( 'Missed Appointment Follow-up', $fol, 'Hi [first name], we missed you at [clinic name] today. Please call [clinic phone] and we will find a new time that works for you.' ),
				array( 'Welcome After First Visit', $fol, 'Hi [first name], thank you for visiting [clinic name] today. If you have any questions before your next visit on [date], call us on [clinic phone].' ),
				array( 'Rescheduled Appointment Confirmation', $fol, 'Hi [first name], your appointment has moved to [date] at [time] at [clinic name]. Call [clinic phone] with any questions.' ),
				array( 'Interpreter Arranged', $fol, 'Hi [first name], we have arranged an interpreter for your visit on [date] at [time]. See you at [clinic name].' ),
				array( 'What to Bring — General', $bring, 'Hi [first name], for your visit on [date], please bring [items your clinic lists]. Call [clinic phone] if you are not sure.' ),
				array( 'Clinic Closed for a Holiday', $upd, 'Hi [first name], [clinic name] will be closed on [date]. If your appointment was that day, we will call you to find a new time.' ),
				array( 'Running Late — Waiting Room Update', $upd, 'Hi [first name], we are running about [minutes] minutes behind today. Thank you for your patience — we will see you as soon as we can.' ),
			);
			foreach ( $msgs as $i => $m ) {
				$id = self::post( 'wic_message', $m[0], wpautop( esc_html( $m[2] ) ), array( 'days' => 500 - $i * 30 ) );
				if ( $id && $m[1] ) {
					wp_set_object_terms( $id, array( $m[1] ), 'wic_message_cat' );
				}
			}
		}

		if ( post_type_exists( 'wic_reference' ) ) {
			// Clinic hours and phone numbers, by local agency.
			$defs = self::clinic_defs();
			$html = '';
			foreach ( self::regions() as $r ) {
				$rows = '';
				foreach ( $r[2] as $ck ) {
					$rows .= '<tr><td>' . esc_html( $defs[ $ck ][0] ) . '</td><td>' . esc_html( $defs[ $ck ][3] ) . '</td><td>' . esc_html( $defs[ $ck ][7] ) . '</td><td>' . esc_html( $defs[ $ck ][5] ) . '</td></tr>';
				}
				$html .= '<h3>' . esc_html( $r[0] . ' — local administrator: ' . self::name( self::uid( $r[1] ) ) ) . '</h3><table><thead><tr><th>Clinic</th><th>Town</th><th>Hours</th><th>Phone</th></tr></thead><tbody>' . $rows . '</tbody></table>';
			}
			self::post( 'wic_reference', 'Clinic Hours and Phone Numbers', $html . '<p>Hours change for holidays; check the clinic updates in News.</p>', array( 'days' => 60 ) );

			$contacts = array(
				array( 'Training questions', 'Your supervisor', 'In person or by portal message' ),
				array( 'Portal sign-in problems', 'State WIC Training Unit', '(503) 555-0190 or Help → Report a problem' ),
				array( 'Your region\'s clinics', 'Local administrator', 'North Valley: Priya Natarajan · Central: Héctor Villanueva · Coast: Adaeze Nwosu' ),
				array( 'Building or safety issue', 'Clinic lead on duty', 'Clinic phone' ),
				array( 'Interpreter request', 'Front desk', 'Using the agency procedure' ),
				array( 'Vendor questions', 'Vendor helpline', '(503) 555-0148' ),
			);
			$rows     = '';
			foreach ( $contacts as $r ) {
				$rows .= '<tr><td>' . esc_html( $r[0] ) . '</td><td>' . esc_html( $r[1] ) . '</td><td>' . esc_html( $r[2] ) . '</td></tr>';
			}
			self::post( 'wic_reference', 'Who to Contact — Quick Directory', '<table><thead><tr><th>For</th><th>Contact</th><th>How</th></tr></thead><tbody>' . $rows . '</tbody></table>', array( 'days' => 200 ) );

			$rows = '';
			foreach ( self::$s['courses'] as $cid ) {
				$ci    = self::$ci[ $cid ];
				$mins  = max( 1, (int) round( $ci['seconds'] / 60 ) );
				$renew = $ci['vendor'] ? 'Each calendar year' : ( $ci['validity'] ? sprintf( 'Every %d months', $ci['validity'] ) : 'No renewal' );
				$rows .= '<tr><td>' . esc_html( $ci['title'] ) . '</td><td>' . esc_html( $mins . ' min' ) . '</td><td>' . esc_html( $ci['credit'] . ' (' . $ci['hours'] . ' h)' ) . '</td><td>' . esc_html( $renew ) . '</td></tr>';
			}
			self::post( 'wic_reference', 'Course Catalogue at a Glance', '<table><thead><tr><th>Course</th><th>Length</th><th>Credit</th><th>Renewal</th></tr></thead><tbody>' . $rows . '</tbody></table>', array( 'days' => 25 ) );
		}
	}

	/* ------------------------------------------------------------------ */
	/* News and FAQs                                                      */
	/* ------------------------------------------------------------------ */

	private static function news() {
		if ( post_type_exists( 'wic_news' ) ) {
			$deadline = wp_date( 'F j', self::$now + 32 * DAY_IN_SECONDS );
			$news     = array(
				array( 'Welcome to the New Training Portal', self::LAUNCH, 'From today every clinic team member has their own training record in one place. Your required courses are listed under My training, certificates are kept under Certificates, and your supervisor can see how the team is doing. Sign in with the details in your welcome email.' ),
				array( 'Day One and Day Two Training Videos Are Live', 510, 'All onboarding videos are now in Training videos under My learning, grouped by day. Your place is saved as you watch, and the Training Confirmation form opens once every Day One and Day Two video is complete.' ),
				array( 'Five New Courses Added', 428, 'Phone and email etiquette, safety basics, documentation habits, supervisor dashboards and cultural humility are now in the catalogue, each with a short knowledge check at the end.' ),
				array( 'Annual Privacy Renewals Begin', 372, 'The first privacy certificates from launch run out over the coming weeks. If yours is due, the course is already on your list with a due date. It takes about fifteen minutes.' ),
				array( 'Civil Rights in WIC — Live Q&A Recording', 350, 'Thank you to everyone who joined the live Q&A. The questions that came up most — complaints, the nondiscrimination statement and interpreters — are now answered in the FAQs.' ),
				array( 'New WIC Topic Courses in the Catalogue', 298, 'Food packages and breastfeeding support are now available. Peer counselors, nutritionists and CPAs will find breastfeeding support assigned; clerks and CPAs will find food packages. Each course lists the public USDA and WIC sources it was drawn from.' ),
				array( 'Learning Paths for New Staff', 238, 'New starters now get a phased path — Week 1, Weeks 2–3 and Week 4 — that brings their courses, signed forms and orientation day together in one place, with a named mentor alongside.' ),
				array( 'VENA Course Now Available for Nutrition Staff', 198, 'Nutritionists and CPAs have a new course on participant-centered nutrition assessment. A practice session for the Central region follows next month.' ),
				array( 'Refresher Quizzes After Each Course', 160, 'A short refresher now follows each completed course at 7, 30 and 60 days, drawn from the questions people find hardest. Refreshers never change your completion or certificate.' ),
				array( 'Welcome to Our New Coast Clinics Supervisor', 176, 'Colleen Byrne has joined as supervisor at Kestrel Bay Clinic. Colleen is working through the Supervisor Onboarding path this month — say hello when you see her.' ),
				array( 'Certificates Can Be Checked by Anyone', 47, 'Every certificate carries a code and a QR code. Inspectors, employers and colleagues can confirm a certificate is genuine on the public verification page — no account needed.' ),
				array( 'Spanish Course Wording in Review', 33, 'Some slides now carry Spanish wording. Where the English changes, the Spanish is flagged for review so nothing goes out of date unnoticed.' ),
				array( 'Library Update: Safety and Communication Documents', 25, 'The building safety walk-through now includes the Pine Hollow evacuation point, and the privacy quick reference reflects the new shredding contractor. The current version of each document is clearly marked.' ),
				array( 'Online Session: Supervisor Dashboards Clinic', 10, 'A one-hour online session walks supervisors through the team, overdue and compliance views. Book from Sessions; the video link appears on the session page once you are booked.' ),
				array( 'Ask the Library', 8, 'Type a question into Ask the library in the Course catalogue and get the passage that answers it, taken only from published course pages, with a link to the exact slide.' ),
				array( 'Annual Civil Rights Training Due by ' . $deadline, 4, 'Civil rights training is renewed every year. If your certificate runs out before ' . $deadline . ', the course is on your list now. A live online Q&A with Denise Okafor follows in three weeks — book from Sessions.' ),
				array( 'Customer Service Workshop — Places Available', 2, 'A practice workshop on front-desk conversations is coming up at Lakeside Clinic. Book a place from Sessions; if it is full you will join the waiting list automatically.' ),
			);
			foreach ( $news as $n ) {
				self::post( 'wic_news', $n[0], '<p>' . esc_html( $n[2] ) . '</p>', array( 'days' => $n[1], 'post_author' => self::uid( 'morgan' ) ) );
			}
		}
		if ( post_type_exists( 'wic_faq' ) ) {
			$faqs = array(
				array( 'I forgot my password. What do I do?', 'Use "Lost your password?" on the sign-in page. You will receive an email with a link to set a new one. If your account has been closed, contact your local administrator.' ),
				array( 'Where do I find my certificates?', 'Open Certificates in the training portal. Every certificate you have earned is kept there permanently, and you can print it at any time.' ),
				array( 'What happens if I close a lesson halfway through?', 'Your place is saved each time you move to a new slide. Use Continue on your Home page to pick up where you left off, on any computer.' ),
				array( 'Can I make the text bigger or change the language?', 'Yes. Use the text-size buttons at the top of the portal or the lesson player. Where a course offers Spanish, choose it from the language menu in the player.' ),
				array( 'Who approves my registration?', 'The supervisor you chose when you registered. If you were not sure who your supervisor is, your local administrator approves it instead.' ),
				array( 'Why can\'t I skip ahead in a training video?', 'Each video has to be watched in full to count as complete. You can pause, close and come back later: the video picks up where you stopped.' ),
				array( 'When does the Training Confirmation form open?', 'Once every Day One and Day Two video shows Completed. The Additional Education videos are optional and do not hold it back.' ),
				array( 'I found a problem. How do I report it?', 'Use Report a problem at the bottom of Help. Describe what happened and the State WIC Training Unit will reply in the portal.' ),
				array( 'How can someone check my certificate is genuine?', 'Every certificate carries a verification code and QR code. Anyone can enter the code on the public Verify a Certificate page — no account needed.' ),
				array( 'How do I book a classroom or online session?', 'Open Sessions, choose a session and select Book. If it is full you join the waiting list and move up automatically when a place opens.' ),
				array( 'What are refreshers?', 'Short quizzes that follow a course at set intervals, drawn from the questions people find hardest. They never change your original completion or certificate.' ),
				array( 'Can I record training I did somewhere else?', 'Yes. Use Outside training to add the course name, provider, hours and date, and attach a certificate if you have one. Your supervisor approves it and it appears on your transcript.' ),
				array( 'Why does a course say "Coming due"?', 'It is due within the next few days. Finish it before the due date and it will show as Complete; after the due date it shows as Overdue.' ),
				array( 'What does "Not applicable" mean on my training list?', 'Your supervisor has marked the course as not applying to your role, with a reason. It no longer counts as outstanding.' ),
				array( 'My civil rights certificate says Expired. What now?', 'Civil rights training is renewed every year. Open My training, where the course is waiting for you, and complete it — a new certificate is issued straight away.' ),
			);
			$o = 0;
			foreach ( $faqs as $f ) {
				self::post( 'wic_faq', $f[0], '<p>' . esc_html( $f[1] ) . '</p>', array( 'menu_order' => ( $o += 10 ), 'days' => self::LAUNCH - $o ) );
			}
		}
	}

	private static function vendor_resources() {
		if ( ! post_type_exists( 'wic_vendor_res' ) ) {
			return;
		}
		$r = array(
			array( 'Store Checklist for the New Year', 'What to check each January: shelf tags, staff training, and your authorization details. The full requirements are in your vendor agreement.', 'opening-closing-checklist.html' ),
			array( 'Training New Cashiers', 'How to make sure every new cashier completes vendor training before working a WIC lane.', 'first-week-checklist.html' ),
		);
		foreach ( $r as $x ) {
			$id = self::post( 'wic_vendor_res', $x[0], '<p>' . esc_html( $x[1] ) . '</p>', array( 'days' => 300 ) );
			self::meta( $id, '_wic_file_url', self::doc_url( $x[2] ) );
		}
	}

	/* ------------------------------------------------------------------ */
	/* Help tickets                                                       */
	/* ------------------------------------------------------------------ */

	private static function tickets() {
		if ( ! self::has_table( 'help_tickets' ) ) {
			return;
		}
		$portal = function_exists( 'wic_page_url' ) ? wic_page_url( 'portal' ) : home_url( '/' );
		$agents = array( 'Chrome 128 on Windows 11', 'Edge 127 on Windows 10', 'Safari 17 on iPad', 'Chrome 127 on Android 14', 'Firefox 129 on Windows 11', 'Safari 17 on iPhone' );
		// who, category, subject, body, days ago, status, reply, follow-up.
		$defs = array(
			array( 'p3', 'signin', 'Password reset email not arriving', 'I asked for a password reset twice this morning but nothing has arrived, not even in junk mail.', 520, 'closed', 'Your email address had a typo in it (".con"). I have corrected it and sent a fresh link — it should be with you now.', 'Got it, thank you!' ),
			array( 'maria', 'course', 'Video on slide 4 will not play', 'The video on slide 4 of Welcome to the Clinic Team just spins on the clinic computer.', 470, 'closed', 'The clinic network was blocking the video host. IT have allowed it for all clinics, so it should play now.', '' ),
			array( 'p12', 'certificate', 'Name spelled wrong on certificate', 'My certificate says "Chukwo" instead of "Chukwu".', 402, 'closed', 'Fixed your name on your account and reissued the certificate. The old number still verifies and points to the new one.', '' ),
			array( 'jamal', 'other', 'Can I do training on my phone?', 'Some of us do not have a desk computer. Does the portal work on a phone?', 360, 'closed', 'Yes — the portal and the lesson player work on phones and tablets. Your place is saved, so you can start on one device and finish on another.', '' ),
			array( 'p25', 'course', 'Knowledge check marked my answer wrong', 'On the privacy check I picked all three right answers but it says I got it wrong.', 300, 'closed', 'That question needs every correct option ticked — you had two of the three. You had a second attempt and passed, so nothing to fix, but we have made the instructions clearer.', '' ),
			array( 'lily', 'signin', 'Locked out after too many tries', 'I typed my password wrong a few times and now it says try later.', 240, 'closed', 'The lock lifts after 15 minutes. I have cleared it for you now.', '' ),
			array( 'p37', 'course', 'Spanish audio missing on one slide', 'The Spanish version of slide 2 in Welcome to the Clinic Team has no audio.', 190, 'closed', 'Thanks for spotting this. The recording is being redone; the text is there in the meantime.', '' ),
			array( 'olivia', 'certificate', 'Certificate shows last year\'s date', 'I renewed privacy last week but my old certificate is still at the top.', 140, 'closed', 'Both certificates are kept. The newest is the one marked Valid; the older one shows as Expired. I have added a note to the FAQs.', '' ),
			array( 'p48', 'other', 'Outside training — which hours count?', 'Does the de-escalation workshop count towards my continuing education hours?', 96, 'answered', 'Yes, once your supervisor approves it under Outside training it counts as Continuing education.', '' ),
			array( 'nadia', 'course', 'Course froze at the last slide', 'The eWIC course froze on the final slide and did not say complete.', 61, 'closed', 'Your completion went through at 2:14pm — the page just had not refreshed. Your certificate is under Certificates.', '' ),
			array( 'p60', 'signin', 'New phone, cannot get the sign-in code', 'I changed my phone and the two-step code goes to my old number.', 34, 'closed', 'Updated your number and reset two-step sign-in. You will be asked to set it up again next time you sign in.', '' ),
			array( 'tyler', 'other', 'Sessions page shows the wrong time', 'The orientation day says 2am.', 18, 'answered', 'Your profile time zone was set to UTC. I have changed it to Pacific time — can you check it now shows 9:00am?', '' ),
			array( 'p66', 'course', 'Humility course: slide 3 image missing', 'The picture on slide 3 is a grey box.', 6, 'open', '', '' ),
			array( 'sam', 'certificate', 'Can I print all my certificates at once?', 'My supervisor asked for copies of everything I have done this year.', 3, 'open', '', '' ),
			array( 'p71', 'signin', 'Registration waiting for approval', 'I registered last week and it still says waiting for approval.', 2, 'open', '', '' ),
			array( 'andre', 'other', 'Refresher quiz came up during clinic', 'Can refreshers wait until the end of my shift?', 1, 'open', '', '' ),
		);
		$admins = array( self::uid( 'ahmed' ), self::uid( 'morgan' ), self::uid( 'denise' ) );
		foreach ( $defs as $i => $d ) {
			$uid = self::uid( $d[0] );
			if ( ! $uid || self::$u[ $uid ]['approved'] > self::$now - ( $d[4] + 1 ) * DAY_IN_SECONDS ) {
				continue;
			}
			$at     = self::days_ago_ts( $d[4] );
			$agent  = $admins[ $i % 3 ];
			$reply  = $d[6] ? min( self::$now - HOUR_IN_SECONDS, $at + mt_rand( 2, 26 ) * HOUR_IN_SECONDS ) : 0;
			$closed = 'closed' === $d[5] ? min( self::$now - HOUR_IN_SECONDS, ( $reply ? $reply : $at ) + mt_rand( 1, 3 ) * DAY_IN_SECONDS ) : 0;
			$tid    = self::add(
				'help_tickets',
				array(
					'user_id'    => $uid,
					'agency_id'  => 0,
					'subject'    => $d[2],
					'category'   => $d[1],
					'body'       => $d[3],
					'page_url'   => $portal,
					'browser'    => $agents[ $i % count( $agents ) ],
					'status'     => $d[5],
					'created_at' => self::dt( $at ),
					'updated_at' => self::dt( $closed ? $closed : ( $reply ? $reply : $at ) ),
					'closed_at'  => $closed ? self::dt( $closed ) : null,
				)
			);
			self::audit( $uid, 'help_ticket', 'help_ticket', $tid, array( 'category' => $d[1] ), $at );
			if ( ! $reply ) {
				foreach ( $admins as $a ) {
					self::event( $a, 'help_ticket', $tid, sprintf( '%1$s reported a problem: "%2$s".', self::name( $uid ), $d[2] ), $at + 60 );
				}
				continue;
			}
			self::add( 'help_replies', array( 'ticket_id' => $tid, 'user_id' => $agent, 'body' => $d[6], 'created_at' => self::dt( $reply ) ) );
			self::audit( $agent, 'help_reply', 'help_ticket', $tid, array(), $reply );
			self::event( $uid, 'help_reply', $tid, sprintf( 'The training team replied to "%s".', $d[2] ), $reply );
			if ( $d[7] ) {
				self::add( 'help_replies', array( 'ticket_id' => $tid, 'user_id' => $uid, 'body' => $d[7], 'created_at' => self::dt( $reply + mt_rand( 20, 120 ) * MINUTE_IN_SECONDS ) ) );
			}
		}
	}

	/* ------------------------------------------------------------------ */
	/* Everything else                                                    */
	/* ------------------------------------------------------------------ */

	private static function misc() {
		$morgan = self::uid( 'morgan' );
		if ( self::has_table( 'format_requests' ) ) {
			$reqs = array(
				array( 'ruth', 'Protecting Participant Privacy — Principles', 'large_print', 'Large print copy of the course text, please.', 'open', 2, 10, '' ),
				array( 'noah', 'Welcome to the Clinic Team', 'audio', 'Audio version of the course.', 'fulfilled', 40, 0, 'Audio file sent.' ),
				array( 'p30', 'Civil Rights and Nondiscrimination in WIC — Annual', 'large_print', 'Large print for the annual renewal.', 'fulfilled', 300, 0, 'Printed copy left at the front desk.' ),
			);
			foreach ( $reqs as $r ) {
				$uid = self::uid( $r[0] );
				if ( ! $uid ) {
					continue;
				}
				$at = self::days_ago_ts( $r[5] );
				self::add(
					'format_requests',
					array(
						'user_id'    => $uid,
						'material'   => $r[1],
						'format'     => $r[2],
						'contact'    => self::$u[ $uid ]['email'],
						'needed_by'  => $r[6] ? gmdate( 'Y-m-d', self::$now + $r[6] * DAY_IN_SECONDS ) : null,
						'details'    => $r[3],
						'status'     => $r[4],
						'notes'      => $r[7],
						'handled_by' => 'fulfilled' === $r[4] ? $morgan : 0,
						'created_at' => self::dt( $at ),
						'updated_at' => self::dt( 'fulfilled' === $r[4] ? min( self::$now - HOUR_IN_SECONDS, $at + 6 * DAY_IN_SECONDS ) : $at ),
					)
				);
			}
		}
		if ( self::has_table( 'saved_reports' ) ) {
			$reports = array(
				array( $morgan, 'Overdue — whole agency', array( 'status' => 'overdue' ), 300 ),
				array( self::uid( 'priya' ), 'Overdue at Riverside', array( 'clinic' => (string) self::clinic_id( 'c1' ), 'status' => 'overdue' ), 120 ),
				array( self::uid( 'hector' ), 'Central: expired certificates', array( 'clinic' => (string) self::clinic_id( 'c3' ), 'status' => 'expired' ), 90 ),
				array( self::uid( 'denise' ), 'Civil rights renewals', array( 'course' => (string) self::cid( 'wic_civil_rights' ) ), 20 ),
			);
			foreach ( $reports as $r ) {
				if ( $r[0] ) {
					$at = self::dt( self::days_ago_ts( $r[3] ) );
					self::add( 'saved_reports', array( 'owner_id' => $r[0], 'name' => $r[1], 'type' => 'compliance', 'config' => wp_json_encode( $r[2] ), 'created_at' => $at, 'updated_at' => $at ) );
				}
			}
			// Reports exported for the monthly leadership meeting.
			for ( $m = 17; $m >= 1; $m-- ) {
				self::audit( $morgan, 'export', 'report', 0, array( 'type' => 'compliance', 'format' => 'csv' ), self::days_ago_ts( $m * 30 + 2 ) );
			}
		}
		// Clinic records were set up just before launch.
		foreach ( self::$s['clinics'] as $id ) {
			self::audit( $morgan, 'clinic_save', 'clinic', $id, array(), self::days_ago_ts( self::LAUNCH + 14 ) );
		}
		// A few bookmarks and notes for the staff persona.
		$sam = self::uid( 'sam' );
		if ( self::has_table( 'notes' ) && $sam ) {
			$notes = array(
				array( 'service', 's_listen', 1, 'Try reflecting back at the desk this week.' ),
				array( 'privacy', 'p_spaces', 1, 'Ask Dana where the secure bin is at Riverside.' ),
				array( 'welcome', 'w_help', 0, 'Library → Procedures has the opening checklist.' ),
			);
			foreach ( $notes as $n ) {
				if ( ! isset( self::$s['slides'][ $n[1] ] ) ) {
					continue;
				}
				self::add(
					'notes',
					array(
						'user_id'    => $sam,
						'course_id'  => self::cid( $n[0] ),
						'slide_id'   => self::$s['slides'][ $n[1] ],
						'bookmark'   => $n[2],
						'note'       => $n[3],
						'created_at' => self::ago( mt_rand( 5, 40 ) ),
						'updated_at' => self::ago( mt_rand( 1, 4 ) ),
					)
				);
			}
		}
		// Supervisor nudges to people with overdue training.
		foreach ( array( 'sam' => 'dana', 'kevin' => 'dana', 'lily' => 'wendell', 'p50' => 'monique' ) as $k => $by ) {
			if ( self::uid( $k ) && self::uid( $by ) ) {
				$at = self::days_ago_ts( mt_rand( 1, 4 ) );
				self::event( self::uid( $k ), 'reminder', 0, sprintf( 'Reminder from %s: please finish your overdue training this week.', self::name( self::uid( $by ) ) ), $at );
				self::audit( self::uid( $by ), 'remind_all', 'team', 0, array( 'user' => self::uid( $k ) ), $at );
			}
		}
		// The presenter's own notifications, so the bell looks lived-in.
		$runner = (int) self::$s['runner'];
		if ( $runner ) {
			$mine = array(
				array( 'approval_waiting', 'Three registrations are waiting for approval across the agency.', 0 ),
				array( 'escalation', sprintf( __( '%1$s has waited more than %2$d days for approval by %3$s.', 'wic-tp' ), 'Fatima Hassan', max( 1, (int) wic_setting( 'escalation_days' ) ), 'Tom Becker' ), 1 ),
				array( 'team_completed', 'Dana Whitfield completed "Using Data Dashboards as a Supervisor".', 4 ),
				array( 'format_request', 'New accessible-format request: large print, from Ruth Yazzie.', 2 ),
				array( 'help_ticket', 'Sam Rivera reported a problem: "Can I print all my certificates at once?".', 3 ),
			);
			foreach ( $mine as $m ) {
				self::event( $runner, $m[0], 0, $m[1], self::days_ago_ts( $m[2] ) );
			}
		}
	}

	/* ------------------------------------------------------------------ */
	/* Training videos                                                    */
	/* ------------------------------------------------------------------ */

	/**
	 * Training-video progress that follows each person's time in post: long-serving staff have
	 * finished both days (most have sent the confirmation), newer staff are part-way through
	 * Day Two, and new starters are early in Day One. Loads the video list from the CSV first.
	 */
	private static function videos() {
		if ( ! class_exists( 'WIC_Training_Videos' ) || ! self::has_table( 'video_progress' ) ) {
			return;
		}
		$cpt    = defined( 'WIC_Training_Videos::CPT' ) ? WIC_Training_Videos::CPT : 'wic_video';
		$before = get_posts( array( 'post_type' => $cpt, 'post_status' => 'any', 'posts_per_page' => -1, 'fields' => 'ids' ) );
		$csv    = WIC_DEMO_DIR . 'assets/data/delaware-wic-video-urls.csv';
		if ( file_exists( $csv ) ) {
			WIC_Training_Videos::import_csv( file_get_contents( $csv ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		}
		$after = get_posts( array( 'post_type' => $cpt, 'post_status' => 'any', 'posts_per_page' => -1, 'fields' => 'ids' ) );
		foreach ( array_diff( $after, $before ) as $id ) {
			self::$s['posts'][] = (int) $id; // Created by this seed: removed on reset.
		}
		$cat = WIC_Training_Videos::catalogue();
		if ( ! $cat ) {
			return;
		}
		$feedback = array(
			array( 'Seeing the eWIC and food package videos back to back made the shopping questions much easier to answer.', 'A printable list of the shorthand from 1.23 would help on the floor.' ),
			array( 'The civil rights module was clear and I liked the examples.', 'Some of the longer videos could be split into two parts.' ),
			array( 'Growth chart interpretation was the most useful for my role.', 'More examples of care plans, please.' ),
			array( 'Good overview of how the clinics and the vendor unit fit together.', 'Nothing to change.' ),
			array( 'The motivational interviewing video changed how I open appointments.', 'Captions in Spanish would help some of our team.' ),
		);
		$live = self::$now - 510 * DAY_IN_SECONDS;
		$i    = 0;
		foreach ( self::learners() as $uid => $u ) {
			$start = max( $live, $u['approved'] + DAY_IN_SECONDS );
			$age   = ( self::$now - $start ) / DAY_IN_SECONDS;
			if ( $age < 0.5 ) {
				continue;
			}
			$d1 = isset( $cat[1] ) ? count( $cat[1] ) : 0;
			$d2 = isset( $cat[2] ) ? count( $cat[2] ) : 0;
			if ( $age >= 60 ) {
				$target = array( 1 => $d1, 2 => $d2 );
			} elseif ( $age >= 14 ) {
				$target = array( 1 => $d1, 2 => mt_rand( 3, max( 3, $d2 - 3 ) ) );
			} else {
				$target = array( 1 => min( $d1, mt_rand( 3, 12 ) ), 2 => 0 );
			}
			$span = max( 0.2, min( 14, $age - 0.2 ) ) * DAY_IN_SECONDS;
			$tot  = max( 1, array_sum( $target ) );
			$n    = 0;
			$all  = true;
			foreach ( $cat as $d => $list ) {
				$optional = WIC_Training_Videos::is_optional( $d );
				$need     = isset( $target[ $d ] ) ? $target[ $d ] : ( $target[2] >= $d2 && mt_rand( 0, 1 ) ? count( $list ) : 0 );
				if ( ! $optional && $need < count( $list ) ) {
					$all = false;
				}
				foreach ( $list as $j => $v ) {
					$dur  = max( 30, (int) $v['duration'] ? (int) $v['duration'] : 300 );
					$when = min( self::$now - HOUR_IN_SECONDS, $start + (int) ( $span * $n / $tot ) + mt_rand( 0, 3600 ) );
					if ( $j < $need ) {
						self::add( 'video_progress', array( 'user_id' => $uid, 'video_id' => $v['id'], 'status' => 'completed', 'position' => 0, 'watched' => $dur, 'pos_exact' => 0, 'credit_ts' => $when, 'started_at' => self::dt( $when - $dur ), 'completed_at' => self::dt( $when ), 'updated_at' => self::dt( $when ) ) );
						++$n;
						continue;
					}
					if ( $j === $need && ( $j > 0 || 1 === $d ) ) {
						$pos  = (int) ( $dur * mt_rand( 15, 70 ) / 100 );
						$when = self::$now - mt_rand( 1, 72 ) * HOUR_IN_SECONDS;
						self::add( 'video_progress', array( 'user_id' => $uid, 'video_id' => $v['id'], 'status' => 'in_progress', 'position' => $pos, 'watched' => $pos, 'pos_exact' => $pos, 'credit_ts' => $when, 'started_at' => self::dt( $when - $pos ), 'completed_at' => null, 'updated_at' => self::dt( $when ) ) );
					}
					break;
				}
			}
			if ( $all && self::has_table( 'video_confirm' ) && mt_rand( 1, 10 ) <= 8 ) {
				$fb = $feedback[ $i++ % count( $feedback ) ];
				$at = self::workday( min( self::$now - HOUR_IN_SECONDS, $start + $span + DAY_IN_SECONDS ) );
				self::add( 'video_confirm', array( 'user_id' => $uid, 'email' => $u['email'], 'full_name' => $u['name'], 'confirm_date' => gmdate( 'Y-m-d', $at ), 'answer_1' => $fb[0], 'answer_2' => $fb[1], 'created_at' => self::dt( $at ) ) );
				self::audit( $uid, 'video_confirmation', 'user', $uid, array(), $at );
			}
		}
	}
}
