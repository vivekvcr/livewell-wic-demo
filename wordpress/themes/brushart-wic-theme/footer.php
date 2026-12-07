<?php
/**
 * Site footer: deepest navy, wordmark, the platform's useful links and the help desk.
 * Wording comes from Appearance → Site settings (inc/acf.php).
 */

defined( 'ABSPATH' ) || exit;

$bawic_links = array(
	'portal'         => __( 'Training portal', 'brushart-wic' ),
	'register'       => __( 'Register as new staff', 'brushart-wic' ),
	'verify'         => __( 'Verify a certificate', 'brushart-wic' ),
	'clinics'        => __( 'Clinic directory', 'brushart-wic' ),
	'vendor'         => __( 'Vendor portal', 'brushart-wic' ),
	'a11y_statement' => __( 'Accessibility statement', 'brushart-wic' ),
);
$bawic_help  = bawic_option( 'help_phone' ) || bawic_option( 'help_email' ) || bawic_option( 'help_hours' );
?>
</main>
<footer class="ba-footer">
	<div class="ba-wrap ba-footer__grid">
		<div class="ba-footer__brand">
			<?php bawic_lockup( 'white' ); ?>
			<p>
				<?php echo esc_html( bawic_option( 'footer_tagline' ) ); ?>
				<?php if ( bawic_option( 'presenter_url' ) ) : ?>
					<a href="<?php echo esc_url( bawic_option( 'presenter_url' ) ); ?>" rel="noopener"><?php echo esc_html( bawic_option( 'presenter_name' ) ); ?></a>.
				<?php else : ?>
					<?php echo esc_html( bawic_option( 'presenter_name' ) ); ?>.
				<?php endif; ?>
			</p>
		</div>
		<nav class="ba-footer__col" aria-label="<?php esc_attr_e( 'Platform', 'brushart-wic' ); ?>">
			<h2 class="ba-footer__h"><?php esc_html_e( 'Platform', 'brushart-wic' ); ?></h2>
			<ul>
				<li><a href="<?php echo esc_url( home_url( '/' ) ); ?>"><?php esc_html_e( 'Home', 'brushart-wic' ); ?></a></li>
				<?php foreach ( array( 'portal', 'register', 'verify' ) as $bawic_key ) : ?>
					<?php if ( bawic_page_id( $bawic_key ) ) : ?>
						<li><a href="<?php echo esc_url( bawic_page_url( $bawic_key ) ); ?>"><?php echo esc_html( $bawic_links[ $bawic_key ] ); ?></a></li>
					<?php endif; ?>
				<?php endforeach; ?>
			</ul>
		</nav>
		<nav class="ba-footer__col" aria-label="<?php esc_attr_e( 'For partners', 'brushart-wic' ); ?>">
			<h2 class="ba-footer__h"><?php esc_html_e( 'Clinics and partners', 'brushart-wic' ); ?></h2>
			<ul>
				<?php foreach ( array( 'clinics', 'vendor', 'a11y_statement' ) as $bawic_key ) : ?>
					<?php if ( bawic_page_id( $bawic_key ) ) : ?>
						<li><a href="<?php echo esc_url( bawic_page_url( $bawic_key ) ); ?>"><?php echo esc_html( $bawic_links[ $bawic_key ] ); ?></a></li>
					<?php endif; ?>
				<?php endforeach; ?>
				<?php if ( has_nav_menu( 'footer' ) ) : ?>
					<?php
					wp_nav_menu(
						array(
							'theme_location' => 'footer',
							'container'      => false,
							'items_wrap'     => '%3$s',
							'depth'          => 1,
						)
					);
					?>
				<?php endif; ?>
			</ul>
		</nav>
		<?php if ( $bawic_help ) : ?>
			<div class="ba-footer__col">
				<h2 class="ba-footer__h"><?php echo esc_html( bawic_option( 'help_heading' ) ); ?></h2>
				<ul>
					<?php if ( bawic_option( 'help_phone' ) ) : ?>
						<li><a href="<?php echo esc_url( 'tel:' . preg_replace( '/[^0-9+]/', '', bawic_option( 'help_phone' ) ) ); ?>"><?php echo esc_html( bawic_option( 'help_phone' ) ); ?></a></li>
					<?php endif; ?>
					<?php if ( bawic_option( 'help_email' ) ) : ?>
						<li><a href="<?php echo esc_url( 'mailto:' . bawic_option( 'help_email' ) ); ?>"><?php echo esc_html( antispambot( bawic_option( 'help_email' ) ) ); ?></a></li>
					<?php endif; ?>
					<?php if ( bawic_option( 'help_hours' ) ) : ?>
						<li><?php echo esc_html( bawic_option( 'help_hours' ) ); ?></li>
					<?php endif; ?>
				</ul>
			</div>
		<?php endif; ?>
	</div>
	<div class="ba-wrap ba-footer__base">
		<p>
			&copy; <?php echo esc_html( gmdate( 'Y' ) . ' ' . bawic_option( 'copyright_holder' ) ); ?>.
			<?php echo esc_html( bawic_option( 'footer_note' ) ); ?>
		</p>
	</div>
</footer>
<?php wp_footer(); ?>
</body>
</html>
