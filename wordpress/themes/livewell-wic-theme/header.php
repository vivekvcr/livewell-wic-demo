<?php
/**
 * Live Well header: white bar (transparent over the photo on the front page),
 * Live Well badge, a short learner menu and one action.
 */

defined( 'ABSPATH' ) || exit;
?><!doctype html>
<html <?php language_attributes(); ?>>
<head>
	<meta charset="<?php bloginfo( 'charset' ); ?>">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<?php wp_head(); ?>
</head>
<body <?php body_class( 'lw-site' ); ?>>
<?php wp_body_open(); ?>
<a class="ba-skip" href="#main"><?php esc_html_e( 'Skip to content', 'livewell-wic' ); ?></a>
<header class="ba-header lw-header<?php echo is_front_page() ? ' lw-header--over' : ''; ?>">
	<div class="ba-wrap ba-header__inner">
		<?php lwwt_lockup( is_front_page() ? 'white' : 'slate' ); ?>
		<button type="button" class="ba-nav-toggle" aria-expanded="false" aria-controls="ba-nav">
			<span class="ba-nav-toggle__bars" aria-hidden="true"></span>
			<span class="ba-nav-toggle__label"><?php esc_html_e( 'Menu', 'livewell-wic' ); ?></span>
		</button>
		<nav class="ba-nav" id="ba-nav" aria-label="<?php esc_attr_e( 'Main', 'livewell-wic' ); ?>">
			<?php lwwt_nav(); ?>
			<div class="ba-nav__action"><?php lwwt_signin_button(); ?></div>
		</nav>
	</div>
</header>
<main id="main" class="ba-main" tabindex="-1">
