<?php
/**
 * Home section: audience cards. $args = kicker, heading, lede, cards (icon, title, items (text)), id.
 */

defined( 'ABSPATH' ) || exit;

$bawic_cards = isset( $args['cards'] ) ? array_filter( (array) $args['cards'] ) : array();
?>
<section class="ba-section" aria-labelledby="<?php echo esc_attr( $args['id'] ); ?>-title">
	<div class="ba-wrap">
		<header class="ba-section__head">
			<?php get_template_part( 'parts/section-head', null, $args ); ?>
		</header>
		<div class="ba-roles">
			<?php foreach ( $bawic_cards as $bawic_r ) : ?>
				<article class="ba-card ba-role">
					<span class="ba-role__icon"><?php echo wp_kses( bawic_icon( $bawic_r['icon'] ), bawic_icon_kses() ); ?></span>
					<h3 class="ba-card__title"><?php echo esc_html( $bawic_r['title'] ); ?></h3>
					<?php if ( ! empty( $bawic_r['items'] ) ) : ?>
						<ul class="ba-ticks">
							<?php foreach ( (array) $bawic_r['items'] as $bawic_item ) : ?>
								<li><?php echo esc_html( $bawic_item['text'] ); ?></li>
							<?php endforeach; ?>
						</ul>
					<?php endif; ?>
				</article>
			<?php endforeach; ?>
		</div>
	</div>
</section>
