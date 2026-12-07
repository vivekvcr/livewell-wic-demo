<?php
/**
 * Home section: live numbers from the platform records. $args = kicker, heading, note, id.
 * Hidden while every count is zero.
 */

defined( 'ABSPATH' ) || exit;

$bawic_numbers = bawic_live_numbers();
if ( ! $bawic_numbers || array_sum( wp_list_pluck( $bawic_numbers, 0 ) ) <= 0 ) {
	return;
}
?>
<section class="ba-numbers" aria-labelledby="<?php echo esc_attr( $args['id'] ); ?>-title">
	<div class="ba-wrap">
		<header class="ba-section__head ba-section__head--light">
			<?php get_template_part( 'parts/section-head', null, array_merge( $args, array( 'lede' => '', 'light' => true ) ) ); ?>
		</header>
		<dl class="ba-numbers__list">
			<?php foreach ( $bawic_numbers as $bawic_num ) : ?>
				<div class="ba-number">
					<dt><?php echo esc_html( $bawic_num[1] ); ?></dt>
					<dd><?php echo esc_html( number_format_i18n( $bawic_num[0] ) ); ?></dd>
				</div>
			<?php endforeach; ?>
		</dl>
		<?php if ( ! empty( $args['note'] ) ) : ?>
			<p class="ba-numbers__note"><?php echo esc_html( $args['note'] ); ?></p>
		<?php endif; ?>
	</div>
</section>
