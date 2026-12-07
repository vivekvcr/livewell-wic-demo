<?php
/**
 * Live Well front page for the sales demo: the Live Well hero, the five things a learner
 * does (as the pastel photo tiles from livewell.wicresources.org), a look at the example
 * lesson, and three steps. Every link goes into the simplified portal.
 */

defined( 'ABSPATH' ) || exit;

get_header();

$lwwt_img  = LWWT_URL . '/assets/img/';
$lwwt_url  = function ( $view = '' ) {
	$base = bawic_page_url( 'portal' );
	if ( ! $base ) {
		return wp_login_url();
	}
	return $view ? add_query_arg( 'view', $view, $base ) : $base;
};
$lwwt_course = (int) get_option( 'lwsd_course_id' );
$lwwt_tiles  = array(
	array( 'training', 'tile-women.jpg', 'peach', __( 'My Lessons', 'livewell-wic' ) ),
	array( 'videos', 'tile-parents.jpg', 'sky', __( 'Training videos', 'livewell-wic' ) ),
	array( 'certificates', 'tile-children.jpg', 'butter', __( 'Certificates', 'livewell-wic' ) ),
	array( 'forms', 'tile-infants.jpg', 'sage', __( 'Forms', 'livewell-wic' ) ),
	array( 'messages', 'tile-foods.jpg', 'peach', __( 'Ready messages', 'livewell-wic' ) ),
);
?>
<section class="lw-hero" style="background-image:url('<?php echo esc_url( $lwwt_img . 'hero-family.jpg' ); ?>')">
	<div class="ba-wrap lw-hero__inner">
		<p class="lw-hero__kicker"><?php esc_html_e( 'WIC staff training', 'livewell-wic' ); ?></p>
		<h1><?php esc_html_e( 'Live Well', 'livewell-wic' ); ?></h1>
		<p class="lw-hero__lede"><?php esc_html_e( 'Short, visual lessons your clinic team can finish between appointments — with progress saved on every slide and a certificate at the end.', 'livewell-wic' ); ?></p>
		<p class="lw-hero__cta">
			<a class="ba-btn ba-btn--lg lw-btn-plum" href="<?php echo esc_url( $lwwt_url() ); ?>"><?php echo is_user_logged_in() ? esc_html__( 'Go to My Learning', 'livewell-wic' ) : esc_html__( 'Sign in to start', 'livewell-wic' ); ?></a>
			<?php if ( $lwwt_course && bawic_page_id( 'learn' ) && is_user_logged_in() ) : ?>
				<a class="ba-btn ba-btn--lg ba-btn--ghost" href="<?php echo esc_url( add_query_arg( 'course', $lwwt_course, bawic_page_url( 'learn' ) ) ); ?>"><?php esc_html_e( 'Try the example lesson', 'livewell-wic' ); ?></a>
			<?php endif; ?>
		</p>
	</div>
</section>

<section class="lw-tiles-wrap" aria-labelledby="lw-tiles-h">
	<div class="ba-wrap">
		<h2 id="lw-tiles-h" class="screen-reader-text"><?php esc_html_e( 'What you can do', 'livewell-wic' ); ?></h2>
		<ul class="lw-tiles">
			<?php foreach ( $lwwt_tiles as $t ) : ?>
				<li class="lw-tile lw-tile--<?php echo esc_attr( $t[2] ); ?>">
					<a href="<?php echo esc_url( $lwwt_url( $t[0] ) ); ?>">
						<img src="<?php echo esc_url( $lwwt_img . $t[1] ); ?>" alt="" loading="lazy">
						<span><?php echo esc_html( $t[3] ); ?></span>
					</a>
				</li>
			<?php endforeach; ?>
		</ul>
	</div>
</section>

<section class="lw-lesson" aria-labelledby="lw-lesson-h">
	<div class="ba-wrap lw-lesson__grid">
		<div class="lw-lesson__art" aria-hidden="true">
			<img src="<?php echo esc_url( plugins_url( 'livewell-sales-demo/assets/lesson/intro-eating.jpg' ) ); ?>" alt="" loading="lazy">
			<span class="lw-lesson__badge"><?php esc_html_e( '11 slides · about 10 min', 'livewell-wic' ); ?></span>
		</div>
		<div>
			<p class="lw-kicker"><?php esc_html_e( 'A lesson you do, not just read', 'livewell-wic' ); ?></p>
			<h2 id="lw-lesson-h"><?php esc_html_e( 'Prenatal Nutrition: Healthy Eating and Supplements', 'livewell-wic' ); ?></h2>
			<ul class="lw-checks">
				<li><?php esc_html_e( 'Explore the pregnancy plate, one food group at a time', 'livewell-wic' ); ?></li>
				<li><?php esc_html_e( 'Call myth or fact on prenatal vitamins', 'livewell-wic' ); ?></li>
				<li><?php esc_html_e( 'Sort folate foods and compare iron and teen nutrient needs', 'livewell-wic' ); ?></li>
				<li><?php esc_html_e( 'Practise a real conversation with a participant', 'livewell-wic' ); ?></li>
				<li><?php esc_html_e( 'Narrated, with a searchable transcript and quick checks', 'livewell-wic' ); ?></li>
			</ul>
			<a class="ba-btn lw-btn-slate" href="<?php echo esc_url( $lwwt_url( 'training' ) ); ?>"><?php esc_html_e( 'See My Lessons', 'livewell-wic' ); ?></a>
		</div>
	</div>
</section>

<section class="lw-steps" aria-labelledby="lw-steps-h">
	<div class="ba-wrap">
		<h2 id="lw-steps-h"><?php esc_html_e( 'How it works', 'livewell-wic' ); ?></h2>
		<ol>
			<li><b>1</b><strong><?php esc_html_e( 'Lessons are assigned', 'livewell-wic' ); ?></strong><span><?php esc_html_e( 'Your role decides what you need; it appears in My Lessons with a due date.', 'livewell-wic' ); ?></span></li>
			<li><b>2</b><strong><?php esc_html_e( 'Learn at your pace', 'livewell-wic' ); ?></strong><span><?php esc_html_e( 'Stop any time — the portal remembers the exact slide you were on.', 'livewell-wic' ); ?></span></li>
			<li><b>3</b><strong><?php esc_html_e( 'Earn your certificate', 'livewell-wic' ); ?></strong><span><?php esc_html_e( 'Finish and pass the quick checks; anyone can verify the certificate online.', 'livewell-wic' ); ?></span></li>
		</ol>
	</div>
</section>
<?php
get_footer();
