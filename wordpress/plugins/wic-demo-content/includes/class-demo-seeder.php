<?php
/**
 * Seeds a mid-size agency that has used the portal for eighteen months: three local
 * agencies (regions), twelve clinics, about 120 staff, and the training history that goes
 * with them — assignments, attempts, completions, renewals, certificates, refreshers,
 * sign-offs, sessions, forms, tickets, notifications and the audit trail.
 *
 * Content (courses, documents, news) goes through wp_insert_post so the platform's hooks
 * see it. People and records are written in batches straight to the tables, in the same
 * shapes the platform writes, because thousands of one-row writes are far too slow in
 * WordPress Playground. Dates are relative to "now", so the site always looks current.
 *
 * Everything created is recorded in the `wic_demo_state` option — post, term and user IDs,
 * and the ID range each platform table gained during the seed — so Reset removes exactly
 * what was seeded and nothing else.
 */

defined( 'ABSPATH' ) || exit;

class WIC_Demo_Seeder {

	use WIC_Demo_Seed_Modules;

	const STATE  = 'wic_demo_state';
	const SEED   = 20260925;
	const LAUNCH = 540; // The portal went live this many days ago.

	/** @var array Running record of everything created. */
	private static $s = array();

	/** @var array Platform tables (short names) known to exist. */
	private static $tables = array();

	/** @var array Short table name => its CREATE TABLE statement, to know which columns exist. */
	private static $sql = array();

	/** @var array Rows waiting to be written, by short table name. */
	private static $buf = array();

	/** @var array Next free ID by short table name (read lazily, reset after each flush). */
	private static $next = array();

	/** @var array First ID each table would have given out when the seed started. */
	private static $open = array();

	/** @var array Post meta waiting to be written. */
	private static $pm = array();

	/** @var array Course facts by course ID, taken from the definitions as they are written. */
	private static $ci = array();

	/** @var array Slide IDs whose question people often get wrong first time. */
	private static $hard = array();

	/** @var array User ID => what the seed knows about that person. */
	private static $u = array();

	/** @var array "user:course" => assignment ID, so nobody is assigned the same course twice. */
	private static $amap = array();

	/** @var array Verification codes handed out in this run. */
	private static $codes = array();

	/** @var array "user:slide" pairs that already have a refresher item. */
	private static $items = array();

	/** @var array Latest completion per "user:course": [completion ID, timestamp]. */
	private static $done = array();

	/** @var PDO|false|null Raw SQLite connection under Playground, for fast batched inserts. */
	private static $pdo = null;

	/** @var int Current time, fixed for the whole run. */
	private static $now = 0;

	/* ------------------------------------------------------------------ */
	/* Public entry points                                                */
	/* ------------------------------------------------------------------ */

	public static function is_loaded() {
		$s = get_option( self::STATE );
		return is_array( $s ) && ! empty( $s['users'] );
	}

	public static function state() {
		$s = get_option( self::STATE );
		return is_array( $s ) ? $s : array();
	}

	/** Bulk writes are not user activity: keep the platform's activity log quiet while they run. */
	private static function quietly( $method ) {
		$log = class_exists( 'WIC_Activity_Log' );
		if ( $log ) {
			WIC_Activity_Log::pause();
		}
		try {
			return self::$method();
		} finally {
			if ( $log ) {
				WIC_Activity_Log::resume();
			}
		}
	}

	public static function seed() {
		return self::quietly( 'run_seed' );
	}

	public static function reset() {
		return self::quietly( 'run_reset' );
	}

	private static function run_seed() {
		global $wpdb;
		if ( ! class_exists( 'WIC_Records' ) ) {
			return new WP_Error( 'wic_demo_missing', __( 'The WIC Training Platform plugin must be active.', 'wic-demo' ) );
		}
		if ( self::is_loaded() ) {
			self::reset();
		}
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 600 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		}
		$t0 = microtime( true );
		// No email leaves a seed: every address is on the reserved .test domain anyway.
		add_filter( 'pre_wp_mail', '__return_true', 99 );

