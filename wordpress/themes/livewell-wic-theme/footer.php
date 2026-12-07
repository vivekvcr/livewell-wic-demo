<?php
/**
 * Live Well footer: slate band with the badge, the learner links and the nondiscrimination
 * reminder that WIC sites carry.
 */

defined( 'ABSPATH' ) || exit;
?>
</main>
<footer class="ba-footer lw-footer">
	<div class="lw-footer__stripe" aria-hidden="true"></div>
	<div class="ba-wrap lw-footer__grid">
		<div class="lw-footer__brand">
			<?php lwwt_lockup( 'white' ); ?>
			<p><?php esc_html_e( 'Staff training for WIC clinics — short, visual lessons that fit around the clinic day.', 'livewell-wic' ); ?></p>
		</div>
		<nav class="lw-footer__col" aria-label="<?php esc_attr_e( 'Footer', 'livewell-wic' ); ?>">
			<h2 class="ba-footer__h"><?php esc_html_e( 'Training', 'livewell-wic' ); ?></h2>
			<ul>
				<?php if ( bawic_page_id( 'portal' ) ) : ?>
					<li><a href="<?php echo esc_url( bawic_page_url( 'portal' ) ); ?>"><?php esc_html_e( 'My Learning', 'livewell-wic' ); ?></a></li>
				<?php endif; ?>
				<?php if ( bawic_page_id( 'verify' ) ) : ?>
					<li><a href="<?php echo esc_url( bawic_page_url( 'verify' ) ); ?>"><?php esc_html_e( 'Verify a certificate', 'livewell-wic' ); ?></a></li>
				<?php endif; ?>
				<?php if ( bawic_page_id( 'a11y_statement' ) ) : ?>
					<li><a href="<?php echo esc_url( bawic_page_url( 'a11y_statement' ) ); ?>"><?php esc_html_e( 'Accessibility statement', 'livewell-wic' ); ?></a></li>
				<?php endif; ?>
			</ul>
		</nav>
		<div class="lw-footer__col">
			<h2 class="ba-footer__h"><?php esc_html_e( 'Live Well', 'livewell-wic' ); ?></h2>
			<ul>
				<li><a href="https://livewell.wicresources.org/" rel="noopener"><?php esc_html_e( 'Visit Live Well WIC', 'livewell-wic' ); ?></a></li>
			</ul>
		</div>
	</div>
	<div class="ba-wrap ba-footer__base">
		<p>&copy; <?php echo esc_html( gmdate( 'Y' ) ); ?> Brush Art Corporation. <?php esc_html_e( 'This institution is an equal opportunity provider.', 'livewell-wic' ); ?></p>
	</div>
</footer>
<?php wp_footer(); ?>
</body>
</html>
