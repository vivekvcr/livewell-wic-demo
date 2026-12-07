<?php
/**
 * Per-agency settings: every setting declared through `wic_agency_fields` can be set
 * for one agency. The platform value (the `wic_agency` option) is the default; an agency
 * value overrides it. Stored in the agency record (WIC_Agencies::clean_settings) and read
 * through the `wic_setting` filter (WIC_Agencies::setting), so no module needs to change.
 *
 * Screens:
 *   Portal  → Agency → Agency settings (?view=agency_settings&agency=ID), saved by handle_save()
 *   WP-admin → WIC Platform → Agency settings, with an agency chooser: ACF options pages
 *     (acf-settings.php); one agency's page saves through the same WIC_Agencies::clean_settings()
 *   WP-admin → WIC Platform → Settings list — "what is a setting and what is bespoke"
 *
 * Platform administrators change agency values. An agency's own administrator sees its
 * values read-only here and changes its look and feel under "Look and feel".
 */

defined( 'ABSPATH' ) || exit;

class WIC_Agency_Settings {

	public static function init() {
		add_filter( 'wic_portal_views', array( __CLASS__, 'views' ) );
		add_filter( 'wic_flash_messages', array( __CLASS__, 'messages' ) );
		add_action( 'admin_post_wic_agency_overrides', array( __CLASS__, 'handle_save' ) );
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 30 );
	}

	public static function menu() {
		add_submenu_page( 'wic-platform', __( 'Settings list', 'wic-tp' ), __( 'Settings list', 'wic-tp' ), 'wic_manage_settings', 'wic-settings-register', array( __CLASS__, 'register_page' ) );
	}

	public static function is_platform_admin( $uid ) {
		return user_can( $uid, 'wic_manage_settings' ) && ! wic_user_agency_id( $uid );
	}

	public static function views( $views ) {
		$views['agency_settings'] = array(
			'label'    => __( 'Agency settings', 'wic-tp' ),
			'group'    => 'agency',
			'cap'      => 'wic_manage_settings',
			'callback' => array( __CLASS__, 'view' ),
			'order'    => 81,
		);
		return $views;
	}

	public static function messages( $m ) {
		$m['agency_overrides'] = __( 'Agency settings saved. Settings left on "platform value" follow the platform.', 'wic-tp' );
		return $m;
	}

	/* ------------------------------------------------------------------ */
	/* Values                                                             */
	/* ------------------------------------------------------------------ */

	/** Credentials are never shown back — only whether they are set. */
	public static function is_secret( $key ) {
		return (bool) preg_match( '/secret|api_key|password|token|private/i', $key );
	}

	/** The platform value as stored, else the default. Never read through an agency. */
	public static function platform_value( $key ) {
		$opts     = get_option( 'wic_agency', array() );
		$defaults = wic_agency_defaults();
		if ( isset( $opts[ $key ] ) && '' !== $opts[ $key ] ) {
			return $opts[ $key ];
		}
		return isset( $defaults[ $key ] ) ? $defaults[ $key ] : '';
	}

	/** An agency's own value, or null when it inherits. */
	public static function agency_value( $agency_id, $key ) {
		$a = WIC_Agencies::get( $agency_id );
		if ( ! $a || ! isset( $a->settings[ $key ] ) || '' === $a->settings[ $key ] ) {
			return null;
		}
		return $a->settings[ $key ];
	}

	/** A value in words, for tables. */
	public static function display( $key, $f, $v ) {
		if ( self::is_secret( $key ) ) {
			return '' === (string) $v ? __( '(empty)', 'wic-tp' ) : __( 'Set (hidden)', 'wic-tp' );
		}
		$type = WIC_Agency::field_type( $f );
		if ( 'checkbox' === $type ) {
			return (int) $v ? __( 'On', 'wic-tp' ) : __( 'Off', 'wic-tp' );
		}
		if ( 'select' === $type && isset( $f[1][1][ (string) $v ] ) ) {
			return $f[1][1][ (string) $v ];
		}
		if ( is_array( $v ) ) {
			$v = implode( ', ', $v );
		}
		$v = trim( (string) $v );
		if ( '' === $v ) {
			return __( '(empty)', 'wic-tp' );
		}
		return function_exists( 'mb_strimwidth' ) ? mb_strimwidth( $v, 0, 80, '…' ) : substr( $v, 0, 80 );
	}

	private static function sections( $fields ) {
		return array(
			'main'     => array_filter( $fields, function ( $k ) { return 0 !== strpos( $k, 'decision_' ); }, ARRAY_FILTER_USE_KEY ),
			'decision' => array_filter( $fields, function ( $k ) { return 0 === strpos( $k, 'decision_' ); }, ARRAY_FILTER_USE_KEY ),
		);
	}

	/* ------------------------------------------------------------------ */
	/* The override table (the portal; read-only in WP-admin too)         */
	/* ------------------------------------------------------------------ */

	/**
	 * @param int    $agency_id Agency whose values are shown.
	 * @param string $ctx       portal|admin — only changes classes and where to go back to.
	 * @param bool   $editable  False for an agency's own administrator (read-only).
	 */
	private static function table( $agency_id, $ctx, $editable ) {
		$fields    = WIC_Agency::fields();
		$overrides = WIC_Agencies::overridable_keys();
		$a         = WIC_Agencies::get( $agency_id );
		$count     = 0;
		foreach ( $overrides as $k ) {
			if ( null !== self::agency_value( $agency_id, $k ) ) {
				$count++;
			}
		}
		$table_class = 'admin' === $ctx ? 'widefat striped wic-overrides' : 'wic-table wic-overrides';
		?>
		<p class="<?php echo 'admin' === $ctx ? 'description' : 'wic-help'; ?>">
			<?php echo esc_html( sprintf( _n( '%1$s overrides %2$d setting. Every other setting inherits the platform value, and follows it when the platform value changes.', '%1$s overrides %2$d settings. Every other setting inherits the platform value, and follows it when the platform value changes.', $count, 'wic-tp' ), WIC_Agencies::label( $agency_id ), $count ) ); ?>
		</p>
		<?php if ( $editable ) : ?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="<?php echo 'admin' === $ctx ? '' : 'wic-form wic-form--wide'; ?>">
			<input type="hidden" name="action" value="wic_agency_overrides">
			<input type="hidden" name="agency" value="<?php echo (int) $agency_id; ?>">
			<input type="hidden" name="ctx" value="<?php echo esc_attr( $ctx ); ?>">
			<?php wp_nonce_field( 'wic_agency_overrides_' . $agency_id ); ?>
		<?php endif; ?>
		<?php foreach ( self::sections( $fields ) as $section => $list ) : ?>
			<?php
			if ( ! $list ) {
				continue;
			}
			$hid = 'wic-ov-' . $section;
			?>
			<h3 class="<?php echo 'admin' === $ctx ? '' : 'wic-h3'; ?>" id="<?php echo esc_attr( $hid ); ?>"><?php echo 'decision' === $section ? esc_html__( 'Open decisions', 'wic-tp' ) : esc_html__( 'Settings', 'wic-tp' ); ?></h3>
			<div class="<?php echo 'admin' === $ctx ? '' : 'wic-table-wrap'; ?>">
			<table class="<?php echo esc_attr( $table_class ); ?>" aria-labelledby="<?php echo esc_attr( $hid ); ?>">
				<thead><tr>
					<th scope="col"><?php esc_html_e( 'Setting', 'wic-tp' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Platform value', 'wic-tp' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Where this agency\'s value comes from', 'wic-tp' ); ?></th>
					<th scope="col"><?php echo esc_html( sprintf( __( 'Value for %s', 'wic-tp' ), WIC_Agencies::label( $agency_id ) ) ); ?></th>
				</tr></thead>
				<tbody>
				<?php foreach ( $list as $key => $f ) : ?>
					<?php
					$own      = self::agency_value( $agency_id, $key );
					$platform = self::platform_value( $key );
					$allowed  = in_array( $key, $overrides, true );
					$id       = 'wic-ov-' . $key;
					$secret   = self::is_secret( $key );
					$type     = WIC_Agency::field_type( $f );
					if ( 'name' === $key && null === $own && $a ) {
						$own = $a->name; // The record's own name always stands for the agency.
					}
					?>
					<tr>
						<th scope="row"><?php echo esc_html( $f[0] ); ?><br><code class="wic-meta"><?php echo esc_html( $key ); ?></code></th>
						<td><?php echo esc_html( self::display( $key, $f, $platform ) ); ?></td>
						<td>
							<?php if ( ! $allowed ) : ?>
								<span class="wic-badge wic-badge--not_started"><?php esc_html_e( 'Platform only', 'wic-tp' ); ?></span>
								<p class="wic-help description"><?php esc_html_e( 'About the relationship between agencies, so it cannot differ per agency.', 'wic-tp' ); ?></p>
							<?php elseif ( $editable ) : ?>
								<fieldset>
									<legend class="screen-reader-text"><?php echo esc_html( sprintf( __( 'Where %s comes from', 'wic-tp' ), $f[0] ) ); ?></legend>
									<label><input type="radio" name="mode[<?php echo esc_attr( $key ); ?>]" value="inherit" <?php checked( null === $own ); ?>> <?php esc_html_e( 'Platform value (inherited)', 'wic-tp' ); ?></label><br>
									<label><input type="radio" name="mode[<?php echo esc_attr( $key ); ?>]" value="own" <?php checked( null !== $own ); ?>> <?php esc_html_e( 'This agency\'s own value (overridden)', 'wic-tp' ); ?></label>
								</fieldset>
							<?php else : ?>
								<?php if ( null === $own ) : ?>
									<span class="wic-badge wic-badge--not_started"><?php esc_html_e( 'Inherited', 'wic-tp' ); ?></span>
								<?php else : ?>
									<span class="wic-badge wic-badge--complete"><?php esc_html_e( 'Overridden', 'wic-tp' ); ?></span>
								<?php endif; ?>
							<?php endif; ?>
						</td>
						<td>
							<?php if ( $allowed && $editable ) : ?>
								<label class="screen-reader-text" for="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( sprintf( __( '%s for this agency', 'wic-tp' ), $f[0] ) ); ?></label>
								<?php
								$val = null === $own ? $platform : $own;
								if ( $secret ) {
									$val = '';
								}
								WIC_Agency::input( $key, $f, $val, 's[' . $key . ']', $id, $secret && null !== $own ? __( 'Set — leave empty to keep', 'wic-tp' ) : '' );
								?>
								<?php if ( ! empty( $f[2] ) ) : ?>
									<p class="wic-help description"><?php echo esc_html( $f[2] ); ?></p>
								<?php endif; ?>
							<?php else : ?>
								<?php echo esc_html( self::display( $key, $f, null === $own ? $platform : $own ) ); ?>
							<?php endif; ?>
						</td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
			</div>
		<?php endforeach; ?>
		<?php if ( $editable ) : ?>
			<p class="<?php echo 'admin' === $ctx ? 'description' : 'wic-help'; ?>"><?php esc_html_e( 'The value box is only used when "own value" is chosen. Colours are checked against WCAG AA before they are saved.', 'wic-tp' ); ?></p>
			<p><button type="submit" class="<?php echo 'admin' === $ctx ? 'button button-primary' : 'wic-btn wic-btn--primary'; ?>"><?php esc_html_e( 'Save agency settings', 'wic-tp' ); ?></button></p>
		</form>
		<?php endif; ?>
		<?php
	}

	/* ------------------------------------------------------------------ */
	/* Portal                                                             */
	/* ------------------------------------------------------------------ */

	public static function view( $uid ) {
		$platform_admin = self::is_platform_admin( $uid );
		$agencies       = WIC_Agencies::all();
		$agency         = $platform_admin ? ( isset( $_GET['agency'] ) ? absint( $_GET['agency'] ) : ( $agencies ? (int) $agencies[0]->id : 0 ) ) : wic_user_agency_id( $uid ); // phpcs:ignore WordPress.Security.NonceVerification
		?>
		<h2 class="wic-h"><?php esc_html_e( 'Agency settings', 'wic-tp' ); ?></h2>
		<p class="wic-help"><?php esc_html_e( 'The set-up layer: one platform, each agency set up with its own values. A setting either follows the platform value or has the agency\'s own.', 'wic-tp' ); ?></p>
		<?php if ( ! $agencies ) : ?>
			<div class="wic-empty"><p><?php esc_html_e( 'There is only the default agency, so the platform values are the settings. Change them in WP-admin → WIC Platform → Agency settings, or set up a second agency under Agencies.', 'wic-tp' ); ?></p></div>
			<?php
			return;
		endif;
		if ( $platform_admin ) :
			?>
			<form method="get" action="<?php echo esc_url( wic_page_url( 'portal' ) ); ?>" class="wic-filters">
				<input type="hidden" name="view" value="agency_settings">
				<label for="wic-ov-agency"><?php esc_html_e( 'Agency', 'wic-tp' ); ?></label>
				<select id="wic-ov-agency" name="agency">
					<?php foreach ( $agencies as $a ) : ?>
						<option value="<?php echo (int) $a->id; ?>" <?php selected( $agency, (int) $a->id ); ?>><?php echo esc_html( WIC_Agencies::label( $a->id ) ); ?></option>
					<?php endforeach; ?>
				</select>
				<button type="submit" class="wic-btn wic-btn--small"><?php esc_html_e( 'Show', 'wic-tp' ); ?></button>
			</form>
			<?php
		endif;
		if ( ! $agency || ! WIC_Agencies::get( $agency ) ) {
			echo '<div class="wic-notice">' . esc_html__( 'Your account belongs to the default agency, which uses the platform values. Choose an agency above.', 'wic-tp' ) . '</div>';
			return;
		}
		if ( ! $platform_admin ) {
			echo '<div class="wic-notice">' . esc_html__( 'Read only. Your look and feel is changed under "Look and feel"; other settings are changed by the platform team, so every agency stays on one product.', 'wic-tp' ) . '</div>';
		}
		self::table( $agency, 'portal', $platform_admin );
	}

	/* ------------------------------------------------------------------ */
	/* WP-admin                                                           */
	/* ------------------------------------------------------------------ */

	/** An agency's values, read-only: WP-admin → Agency settings for an agency's own administrator. */
	public static function readonly_table( $agency_id ) {
		if ( WIC_Agencies::get( $agency_id ) ) {
			self::table( $agency_id, 'admin', false );
		}
	}

	/** The agency chooser at the top of WP-admin → Agency settings (both ACF pages). */
	public static function admin_switcher( $agency ) {
		if ( ! self::is_platform_admin( get_current_user_id() ) ) {
			return;
		}
		?>
		<form method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>" style="margin:1em 0">
			<input type="hidden" name="page" value="wic-agency">
			<label for="wic-agency-switch"><strong><?php esc_html_e( 'Settings for', 'wic-tp' ); ?></strong></label>
			<select id="wic-agency-switch" name="agency">
				<option value="0"><?php echo esc_html( sprintf( __( 'The platform (%s and the default for every agency)', 'wic-tp' ), WIC_Agencies::label( 0 ) ) ); ?></option>
				<?php foreach ( WIC_Agencies::all() as $a ) : ?>
					<option value="<?php echo (int) $a->id; ?>" <?php selected( $agency, (int) $a->id ); ?>><?php echo esc_html( WIC_Agencies::label( $a->id ) ); ?></option>
				<?php endforeach; ?>
			</select>
			<?php submit_button( __( 'Show', 'wic-tp' ), 'secondary', '', false ); ?>
		</form>
		<?php
	}

	/**
	 * Save one agency's overrides. Shared by the portal form (handle_save) and the WP-admin
	 * ACF screen (acf-settings.php). Only platform administrators; values are cleaned by
	 * WIC_Agencies::clean_settings(), colours that fail contrast are refused, and the change
	 * is audited.
	 *
	 * @param int   $agency Agency ID.
	 * @param array $mode   key => 'own' | 'inherit', for every setting on the form.
	 * @param array $in     key => value (unslashed), used where the mode is 'own'.
	 * @return bool|null True when colours were refused, false when saved, null when not allowed.
	 */
	public static function save_overrides( $agency, $mode, $in ) {
		$a = WIC_Agencies::get( $agency );
		if ( ! $a || ! self::is_platform_admin( get_current_user_id() ) ) {
			return null;
		}
		$fields = WIC_Agency::fields();
		$old    = $a->settings;
		$new    = $old;
		$before = array();
		foreach ( WIC_Agencies::overridable_keys() as $key ) {
			if ( ! isset( $mode[ $key ] ) ) {
				continue; // Not on the form (e.g. a key only the look-and-feel screen sets).
			}
			$before[ $key ] = isset( $old[ $key ] ) ? $old[ $key ] : null;
			if ( 'own' !== $mode[ $key ] ) {
				unset( $new[ $key ] );
				continue;
			}
			$v = isset( $in[ $key ] ) ? $in[ $key ] : '';
			if ( isset( $fields[ $key ] ) && 'checkbox' === WIC_Agency::field_type( $fields[ $key ] ) ) {
				$v = (int) ( is_array( $v ) ? end( $v ) : $v ) ? 1 : 0;
			}
			if ( self::is_secret( $key ) && '' === $v && isset( $old[ $key ] ) ) {
				continue; // Blank keeps the stored credential.
			}
			$clean = WIC_Agencies::clean_settings( array( $key => $v ) );
			if ( isset( $clean[ $key ] ) ) {
				$new[ $key ] = $clean[ $key ];
			} else {
				unset( $new[ $key ] ); // An empty own value is the same as inheriting.
			}
		}
		$refused = WIC_Agencies::guard_contrast( $new, $old );
		if ( ! empty( $new['name'] ) && $new['name'] !== $a->name ) {
			global $wpdb;
			$wpdb->update( wic_table( 'agencies' ), array( 'name' => $new['name'] ), array( 'id' => $agency ) );
		}
		WIC_Agencies::update_settings( $agency, $new );
		$changed = array();
		foreach ( $before as $k => $v ) {
			$after = isset( $new[ $k ] ) ? $new[ $k ] : null;
			if ( $after !== $v ) {
				$changed[] = $k;
			}
		}
		wic_audit( 'agency_overrides', 'agency', $agency, array( 'changed' => $changed ) );
		return $refused;
	}

	public static function handle_save() {
		$agency = isset( $_POST['agency'] ) ? absint( $_POST['agency'] ) : 0;
		check_admin_referer( 'wic_agency_overrides_' . $agency );
		$uid = get_current_user_id();
		$a   = WIC_Agencies::get( $agency );
		if ( ! self::is_platform_admin( $uid ) || ! $a ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'wic-tp' ), '', array( 'response' => 403 ) );
		}
		$mode    = isset( $_POST['mode'] ) && is_array( $_POST['mode'] ) ? array_map( 'sanitize_key', wp_unslash( $_POST['mode'] ) ) : array();
		$in      = isset( $_POST['s'] ) && is_array( $_POST['s'] ) ? wp_unslash( $_POST['s'] ) : array(); // phpcs:ignore -- cleaned per key in clean_settings().
		$refused = self::save_overrides( $agency, $mode, $in );
		$msg     = $refused ? 'err_agency_contrast' : 'agency_overrides';
		WIC_Portal::back( 'agency_settings', $msg, array( 'agency' => $agency ) );
	}

	/* ------------------------------------------------------------------ */
	/* "What is a setting and what is bespoke" (Product Definition § 10)   */
	/* ------------------------------------------------------------------ */

	public static function register_page() {
		if ( ! current_user_can( 'wic_manage_settings' ) ) {
			return;
		}
		$fields    = WIC_Agency::fields();
		$defaults  = wic_agency_defaults();
		$overrides = WIC_Agencies::overridable_keys();
		$agencies  = WIC_Agencies::all();
		$mine      = wic_user_agency_id( get_current_user_id() );
		if ( $mine ) {
			// An agency's administrator sees only its own column.
			$agencies = array_filter(
				$agencies,
				function ( $a ) use ( $mine ) {
					return (int) $a->id === $mine;
				}
			);
		}
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Settings list — what is a setting and what is bespoke', 'wic-tp' ); ?></h1>
			<p><?php esc_html_e( 'This is the written list the Product Definition asks for. Everything below is a setting: it is changed on a screen, for one agency or for all, without a code change. Anything an agency asks for that is not on this list is bespoke work — it is either added here as a setting every agency can use, or it is not done. No agency gets a code change as a favour.', 'wic-tp' ); ?></p>
			<ul class="ul-disc">
				<li><?php esc_html_e( 'Per agency: the platform value is the default; an agency value overrides it.', 'wic-tp' ); ?></li>
				<li><?php esc_html_e( 'Platform only: about the relationship between agencies, so one value for everyone.', 'wic-tp' ); ?></li>
				<li><?php esc_html_e( 'Open decisions are settings too, but stay off until they are agreed.', 'wic-tp' ); ?></li>
				<li><?php esc_html_e( 'Credentials are shown only as set or empty.', 'wic-tp' ); ?></li>
			</ul>
			<p><strong><?php echo esc_html( sprintf( __( '%1$d settings, %2$d of them per agency.', 'wic-tp' ), count( $fields ), count( array_intersect( array_keys( $fields ), $overrides ) ) ) ); ?></strong>
				<?php if ( $agencies ) : ?>
					<a href="<?php echo esc_url( admin_url( 'admin.php?page=wic-agency' ) ); ?>"><?php esc_html_e( 'Change values', 'wic-tp' ); ?></a>
				<?php endif; ?>
			</p>
			<div style="overflow-x:auto">
			<table class="widefat striped">
				<caption class="screen-reader-text"><?php esc_html_e( 'Every setting, whether it is per agency, its default and each agency\'s value', 'wic-tp' ); ?></caption>
				<thead><tr>
					<th scope="col"><?php esc_html_e( 'Setting', 'wic-tp' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Kind', 'wic-tp' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Per agency?', 'wic-tp' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Built-in default', 'wic-tp' ); ?></th>
					<th scope="col"><?php echo esc_html( sprintf( __( 'Platform value (%s)', 'wic-tp' ), WIC_Agencies::label( 0 ) ) ); ?></th>
					<?php foreach ( $agencies as $a ) : ?>
						<th scope="col"><?php echo esc_html( WIC_Agencies::label( $a->id ) ); ?></th>
					<?php endforeach; ?>
				</tr></thead>
				<tbody>
				<?php foreach ( $fields as $key => $f ) : ?>
					<?php $per = in_array( $key, $overrides, true ); ?>
					<tr>
						<th scope="row"><?php echo esc_html( $f[0] ); ?><br><code><?php echo esc_html( $key ); ?></code>
							<?php if ( ! empty( $f[2] ) ) : ?><p class="description"><?php echo esc_html( $f[2] ); ?></p><?php endif; ?></th>
						<td><?php echo 0 === strpos( $key, 'decision_' ) ? esc_html__( 'Open decision', 'wic-tp' ) : esc_html( ucfirst( WIC_Agency::field_type( $f ) ) ); ?></td>
						<td><?php echo $per ? esc_html__( 'Yes', 'wic-tp' ) : '<strong>' . esc_html__( 'Platform only', 'wic-tp' ) . '</strong>'; ?></td>
						<td><?php echo esc_html( self::display( $key, $f, isset( $defaults[ $key ] ) ? $defaults[ $key ] : '' ) ); ?></td>
						<td><?php echo esc_html( self::display( $key, $f, self::platform_value( $key ) ) ); ?></td>
						<?php foreach ( $agencies as $a ) : ?>
							<?php
							$own = $per ? self::agency_value( $a->id, $key ) : null;
							if ( 'name' === $key && null === $own ) {
								$own = $a->name;
							}
							?>
							<td><?php echo null === $own ? '<span class="description">' . esc_html__( 'inherits', 'wic-tp' ) . '</span>' : '<strong>' . esc_html( self::display( $key, $f, $own ) ) . '</strong>'; ?></td>
						<?php endforeach; ?>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
			</div>
		</div>
		<?php
	}
}

add_action( 'wic_init', array( 'WIC_Agency_Settings', 'init' ) );
