<?php
/**
 * "What happens when a contract ends" (Product Definition, section 10): a full export of
 * everything one agency has on the platform, in open formats, on demand.
 *
 * One ZIP with a CSV per record type (people, assignments, completions, attempts and
 * answers, certificates, signatures, competency, classroom attendance, page views, video
 * progress, sign-offs, audit log …) and the agency's course content as JSON, plus a
 * manifest. Where the server has no ZipArchive the same files are written to a protected
 * folder and offered as separate downloads for a day.
 *
 * Everything is scoped to one agency (wic_user_agency_id). Secrets are never exported:
 * API keys, password hashes, two-factor secrets and session tokens stay behind. A learner's
 * private notes are the learner's, not the agency's, and are left out too.
 */

defined( 'ABSPATH' ) || exit;

add_action( 'wic_init', array( 'WIC_Agency_Export', 'init' ) );

class WIC_Agency_Export {

	/** Tables never exported: secrets, private notes, internal queues. */
	const SKIP = array( 'api_keys', 'notes', 'xapi_queue', 'answer_drafts' );

	/** Prefix that stops a stored fallback export file being served by the web server. */
	const GUARD = "<?php exit; ?>\n";

	/** Person details exported from user meta. Anything else in user meta stays behind. */
	const META = array( 'first_name', 'last_name', 'wic_status', 'wic_group', 'wic_reports_to', 'wic_clinic', 'wic_clinic_id', 'wic_staff_number', 'wic_agency_id', 'wic_deactivate_on', 'wic_anonymised' );

	public static function init() {
		add_filter( 'wic_portal_views', array( __CLASS__, 'views' ) );
		add_filter( 'wic_portal_icon', array( __CLASS__, 'icon' ), 10, 2 );
		add_filter( 'wic_flash_messages', array( __CLASS__, 'messages' ) );
		add_action( 'admin_post_wic_agency_export', array( __CLASS__, 'handle' ) );
		add_action( 'admin_post_wic_agency_export_file', array( __CLASS__, 'download_file' ) );
		add_action( 'wic_daily', array( __CLASS__, 'cleanup' ) );
	}

	public static function views( $views ) {
		$views['data_export'] = array(
			'label'    => __( 'Export everything', 'wic-tp' ),
			'group'    => 'agency',
			'cap'      => 'wic_manage_settings',
			'callback' => array( __CLASS__, 'view' ),
			'order'    => 92,
		);
		return $views;
	}

	public static function icon( $icon, $key ) {
		return 'data_export' === $key ? 'upload' : $icon;
	}

	public static function messages( $m ) {
		$m['export_ready']   = __( 'Export ready. Download each part below.', 'wic-tp' );
		$m['err_export_zip'] = __( 'The export could not be written. Check that the uploads folder is writable.', 'wic-tp' );
		return $m;
	}

	/** Agencies this person may export: their own, or any agency for a platform administrator. */
	public static function allowed_agencies( $uid ) {
		$mine = wic_user_agency_id( $uid );
		if ( $mine || ! class_exists( 'WIC_Agencies' ) ) {
			return array( $mine );
		}
		return array_merge( array( 0 ), array_map( 'intval', wp_list_pluck( WIC_Agencies::all(), 'id' ) ) );
	}

	public static function label( $agency_id ) {
		return class_exists( 'WIC_Agencies' ) ? WIC_Agencies::label( $agency_id ) : wic_setting( 'name' );
	}

	/* ------------------------------------------------------------------ */
	/* Data                                                               */
	/* ------------------------------------------------------------------ */

	/** Everyone who belongs to the agency, closed and anonymised accounts included. */
	public static function people( $agency_id ) {
		if ( class_exists( 'WIC_Agencies' ) ) {
			$ids = WIC_Agencies::user_ids( $agency_id );
		} else {
			$ids = array_map( 'intval', get_users( array( 'fields' => 'ID' ) ) );
		}
		return array_values( array_filter( $ids, 'wic_is_wic_user' ) );
	}

