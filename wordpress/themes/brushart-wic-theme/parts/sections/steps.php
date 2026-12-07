<?php
/**
 * Home section: numbered steps. $args = kicker, heading, steps (title, text), id.
 */

defined( 'ABSPATH' ) || exit;

$bawic_steps = isset( $args['steps'] ) ? array_values( array_filter( (array) $args['steps'] ) ) : array();
?>
<section class="ba-section" aria-labelledby="<?php echo esc_attr( $args['id'] ); ?>-title">
	<div class="ba-wrap">
		<header class="ba-section__head">
			<?php get_template_part( 'parts/section-head', null, array_merge( $args, array( 'lede' => '' ) ) ); ?>
		</header>
		<ol class="ba-steps">
			<?php foreach ( $bawic_steps as $bawic_n => $bawic_s ) : ?>
				<li class="ba-step">
					<span class="ba-step__n" aria-hidden="true"><?php echo esc_html( sprintf( '%02d', $bawic_n + 1 ) ); ?></span>
					<h3 class="ba-step__title"><?php echo esc_html( $bawic_s['title'] ); ?></h3>
					<?php if ( ! empty( $bawic_s['text'] ) ) : ?>
						<p><?php echo esc_html( $bawic_s['text'] ); ?></p>
					<?php endif; ?>
				</li>
			<?php endforeach; ?>
		</ol>
	</div>
</section>
