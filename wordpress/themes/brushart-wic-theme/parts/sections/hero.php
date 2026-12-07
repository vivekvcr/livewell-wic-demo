<?php
/**
 * Home section: hero. $args = kicker, heading, lede, buttons, show_art, id.
 */

defined( 'ABSPATH' ) || exit;

$bawic_s = wp_parse_args( $args, array( 'kicker' => '', 'heading' => '', 'lede' => '', 'buttons' => array(), 'show_art' => 1, 'id' => 'ba-hero' ) );
?>
<section class="ba-hero" aria-labelledby="<?php echo esc_attr( $bawic_s['id'] ); ?>-title">
	<svg class="ba-hero__bands" viewBox="0 0 1440 640" preserveAspectRatio="xMidYMid slice" aria-hidden="true" focusable="false">
		<path d="M820 640 L1160 0 H1440 V120 L1090 640 Z" fill="#1B3350"/>
		<path d="M1010 640 L1320 60 H1440 V180 L1190 640 Z" fill="#C22227" opacity=".92"/>
		<path d="M1180 640 L1440 190 V360 L1300 640 Z" fill="#ffffff" opacity=".08"/>
		<g fill="#ffffff" opacity=".14">
			<?php for ( $bawic_y = 0; $bawic_y < 6; $bawic_y++ ) : ?>
				<?php for ( $bawic_x = 0; $bawic_x < 8; $bawic_x++ ) : ?>
					<circle cx="<?php echo (int) ( 60 + $bawic_x * 22 ); ?>" cy="<?php echo (int) ( 470 + $bawic_y * 22 ); ?>" r="2"/>
				<?php endfor; ?>
			<?php endfor; ?>
		</g>
	</svg>
	<div class="ba-wrap ba-hero__grid">
		<div class="ba-hero__copy">
			<?php if ( $bawic_s['kicker'] ) : ?>
				<p class="ba-kicker ba-kicker--light"><?php echo esc_html( $bawic_s['kicker'] ); ?></p>
			<?php endif; ?>
			<h1 id="<?php echo esc_attr( $bawic_s['id'] ); ?>-title" class="ba-hero__title"><?php echo esc_html( $bawic_s['heading'] ); ?></h1>
			<?php if ( $bawic_s['lede'] ) : ?>
				<p class="ba-hero__lede"><?php echo esc_html( $bawic_s['lede'] ); ?></p>
			<?php endif; ?>
			<?php bawic_buttons( $bawic_s['buttons'] ); ?>
		</div>
		<?php if ( $bawic_s['show_art'] ) : ?>
			<div class="ba-hero__art" aria-hidden="true">
				<div class="ba-mock ba-mock--course">
					<div class="ba-mock__bar"><span></span><span></span><span></span></div>
					<p class="ba-mock__kicker"><?php esc_html_e( 'Module 2 · Graded', 'brushart-wic' ); ?></p>
					<p class="ba-mock__title"><?php esc_html_e( 'Serving every family fairly', 'brushart-wic' ); ?></p>
					<div class="ba-mock__lines"><span></span><span></span><span class="is-short"></span></div>
					<div class="ba-mock__options">
						<span class="ba-mock__opt"><i></i><?php esc_html_e( 'Offer the alternate format', 'brushart-wic' ); ?></span>
						<span class="ba-mock__opt is-picked"><i></i><?php esc_html_e( 'Record the request', 'brushart-wic' ); ?></span>
						<span class="ba-mock__opt"><i></i><?php esc_html_e( 'Refer to the supervisor', 'brushart-wic' ); ?></span>
					</div>
					<div class="ba-mock__progress"><span style="width:64%"></span></div>
					<p class="ba-mock__foot"><?php esc_html_e( 'Slide 9 of 14 · about 6 min left', 'brushart-wic' ); ?></p>
				</div>
				<div class="ba-mock ba-mock--cert">
					<p class="ba-mock__kicker"><?php esc_html_e( 'Certificate of completion', 'brushart-wic' ); ?></p>
					<p class="ba-mock__name"><?php esc_html_e( 'Staff member', 'brushart-wic' ); ?></p>
					<div class="ba-mock__lines"><span></span><span class="is-short"></span></div>
					<div class="ba-mock__qr">
						<?php for ( $bawic_i = 0; $bawic_i < 25; $bawic_i++ ) : ?>
							<i class="<?php echo in_array( $bawic_i, array( 0, 1, 3, 5, 7, 8, 11, 12, 14, 16, 18, 19, 21, 23, 24 ), true ) ? 'on' : ''; ?>"></i>
						<?php endfor; ?>
					</div>
					<p class="ba-mock__valid"><span aria-hidden="true">✓</span> <?php esc_html_e( 'Valid', 'brushart-wic' ); ?></p>
				</div>
			</div>
		<?php endif; ?>
	</div>
</section>