	/** Courses to include as content: the agency's own, plus any course its people were assigned or completed. */
	public static function course_ids( $agency_id, $user_ids ) {
		global $wpdb;
		$ids = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT p.ID FROM {$wpdb->posts} p LEFT JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = '_wic_agency_id' WHERE p.post_type = 'wic_course' AND p.post_status NOT IN ('auto-draft','trash') AND COALESCE(NULLIF(m.meta_value, ''), '0') = %s", (string) (int) $agency_id ) ) );
		if ( $user_ids ) {
			$in  = implode( ',', array_map( 'intval', $user_ids ) );
			$ids = array_merge( $ids, array_map( 'intval', $wpdb->get_col( 'SELECT DISTINCT course_id FROM ' . wic_table( 'assignments' ) . " WHERE user_id IN ($in)" ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL
			$ids = array_merge( $ids, array_map( 'intval', $wpdb->get_col( 'SELECT DISTINCT course_id FROM ' . wic_table( 'completions' ) . " WHERE user_id IN ($in)" ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		}
		return array_values( array_unique( array_filter( $ids ) ) );
	}

	/** Every platform table (wp_wic_*), with its columns. */
	public static function tables() {
		global $wpdb;
		$out = array();
		foreach ( $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . 'wic_' ) . '%' ) ) as $t ) {
			$short = substr( $t, strlen( $wpdb->prefix . 'wic_' ) );
			if ( in_array( $short, self::SKIP, true ) ) {
				continue;
			}
			$out[ $short ] = $wpdb->get_col( "SHOW COLUMNS FROM `$t`" ); // phpcs:ignore WordPress.DB.PreparedSQL
		}
		ksort( $out );
		return $out;
	}

	/**
	 * Rows of one table that belong to the agency. Tables keyed by person are filtered by
	 * person; tables carrying agency_id by agency; the audit log by actor or subject.
	 * Tables with neither (course versions, bank draws by course) are kept to the agency's courses.
	 */
	public static function table_rows( $short, $cols, $agency_id, $user_ids, $course_ids ) {
		global $wpdb;
		$t   = wic_table( $short );
		$uin = $user_ids ? implode( ',', array_map( 'intval', $user_ids ) ) : '0';
		$cin = $course_ids ? implode( ',', array_map( 'intval', $course_ids ) ) : '0';
		if ( 'agencies' === $short ) {
			$where = $wpdb->prepare( 'id = %d', $agency_id );
		} elseif ( 'audit' === $short ) {
			$where = "actor_id IN ($uin) OR (object_type = 'user' AND object_id IN ($uin))" . $wpdb->prepare( " OR (object_type = 'agency' AND object_id = %d)", $agency_id );
		} elseif ( in_array( 'user_id', $cols, true ) ) {
			$where = "user_id IN ($uin)";
		} elseif ( in_array( 'agency_id', $cols, true ) ) {
			$where = $wpdb->prepare( 'agency_id = %d', $agency_id );
		} elseif ( in_array( 'owner_id', $cols, true ) ) {
			$where = "owner_id IN ($uin)";
		} elseif ( in_array( 'course_id', $cols, true ) ) {
			$where = "course_id IN ($cin)";
		} else {
			return null; // Cannot be attributed to one agency: left out rather than leaked.
		}
		return $wpdb->get_results( "SELECT * FROM `$t` WHERE $where ORDER BY 1", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	public static function people_rows( $user_ids ) {
		$rows = array( array_merge( array( 'id', 'login', 'display_name', 'email', 'registered', 'roles' ), self::META ) );
		foreach ( $user_ids as $id ) {
			$u = get_userdata( $id );
			if ( ! $u ) {
				continue;
			}
			$line = array( $u->ID, $u->user_login, $u->display_name, $u->user_email, $u->user_registered, implode( ' ', (array) $u->roles ) );
			foreach ( self::META as $k ) {
				$v      = get_user_meta( $id, $k, true );
				$line[] = is_scalar( $v ) ? $v : wp_json_encode( $v );
			}
			$rows[] = $line;
		}
		return $rows;
	}

	/** One post as data: fields, public meta and (for courses) nothing learner-specific. */
	private static function post_data( $p ) {
		$meta = array();
		foreach ( get_post_meta( $p->ID ) as $k => $vals ) {
			if ( in_array( $k, array( '_edit_lock', '_edit_last' ), true ) ) {
				continue;
			}
			$meta[ $k ] = count( $vals ) > 1 ? array_map( 'maybe_unserialize', $vals ) : maybe_unserialize( $vals[0] );
		}
		return array(
			'id'       => (int) $p->ID,
			'type'     => $p->post_type,
			'status'   => $p->post_status,
			'title'    => $p->post_title,
			'content'  => $p->post_content,
			'excerpt'  => $p->post_excerpt,
			'order'    => (int) $p->menu_order,
			'modified' => $p->post_modified_gmt,
			'meta'     => $meta,
		);
	}

	/** Course → modules → slides, every field, for each course. */
	public static function content( $course_ids ) {
		$out = array();
		foreach ( $course_ids as $cid ) {
			$c = get_post( $cid );
			if ( ! $c || 'wic_course' !== $c->post_type ) {
				continue;
			}
			$course            = self::post_data( $c );
			$course['modules'] = array();
			foreach ( get_posts( array( 'post_type' => 'wic_module', 'post_parent' => $cid, 'post_status' => 'any', 'posts_per_page' => -1, 'orderby' => 'menu_order', 'order' => 'ASC', 'suppress_filters' => true ) ) as $m ) {
				$mod           = self::post_data( $m );
				$mod['slides'] = array();
				foreach ( get_posts( array( 'post_type' => 'wic_slide', 'post_parent' => $m->ID, 'post_status' => 'any', 'posts_per_page' => -1, 'orderby' => 'menu_order', 'order' => 'ASC', 'suppress_filters' => true ) ) as $s ) {
					$mod['slides'][] = self::post_data( $s );
				}
				$course['modules'][] = $mod;
			}
			$out[] = $course;
		}
		return $out;
	}

	/** Other content types the agency's records point at (checklists, sessions, forms, requirements). */
	public static function reference_content() {
		$out = array();
		foreach ( array( 'wic_requirement', 'wic_checklist', 'wic_session', 'wic_form', 'wic_doc', 'wic_clip' ) as $type ) {
			if ( ! post_type_exists( $type ) ) {
				continue;
			}
			foreach ( get_posts( array( 'post_type' => $type, 'post_status' => 'any', 'posts_per_page' => -1, 'suppress_filters' => true ) ) as $p ) {
				$out[ $type ][] = self::post_data( $p );
			}
		}
		return $out;
	}

	private static function csv_string( $rows ) {
		$fh = fopen( 'php://temp', 'w+' );
		fwrite( $fh, "\xEF\xBB\xBF" );
		foreach ( $rows as $row ) {
			fputcsv( $fh, array_map( 'wic_csv_cell', array_map( 'strval', array_map( array( __CLASS__, 'scalar' ), (array) $row ) ) ), ',', '"', '\\' );
		}
		rewind( $fh );
		$s = stream_get_contents( $fh );
		fclose( $fh );
		return $s;
	}

	public static function scalar( $v ) {
		return is_scalar( $v ) || null === $v ? $v : wp_json_encode( $v );
	}

	/** name => file contents for the whole export. */
	public static function build( $agency_id ) {
		$users   = self::people( $agency_id );
		$courses = self::course_ids( $agency_id, $users );
		$files   = array();
		$counts  = array();

		$files['people.csv']  = self::csv_string( self::people_rows( $users ) );
		$counts['people.csv'] = count( $users );

		foreach ( self::tables() as $short => $cols ) {
			$rows = self::table_rows( $short, $cols, $agency_id, $users, $courses );
			if ( null === $rows ) {
				continue;
			}
			$name            = 'records/' . $short . '.csv';
			$files[ $name ]  = self::csv_string( array_merge( array( $cols ), array_map( 'array_values', $rows ) ) );
			$counts[ $name ] = count( $rows );
		}

		$files['content/courses.json']  = wp_json_encode( self::content( $courses ), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		$counts['content/courses.json'] = count( $courses );
		$files['content/other.json']    = wp_json_encode( self::reference_content(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );

		$manifest = array(
			'agency'       => self::label( $agency_id ),
			'agency_id'    => (int) $agency_id,
			'generated_at' => gmdate( 'c' ),
			'generated_by' => wp_get_current_user()->display_name,
			'platform'     => 'WIC Training Platform ' . ( defined( 'WIC_TP_VERSION' ) ? WIC_TP_VERSION : '' ),
			'files'        => $counts,
			'notes'        => array(
				'CSV files are UTF-8 with a byte-order mark; cells starting with = + - @ are prefixed with an apostrophe.',
				'records/*.csv are the platform tables, one row per record, filtered to this agency. Dates are UTC.',
				'Status (overdue, complete, expired) is derived from these records, never stored.',
				'Not included: passwords, API keys, two-factor secrets, sessions, and learners\' private notes.',
			),
		);
		$files['manifest.json'] = wp_json_encode( $manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		return array( $files, $counts, count( $users ) );
	}

	/* ------------------------------------------------------------------ */
	/* Delivery                                                           */
	/* ------------------------------------------------------------------ */

	/** A protected working folder under uploads. */
	private static function dir() {
		$up  = wp_upload_dir();
		$dir = trailingslashit( $up['basedir'] ) . 'wic-exports';
		if ( ! is_dir( $dir ) ) {
			wp_mkdir_p( $dir );
		}
		if ( ! file_exists( $dir . '/.htaccess' ) ) {
			@file_put_contents( $dir . '/.htaccess', "Require all denied\nDeny from all\n" ); // phpcs:ignore
			@file_put_contents( $dir . '/index.php', "<?php // Silence.\n" ); // phpcs:ignore
		}
		return $dir;
	}

	public static function handle() {
		check_admin_referer( 'wic_agency_export' );
		$uid    = get_current_user_id();
		$agency = isset( $_POST['agency'] ) ? (int) $_POST['agency'] : wic_user_agency_id( $uid );
		if ( ! current_user_can( 'wic_manage_settings' ) || ! in_array( $agency, self::allowed_agencies( $uid ), true ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'wic-tp' ), '', array( 'response' => 403 ) );
		}
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 300 ); // phpcs:ignore
		}
		list( $files, $counts, $people ) = self::build( $agency );
		$base  = sanitize_title( self::label( $agency ) ) . '-full-export-' . gmdate( 'Y-m-d' );
		$force = isset( $_POST['format'] ) && 'files' === $_POST['format'];
		$zip   = class_exists( 'ZipArchive' ) && ! $force;
		wic_audit( 'agency_full_export', 'agency', $agency, array( 'people' => $people, 'files' => count( $files ), 'format' => $zip ? 'zip' : 'files' ) );

		if ( $zip ) {
			$path = wp_tempnam( $base . '.zip' );
			$z    = new ZipArchive();
			if ( true !== $z->open( $path, ZipArchive::CREATE | ZipArchive::OVERWRITE ) ) {
				WIC_Portal::back( 'data_export', 'err_export_zip' );
			}
			foreach ( $files as $name => $data ) {
				$z->addFromString( $base . '/' . $name, $data );
			}
			$z->close();
			nocache_headers();
			header( 'Content-Type: application/zip' );
			header( 'Content-Disposition: attachment; filename="' . $base . '.zip"' );
			header( 'Content-Length: ' . filesize( $path ) );
			readfile( $path ); // phpcs:ignore
			@unlink( $path ); // phpcs:ignore
			exit;
		}

		// Fallback: separate files, kept a day in a folder the web server will not serve.
		$token = wp_generate_password( 20, false );
		$dir   = self::dir() . '/' . $token;
		if ( ! wp_mkdir_p( $dir ) ) {
			WIC_Portal::back( 'data_export', 'err_export_zip' );
		}
		foreach ( $files as $name => $data ) {
			// Stored as .php behind an exit, so even a server that ignores .htaccess never serves it.
			file_put_contents( $dir . '/' . str_replace( '/', '__', $name ) . '.php', self::GUARD . $data ); // phpcs:ignore
		}
		set_transient( 'wic_export_' . $token, array( 'agency' => $agency, 'user' => $uid, 'files' => array_keys( $files ) ), DAY_IN_SECONDS );
		WIC_Portal::back( 'data_export', 'export_ready', array( 'token' => $token ) );
	}

	public static function download_file() {
		$token = isset( $_GET['token'] ) ? preg_replace( '/[^A-Za-z0-9]/', '', wp_unslash( $_GET['token'] ) ) : '';
		$file  = isset( $_GET['file'] ) ? sanitize_text_field( wp_unslash( $_GET['file'] ) ) : '';
		check_admin_referer( 'wic_export_file_' . $token );
		$info = get_transient( 'wic_export_' . $token );
		if ( ! $info || (int) $info['user'] !== get_current_user_id() || ! current_user_can( 'wic_manage_settings' ) || ! in_array( $file, $info['files'], true ) ) {
			wp_die( esc_html__( 'That export has expired or is not yours.', 'wic-tp' ), '', array( 'response' => 403 ) );
		}
		$path = self::dir() . '/' . $token . '/' . str_replace( '/', '__', $file ) . '.php';
		if ( ! is_readable( $path ) ) {
			wp_die( esc_html__( 'That export has expired.', 'wic-tp' ), '', array( 'response' => 404 ) );
		}
		wic_audit( 'agency_full_export_file', 'agency', (int) $info['agency'], array( 'file' => $file ) );
		nocache_headers();
		header( 'Content-Type: ' . ( '.json' === substr( $file, -5 ) ? 'application/json' : 'text/csv' ) . '; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . sanitize_file_name( str_replace( '/', '-', $file ) ) . '"' );
		echo substr( (string) file_get_contents( $path ), strlen( self::GUARD ) ); // phpcs:ignore
		exit;
	}

	/** Fallback exports live a day. */
	public static function cleanup() {
		$dir = self::dir();
		foreach ( (array) glob( $dir . '/*', GLOB_ONLYDIR ) as $d ) {
			if ( filemtime( $d ) < time() - DAY_IN_SECONDS ) {
				array_map( 'unlink', (array) glob( $d . '/*' ) );
				@rmdir( $d ); // phpcs:ignore
			}
		}
	}

	/* ------------------------------------------------------------------ */
	/* Screen                                                             */
	/* ------------------------------------------------------------------ */

	public static function view( $uid ) {
		$agencies = self::allowed_agencies( $uid );
		$token    = isset( $_GET['token'] ) ? preg_replace( '/[^A-Za-z0-9]/', '', wp_unslash( $_GET['token'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$ready    = $token ? get_transient( 'wic_export_' . $token ) : null;
		?>
		<h2 class="wic-h"><?php esc_html_e( 'Export everything', 'wic-tp' ); ?></h2>
		<p class="wic-help"><?php esc_html_e( 'Everything this agency has on the platform, in open formats: a spreadsheet (CSV) for each kind of record — people, assignments, completions, every quiz answer, certificates, signatures, observed competency, classroom attendance, page views, video progress, sign-offs and the audit log — and the course content as JSON. This is what the agency takes with it when a contract ends. Passwords, keys and learners\' private notes are never included. Every export is written to the audit log.', 'wic-tp' ); ?></p>

		<?php if ( $ready && (int) $ready['user'] === (int) $uid ) : ?>
			<section class="wic-section wic-notice wic-notice--ok">
				<h3 class="wic-h3"><?php echo esc_html( sprintf( __( 'Export ready: %s', 'wic-tp' ), self::label( $ready['agency'] ) ) ); ?></h3>
				<p class="wic-help"><?php esc_html_e( 'This server cannot build a ZIP file, so each part is a separate download. The links work for 24 hours.', 'wic-tp' ); ?></p>
				<ul class="wic-list">
					<?php foreach ( $ready['files'] as $f ) : ?>
						<li><a href="<?php echo esc_url( wp_nonce_url( add_query_arg( array( 'action' => 'wic_agency_export_file', 'token' => $token, 'file' => $f ), admin_url( 'admin-post.php' ) ), 'wic_export_file_' . $token ) ); ?>"><?php echo esc_html( $f ); ?></a></li>
					<?php endforeach; ?>
				</ul>
			</section>
		<?php endif; ?>

		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="wic-form wic-panel">
			<input type="hidden" name="action" value="wic_agency_export">
			<?php wp_nonce_field( 'wic_agency_export' ); ?>
			<?php if ( count( $agencies ) > 1 ) : ?>
				<div class="wic-field">
					<label for="wic-exp-agency"><?php esc_html_e( 'Agency', 'wic-tp' ); ?></label>
					<select id="wic-exp-agency" name="agency">
						<?php foreach ( $agencies as $aid ) : ?>
							<option value="<?php echo (int) $aid; ?>"><?php echo esc_html( self::label( $aid ) ); ?></option>
						<?php endforeach; ?>
					</select>
				</div>
			<?php else : ?>
				<input type="hidden" name="agency" value="<?php echo (int) $agencies[0]; ?>">
				<p><strong><?php echo esc_html( self::label( $agencies[0] ) ); ?></strong></p>
			<?php endif; ?>
			<div class="wic-field">
				<label for="wic-exp-format"><?php esc_html_e( 'Format', 'wic-tp' ); ?></label>
				<select id="wic-exp-format" name="format">
					<option value="zip"><?php echo class_exists( 'ZipArchive' ) ? esc_html__( 'One ZIP file', 'wic-tp' ) : esc_html__( 'Separate files (this server cannot build ZIP files)', 'wic-tp' ); ?></option>
					<option value="files"><?php esc_html_e( 'Separate files', 'wic-tp' ); ?></option>
				</select>
			</div>
			<button type="submit" class="wic-btn wic-btn--primary"><?php esc_html_e( 'Export everything', 'wic-tp' ); ?></button>
		</form>

		<section class="wic-section">
			<h3 class="wic-h3"><?php esc_html_e( 'How long records are kept', 'wic-tp' ); ?></h3>
			<ul class="wic-list">
				<?php foreach ( $agencies as $aid ) : ?>
					<?php $y = WIC_Reports::retention_years_for_agency( $aid ); ?>
					<li><span><?php echo esc_html( self::label( $aid ) ); ?></span> <span><?php echo esc_html( $y > 0 ? sprintf( _n( 'Closed accounts reviewed for anonymising %d year after closing', 'Closed accounts reviewed for anonymising %d years after closing', $y, 'wic-tp' ), $y ) : __( 'Everything is kept', 'wic-tp' ) ); ?></span></li>
				<?php endforeach; ?>
			</ul>
			<p class="wic-help"><?php esc_html_e( 'Set per agency with "Records retention period" in the agency\'s settings. Completion records are never deleted; anonymising removes only the name and contact details.', 'wic-tp' ); ?></p>
		</section>
		<?php
	}
}

