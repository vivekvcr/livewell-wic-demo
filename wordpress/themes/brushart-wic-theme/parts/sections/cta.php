<?php
/**
 * Home section: red call-to-action band. $args = heading, text, buttons, id.
 */

defined( 'ABSPATH' ) || exit;
?>
<section class="ba-cta" aria-labelledby="<?php echo esc_attr( $args['id'] ); ?>-title">
	<div class="ba-wrap ba-cta__inner">
		<div>
			<h2 id="<?php echo esc_attr( $args['id'] ); ?>-title" class="ba-cta__title"><?php echo esc_html( isset( $args['heading'] ) ? $args['heading'] : '' ); ?></h2>
			<?php if ( ! empty( $args['text'] ) ) : ?>
				<p><?php echo esc_html( $args['text'] ); ?></p>
			<?php endif; ?>
		</div>
		<?php bawic_buttons( isset( $args['buttons'] ) ? $args['buttons'] : array() ); ?>
	</div>
</section>
