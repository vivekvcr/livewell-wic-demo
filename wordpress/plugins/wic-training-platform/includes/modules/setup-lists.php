<?php
/**
 * The agency set-up lists (Product Definition section 05, set-up layer; #10, #41):
 * job roles, participant categories, WIC food lists and custom profile fields.
 *
 * These differ per agency, so they are settings, not code. Each list is one setting key
 * (`setup_job_roles`, `setup_participant_categories`, `setup_food_lists`,
 * `setup_profile_fields`) holding JSON, and is ALWAYS read through wic_setting() so any
 * per-agency override layered on that filter by the multi-agency module applies.
 *
 * Why not in the `wic_agency` option: the WP-admin settings screen rewrites every default
 * key with sanitize_text_field() on save, which would flatten these lists. They are stored
 * in their own option, keyed by agency ID, and surfaced as the setting's default (agency 0)
 * or through the `wic_setting` filter (other agencies).
 *
 * Job role sits beside the existing staff/intern group, it does not replace it: every place
 * that reads the group keeps working. Changing someone's job role re-runs the assignment
 * rules, which only ever add (section 09): nothing assigned or completed is removed.
 */

defined( 'ABSPATH' ) || exit;

/* ---------------------------------------------------------------------- */
/* Helpers other modules call                                             */
/* ---------------------------------------------------------------------- */

if ( ! function_exists( 'wic_job_roles' ) ) {
	/** key => label, from the agency's set-up list. */
	function wic_job_roles() {
		$out = array();
		foreach ( WIC_Setup::get_list( 'job_roles' ) as $r ) {
			$out[ $r['key'] ] = $r['label'];
		}
		return $out;
	}
}

if ( ! function_exists( 'wic_user_job_role' ) ) {
	/** A person's job role key, or '' when none has been set. */
	function wic_user_job_role( $user_id ) {
		return (string) get_user_meta( $user_id, 'wic_job_role', true );
	}
}

if ( ! function_exists( 'wic_job_role_label' ) ) {
	function wic_job_role_label( $key ) {
		$roles = wic_job_roles();
		if ( '' === (string) $key ) {
			return '—';
		}
		return isset( $roles[ $key ] ) ? $roles[ $key ] : ucwords( str_replace( '_', ' ', (string) $key ) );
	}
}

if ( ! function_exists( 'wic_set_user_job_role' ) ) {
	/**
	 * The one way a job role changes: audited, and the assignment rules re-run so the new
	 * role's courses arrive. Additive only — courses from the old role and all progress stay.
	 *
	 * @return bool Whether anything changed.
	 */
	function wic_set_user_job_role( $user_id, $key, $context = '' ) {
		$key = sanitize_key( (string) $key );
		if ( '' !== $key && ! array_key_exists( $key, wic_job_roles() ) ) {
			return false;
		}
		$old = wic_user_job_role( $user_id );
		if ( $old === $key ) {
			return false;
		}
		update_user_meta( $user_id, 'wic_job_role', $key );
		wic_audit( 'user_job_role', 'user', $user_id, array( 'from' => $old, 'to' => $key, 'via' => $context ) );
		if ( 'active' === wic_user_status( $user_id ) ) {
			WIC_Records::apply_rules( $user_id );
		}
		return true;
	}
}

add_filter(
	'wic_agency_defaults',
	function ( $d ) {
		foreach ( WIC_Setup::LISTS as $list ) {
			$d[ 'setup_' . $list ] = WIC_Setup::stored_json( 0, $list );
		}
		return $d;
	}
);

add_filter(
	'wic_role_defs',
	function ( $defs ) {
		// Translators review flagged Spanish and captions; authors and administrators can too.
		$defs['wic_translator'] = array(
			__( 'WIC Translator', 'wic-tp' ),
			array(
				'read'          => true,
				'wic_translate' => true,
			),
		);
		if ( isset( $defs['wic_admin'] ) ) {
			$defs['wic_admin'][1]['wic_translate'] = true;
		}
		if ( isset( $defs['wic_author'] ) ) {
			$defs['wic_author'][1]['wic_translate'] = true;
		}
		return $defs;
	}
);

class WIC_Setup {

	const LISTS  = array( 'job_roles', 'participant_categories', 'food_lists', 'profile_fields' );
	const OPTION = 'wic_setup_lists';
	const TYPES  = array( 'text', 'select', 'date' );

	public static function init() {
		add_filter( 'wic_setting', array( __CLASS__, 'agency_value' ), 5, 2 );
		add_filter( 'wic_portal_views', array( __CLASS__, 'views' ) );
		add_filter( 'wic_portal_views', array( __CLASS__, 'wrap_approvals' ), 99 );
		add_filter( 'wic_flash_messages', array( __CLASS__, 'messages' ) );
		add_action( 'admin_post_wic_setup_save', array( __CLASS__, 'handle_save' ) );
		add_action( 'admin_post_wic_course_targeting', array( __CLASS__, 'handle_course_targeting' ) );
		// Before the core approve handler (priority 10), so the rules it runs already see the job role.
		add_action( 'admin_post_wic_approve', array( __CLASS__, 'approve_job_role' ), 5 );
		// Registration form: custom profile fields, rendered into the shortcode output.
		add_filter( 'do_shortcode_tag', array( __CLASS__, 'registration_fields' ), 10, 2 );
		add_action( 'admin_post_nopriv_wic_register', array( __CLASS__, 'validate_registration' ), 5 );
		add_action( 'admin_post_wic_register', array( __CLASS__, 'validate_registration' ), 5 );
		add_action( 'user_register', array( __CLASS__, 'save_registration' ) );
		// WP-admin: the course targeting box and the job role / profile fields on the user screen are ACF groups (acf-course-boxes.php, acf-users.php).
	}

