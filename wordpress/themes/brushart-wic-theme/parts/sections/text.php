<?php
/**
 * Home section: free text. $args = kicker, heading, body (WYSIWYG), id.
 */

defined( 'ABSPATH' ) || exit;
?>
<section class="ba-section" aria-labelledby="<?php echo esc_attr( $args['id'] ); ?>-title">
	<div class="ba-wrap ba-wrap--narrow">
		<header class="ba-section__head">
			<?php get_template_part( 'parts/section-head', null, array_merge( $args, array( 'lede' => '' ) ) ); ?>
		</header>
		<div class="ba-prose"><?php echo wp_kses_post( isset( $args['body'] ) ? $args['body'] : '' ); ?></div>
	</div>
</section>
