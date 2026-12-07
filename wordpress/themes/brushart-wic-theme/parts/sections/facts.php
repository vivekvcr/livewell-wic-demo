<?php
/**
 * Home section: facts strip. $args = items (value, label).
 */

defined( 'ABSPATH' ) || exit;

$bawic_items = isset( $args['items'] ) ? array_filter( (array) $args['items'] ) : array();
if ( ! $bawic_items ) {
	return;
}
?>
<section class="ba-facts" aria-label="<?php esc_attr_e( 'At a glance', 'brushart-wic' ); ?>">
	<div class="ba-wrap">
		<ul class="ba-facts__list">
			<?php foreach ( $bawic_items as $bawic_f ) : ?>
				<li class="ba-fact">
					<span class="ba-fact__n"><?php echo esc_html( $bawic_f['value'] ); ?></span>
					<span class="ba-fact__l"><?php echo esc_html( $bawic_f['label'] ); ?></span>
				</li>
			<?php endforeach; ?>
		</ul>
	</div>
</section>