		$runner = get_current_user_id();
		if ( ! $runner || ! user_can( $runner, 'manage_options' ) ) {
			$admins = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) );
			$runner = $admins ? (int) $admins[0] : 0;
		}
		wp_set_current_user( $runner );

		self::$buf   = array();
		self::$next  = array();
		self::$pm    = array();
		self::$ci    = array();
		self::$hard  = array();
		self::$u     = array();
		self::$amap  = array();
		self::$codes = array();
		self::$items = array();
		self::$done  = array();
		self::$pdo   = null;
		self::$now   = time();
		self::load_tables();
		// Verification codes already in use (the presenter's own certificates, for example).
		foreach ( (array) $wpdb->get_col( 'SELECT verify_code FROM ' . wic_table( 'certificates' ) ) as $code ) { // phpcs:ignore WordPress.DB.PreparedSQL
			self::$codes[ $code ] = true;
		}

		self::$s = array(
			'users'       => array(),
			'posts'       => array(),
			'terms'       => array(),
			'clinics'     => array(),
			'courses'     => array(),
			'slides'      => array(),
			'sessions'    => array(),
			'forms'       => array(),
			'personas'    => array(),
			'retired'     => array(),
			'windows'     => array(),
			'prev_agency' => get_option( 'wic_agency', array() ),
			'seeded_at'   => current_time( 'mysql' ),
			'runner'      => $runner,
		);
		mt_srand( self::SEED );

		$wpdb->query( 'START TRANSACTION' );
		self::$open = self::window_open();

		self::retire_starter_content();

		$tm = array();
		self::agency();
		self::clinics();
		self::courses();
		$tm['courses'] = round( microtime( true ) - $t0, 1 );
		self::people();
		$tm['people'] = round( microtime( true ) - $t0, 1 );
		self::records();
		self::flush();
		$tm['records'] = round( microtime( true ) - $t0, 1 );
		self::modules();
		self::flush_meta();
		self::flush();
		$tm['modules'] = round( microtime( true ) - $t0, 1 );
		self::videos();
		self::flush();
		self::flush( true );
		self::flush_meta();

		self::$s['windows'] = self::window_close( self::$open );
		$tm['total']        = round( microtime( true ) - $t0, 1 );
		self::$s['timings'] = $tm;
		wp_set_current_user( $runner );
		update_option( self::STATE, self::$s, false );
		$wpdb->query( 'COMMIT' );
		if ( class_exists( 'WIC_Clinics' ) ) {
			WIC_Clinics::flush();
		}
		remove_filter( 'pre_wp_mail', '__return_true', 99 );
		return true;
	}

	/**
	 * Remove only what was seeded. The platform itself never deletes people; this plugin does,
	 * by direct deletes, because the sample accounts are not real records.
	 */
	private static function run_reset() {
		global $wpdb;
		$s = self::state();
		if ( ! $s ) {
			return;
		}
		self::load_tables();
		$users = array_values( array_filter( array_map( 'intval', (array) $s['users'] ) ) );
		$in    = $users ? implode( ',', $users ) : '0';
		$posts = array_values( array_filter( array_map( 'intval', (array) $s['posts'] ) ) );

		// No transaction here, and no statement that can fail: see has_col().
		// 1. Every row the seed added to a platform table (its ID window), the presenter's included.
		foreach ( (array) ( isset( $s['windows'] ) ? $s['windows'] : array() ) as $t => $range ) {
			if ( ! self::has_table( $t ) || ! self::has_col( $t, 'id' ) ) {
				continue;
			}
			if ( 'assignments' === $t && self::has_table( 'assignment_na' ) ) {
				$wpdb->query( 'DELETE FROM ' . wic_table( 'assignment_na' ) . ' WHERE assignment_id BETWEEN ' . (int) $range[0] . ' AND ' . (int) $range[1] ); // phpcs:ignore WordPress.DB.PreparedSQL -- integers.
			}
			$wpdb->query( 'DELETE FROM ' . wic_table( $t ) . ' WHERE id BETWEEN ' . (int) $range[0] . ' AND ' . (int) $range[1] ); // phpcs:ignore WordPress.DB.PreparedSQL -- integers.
		}
		// 2. Anything the sample people did after the seed (for example while "viewing as" them).
		if ( $users ) {
			$aids = $wpdb->get_col( 'SELECT id FROM ' . wic_table( 'assignments' ) . " WHERE user_id IN ($in)" ); // phpcs:ignore WordPress.DB.PreparedSQL
			if ( $aids && self::has_table( 'assignment_na' ) ) {
				$wpdb->query( 'DELETE FROM ' . wic_table( 'assignment_na' ) . ' WHERE assignment_id IN (' . implode( ',', array_map( 'intval', $aids ) ) . ')' ); // phpcs:ignore WordPress.DB.PreparedSQL
			}
			foreach ( self::$tables as $t ) {
				if ( ! self::has_col( $t, 'user_id' ) ) {
					continue;
				}
				$wpdb->query( 'DELETE FROM ' . wic_table( $t ) . " WHERE user_id IN ($in)" ); // phpcs:ignore WordPress.DB.PreparedSQL
			}
			if ( self::has_table( 'saved_reports' ) ) {
				$wpdb->query( 'DELETE FROM ' . wic_table( 'saved_reports' ) . " WHERE owner_id IN ($in)" ); // phpcs:ignore WordPress.DB.PreparedSQL
			}
			$wpdb->query( 'DELETE FROM ' . wic_table( 'audit' ) . " WHERE actor_id IN ($in) OR ( object_type = 'user' AND object_id IN ($in) )" ); // phpcs:ignore WordPress.DB.PreparedSQL
		}
		// 3. Content: posts, their meta and term links.
		if ( $posts ) {
			$pin = implode( ',', $posts );
			$wpdb->query( "DELETE FROM {$wpdb->postmeta} WHERE post_id IN ($pin)" ); // phpcs:ignore WordPress.DB.PreparedSQL
			$wpdb->query( "DELETE FROM {$wpdb->term_relationships} WHERE object_id IN ($pin)" ); // phpcs:ignore WordPress.DB.PreparedSQL
			$wpdb->query( "DELETE FROM {$wpdb->posts} WHERE ID IN ($pin) OR ( post_parent IN ($pin) AND post_type = 'revision' )" ); // phpcs:ignore WordPress.DB.PreparedSQL
			if ( self::has_table( 'course_versions' ) ) {
				$wpdb->query( 'DELETE FROM ' . wic_table( 'course_versions' ) . " WHERE course_id IN ($pin)" ); // phpcs:ignore WordPress.DB.PreparedSQL
			}
		}
		// 4. The people.
		if ( $users ) {
			// Content made while viewing as a sample person stays, owned by the presenter.
			$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->posts} SET post_author = %d WHERE post_author IN ($in)", ! empty( $s['runner'] ) ? (int) $s['runner'] : 1 ) ); // phpcs:ignore WordPress.DB.PreparedSQL
			$wpdb->query( "DELETE FROM {$wpdb->usermeta} WHERE user_id IN ($in)" ); // phpcs:ignore WordPress.DB.PreparedSQL
			$wpdb->query( "DELETE FROM {$wpdb->users} WHERE ID IN ($in)" ); // phpcs:ignore WordPress.DB.PreparedSQL
		}

		foreach ( $posts as $id ) {
			clean_post_cache( $id );
		}
		foreach ( $users as $id ) {
			clean_user_cache( $id );
		}
		foreach ( (array) $s['terms'] as $t ) {
			wp_delete_term( (int) $t[0], $t[1] );
		}
		// Put back the platform's own starter content that the seed set aside.
		foreach ( (array) ( isset( $s['retired'] ) ? $s['retired'] : array() ) as $r ) {
			$r = (array) $r;
			$wpdb->update( $wpdb->posts, array( 'post_status' => isset( $r[1] ) ? $r[1] : 'publish' ), array( 'ID' => (int) $r[0] ) );
			clean_post_cache( (int) $r[0] );
		}
		foreach ( (array) ( isset( $s['closed_clinics'] ) ? $s['closed_clinics'] : array() ) as $id ) {
			$wpdb->update( wic_table( 'clinics' ), array( 'status' => 'active' ), array( 'id' => (int) $id ) );
		}
		if ( isset( $s['prev_agency'] ) ) {
			update_option( 'wic_agency', $s['prev_agency'] );
		}
		if ( class_exists( 'WIC_Clinics' ) ) {
			WIC_Clinics::flush();
		}
		delete_option( self::STATE );
	}

	/* ------------------------------------------------------------------ */
	/* Low-level helpers                                                  */
	/* ------------------------------------------------------------------ */

	private static function load_tables() {
		self::$tables = array();
		self::$sql    = array();
		foreach ( WIC_Install::table_sql() as $sql ) {
			if ( preg_match( '/CREATE TABLE \S*wic_(\w+)/', $sql, $m ) ) {
				self::$tables[]      = $m[1];
				self::$sql[ $m[1] ] = $sql;
			}
		}
	}

	/**
	 * Whether a platform table has a column. Statements are only ever sent for columns that
	 * exist: on the SQLite driver a failing statement inside a transaction rolls it all back.
	 */
	private static function has_col( $t, $col ) {
		return isset( self::$sql[ $t ] ) && preg_match( '/^\s*' . preg_quote( $col, '/' ) . '\s/m', self::$sql[ $t ] );
	}

	private static function has_table( $name ) {
		return in_array( $name, self::$tables, true );
	}

	/**
	 * The platform creates a little starter content of its own, titled "(Sample)": an orientation
	 * course, two requirements, a checklist, a form, a message and two clinics. It would sit next
	 * to the agency's real content, so it is set aside while the sample data is loaded and put
	 * back by Reset.
	 */
	private static function retire_starter_content() {
		global $wpdb;
		$types = array( 'wic_course', 'wic_requirement', 'wic_checklist', 'wic_form', 'wic_doc', 'wic_message', 'wic_news', 'wic_faq', 'wic_path', 'wic_session', 'wic_reference', 'wic_vendor_res' );
		$types = array_values( array_filter( $types, 'post_type_exists' ) );
		$aside = array();
		foreach ( $types ? get_posts( array( 'post_type' => $types, 'post_status' => array( 'publish', 'draft', 'private', 'wic_retired' ), 'posts_per_page' => -1 ) ) : array() as $p ) {
			if ( ! preg_match( '/\(Sample\)\s*$/', $p->post_title ) ) {
				continue;
			}
			$aside[] = $p;
			if ( 'wic_course' === $p->post_type ) {
				// The course's own modules and slides go with it.
				foreach ( get_children( array( 'post_parent' => $p->ID, 'post_type' => 'wic_module' ) ) as $m ) {
					$aside[] = $m;
					foreach ( get_children( array( 'post_parent' => $m->ID, 'post_type' => 'wic_slide' ) ) as $sl ) {
						$aside[] = $sl;
					}
				}
			}
		}
		foreach ( $aside as $p ) {
			if ( 'trash' === $p->post_status ) {
				continue;
			}
			// Trash, not delete: out of every list (including Authoring's retired list); Reset restores it.
			// A direct status change, so no revision or audit entry is left behind.
			$wpdb->update( $wpdb->posts, array( 'post_status' => 'trash' ), array( 'ID' => $p->ID ) );
			clean_post_cache( $p->ID );
			self::$s['retired'][] = array( (int) $p->ID, $p->post_status );
		}
		if ( self::has_table( 'clinics' ) ) {
			foreach ( (array) $wpdb->get_results( 'SELECT id, name FROM ' . wic_table( 'clinics' ) . " WHERE status = 'active'" ) as $c ) { // phpcs:ignore WordPress.DB.PreparedSQL
				if ( preg_match( '/\(Sample\)\s*$/', $c->name ) ) {
					$wpdb->update( wic_table( 'clinics' ), array( 'status' => 'closed' ), array( 'id' => (int) $c->id ) );
					self::$s['closed_clinics'][] = (int) $c->id;
				}
			}
			if ( class_exists( 'WIC_Clinics' ) ) {
				WIC_Clinics::flush();
			}
		}
	}

	/** The next free ID of each table, before anything is written. */
	private static function window_open() {
		global $wpdb;
		$open = array();
		foreach ( self::$tables as $t ) {
			if ( self::has_col( $t, 'id' ) ) {
				$open[ $t ] = (int) $wpdb->get_var( 'SELECT MAX(id) FROM ' . wic_table( $t ) ) + 1; // phpcs:ignore WordPress.DB.PreparedSQL
			}
		}
		return $open;
	}

	/** [first, last] ID each table gained during the seed. */
	private static function window_close( $open ) {
		global $wpdb;
		$out = array();
		foreach ( $open as $t => $first ) {
			$max = (int) $wpdb->get_var( 'SELECT MAX(id) FROM ' . wic_table( $t ) ); // phpcs:ignore WordPress.DB.PreparedSQL
			if ( $max >= $first ) {
				$out[ $t ] = array( $first, $max );
			}
		}
		return $out;
	}

	/** GMT mysql datetime $days ago (negative = in the future), with a working-hours time. */
	private static function ago( $days, $hour = null ) {
		$ts = self::$now - (int) round( $days * DAY_IN_SECONDS );
		$h  = null === $hour ? mt_rand( 14, 22 ) : $hour; // 14–22 UTC is a US working day.
		return gmdate( 'Y-m-d', $ts ) . sprintf( ' %02d:%02d:00', $h, mt_rand( 0, 59 ) );
	}

	private static function ts( $mysql ) {
		return strtotime( $mysql . ' UTC' );
	}

	private static function dt( $ts ) {
		return gmdate( 'Y-m-d H:i:s', (int) $ts );
	}

	/** The same day at a random working-hours time, moved off weekends, never in the future. */
	private static function workday( $ts ) {
		$ts = (int) $ts;
		$w  = (int) gmdate( 'N', $ts );
		if ( 6 === $w ) {
			$ts -= DAY_IN_SECONDS;
		} elseif ( 7 === $w ) {
			$ts += DAY_IN_SECONDS;
		}
		$ts = strtotime( gmdate( 'Y-m-d', $ts ) . ' UTC' ) + mt_rand( 14, 22 ) * HOUR_IN_SECONDS + mt_rand( 0, 59 ) * MINUTE_IN_SECONDS;
		return min( $ts, self::$now - mt_rand( 5, 90 ) * MINUTE_IN_SECONDS );
	}

	private static function days_ago_ts( $days ) {
		return self::workday( self::$now - (int) round( $days * DAY_IN_SECONDS ) );
	}

	private static function uid( $key ) {
		return isset( self::$s['users'][ $key ] ) ? (int) self::$s['users'][ $key ] : 0;
	}

	private static function cid( $key ) {
		return isset( self::$s['courses'][ $key ] ) ? (int) self::$s['courses'][ $key ] : 0;
	}

	private static function clinic_id( $key ) {
		if ( isset( self::$s['clinics'][ $key ] ) ) {
			return (int) self::$s['clinics'][ $key ];
		}
		return isset( self::$s['clinics_kept'][ $key ] ) ? (int) self::$s['clinics_kept'][ $key ] : 0;
	}

	private static function name( $uid ) {
		return isset( self::$u[ $uid ] ) ? self::$u[ $uid ]['name'] : '';
	}

	/** Raw SQLite PDO when running on the SQLite driver (Playground), otherwise false. */
	private static function pdo() {
		global $wpdb;
		if ( null !== self::$pdo ) {
			return self::$pdo;
		}
		self::$pdo = false;
		if ( isset( $wpdb->dbh ) && is_object( $wpdb->dbh ) ) {
			try {
				if ( method_exists( $wpdb->dbh, 'get_sqlite_pdo' ) ) {
					self::$pdo = $wpdb->dbh->get_sqlite_pdo();
				} elseif ( method_exists( $wpdb->dbh, 'get_pdo' ) ) {
					self::$pdo = $wpdb->dbh->get_pdo();
				}
			} catch ( Exception $e ) {
				self::$pdo = false;
			}
			if ( ! self::$pdo instanceof PDO ) {
				self::$pdo = false;
			}
		}
		return self::$pdo;
	}

	/** Multi-row INSERT, grouped by column list. Uses the raw SQLite connection when there is one. */
	private static function insert_rows( $table, $rows ) {
		global $wpdb;
		if ( ! $rows ) {
			return;
		}
		$groups = array();
		foreach ( $rows as $r ) {
			$groups[ implode( ',', array_keys( $r ) ) ][] = $r;
		}
		$pdo = self::pdo();
		foreach ( $groups as $cols => $list ) {
			$names = explode( ',', $cols );
			$nc    = count( $names );
			$per   = max( 1, min( 250, (int) floor( 900 / $nc ) ) );
			$head  = 'INSERT INTO `' . $table . '` (`' . implode( '`,`', $names ) . '`) VALUES ';
			foreach ( array_chunk( $list, $per ) as $chunk ) {
				if ( $pdo ) {
					try {
						$ph   = '(' . implode( ',', array_fill( 0, $nc, '?' ) ) . ')';
						$vals = array();
						foreach ( $chunk as $r ) {
							foreach ( $r as $v ) {
								$vals[] = $v;
							}
						}
						$st = $pdo->prepare( $head . implode( ',', array_fill( 0, count( $chunk ), $ph ) ) );
						$st->execute( $vals );
						continue;
					} catch ( Exception $e ) {
						// Keep going: sending the same rows through $wpdb would fail too, and on the
						// SQLite driver a failed statement rolls the whole seed back.
						self::$s['db_notes'][] = $table . ': ' . $e->getMessage();
						continue;
					}
				}
				$tuples = array();
				foreach ( $chunk as $r ) {
					$t = array();
					foreach ( $r as $v ) {
						if ( null === $v ) {
							$t[] = 'NULL';
						} elseif ( is_int( $v ) || is_float( $v ) ) {
							$t[] = $v;
						} else {
							$t[] = "'" . esc_sql( (string) $v ) . "'";
						}
					}
					$tuples[] = '(' . implode( ',', $t ) . ')';
				}
				$wpdb->query( $wpdb->remove_placeholder_escape( $head . implode( ',', $tuples ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL -- every value escaped above.
			}
		}
	}

	private static function nid( $t ) {
		global $wpdb;
		if ( ! isset( self::$next[ $t ] ) ) {
			self::$next[ $t ] = (int) $wpdb->get_var( 'SELECT MAX(id) FROM ' . wic_table( $t ) ) + 1; // phpcs:ignore WordPress.DB.PreparedSQL
		}
		return self::$next[ $t ]++;
	}

	/** Queue a row. Rows get their ID now, except events, audit and certificates (see flush). */
	private static function add( $t, $row ) {
		if ( ! self::has_table( $t ) ) {
			return 0;
		}
		if ( ! in_array( $t, array( 'events', 'audit', 'certificates', 'assignment_na' ), true ) && ! isset( $row['id'] ) ) {
			$row = array( 'id' => self::nid( $t ) ) + $row;
		}
		self::$buf[ $t ][] = $row;
		return isset( $row['id'] ) ? (int) $row['id'] : 0;
	}

	private static function audit( $actor, $action, $otype, $oid, $details, $ts ) {
		self::add(
			'audit',
			array(
				'actor_id'    => (int) $actor,
				'action'      => $action,
				'object_type' => $otype,
				'object_id'   => (int) $oid,
				'details'     => $details ? wp_json_encode( $details ) : '',
				'created_at'  => self::dt( $ts ),
			)
		);
	}

	private static function event( $uid, $type, $oid, $message, $ts, $result = 'sent' ) {
		if ( ! $uid ) {
			return;
		}
		self::add(
			'events',
			array(
				'user_id'     => (int) $uid,
				'type'        => $type,
				'object_id'   => (int) $oid,
				'message'     => $message,
				'send_email'  => 0,
				'created_at'  => self::dt( min( $ts, self::$now - 60 ) ),
				'read_at'     => null,
				'sent_at'     => null,
				'send_result' => $result,
			)
		);
	}

	/**
	 * Write everything queued. Events, audit entries and certificates wait for the final flush,
	 * where they are put in date order first — so "latest" lists read naturally and certificate
	 * numbers run in the order certificates were issued.
	 */
	private static function flush( $final = false ) {
		global $wpdb;
		$held = array( 'events', 'audit', 'certificates' );
		foreach ( array_keys( self::$buf ) as $t ) {
			if ( in_array( $t, $held, true ) ) {
				continue;
			}
			self::insert_rows( wic_table( $t ), self::$buf[ $t ] );
			unset( self::$buf[ $t ] );
		}
		self::$next = array();
		if ( ! $final ) {
			return;
		}
		self::final_certificates();
		foreach ( array( 'events', 'audit' ) as $t ) {
			if ( ! self::has_table( $t ) || ! isset( self::$open[ $t ] ) ) {
				continue;
			}
			$start = (int) self::$open[ $t ];
			// Rows the platform itself wrote during the seed join the same sort.
			$mine = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . wic_table( $t ) . ' WHERE id >= %d', $start ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
			if ( $mine ) {
				$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . wic_table( $t ) . ' WHERE id >= %d', $start ) ); // phpcs:ignore WordPress.DB.PreparedSQL
			}
			$rows = array();
			foreach ( (array) $mine as $r ) {
				unset( $r['id'] );
				$rows[] = $r;
			}
			foreach ( isset( self::$buf[ $t ] ) ? self::$buf[ $t ] : array() as $r ) {
				$rows[] = $r;
			}
			unset( self::$buf[ $t ] );
			$order = array();
			foreach ( $rows as $i => $r ) {
				$order[ $i ] = $r['created_at'] . sprintf( '%07d', $i );
			}
			asort( $order );
			$out = array();
			$id  = $start;
			foreach ( array_keys( $order ) as $i ) {
				$r = $rows[ $i ];
				if ( 'events' === $t ) {
					$r = self::tidy_event( $r );
				}
				$out[] = array( 'id' => $id++ ) + $r;
			}
			self::insert_rows( wic_table( $t ), $out );
		}
	}

	/** Old notifications have been read; the last few days stay unread so badges show. */
	private static function tidy_event( $r ) {
		$ts = self::ts( $r['created_at'] );
		if ( empty( $r['sent_at'] ) ) {
			$r['sent_at'] = $r['created_at']; // Handled, so the real queue never sends it.
		}
		if ( empty( $r['send_result'] ) ) {
			$r['send_result'] = 'sent';
		}
		if ( empty( $r['read_at'] ) && $ts < self::$now - 3 * DAY_IN_SECONDS ) {
			$r['read_at'] = self::dt( min( self::$now - HOUR_IN_SECONDS, $ts + mt_rand( 10, 2880 ) * MINUTE_IN_SECONDS ) );
		}
		$r['send_email'] = 0;
		return $r;
	}

	/** Number certificates in the order they were issued, continuing the agency's sequence. */
	private static function final_certificates() {
		if ( empty( self::$buf['certificates'] ) ) {
			return;
		}
		$rows = self::$buf['certificates'];
		unset( self::$buf['certificates'] );
		usort(
			$rows,
			function ( $a, $b ) {
				return strcmp( $a['issued_at'] . $a['_k'], $b['issued_at'] . $b['_k'] );
			}
		);
		$seq    = (int) get_option( 'wic_cert_seq', 0 );
		$prefix = strtoupper( sanitize_key( wic_setting( 'cert_prefix' ) ) );
		$out    = array();
		foreach ( $rows as $r ) {
			++$seq;
			$id               = self::nid( 'certificates' );
			$r['cert_number'] = sprintf( '%s-%s-%05d', $prefix, gmdate( 'Y', self::ts( $r['issued_at'] ) ), $seq );
			self::audit( $r['user_id'], 'certificate_issue', 'certificate', $id, array( 'number' => $r['cert_number'] ), self::ts( $r['issued_at'] ) );
			if ( ! empty( $r['_revoke'] ) ) {
				$r['status'] = 'revoked';
				self::audit( $r['_revoke'][0], 'certificate_revoke', 'certificate', $id, array( 'reason' => $r['_revoke'][1] ), $r['_revoke'][2] );
			}
			unset( $r['_k'], $r['_revoke'] );
			$out[] = array( 'id' => $id ) + $r;
		}
		self::insert_rows( wic_table( 'certificates' ), $out );
		update_option( 'wic_cert_seq', $seq );
	}

	/* ------------------------------------------------------------------ */
	/* Posts                                                              */
	/* ------------------------------------------------------------------ */

	/** A published post, dated `days` ago when given. Meta goes through meta(). */
	private static function post( $type, $title, $content = '', $args = array() ) {
		if ( isset( $args['days'] ) ) {
			$gmt                   = self::dt( self::days_ago_ts( $args['days'] ) );
			$args['post_date_gmt'] = $gmt;
			$args['post_date']     = get_date_from_gmt( $gmt );
			unset( $args['days'] );
		}
		$id = wp_insert_post(
			array_merge(
				array(
					'post_type'    => $type,
					'post_status'  => 'publish',
					'post_title'   => $title,
					'post_content' => $content,
					'post_author'  => get_current_user_id(),
				),
				$args
			),
			true
		);
		if ( is_wp_error( $id ) || ! $id ) {
			return 0;
		}
		self::meta( $id, '_wic_demo', 1 );
		self::$s['posts'][] = (int) $id;
		return (int) $id;
	}

	/** Queue post meta; written in one go by flush_meta(). Values are stored as given (unslashed). */
	private static function meta( $post_id, $key, $value ) {
		if ( ! $post_id ) {
			return;
		}
		self::$pm[] = array(
			'post_id'    => (int) $post_id,
			'meta_key'   => $key, // phpcs:ignore WordPress.DB.SlowDBQuery
			'meta_value' => is_scalar( $value ) ? (string) $value : maybe_serialize( $value ), // phpcs:ignore WordPress.DB.SlowDBQuery
		);
	}

	private static function flush_meta() {
		global $wpdb;
		if ( ! self::$pm ) {
			return;
		}
		$ids = array_unique( wp_list_pluck( self::$pm, 'post_id' ) );
		self::insert_rows( $wpdb->postmeta, self::$pm );
		self::$pm = array();
		foreach ( $ids as $id ) {
			wp_cache_delete( $id, 'post_meta' );
		}
	}

	private static function term( $name, $tax ) {
		if ( ! taxonomy_exists( $tax ) ) {
			return 0;
		}
		$t = term_exists( $name, $tax );
		if ( ! $t ) {
			$t = wp_insert_term( $name, $tax );
			if ( is_wp_error( $t ) ) {
				return 0;
			}
			self::$s['terms'][] = array( (int) $t['term_id'], $tax );
		}
		return (int) ( is_array( $t ) ? $t['term_id'] : $t );
	}

	private static function doc_url( $file ) {
		return WIC_DEMO_URL . 'assets/docs/' . $file;
	}

	/* ------------------------------------------------------------------ */
	/* Agency settings                                                    */
	/* ------------------------------------------------------------------ */

	private static function agency() {
		$defaults = wic_agency_defaults();
		$opts     = (array) get_option( 'wic_agency', array() );
		$img      = get_theme_root_uri() . '/brushart-wic-theme/assets/img/';
		$deadline = self::$now + 32 * DAY_IN_SECONDS;
		$set      = array(
			'name'                 => 'BrushArt WIC Training',
			'logo_url'             => $img . 'brushart-logo-navy.svg',
			'logo_inverse_url'     => $img . 'brushart-logo-white.svg',
			'font_heading_stretch' => 115,
			'color_primary'        => '#112337',
			'color_accent'         => '#C22227',
			'color_ink'            => '#1D2430',
			'color_surface'        => '#ffffff',
			'cert_prefix'          => 'BA',
			'signatory_name'       => 'Denise Okafor',
			'signatory_title'      => 'State WIC Training Coordinator',
			'sender_name'          => 'BrushArt WIC Training',
			'announcement'         => sprintf( 'Annual civil rights training is due for every clinic team member by %s. If last year\'s certificate is running out, open My training and complete "Civil Rights and Nondiscrimination in WIC — Annual" before then.', wp_date( 'F j', $deadline ) ),
			'announce_from'        => gmdate( 'Y-m-d', self::$now - 4 * DAY_IN_SECONDS ),
			'announce_until'       => gmdate( 'Y-m-d', $deadline ),
			'content_languages'    => 'en:English, es:Español',
			'vendor_help_phone'    => '(503) 555-0148',
			'vendor_help_email'    => 'vendor-help@brushart-wic.test',
			'vendor_help_hours'    => 'Monday to Friday, 8:00am–5:00pm',
			'font_css_url'         => 'https://fonts.googleapis.com/css2?family=Archivo:wdth,wght@62..125,400..800&family=Inter:wght@400;500;600;700&display=swap',
			'font_heading'         => 'Archivo',
			'font_body'            => 'Inter',
			'lang_switcher'        => 1,
			'boost_enabled'        => 1,
		);
		foreach ( $set as $k => $v ) {
			// Only keys the platform knows about; the font keys arrive with the design work.
			if ( array_key_exists( $k, $defaults ) ) {
				$opts[ $k ] = $v;
			}
		}
		update_option( 'wic_agency', $opts );
	}

	/* ------------------------------------------------------------------ */
	/* Regions and clinics                                                */
	/* ------------------------------------------------------------------ */

	/** The three local agencies. Each has a local administrator who looks after its four clinics. */
	public static function regions() {
		return array(
			'nv' => array( 'North Valley', 'priya', array( 'c1', 'c2', 'c7', 'c8' ) ),
			'ce' => array( 'Central', 'hector', array( 'c3', 'c4', 'c9', 'c10' ) ),
			'co' => array( 'Coast', 'adaeze', array( 'c5', 'c6', 'c11', 'c12' ) ),
		);
	}

	private static function region_of( $clinic_key ) {
		foreach ( self::regions() as $k => $r ) {
			if ( in_array( $clinic_key, $r[2], true ) ) {
				return $k;
			}
		}
		return '';
	}

	private static function clinic_defs() {
		// key => name, code, street, town, ZIP, phone, e-mail name, hours.
		return array(
			'c1'  => array( 'Riverside Clinic', 'NV-RIV', '120 River Road', 'Marlow Springs', '97121', '(503) 555-0101', 'riverside', 'Mon–Fri 8:00–4:30' ),
			'c2'  => array( 'Maple Street Clinic', 'NV-MAP', '45 Maple Street, Suite 2', 'Marlow Springs', '97123', '(503) 555-0102', 'maplestreet', 'Mon–Thu 8:30–5:00' ),
			'c7'  => array( 'Cedar Bend Clinic', 'NV-CED', '2210 Cedar Bend Highway', 'Cedar Bend', '97138', '(503) 555-0107', 'cedarbend', 'Mon–Fri 8:00–4:30, first Sat 9:00–12:00' ),
			'c8'  => array( 'Alder Falls Clinic', 'NV-ALD', '18 Mill Street', 'Alder Falls', '97149', '(971) 555-0108', 'alderfalls', 'Tue–Fri 8:30–4:30' ),
			'c3'  => array( 'Northgate Clinic', 'CE-NOR', '9 Northgate Plaza, Suite 4', 'Harlow', '97352', '(541) 555-0103', 'northgate', 'Mon–Fri 9:00–5:00' ),
			'c4'  => array( 'Prairie View Clinic', 'CE-PRA', '300 Prairie Avenue', 'Fieldton', '97361', '(541) 555-0104', 'prairieview', 'Tue–Fri 8:00–4:00' ),
			'c9'  => array( 'Millbrook Clinic', 'CE-MIL', '77 Brook Lane', 'Millbrook', '97374', '(541) 555-0109', 'millbrook', 'Mon–Thu 8:00–5:00' ),
			'c10' => array( 'Harlow Crossing Clinic', 'CE-HAR', '1450 Crossing Parkway', 'Harlow', '97355', '(458) 555-0110', 'harlowcrossing', 'Mon–Fri 8:00–4:30' ),
			'c5'  => array( 'Lakeside Clinic', 'CO-LAK', '18 Shore Drive', 'Kestrel Bay', '97415', '(458) 555-0105', 'lakeside', 'Mon–Fri 8:00–5:00, Sat 9:00–12:00' ),
			'c6'  => array( 'Hillcrest Clinic', 'CO-HIL', '77 Summit Way', 'Larkspur', '97429', '(458) 555-0106', 'hillcrest', 'Mon, Wed, Fri 8:30–4:30' ),
			'c11' => array( 'Kestrel Bay Clinic', 'CO-KES', '610 Harbor Street', 'Kestrel Bay', '97416', '(541) 555-0111', 'kestrelbay', 'Mon–Fri 8:30–5:00' ),
			'c12' => array( 'Pine Hollow Clinic', 'CO-PIN', '32 Hollow Road', 'Pine Hollow', '97436', '(541) 555-0112', 'pinehollow', 'Tue, Thu 9:00–4:00' ),
		);
	}

	private static function clinics() {
		global $wpdb;
		if ( ! class_exists( 'WIC_Clinics' ) ) {
			return;
		}
		foreach ( self::clinic_defs() as $key => $d ) {
			$existing = WIC_Clinics::by_name( $d[0] );
			$id       = WIC_Clinics::ensure( $d[0] );
			if ( ! $id ) {
				continue;
			}
			$wpdb->update(
				wic_table( 'clinics' ),
				array(
					'code'    => $d[1],
					'address' => $d[2] . "\n" . $d[3] . ', OR ' . $d[4],
					'phone'   => $d[5],
					'email'   => $d[6] . '@brushart-wic.test',
					'hours'   => $d[7],
					'status'  => 'active',
				),
				array( 'id' => $id )
			);
			self::$s['clinics'][ $key ] = $id;
			if ( $existing ) {
				// Already there before the sample data: keep it on reset.
				unset( self::$s['clinics'][ $key ] );
				self::$s['clinics_kept'][ $key ] = $id;
			}
		}
		WIC_Clinics::flush();
	}

	/* ------------------------------------------------------------------ */
	/* Courses                                                            */
	/* ------------------------------------------------------------------ */

	/** When each course went live (days ago). Staff who joined earlier were assigned it then. */
	private static function course_live( $key ) {
		$live = array(
			'phone'             => 430,
			'safety'            => 430,
			'docs'              => 430,
			'dashboards'        => 430,
			'humility'          => 430,
			'wic_ewic'          => 410,
			'wic_food_packages' => 300,
			'wic_breastfeeding' => 300,
			'wic_vena'          => 200,
		);
		return isset( $live[ $key ] ) ? $live[ $key ] : self::LAUNCH + 12;
	}

	private static function courses() {
		$defs = array_merge( include WIC_DEMO_DIR . 'includes/courses.php', include WIC_DEMO_DIR . 'includes/courses-more.php' );
		// WIC-topic courses paraphrased from public sources (each lists its sources).
		if ( file_exists( WIC_DEMO_DIR . 'includes/courses-wic.php' ) ) {
			$defs = array_merge( $defs, include WIC_DEMO_DIR . 'includes/courses-wic.php' );
		}
		// Who each course is aimed at, by job role (set-up list).
		$jobs    = array(
			'wic_breastfeeding' => array( 'peer_counselor', 'nutritionist', 'cpa' ),
			'wic_vena'          => array( 'nutritionist', 'cpa' ),
			'wic_food_packages' => array( 'clerk', 'cpa', 'nutritionist' ),
			'wic_ewic'          => array( 'clerk', 'cpa' ),
			'dashboards'        => array( 'supervisor', 'administrator' ),
		);
		$explain = array();
		foreach ( $defs as $key => $c ) {
			$live = self::course_live( $key );
			$cid  = self::post( 'wic_course', $c['title'], '<p>' . esc_html( $c['excerpt'] ) . '</p>', array( 'post_excerpt' => $c['excerpt'], 'days' => $live ) );
			if ( ! $cid ) {
				continue;
			}
			self::$s['courses'][ $key ] = $cid;
			$meta                       = array(
				'_wic_required'        => $c['required'] ? '1' : '',
				'_wic_groups'          => $c['groups'],
				'_wic_due_days'        => (string) $c['due_days'],
				'_wic_pass_mark'       => '80',
				'_wic_nav_mode'        => 'free',
				'_wic_credit_type'     => $c['credit'][0],
				'_wic_credit_hours'    => (string) $c['credit'][1],
				'_wic_validity_months' => (string) $c['validity'],
				'_wic_owner'           => 'State WIC Training Unit',
				'_wic_version'         => 1,
				'_wic_agency_id'       => 0,
			);
			if ( ! empty( $c['credits'] ) ) {
				$meta['_wic_credits'] = wp_json_encode( $c['credits'] );
			}
			if ( ! empty( $c['vendor'] ) ) {
				$meta['_wic_vendor_course'] = '1';
				$meta['_wic_validity_mode'] = 'calendar_year';
			}
			if ( isset( $jobs[ $key ] ) ) {
				$meta['_wic_job_roles'] = $jobs[ $key ];
			}
			foreach ( $meta as $k => $v ) {
				self::meta( $cid, $k, $v );
			}

			$info  = array(
				'key'      => $key,
				'title'    => $c['title'],
				'slides'   => array(),
				'mod'      => array(),
				'qs'       => array(),
				'assess'   => array(),
				'seconds'  => 0,
				'hours'    => (float) $c['credit'][1],
				'credit'   => $c['credit'][0],
				'validity' => (int) $c['validity'],
				'vendor'   => ! empty( $c['vendor'] ),
				'due_days' => (int) $c['due_days'],
				'pass'     => 80,
				'live'     => $live,
			);
			$order = 0;
			foreach ( $c['modules'] as $m ) {
				$order += 10;
				$mid    = self::post( 'wic_module', $m['title'], '', array( 'post_parent' => $cid, 'menu_order' => $order, 'days' => $live ) );
				self::meta( $mid, '_wic_assessment', empty( $m['assessment'] ) ? '' : '1' );
				self::meta( $mid, '_wic_pass_mark', '' );
				if ( ! empty( $m['assessment'] ) ) {
					$info['assess'][ $mid ] = 80;
				}
				$so = 0;
				foreach ( $m['slides'] as $sl ) {
					$so  += 10;
					$html = isset( $sl['html'] ) ? $sl['html'] : '';
					$sid  = self::post( 'wic_slide', $sl['title'], $html, array( 'post_parent' => $mid, 'menu_order' => $so, 'days' => $live ) );
					if ( ! $sid ) {
						continue;
					}
					self::$s['slides'][ $sl['key'] ] = $sid;
					$script                          = isset( $sl['script'] ) ? $sl['script'] : '';
					$layout                          = $sl['layout'];
					if ( ! empty( $sl['image'] ) && file_exists( WIC_DEMO_DIR . 'assets/img/' . $sl['image'] ) ) {
						// Illustrations ship with this plugin; the alt text is a real description, never a filename.
						self::meta( $sid, '_wic_image_url', WIC_DEMO_URL . 'assets/img/' . $sl['image'] );
						self::meta( $sid, '_wic_image_alt', isset( $sl['alt'] ) ? $sl['alt'] : '' );
						if ( 'text' === $layout ) {
							$layout = 'image';
						}
					}
					$secs = isset( $sl['seconds'] ) ? (int) $sl['seconds'] : 30;
					self::meta( $sid, '_wic_layout', $layout );
					self::meta( $sid, '_wic_script', $script );
					self::meta( $sid, '_wic_seconds', (string) $secs );
					if ( ! empty( $sl['layers'] ) ) {
						self::meta( $sid, '_wic_layers', wp_json_encode( $sl['layers'] ) );
					}
					$info['slides'][]    = $sid;
					$info['mod'][ $sid ] = $mid;
					$info['seconds']    += $secs > 0 ? $secs : 45;
					if ( ! empty( $sl['q'] ) ) {
						$q = $sl['q'];
						if ( ! empty( $q['explain'] ) ) {
							$explain[] = array( $sid, $q, $q['explain'] );
						} else {
							self::meta( $sid, '_wic_question', wp_json_encode( $q ) );
						}
						if ( 'question' === $layout ) {
							$q['points']   = isset( $q['points'] ) ? (int) $q['points'] : 10;
							$q['attempts'] = isset( $q['attempts'] ) ? max( 1, (int) $q['attempts'] ) : 2;
							if ( 'tf' === $q['type'] && empty( $q['options'] ) ) {
								$q['options'] = array( array( 'correct' => ! empty( $q['answer'] ) ), array( 'correct' => empty( $q['answer'] ) ) );
							}
							$info['qs'][ $sid ] = $q;
						}
					}
					if ( ! empty( $sl['hard'] ) ) {
						self::$hard[ $sid ] = true;
					}
					// Mark the source wording so the needs-review flag only trips on real edits.
					self::meta( $sid, '_wic_src_hash', md5( $sl['title'] . "\n" . $html . "\n" . $script ) );
					if ( ! empty( $sl['es'] ) ) {
						$es = $sl['es'];
						self::meta(
							$sid,
							'_wic_i18n',
							wp_json_encode(
								array(
									'es' => array(
										'title'        => $es['title'],
										'html'         => $es['html'],
										'script'       => $es['script'],
										'audio'        => '',
										'vtt'          => '',
										'alt_audio'    => '',
										'question'     => '',
										// One translation is left flagged so the needs-review column has something to show.
										'needs_review' => empty( $es['review'] ) ? '' : self::ago( 3 ),
										'reviewed_at'  => empty( $es['review'] ) ? self::ago( 20 ) : '',
									),
								)
							)
						);
					}
				}
			}
			// Assessment modules only count when they hold questions.
			$q_mods = array_map( 'intval', array_intersect_key( $info['mod'], $info['qs'] ) );
			foreach ( array_keys( $info['assess'] ) as $mid ) {
				if ( ! in_array( (int) $mid, $q_mods, true ) ) {
					unset( $info['assess'][ $mid ] );
				}
			}
			self::$ci[ $cid ] = $info;
		}
		// "Review this slide" links, now that every slide has an ID.
		foreach ( $explain as $e ) {
			list( $sid, $q, $key ) = $e;
			unset( $q['explain'] );
			if ( isset( self::$s['slides'][ $key ] ) ) {
				$q['explain_slide'] = self::$s['slides'][ $key ];
			}
			self::meta( $sid, '_wic_question', wp_json_encode( $q ) );
		}
		self::flush_meta();
		if ( method_exists( 'WIC_Content', 'flush_tree_cache' ) ) {
			WIC_Content::flush_tree_cache();
		}
	}

	/* ------------------------------------------------------------------ */
	/* People                                                             */
	/* ------------------------------------------------------------------ */

	/** Short, stable e-mail and sign-in name: first.last, accents and punctuation removed. */
	private static function local_part( $first, $last ) {
		static $used = array();
		$base = strtolower( remove_accents( $first . '.' . $last ) );
		$base = preg_replace( '/[^a-z.]/', '', $base );
		$name = $base;
		$n    = 2;
		while ( isset( $used[ $name ] ) || username_exists( $name ) ) {
			$name = $base . $n++;
		}
		$used[ $name ] = true;
		return $name;
	}

	/**
	 * Queue one person: the user row and all their meta.
	 *
	 * @param array $a clinic, reports_to, group, job, reg (days ago), status, staff_no, meta.
	 */
	private static function person( $key, $first, $last, $role, $a = array() ) {
		global $wpdb;
		static $next_id = 0;
		if ( ! $next_id ) {
			// Never reuse an ID a removed sample person had, so no stray row can attach to someone new.
			$next_id = max( (int) $wpdb->get_var( "SELECT MAX(ID) FROM {$wpdb->users}" ) + 1, (int) get_option( 'wic_demo_next_user', 0 ) );
		}
		if ( ! get_role( $role ) ) {
			$role = 'wic_learner';
		}
		$id     = $next_id++;
		$local  = self::local_part( $first, $last );
		$name   = $first . ' ' . $last;
		$reg    = isset( $a['reg'] ) ? $a['reg'] : mt_rand( 60, 400 );
		$reg_ts = $reg >= self::LAUNCH ? self::$now - $reg * DAY_IN_SECONDS + mt_rand( 1, 6 ) * HOUR_IN_SECONDS : self::days_ago_ts( $reg );
		$status = isset( $a['status'] ) ? $a['status'] : 'active';
		$clinic = isset( $a['clinic'] ) ? $a['clinic'] : '';
		$cl_id  = $clinic ? self::clinic_id( $clinic ) : 0;
		$group  = isset( $a['group'] ) ? $a['group'] : 'staff';
		$sup    = ! empty( $a['reports_to'] ) ? self::uid( $a['reports_to'] ) : 0;
		$defs   = self::clinic_defs();

		self::$buf['_users'][] = array(
			'ID'                  => $id,
			'user_login'          => $local,
			// Unusable on purpose: no password matches it. Sample people are reached through "View as" only.
			'user_pass'           => '*' . wp_generate_password( 43, false, false ),
			'user_nicename'       => sanitize_title( $local ),
			'user_email'          => $local . '@brushart-wic.test',
			'user_url'            => '',
			'user_registered'     => self::dt( $reg_ts ),
			'user_activation_key' => '',
			'user_status'         => 0,
			'display_name'        => $name,
		);
		$prefix = $wpdb->get_blog_prefix();
		$meta   = array(
			$prefix . 'capabilities' => serialize( array( $role => true ) ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
			$prefix . 'user_level'   => 0,
			'nickname'               => $local,
			'first_name'             => $first,
			'last_name'              => $last,
			'wic_demo'               => 1,
			'wic_status'             => $status,
			'wic_group'              => $group,
			'wic_agency_id'          => 0,
		);
		if ( ! empty( $a['staff_no'] ) ) {
			$meta['wic_staff_number'] = $a['staff_no'];
		}
		if ( $cl_id ) {
			$meta['wic_clinic_id'] = $cl_id;
			$meta['wic_clinic']    = $defs[ $clinic ][0];
		}
		if ( $sup ) {
			$meta['wic_reports_to'] = $sup;
		}
		if ( ! empty( $a['job'] ) ) {
			$meta['wic_job_role'] = $a['job'];
		}
		$approved = 0;
		if ( in_array( $status, array( 'active', 'deactivated' ), true ) ) {
			$approved                = $reg >= self::LAUNCH ? $reg_ts : min( self::$now - HOUR_IN_SECONDS, $reg_ts + mt_rand( 3, 40 ) * HOUR_IN_SECONDS );
			$meta['wic_approved_at'] = self::dt( $approved );
		}
		if ( ! empty( $a['meta'] ) ) {
			$meta = array_merge( $meta, $a['meta'] );
		}
		foreach ( $meta as $k => $v ) {
			self::$buf['_usermeta'][] = array(
				'user_id'    => $id,
				'meta_key'   => $k, // phpcs:ignore WordPress.DB.SlowDBQuery
				'meta_value' => is_scalar( $v ) ? (string) $v : maybe_serialize( $v ), // phpcs:ignore WordPress.DB.SlowDBQuery
			);
		}
		self::$s['users'][ $key ] = $id;
		self::$u[ $id ]           = array(
			'key'      => $key,
			'name'     => $name,
			'email'    => $local . '@brushart-wic.test',
			'reg'      => $reg_ts,
			'approved' => $approved,
			'role'     => $role,
			'group'    => $group,
			'job'      => isset( $a['job'] ) ? $a['job'] : '',
			'clinic'   => $clinic,
			'sup'      => $sup,
			'status'   => $status,
		);
		return $id;
	}

	/** Change or add a queued usermeta value (people are written in one batch at the end of people()). */
	private static function set_umeta( $uid, $key, $value ) {
		foreach ( self::$buf['_usermeta'] as $i => $m ) {
			if ( (int) $m['user_id'] === (int) $uid && $m['meta_key'] === $key ) {
				self::$buf['_usermeta'][ $i ]['meta_value'] = (string) $value;
				return;
			}
		}
		self::$buf['_usermeta'][] = array( 'user_id' => (int) $uid, 'meta_key' => $key, 'meta_value' => (string) $value ); // phpcs:ignore WordPress.DB.SlowDBQuery
	}

	private static function people() {
		global $wpdb;
		$L = self::LAUNCH;
		$n = 1001;
		self::$buf['_users']    = array();
		self::$buf['_usermeta'] = array();

		// State office and content authors.
		$lead = array(
			'denise' => array( 'Denise', 'Okafor', 'wic_admin', 'administrator', '', $L + 10 ),
			'morgan' => array( 'Morgan', 'Reyes', 'wic_admin', 'administrator', 'denise', $L + 8 ),
			'ahmed'  => array( 'Ahmed', 'Qureshi', 'wic_admin', 'administrator', 'denise', 410 ),
			'jordan' => array( 'Jordan', 'Ellis', 'wic_author', '', 'denise', $L + 6 ),
			'lucia'  => array( 'Lucía', 'Márquez', 'wic_author', '', 'jordan', 380 ),
		);
		foreach ( $lead as $k => $p ) {
			self::person( $k, $p[0], $p[1], $p[2], array( 'job' => $p[3], 'reports_to' => $p[4], 'reg' => $p[5], 'staff_no' => 'E' . ( $n++ ) ) );
		}
		// Local agencies: one local administrator per region, looking after its four clinics.
		$local_role = get_role( 'wic_local_admin' ) ? 'wic_local_admin' : 'wic_supervisor';
		$locals     = array(
			'priya'  => array( 'Priya', 'Natarajan', 'c1', $L + 2 ),
			'hector' => array( 'Héctor', 'Villanueva', 'c3', $L + 2 ),
			'adaeze' => array( 'Adaeze', 'Nwosu', 'c5', 470 ),
		);
		foreach ( self::regions() as $r ) {
			$p       = $locals[ $r[1] ];
			$clinics = array_values( array_filter( array_map( array( __CLASS__, 'clinic_id' ), $r[2] ) ) );
			self::person( $r[1], $p[0], $p[1], $local_role, array( 'job' => 'administrator', 'clinic' => $p[2], 'reports_to' => 'morgan', 'reg' => $p[3], 'staff_no' => 'E' . ( $n++ ), 'meta' => array( 'wic_admin_clinics' => $clinics ) ) );
		}
		// One supervisor per clinic.
		$sups   = array(
			'dana'    => array( 'Dana', 'Whitfield', 'c1', $L ),
			'luis'    => array( 'Luis', 'Ortega', 'c2', $L ),
			'farah'   => array( 'Farah', 'Siddiqui', 'c7', $L ),
			'brian'   => array( 'Brian', 'Kowalczyk', 'c8', 300 ),
			'grace'   => array( 'Grace', 'Kim', 'c3', $L ),
			'wendell' => array( 'Wendell', 'Price', 'c4', $L ),
			'monique' => array( 'Monique', 'Baptiste', 'c9', $L ),
			'samir'   => array( 'Samir', 'Haddad', 'c10', 390 ),
			'tom'     => array( 'Tom', 'Becker', 'c5', $L ),
			'leilani' => array( 'Leilani', 'Kahale', 'c6', $L ),
			'colleen' => array( 'Colleen', 'Byrne', 'c11', 180 ),
			'tuan'    => array( 'Tuan', 'Pham', 'c12', 38 ),
		);
		$sup_of = array();
		$reg_of = self::regions();
		foreach ( $sups as $k => $s ) {
			$sup_of[ $s[2] ] = $k;
			self::person( $k, $s[0], $s[1], 'wic_supervisor', array( 'job' => 'supervisor', 'clinic' => $s[2], 'reports_to' => $reg_of[ self::region_of( $s[2] ) ][1], 'reg' => $s[3], 'staff_no' => 'E' . ( $n++ ) ) );
		}

		// The named staff whose stories the personas tell: first, last, clinic, job role, days since joining.
		$staff = array(
			'sam'    => array( 'Sam', 'Rivera', 'c1', 'clerk', 240 ),
			'maria'  => array( 'Maria', 'Lopez', 'c1', 'nutritionist', $L ),
			'hannah' => array( 'Hannah', 'Schultz', 'c1', 'cpa', 210 ),
			'aisha'  => array( 'Aisha', 'Bello', 'c1', 'peer_counselor', 6 ),
			'kevin'  => array( 'Kevin', 'Osei', 'c1', 'intern', 90 ),
			'jamal'  => array( 'Jamal', 'Wright', 'c2', 'clerk', $L ),
			'olivia' => array( 'Olivia', 'Chen', 'c2', 'nutritionist', 190 ),
			'rosa'   => array( 'Rosa', 'Martinez', 'c2', 'intern', 70 ),
			'ben'    => array( 'Ben', 'Carter', 'c2', 'clerk', 9 ),
			'tyler'  => array( 'Tyler', 'Jensen', 'c3', 'cpa', 260 ),
			'nadia'  => array( 'Nadia', 'Rahman', 'c3', 'nutritionist', 150 ),
			'emily'  => array( 'Emily', 'Novak', 'c3', 'intern', 60 ),
			'chloe'  => array( 'Chloe', 'Nguyen', 'c3', 'cpa', 4 ),
			'marcus' => array( 'Marcus', 'Hill', 'c4', 'clerk', $L ),
			'lily'   => array( 'Lily', 'Anderson', 'c4', 'peer_counselor', 170 ),
			'diego'  => array( 'Diego', 'Fernandez', 'c4', 'cpa', 120 ),
			'sarah'  => array( 'Sarah', "O'Connell", 'c5', 'nutritionist', $L ),
			'andre'  => array( 'Andre', 'Thompson', 'c5', 'clerk', 230 ),
			'megan'  => array( 'Megan', 'Walsh', 'c5', 'intern', 45 ),
			'ruth'   => array( 'Ruth', 'Yazzie', 'c6', 'peer_counselor', $L ),
			'noah'   => array( 'Noah', 'Fischer', 'c6', 'clerk', 200 ),
			'kim'    => array( 'Kim', 'Tran', 'c6', 'nutritionist', $L ),
			'gary'   => array( 'Gary', 'Olsen', 'c4', 'clerk', $L ),
		);

		// Everyone else, spread over the twelve clinics.
		$names = array(
			'Abigail Duarte', 'Aiden Mercer', 'Alejandra Ruiz', 'Amara Eze', 'Ana Castillo', 'Anita Desai', 'Bethany Lindqvist', 'Brandon Hale',
			'Camila Herrera', 'Carmen Delgado', 'Cheyenne Begay', 'Daniel Sato', 'Darnell Jackson', 'Deepa Raman', 'Destiny Coleman', 'Elena Petrova',
			'Elif Demir', 'Emeka Chukwu', 'Erin McAllister', 'Esperanza Morales', 'Fatou Diallo', 'Gabriel Santos', 'Gloria Espinoza', 'Hana Yoshida',
			'Imani Wallace', 'Isabel Quintero', 'Jacqueline Moreau', 'Jasmine Patel', 'Javier Montoya', 'Jenna Albright', 'Joanna Wisniewski', 'Jorge Salazar',
			'Julia Bergstrom', 'Kaitlyn Moore', 'Kenji Watanabe', 'Keisha Robinson', 'Lakshmi Iyer', 'Laura Gomez', 'Lena Hoffmann', 'Linh Vu',
			'Lorena Cabrera', 'Mai Xiong', 'Mariam Aziz', 'Marisol Vega', 'Maya Goldberg', 'Mei Zhou', 'Michelle Dubois', 'Miguel Arroyo',
			'Nia Freeman', 'Nora Kelleher', 'Omar Farouk', 'Paola Rinaldi', 'Rachel Stein', 'Rebecca Holt', 'Renee Tsosie', 'Rukhsana Begum',
			'Sadia Karim', 'Sandra Oyelaran', 'Selena Ibarra', 'Shanice Harper', 'Sofia Andersson', 'Soo-jin Han', 'Stephanie Novotny', 'Tamara Greene',
			'Teresa Villalobos', 'Thandiwe Mokoena', 'Valeria Pineda', 'Vanessa Lau', 'Veronica Salinas', 'Whitney Carlson', 'Xiomara Fuentes', 'Yasmin Ali',
			'Yolanda Pierce', 'Zainab Mahmoud',
		);
		// Extra people per clinic, so every clinic has a team of seven to nine.
		$slots = array( 'c1' => 3, 'c2' => 4, 'c3' => 4, 'c4' => 4, 'c5' => 5, 'c6' => 5, 'c7' => 8, 'c8' => 8, 'c9' => 8, 'c10' => 8, 'c11' => 8, 'c12' => 8 );
		$jobs  = array( 'nutritionist', 'clerk', 'cpa', 'peer_counselor', 'clerk', 'nutritionist', 'cpa', 'intern', 'peer_counselor', 'nutritionist', 'clerk', 'cpa' );
		$i     = 0;
		foreach ( $slots as $clinic => $count ) {
			for ( $j = 0; $j < $count && isset( $names[ $i ] ); $j++ ) {
				$nm = explode( ' ', $names[ $i ], 2 );
				$staff[ 'p' . ( $i + 1 ) ] = array( $nm[0], $nm[1], $clinic, $jobs[ $i % count( $jobs ) ], mt_rand( 1, 100 ) <= 55 ? $L : mt_rand( 14, 500 ) );
				++$i;
			}
		}
		// Staff numbers follow joining order, as an HR system would issue them.
		uasort(
			$staff,
			function ( $a, $b ) {
				return $b[4] - $a[4];
			}
		);
		$n = 2001;
		foreach ( $staff as $k => $p ) {
			self::person( $k, $p[0], $p[1], 'wic_learner', array( 'clinic' => $p[2], 'reports_to' => $sup_of[ $p[2] ], 'group' => 'intern' === $p[3] ? 'intern' : 'staff', 'job' => $p[3], 'reg' => $p[4], 'staff_no' => 'E' . ( $n++ ) ) );
		}

		// People who have left: account closed with a leaving date, records kept.
		self::$s['left'] = array();
		foreach ( array( 'gary' => 150, 'p9' => 60, 'p33' => 205, 'p58' => 31 ) as $k => $days ) {
			$uid = self::uid( $k );
			if ( ! $uid || self::$u[ $uid ]['reg'] > self::$now - ( $days + 90 ) * DAY_IN_SECONDS ) {
				continue;
			}
			$on                        = self::days_ago_ts( $days );
			self::$u[ $uid ]['status'] = 'deactivated';
			self::$u[ $uid ]['left']   = $on;
			self::set_umeta( $uid, 'wic_status', 'deactivated' );
			self::set_umeta( $uid, 'wic_deactivate_on', gmdate( 'Y-m-d', $on ) );
			self::audit( 0, 'user_status', 'user', $uid, array( 'from' => 'active', 'to' => 'deactivated' ), strtotime( gmdate( 'Y-m-d', $on ) . ' 06:05:00 UTC' ) );
			self::$s['left'][] = $k;
		}
		// Someone whose leaving date is already booked.
		if ( self::uid( 'p21' ) ) {
			self::set_umeta( self::uid( 'p21' ), 'wic_deactivate_on', gmdate( 'Y-m-d', self::$now + 12 * DAY_IN_SECONDS ) );
		}

		// Registrations: three waiting for approval, one turned down.
		self::person( 'evan', 'Evan', 'Brooks', 'wic_learner', array( 'status' => 'pending', 'clinic' => 'c1', 'reports_to' => 'dana', 'job' => 'clerk', 'reg' => 2 ) );
		self::person( 'fatima', 'Fatima', 'Hassan', 'wic_learner', array( 'status' => 'pending', 'clinic' => 'c5', 'reports_to' => 'tom', 'job' => 'nutritionist', 'reg' => 7 ) );
		self::person( 'jade', 'Jade', 'Morrison', 'wic_learner', array( 'status' => 'pending', 'clinic' => 'c9', 'reports_to' => 'monique', 'job' => 'peer_counselor', 'reg' => 1 ) );
		self::person( 'derek', 'Derek', 'Lyle', 'wic_learner', array( 'status' => 'rejected', 'clinic' => 'c10', 'reports_to' => 'samir', 'reg' => 23 ) );

		// A named mentor for everyone in their first six weeks.
		$mentors = array( 'aisha' => 'maria', 'ben' => 'jamal', 'chloe' => 'tyler' );
		foreach ( self::$u as $uid => $u ) {
			if ( isset( $mentors[ $u['key'] ] ) ) {
				self::set_umeta( $uid, 'wic_mentor', self::uid( $mentors[ $u['key'] ] ) );
				continue;
			}
			if ( 'wic_learner' !== $u['role'] || 'active' !== $u['status'] || $u['reg'] < self::$now - 42 * DAY_IN_SECONDS ) {
				continue;
			}
			foreach ( self::$u as $mid => $m ) {
				if ( $m['clinic'] === $u['clinic'] && 'wic_learner' === $m['role'] && 'staff' === $m['group'] && 'active' === $m['status'] && $m['reg'] < self::$now - 365 * DAY_IN_SECONDS ) {
					self::set_umeta( $uid, 'wic_mentor', $mid );
					break;
				}
			}
		}

		// Vendor stores: five approved, two applications waiting.
		if ( get_role( 'wic_vendor' ) ) {
			$vendors = array(
				'alex'    => array( 'Alex', 'Dunn', 'Corner Market', 'V-10214', '12 Corner Street, Marlow Springs, OR 97121', '(503) 555-0161', 'active', 150 ),
				'pat'     => array( 'Pat', 'Kowalski', 'Valley Grocery', 'V-10387', '400 Valley Road, Fieldton, OR 97361', '(541) 555-0162', 'active', 480 ),
				'nikhil'  => array( 'Nikhil', 'Rao', 'Harbor Fresh Market', 'V-10398', '221 Harbor Street, Kestrel Bay, OR 97415', '(458) 555-0163', 'active', 520 ),
				'dolores' => array( 'Dolores', 'Whitcomb', 'Pine Hollow General Store', 'V-10411', '5 Depot Road, Pine Hollow, OR 97436', '(541) 555-0164', 'active', 505 ),
				'evelyn'  => array( 'Evelyn', 'Chu', 'Millbrook Family Foods', 'V-10433', '140 Main Street, Millbrook, OR 97374', '(541) 555-0165', 'active', 330 ),
				'chris'   => array( 'Chris', 'Obi', 'Sunrise Foods', 'V-10452', '5 Sunrise Boulevard, Kestrel Bay, OR 97416', '(458) 555-0166', 'pending', 3 ),
				'lee'     => array( 'Lee', 'Park', 'Main Street Grocery', 'V-10466', '88 Main Street, Larkspur, OR 97429', '(458) 555-0167', 'pending', 8 ),
			);
			foreach ( $vendors as $k => $v ) {
				self::person(
					$k,
					$v[0],
					$v[1],
					'wic_vendor',
					array(
						'status' => $v[6],
						'reg'    => $v[7],
						'group'  => 'staff',
						'job'    => 'vendor',
						'meta'   => array(
							'wic_vendor_store'   => $v[2],
							'wic_vendor_number'  => $v[3],
							'wic_vendor_address' => $v[4],
							'wic_vendor_phone'   => $v[5],
						),
					)
				);
			}
		}

		// Write every person in a handful of statements; after this the platform can read them.
		update_option( 'wic_demo_next_user', max( array_keys( self::$u ) ) + 1, false );
		self::insert_rows( $wpdb->users, self::$buf['_users'] );
		self::insert_rows( $wpdb->usermeta, self::$buf['_usermeta'] );
		unset( self::$buf['_users'], self::$buf['_usermeta'] );
		foreach ( array_keys( self::$u ) as $uid ) {
			clean_user_cache( $uid );
		}
		// Courses were written by the content authors.
		if ( self::uid( 'jordan' ) && self::$s['posts'] ) {
			$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->posts} SET post_author = %d WHERE ID IN (" . implode( ',', array_map( 'intval', self::$s['posts'] ) ) . ')', self::uid( 'jordan' ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL
			foreach ( self::$s['posts'] as $pid ) {
				clean_post_cache( $pid );
			}
		}

		// The audit trail of how everyone arrived: an import at launch, then registrations and approvals.
		$morgan = self::uid( 'morgan' );
		$import = 0;
		foreach ( self::$u as $uid => $u ) {
			if ( $u['reg'] <= self::$now - self::LAUNCH * DAY_IN_SECONDS + DAY_IN_SECONDS ) {
				++$import;
				continue;
			}
			if ( 'wic_vendor' === $u['role'] ) {
				self::audit( $uid, 'vendor_apply', 'user', $uid, array(), $u['reg'] );
				if ( $u['approved'] ) {
					self::audit( self::uid( 'ahmed' ), 'vendor_approve', 'user', $uid, array(), $u['approved'] );
				}
				continue;
			}
			self::audit( $uid, 'register', 'user', $uid, array( 'supervisor' => $u['sup'], 'choice' => $u['sup'] ? 'named' : 'unsure' ), $u['reg'] );
			if ( $u['approved'] ) {
				$by = $u['sup'] ? $u['sup'] : $morgan;
				self::audit( $by, 'approve', 'user', $uid, array( 'group' => $u['group'] ), $u['approved'] );
				if ( $u['job'] ) {
					self::audit( $by, 'user_job_role', 'user', $uid, array( 'from' => '', 'to' => $u['job'], 'via' => 'approval' ), $u['approved'] + 30 );
				}
				self::event( $uid, 'welcome', 0, __( 'Welcome. Your required training is listed under My training.', 'wic-tp' ), $u['approved'] + 60 );
			} elseif ( 'rejected' === $u['status'] ) {
				self::audit( $u['sup'], 'reject', 'user', $uid, array(), $u['reg'] + 2 * DAY_IN_SECONDS );
			} elseif ( 'pending' === $u['status'] && $u['sup'] ) {
				self::event( $u['sup'], 'approval_waiting', $uid, sprintf( '%s is waiting for you to approve their registration.', $u['name'] ), $u['reg'] + 600 );
			}
		}
		$launch = self::$now - self::LAUNCH * DAY_IN_SECONDS + 7 * HOUR_IN_SECONDS;
		self::audit( $morgan, 'agency_settings', 'settings', 0, array( 'keys' => array( 'name', 'logo_url', 'cert_prefix', 'signatory_name' ) ), $launch - 2 * DAY_IN_SECONDS );
		self::audit( $morgan, 'staff_import', 'import', 0, array( 'created' => $import, 'updated' => 0, 'skipped' => 0 ), $launch );
		// Registrations waiting longer than the escalation limit reach the administrators.
		$esc = max( 1, (int) wic_setting( 'escalation_days' ) );
		foreach ( self::$u as $uid => $u ) {
			if ( 'pending' === $u['status'] && 'wic_learner' === $u['role'] && $u['reg'] < self::$now - $esc * DAY_IN_SECONDS ) {
				foreach ( array( 'denise', 'morgan', 'ahmed' ) as $ak ) {
					self::event( self::uid( $ak ), 'escalation', $uid, sprintf( __( '%1$s has waited more than %2$d days for approval by %3$s.', 'wic-tp' ), $u['name'], $esc, self::name( $u['sup'] ) ), $u['reg'] + ( $esc + 1 ) * DAY_IN_SECONDS );
				}
			}
		}

		self::$s['personas'] = array_filter(
			array(
				'state_admin' => self::uid( 'morgan' ),
				'local_admin' => self::uid( 'priya' ),
				'supervisor'  => self::uid( 'dana' ),
				'staff'       => self::uid( 'sam' ),
				'new_starter' => self::uid( 'aisha' ),
				'author'      => self::uid( 'jordan' ),
				'vendor'      => self::uid( 'alex' ),
			)
		);

		// The presenter's own account takes part in the history too.
		$runner = (int) self::$s['runner'];
		if ( $runner && ! isset( self::$u[ $runner ] ) ) {
			$ru                 = get_userdata( $runner );
			self::$u[ $runner ] = array(
				'key'      => '__runner',
				'name'     => $ru ? $ru->display_name : 'Administrator',
				'email'    => $ru ? $ru->user_email : '',
				'reg'      => self::$now - 250 * DAY_IN_SECONDS,
				'approved' => self::$now - 250 * DAY_IN_SECONDS,
				'role'     => 'administrator',
				'group'    => 'staff',
				'job'      => '',
				'clinic'   => '',
				'sup'      => 0,
				'status'   => 'active',
			);
		}
	}

	/* ------------------------------------------------------------------ */
	/* Training records                                                   */
	/* ------------------------------------------------------------------ */

	private static function correct_answer( $q ) {
		switch ( $q['type'] ) {
			case 'mc':
			case 'tf':
				foreach ( $q['options'] as $i => $o ) {
					if ( ! empty( $o['correct'] ) ) {
						return $i;
					}
				}
				return 0;
			case 'mr':
				$a = array();
				foreach ( $q['options'] as $i => $o ) {
					if ( ! empty( $o['correct'] ) ) {
						$a[] = $i;
					}
				}
				return $a;
			case 'sort':
				return array_map( 'intval', wp_list_pluck( $q['items'], 'category' ) );
			case 'match':
				return array_keys( $q['pairs'] );
		}
		return 0;
	}

	private static function wrong_answer( $q ) {
		switch ( $q['type'] ) {
			case 'mc':
			case 'tf':
				foreach ( $q['options'] as $i => $o ) {
					if ( empty( $o['correct'] ) ) {
						return $i;
					}
				}
				return 0;
			case 'mr':
				foreach ( $q['options'] as $i => $o ) {
					if ( empty( $o['correct'] ) ) {
						return array( $i );
					}
				}
				return array();
			case 'sort':
				$a    = self::correct_answer( $q );
				$a[0] = $a[0] ? 0 : 1;
				return $a;
			case 'match':
				$a = self::correct_answer( $q );
				if ( count( $a ) > 1 ) {
					$t    = $a[0];
					$a[0] = $a[1];
					$a[1] = $t;
				}
				return $a;
		}
		return 0;
	}

	/** Score as the platform computes it: assessment modules if the course has any, otherwise all questions. */
	private static function score_of( $ci, $plan ) {
		$got  = 0;
		$max  = 0;
		$mods = array();
		foreach ( $ci['qs'] as $sid => $q ) {
			if ( $ci['assess'] && ! isset( $ci['assess'][ $ci['mod'][ $sid ] ] ) ) {
				continue;
			}
			$ok   = isset( $plan[ $sid ] ) && end( $plan[ $sid ] );
			$max += $q['points'];
			$got += $ok ? $q['points'] : 0;
			$m    = $ci['mod'][ $sid ];
			if ( ! isset( $mods[ $m ] ) ) {
				$mods[ $m ] = array( 0, 0 );
			}
			$mods[ $m ][0] += $ok ? $q['points'] : 0;
			$mods[ $m ][1] += $q['points'];
		}
		$score  = $max ? (int) round( $got / $max * 100 ) : 100;
		$passed = $score >= $ci['pass'];
		foreach ( $mods as $m => $gm ) {
			if ( isset( $ci['assess'][ $m ] ) && $gm[1] && $gm[0] / $gm[1] * 100 < $ci['pass'] ) {
				$passed = false;
			}
		}
		return array( $score, $passed );
	}

	/**
	 * Answers for the first $upto slides of one run: sometimes wrong first, with retries where
	 * the question allows them. 'pass' makes sure the run passes, 'fail' makes the check fail.
	 */
	private static function answers( $uid, $cid, $run, $upto, $a_ts, $b_ts, $mode ) {
		$ci   = self::$ci[ $cid ];
		$plan = array();
		foreach ( array_slice( $ci['slides'], 0, $upto ) as $sid ) {
			if ( ! isset( $ci['qs'][ $sid ] ) ) {
				continue;
			}
			$max = $ci['qs'][ $sid ]['attempts'];
			if ( 'fail' === $mode && ( ! $ci['assess'] || isset( $ci['assess'][ $ci['mod'][ $sid ] ] ) ) && mt_rand( 1, 100 ) <= 70 ) {
				$plan[ $sid ] = array_fill( 0, $max, false );
				continue;
			}
			$wrong = mt_rand( 1, 100 ) <= ( isset( self::$hard[ $sid ] ) ? 55 : 12 );
			if ( ! $wrong ) {
				$plan[ $sid ] = array( true );
			} elseif ( $max >= 2 ) {
				$plan[ $sid ] = array( false, true );
			} else {
				$plan[ $sid ] = array( false );
			}
		}
		list( $score, $passed ) = self::score_of( $ci, $plan );
		if ( 'pass' === $mode && ! $passed ) {
			foreach ( $plan as $sid => $p ) {
				if ( ! end( $p ) ) {
					$plan[ $sid ] = count( $p ) > 1 ? array( false, true ) : array( true );
				}
			}
			list( $score, $passed ) = self::score_of( $ci, $plan );
		}
		if ( 'fail' === $mode && $passed ) {
			foreach ( array_keys( $plan ) as $sid ) {
				$plan[ $sid ] = array_fill( 0, $ci['qs'][ $sid ]['attempts'], false );
			}
			list( $score, $passed ) = self::score_of( $ci, $plan );
		}
		$total = 0;
		foreach ( $plan as $p ) {
			$total += count( $p );
		}
		$k = 0;
		foreach ( $plan as $sid => $p ) {
			$q = $ci['qs'][ $sid ];
			foreach ( $p as $i => $ok ) {
				$t = $a_ts + (int) ( ( $b_ts - $a_ts ) * ( ++$k / ( $total + 1 ) ) );
				self::add(
					'attempts',
					array(
						'user_id'     => $uid,
						'course_id'   => $cid,
						'run'         => $run,
						'module_id'   => $ci['mod'][ $sid ],
						'slide_id'    => $sid,
						'attempt_no'  => $i + 1,
						'answer'      => wp_json_encode( $ok ? self::correct_answer( $q ) : self::wrong_answer( $q ) ),
						'shown_order' => '[]',
						'correct'     => $ok ? 1 : 0,
						'points'      => $ok ? $q['points'] : 0,
						'max_points'  => $q['points'],
						'created_at'  => self::dt( $t ),
					)
				);
			}
		}
		return array( $score, $passed );
	}

	private static function position( $uid, $cid, $run, $upto, $a_ts, $b_ts ) {
		$ci   = self::$ci[ $cid ];
		$seen = array_slice( $ci['slides'], 0, max( 1, $upto ) );
		$pct  = $upto / max( 1, count( $ci['slides'] ) );
		$sec  = (int) round( $ci['seconds'] * max( 0.05, $pct ) * mt_rand( 80, 140 ) / 100 );
		self::add(
			'positions',
			array(
				'user_id'       => $uid,
				'course_id'     => $cid,
				'run'           => $run,
				'current_slide' => (int) end( $seen ),
				'seen'          => wp_json_encode( array_values( $seen ) ),
				'first_access'  => self::dt( $a_ts ),
				'last_access'   => self::dt( max( $a_ts, $b_ts ) ),
				'time_spent'    => $sec,
			)
		);
		return $sec;
	}

	/** An assignment row, its "assigned" notice and its audit entry. */
	private static function assignment( $uid, $cid, $source, $assigned_ts, $due_ts, $by = 0 ) {
		$k = $uid . ':' . $cid;
		if ( isset( self::$amap[ $k ] ) ) {
			return self::$amap[ $k ];
		}
		$aid              = self::add(
			'assignments',
			array(
				'user_id'        => $uid,
				'course_id'      => $cid,
				'course_version' => 1,
				'source'         => $source,
				'assigned_by'    => (int) $by,
				'assigned_at'    => self::dt( $assigned_ts ),
				'due_at'         => $due_ts ? gmdate( 'Y-m-d 23:59:59', $due_ts ) : null,
				'status'         => 'active',
				'note'           => null,
			)
		);
		self::$amap[ $k ] = $aid;
		self::audit( $by, 'assign', 'assignment', $aid, array( 'user' => $uid, 'course' => $cid, 'source' => $source ), $assigned_ts );
		self::event( $uid, 'assigned', $aid, sprintf( __( 'You have been assigned "%s".', 'wic-tp' ), self::$ci[ $cid ]['title'] ), $assigned_ts );
		return $aid;
	}

	/** One finished run: answers, position, completion, certificate, notices, sign-off and refreshers. */
	private static function complete_run( $uid, $cid, $run, $done_ts, $opt = array() ) {
		$ci      = self::$ci[ $cid ];
		$done_ts = min( $done_ts, self::$now - 20 * MINUTE_IN_SECONDS );
		$start   = max( self::$u[ $uid ]['reg'], $done_ts - mt_rand( 0, 3 ) * DAY_IN_SECONDS - mt_rand( 20, 90 ) * MINUTE_IN_SECONDS );
		list( $score ) = self::answers( $uid, $cid, $run, count( $ci['slides'] ), $start, $done_ts, 'pass' );
		$sec  = self::position( $uid, $cid, $run, count( $ci['slides'] ), $start, $done_ts );
		$comp = self::add(
			'completions',
			array(
				'user_id'        => $uid,
				'course_id'      => $cid,
				'course_version' => 1,
				'run'            => $run,
				'score'          => $score,
				'time_spent'     => $sec,
				'completed_at'   => self::dt( $done_ts ),
				'source'         => 'online',
			)
		);
		$key = $uid . ':' . $cid;
		// A new completion (a renewal) replaces refreshers still waiting from the last one.
		if ( isset( self::$done[ $key ] ) && ! empty( self::$buf['boost_rounds'] ) ) {
			foreach ( self::$buf['boost_rounds'] as $i => $r ) {
				if ( (int) $r['completion_id'] === self::$done[ $key ][0] && 'due' === $r['status'] ) {
					self::$buf['boost_rounds'][ $i ]['status'] = 'cancelled';
				}
			}
		}
		self::$done[ $key ] = array( $comp, $done_ts );

		// Certificate: numbered in issue order at the end of the seed.
		$expires = null;
		if ( $ci['vendor'] ) {
			$expires = get_gmt_from_date( wp_date( 'Y', $done_ts ) . '-12-31 23:59:59' );
		} elseif ( $ci['validity'] > 0 ) {
			$expires = gmdate( 'Y-m-d H:i:s', strtotime( self::dt( $done_ts ) . ' UTC +' . $ci['validity'] . ' months' ) );
		}
		do {
			$code = '';
			for ( $i = 0; $i < 10; $i++ ) {
				$code .= substr( 'ABCDEFGHJKMNPQRSTUVWXYZ23456789', mt_rand( 0, 30 ), 1 );
			}
		} while ( isset( self::$codes[ $code ] ) );
		self::$codes[ $code ] = true;
		$cert                 = array(
			'completion_id'    => $comp,
			'user_id'          => $uid,
			'course_id'        => $cid,
			'cert_number'      => '',
			'verify_code'      => $code,
			'learner_name'     => self::name( $uid ),
			'course_title'     => $ci['title'],
			'score'            => $score,
			'hours'            => $ci['hours'],
			'credit_type'      => $ci['credit'],
			'issued_at'        => self::dt( $done_ts ),
			'expires_at'       => $expires,
			'status'           => 'valid',
			'template_version' => 1,
			'_k'               => sprintf( '%09d', $comp ),
		);
		if ( ! empty( $opt['revoke'] ) ) {
			$cert['_revoke'] = $opt['revoke'];
		}
		self::$buf['certificates'][] = $cert;

		self::audit( $uid, 'course_complete', 'course', $cid, array( 'user' => $uid, 'score' => $score, 'source' => 'online' ), $done_ts );
		self::event( $uid, 'completed', $cid, sprintf( __( 'You completed "%s". Your certificate is ready.', 'wic-tp' ), $ci['title'] ), $done_ts, 'inline' );
		$sup = self::$u[ $uid ]['sup'];
		if ( $sup ) {
			self::event( $sup, 'team_completed', $cid, sprintf( __( '%1$s completed "%2$s".', 'wic-tp' ), self::name( $uid ), $ci['title'] ), $done_ts + 30 );
			// Supervisor sign-off: most older completions are signed; the newest wait in the queue.
			$age = ( self::$now - $done_ts ) / DAY_IN_SECONDS;
			if ( self::has_table( 'course_signoffs' ) && ! $ci['vendor'] && mt_rand( 1, 100 ) <= ( $age > 14 ? 97 : 25 ) ) {
				$at   = self::workday( min( self::$now - HOUR_IN_SECONDS, $done_ts + mt_rand( 1, 9 ) * DAY_IN_SECONDS ) );
				$at   = max( $at, $done_ts + HOUR_IN_SECONDS );
				$note = mt_rand( 1, 100 ) <= 15 ? 'Talked it through at our one-to-one.' : '';
				$so   = self::add(
					'course_signoffs',
					array(
						'completion_id'   => $comp,
						'user_id'         => $uid,
						'course_id'       => $cid,
						'supervisor_id'   => $sup,
						'supervisor_name' => self::name( $sup ),
						'status'          => 'signed',
						'note'            => $note,
						'created_at'      => self::dt( $at ),
					)
				);
				self::audit( $sup, 'course_signoff', 'completion', $comp, array( 'user' => $uid, 'course' => $cid, 'note' => $note ), $at );
				self::event( $uid, 'signoff', $so, sprintf( __( '%1$s signed off your completion of "%2$s".', 'wic-tp' ), self::name( $sup ), $ci['title'] ), $at );
			}
		}
		self::refreshers( $uid, $cid, $comp, $done_ts );
		return $comp;
	}

	/** Scheduled refresher rounds after a completion, and the spaced-review items behind them. */
	private static function refreshers( $uid, $cid, $comp, $done_ts ) {
		$ci = self::$ci[ $cid ];
		if ( ! $ci['qs'] || ! self::has_table( 'boost_rounds' ) ) {
			return;
		}
		$sids  = array_keys( $ci['qs'] );
		$total = min( 3, count( $sids ) );
		$taken = 0;
		$last  = 0;
		foreach ( array( 7, 30, 60 ) as $d ) {
			$due = $done_ts + $d * DAY_IN_SECONDS;
			$row = array(
				'user_id'       => $uid,
				'course_id'     => $cid,
				'completion_id' => $comp,
				'kind'          => 'scheduled',
				'day_offset'    => $d,
				'trigger_slide' => 0,
				'due_at'        => self::dt( $due ),
				'slides'        => '',
				'status'        => 'due',
				'correct'       => 0,
				'total'         => 0,
				'score'         => 0,
				'passed'        => 0,
				'created_at'    => self::dt( $done_ts ),
				'completed_at'  => null,
			);
			// Refreshers well past their date were mostly taken; the most recent ones are waiting.
			if ( $due < self::$now - 3 * DAY_IN_SECONDS && mt_rand( 1, 100 ) <= 78 && ( empty( self::$u[ $uid ]['left'] ) || $due < self::$u[ $uid ]['left'] ) ) {
				$pick = $sids;
				shuffle( $pick );
				$pick  = array_slice( $pick, 0, $total );
				$ok    = mt_rand( 1, 100 ) <= 65 ? $total : max( 0, $total - mt_rand( 1, 2 ) );
				$score = (int) round( $ok / max( 1, $total ) * 100 );
				$at    = min( self::$now - HOUR_IN_SECONDS, $due + mt_rand( 0, 2 ) * DAY_IN_SECONDS + mt_rand( 1, 8 ) * HOUR_IN_SECONDS );
				$row   = array_merge(
					$row,
					array(
						'slides'       => wp_json_encode( array_map( 'intval', $pick ) ),
						'status'       => 'done',
						'correct'      => $ok,
						'total'        => $total,
						'score'        => $score,
						'passed'       => $score >= 80 ? 1 : 0,
						'completed_at' => self::dt( $at ),
					)
				);
				$rid = self::add( 'boost_rounds', $row );
				++$taken;
				$last = $at;
				if ( $at > self::$now - 150 * DAY_IN_SECONDS && self::has_table( 'boost_answers' ) ) {
					foreach ( $pick as $j => $sid ) {
						$good = $j < $ok;
						self::add(
							'boost_answers',
							array(
								'round_id'   => $rid,
								'user_id'    => $uid,
								'course_id'  => $cid,
								'slide_id'   => $sid,
								'answer'     => wp_json_encode( $good ? self::correct_answer( $ci['qs'][ $sid ] ) : self::wrong_answer( $ci['qs'][ $sid ] ) ),
								'correct'    => $good ? 1 : 0,
								'created_at' => self::dt( $at - ( $total - $j ) * 40 ),
							)
						);
					}
				}
				continue;
			}
			self::add( 'boost_rounds', $row );
		}
		$box_days = array( 1 => 1, 2 => 3, 3 => 7, 4 => 14, 5 => 30 );
		foreach ( $sids as $sid ) {
			$k = $uid . ':' . $sid;
			if ( isset( self::$items[ $k ] ) ) {
				continue;
			}
			self::$items[ $k ] = true;
			$first_ok          = mt_rand( 1, 100 ) > ( isset( self::$hard[ $sid ] ) ? 55 : 12 );
			$box               = min( 5, ( $first_ok ? 2 : 1 ) + $taken );
			$base              = $last ? $last : $done_ts;
			self::add(
				'boost_items',
				array(
					'user_id'       => $uid,
					'course_id'     => $cid,
					'slide_id'      => $sid,
					'box'           => $box,
					'next_due'      => self::dt( $base + max( $taken ? 0 : 7, $box_days[ $box ] ) * DAY_IN_SECONDS ),
					'reviews'       => $taken,
					'lapses'        => $first_ok ? 0 : 1,
					'last_result'   => $taken ? 1 : null,
					'last_reviewed' => $last ? self::dt( $last ) : null,
				)
			);
		}
	}

	/** Reminder, alert and escalation notices for a late assignment, as the daily job sends them. */
	private static function late_notices( $uid, $aid, $cid, $due_ts, $until_ts ) {
		if ( $until_ts <= $due_ts + DAY_IN_SECONDS ) {
			return;
		}
		$title = self::$ci[ $cid ]['title'];
		$due_s = wic_format_date( gmdate( 'Y-m-d 23:59:59', $due_ts ) );
		self::event( $uid, 'overdue', $aid, sprintf( __( '"%1$s" was due on %2$s and is now overdue.', 'wic-tp' ), $title, $due_s ), $due_ts + DAY_IN_SECONDS + 8 * HOUR_IN_SECONDS );
		$late  = (int) floor( ( $until_ts - $due_ts ) / DAY_IN_SECONDS );
		$sup   = self::$u[ $uid ]['sup'];
		$alert = (int) wic_setting( 'chain_alert_days' );
		$esc   = (int) wic_setting( 'chain_escalate_days' );
		if ( $alert > 0 && $late >= $alert && $sup ) {
			self::event( $sup, 'overdue_alert', $aid, sprintf( __( '%1$s is %2$d days late with "%3$s" (due %4$s).', 'wic-tp' ), self::name( $uid ), $alert, $title, $due_s ), $due_ts + ( $alert + 1 ) * DAY_IN_SECONDS + 8 * HOUR_IN_SECONDS );
		}
		if ( $esc > 0 && $late >= $esc ) {
			foreach ( array( 'denise', 'morgan', 'ahmed' ) as $ak ) {
				$admin = self::uid( $ak );
				if ( $admin && $admin !== (int) $uid && self::$u[ $admin ]['reg'] < $due_ts ) {
					self::event( $admin, 'overdue_escalate', $aid, sprintf( __( '%1$s is %2$d days late with "%3$s". Supervisor: %4$s.', 'wic-tp' ), self::name( $uid ), $esc, $title, $sup ? self::name( $sup ) : __( 'none', 'wic-tp' ) ), $due_ts + ( $esc + 1 ) * DAY_IN_SECONDS + 8 * HOUR_IN_SECONDS );
				}
			}
		}
	}

	/**
	 * One learner, one course, one story, with explicit dates.
	 * Kinds: complete (one or more `done` timestamps: renewals) | progress | overdue |
	 * not_started | failed_retry. Options: assigned, due, done, pct, last, fail_first,
	 * source, by, revoke_first (reason), revoke_by.
	 */
	private static function story( $uid, $ckey, $kind, $o = array() ) {
		$cid = self::cid( $ckey );
		if ( ! $uid || ! $cid || ! isset( self::$ci[ $cid ] ) || ! isset( self::$u[ $uid ] ) ) {
			return 0;
		}
		if ( isset( self::$amap[ $uid . ':' . $cid ] ) ) {
			return self::$amap[ $uid . ':' . $cid ];
		}
		$ci       = self::$ci[ $cid ];
		$u        = self::$u[ $uid ];
		$due_days = $ci['due_days'] ? $ci['due_days'] : 30;
		$source   = isset( $o['source'] ) ? $o['source'] : ( $ci['vendor'] ? 'vendor' : 'rule' );
		$by       = isset( $o['by'] ) ? $o['by'] : ( 'manual' === $source ? $u['sup'] : 0 );
		$assigned = isset( $o['assigned'] ) ? $o['assigned'] : max( $u['approved'] ? $u['approved'] : $u['reg'], self::$now - $ci['live'] * DAY_IN_SECONDS ) + mt_rand( 1, 20 ) * MINUTE_IN_SECONDS;
		$assigned = min( $assigned, self::$now - HOUR_IN_SECONDS );
		if ( $ci['vendor'] ) {
			$due = strtotime( wp_date( 'Y', self::$now ) . '-12-31 12:00:00 UTC' );
		} else {
			$due = isset( $o['due'] ) ? $o['due'] : $assigned + $due_days * DAY_IN_SECONDS;
		}
		$has_due = $ci['vendor'] || $ci['due_days'] || isset( $o['due'] );
		$aid     = self::assignment( $uid, $cid, $source, $assigned, $has_due ? $due : 0, $by );
		$n       = count( $ci['slides'] );
		$end     = ! empty( $u['left'] ) ? $u['left'] : self::$now;

		if ( 'complete' === $kind ) {
			$dones = isset( $o['done'] ) ? array_values( (array) $o['done'] ) : array( $assigned + mt_rand( 1, max( 2, $due_days - 2 ) ) * DAY_IN_SECONDS );
			$run   = 0;
			foreach ( $dones as $i => $done ) {
				$done = max( $assigned + HOUR_IN_SECONDS, min( $done, $end - HOUR_IN_SECONDS ) );
				++$run;
				if ( 0 === $i && ! empty( $o['fail_first'] ) ) {
					// Failed the check first time, restarted, and passed.
					$f1 = max( $assigned + 600, $done - mt_rand( 1, 6 ) * DAY_IN_SECONDS );
					$f0 = max( $assigned + 300, $f1 - mt_rand( 20, 60 ) * MINUTE_IN_SECONDS );
					self::answers( $uid, $cid, $run, $n, $f0, $f1, 'fail' );
					self::position( $uid, $cid, $run, $n, $f0, $f1 );
					self::audit( $uid, 'course_restart', 'course', $cid, array( 'user' => $uid, 'run' => $run + 1 ), $f1 + 300 );
					++$run;
				} elseif ( $i > 0 ) {
					self::audit( $uid, 'course_restart', 'course', $cid, array( 'user' => $uid, 'run' => $run ), $done - mt_rand( 1, 3 ) * HOUR_IN_SECONDS );
				}
				$opt = array();
				if ( 0 === $i && ! empty( $o['revoke_first'] ) && isset( $dones[1] ) ) {
					$opt['revoke'] = array( isset( $o['revoke_by'] ) ? $o['revoke_by'] : 0, $o['revoke_first'], $dones[1] - DAY_IN_SECONDS );
				}
				self::complete_run( $uid, $cid, $run, $done, $opt );
			}
			if ( ! $ci['vendor'] && $has_due && $dones[0] > $due + DAY_IN_SECONDS ) {
				self::late_notices( $uid, $aid, $cid, $due, $dones[0] );
			}
			return $aid;
		}

		$pct = isset( $o['pct'] ) ? (int) $o['pct'] : 0;
		$run = 1;
		if ( 'failed_retry' === $kind ) {
			$f1 = max( $assigned + HOUR_IN_SECONDS, min( $end - DAY_IN_SECONDS, $assigned + mt_rand( 2, 10 ) * DAY_IN_SECONDS ) );
			self::answers( $uid, $cid, 1, $n, $f1 - 40 * MINUTE_IN_SECONDS, $f1, 'fail' );
			self::position( $uid, $cid, 1, $n, $f1 - 40 * MINUTE_IN_SECONDS, $f1 );
			self::audit( $uid, 'course_restart', 'course', $cid, array( 'user' => $uid, 'run' => 2 ), $f1 + 300 );
			$run = 2;
			$pct = max( 10, $pct );
		}
		if ( $pct > 0 ) {
			$upto  = max( 1, (int) round( $n * min( 95, $pct ) / 100 ) );
			$last  = isset( $o['last'] ) ? $o['last'] : $assigned + mt_rand( 1, 20 ) * DAY_IN_SECONDS;
			$last  = max( $assigned + 600, min( $last, $end - 600 ) );
			$first = max( $assigned + 300, $last - mt_rand( 0, 12 ) * DAY_IN_SECONDS );
			if ( 2 === $run ) {
				$first = max( $first, $f1 + 600 );
				$last  = max( $last, $first + 600 );
			}
			self::answers( $uid, $cid, $run, $upto, $first, $last, 'partial' );
			self::position( $uid, $cid, $run, $upto, $first, $last );
		}
		if ( ! $ci['vendor'] && $has_due ) {
			if ( $due < $end ) {
				self::late_notices( $uid, $aid, $cid, $due, $end );
			} elseif ( $due - $end <= max( 0, (int) wic_setting( 'reminder_days' ) ) * DAY_IN_SECONDS ) {
				self::event( $uid, 'due_soon', $aid, sprintf( __( '"%1$s" is due on %2$s.', 'wic-tp' ), $ci['title'], wic_format_date( gmdate( 'Y-m-d 23:59:59', $due ) ) ), max( $assigned, $end - mt_rand( 2, 20 ) * HOUR_IN_SECONDS ) );
			}
		}
		return $aid;
	}

	/**
	 * The storyline API the persona scripts use, in days relative to now:
	 * complete (days, fail_first) | expired (days) | progress (pct, due_in, last) |
	 * overdue (pct, late) | coming_due (pct, due_in) | not_started (due_in).
	 */
	private static function scenario( $uid, $ckey, $kind, $opt = array() ) {
		$cid = self::cid( $ckey );
		if ( ! $uid || ! $cid || ! isset( self::$u[ $uid ] ) ) {
			return 0;
		}
		$ci       = self::$ci[ $cid ];
		$u        = self::$u[ $uid ];
		$due_days = $ci['due_days'] ? $ci['due_days'] : 30;
		$o        = array();
		if ( isset( $opt['source'] ) ) {
			$o['source'] = $opt['source'];
		}
		if ( in_array( $kind, array( 'complete', 'expired' ), true ) ) {
			$days = isset( $opt['days'] ) ? $opt['days'] : mt_rand( 15, 355 );
			if ( $ci['vendor'] ) {
				$days = min( $days, max( 1, (int) floor( ( self::$now - strtotime( gmdate( 'Y' ) . '-01-02 UTC' ) ) / DAY_IN_SECONDS ) ) );
			}
			$done          = self::days_ago_ts( $days );
			$o['assigned'] = max( $u['approved'] ? $u['approved'] : $u['reg'], $done - mt_rand( 5, 25 ) * DAY_IN_SECONDS );
			$o['done']     = array( $done );
			if ( ! empty( $opt['fail_first'] ) ) {
				$o['fail_first'] = true;
			}
			return self::story( $uid, $ckey, 'complete', $o );
		}
		switch ( $kind ) {
			case 'progress':
				$due = self::$now + ( isset( $opt['due_in'] ) ? $opt['due_in'] : mt_rand( 6, 25 ) ) * DAY_IN_SECONDS;
				break;
			case 'overdue':
				$due = self::$now - ( isset( $opt['late'] ) ? $opt['late'] : mt_rand( 3, 40 ) ) * DAY_IN_SECONDS;
				break;
			case 'coming_due':
				$due = self::$now + ( isset( $opt['due_in'] ) ? $opt['due_in'] : mt_rand( 1, 3 ) ) * DAY_IN_SECONDS;
				break;
			default:
				$due = self::$now + ( isset( $opt['due_in'] ) ? $opt['due_in'] : mt_rand( 10, 28 ) ) * DAY_IN_SECONDS;
		}
		$o['due']      = $due;
		$o['assigned'] = max( $u['approved'] ? $u['approved'] : $u['reg'], min( self::$now - HOUR_IN_SECONDS, $due - max( 7, $due_days ) * DAY_IN_SECONDS ) );
		$o['pct']      = isset( $opt['pct'] ) ? $opt['pct'] : 0;
		if ( isset( $opt['last'] ) ) {
			$o['last'] = self::$now - $opt['last'] * DAY_IN_SECONDS - mt_rand( 1, 5 ) * HOUR_IN_SECONDS;
		} elseif ( $o['pct'] > 0 ) {
			$o['last'] = min( self::$now - HOUR_IN_SECONDS, $o['assigned'] + mt_rand( 1, 20 ) * DAY_IN_SECONDS );
		}
		return self::story( $uid, $ckey, 'progress', $o );
	}

	/**
	 * A realistic outcome for one person and course, from when it was assigned and how long ago
	 * it fell due. Annual courses are renewed each year, mostly before the certificate runs out.
	 */
	private static function auto( $uid, $ckey, $source = 'rule' ) {
		$cid = self::cid( $ckey );
		if ( ! $cid || isset( self::$amap[ $uid . ':' . $cid ] ) ) {
			return 0;
		}
		$ci       = self::$ci[ $cid ];
		$u        = self::$u[ $uid ];
		$end      = ! empty( $u['left'] ) ? $u['left'] : self::$now;
		$due_days = $ci['due_days'] ? $ci['due_days'] : 30;
		$assigned = max( $u['approved'] ? $u['approved'] : $u['reg'], self::$now - $ci['live'] * DAY_IN_SECONDS + mt_rand( 0, 10 ) * DAY_IN_SECONDS ) + mt_rand( 1, 30 ) * MINUTE_IN_SECONDS;
		if ( $assigned >= $end - HOUR_IN_SECONDS ) {
			return 0;
		}
		$due       = $assigned + $due_days * DAY_IN_SECONDS;
		$o         = array( 'assigned' => $assigned, 'due' => $due, 'source' => $source );
		$has_check = (bool) $ci['qs'];
		$r         = mt_rand( 1, 100 );

		if ( $due < $end - 2 * DAY_IN_SECONDS ) {
			// Anything that fell due more than three months ago was finished in the end.
			$recent = $due > $end - 90 * DAY_IN_SECONDS;
			if ( ! $recent || $r <= 74 ) {
				// Done: mostly on time, some a little late.
				$first = mt_rand( 1, 100 ) <= 13
					? $due + mt_rand( 1, 18 ) * DAY_IN_SECONDS
					: $assigned + mt_rand( 1, max( 2, $due_days - 1 ) ) * DAY_IN_SECONDS;
				$first = self::workday( min( $first, $end - DAY_IN_SECONDS ) );
				$dones = array( $first );
				if ( $ci['validity'] > 0 ) {
					$last = $first;
					while ( true ) {
						$expires = strtotime( self::dt( $last ) . ' UTC +' . $ci['validity'] . ' months' );
						if ( $expires - 75 * DAY_IN_SECONDS > $end || mt_rand( 1, 100 ) > 88 ) {
							break; // Not due for renewal yet, or allowed to lapse (shows as Expired).
						}
						$next = self::workday( $expires - mt_rand( 3, 55 ) * DAY_IN_SECONDS );
						if ( $next >= $end - HOUR_IN_SECONDS ) {
							break; // Renewal window open, not done yet.
						}
						$dones[] = $next;
						$last    = $next;
					}
				}
				$o['done'] = $dones;
				if ( $has_check && mt_rand( 1, 100 ) <= 9 ) {
					$o['fail_first'] = true;
				}
				return self::story( $uid, $ckey, 'complete', $o );
			}
			if ( $r <= 90 ) {
				$o['pct']  = mt_rand( 10, 75 );
				$o['last'] = min( $end - HOUR_IN_SECONDS, $assigned + mt_rand( 2, 60 ) * DAY_IN_SECONDS );
				return self::story( $uid, $ckey, $has_check && mt_rand( 1, 100 ) <= 20 ? 'failed_retry' : 'overdue', $o );
			}
			return self::story( $uid, $ckey, 'not_started', $o );
		}
		// Not yet due.
		$age = ( $end - $assigned ) / DAY_IN_SECONDS;
		if ( $age < 1 || $r > 75 ) {
			return self::story( $uid, $ckey, 'not_started', $o );
		}
		if ( $r <= 40 ) {
			$o['done'] = array( self::workday( $assigned + mt_rand( 0, (int) max( 0, $age - 1 ) ) * DAY_IN_SECONDS + HOUR_IN_SECONDS ) );
			return self::story( $uid, $ckey, 'complete', $o );
		}
		// In progress: resumed recently, part-way through.
		$o['pct']  = mt_rand( 10, 85 );
		$o['last'] = self::$now - mt_rand( 0, (int) max( 0, min( 6, $age - 1 ) ) ) * DAY_IN_SECONDS - mt_rand( 1, 6 ) * HOUR_IN_SECONDS;
		return self::story( $uid, $ckey, 'progress', $o );
	}

	/** The courses a person is expected to take, from their platform role, group and job role. */
	private static function curriculum( $uid ) {
		$u = self::$u[ $uid ];
		if ( 'wic_vendor' === $u['role'] ) {
			return array();
		}
		$list = array( 'portal', 'welcome', 'wic_basics', 'privacy', 'wic_civil_rights', 'safety' );
		if ( 'intern' !== $u['group'] ) {
			$list = array_merge( $list, array( 'service', 'phone' ) );
		}
		if ( in_array( $u['job'], array( 'clerk', 'cpa' ), true ) ) {
			$list[] = 'wic_ewic';
		}
		if ( in_array( $u['job'], array( 'clerk', 'cpa', 'nutritionist' ), true ) ) {
			$list[] = 'wic_food_packages';
		}
		if ( in_array( $u['job'], array( 'peer_counselor', 'nutritionist', 'cpa' ), true ) ) {
			$list[] = 'wic_breastfeeding';
		}
		if ( in_array( $u['job'], array( 'nutritionist', 'cpa' ), true ) ) {
			$list[] = 'wic_vena';
		}
		if ( in_array( $u['role'], array( 'wic_supervisor', 'wic_local_admin', 'wic_admin' ), true ) ) {
			$list[] = 'dashboards';
		}
		// Optional courses, chosen by some people or their supervisors.
		foreach ( array( 'interpreter' => 40, 'docs' => 45, 'humility' => 35 ) as $c => $p ) {
			if ( mt_rand( 1, 100 ) <= $p ) {
				$list[] = $c;
			}
		}
		return $list;
	}

	private static function records() {
		// Hand-written stories for the personas and a few set pieces; everything else follows from the calendar.
		self::persona_stories();
		self::not_applicable();

		foreach ( self::$u as $uid => $u ) {
			if ( '__runner' === $u['key'] || ! in_array( $u['status'], array( 'active', 'deactivated' ), true ) ) {
				continue;
			}
			foreach ( self::curriculum( $uid ) as $c ) {
				self::auto( $uid, $c, in_array( $c, array( 'interpreter', 'docs', 'humility', 'dashboards' ), true ) ? 'manual' : 'rule' );
			}
		}

		// Vendors: calendar-year training, due by 31 December.
		if ( self::cid( 'wic_vendor_annual' ) ) {
			$jan = strtotime( gmdate( 'Y' ) . '-01-05 UTC' );
			foreach ( array( 'pat' => 60, 'nikhil' => 120, 'dolores' => 200, 'evelyn' => 30 ) as $k => $d ) {
				$uid = self::uid( $k );
				if ( ! $uid ) {
					continue;
				}
				$dones = array();
				if ( self::$u[ $uid ]['reg'] < $jan - 90 * DAY_IN_SECONDS ) {
					$dones[] = self::workday( strtotime( ( (int) gmdate( 'Y' ) - 1 ) . '-03-10 UTC' ) + mt_rand( 0, 90 ) * DAY_IN_SECONDS );
				}
				if ( 'dolores' !== $k ) {
					$dones[] = self::workday( max( $jan + DAY_IN_SECONDS, self::$now - $d * DAY_IN_SECONDS ) ); // Dolores has not done this year's yet.
				}
				$reg   = self::$u[ $uid ]['reg'];
				$dones = array_values(
					array_filter(
						$dones,
						function ( $t ) use ( $reg ) {
							return $t > $reg;
						}
					)
				);
				if ( $dones ) {
					self::story( $uid, 'wic_vendor_annual', 'complete', array( 'assigned' => max( self::$u[ $uid ]['approved'], $dones[0] - 10 * DAY_IN_SECONDS ), 'done' => $dones, 'source' => 'vendor' ) );
				}
			}
			self::scenario( self::uid( 'alex' ), 'wic_vendor_annual', 'progress', array( 'pct' => 40, 'source' => 'vendor', 'last' => 2 ) );
			self::scenario( self::uid( 'alex' ), 'vendor', 'complete', array( 'days' => 140, 'source' => 'vendor' ) );
		}

		self::exceptions();

		// The presenter's own account gets training too, so its portal home is not empty.
		$runner = (int) self::$s['runner'];
		if ( $runner && isset( self::$u[ $runner ] ) ) {
			// Only courses the presenter has no record of yet (unique run keys must not clash).
			global $wpdb;
			foreach ( (array) $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT course_id FROM ' . wic_table( 'positions' ) . ' WHERE user_id = %d UNION SELECT DISTINCT course_id FROM ' . wic_table( 'assignments' ) . ' WHERE user_id = %d', $runner, $runner ) ) as $taken ) { // phpcs:ignore WordPress.DB.PreparedSQL
				self::$amap[ $runner . ':' . (int) $taken ] = -1;
			}
			foreach ( (array) $wpdb->get_col( $wpdb->prepare( 'SELECT slide_id FROM ' . wic_table( 'boost_items' ) . ' WHERE user_id = %d', $runner ) ) as $sid ) { // phpcs:ignore WordPress.DB.PreparedSQL
				self::$items[ $runner . ':' . (int) $sid ] = true;
			}
			self::scenario( $runner, 'welcome', 'complete', array( 'days' => 120 ) );
			self::scenario( $runner, 'privacy', 'complete', array( 'days' => 45 ) );
			self::scenario( $runner, 'service', 'progress', array( 'pct' => 55, 'due_in' => 10 ) );
			self::scenario( $runner, 'interpreter', 'overdue', array( 'pct' => 20, 'late' => 6, 'source' => 'manual' ) );
			self::scenario( $runner, 'portal', 'coming_due', array( 'due_in' => 2 ) );
			self::scenario( $runner, 'safety', 'complete', array( 'days' => 210 ) );
			self::scenario( $runner, 'dashboards', 'progress', array( 'pct' => 40, 'due_in' => 16, 'source' => 'manual' ) );
		}
	}

	/** The stories the "View as" personas tell, and the named examples other screens point at. */
	private static function persona_stories() {
		// Sam (staff persona): finished, in progress, one overdue, one coming due.
		$sam = self::uid( 'sam' );
		self::scenario( $sam, 'portal', 'complete', array( 'days' => 236 ) );
		self::scenario( $sam, 'welcome', 'complete', array( 'days' => 228 ) );
		self::scenario( $sam, 'wic_basics', 'complete', array( 'days' => 220, 'fail_first' => true ) );
		self::scenario( $sam, 'privacy', 'complete', array( 'days' => 32 ) );
		self::scenario( $sam, 'wic_civil_rights', 'complete', array( 'days' => 205 ) );
		self::scenario( $sam, 'safety', 'complete', array( 'days' => 190 ) );
		self::scenario( $sam, 'phone', 'complete', array( 'days' => 150 ) );
		self::scenario( $sam, 'wic_ewic', 'complete', array( 'days' => 170 ) );
		self::scenario( $sam, 'wic_food_packages', 'complete', array( 'days' => 120 ) );
		self::scenario( $sam, 'service', 'progress', array( 'pct' => 60, 'due_in' => 12, 'last' => 1 ) );
		self::scenario( $sam, 'interpreter', 'overdue', array( 'pct' => 25, 'late' => 9, 'source' => 'manual' ) );
		self::scenario( $sam, 'docs', 'coming_due', array( 'due_in' => 2, 'source' => 'manual' ) );
		self::scenario( $sam, 'humility', 'progress', array( 'pct' => 35, 'due_in' => 25, 'source' => 'manual' ) );

		// New starters: their first week.
		foreach ( array( 'aisha' => 3, 'ben' => 6, 'chloe' => 2 ) as $k => $d ) {
			$u = self::uid( $k );
			self::scenario( $u, 'portal', 'complete', array( 'days' => max( 1, $d - 1 ) ) );
			self::scenario( $u, 'welcome', 'progress', array( 'pct' => mt_rand( 30, 70 ), 'due_in' => 14 - $d, 'last' => 0 ) );
			self::scenario( $u, 'wic_basics', 'progress', array( 'pct' => mt_rand( 10, 30 ), 'due_in' => 21 - $d, 'last' => 1 ) );
			foreach ( array( 'privacy', 'wic_civil_rights', 'safety' ) as $c ) {
				self::scenario( $u, $c, 'not_started', array( 'due_in' => 30 - $d ) );
			}
			if ( 'aisha' !== $k ) {
				self::scenario( $u, 'service', 'not_started', array( 'due_in' => 30 - $d ) );
				self::scenario( $u, 'phone', 'not_started', array( 'due_in' => 21 - $d ) );
			}
		}

		// Supervisors' own course: one done early, one mid-way, one late, one not yet due.
		self::scenario( self::uid( 'dana' ), 'dashboards', 'complete', array( 'days' => 70 ) );
		self::scenario( self::uid( 'grace' ), 'dashboards', 'complete', array( 'days' => 150 ) );
		self::scenario( self::uid( 'luis' ), 'dashboards', 'progress', array( 'pct' => 50, 'due_in' => 9, 'source' => 'manual' ) );
		self::scenario( self::uid( 'tom' ), 'dashboards', 'overdue', array( 'pct' => 30, 'late' => 12, 'source' => 'manual' ) );
		self::scenario( self::uid( 'priya' ), 'dashboards', 'coming_due', array( 'due_in' => 2, 'source' => 'manual' ) );

		// Privacy and safety completions older than the 12-month validity, so "Expired" appears.
		foreach ( array( 'marcus', 'ruth' ) as $k ) {
			self::scenario( self::uid( $k ), 'privacy', 'expired', array( 'days' => mt_rand( 380, 420 ) ) );
		}
		self::scenario( self::uid( 'kim' ), 'safety', 'expired', array( 'days' => 395 ) );

		// Certificates that were withdrawn: the course was retaken and a new certificate issued.
		$revokes = array(
			array( 'jamal', 'privacy', 'Completed on a shared front-desk computer under the wrong sign-in; retaken under his own account.' ),
			array( 'p14', 'wic_basics', 'Issued before the pass mark correction on the knowledge check; retaken and reissued.' ),
			array( 'p40', 'safety', 'Duplicate certificate after a clinic transfer; replaced by the reissued certificate.' ),
		);
		foreach ( $revokes as $r ) {
			$uid = self::uid( $r[0] );
			if ( ! $uid || 'active' !== self::$u[ $uid ]['status'] ) {
				continue;
			}
			$d1 = max( 40, min( 300, (int) floor( ( self::$now - self::$u[ $uid ]['reg'] ) / DAY_IN_SECONDS ) - 20 ) );
			$t1 = self::days_ago_ts( $d1 );
			$t2 = self::workday( $t1 + mt_rand( 6, 18 ) * DAY_IN_SECONDS );
			self::story(
				$uid,
				$r[1],
				'complete',
				array(
					'assigned'     => max( self::$u[ $uid ]['approved'], $t1 - 12 * DAY_IN_SECONDS ),
					'done'         => array( $t1, $t2 ),
					'revoke_first' => $r[2],
					'revoke_by'    => self::uid( 'morgan' ),
				)
			);
		}
	}

	/** Extensions and not-applicable marks, each with a reason, on assignments that exist now. */
	private static function exceptions() {
		$reasons = array(
			array( 'olivia', 'On family leave until the end of the month; agreed with Luis.' ),
			array( 'p27', 'Clinic short-staffed during the eWIC card changeover; new date agreed.' ),
			array( 'p45', 'Waiting for the Spanish version of the course.' ),
			array( 'p62', 'Medical leave; return-to-work plan includes this course.' ),
			array( 'nadia', 'Covering the Millbrook front desk for three weeks; extra time agreed.' ),
		);
		foreach ( $reasons as $r ) {
			$uid = self::uid( $r[0] );
			if ( ! $uid || 'active' !== self::$u[ $uid ]['status'] ) {
				continue;
			}
			$aid = self::find_open( $uid, true );
			if ( ! $aid ) {
				$aid = self::scenario( $uid, 'interpreter', 'overdue', array( 'pct' => 30, 'late' => 6, 'source' => 'manual' ) );
			}
			self::extend( $aid, self::$now + mt_rand( 9, 21 ) * DAY_IN_SECONDS, $r[1], self::$u[ $uid ]['sup'] );
		}
	}

	/** "Not applicable" marks with a reason, written before the calendar fills everything else in. */
	private static function not_applicable() {
		// "Not applicable" with a reason.
		$na = array(
			array( 'kevin', 'interpreter', 'Works in the back office and does not see participants.' ),
			array( 'p16', 'wic_ewic', 'Peer counselor role: does not issue or explain benefits.' ),
			array( 'p52', 'phone', 'Covers the vendor liaison desk only; phone skills are covered in vendor training.' ),
			array( 'p70', 'wic_food_packages', 'Seasonal outreach role with no participant appointments.' ),
		);
		foreach ( $na as $r ) {
			$uid = self::uid( $r[0] );
			$cid = self::cid( $r[1] );
			if ( ! $uid || ! $cid || ! self::has_table( 'assignment_na' ) || 'active' !== self::$u[ $uid ]['status'] ) {
				continue;
			}
			// Assigned by the rules when they joined, then marked as not applying to their role.
			$aid = self::story( $uid, $r[1], 'not_started', array( 'source' => 'rule' ) );
			if ( ! $aid ) {
				continue;
			}
			$by = self::$u[ $uid ]['sup'];
			$at = min( self::$now - HOUR_IN_SECONDS, max( self::$u[ $uid ]['approved'] + 2 * DAY_IN_SECONDS, self::days_ago_ts( mt_rand( 8, 40 ) ) ) );
			self::add( 'assignment_na', array( 'assignment_id' => $aid, 'reason' => $r[2], 'marked_by' => $by, 'marked_at' => self::dt( $at ) ) );
			self::audit( $by, 'assignment_not_applicable', 'assignment', $aid, array( 'user' => $uid, 'course' => $cid, 'reason' => $r[2] ), $at );
		}
	}

	/** The first open (not completed) assignment of a person, optionally only overdue ones. */
	private static function find_open( $uid, $overdue = false ) {
		foreach ( isset( self::$buf['assignments'] ) ? self::$buf['assignments'] : array() as $a ) {
			if ( (int) $a['user_id'] !== (int) $uid || isset( self::$done[ $uid . ':' . $a['course_id'] ] ) ) {
				continue;
			}
			if ( $overdue && ( ! $a['due_at'] || self::ts( $a['due_at'] ) > self::$now ) ) {
				continue;
			}
			return (int) $a['id'];
		}
		return 0;
	}

	/** A new due date with a reason, as a supervisor would record it. */
	private static function extend( $aid, $due_ts, $reason, $by ) {
		if ( ! $aid || empty( self::$buf['assignments'] ) ) {
			return false;
		}
		foreach ( self::$buf['assignments'] as $i => $a ) {
			if ( (int) $a['id'] === (int) $aid ) {
				$at                                       = self::days_ago_ts( mt_rand( 1, 5 ) );
				self::$buf['assignments'][ $i ]['due_at'] = gmdate( 'Y-m-d 23:59:59', $due_ts );
				self::$buf['assignments'][ $i ]['note']   = $reason;
				self::audit( $by, 'assignment_extend', 'assignment', $aid, array( 'due' => gmdate( 'Y-m-d 23:59:59', $due_ts ), 'reason' => $reason ), $at );
				return true;
			}
		}
		return false;
	}
}
