<?php
/**
 * Home section: feature grid. $args = kicker, heading, lede, tone (soft|plain), items (icon, title, text), id.
 */

defined( 'ABSPATH' ) || exit;

$bawic_items = isset( $args['items'] ) ? array_filter( (array) $args['items'] ) : array();
$bawic_soft  = ! isset( $args['tone'] ) || 'plain' !== $args['tone'];
?>
<section class="ba-section<?php echo $bawic_soft ? ' ba-section--soft' : ''; ?>" aria-labelledby="<?php echo esc_attr( $args['id'] ); ?>-title">
	<div class="ba-wrap">
		<header class="ba-section__head">
			<?php get_template_part( 'parts/section-head', null, $args ); ?>
		</header>
		<ul class="ba-areas">
			<?php foreach ( $bawic_items as $bawic_a ) : ?>
				<li class="ba-area">
					<span class="ba-area__icon"><?php echo wp_kses( bawic_icon( $bawic_a['icon'] ), bawic_icon_kses() ); ?></span>
					<h3 class="ba-area__title"><?php echo esc_html( $bawic_a['title'] ); ?></h3>
					<?php if ( ! empty( $bawic_a['text'] ) ) : ?>
						<p class="ba-area__text"><?php echo esc_html( $bawic_a['text'] ); ?></p>
					<?php endif; ?>
				</li>
			<?php endforeach; ?>
		</ul>
	</div>
</section>
