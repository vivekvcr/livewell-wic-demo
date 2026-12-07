<?php
/**
 * Activity log: standard WordPress activity outside the portal code — accounts, sign-ins,
 * content and media edited in wp-admin, terms, ACF options pages, plugins, themes, core
 * updates, a curated set of site options, menus, widgets and privacy requests — written to
 * the same audit table as the portal's own entries, through wic_audit().
 *
 * How it stays cheap and quiet:
 * - Events are queued during the request and written once, at shutdown. That lets the log
 *   skip what the portal code already recorded for the same object in the same request
 *   (person_add, register, course_edit, slide_trash …), fold a new account's role into
 *   its "Account created" entry, and merge a post's several hooks into one row.
 * - Nothing is recorded without a signed-in user, except sign-in failures, registrations,
 *   password reset requests and updates (which run from cron).
 * - Autosaves and heartbeat requests are ignored; identical events are written once; a
 *   request writes at most `wic_activity_log_request_cap` rows (default 50) plus one summary.
 * - Bulk portal actions (staff import, course copy, demo reset …) cover their own writes.
 * - Passwords, application passwords, keys and option values of settings pages are never
 *   stored: settings pages log field names only.
 *
 * Bulk writers (the sample-data seeder, imports, migrations) pause it:
 *   WIC_Activity_Log::pause(); … WIC_Activity_Log::resume();
 * or do_action( 'wic_activity_log_pause' ) / do_action( 'wic_activity_log_resume' ),
 * or add_filter( 'wic_activity_log_enabled', '__return_false' ),
 * or define( 'WIC_ACTIVITY_LOG_DISABLED', true ) in wp-config.php.
 */

defined( 'ABSPATH' ) || exit;

add_filter(
	'wic_agency_defaults',
	function ( $d ) {
		return $d + array( 'audit_retention_days' => 0 );
	}
);

add_filter(
	'wic_agency_fields',
	function ( $f ) {
		$f['audit_retention_days'] = array( __( 'Keep audit log entries for this many days', 'wic-tp' ), 'number', __( '0 = keep forever (default). When set, entries older than this are deleted once a day.', 'wic-tp' ) );
		return $f;
	}
);

/** One retention period for the whole platform: one agency cannot shorten another's audit trail. */
add_filter(
	'wic_platform_only_settings',
	function ( $keys ) {
		$keys[] = 'audit_retention_days';
		return $keys;
	}
);

add_action( 'wic_activity_log_pause', array( 'WIC_Activity_Log', 'pause' ) );
add_action( 'wic_activity_log_resume', array( 'WIC_Activity_Log', 'resume' ) );
add_filter( 'wic_audit_labels', array( 'WIC_Activity_Log', 'labels' ) );
add_filter( 'wic_audit_categories', array( 'WIC_Activity_Log', 'categories' ) );
add_filter( 'wic_audit_action_categories', array( 'WIC_Activity_Log', 'action_categories' ) );
add_action( 'wic_audit_purge', array( 'WIC_Activity_Log', 'purge' ) );

add_action(
	'wic_init',
	function () {
		WIC_Activity_Log::init();
	}
);

class WIC_Activity_Log {

	/** Site options worth a record when they change. */
	const OPTIONS = array( 'blogname', 'blogdescription', 'siteurl', 'home', 'admin_email', 'new_admin_email', 'users_can_register', 'default_role', 'permalink_structure', 'page_on_front', 'page_for_posts', 'show_on_front', 'blog_public', 'timezone_string', 'WPLANG' );

	/** Post types that are internals, not content. */
	const SKIP_TYPES = array( 'revision', 'nav_menu_item', 'acf-field', 'acf-field-group', 'acf-post-type', 'acf-taxonomy', 'acf-ui-options-page', 'customize_changeset', 'oembed_cache', 'custom_css', 'scheduled-action', 'wp_font_face' );

	/** Taxonomies that are internals. nav_menu is logged as menus. */
	const SKIP_TAXONOMIES = array( 'post_format', 'wp_theme', 'wp_template_part_area', 'action-group' );

	/** Portal actions that create or change many records at once and are their own record of it. */
	const BULK_ACTIONS = array( 'staff_import', 'demo_agency_reset', 'demo_agency_create', 'catalog_seeded', 'course_import', 'scorm_import', 'agency_clone', 'external_import', 'transcript_import', 'video_list_import', 'course_copy', 'course_fork', 'course_fork_on_edit', 'job_role_bulk', 'assign_bulk' );

	/** What a bulk portal action covers: creations and edits. Deletions, sign-ins and site changes are always recorded. */
	const BULK_COVERS = array( 'user_created', 'user_updated', 'user_role_changed', 'user_role_added', 'user_role_removed', 'user_password_changed', 'post_created', 'post_updated', 'post_published', 'post_status_changed', 'post_trashed', 'post_untrashed', 'term_created', 'term_updated', 'media_uploaded', 'media_updated' );

	/** User meta written by the core profile form, as readable field names. */
	const USER_META = array(
		'first_name'  => 'first_name',
		'last_name'   => 'last_name',
		'nickname'    => 'nickname',
		'description' => 'bio',
		'locale'      => 'language',
	);

	/** Core user columns, as readable field names. */
	const USER_FIELDS = array(
		'user_email'    => 'email',
		'display_name'  => 'display_name',
		'user_login'    => 'login',
		'user_nicename' => 'slug',
		'user_url'      => 'website',
		'user_pass'     => 'password',
	);

	/** Core post fields compared on update. The password is reported as changed, never stored. */
	const POST_FIELDS = array(
		'post_title'     => 'title',
		'post_content'   => 'content',
		'post_excerpt'   => 'excerpt',
		'post_name'      => 'slug',
		'post_parent'    => 'parent',
		'menu_order'     => 'order',
		'post_author'    => 'author',
		'post_password'  => 'password',
		'comment_status' => 'comments',
		'post_date'      => 'date',
	);

	private static $paused     = 0;
	private static $queue      = array();
	private static $dropped    = 0;
	private static $writing    = false;
	private static $hooked     = false;
	private static $covered    = array();
	private static $portal     = false;
	private static $bulk       = false;
	private static $post_meta  = array();
	private static $post_terms = array();
	private static $user_meta  = array();
	private static $options    = array();
	private static $widgets    = array();
	private static $acf        = null;
	private static $acf_fields = array();
	private static $users_gone = array();
	private static $posts_gone = array();
	private static $plugins    = array();

	/* ------------------------------------------------------------------ */
	/* Public API                                                         */
	/* ------------------------------------------------------------------ */

	/** Stop recording until resume(). Calls nest: two pauses need two resumes. */
	public static function pause() {
		++self::$paused;
	}

	public static function resume() {
		self::$paused = max( 0, self::$paused - 1 );
	}

	public static function is_paused() {
		return self::$paused > 0;
	}

	/** Whether events are being recorded right now. */
	public static function enabled() {
		if ( self::$paused > 0 || self::$writing ) {
			return false;
		}
		if ( defined( 'WIC_ACTIVITY_LOG_DISABLED' ) && WIC_ACTIVITY_LOG_DISABLED ) {
			return false;
		}
		if ( ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || wp_installing() || self::quiet_request() ) {
			return false;
		}
		return (bool) apply_filters( 'wic_activity_log_enabled', true );
	}