	/* ------------------------------------------------------------------ */
	/* Storage                                                            */
	/* ------------------------------------------------------------------ */

	/** Out-of-the-box lists: a starting point each agency edits, never hard-wired behaviour. */
	public static function defaults( $list ) {
		$rows = array();
		if ( 'job_roles' === $list ) {
			foreach ( array(
				'administrator'  => __( 'Administrator', 'wic-tp' ),
				'supervisor'     => __( 'Supervisor', 'wic-tp' ),
				'nutritionist'   => __( 'Nutritionist', 'wic-tp' ),
				'cpa'            => __( 'CPA', 'wic-tp' ),
				'peer_counselor' => __( 'Peer counselor', 'wic-tp' ),
				'clerk'          => __( 'Clerk', 'wic-tp' ),
				'intern'         => __( 'Intern', 'wic-tp' ),
				'vendor'         => __( 'Vendor', 'wic-tp' ),
			) as $k => $l ) {
				$rows[] = array( 'key' => $k, 'label' => $l );
			}
		} elseif ( 'participant_categories' === $list ) {
			foreach ( array(
				'pregnant'      => __( 'Pregnant', 'wic-tp' ),
				'breastfeeding' => __( 'Breastfeeding', 'wic-tp' ),
				'postpartum'    => __( 'Postpartum', 'wic-tp' ),
				'infant'        => __( 'Infant', 'wic-tp' ),
				'child'         => __( 'Child', 'wic-tp' ),
			) as $k => $l ) {
				$rows[] = array( 'key' => $k, 'label' => $l );
			}
		}
		return $rows;
	}

	private static function store() {
		$all = get_option( self::OPTION, array() );
		return is_array( $all ) ? $all : array();
	}

	/** The JSON stored for one agency, or the default list when that agency has never saved one. */
	public static function stored_json( $agency_id, $list ) {
		$all = self::store();
		if ( isset( $all[ (int) $agency_id ][ $list ] ) ) {
			return (string) $all[ (int) $agency_id ][ $list ];
		}
		return (int) $agency_id ? '' : (string) wp_json_encode( self::defaults( $list ) );
	}

	/** Another agency's own list, when it has one, answers wic_setting() for that agency. */
	public static function agency_value( $value, $key ) {
		if ( 0 !== strpos( (string) $key, 'setup_' ) ) {
			return $value;
		}
		$agency = wic_current_agency_id();
		if ( ! $agency && is_user_logged_in() ) {
			$agency = wic_user_agency_id( get_current_user_id() );
		}
		$all  = self::store();
		$list = substr( $key, 6 );
		if ( $agency && isset( $all[ $agency ][ $list ] ) ) {
			return (string) $all[ $agency ][ $list ];
		}
		return $value;
	}

	/** A list, read through wic_setting() so per-agency overrides apply. */
	public static function get_list( $list ) {
		$rows = json_decode( (string) wic_setting( 'setup_' . $list ), true );
		return is_array( $rows ) ? array_values( array_filter( $rows, 'is_array' ) ) : array();
	}

	private static function put_list( $agency_id, $list, $rows ) {
		$all                           = self::store();
		$all[ (int) $agency_id ][ $list ] = (string) wp_json_encode( array_values( $rows ) );
		update_option( self::OPTION, $all, false );
	}

	public static function participant_categories() {
		$out = array();
		foreach ( self::get_list( 'participant_categories' ) as $r ) {
			$out[ $r['key'] ] = $r['label'];
		}
		return $out;
	}

	public static function profile_fields() {
		return self::get_list( 'profile_fields' );
	}

	public static function course_job_roles( $course_id ) {
		return array_values( array_filter( (array) get_post_meta( $course_id, '_wic_job_roles', true ) ) );
	}

	public static function course_categories( $course_id ) {
		return array_values( array_filter( (array) get_post_meta( $course_id, '_wic_participant_categories', true ) ) );
	}

	/* ------------------------------------------------------------------ */
	/* Parsing the edit forms                                             */
	/* ------------------------------------------------------------------ */

	/**
	 * "key | Label" per line. A line with no key gets one made from the label. Keeping the
	 * key when relabelling is what keeps existing people and courses attached.
	 */
	private static function parse_key_label( $text ) {
		$rows = array();
		$seen = array();
		foreach ( preg_split( '/\r\n|\r|\n/', (string) $text ) as $line ) {
			$line = trim( $line );
			if ( '' === $line ) {
				continue;
			}
			$parts = array_map( 'trim', explode( '|', $line, 2 ) );
			if ( 2 === count( $parts ) ) {
				list( $key, $label ) = $parts;
			} else {
				$key   = '';
				$label = $parts[0];
			}
			$label = sanitize_text_field( $label );
			$key   = sanitize_key( str_replace( array( ' ', '-' ), '_', '' !== $key ? $key : remove_accents( $label ) ) );
			if ( '' === $key || '' === $label || isset( $seen[ $key ] ) ) {
				continue;
			}
			$seen[ $key ] = true;
			$rows[]       = array( 'key' => $key, 'label' => $label );
		}
		return $rows;
	}

