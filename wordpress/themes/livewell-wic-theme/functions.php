<?php
/**
 * Live Well WIC Training — child theme of "BrushArt WIC Training".
 *
 * Only the site chrome changes: header, footer, front page and colours. The parent theme's
 * functions (Site settings, page templates, platform page detection) are reused as they are.
 */

defined( 'ABSPATH' ) || exit;

define( 'LWWT_VERSION', '1.0.0' );
define( 'LWWT_URL', get_stylesheet_directory_uri() );

add_action(
	'wp_enqueue_scripts',
	function () {
		wp_enqueue_style( 'lwwt-fonts', 'https://fonts.googleapis.com/css2?family=Libre+Baskerville:ital,wght@0,400;0,700;1,400&family=Montserrat:wght@400;500;600;700;800&display=swap', array(), null ); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion
		$file = get_stylesheet_directory() . '/assets/css/livewell.css';
		wp_enqueue_style( 'lwwt', LWWT_URL . '/assets/css/livewell.css', array( 'bawic-theme', 'lwwt-fonts' ), LWWT_VERSION . '-' . ( file_exists( $file ) ? filemtime( $file ) : 0 ) );
	},
	20
);

/** Logo + product name. $variant: white (on slate or photos) or slate (on white). */
function lwwt_lockup( $variant = 'slate' ) {
	$file = 'white' === $variant ? 'logo-white.svg' : 'logo-slate.svg';
	?>
	<a class="lw-lockup lw-lockup--<?php echo esc_attr( $variant ); ?>" href="<?php echo esc_url( home_url( '/' ) ); ?>" rel="home">
		<img src="<?php echo esc_url( LWWT_URL . '/assets/img/' . $file ); ?>" width="64" height="65" alt="<?php esc_attr_e( 'Live Well WIC', 'livewell-wic' ); ?>">
		<span class="lw-lockup__text"><strong>Live Well</strong><span><?php esc_html_e( 'Staff Training', 'livewell-wic' ); ?></span></span>
	</a>
	<?php
}

/** The demo's short menu: only what a learner needs. */
function lwwt_nav() {
	if ( has_nav_menu( 'primary' ) ) {
		bawic_primary_nav();
		return;
	}
	$links = array( array( home_url( '/' ), __( 'Home', 'livewell-wic' ), is_front_page() ) );
	foreach ( array( 'portal' => __( 'My Learning', 'livewell-wic' ), 'verify' => __( 'Verify a certificate', 'livewell-wic' ) ) as $key => $label ) {
		$id = bawic_page_id( $key );
		if ( $id ) {
			$links[] = array( get_permalink( $id ), $label, is_page( $id ) );
		}
	}
	echo '<ul class="ba-nav__list">';
	foreach ( $links as $l ) {
		printf( '<li><a href="%1$s"%3$s>%2$s</a></li>', esc_url( $l[0] ), esc_html( $l[1] ), $l[2] ? ' aria-current="page"' : '' );
	}
	echo '</ul>';
}

function lwwt_signin_button() {
	$portal = bawic_page_url( 'portal' );
	$url    = $portal ? $portal : wp_login_url();
	$label  = is_user_logged_in() ? __( 'Go to My Learning', 'livewell-wic' ) : __( 'Sign in', 'livewell-wic' );
	printf( '<a class="ba-btn lw-btn-plum ba-btn--sm" href="%s">%s</a>', esc_url( $url ), esc_html( $label ) );
}