	public static function init() {
		// The portal's own entries: what they cover is not logged twice.
		add_action( 'wic_audit_logged', array( __CLASS__, 'portal_logged' ), 10, 3 );

		// Accounts.
		add_action( 'user_register', array( __CLASS__, 'user_register' ), 20 );
		add_action( 'profile_update', array( __CLASS__, 'profile_update' ), 20, 2 );
		add_action( 'update_user_meta', array( __CLASS__, 'user_meta' ), 10, 4 );
		add_action( 'set_role', array( __CLASS__, 'set_role' ), 20, 3 );
		add_action( 'add_user_role', array( __CLASS__, 'add_user_role' ), 20, 2 );
		add_action( 'remove_user_role', array( __CLASS__, 'remove_user_role' ), 20, 2 );
		add_action( 'delete_user', array( __CLASS__, 'delete_user' ), 1 );
		add_action( 'deleted_user', array( __CLASS__, 'deleted_user' ), 20, 2 );
		add_action( 'wp_login', array( __CLASS__, 'login' ), 20, 2 );
		add_action( 'wp_logout', array( __CLASS__, 'logout' ), 20 );
		add_action( 'wp_login_failed', array( __CLASS__, 'login_failed' ), 20, 2 );
		add_action( 'retrieve_password', array( __CLASS__, 'retrieve_password' ), 20 );
		add_action( 'after_password_reset', array( __CLASS__, 'password_reset' ), 20 );
		add_action( 'wp_set_password', array( __CLASS__, 'set_password' ), 20, 2 );
		add_action( 'wp_create_application_password', array( __CLASS__, 'app_password_created' ), 20, 2 );
		add_action( 'wp_delete_application_password', array( __CLASS__, 'app_password_deleted' ), 20, 2 );

		// Content and media.
		add_action( 'transition_post_status', array( __CLASS__, 'transition' ), 20, 3 );
		add_action( 'post_updated', array( __CLASS__, 'post_updated' ), 20, 3 );
		add_action( 'before_delete_post', array( __CLASS__, 'before_delete_post' ), 1 );
		add_action( 'deleted_post', array( __CLASS__, 'deleted_post' ), 20 );
		add_action( 'added_post_meta', array( __CLASS__, 'post_meta' ), 20, 3 );
		add_action( 'updated_post_meta', array( __CLASS__, 'post_meta' ), 20, 3 );
		add_action( 'deleted_post_meta', array( __CLASS__, 'post_meta' ), 20, 3 );
		add_action( 'set_object_terms', array( __CLASS__, 'object_terms' ), 20, 6 );
		add_action( 'add_attachment', array( __CLASS__, 'media_uploaded' ), 20 );
		add_action( 'delete_attachment', array( __CLASS__, 'media_deleted' ), 1 );

		// Terms and menus.
		add_action( 'created_term', array( __CLASS__, 'term_created' ), 20, 3 );
		add_action( 'edited_term', array( __CLASS__, 'term_edited' ), 20, 3 );
		add_action( 'delete_term', array( __CLASS__, 'term_deleted' ), 20, 4 );
		add_action( 'wp_update_nav_menu', array( __CLASS__, 'menu_updated' ), 20 );

		// ACF options pages: the field names that changed, never their values.
		add_action( 'acf/save_post', array( __CLASS__, 'acf_start' ), 0 );
		add_action( 'acf/save_post', array( __CLASS__, 'acf_end' ), 999 );

		// Options: the curated site options, widgets, and ACF options-page fields.
		add_action( 'updated_option', array( __CLASS__, 'option_updated' ), 20, 3 );
		add_action( 'added_option', array( __CLASS__, 'option_added' ), 20, 2 );
		add_action( 'deleted_option', array( __CLASS__, 'option_deleted' ), 20 );
		add_action( 'customize_save_after', array( __CLASS__, 'customizer_saved' ), 20 );

		// Plugins, themes, core.
		add_action( 'activated_plugin', array( __CLASS__, 'plugin_activated' ), 20, 2 );
		add_action( 'deactivated_plugin', array( __CLASS__, 'plugin_deactivated' ), 20, 2 );
		add_action( 'delete_plugin', array( __CLASS__, 'before_plugin_delete' ), 1 );
		add_action( 'deleted_plugin', array( __CLASS__, 'plugin_deleted' ), 20, 2 );
		add_action( 'upgrader_process_complete', array( __CLASS__, 'upgraded' ), 20, 2 );
		add_action( 'switch_theme', array( __CLASS__, 'theme_switched' ), 20, 3 );
		add_action( 'deleted_theme', array( __CLASS__, 'theme_deleted' ), 20, 2 );
		add_action( '_core_updated_successfully', array( __CLASS__, 'core_updated' ), 20 );

		// Privacy requests, exports and erasures. Never the requester's email.
		add_action( 'user_request_action_confirmed', array( __CLASS__, 'privacy_confirmed' ), 20 );
		add_action( 'wp_privacy_personal_data_export_file_created', array( __CLASS__, 'privacy_export' ), 20, 4 );
		add_action( 'wp_privacy_personal_data_erased', array( __CLASS__, 'privacy_erased' ), 20 );

		// Retention: a daily purge only while a period is set.
		add_action( 'admin_init', array( __CLASS__, 'schedule' ) );
	}

	/* ------------------------------------------------------------------ */
	/* Labels and categories                                              */
	/* ------------------------------------------------------------------ */

	public static function labels( $labels ) {
		return $labels + array(
			'user_created'              => __( 'Account created', 'wic-tp' ),
			'user_updated'              => __( 'Account details changed', 'wic-tp' ),
			'user_role_changed'         => __( 'Role changed', 'wic-tp' ),
			'user_role_added'           => __( 'Role added', 'wic-tp' ),
			'user_role_removed'         => __( 'Role removed', 'wic-tp' ),
			'user_password_changed'     => __( 'Password changed', 'wic-tp' ),
			'user_deleted'              => __( 'Account deleted', 'wic-tp' ),
			'user_login'                => __( 'Signed in', 'wic-tp' ),
			'user_logout'               => __( 'Signed out', 'wic-tp' ),
			'user_login_failed'         => __( 'Sign-in failed', 'wic-tp' ),
			'password_reset_requested'  => __( 'Password reset requested', 'wic-tp' ),
			'password_reset'            => __( 'Password reset', 'wic-tp' ),
			'app_password_created'      => __( 'Application password created', 'wic-tp' ),
			'app_password_deleted'      => __( 'Application password revoked', 'wic-tp' ),
			'post_created'              => __( 'Content created', 'wic-tp' ),
			'post_updated'              => __( 'Content updated', 'wic-tp' ),
			'post_published'            => __( 'Content published', 'wic-tp' ),
			'post_status_changed'       => __( 'Content status changed', 'wic-tp' ),
			'post_trashed'              => __( 'Content moved to trash', 'wic-tp' ),
			'post_untrashed'            => __( 'Content restored from trash', 'wic-tp' ),
			'post_deleted'              => __( 'Content deleted permanently', 'wic-tp' ),
			'media_uploaded'            => __( 'Media uploaded', 'wic-tp' ),
			'media_updated'             => __( 'Media details changed', 'wic-tp' ),
			'media_deleted'             => __( 'Media deleted', 'wic-tp' ),
			'term_created'              => __( 'Term created', 'wic-tp' ),
			'term_updated'              => __( 'Term edited', 'wic-tp' ),
			'term_deleted'              => __( 'Term deleted', 'wic-tp' ),
			'menu_created'              => __( 'Menu created', 'wic-tp' ),
			'menu_updated'              => __( 'Menu updated', 'wic-tp' ),
			'menu_deleted'              => __( 'Menu deleted', 'wic-tp' ),
			'widgets_updated'           => __( 'Widgets updated', 'wic-tp' ),
			'customizer_saved'          => __( 'Customizer changes published', 'wic-tp' ),
			'options_saved'             => __( 'Settings page saved', 'wic-tp' ),
			'site_settings_changed'     => __( 'Site settings changed', 'wic-tp' ),
			'plugin_activated'          => __( 'Plugin activated', 'wic-tp' ),
			'plugin_deactivated'        => __( 'Plugin deactivated', 'wic-tp' ),
			'plugin_installed'          => __( 'Plugin installed', 'wic-tp' ),
			'plugin_updated'            => __( 'Plugin updated', 'wic-tp' ),
			'plugin_deleted'            => __( 'Plugin deleted', 'wic-tp' ),
			'theme_switched'            => __( 'Theme switched', 'wic-tp' ),
			'theme_installed'           => __( 'Theme installed', 'wic-tp' ),
			'theme_updated'             => __( 'Theme updated', 'wic-tp' ),
			'theme_deleted'             => __( 'Theme deleted', 'wic-tp' ),
			'core_updated'              => __( 'WordPress updated', 'wic-tp' ),
			'translations_updated'      => __( 'Translations updated', 'wic-tp' ),
			'privacy_request_created'   => __( 'Privacy request created', 'wic-tp' ),
			'privacy_request_confirmed' => __( 'Privacy request confirmed', 'wic-tp' ),
			'privacy_request_completed' => __( 'Privacy request completed', 'wic-tp' ),
			'privacy_export_created'    => __( 'Personal data export generated', 'wic-tp' ),
			'privacy_data_erased'       => __( 'Personal data erased', 'wic-tp' ),
			'audit_purged'              => __( 'Old audit entries purged', 'wic-tp' ),
			'audit_export'              => __( 'Audit log exported', 'wic-tp' ),
			'activity_log_truncated'    => __( 'More activity (summarised)', 'wic-tp' ),
		);
	}