	private static function key_label_text( $rows ) {
		$lines = array();
		foreach ( $rows as $r ) {
			$lines[] = $r['key'] . ' | ' . $r['label'];
		}
		return implode( "\n", $lines );
	}

	/* ------------------------------------------------------------------ */
	/* Portal views                                                       */
	/* ------------------------------------------------------------------ */

	public static function views( $views ) {
		$views['setup_lists']      = array(
			'label'    => __( 'Set-up lists', 'wic-tp' ),
			'group'    => 'agency',
			'cap'      => 'wic_manage_settings',
			'callback' => array( __CLASS__, 'view_setup' ),
			'order'    => 60,
		);
		$views['course_targeting'] = array(
			'label'    => __( 'Course job roles', 'wic-tp' ),
			'group'    => 'author',
			'cap'      => 'wic_manage_content',
			'callback' => array( __CLASS__, 'view_course_targeting' ),
			'order'    => 60,
		);
		$views['food_lists']       = array(
			'label'    => __( 'WIC food lists', 'wic-tp' ),
			'group'    => 'resources',
			'cap'      => 'read',
			'callback' => array( __CLASS__, 'view_food_lists' ),
			'order'    => 40,
		);
		return $views;
	}

	public static function messages( $m ) {
		$m['setup_saved']          = __( 'Set-up list saved.', 'wic-tp' );
		$m['targeting_saved']      = __( 'Course targeting saved. People already in those job roles have been given the course; nothing was removed.', 'wic-tp' );
		$m['err_setup_invalid']    = __( 'That list could not be saved.', 'wic-tp' );
		return $m;
	}

	private static function agency_note( $uid ) {
		$agency = wic_user_agency_id( $uid );
		$name   = class_exists( 'WIC_Agencies' ) ? WIC_Agencies::label( $agency ) : get_bloginfo( 'name' );
		echo '<p class="wic-help">' . esc_html( sprintf( __( 'These lists belong to %s. Other agencies keep their own.', 'wic-tp' ), $name ) ) . '</p>';
	}

	private static function form_open( $list ) {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="wic-form wic-panel wic-section">';
		echo '<input type="hidden" name="action" value="wic_setup_save"><input type="hidden" name="list" value="' . esc_attr( $list ) . '">';
		wp_nonce_field( 'wic_setup_save_' . $list );
	}

