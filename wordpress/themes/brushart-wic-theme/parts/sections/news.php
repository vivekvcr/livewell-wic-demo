<?php
/**
 * Home section: latest news items from the platform's wic_news type. $args = kicker, heading, count, id.
 * Hidden when there is no news.
 */

defined( 'ABSPATH' ) || exit;

if ( ! post_type_exists( 'wic_news' ) ) {
	return;
}
$bawic_news = get_posts(
	array(
		'post_type'   => 'wic_news',
		'numberposts' => max( 1, min( 6, (int) ( isset( $args['count'] ) ? $args['count'] : 3 ) ) ),
		'post_status' => 'publish',
	)
);
if ( ! $bawic_news ) {
	return;
}
$bawic_archive = get_post_type_archive_link( 'wic_news' );
?>
<section class="ba-section" aria-labelledby="<?php echo esc_attr( $args['id'] ); ?>-title">
	<div class="ba-wrap">
		<header class="ba-section__head ba-section__head--row">
			<div>
				<?php get_template_part( 'parts/section-head', null, array_merge( $args, array( 'lede' => '' ) ) ); ?>
			</div>
			<?php if ( $bawic_archive ) : ?>
				<a class="ba-link-arrow" href="<?php echo esc_url( $bawic_archive ); ?>"><?php esc_html_e( 'All news', 'brushart-wic' ); ?></a>
			<?php endif; ?>
		</header>
		<div class="ba-cards">
			<?php foreach ( $bawic_news as $bawic_post ) : ?>
				<article class="ba-card ba-card--post">
					<p class="ba-card__meta"><time datetime="<?php echo esc_attr( get_the_date( 'c', $bawic_post ) ); ?>"><?php echo esc_html( get_the_date( '', $bawic_post ) ); ?></time></p>
					<h3 class="ba-card__title">
						<?php if ( is_post_type_viewable( 'wic_news' ) ) : ?>
							<a href="<?php echo esc_url( get_permalink( $bawic_post ) ); ?>"><?php echo esc_html( get_the_title( $bawic_post ) ); ?></a>
						<?php else : ?>
							<?php echo esc_html( get_the_title( $bawic_post ) ); ?>
						<?php endif; ?>
					</h3>
					<p class="ba-card__text"><?php echo esc_html( wp_trim_words( wp_strip_all_tags( $bawic_post->post_excerpt ? $bawic_post->post_excerpt : $bawic_post->post_content ), 24 ) ); ?></p>
				</article>
			<?php endforeach; ?>
		</div>
	</div>
</section>