	public static function categories( $cats ) {
		return array(
			'accounts' => __( 'Accounts & sign-in', 'wic-tp' ),
			'content'  => __( 'Content', 'wic-tp' ),
			'media'    => __( 'Media', 'wic-tp' ),
			'terms'    => __( 'Categories & tags', 'wic-tp' ),
			'settings' => __( 'Settings, menus & widgets', 'wic-tp' ),
			'site'     => __( 'Plugins, themes & updates', 'wic-tp' ),
			'privacy'  => __( 'Privacy requests', 'wic-tp' ),
			'system'   => __( 'Audit log', 'wic-tp' ),
		) + $cats;
	}

	public static function action_categories( $map ) {
		$groups = array(
			'accounts' => array( 'user_created', 'user_updated', 'user_role_changed', 'user_role_added', 'user_role_removed', 'user_password_changed', 'user_deleted', 'user_login', 'user_logout', 'user_login_failed', 'password_reset_requested', 'password_reset', 'app_password_created', 'app_password_deleted' ),
			'content'  => array( 'post_created', 'post_updated', 'post_published', 'post_status_changed', 'post_trashed', 'post_untrashed', 'post_deleted' ),
			'media'    => array( 'media_uploaded', 'media_updated', 'media_deleted' ),
			'terms'    => array( 'term_created', 'term_updated', 'term_deleted' ),
			'settings' => array( 'menu_created', 'menu_updated', 'menu_deleted', 'widgets_updated', 'customizer_saved', 'options_saved', 'site_settings_changed' ),
			'site'     => array( 'plugin_activated', 'plugin_deactivated', 'plugin_installed', 'plugin_updated', 'plugin_deleted', 'theme_switched', 'theme_installed', 'theme_updated', 'theme_deleted', 'core_updated', 'translations_updated' ),
			'privacy'  => array( 'privacy_request_created', 'privacy_request_confirmed', 'privacy_request_completed', 'privacy_export_created', 'privacy_data_erased' ),
			'system'   => array( 'audit_purged', 'audit_export', 'activity_log_truncated' ),
		);
		foreach ( $groups as $cat => $actions ) {
			foreach ( $actions as $a ) {
				$map[ $a ] = $cat;
			}
		}
		return $map;
	}

	/* ------------------------------------------------------------------ */
	/* Queue                                                              */
	/* ------------------------------------------------------------------ */