	public static function view_setup( $uid ) {
		$counts = array();
		foreach ( get_users( array( 'meta_key' => 'wic_job_role', 'fields' => 'ID' ) ) as $id ) {
			$k            = wic_user_job_role( $id );
			$counts[ $k ] = isset( $counts[ $k ] ) ? $counts[ $k ] + 1 : 1;
		}
		?>
		<h2 class="wic-h"><?php esc_html_e( 'Set-up lists', 'wic-tp' ); ?></h2>
		<?php self::agency_note( $uid ); ?>

		<?php self::form_open( 'job_roles' ); ?>
			<h3 class="wic-h3"><?php esc_html_e( 'Job roles', 'wic-tp' ); ?></h3>
			<p class="wic-help"><?php esc_html_e( 'Courses and assignment rules can target a job role, so a new nutritionist, clerk or vendor lands on the right courses without anyone assigning them. One per line as "key | Label". Keep the key when you rename a label; people and courses are attached to the key.', 'wic-tp' ); ?></p>
			<div class="wic-field"><label for="wic-setup-jr"><?php esc_html_e( 'Job roles', 'wic-tp' ); ?></label>
				<textarea id="wic-setup-jr" name="rows" rows="9"><?php echo esc_textarea( self::key_label_text( self::get_list( 'job_roles' ) ) ); ?></textarea></div>
			<?php if ( $counts ) : ?>
				<p class="wic-help"><?php
				$bits = array();
				foreach ( $counts as $k => $n ) {
					$bits[] = wic_job_role_label( $k ) . ': ' . $n;
				}
				echo esc_html( sprintf( __( 'In use: %s', 'wic-tp' ), implode( ', ', $bits ) ) );
				?></p>
			<?php endif; ?>
			<button type="submit" class="wic-btn wic-btn--primary"><?php esc_html_e( 'Save job roles', 'wic-tp' ); ?></button>
		</form>

		<?php self::form_open( 'participant_categories' ); ?>
			<h3 class="wic-h3"><?php esc_html_e( 'Participant categories', 'wic-tp' ); ?></h3>
			<p class="wic-help"><?php esc_html_e( 'Used to tag courses by the participants they are about. One per line as "key | Label".', 'wic-tp' ); ?></p>
			<div class="wic-field"><label for="wic-setup-pc"><?php esc_html_e( 'Participant categories', 'wic-tp' ); ?></label>
				<textarea id="wic-setup-pc" name="rows" rows="6"><?php echo esc_textarea( self::key_label_text( self::get_list( 'participant_categories' ) ) ); ?></textarea></div>
			<button type="submit" class="wic-btn wic-btn--primary"><?php esc_html_e( 'Save categories', 'wic-tp' ); ?></button>
		</form>

		<?php self::form_open( 'food_lists' ); ?>
			<h3 class="wic-h3"><?php esc_html_e( 'WIC food lists', 'wic-tp' ); ?></h3>
			<p class="wic-help"><?php esc_html_e( 'The approved food lists staff refer to. Shown under Resources. Tick "Remove" to take one off; clear the version to add a new one below.', 'wic-tp' ); ?></p>
			<div class="wic-table-wrap"><table class="wic-table">
				<thead><tr><th scope="col"><?php esc_html_e( 'Name', 'wic-tp' ); ?></th><th scope="col"><?php esc_html_e( 'Version', 'wic-tp' ); ?></th><th scope="col"><?php esc_html_e( 'Effective from', 'wic-tp' ); ?></th><th scope="col"><?php esc_html_e( 'Document link', 'wic-tp' ); ?></th><th scope="col"><?php esc_html_e( 'Remove', 'wic-tp' ); ?></th></tr></thead>
				<tbody>
				<?php
				$foods   = self::get_list( 'food_lists' );
				$foods[] = array();
				foreach ( $foods as $i => $f ) :
					$v = function ( $k ) use ( $f ) {
						return isset( $f[ $k ] ) ? (string) $f[ $k ] : '';
					};
					?>
					<tr>
						<td><label class="screen-reader-text" for="wic-fl-n-<?php echo (int) $i; ?>"><?php esc_html_e( 'Name', 'wic-tp' ); ?></label><input type="text" id="wic-fl-n-<?php echo (int) $i; ?>" name="rows[<?php echo (int) $i; ?>][name]" value="<?php echo esc_attr( $v( 'name' ) ); ?>" placeholder="<?php echo $v( 'name' ) ? '' : esc_attr__( 'New food list', 'wic-tp' ); ?>"></td>
						<td><label class="screen-reader-text" for="wic-fl-v-<?php echo (int) $i; ?>"><?php esc_html_e( 'Version', 'wic-tp' ); ?></label><input type="text" id="wic-fl-v-<?php echo (int) $i; ?>" name="rows[<?php echo (int) $i; ?>][version]" value="<?php echo esc_attr( $v( 'version' ) ); ?>" size="8"></td>
						<td><label class="screen-reader-text" for="wic-fl-e-<?php echo (int) $i; ?>"><?php esc_html_e( 'Effective from', 'wic-tp' ); ?></label><input type="date" id="wic-fl-e-<?php echo (int) $i; ?>" name="rows[<?php echo (int) $i; ?>][effective]" value="<?php echo esc_attr( $v( 'effective' ) ); ?>"></td>
						<td><label class="screen-reader-text" for="wic-fl-u-<?php echo (int) $i; ?>"><?php esc_html_e( 'Document link', 'wic-tp' ); ?></label><input type="url" id="wic-fl-u-<?php echo (int) $i; ?>" name="rows[<?php echo (int) $i; ?>][url]" value="<?php echo esc_attr( $v( 'url' ) ); ?>"></td>
						<td><?php if ( $v( 'name' ) ) : ?><label><input type="checkbox" name="rows[<?php echo (int) $i; ?>][remove]" value="1"><span class="screen-reader-text"> <?php echo esc_html( $v( 'name' ) ); ?></span></label><?php endif; ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table></div>
			<button type="submit" class="wic-btn wic-btn--primary"><?php esc_html_e( 'Save food lists', 'wic-tp' ); ?></button>
		</form>

		<?php self::form_open( 'profile_fields' ); ?>
			<h3 class="wic-h3"><?php esc_html_e( 'Profile fields', 'wic-tp' ); ?></h3>
			<p class="wic-help"><?php esc_html_e( 'Extra details the agency keeps on each person. They appear on the registration form and on the person record. For a list, give the choices separated by commas.', 'wic-tp' ); ?></p>
			<div class="wic-table-wrap"><table class="wic-table">
				<thead><tr><th scope="col"><?php esc_html_e( 'Label', 'wic-tp' ); ?></th><th scope="col"><?php esc_html_e( 'Type', 'wic-tp' ); ?></th><th scope="col"><?php esc_html_e( 'Required', 'wic-tp' ); ?></th><th scope="col"><?php esc_html_e( 'Choices', 'wic-tp' ); ?></th><th scope="col"><?php esc_html_e( 'Remove', 'wic-tp' ); ?></th></tr></thead>
				<tbody>
				<?php
				$fields   = self::profile_fields();
				$fields[] = array();
				$types    = array(
					'text'   => __( 'Text', 'wic-tp' ),
					'select' => __( 'Choose from a list', 'wic-tp' ),
					'date'   => __( 'Date', 'wic-tp' ),
				);
				foreach ( $fields as $i => $f ) :
					$label = isset( $f['label'] ) ? (string) $f['label'] : '';
					?>
					<tr>
						<td><input type="hidden" name="rows[<?php echo (int) $i; ?>][key]" value="<?php echo esc_attr( isset( $f['key'] ) ? $f['key'] : '' ); ?>">
							<label class="screen-reader-text" for="wic-pf-l-<?php echo (int) $i; ?>"><?php esc_html_e( 'Label', 'wic-tp' ); ?></label><input type="text" id="wic-pf-l-<?php echo (int) $i; ?>" name="rows[<?php echo (int) $i; ?>][label]" value="<?php echo esc_attr( $label ); ?>" placeholder="<?php echo $label ? '' : esc_attr__( 'New field', 'wic-tp' ); ?>"></td>
						<td><label class="screen-reader-text" for="wic-pf-t-<?php echo (int) $i; ?>"><?php esc_html_e( 'Type', 'wic-tp' ); ?></label><select id="wic-pf-t-<?php echo (int) $i; ?>" name="rows[<?php echo (int) $i; ?>][type]">
							<?php foreach ( $types as $tk => $tl ) : ?>
								<option value="<?php echo esc_attr( $tk ); ?>" <?php selected( isset( $f['type'] ) ? $f['type'] : 'text', $tk ); ?>><?php echo esc_html( $tl ); ?></option>
							<?php endforeach; ?>
						</select></td>
						<td><label><input type="checkbox" name="rows[<?php echo (int) $i; ?>][required]" value="1" <?php checked( ! empty( $f['required'] ) ); ?>><span class="screen-reader-text"> <?php esc_html_e( 'Required', 'wic-tp' ); ?></span></label></td>
						<td><label class="screen-reader-text" for="wic-pf-o-<?php echo (int) $i; ?>"><?php esc_html_e( 'Choices', 'wic-tp' ); ?></label><input type="text" id="wic-pf-o-<?php echo (int) $i; ?>" name="rows[<?php echo (int) $i; ?>][options]" value="<?php echo esc_attr( isset( $f['options'] ) ? implode( ', ', (array) $f['options'] ) : '' ); ?>"></td>
						<td><?php if ( $label ) : ?><label><input type="checkbox" name="rows[<?php echo (int) $i; ?>][remove]" value="1"><span class="screen-reader-text"> <?php echo esc_html( $label ); ?></span></label><?php endif; ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table></div>
			<p class="wic-help"><?php esc_html_e( 'Removing a field hides it; values already given are kept on the account.', 'wic-tp' ); ?></p>
			<button type="submit" class="wic-btn wic-btn--primary"><?php esc_html_e( 'Save profile fields', 'wic-tp' ); ?></button>
		</form>
		<?php
	}

