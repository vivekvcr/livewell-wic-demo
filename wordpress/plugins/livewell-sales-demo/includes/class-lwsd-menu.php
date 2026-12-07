<?php
/**
 * The simplified sales-demo menu.
 *
 * Works only through the platform's own filters (wic_portal_views, wic_portal_groups), so the
 * WIC Training Platform plugin is untouched. Decisions come from BrushArt's notes of 3 Dec 2026:
 *   My Learning: keep Home, Training videos, My training (renamed My Lessons), Certificates, Forms,
 *                My notes, Competencies (renamed Performance Review), Outside training.
 *                Remove Refreshers, Course catalogue, My transcript, Sessions.
 *   Resources:   keep News and Ready messages. Remove Refresher clips, WIC food lists, Library,
 *                Reference tables, Accessible formats, Help.
 * The demo is learner-only, so every team, agency and authoring screen is removed too.
 */

defined( 'ABSPATH' ) || exit;

class LWSD_Menu {

	/** Pages shown in the menu, in the order BrushArt listed them. */
	const KEEP = array( 'home', 'videos', 'training', 'certificates', 'forms', 'notes', 'competencies', 'outside', 'news', 'messages' );

	/** Pages that stay reachable from inside other pages but are not menu items. */
	const REACHABLE = array( 'videos_confirm', 'form_sign', 'notifications', 'account' );

	public static function init() {
		add_filter( 'wic_portal_views', array( __CLASS__, 'views' ), 999 );
		add_filter( 'wic_portal_groups', array( __CLASS__, 'groups' ), 999 );
		add_filter( 'wic_portal_regroup', array( __CLASS__, 'regroup' ), 999 );
		add_action( 'wic_portal_header_tools', array( __CLASS__, 'header_tools' ), 5 );
	}

	public static function labels() {
		return array(
			'training'     => __( 'My Lessons', 'lwsd' ),
			'competencies' => __( 'Performance Review', 'lwsd' ),
		);
	}

	public static function views( $views ) {
		$out = array();
		foreach ( $views as $key => $view ) {
			if ( in_array( $key, self::KEEP, true ) ) {
				$out[ $key ] = $view;
			} elseif ( in_array( $key, self::REACHABLE, true ) ) {
				$view['hidden'] = true;
				$out[ $key ]    = $view;
			}
		}
		foreach ( self::labels() as $key => $label ) {
			if ( isset( $out[ $key ] ) ) {
				$out[ $key ]['label'] = $label;
			}
		}
		// Notifications and the account page live in the top bar, so they need no section.
		foreach ( array( 'notifications', 'account' ) as $key ) {
			if ( isset( $out[ $key ] ) ) {
				$out[ $key ]['group'] = 'learn';
			}
		}
		return $out;
	}

	/** Only the two sections the demo shows. */
	public static function groups( $groups ) {
		return array(
			'learn'     => array( 'label' => __( 'My Learning', 'lwsd' ), 'order' => 10 ),
			'resources' => array( 'label' => __( 'Resources', 'lwsd' ), 'order' => 15 ),
		);
	}

	public static function regroup( $map ) {
		unset( $map['notifications'], $map['account'], $map['my_record'] );
		$map['news']     = 'resources';
		$map['messages'] = 'resources';
		return $map;
	}

	/** Bell and account links in the top bar, replacing the removed Account section. */
	public static function header_tools( $uid ) {
		$unread = class_exists( 'WIC_Notify' ) && method_exists( 'WIC_Notify', 'unread_count' ) ? (int) WIC_Notify::unread_count( $uid ) : 0;
		?>
		<a class="lwsd-topicon" href="<?php echo esc_url( wic_portal_url( 'notifications' ) ); ?>">
			<svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M6 16V11a6 6 0 0 1 12 0v5l1.5 2h-15z"/><path d="M10 20a2 2 0 0 0 4 0"/></svg>
			<span class="screen-reader-text"><?php esc_html_e( 'Notifications', 'lwsd' ); ?></span>
			<?php if ( $unread ) : ?>
				<span class="lwsd-topicon__n" aria-label="<?php echo esc_attr( sprintf( _n( '%d unread', '%d unread', $unread, 'lwsd' ), $unread ) ); ?>"><?php echo (int) $unread; ?></span>
			<?php endif; ?>
		</a>
		<a class="lwsd-topicon" href="<?php echo esc_url( wic_portal_url( 'account' ) ); ?>">
			<svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><circle cx="12" cy="8" r="4"/><path d="M4.5 20.5a7.5 7.5 0 0 1 15 0"/></svg>
			<span class="screen-reader-text"><?php esc_html_e( 'My account', 'lwsd' ); ?></span>
		</a>
		<?php
	}
}