	/** Heartbeat and similar background admin-ajax calls are never activity. */
	private static function quiet_request() {
		static $quiet = null;
		if ( null === $quiet ) {
			$action = isset( $_REQUEST['action'] ) && is_string( $_REQUEST['action'] ) ? sanitize_key( wp_unslash( $_REQUEST['action'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
			$quiet  = wp_doing_ajax() && in_array( $action, array( 'heartbeat', 'wp-remove-post-lock', 'closed-postboxes', 'meta-box-order', 'hidden-columns', 'wp-compression-test', 'dashboard-widgets', 'health-check-site-status-result' ), true );
		}
		return $quiet;
	}

	private static function is_get() {
		return ! isset( $_SERVER['REQUEST_METHOD'] ) || 'GET' === strtoupper( sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) );
	}

	/** Where the request came from, recorded with account events. */
	private static function via() {
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			return 'cli';
		}
		if ( wp_doing_cron() ) {
			return 'cron';
		}
		if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
			return 'rest';
		}
		if ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) {
			return 'xmlrpc';
		}
		if ( wp_doing_ajax() ) {
			return 'ajax';
		}
		if ( isset( $GLOBALS['pagenow'] ) && 'wp-login.php' === $GLOBALS['pagenow'] ) {
			return 'login';
		}
		return is_admin() ? 'wp-admin' : 'site';
	}

	/**
	 * Queue one event. $system: recorded even with nobody signed in.
	 *
	 * @return bool Whether it was queued.
	 */
	private static function add( $action, $type, $id, $details = array(), $actor = null, $system = false ) {
		if ( ! self::enabled() ) {
			return false;
		}
		$actor = null === $actor ? get_current_user_id() : (int) $actor;
		if ( ! $actor && ! $system ) {
			return false; // A system write with no user: not activity.
		}
		if ( count( self::$queue ) >= 2000 ) {
			++self::$dropped;
			return false;
		}
		self::$queue[] = array(
			'action'  => $action,
			'type'    => (string) $type,
			'id'      => (int) $id,
			'details' => $details,
			'actor'   => $actor,
		);
		self::hook_shutdown();
		return true;
	}

	private static function hook_shutdown() {
		if ( ! self::$hooked ) {
			self::$hooked = true;
			add_action( 'shutdown', array( __CLASS__, 'flush' ), 5 );
		}
	}

	/** A portal entry was written: remember what it covers. */
	public static function portal_logged( $action, $type, $id = 0 ) {
		if ( self::$writing ) {
			return;
		}
		self::$portal = true;
		self::$covered[ $type . ':' . (int) $id ][] = $action;
		if ( in_array( $action, (array) apply_filters( 'wic_activity_log_bulk_actions', self::BULK_ACTIONS ), true ) ) {
			self::$bulk = true;
		}
	}

	/** Portal actions recorded for an object in this request. */
	private static function portal_actions( $type, $id ) {
		$out = isset( self::$covered[ $type . ':' . $id ] ) ? self::$covered[ $type . ':' . $id ] : array();
		// The portal names post types without the wic_ prefix: course, module, slide, doc …
		if ( 0 === strpos( $type, 'wic_' ) && isset( self::$covered[ substr( $type, 4 ) . ':' . $id ] ) ) {
			$out = array_merge( $out, self::$covered[ substr( $type, 4 ) . ':' . $id ] );
		}
		return $out;
	}

	/**
	 * Whether the portal already recorded this event in its own words. A new account is
	 * covered by the portal's creation entries (register, person_add …), a sign-in by
	 * sso_signin, a post by an edit-type entry (course_edit, slide_trash, requirement_save …).
	 * Partial entries such as course_targeting do not cover a post's other changes.
	 */
	private static function covered( $event, $type, $id ) {
		$actions = self::portal_actions( $type, $id );
		if ( ! $actions ) {
			return false;
		}
		if ( 'user_created' === $event ) {
			$cover = (array) apply_filters( 'wic_activity_log_user_create_actions', array( 'register', 'person_add', 'agency_admin_invite', 'demo_account', 'cmi5_provision', 'vendor_apply', 'sso_signin' ) );
			return (bool) array_intersect( $actions, $cover );
		}
		if ( 'user_login' === $event ) {
			return in_array( 'sso_signin', $actions, true );
		}
		foreach ( $actions as $a ) {
			if ( preg_match( '/_(create|edit|save|trash|delete|copy|fork|import)$/', $a ) ) {
				return true;
			}
		}
		return false;
	}

	/** A short, safe version of a value for the details column. */
	public static function clip( $v, $len = 120 ) {
		if ( is_bool( $v ) || null === $v ) {
			return $v;
		}
		if ( is_array( $v ) || is_object( $v ) ) {
			$v = wp_json_encode( $v );
		}
		$v = trim( wp_strip_all_tags( (string) $v ) );
		return strlen( $v ) > $len ? substr( $v, 0, $len - 1 ) . '…' : $v;
	}

	/** Write the request's events: merged, de-duplicated and capped. */
	public static function flush() {
		self::collect_pending();
		if ( ! self::$queue && ! self::$dropped ) {
			return;
		}
		$rows          = self::consolidate( self::$queue );
		$dropped       = self::$dropped;
		self::$queue   = array();
		self::$dropped = 0;
		$cap           = max( 1, (int) apply_filters( 'wic_activity_log_request_cap', 50 ) );
		$seen          = array();
		$written       = 0;
		$over          = array();
		self::$writing = true;
		foreach ( $rows as $r ) {
			$key = md5( $r['action'] . '|' . $r['type'] . '|' . $r['id'] . '|' . $r['actor'] . '|' . wp_json_encode( $r['details'] ) );
			if ( isset( $seen[ $key ] ) ) {
				continue;
			}
			$seen[ $key ] = true;
			if ( $written >= $cap ) {
				$over[ $r['action'] ] = isset( $over[ $r['action'] ] ) ? $over[ $r['action'] ] + 1 : 1;
				continue;
			}
			wic_audit( $r['action'], $r['type'], $r['id'], $r['details'], $r['actor'] );
			++$written;
		}
		if ( $over || $dropped ) {
			$details = array( 'not_listed' => array_sum( $over ) + $dropped, 'by_action' => $over );
			wic_audit( 'activity_log_truncated', 'request', 0, $details, get_current_user_id() );
		}
		self::$writing = false;
	}

	/** Changes gathered from option hooks become queued events. */
	private static function collect_pending() {
		if ( self::$options ) {
			self::add( 'site_settings_changed', 'option', 0, array( 'changes' => self::$options ) );
			self::$options = array();
		}
		if ( self::$widgets ) {
			self::add( 'widgets_updated', 'widgets', 0, array( 'options' => array_keys( self::$widgets ) ) );
			self::$widgets = array();
		}
	}

	/**
	 * One row per real change: a new account's role folds into "Account created", a post's
	 * several hooks become one row, and what the portal already recorded is left out.
	 */
	private static function consolidate( $queue ) {
		$created_users = array();
		$resets        = array();
		$created_menus = array();
		$created_terms = array();
		foreach ( $queue as $e ) {
			if ( 'user_created' === $e['action'] ) {
				$created_users[ $e['id'] ] = true;
			} elseif ( 'password_reset' === $e['action'] ) {
				$resets[ $e['id'] ] = true;
			} elseif ( 'menu_created' === $e['action'] ) {
				$created_menus[ $e['id'] ] = true;
			} elseif ( 'term_created' === $e['action'] ) {
				$created_terms[ $e['id'] ] = true;
			}
		}
		$bulk_covers = self::$bulk ? (array) apply_filters( 'wic_activity_log_bulk_covers', self::BULK_COVERS ) : array();

		$out   = array();
		$posts = array();
		$users = array();
		$roles = array();
		foreach ( $queue as $i => $e ) {
			$a = $e['action'];
			if ( $bulk_covers && in_array( $a, $bulk_covers, true ) ) {
				continue;
			}
			if ( 'user' === $e['type'] ) {
				if ( in_array( $a, array( 'user_role_changed', 'user_role_added', 'user_role_removed', 'user_updated', 'user_password_changed' ), true ) && isset( $created_users[ $e['id'] ] ) ) {
					continue; // Part of creating the account.
				}
				if ( 'user_password_changed' === $a && isset( $resets[ $e['id'] ] ) ) {
					continue; // The reset entry says it.
				}
				if ( in_array( $a, array( 'user_created', 'user_login' ), true ) && self::covered( $a, 'user', $e['id'] ) ) {
					continue; // The portal recorded this registration / sign-in in its own words.
				}
				if ( 'user_created' === $a ) {
					$u = get_userdata( $e['id'] );
					if ( $u ) {
						$e['details']['roles'] = array_values( (array) $u->roles );
					}
				}
				if ( in_array( $a, array( 'user_role_changed', 'user_role_added', 'user_role_removed' ), true ) ) {
					// However the roles were changed (set_role, or remove + add), one row: from → to.
					if ( ! isset( $roles[ $e['id'] ] ) ) {
						$roles[ $e['id'] ] = array(
							'at'      => $i,
							'from'    => null,
							'added'   => array(),
							'removed' => array(),
						);
						$out[ $i ]         = null;
					}
					$r = &$roles[ $e['id'] ];
					if ( 'user_role_changed' === $a ) {
						if ( null === $r['from'] ) {
							$r['from'] = $e['details']['from'];
						}
					} elseif ( 'user_role_added' === $a ) {
						$r['added'][] = $e['details']['role'];
					} else {
						$r['removed'][] = $e['details']['role'];
					}
					unset( $r );
					continue;
				}
				if ( 'user_updated' === $a ) {
					$users[ $e['id'] ] = isset( $users[ $e['id'] ] ) ? $users[ $e['id'] ] : $i;
					$first             = $users[ $e['id'] ];
					if ( $first !== $i ) {
						$out[ $first ]['details']['changed'] = array_merge( $out[ $first ]['details']['changed'], $e['details']['changed'] );
						continue;
					}
				}
			}
			if ( 'menu_updated' === $a && isset( $created_menus[ $e['id'] ] ) ) {
				continue;
			}
			if ( 'term_updated' === $a && isset( $created_terms[ $e['id'] ] ) ) {
				continue;
			}
			if ( 'options_saved' === $a && self::$portal ) {
				continue; // The platform settings pages write their own entry.
			}
			if ( ! empty( $e['post'] ) ) {
				$posts[ $e['id'] ][] = $e;
				$out[ 'p' . $e['id'] ] = null; // Keep the post's place in time order.
				continue;
			}
			$out[ $i ] = $e;
		}

		// User meta changes join the account's "details changed" row; a row with nothing changed goes.
		foreach ( $users as $uid => $i ) {
			if ( ! empty( self::$user_meta[ $uid ] ) ) {
				$out[ $i ]['details']['changed'] = array_merge( $out[ $i ]['details']['changed'], self::$user_meta[ $uid ] );
			}
			if ( empty( $out[ $i ]['details']['changed'] ) ) {
				unset( $out[ $i ] );
			}
		}
		self::$user_meta = array();

		foreach ( $roles as $uid => $r ) {
			$u   = get_userdata( $uid );
			$now = $u ? array_values( (array) $u->roles ) : array();
			if ( null === $r['from'] ) {
				// Before = now, minus what was added, plus what was removed.
				$from = array_values( array_unique( array_merge( array_diff( $now, $r['added'] ), $r['removed'] ) ) );
			} else {
				$from = $r['from'];
			}
			$a = $from;
			$b = $now;
			sort( $a );
			sort( $b );
			if ( $a === $b ) {
				unset( $out[ $r['at'] ] );
				continue;
			}
			$out[ $r['at'] ] = array(
				'action'  => 'user_role_changed',
				'type'    => 'user',
				'id'      => (int) $uid,
				'details' => array(
					'from' => $from,
					'to'   => $now,
				),
				'actor'   => $queue[ $r['at'] ]['actor'],
			);
		}

		foreach ( $posts as $pid => $events ) {
			$row = self::merge_post( $pid, $events );
			if ( $row ) {
				$out[ 'p' . $pid ] = $row;
			} else {
				unset( $out[ 'p' . $pid ] );
			}
		}
		self::$post_meta  = array();
		self::$post_terms = array();
		return array_values( array_filter( $out ) );
	}

	/** A post's events in one request, as one row. */
	private static function merge_post( $pid, $events ) {
		$order = array( 'post_deleted', 'media_deleted', 'post_created', 'media_uploaded', 'post_trashed', 'post_untrashed', 'post_published', 'post_status_changed', 'post_updated', 'media_updated' );
		$by    = array();
		foreach ( $events as $e ) {
			if ( ! isset( $by[ $e['action'] ] ) ) {
				$by[ $e['action'] ] = $e;
			} elseif ( isset( $e['details']['changed'] ) ) {
				$by[ $e['action'] ]['details']['changed'] = array_values( array_unique( array_merge( (array) $by[ $e['action'] ]['details']['changed'], $e['details']['changed'] ) ) );
			}
		}
		$row = null;
		foreach ( $order as $a ) {
			if ( isset( $by[ $a ] ) ) {
				$row = $by[ $a ];
				break;
			}
		}
		if ( ! $row ) {
			return null;
		}
		$deleted = in_array( $row['action'], array( 'post_deleted', 'media_deleted' ), true );
		if ( ! $deleted && self::covered( $row['action'], $row['type'], $pid ) ) {
			return null; // The portal recorded this edit (course_edit, slide_trash …).
		}
		if ( $deleted ) {
			unset( $row['post'] );
			return $row;
		}
		$changed = array();
		foreach ( array( 'post_updated', 'media_updated' ) as $a ) {
			if ( isset( $by[ $a ]['details']['changed'] ) ) {
				$changed = array_merge( $changed, $by[ $a ]['details']['changed'] );
			}
		}
		$d = $row['details'];
		unset( $d['changed'] );
		if ( in_array( $row['action'], array( 'post_updated', 'media_updated', 'post_published', 'post_status_changed' ), true ) ) {
			if ( $changed ) {
				$d['changed'] = array_values( array_unique( $changed ) );
			}
			if ( ! empty( self::$post_meta[ $pid ] ) ) {
				$d['meta'] = array_slice( array_keys( self::$post_meta[ $pid ] ), 0, 25 );
			}
			if ( ! empty( self::$post_terms[ $pid ] ) ) {
				$d['terms'] = array_keys( self::$post_terms[ $pid ] );
			}
			if ( in_array( $row['action'], array( 'post_updated', 'media_updated' ), true ) && empty( $d['changed'] ) && empty( $d['meta'] ) && empty( $d['terms'] ) ) {
				return null; // "Update" pressed with nothing changed.
			}
		}
		$row['details'] = $d;
		unset( $row['post'] );
		return $row;
	}

	private static function add_post( $action, $post, $details = array() ) {
		$details = array(
			'type'  => $post->post_type,
			'title' => self::clip( $post->post_title ),
		) + $details;
		if ( self::add( $action, $post->post_type, $post->ID, $details ) ) {
			self::$queue[ count( self::$queue ) - 1 ]['post'] = true;
		}
	}

	private static function tracked_post( $post ) {
		if ( ! $post instanceof WP_Post ) {
			return false;
		}
		$skip = (array) apply_filters( 'wic_activity_log_skip_post_types', self::SKIP_TYPES );
		return ! in_array( $post->post_type, $skip, true );
	}

	/* ------------------------------------------------------------------ */
	/* Accounts                                                           */
	/* ------------------------------------------------------------------ */

	public static function user_register( $user_id ) {
		$actor = get_current_user_id();
		$u     = get_userdata( $user_id );
		$via   = self::via();
		if ( $actor && $actor !== (int) $user_id ) {
			$source = 'admin';
		} elseif ( in_array( $via, array( 'cli', 'cron' ), true ) ) {
			$source = 'system';
		} else {
			$source = 'self_registration';
			$actor  = (int) $user_id;
		}
		self::add(
			'user_created',
			'user',
			$user_id,
			array(
				'login'  => $u ? $u->user_login : '',
				'roles'  => $u ? array_values( (array) $u->roles ) : array(),
				'source' => $source,
				'via'    => $via,
			),
			$actor,
			true
		);
	}

	public static function profile_update( $user_id, $old = null ) {
		if ( ! $old instanceof WP_User ) {
			return;
		}
		$new = get_userdata( $user_id );
		if ( ! $new ) {
			return;
		}
		$changed = array();
		foreach ( self::USER_FIELDS as $col => $label ) {
			$before = (string) $old->data->$col;
			$after  = (string) $new->data->$col;
			if ( $before === $after ) {
				continue;
			}
			// The password: that it changed, never the value or the hash.
			$changed[ $label ] = 'user_pass' === $col ? true : array(
				'from' => self::clip( $before, 100 ),
				'to'   => self::clip( $after, 100 ),
			);
		}
		self::add( 'user_updated', 'user', $user_id, array( 'changed' => $changed ) );
	}

	/** Core profile meta that changed (fires only when the value really changes). */
	public static function user_meta( $meta_id, $user_id, $key, $value ) {
		if ( ! isset( self::USER_META[ $key ] ) || ! self::enabled() ) {
			return;
		}
		$before = get_user_meta( $user_id, $key, true );
		if ( (string) $before === ( is_scalar( $value ) ? (string) $value : '' ) ) {
			return;
		}
		self::$user_meta[ (int) $user_id ][ self::USER_META[ $key ] ] = array(
			'from' => self::clip( $before, 100 ),
			'to'   => self::clip( $value, 100 ),
		);
	}

	public static function set_role( $user_id, $role, $old_roles = array() ) {
		$old_roles = array_values( (array) $old_roles );
		if ( array( $role ) === $old_roles ) {
			return;
		}
		self::add(
			'user_role_changed',
			'user',
			$user_id,
			array(
				'from' => $old_roles,
				'to'   => $role ? array( $role ) : array(),
			)
		);
	}

	public static function add_user_role( $user_id, $role ) {
		self::add( 'user_role_added', 'user', $user_id, array( 'role' => $role ) );
	}

	public static function remove_user_role( $user_id, $role ) {
		self::add( 'user_role_removed', 'user', $user_id, array( 'role' => $role ) );
	}

	/** Who is being deleted, captured while the account still exists. */
	public static function delete_user( $user_id ) {
		$u = get_userdata( $user_id );
		if ( $u ) {
			self::$users_gone[ (int) $user_id ] = array(
				'login'        => $u->user_login,
				'email'        => $u->user_email,
				'display_name' => self::clip( $u->display_name ),
				'roles'        => array_values( (array) $u->roles ),
			);
		}
	}

	public static function deleted_user( $user_id, $reassign = null ) {
		$d = isset( self::$users_gone[ (int) $user_id ] ) ? self::$users_gone[ (int) $user_id ] : array();
		if ( $reassign ) {
			$d['content_reassigned_to'] = (int) $reassign;
		}
		self::add( 'user_deleted', 'user', $user_id, $d );
		unset( self::$users_gone[ (int) $user_id ] );
	}

	public static function login( $login, $user = null ) {
		if ( $user instanceof WP_User ) {
			self::add( 'user_login', 'user', $user->ID, array( 'via' => self::via() ), $user->ID, true );
		}
	}

	public static function logout( $user_id = 0 ) {
		if ( $user_id ) {
			self::add( 'user_logout', 'user', $user_id, array(), $user_id, true );
		}
	}

	/** The username tried — never the password. */
	public static function login_failed( $username, $error = null ) {
		$username = self::clip( sanitize_text_field( (string) $username ), 60 );
		$user     = $username ? ( is_email( $username ) ? get_user_by( 'email', $username ) : get_user_by( 'login', $username ) ) : false;
		$details  = array( 'username' => $username );
		if ( is_wp_error( $error ) ) {
			$details['reason'] = $error->get_error_code();
		}
		self::add( 'user_login_failed', 'user', $user ? $user->ID : 0, $details, 0, true );
	}

	public static function retrieve_password( $login ) {
		$user = get_user_by( 'login', $login );
		self::add( 'password_reset_requested', 'user', $user ? $user->ID : 0, array( 'username' => self::clip( $login, 60 ) ), get_current_user_id(), true );
	}

	public static function password_reset( $user ) {
		if ( $user instanceof WP_User ) {
			self::add( 'password_reset', 'user', $user->ID, array(), get_current_user_id() ? get_current_user_id() : $user->ID, true );
		}
	}

	/** wp_set_password() (WP 6.2+). The first argument is the new password: it is ignored. */
	public static function set_password( $password, $user_id = 0 ) {
		unset( $password );
		if ( $user_id ) {
			self::add( 'user_password_changed', 'user', $user_id, array( 'via' => self::via() ) );
		}
	}

	/** The application password's name only; the password itself is never seen here. */
	public static function app_password_created( $user_id, $item = array() ) {
		self::add( 'app_password_created', 'user', $user_id, array( 'name' => self::clip( isset( $item['name'] ) ? $item['name'] : '', 80 ) ) );
	}

	public static function app_password_deleted( $user_id, $item = array() ) {
		self::add( 'app_password_deleted', 'user', $user_id, array( 'name' => self::clip( isset( $item['name'] ) ? $item['name'] : '', 80 ) ) );
	}

	/* ------------------------------------------------------------------ */
	/* Content and media                                                  */
	/* ------------------------------------------------------------------ */

	public static function transition( $new, $old, $post ) {
		if ( ! $post instanceof WP_Post || $new === $old ) {
			return;
		}
		if ( 'user_request' === $post->post_type ) {
			self::privacy_transition( $new, $old, $post );
			return;
		}
		if ( 'attachment' === $post->post_type || ! self::tracked_post( $post ) || in_array( $new, array( 'auto-draft', 'inherit' ), true ) ) {
			return;
		}
		if ( in_array( $old, array( 'new', 'auto-draft' ), true ) ) {
			if ( self::is_get() && in_array( $post->post_type, array( 'wp_global_styles', 'wp_navigation', 'wp_template', 'wp_template_part' ), true ) ) {
				return; // Created by core on first view of the editor, not by the person.
			}
			self::add_post( 'post_created', $post, array( 'status' => $new ) );
		} elseif ( 'trash' === $new ) {
			self::add_post( 'post_trashed', $post, array( 'from' => $old ) );
		} elseif ( 'trash' === $old ) {
			self::add_post( 'post_untrashed', $post, array( 'to' => $new ) );
		} elseif ( 'publish' === $new ) {
			self::add_post( 'post_published', $post, array( 'from' => $old ) );
		} else {
			self::add_post(
				'post_status_changed',
				$post,
				array(
					'from' => $old,
					'to'   => $new,
				)
			);
		}
	}

	public static function post_updated( $post_id, $after, $before ) {
		if ( ! self::tracked_post( $after ) || ! $before instanceof WP_Post || 'user_request' === $after->post_type ) {
			return;
		}
		if ( 'attachment' !== $after->post_type && in_array( $after->post_status, array( 'auto-draft', 'inherit' ), true ) ) {
			return;
		}
		$changed = array();
		foreach ( self::POST_FIELDS as $field => $label ) {
			if ( (string) $before->$field !== (string) $after->$field ) {
				$changed[] = $label;
			}
		}
		self::add_post( 'attachment' === $after->post_type ? 'media_updated' : 'post_updated', $after, array( 'changed' => $changed ) );
	}

	public static function before_delete_post( $post_id ) {
		$post = get_post( $post_id );
		if ( self::tracked_post( $post ) && ! in_array( $post->post_type, array( 'attachment', 'user_request' ), true ) ) {
			self::$posts_gone[ (int) $post_id ] = $post;
		}
	}

	public static function deleted_post( $post_id ) {
		if ( ! isset( self::$posts_gone[ (int) $post_id ] ) ) {
			return;
		}
		$post = self::$posts_gone[ (int) $post_id ];
		unset( self::$posts_gone[ (int) $post_id ] );
		if ( 'auto-draft' === $post->post_status ) {
			return; // Clean-up of an unsaved draft.
		}
		self::add_post( 'post_deleted', $post, array( 'status' => $post->post_status ) );
	}

	/** Meta keys that changed on a post, listed with its update. Internal keys (leading _) are left out. */
	public static function post_meta( $meta_id, $post_id, $key ) {
		if ( self::$paused || ( '_' === substr( (string) $key, 0, 1 ) && ! in_array( $key, array( '_thumbnail_id', '_wp_page_template' ), true ) ) ) {
			return;
		}
		if ( ! isset( self::$post_meta[ $post_id ] ) || count( self::$post_meta[ $post_id ] ) < 25 ) {
			self::$post_meta[ (int) $post_id ][ $key ] = true;
		}
	}

	public static function object_terms( $object_id, $terms, $tt_ids, $taxonomy, $append, $old_tt_ids ) {
		if ( self::$paused ) {
			return;
		}
		$a = array_map( 'intval', (array) $tt_ids );
		$b = array_map( 'intval', (array) $old_tt_ids );
		sort( $a );
		sort( $b );
		if ( $a !== $b ) {
			self::$post_terms[ (int) $object_id ][ $taxonomy ] = true;
		}
	}

	public static function media_uploaded( $post_id ) {
		$post = get_post( $post_id );
		if ( $post ) {
			self::add_post(
				'media_uploaded',
				$post,
				array(
					'file'   => self::clip( wp_basename( (string) $post->guid ), 100 ),
					'mime'   => $post->post_mime_type,
					'parent' => (int) $post->post_parent,
				)
			);
		}
	}

	public static function media_deleted( $post_id ) {
		$post = get_post( $post_id );
		if ( $post ) {
			$file = get_attached_file( $post_id );
			self::add_post( 'media_deleted', $post, array( 'file' => self::clip( $file ? wp_basename( $file ) : wp_basename( (string) $post->guid ), 100 ) ) );
		}
	}

	/* ------------------------------------------------------------------ */
	/* Terms and menus                                                    */
	/* ------------------------------------------------------------------ */

	private static function tracked_taxonomy( $taxonomy ) {
		return ! in_array( $taxonomy, (array) apply_filters( 'wic_activity_log_skip_taxonomies', self::SKIP_TAXONOMIES ), true );
	}

	public static function term_created( $term_id, $tt_id, $taxonomy ) {
		if ( ! self::tracked_taxonomy( $taxonomy ) ) {
			return;
		}
		$term = get_term( $term_id, $taxonomy );
		$name = $term && ! is_wp_error( $term ) ? self::clip( $term->name ) : '';
		if ( 'nav_menu' === $taxonomy ) {
			self::add( 'menu_created', 'menu', $term_id, array( 'name' => $name ) );
			return;
		}
		self::add(
			'term_created',
			'term',
			$term_id,
			array(
				'taxonomy' => $taxonomy,
				'name'     => $name,
			)
		);
	}

	public static function term_edited( $term_id, $tt_id, $taxonomy ) {
		if ( 'nav_menu' === $taxonomy || ! self::tracked_taxonomy( $taxonomy ) ) {
			return; // Menus: wp_update_nav_menu.
		}
		$term = get_term( $term_id, $taxonomy );
		self::add(
			'term_updated',
			'term',
			$term_id,
			array(
				'taxonomy' => $taxonomy,
				'name'     => $term && ! is_wp_error( $term ) ? self::clip( $term->name ) : '',
			)
		);
	}

	public static function term_deleted( $term_id, $tt_id, $taxonomy, $deleted = null ) {
		if ( ! self::tracked_taxonomy( $taxonomy ) ) {
			return;
		}
		$name = $deleted instanceof WP_Term ? self::clip( $deleted->name ) : '';
		if ( 'nav_menu' === $taxonomy ) {
			self::add( 'menu_deleted', 'menu', $term_id, array( 'name' => $name ) );
			return;
		}
		self::add(
			'term_deleted',
			'term',
			$term_id,
			array(
				'taxonomy' => $taxonomy,
				'name'     => $name,
			)
		);
	}

	public static function menu_updated( $menu_id ) {
		$menu = wp_get_nav_menu_object( $menu_id );
		self::add( 'menu_updated', 'menu', $menu_id, array( 'name' => $menu ? self::clip( $menu->name ) : '' ) );
	}

	/* ------------------------------------------------------------------ */
	/* ACF options pages                                                  */
	/* ------------------------------------------------------------------ */

	/** The options page a post_id belongs to, or null when it is a post, user, term, block … */
	private static function options_page( $post_id ) {
		if ( ! is_string( $post_id ) || is_numeric( $post_id ) || preg_match( '/^(user|term|comment|widget|block|nav_menu|nav_menu_item)_/', $post_id ) ) {
			return null;
		}
		if ( function_exists( 'acf_get_options_pages' ) ) {
			foreach ( (array) acf_get_options_pages() as $page ) {
				if ( isset( $page['post_id'] ) && $page['post_id'] === $post_id ) {
					return $page;
				}
			}
		}
		$screen = isset( $_POST['_acf_screen'] ) ? sanitize_key( wp_unslash( $_POST['_acf_screen'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- ACF verified it.
		if ( 'options' === $screen || in_array( $post_id, array( 'options', 'option' ), true ) ) {
			return array( 'post_id' => $post_id );
		}
		return null;
	}

	public static function acf_start( $post_id ) {
		if ( self::enabled() && self::options_page( $post_id ) ) {
			self::$acf        = $post_id;
			self::$acf_fields = array();
		}
	}

	public static function acf_end( $post_id ) {
		if ( null === self::$acf || self::$acf !== $post_id ) {
			return;
		}
		$page      = self::options_page( $post_id );
		self::$acf = null;
		$details   = array(
			'page'   => $post_id,
			'title'  => isset( $page['page_title'] ) ? self::clip( $page['page_title'] ) : '',
			'slug'   => isset( $page['menu_slug'] ) ? $page['menu_slug'] : '',
			'fields' => array_slice( array_keys( self::$acf_fields ), 0, 30 ),
		);
		if ( count( self::$acf_fields ) > 30 ) {
			$details['fields_total'] = count( self::$acf_fields );
		}
		self::add( 'options_saved', 'options_page', 0, $details );
	}

	/* ------------------------------------------------------------------ */
	/* Options                                                            */
	/* ------------------------------------------------------------------ */

	private static function option_changed( $option, $old, $value, $was_added = false ) {
		if ( null !== self::$acf ) {
			$prefix = self::$acf . '_';
			if ( 0 === strpos( $option, $prefix ) ) {
				self::$acf_fields[ substr( $option, strlen( $prefix ) ) ] = true;
			}
			return;
		}
		if ( in_array( $option, self::OPTIONS, true ) ) {
			if ( ! self::enabled() ) {
				return;
			}
			if ( 'new_admin_email' === $option && (string) $value === (string) get_option( 'admin_email' ) ) {
				return; // General Settings stores the unchanged address here on every save.
			}
			$from = isset( self::$options[ $option ] ) ? self::$options[ $option ]['from'] : ( $was_added ? '' : self::clip( $old, 200 ) );
			$to   = self::clip( $value, 200 );
			if ( (string) $from === (string) $to ) {
				unset( self::$options[ $option ] ); // First save of a default, or changed back.
				return;
			}
			self::$options[ $option ] = array(
				'from' => $from,
				'to'   => $to,
			);
			self::hook_shutdown();
			return;
		}
		if ( ( 'sidebars_widgets' === $option || 0 === strpos( $option, 'widget_' ) ) && ! self::is_get() && isset( $_SERVER['REQUEST_METHOD'] ) && self::enabled() ) {
			self::$widgets[ $option ] = true; // Only on a save: the widgets screen also tidies these when it loads.
			self::hook_shutdown();
		}
	}

	public static function option_updated( $option, $old, $value ) {
		self::option_changed( $option, $old, $value );
	}

	public static function option_added( $option, $value ) {
		self::option_changed( $option, '', $value, true );
	}

	public static function option_deleted( $option ) {
		if ( null !== self::$acf && 0 === strpos( $option, self::$acf . '_' ) ) {
			self::$acf_fields[ substr( $option, strlen( self::$acf ) + 1 ) ] = true;
		}
	}

	public static function customizer_saved( $manager ) {
		$ids = is_object( $manager ) && method_exists( $manager, 'unsanitized_post_values' ) ? array_keys( (array) $manager->unsanitized_post_values() ) : array();
		self::add( 'customizer_saved', 'customizer', 0, array( 'settings' => array_slice( $ids, 0, 20 ) ) );
	}

	/* ------------------------------------------------------------------ */
	/* Plugins, themes, core                                              */
	/* ------------------------------------------------------------------ */

	private static function plugin_name( $file ) {
		if ( isset( self::$plugins[ $file ] ) ) {
			return self::$plugins[ $file ];
		}
		$path = WP_PLUGIN_DIR . '/' . $file;
		if ( ! function_exists( 'get_plugin_data' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$data = is_readable( $path ) ? get_plugin_data( $path, false, false ) : array();
		return ! empty( $data['Name'] ) ? self::clip( $data['Name'] ) : $file;
	}

	private static function plugin_details( $file, $network = false ) {
		$d = array(
			'plugin' => $file,
			'name'   => self::plugin_name( $file ),
		);
		if ( $network ) {
			$d['network'] = true;
		}
		return $d;
	}

	public static function plugin_activated( $plugin, $network = false ) {
		self::add( 'plugin_activated', 'plugin', 0, self::plugin_details( $plugin, $network ), null, true );
	}

	public static function plugin_deactivated( $plugin, $network = false ) {
		self::add( 'plugin_deactivated', 'plugin', 0, self::plugin_details( $plugin, $network ), null, true );
	}

	public static function before_plugin_delete( $plugin ) {
		self::$plugins[ $plugin ] = self::plugin_name( $plugin );
	}

	public static function plugin_deleted( $plugin, $deleted ) {
		if ( $deleted ) {
			self::add( 'plugin_deleted', 'plugin', 0, self::plugin_details( $plugin ), null, true );
		}
	}

	/** Installs and updates of plugins, themes and translations. Core has its own hook. */
	public static function upgraded( $upgrader, $extra = array() ) {
		$type   = isset( $extra['type'] ) ? $extra['type'] : '';
		$action = isset( $extra['action'] ) ? $extra['action'] : '';
		if ( 'plugin' === $type ) {
			if ( 'install' === $action ) {
				$file = is_object( $upgrader ) && method_exists( $upgrader, 'plugin_info' ) ? (string) $upgrader->plugin_info() : '';
				$name = is_object( $upgrader ) && ! empty( $upgrader->new_plugin_data['Name'] ) ? $upgrader->new_plugin_data['Name'] : $file;
				self::add(
					'plugin_installed',
					'plugin',
					0,
					array(
						'plugin'  => $file,
						'name'    => self::clip( $name ),
						'version' => is_object( $upgrader ) && ! empty( $upgrader->new_plugin_data['Version'] ) ? $upgrader->new_plugin_data['Version'] : '',
					),
					null,
					true
				);
				return;
			}
			$files = isset( $extra['plugins'] ) ? (array) $extra['plugins'] : ( isset( $extra['plugin'] ) ? array( $extra['plugin'] ) : array() );
			foreach ( $files as $file ) {
				$d = self::plugin_details( $file );
				$v = get_file_data( WP_PLUGIN_DIR . '/' . $file, array( 'Version' => 'Version' ) );
				if ( ! empty( $v['Version'] ) ) {
					$d['version'] = $v['Version'];
				}
				self::add( 'plugin_updated', 'plugin', 0, $d, null, true );
			}
		} elseif ( 'theme' === $type ) {
			if ( 'install' === $action ) {
				$name = is_object( $upgrader ) && ! empty( $upgrader->new_theme_data['Name'] ) ? $upgrader->new_theme_data['Name'] : '';
				self::add( 'theme_installed', 'theme', 0, array( 'name' => self::clip( $name ) ), null, true );
				return;
			}
			$themes = isset( $extra['themes'] ) ? (array) $extra['themes'] : ( isset( $extra['theme'] ) ? array( $extra['theme'] ) : array() );
			foreach ( $themes as $slug ) {
				$t = wp_get_theme( $slug );
				self::add(
					'theme_updated',
					'theme',
					0,
					array(
						'theme'   => $slug,
						'version' => $t->exists() ? $t->get( 'Version' ) : '',
					),
					null,
					true
				);
			}
		} elseif ( 'translation' === $type ) {
			$items = isset( $extra['translations'] ) ? (array) $extra['translations'] : array();
			$langs = array();
			foreach ( $items as $t ) {
				if ( isset( $t['language'] ) ) {
					$langs[ $t['language'] ] = true;
				}
			}
			self::add(
				'translations_updated',
				'translation',
				0,
				array(
					'count'     => count( $items ),
					'languages' => array_keys( $langs ),
				),
				null,
				true
			);
		}
	}

	public static function theme_switched( $new_name, $new_theme = null, $old_theme = null ) {
		self::add(
			'theme_switched',
			'theme',
			0,
			array(
				'from' => $old_theme instanceof WP_Theme ? self::clip( $old_theme->get( 'Name' ) ) . ' (' . $old_theme->get_stylesheet() . ')' : '',
				'to'   => self::clip( $new_name ) . ( $new_theme instanceof WP_Theme ? ' (' . $new_theme->get_stylesheet() . ')' : '' ),
			),
			null,
			true
		);
	}

	public static function theme_deleted( $stylesheet, $deleted = true ) {
		if ( $deleted ) {
			self::add( 'theme_deleted', 'theme', 0, array( 'theme' => $stylesheet ), null, true );
		}
	}

	public static function core_updated( $version ) {
		self::add(
			'core_updated',
			'core',
			0,
			array(
				'from' => isset( $GLOBALS['wp_version'] ) ? $GLOBALS['wp_version'] : '',
				'to'   => $version,
			),
			null,
			true
		);
	}

	/* ------------------------------------------------------------------ */
	/* Privacy                                                            */
	/* ------------------------------------------------------------------ */

	/** Request type only: the title of a request is the person's email. */
	private static function privacy_transition( $new, $old, $post ) {
		$d = array( 'request_type' => $post->post_name );
		if ( 'new' === $old ) {
			self::add( 'privacy_request_created', 'privacy_request', $post->ID, $d );
		} elseif ( 'request-completed' === $new ) {
			self::add( 'privacy_request_completed', 'privacy_request', $post->ID, $d );
		}
	}

	public static function privacy_confirmed( $request_id ) {
		$r = get_post( $request_id );
		self::add( 'privacy_request_confirmed', 'privacy_request', $request_id, array( 'request_type' => $r ? $r->post_name : '' ), null, true );
	}

	/** No file paths or download URLs: those are private. */
	public static function privacy_export( $archive_path, $archive_url, $html_path, $request_id ) {
		self::add( 'privacy_export_created', 'privacy_request', $request_id );
	}

	public static function privacy_erased( $request_id ) {
		self::add( 'privacy_data_erased', 'privacy_request', $request_id );
	}

	/* ------------------------------------------------------------------ */
	/* Retention                                                          */
	/* ------------------------------------------------------------------ */

	public static function retention_days() {
		$opts = get_option( 'wic_agency', array() );
		return is_array( $opts ) && isset( $opts['audit_retention_days'] ) ? absint( $opts['audit_retention_days'] ) : 0;
	}

	/** Schedule the daily purge while a retention period is set; unschedule it otherwise. */
	public static function schedule() {
		$next = wp_next_scheduled( 'wic_audit_purge' );
		if ( self::retention_days() > 0 && ! $next ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'wic_audit_purge' );
		} elseif ( ! self::retention_days() && $next ) {
			wp_clear_scheduled_hook( 'wic_audit_purge' );
		}
	}

	public static function purge() {
		global $wpdb;
		$days = self::retention_days();
		if ( $days < 1 ) {
			return 0;
		}
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );
		$n      = (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM ' . wic_table( 'audit' ) . ' WHERE created_at < %s', $cutoff ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		if ( $n > 0 ) {
			wic_audit(
				'audit_purged',
				'audit',
				0,
				array(
					'days'    => $days,
					'before'  => $cutoff,
					'deleted' => $n,
				),
				0
			);
		}
		return $n;
	}
}