	public static function handle_save() {
		$list = isset( $_POST['list'] ) ? sanitize_key( $_POST['list'] ) : '';
		check_admin_referer( 'wic_setup_save_' . $list );
		if ( ! current_user_can( 'wic_manage_settings' ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'wic-tp' ), '', array( 'response' => 403 ) );
		}
		if ( ! in_array( $list, self::LISTS, true ) ) {
			WIC_Portal::back( 'setup_lists', 'err_setup_invalid' );
		}
		$raw  = isset( $_POST['rows'] ) ? wp_unslash( $_POST['rows'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- sanitised per field below.
		$rows = array();
		if ( in_array( $list, array( 'job_roles', 'participant_categories' ), true ) ) {
			$rows = self::parse_key_label( is_string( $raw ) ? $raw : '' );
		} elseif ( 'food_lists' === $list ) {
			foreach ( (array) $raw as $r ) {
				$name = sanitize_text_field( isset( $r['name'] ) ? $r['name'] : '' );
				if ( '' === $name || ! empty( $r['remove'] ) ) {
					continue;
				}
				$eff    = isset( $r['effective'] ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/', $r['effective'] ) ? $r['effective'] : '';
				$rows[] = array(
					'name'      => $name,
					'version'   => sanitize_text_field( isset( $r['version'] ) ? $r['version'] : '' ),
					'effective' => $eff,
					'url'       => esc_url_raw( isset( $r['url'] ) ? $r['url'] : '' ),
				);
			}
		} else {
			$seen = array();
			foreach ( (array) $raw as $r ) {
				$label = sanitize_text_field( isset( $r['label'] ) ? $r['label'] : '' );
				if ( '' === $label || ! empty( $r['remove'] ) ) {
					continue;
				}
				$key = sanitize_key( isset( $r['key'] ) && '' !== $r['key'] ? $r['key'] : str_replace( array( ' ', '-' ), '_', remove_accents( $label ) ) );
				if ( '' === $key || isset( $seen[ $key ] ) ) {
					continue;
				}
				$seen[ $key ] = true;
				$type         = isset( $r['type'] ) && in_array( $r['type'], self::TYPES, true ) ? $r['type'] : 'text';
				$options      = array();
				foreach ( explode( ',', isset( $r['options'] ) ? (string) $r['options'] : '' ) as $o ) {
					$o = sanitize_text_field( $o );
					if ( '' !== $o ) {
						$options[] = $o;
					}
				}
				if ( 'select' === $type && ! $options ) {
					$type = 'text';
				}
				$rows[] = array(
					'key'      => $key,
					'label'    => $label,
					'type'     => $type,
					'required' => ! empty( $r['required'] ),
					'options'  => $options,
				);
			}
		}
		$agency = wic_user_agency_id( get_current_user_id() );
		self::put_list( $agency, $list, $rows );
		wic_audit( 'setup_list_saved', 'settings', $agency, array( 'list' => $list, 'count' => count( $rows ) ) );
		WIC_Portal::back( 'setup_lists', 'setup_saved' );
	}

	/* ------------------------------------------------------------------ */
	/* Resources: food lists                                              */
	/* ------------------------------------------------------------------ */

	public static function view_food_lists( $uid ) {
		$foods = self::get_list( 'food_lists' );
		?>
		<h2 class="wic-h"><?php esc_html_e( 'WIC food lists', 'wic-tp' ); ?></h2>
		<p class="wic-help"><?php esc_html_e( 'The approved food lists for this agency. Always check the version before advising a participant.', 'wic-tp' ); ?></p>
		<?php if ( ! $foods ) : ?>
			<div class="wic-empty"><p><?php esc_html_e( 'No food lists have been added yet.', 'wic-tp' ); ?></p></div>
		<?php else : ?>
			<div class="wic-table-wrap"><table class="wic-table">
				<thead><tr><th scope="col"><?php esc_html_e( 'Food list', 'wic-tp' ); ?></th><th scope="col"><?php esc_html_e( 'Version', 'wic-tp' ); ?></th><th scope="col"><?php esc_html_e( 'Effective from', 'wic-tp' ); ?></th><th scope="col"><?php esc_html_e( 'Document', 'wic-tp' ); ?></th></tr></thead>
				<tbody>
				<?php foreach ( $foods as $f ) : ?>
					<tr>
						<td><?php echo esc_html( $f['name'] ); ?></td>
						<td><?php echo esc_html( '' !== $f['version'] ? $f['version'] : '—' ); ?></td>
						<td><?php echo esc_html( ! empty( $f['effective'] ) ? wic_format_date( $f['effective'] ) : '—' ); ?></td>
						<td><?php if ( ! empty( $f['url'] ) ) : ?><a href="<?php echo esc_url( $f['url'] ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Open', 'wic-tp' ); ?><span class="screen-reader-text"> <?php echo esc_html( $f['name'] ); ?> <?php esc_html_e( '(opens in a new tab)', 'wic-tp' ); ?></span></a><?php else : ?>—<?php endif; ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table></div>
		<?php endif; ?>
		<?php
	}

	/* ------------------------------------------------------------------ */
	/* Course targeting: job roles and participant categories             */
	/* ------------------------------------------------------------------ */

	/** Everyone active whose job role is one of these — they get the course now, additively. */
	public static function assign_to_job_roles( $course_id, $keys ) {
		if ( ! $keys || 'publish' !== get_post_status( $course_id ) ) {
			return 0;
		}
		$n = 0;
		$ids = get_users(
			array(
				'meta_key'     => 'wic_job_role',
				'meta_value'   => array_values( $keys ),
				'meta_compare' => 'IN',
				'fields'       => 'ID',
			)
		);
		foreach ( $ids as $id ) {
			if ( 'active' === wic_user_status( $id ) ) {
				WIC_Records::apply_rules( (int) $id );
				++$n;
			}
		}
		return $n;
	}

	private static function save_targeting( $course_id, $jobs, $cats ) {
		$jobs = array_values( array_intersect( array_map( 'sanitize_key', (array) $jobs ), array_keys( wic_job_roles() ) ) );
		$cats = array_values( array_intersect( array_map( 'sanitize_key', (array) $cats ), array_keys( self::participant_categories() ) ) );
		$old  = self::course_job_roles( $course_id );
		update_post_meta( $course_id, '_wic_job_roles', $jobs );
		update_post_meta( $course_id, '_wic_participant_categories', $cats );
		if ( $old !== $jobs || self::course_categories( $course_id ) !== $cats ) {
			wic_audit( 'course_targeting', 'course', $course_id, array( 'job_roles' => $jobs, 'categories' => $cats ) );
		}
		$added = array_diff( $jobs, $old );
		if ( $added ) {
			self::assign_to_job_roles( $course_id, $added );
		}
	}

	/** Save a course's targeting from the ACF course box (acf-course-boxes.php): same audit and assignment. */
	public static function apply_course_targeting( $course_id, $jobs, $cats ) {
		self::save_targeting( $course_id, $jobs, $cats );
	}

	private static function checkboxes( $name, $options, $checked, $legend ) {
		echo '<fieldset class="wic-field"><legend>' . esc_html( $legend ) . '</legend>';
		if ( ! $options ) {
			echo '<p class="wic-help">' . esc_html__( 'None set up yet — add them under Set-up lists.', 'wic-tp' ) . '</p>';
		}
		foreach ( $options as $k => $l ) {
			echo '<label style="margin-right:12px;display:inline-block"><input type="checkbox" name="' . esc_attr( $name ) . '[]" value="' . esc_attr( $k ) . '" ' . checked( in_array( (string) $k, (array) $checked, true ), true, false ) . '> ' . esc_html( $l ) . '</label>';
		}
		echo '</fieldset>';
	}

	public static function view_course_targeting( $uid ) {
		$courses = get_posts(
			array(
				'post_type'      => 'wic_course',
				'post_status'    => array( 'publish', 'draft', 'pending' ),
				'posts_per_page' => -1,
				'orderby'        => 'title',
				'order'          => 'ASC',
			)
		);
		$jobs    = wic_job_roles();
		$cats    = self::participant_categories();
		?>
		<h2 class="wic-h"><?php esc_html_e( 'Course job roles and participant categories', 'wic-tp' ); ?></h2>
		<p class="wic-help"><?php esc_html_e( 'A course set to a job role assigns itself to everyone in that role: people already here as soon as you save, and new starters when they are approved or change role. Nothing is ever taken away from anyone.', 'wic-tp' ); ?></p>
		<?php if ( ! $courses ) : ?>
			<div class="wic-empty"><p><?php esc_html_e( 'No courses yet.', 'wic-tp' ); ?></p></div>
			<?php
			return;
		endif;
		foreach ( $courses as $c ) :
			if ( ! current_user_can( 'edit_post', $c->ID ) ) {
				continue;
			}
			?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="wic-form wic-panel wic-section">
				<h3 class="wic-h3"><?php echo esc_html( $c->post_title ); ?><?php echo 'publish' !== $c->post_status ? ' <span class="wic-tag">' . esc_html__( 'Draft', 'wic-tp' ) . '</span>' : ''; ?></h3>
				<input type="hidden" name="action" value="wic_course_targeting">
				<input type="hidden" name="course" value="<?php echo (int) $c->ID; ?>">
				<?php wp_nonce_field( 'wic_course_targeting_' . $c->ID ); ?>
				<?php self::checkboxes( 'job_roles', $jobs, self::course_job_roles( $c->ID ), __( 'Assign to job roles', 'wic-tp' ) ); ?>
				<?php self::checkboxes( 'categories', $cats, self::course_categories( $c->ID ), __( 'Participant categories', 'wic-tp' ) ); ?>
				<button type="submit" class="wic-btn wic-btn--small wic-btn--primary"><?php esc_html_e( 'Save', 'wic-tp' ); ?><span class="screen-reader-text"> <?php echo esc_html( $c->post_title ); ?></span></button>
			</form>
		<?php endforeach; ?>
		<?php
	}

	public static function handle_course_targeting() {
		$id = isset( $_POST['course'] ) ? absint( $_POST['course'] ) : 0;
		check_admin_referer( 'wic_course_targeting_' . $id );
		if ( 'wic_course' !== get_post_type( $id ) || ! current_user_can( 'wic_manage_content' ) || ! current_user_can( 'edit_post', $id ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'wic-tp' ), '', array( 'response' => 403 ) );
		}
		self::save_targeting( $id, isset( $_POST['job_roles'] ) ? (array) wp_unslash( $_POST['job_roles'] ) : array(), isset( $_POST['categories'] ) ? (array) wp_unslash( $_POST['categories'] ) : array() ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- whitelisted in save_targeting().
		WIC_Portal::back( 'course_targeting', 'targeting_saved' );
	}

	/* ------------------------------------------------------------------ */
	/* Approvals: the approver sets the job role, like the group          */
	/* ------------------------------------------------------------------ */

	/** A job role select beside each approval's group select. The core view has no hook, so its output is extended. */
	public static function wrap_approvals( $views ) {
		if ( empty( $views['approvals']['callback'] ) || ! wic_job_roles() ) {
			return $views;
		}
		$orig                           = $views['approvals']['callback'];
		$views['approvals']['callback'] = function ( $uid ) use ( $orig ) {
			ob_start();
			call_user_func( $orig, $uid );
			$html = (string) ob_get_clean();
			echo preg_replace_callback( // phpcs:ignore WordPress.Security.EscapeOutput -- the original view escapes its own output; the inserted select is escaped below.
				'#<input type="hidden" name="user" value="(\d+)">(.*?)(<button type="submit" name="action" value="wic_approve")#s',
				function ( $m ) {
					$id  = (int) $m[1];
					$sel = '<label for="wic-jr-' . $id . '">' . esc_html__( 'Job role', 'wic-tp' ) . '</label> <select name="job_role" id="wic-jr-' . $id . '"><option value="">' . esc_html__( '— Not set —', 'wic-tp' ) . '</option>';
					foreach ( wic_job_roles() as $k => $l ) {
						$sel .= '<option value="' . esc_attr( $k ) . '" ' . selected( wic_user_job_role( $id ), $k, false ) . '>' . esc_html( $l ) . '</option>';
					}
					$sel .= '</select> ';
					return '<input type="hidden" name="user" value="' . $id . '">' . $m[2] . $sel . $m[3];
				},
				$html
			);
		};
		return $views;
	}

	/** Runs before the core approval, which then applies rules with the job role already in place. */
	public static function approve_job_role() {
		$user = isset( $_POST['user'] ) ? absint( $_POST['user'] ) : 0;
		if ( ! isset( $_POST['job_role'] ) || ! $user ) {
			return;
		}
		check_admin_referer( 'wic_decide_' . $user );
		if ( ! WIC_Registration::can_approve( get_current_user_id(), $user ) ) {
			return; // The core handler refuses it.
		}
		$key = sanitize_key( wp_unslash( $_POST['job_role'] ) );
		if ( '' === $key || array_key_exists( $key, wic_job_roles() ) ) {
			update_user_meta( $user, 'wic_job_role', $key );
			wic_audit( 'user_job_role', 'user', $user, array( 'to' => $key, 'via' => 'approval' ) );
		}
	}

	/* ------------------------------------------------------------------ */
	/* Custom profile fields                                              */
	/* ------------------------------------------------------------------ */

	public static function field_value( $user_id, $key ) {
		return (string) get_user_meta( $user_id, 'wic_pf_' . $key, true );
	}

	/** Display form of a stored value. */
	public static function display_value( $f, $v ) {
		if ( '' === $v ) {
			return '—';
		}
		return 'date' === $f['type'] ? wic_format_date( $v ) : $v;
	}

	/** One input for a profile field. $prefix keeps IDs unique when the form appears twice. */
	public static function field_input( $f, $value, $prefix = 'wic-pf' ) {
		$id   = $prefix . '-' . $f['key'];
		$name = 'wic_pf[' . $f['key'] . ']';
		$req  = ! empty( $f['required'] ) ? ' required' : '';
		$out  = '<div class="wic-field"><label for="' . esc_attr( $id ) . '">' . esc_html( $f['label'] ) . ( ! empty( $f['required'] ) ? '' : ' <span class="wic-meta">' . esc_html__( '(optional)', 'wic-tp' ) . '</span>' ) . '</label>';
		if ( 'select' === $f['type'] ) {
			$out .= '<select id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '"' . $req . '><option value="">' . esc_html__( 'Choose…', 'wic-tp' ) . '</option>';
			foreach ( (array) $f['options'] as $o ) {
				$out .= '<option value="' . esc_attr( $o ) . '" ' . selected( $value, $o, false ) . '>' . esc_html( $o ) . '</option>';
			}
			$out .= '</select>';
		} else {
			$out .= '<input type="' . ( 'date' === $f['type'] ? 'date' : 'text' ) . '" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '"' . $req . '>';
		}
		return $out . '</div>';
	}

	/** Cleaned value for a field from a posted array, or null when it fails its type. */
	public static function clean_value( $f, $raw ) {
		$v = sanitize_text_field( (string) $raw );
		if ( '' === $v ) {
			return '';
		}
		if ( 'select' === $f['type'] && ! in_array( $v, (array) $f['options'], true ) ) {
			return null;
		}
		if ( 'date' === $f['type'] && ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $v ) ) {
			return null;
		}
		return $v;
	}

	/**
	 * Save posted profile fields for a person. With $enforce, a missing required value is an error.
	 *
	 * @return string[] Labels of fields that were missing or invalid.
	 */
	public static function save_fields( $user_id, $posted, $enforce = false ) {
		$bad = array();
		foreach ( self::profile_fields() as $f ) {
			if ( ! array_key_exists( $f['key'], (array) $posted ) ) {
				continue;
			}
			$v = self::clean_value( $f, $posted[ $f['key'] ] );
			if ( null === $v || ( $enforce && ! empty( $f['required'] ) && '' === $v ) ) {
				$bad[] = $f['label'];
				continue;
			}
			$old = self::field_value( $user_id, $f['key'] );
			if ( $old !== $v ) {
				update_user_meta( $user_id, 'wic_pf_' . $f['key'], $v );
				wic_audit( 'user_profile_field', 'user', $user_id, array( 'field' => $f['key'] ) );
			}
		}
		return $bad;
	}

	/** Insert the agency's profile fields into the registration form, just above its submit button. */
	public static function registration_fields( $output, $tag ) {
		if ( 'wic_register' !== $tag || ! self::profile_fields() ) {
			return $output;
		}
		$html = '';
		foreach ( self::profile_fields() as $f ) {
			$html .= self::field_input( $f, '', 'wic-reg-pf' );
		}
		$needle = '<button type="submit" class="wic-btn wic-btn--primary">';
		$pos    = strpos( $output, $needle );
		return false === $pos ? $output : substr_replace( $output, $html, $pos, 0 );
	}

	/** A required profile field left empty sends the registrant back, before any account is made. */
	public static function validate_registration() {
		if ( ! isset( $_POST['wic_nonce'] ) || ! wp_verify_nonce( sanitize_key( $_POST['wic_nonce'] ), 'wic_register' ) ) {
			return; // The core handler deals with a bad nonce.
		}
		$posted = isset( $_POST['wic_pf'] ) && is_array( $_POST['wic_pf'] ) ? wp_unslash( $_POST['wic_pf'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- cleaned per field.
		foreach ( self::profile_fields() as $f ) {
			$v = self::clean_value( $f, isset( $posted[ $f['key'] ] ) ? $posted[ $f['key'] ] : '' );
			if ( null === $v || ( ! empty( $f['required'] ) && '' === $v ) ) {
				wp_safe_redirect( add_query_arg( 'wic_msg', 'invalid', wic_page_url( 'register' ) ) );
				exit;
			}
		}
	}

	/** The account row now exists: keep the registrant's profile field answers on it. */
	public static function save_registration( $user_id ) {
		if ( ! isset( $_POST['action'], $_POST['wic_nonce'] ) || 'wic_register' !== $_POST['action'] || ! wp_verify_nonce( sanitize_key( $_POST['wic_nonce'] ), 'wic_register' ) ) {
			return;
		}
		$posted = isset( $_POST['wic_pf'] ) && is_array( $_POST['wic_pf'] ) ? wp_unslash( $_POST['wic_pf'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- cleaned per field.
		self::save_fields( $user_id, $posted );
	}
}

add_action( 'wic_init', array( 'WIC_Setup', 'init' ) );
