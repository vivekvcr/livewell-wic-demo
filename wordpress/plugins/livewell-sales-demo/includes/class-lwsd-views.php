<?php
/**
 * Redesigned screens for the sales demo: Home, Certificates, Forms and Ready messages
 * ("Improve UI" in BrushArt's notes), plus the two renamed pages.
 *
 * Every screen reads the platform's own records through its public functions — nothing is
 * stored differently — so what the demo shows is real portal data, just presented visually.
 */

defined( 'ABSPATH' ) || exit;

class LWSD_Views {

	public static function init() {
		add_filter( 'wic_portal_views', array( __CLASS__, 'callbacks' ), 1000 );
	}

	/** Swap in the new screens; wrap the renamed ones so their headings match the menu. */
	public static function callbacks( $views ) {
		$mine = array(
			'home'         => array( __CLASS__, 'home' ),
			'certificates' => array( __CLASS__, 'certificates' ),
			'forms'        => array( __CLASS__, 'forms' ),
			'messages'     => array( __CLASS__, 'messages' ),
			'training'     => array( __CLASS__, 'lessons' ),
		);
		foreach ( $mine as $key => $cb ) {
			if ( isset( $views[ $key ] ) ) {
				$views[ $key ]['lwsd_original'] = $views[ $key ]['callback'];
				$views[ $key ]['callback']      = $cb;
			}
		}
		$wrap = array(
			'competencies' => array( 'Observed competencies', 'Performance Review', __( 'Skills your supervisor has watched you carry out at work, with their notes. New reviews appear here as soon as they are recorded.', 'lwsd' ) ),
			'form_sign'    => array( '', '', '' ),
		);
		foreach ( $wrap as $key => $w ) {
			if ( ! isset( $views[ $key ] ) ) {
				continue;
			}
			$orig                      = $views[ $key ]['callback'];
			$views[ $key ]['callback'] = function ( $uid ) use ( $orig, $w, $key ) {
				ob_start();
				call_user_func( $orig, $uid );
				$html = ob_get_clean();
				if ( $w[0] ) {
					$html = preg_replace(
						'#<h2 class="wic-h">' . preg_quote( esc_html( $w[0] ), '#' ) . '</h2>#',
						'<div class="lwsd-pagehead"><h2 class="wic-h">' . esc_html( $w[1] ) . '</h2><p class="lwsd-lede">' . esc_html( $w[2] ) . '</p></div>',
						$html,
						1
					);
				}
				if ( 'form_sign' === $key ) {
					$html = self::sign_steps( $uid ) . $html;
				}
				echo $html; // phpcs:ignore WordPress.Security.EscapeOutput -- produced by the platform's own escaped view.
			};
		}
		return $views;
	}

	/* ------------------------------------------------------------------ */
	/* Shared pieces                                                      */
	/* ------------------------------------------------------------------ */


	/** Line icons for the demo screens (decorative). */
	public static function ico( $name ) {
		$p = array(
			'book'   => '<path d="M5 4h10a3 3 0 0 1 3 3v13H8a3 3 0 0 1-3-3z"/><path d="M5 17a3 3 0 0 1 3-3h10"/>',
			'play'   => '<rect x="3.5" y="5" width="17" height="14" rx="2.5"/><path d="M10.5 9.2v5.6l4.5-2.8z"/>',
			'award'  => '<circle cx="12" cy="9" r="5"/><path d="M9 13.5L7.5 21l4.5-2.5 4.5 2.5-1.5-7.5"/>',
			'pen'    => '<path d="M4 20l4-1 11-11-3-3L5 16z"/><path d="M14 6l3 3"/>',
			'clip'   => '<rect x="5" y="4.5" width="14" height="16" rx="2"/><path d="M9 3.5h6v3H9zM8.5 12l2 2 4-4M8.5 17h7"/>',
			'mark'   => '<path d="M7 3.5h10v17l-5-3.5-5 3.5z"/>',
			'upload' => '<path d="M12 15V4M7.5 8.5L12 4l4.5 4.5"/><path d="M4 15v4a1 1 0 0 0 1 1h14a1 1 0 0 0 1-1v-4"/>',
			'check'  => '<circle cx="12" cy="12" r="8.5"/><path d="M8 12.5l2.8 2.8L16.5 9.5"/>',
			'cal'    => '<rect x="3.5" y="5" width="17" height="15" rx="2"/><path d="M3.5 10h17M8 3v4M16 3v4"/>',
			'file'   => '<path d="M6 3h8l4 4v14H6z"/><path d="M14 3v4h4M9 12h6M9 16h6"/>',
			'chat'   => '<path d="M4 5h16v11H9l-5 4z"/>',
			'mail'   => '<rect x="3.5" y="5.5" width="17" height="13" rx="2"/><path d="M4 7l8 6 8-6"/>',
		);
		$d = isset( $p[ $name ] ) ? $p[ $name ] : $p['book'];
		return '<svg class="wic-ico lwsd-ico" viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">' . $d . '</svg>';
	}

	private static function url( $view, $args = array() ) {
		return wic_portal_url( $view, $args );
	}

	private static function tone( $id ) {
		$tones = array_keys( LWSD_Brand::pastels() );
		return $tones[ absint( $id ) % count( $tones ) ];
	}

	/** A course's picture: its own first slide image, otherwise a Live Well photo chosen by topic. */
	public static function cover( $course_id ) {
		static $cache = array();
		if ( isset( $cache[ $course_id ] ) ) {
			return $cache[ $course_id ];
		}
		$image = (string) get_post_meta( $course_id, '_lwsd_cover', true );
		if ( ! $image ) {
			foreach ( WIC_Content::tree( $course_id ) as $m ) {
				foreach ( $m['slides'] as $sid ) {
					$url = (string) get_post_meta( $sid, '_wic_image_url', true );
					if ( $url && ! preg_match( '/\.svg($|\?)/i', $url ) ) {
						$image = $url;
						break 2;
					}
				}
			}
		}
		if ( ! $image ) {
			$photos = array( 'tile-women.jpg', 'tile-parents.jpg', 'tile-children.jpg', 'tile-infants.jpg', 'tile-foods.jpg', 'tile-breastfeeding.jpg' );
			static $used = 0;
			$image = LWSD_Brand::img( $photos[ $used++ % count( $photos ) ] );
		}
		$cache[ $course_id ] = $image;
		return $image;
	}

	private static function ring( $pct, $size = 88, $label = '' ) {
		$pct = max( 0, min( 100, (int) $pct ) );
		$r   = 15.9155;
		ob_start();
		?>
		<span class="lwsd-ring" style="--size:<?php echo (int) $size; ?>px" role="img" aria-label="<?php echo esc_attr( $label ? $label : sprintf( __( '%d%% complete', 'lwsd' ), $pct ) ); ?>">
			<svg viewBox="0 0 36 36" aria-hidden="true" focusable="false">
				<circle class="lwsd-ring__track" cx="18" cy="18" r="<?php echo esc_attr( $r ); ?>"/>
				<circle class="lwsd-ring__fill" cx="18" cy="18" r="<?php echo esc_attr( $r ); ?>" stroke-dasharray="<?php echo (int) $pct; ?> 100"/>
			</svg>
			<span class="lwsd-ring__n" aria-hidden="true"><?php echo (int) $pct; ?><small>%</small></span>
		</span>
		<?php
		return ob_get_clean();
	}

	private static function bar( $pct, $label ) {
		$pct = max( 0, min( 100, (int) $pct ) );
		return '<span class="lwsd-bar" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="' . (int) $pct . '" aria-label="' . esc_attr( $label ) . '"><span style="width:' . (int) $pct . '%"></span></span>';
	}

	private static function status_pill( $status ) {
		return '<span class="lwsd-pill lwsd-pill--' . esc_attr( $status ) . '">' . esc_html( wic_status_label( $status ) ) . '</span>';
	}

	/** A lesson card in the Live Well style: photo, pastel label, status, progress, one action. */
	public static function card( $a ) {
		$learn = wic_page_url( 'learn', array( 'course' => $a['course_id'] ) );
		if ( in_array( $a['status'], array( 'complete', 'expired' ), true ) ) {
			$label = 'complete' === $a['status'] ? __( 'Review', 'lwsd' ) : __( 'Retake', 'lwsd' );
		} else {
			$label = $a['last_access'] ? __( 'Continue', 'lwsd' ) : __( 'Start', 'lwsd' );
		}
		$img = self::cover( $a['course_id'] );
		ob_start();
		?>
		<article class="lwsd-card lwsd-tone--<?php echo esc_attr( self::tone( $a['course_id'] ) ); ?>" data-status="<?php echo esc_attr( $a['status'] ); ?>">
			<a class="lwsd-card__media" href="<?php echo esc_url( $learn ); ?>" tabindex="-1" aria-hidden="true">
				<?php if ( $img ) : ?>
					<img src="<?php echo esc_url( $img ); ?>" alt="" loading="lazy">
				<?php else : ?>
					<span class="lwsd-card__art"><?php echo self::ico( 'book' ); // phpcs:ignore ?></span>
				<?php endif; ?>
			</a>
			<div class="lwsd-card__label">
				<h3><a href="<?php echo esc_url( $learn ); ?>"><?php echo esc_html( $a['title'] ); ?></a></h3>
			</div>
			<div class="lwsd-card__body">
				<p class="lwsd-card__meta">
					<?php echo self::status_pill( $a['status'] ); // phpcs:ignore ?>
					<span><?php echo esc_html( sprintf( __( '%d min', 'lwsd' ), max( 1, $a['minutes'] ) ) ); ?></span>
					<?php if ( $a['due_at'] && 'complete' !== $a['status'] ) : ?>
						<span><?php echo esc_html( sprintf( __( 'Due %s', 'lwsd' ), wic_format_date( $a['due_at'] ) ) ); ?></span>
					<?php endif; ?>
				</p>
				<?php echo self::bar( $a['progress'], sprintf( __( '%1$s: %2$d%% complete', 'lwsd' ), $a['title'], $a['progress'] ) ); // phpcs:ignore ?>
				<a class="wic-btn wic-btn--primary lwsd-card__go" href="<?php echo esc_url( $learn ); ?>"><?php echo esc_html( $label ); ?><span class="screen-reader-text"> <?php echo esc_html( $a['title'] ); ?></span></a>
			</div>
		</article>
		<?php
		return ob_get_clean();
	}

	private static function greeting() {
		$h = (int) current_time( 'G' );
		if ( $h < 12 ) {
			return __( 'Good morning', 'lwsd' );
		}
		return $h < 17 ? __( 'Good afternoon', 'lwsd' ) : __( 'Good evening', 'lwsd' );
	}

	/** The lesson to put first: one in progress, else the featured demo lesson, else the next one due. */
	private static function featured( $items ) {
		$demo = (int) get_option( 'lwsd_course_id' );
		$pick = null;
		foreach ( $items as $i ) {
			if ( $i['course_id'] === $demo && 'complete' !== $i['status'] ) {
				return $i;
			}
		}
		foreach ( $items as $i ) {
			if ( 'in_progress' === $i['status'] ) {
				return $i;
			}
			if ( ! $pick && ! in_array( $i['status'], array( 'complete', 'not_applicable' ), true ) ) {
				$pick = $i;
			}
		}
		return $pick;
	}

	/* ------------------------------------------------------------------ */
	/* Home                                                               */
	/* ------------------------------------------------------------------ */

	public static function home( $uid ) {
		$me      = wp_get_current_user();
		$first   = $me->first_name ? $me->first_name : $me->display_name;
		$items   = WIC_Records::user_assignments( $uid );
		$open    = array_values( array_filter( $items, function ( $i ) { return ! in_array( $i['status'], array( 'complete', 'not_applicable' ), true ); } ) );
		$done    = count( $items ) - count( $open );
		$pct     = $items ? (int) round( $done / count( $items ) * 100 ) : 0;
		$count   = array_count_values( wp_list_pluck( $items, 'status' ) );
		$feat    = self::featured( $items );
		$forms   = class_exists( 'WIC_Forms' ) ? WIC_Forms::outstanding( $uid ) : array();
		$certs   = class_exists( 'WIC_Certificates' ) ? WIC_Certificates::for_user( $uid ) : array();
		$clinic  = wic_user_clinic_name( $uid );
		$todo    = count( $open );
		?>
		<section class="lwsd-hero" aria-labelledby="lwsd-hello">
			<div class="lwsd-hero__photo" style="background-image:url('<?php echo esc_url( LWSD_Brand::img( 'hero-family.jpg' ) ); ?>')" aria-hidden="true"></div>
			<div class="lwsd-hero__text">
				<p class="lwsd-kicker"><?php echo esc_html( wp_date( 'l, F j' ) ); ?><?php echo $clinic ? ' · ' . esc_html( $clinic ) : ''; ?></p>
				<h2 id="lwsd-hello"><?php echo esc_html( self::greeting() . ', ' . $first ); ?></h2>
				<p class="lwsd-hero__sum">
					<?php
					if ( $todo ) {
						echo esc_html( sprintf( _n( 'You have %d lesson to finish', 'You have %d lessons to finish', $todo, 'lwsd' ), $todo ) );
						echo $forms ? esc_html( sprintf( _n( ' and %d form to sign.', ' and %d forms to sign.', count( $forms ), 'lwsd' ), count( $forms ) ) ) : '.';
					} else {
						esc_html_e( 'You are all caught up. Nice work!', 'lwsd' );
					}
					?>
				</p>
			</div>
			<?php if ( $feat ) : ?>
				<?php $furl = wic_page_url( 'learn', array( 'course' => $feat['course_id'] ) ); ?>
				<article class="lwsd-feature" aria-labelledby="lwsd-feature-h">
					<?php $fimg = self::cover( $feat['course_id'] ); ?>
					<?php if ( $fimg ) : ?><img class="lwsd-feature__img" src="<?php echo esc_url( $fimg ); ?>" alt=""><?php endif; ?>
					<div class="lwsd-feature__body">
						<p class="lwsd-kicker"><?php echo $feat['last_access'] ? esc_html__( 'Continue where you left off', 'lwsd' ) : esc_html__( 'Your next lesson', 'lwsd' ); ?></p>
						<h3 id="lwsd-feature-h"><?php echo esc_html( $feat['title'] ); ?></h3>
						<p class="lwsd-card__meta"><?php echo self::status_pill( $feat['status'] ); // phpcs:ignore ?><span><?php echo esc_html( sprintf( __( 'About %d min', 'lwsd' ), max( 1, $feat['minutes'] ) ) ); ?></span></p>
						<?php echo self::bar( $feat['progress'], sprintf( __( '%1$s: %2$d%% complete', 'lwsd' ), $feat['title'], $feat['progress'] ) ); // phpcs:ignore ?>
						<a class="wic-btn wic-btn--primary" href="<?php echo esc_url( $furl ); ?>"><?php echo $feat['last_access'] ? esc_html__( 'Continue lesson', 'lwsd' ) : esc_html__( 'Start lesson', 'lwsd' ); ?><span class="screen-reader-text"> <?php echo esc_html( $feat['title'] ); ?></span> <span aria-hidden="true">→</span></a>
					</div>
				</article>
			<?php endif; ?>
		</section>

		<div class="lwsd-home">
			<div class="lwsd-home__main">
				<section class="lwsd-glance" aria-label="<?php esc_attr_e( 'My progress', 'lwsd' ); ?>">
					<div class="lwsd-glance__ring">
						<?php echo self::ring( $pct, 104, sprintf( __( '%d%% of my lessons complete', 'lwsd' ), $pct ) ); // phpcs:ignore ?>
						<div>
							<h3><?php esc_html_e( 'My progress', 'lwsd' ); ?></h3>
							<p><?php echo esc_html( sprintf( __( '%1$d of %2$d lessons complete', 'lwsd' ), $done, count( $items ) ) ); ?></p>
						</div>
					</div>
					<ul class="lwsd-stats">
						<?php
						$tiles = array(
							array( 'not_started', 'peach', __( 'To start', 'lwsd' ), (int) ( $count['not_started'] ?? 0 ) + (int) ( $count['coming_due'] ?? 0 ) ),
							array( 'in_progress', 'sky', __( 'In progress', 'lwsd' ), (int) ( $count['in_progress'] ?? 0 ) ),
							array( 'complete', 'sage', __( 'Completed', 'lwsd' ), (int) ( $count['complete'] ?? 0 ) ),
						);
						foreach ( $tiles as $t ) :
							?>
							<li class="lwsd-tone--<?php echo esc_attr( $t[1] ); ?>"><a href="<?php echo esc_url( self::url( 'training', array( 'filter' => $t[0] ) ) ); ?>"><b><?php echo (int) $t[3]; ?></b><span><?php echo esc_html( $t[2] ); ?></span></a></li>
						<?php endforeach; ?>
					</ul>
					<?php if ( ! empty( $count['overdue'] ) ) : ?>
						<a class="lwsd-alert" href="<?php echo esc_url( self::url( 'training', array( 'filter' => 'overdue' ) ) ); ?>">
							<strong><?php echo esc_html( sprintf( _n( '%d lesson is overdue', '%d lessons are overdue', (int) $count['overdue'], 'lwsd' ), (int) $count['overdue'] ) ); ?></strong>
							<span><?php esc_html_e( 'Finish it first →', 'lwsd' ); ?></span>
						</a>
					<?php endif; ?>
				</section>

				<section class="lwsd-section" aria-labelledby="lwsd-next-h">
					<div class="lwsd-section__head">
						<h3 id="lwsd-next-h"><?php esc_html_e( 'Up next in My Lessons', 'lwsd' ); ?></h3>
						<a href="<?php echo esc_url( self::url( 'training' ) ); ?>"><?php esc_html_e( 'See all lessons', 'lwsd' ); ?></a>
					</div>
					<?php
					$next = array_slice( array_values( array_filter( $open, function ( $i ) use ( $feat ) { return ! $feat || $i['course_id'] !== $feat['course_id']; } ) ), 0, 3 );
					if ( $next ) {
						echo '<div class="lwsd-cards">';
						foreach ( $next as $a ) {
							echo self::card( $a ); // phpcs:ignore
						}
						echo '</div>';
					} else {
						echo '<p class="lwsd-empty">' . esc_html__( 'Nothing else is waiting. New lessons appear here as soon as they are assigned.', 'lwsd' ) . '</p>';
					}
					?>
				</section>

				<section class="lwsd-section" aria-labelledby="lwsd-explore-h">
					<div class="lwsd-section__head"><h3 id="lwsd-explore-h"><?php esc_html_e( 'Everything in one place', 'lwsd' ); ?></h3></div>
					<ul class="lwsd-tiles">
						<?php
						$tiles = array(
							array( 'videos', 'sky', __( 'Training videos', 'lwsd' ), __( 'Short clips to watch and confirm', 'lwsd' ), 'play' ),
							array( 'certificates', 'butter', __( 'Certificates', 'lwsd' ), sprintf( _n( '%d earned', '%d earned', count( $certs ), 'lwsd' ), count( $certs ) ), 'award' ),
							array( 'forms', 'peach', __( 'Forms', 'lwsd' ), $forms ? sprintf( _n( '%d to sign', '%d to sign', count( $forms ), 'lwsd' ), count( $forms ) ) : __( 'All signed', 'lwsd' ), 'pen' ),
							array( 'competencies', 'sage', __( 'Performance Review', 'lwsd' ), __( 'Skills your supervisor observed', 'lwsd' ), 'clip' ),
							array( 'notes', 'blush', __( 'My notes', 'lwsd' ), __( 'Bookmarks and notes from lessons', 'lwsd' ), 'mark' ),
							array( 'outside', 'sky', __( 'Outside training', 'lwsd' ), __( 'Add training you did elsewhere', 'lwsd' ), 'upload' ),
						);
						foreach ( $tiles as $t ) :
							?>
							<li class="lwsd-tile lwsd-tone--<?php echo esc_attr( $t[1] ); ?>">
								<a href="<?php echo esc_url( self::url( $t[0] ) ); ?>">
									<span class="lwsd-tile__ico"><?php echo self::ico( $t[4] ); // phpcs:ignore ?></span>
									<strong><?php echo esc_html( $t[2] ); ?></strong>
									<span><?php echo esc_html( $t[3] ); ?></span>
								</a>
							</li>
						<?php endforeach; ?>
					</ul>
				</section>
			</div>

			<aside class="lwsd-home__side" aria-label="<?php esc_attr_e( 'At a glance', 'lwsd' ); ?>">
				<?php if ( $forms ) : ?>
					<section class="lwsd-panel lwsd-tone--peach" aria-labelledby="lwsd-forms-h">
						<h3 id="lwsd-forms-h"><?php esc_html_e( 'Forms to sign', 'lwsd' ); ?></h3>
						<ul class="lwsd-list">
							<?php foreach ( array_slice( array_keys( $forms ), 0, 3 ) as $fid ) : ?>
								<li><a href="<?php echo esc_url( self::url( 'form_sign', array( 'form' => $fid ) ) ); ?>"><?php echo esc_html( get_the_title( $fid ) ); ?></a></li>
							<?php endforeach; ?>
						</ul>
						<a class="wic-btn wic-btn--small" href="<?php echo esc_url( self::url( 'forms' ) ); ?>"><?php esc_html_e( 'Go to Forms', 'lwsd' ); ?></a>
					</section>
				<?php endif; ?>

				<?php
				$news = get_posts( array( 'post_type' => 'wic_news', 'posts_per_page' => 3, 'post_status' => 'publish' ) );
				if ( $news ) :
					?>
					<section class="lwsd-panel" aria-labelledby="lwsd-news-h">
						<h3 id="lwsd-news-h"><?php esc_html_e( 'News', 'lwsd' ); ?></h3>
						<ul class="lwsd-news">
							<?php foreach ( $news as $n ) : ?>
								<li>
									<time datetime="<?php echo esc_attr( get_the_date( 'c', $n ) ); ?>"><b><?php echo esc_html( get_the_date( 'j', $n ) ); ?></b><?php echo esc_html( get_the_date( 'M', $n ) ); ?></time>
									<a href="<?php echo esc_url( self::url( 'news' ) ); ?>"><?php echo esc_html( $n->post_title ); ?></a>
								</li>
							<?php endforeach; ?>
						</ul>
						<a class="lwsd-more" href="<?php echo esc_url( self::url( 'news' ) ); ?>"><?php esc_html_e( 'All news', 'lwsd' ); ?></a>
					</section>
				<?php endif; ?>

				<section class="lwsd-panel lwsd-panel--msg" aria-labelledby="lwsd-msg-h">
					<h3 id="lwsd-msg-h"><?php esc_html_e( 'Ready messages', 'lwsd' ); ?></h3>
					<p><?php esc_html_e( 'Approved wording for texts and emails to participants — fill in the details and copy.', 'lwsd' ); ?></p>
					<a class="wic-btn wic-btn--small" href="<?php echo esc_url( self::url( 'messages' ) ); ?>"><?php esc_html_e( 'Open messages', 'lwsd' ); ?></a>
				</section>
			</aside>
		</div>
		<?php
	}


	/* ------------------------------------------------------------------ */
	/* My Lessons (renamed from My training)                              */
	/* ------------------------------------------------------------------ */

	public static function lessons( $uid ) {
		$items  = WIC_Records::user_assignments( $uid );
		$demo   = (int) get_option( 'lwsd_course_id' );
		usort(
			$items,
			function ( $a, $b ) use ( $demo ) {
				$rank = array( 'overdue' => 0, 'in_progress' => 1, 'coming_due' => 2, 'not_started' => 3, 'complete' => 5, 'not_applicable' => 6 );
				$ra   = ( $a['course_id'] === $demo && 'complete' !== $a['status'] ) ? -1 : ( $rank[ $a['status'] ] ?? 4 );
				$rb   = ( $b['course_id'] === $demo && 'complete' !== $b['status'] ) ? -1 : ( $rank[ $b['status'] ] ?? 4 );
				return $ra - $rb;
			}
		);
		$filter = isset( $_GET['filter'] ) ? sanitize_key( $_GET['filter'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$count  = array_count_values( wp_list_pluck( $items, 'status' ) );
		$groups = array(
			'not_started' => __( 'Not started', 'lwsd' ),
			'in_progress' => __( 'In progress', 'lwsd' ),
			'coming_due'  => __( 'Coming due', 'lwsd' ),
			'overdue'     => __( 'Overdue', 'lwsd' ),
			'complete'    => __( 'Complete', 'lwsd' ),
		);
		?>
		<div class="lwsd-pagehead">
			<h2 class="wic-h"><?php esc_html_e( 'My Lessons', 'lwsd' ); ?></h2>
			<p class="lwsd-lede"><?php esc_html_e( 'Every lesson assigned to you, in one place. Pick up where you left off — your place is saved on every slide.', 'lwsd' ); ?></p>
		</div>
		<div class="lwsd-chips lwsd-chips--filters" role="group" aria-label="<?php esc_attr_e( 'Show lessons that are', 'lwsd' ); ?>" data-wic-filters>
			<?php foreach ( $groups as $key => $label ) : ?>
				<button type="button" class="lwsd-chipbtn" data-filter="<?php echo esc_attr( $key ); ?>" aria-pressed="<?php echo ( ! $filter || $filter === $key || ( 'not_started' === $filter && 'coming_due' === $key ) ) ? 'true' : 'false'; ?>"><?php echo esc_html( $label ); ?> <span><?php echo (int) ( $count[ $key ] ?? 0 ); ?></span></button>
			<?php endforeach; ?>
		</div>
		<div class="lwsd-cards lwsd-cards--all" data-wic-filter-target>
			<?php
			foreach ( $items as $a ) {
				echo self::card( $a ); // phpcs:ignore
			}
			?>
		</div>
		<p class="lwsd-empty" data-wic-empty <?php echo $items ? 'hidden' : ''; ?>><?php esc_html_e( 'No lessons match these filters.', 'lwsd' ); ?></p>
		<p class="screen-reader-text" aria-live="polite" data-wic-filter-status></p>
		<?php
	}

	/* ------------------------------------------------------------------ */
	/* Certificates                                                       */
	/* ------------------------------------------------------------------ */

	public static function certificates( $uid ) {
		$certs  = WIC_Certificates::for_user( $uid );
		$items  = WIC_Records::user_assignments( $uid );
		$almost = array_slice(
			array_values(
				array_filter(
					$items,
					function ( $i ) {
						return in_array( $i['status'], array( 'in_progress', 'overdue', 'coming_due' ), true ) && $i['progress'] > 0;
					}
				)
			),
			0,
			2
		);
		$valid  = count( array_filter( $certs, function ( $c ) { return 'valid' === WIC_Certificates::state( $c ); } ) );
		$latest = $certs ? $certs[0] : null;
		?>
		<div class="lwsd-pagehead">
			<h2 class="wic-h"><?php esc_html_e( 'Certificates', 'lwsd' ); ?></h2>
			<p class="lwsd-lede"><?php esc_html_e( 'Every certificate you earn is kept here for good. Print one, or share its link — anyone can check it is genuine.', 'lwsd' ); ?></p>
		</div>

		<ul class="lwsd-summary">
			<li class="lwsd-tone--butter"><span class="lwsd-summary__ico"><?php echo self::ico( 'award' ); // phpcs:ignore ?></span><b><?php echo count( $certs ); ?></b><span><?php echo esc_html( _n( 'Certificate earned', 'Certificates earned', count( $certs ), 'lwsd' ) ); ?></span></li>
			<li class="lwsd-tone--sage"><span class="lwsd-summary__ico"><?php echo self::ico( 'check' ); // phpcs:ignore ?></span><b><?php echo (int) $valid; ?></b><span><?php esc_html_e( 'Valid today', 'lwsd' ); ?></span></li>
			<li class="lwsd-tone--sky"><span class="lwsd-summary__ico"><?php echo self::ico( 'cal' ); // phpcs:ignore ?></span><b><?php echo $latest ? esc_html( wp_date( 'M j', strtotime( $latest->issued_at . ' UTC' ) ) ) : '—'; ?></b><span><?php esc_html_e( 'Most recent', 'lwsd' ); ?></span></li>
		</ul>

		<?php if ( $almost ) : ?>
			<section class="lwsd-section" aria-labelledby="lwsd-almost-h">
				<div class="lwsd-section__head"><h3 id="lwsd-almost-h"><?php esc_html_e( 'Almost there', 'lwsd' ); ?></h3></div>
				<div class="lwsd-almost">
					<?php foreach ( $almost as $a ) : ?>
						<div class="lwsd-almost__item">
							<?php echo self::ring( $a['progress'], 64 ); // phpcs:ignore ?>
							<div>
								<strong><?php echo esc_html( $a['title'] ); ?></strong>
								<span><?php esc_html_e( 'Finish this lesson to earn its certificate.', 'lwsd' ); ?></span>
							</div>
							<a class="wic-btn wic-btn--small wic-btn--primary" href="<?php echo esc_url( wic_page_url( 'learn', array( 'course' => $a['course_id'] ) ) ); ?>"><?php esc_html_e( 'Continue', 'lwsd' ); ?><span class="screen-reader-text"> <?php echo esc_html( $a['title'] ); ?></span></a>
						</div>
					<?php endforeach; ?>
				</div>
			</section>
		<?php endif; ?>

		<section class="lwsd-section" aria-labelledby="lwsd-certs-h">
			<div class="lwsd-section__head">
				<h3 id="lwsd-certs-h"><?php esc_html_e( 'My certificates', 'lwsd' ); ?></h3>
				<?php if ( count( $certs ) > 3 ) : ?>
					<label class="lwsd-search"><span class="screen-reader-text"><?php esc_html_e( 'Find a certificate', 'lwsd' ); ?></span><input type="search" placeholder="<?php esc_attr_e( 'Find a certificate…', 'lwsd' ); ?>" data-lwsd-filter="[data-lwsd-cert]"></label>
				<?php endif; ?>
			</div>
			<?php if ( ! $certs ) : ?>
				<div class="lwsd-emptyart">
					<span class="lwsd-emptyart__ico"><?php echo self::ico( 'award' ); // phpcs:ignore ?></span>
					<p><?php esc_html_e( 'Your first certificate appears here as soon as you finish a lesson.', 'lwsd' ); ?></p>
					<a class="wic-btn wic-btn--primary" href="<?php echo esc_url( self::url( 'training' ) ); ?>"><?php esc_html_e( 'Go to My Lessons', 'lwsd' ); ?></a>
				</div>
			<?php else : ?>
				<div class="lwsd-certs">
					<?php foreach ( $certs as $i => $c ) : ?>
						<?php
						$state  = WIC_Certificates::state( $c );
						$verify = WIC_Certificates::verify_url( $c );
						?>
						<article class="lwsd-cert lwsd-tone--<?php echo esc_attr( self::tone( $i + 2 ) ); ?>" data-lwsd-cert data-text="<?php echo esc_attr( strtolower( $c->course_title ) ); ?>">
							<div class="lwsd-cert__paper">
								<span class="lwsd-cert__seal" aria-hidden="true"><?php echo self::ico( 'award' ); // phpcs:ignore ?></span>
								<p class="lwsd-cert__kicker"><?php esc_html_e( 'Certificate of completion', 'lwsd' ); ?></p>
								<h4><?php echo esc_html( $c->course_title ); ?></h4>
								<p class="lwsd-cert__date"><?php echo esc_html( sprintf( __( 'Completed %s', 'lwsd' ), wic_format_date( $c->issued_at ) ) ); ?></p>
							</div>
							<dl class="lwsd-cert__facts">
								<div><dt><?php esc_html_e( 'Score', 'lwsd' ); ?></dt><dd><?php echo (int) $c->score; ?>%</dd></div>
								<div><dt><?php esc_html_e( 'Number', 'lwsd' ); ?></dt><dd><code><?php echo esc_html( $c->cert_number ); ?></code></dd></div>
								<div><dt><?php esc_html_e( 'Status', 'lwsd' ); ?></dt><dd><span class="lwsd-pill lwsd-pill--<?php echo esc_attr( 'valid' === $state ? 'complete' : 'overdue' ); ?>"><?php echo esc_html( ucfirst( $state ) ); ?></span></dd></div>
							</dl>
							<div class="lwsd-cert__actions">
								<a class="wic-btn wic-btn--small wic-btn--primary" href="<?php echo esc_url( WIC_Certificates::url( $c ) ); ?>"><?php esc_html_e( 'View & print', 'lwsd' ); ?><span class="screen-reader-text"> <?php echo esc_html( $c->course_title ); ?></span></a>
								<button type="button" class="wic-btn wic-btn--small" data-lwsd-copy-text="<?php echo esc_attr( $verify ); ?>"><?php esc_html_e( 'Copy check link', 'lwsd' ); ?><span class="screen-reader-text"> <?php echo esc_html( $c->course_title ); ?></span></button>
							</div>
						</article>
					<?php endforeach; ?>
				</div>
				<p class="lwsd-empty" data-lwsd-filter-empty hidden><?php esc_html_e( 'No certificate matches that search.', 'lwsd' ); ?></p>
			<?php endif; ?>
		</section>
		<div class="lwsd-toast" role="status" aria-live="polite" data-lwsd-toast></div>
		<?php
	}

	/* ------------------------------------------------------------------ */
	/* Forms                                                              */
	/* ------------------------------------------------------------------ */

	private static function read_minutes( $post_id ) {
		$words = str_word_count( wp_strip_all_tags( (string) get_post_field( 'post_content', $post_id ) ) );
		return max( 1, (int) ceil( $words / 200 ) );
	}

	public static function forms( $uid ) {
		$required = WIC_Forms::required_for( $uid );
		$history  = WIC_Forms::user_signatures( $uid );
		$todo     = array();
		$signed   = array();
		foreach ( $required as $fid => $why ) {
			$sig = WIC_Forms::current_signature( $uid, $fid );
			if ( $sig ) {
				$signed[ $fid ] = array( $why, $sig );
			} else {
				$todo[ $fid ] = $why;
			}
		}
		$total = count( $required );
		$n     = count( $signed );
		?>
		<div class="lwsd-pagehead">
			<h2 class="wic-h"><?php esc_html_e( 'Forms', 'lwsd' ); ?></h2>
			<p class="lwsd-lede"><?php esc_html_e( 'Policies and agreements your role asks you to read and sign. It only takes a minute — type your name and you are done.', 'lwsd' ); ?></p>
		</div>

		<?php if ( $total ) : ?>
			<section class="lwsd-formprog" aria-label="<?php esc_attr_e( 'Forms progress', 'lwsd' ); ?>">
				<?php echo self::ring( $total ? round( $n / $total * 100 ) : 100, 72, sprintf( __( '%1$d of %2$d forms signed', 'lwsd' ), $n, $total ) ); // phpcs:ignore ?>
				<div>
					<h3><?php echo esc_html( $todo ? sprintf( __( 'You have signed %1$d of %2$d forms', 'lwsd' ), $n, $total ) : __( 'All your forms are signed', 'lwsd' ) ); ?></h3>
					<ol class="lwsd-steps" aria-hidden="true">
						<?php foreach ( $required as $fid => $why ) : ?>
							<li class="<?php echo isset( $signed[ $fid ] ) ? 'is-done' : ''; ?>"></li>
						<?php endforeach; ?>
					</ol>
				</div>
			</section>
		<?php endif; ?>

		<section class="lwsd-section" aria-labelledby="lwsd-todo-h">
			<div class="lwsd-section__head"><h3 id="lwsd-todo-h"><?php esc_html_e( 'To read and sign', 'lwsd' ); ?></h3></div>
			<?php if ( ! $todo ) : ?>
				<div class="lwsd-emptyart lwsd-emptyart--good">
					<span class="lwsd-emptyart__ico"><?php echo self::ico( 'check' ); // phpcs:ignore ?></span>
					<p><?php esc_html_e( 'Nothing to sign right now. If a policy changes, the new version will appear here.', 'lwsd' ); ?></p>
				</div>
			<?php else : ?>
				<div class="lwsd-forms">
					<?php foreach ( $todo as $fid => $why ) : ?>
						<article class="lwsd-form lwsd-tone--peach">
							<span class="lwsd-form__ico" aria-hidden="true"><?php echo self::ico( 'file' ); // phpcs:ignore ?></span>
							<div class="lwsd-form__body">
								<h4><?php echo esc_html( get_the_title( $fid ) ); ?></h4>
								<p class="lwsd-card__meta">
									<span class="lwsd-chip"><?php echo esc_html( $why ); ?></span>
									<span><?php echo esc_html( sprintf( __( 'Version %d', 'lwsd' ), WIC_Forms::version( $fid ) ) ); ?></span>
									<span><?php echo esc_html( sprintf( __( '%d min read', 'lwsd' ), self::read_minutes( $fid ) ) ); ?></span>
								</p>
								<p class="lwsd-form__excerpt"><?php echo esc_html( wp_trim_words( wp_strip_all_tags( get_post_field( 'post_content', $fid ) ), 22 ) ); ?></p>
							</div>
							<a class="wic-btn wic-btn--primary" href="<?php echo esc_url( self::url( 'form_sign', array( 'form' => $fid ) ) ); ?>"><?php esc_html_e( 'Read and sign', 'lwsd' ); ?><span class="screen-reader-text"> <?php echo esc_html( get_the_title( $fid ) ); ?></span></a>
						</article>
					<?php endforeach; ?>
				</div>
			<?php endif; ?>
		</section>

		<section class="lwsd-section" aria-labelledby="lwsd-signed-h">
			<div class="lwsd-section__head"><h3 id="lwsd-signed-h"><?php esc_html_e( 'Signed', 'lwsd' ); ?></h3></div>
			<?php if ( ! $history ) : ?>
				<p class="lwsd-empty"><?php esc_html_e( 'Forms you sign are listed here with the date and the version you signed.', 'lwsd' ); ?></p>
			<?php else : ?>
				<ol class="lwsd-timeline">
					<?php foreach ( $history as $s ) : ?>
						<?php $current = (int) $s->form_version === WIC_Forms::version( $s->form_id ); ?>
						<li>
							<span class="lwsd-timeline__dot<?php echo $current ? '' : ' is-old'; ?>" aria-hidden="true"></span>
							<div>
								<a href="<?php echo esc_url( self::url( 'form_sign', array( 'form' => $s->form_id ) ) ); ?>"><strong><?php echo esc_html( $s->form_title ); ?></strong></a>
								<span><?php echo esc_html( sprintf( __( 'Signed as “%1$s” on %2$s · version %3$d', 'lwsd' ), $s->signed_name, wic_format_date( $s->signed_at ), (int) $s->form_version ) ); ?></span>
							</div>
							<?php if ( $current ) : ?>
								<span class="lwsd-pill lwsd-pill--complete"><?php esc_html_e( 'Current', 'lwsd' ); ?></span>
							<?php else : ?>
								<span class="lwsd-pill lwsd-pill--coming_due"><?php esc_html_e( 'Newer version', 'lwsd' ); ?></span>
							<?php endif; ?>
						</li>
					<?php endforeach; ?>
				</ol>
			<?php endif; ?>
		</section>
		<?php
	}

	/** Read → agree → sign, above the platform's own signing form. */
	private static function sign_steps( $uid ) {
		$fid    = isset( $_GET['form'] ) ? absint( $_GET['form'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification
		$signed = $fid && WIC_Forms::current_signature( $uid, $fid );
		$steps  = array( __( 'Read the form', 'lwsd' ), __( 'Tick to agree', 'lwsd' ), __( 'Type your name to sign', 'lwsd' ) );
		$out    = '<ol class="lwsd-signsteps' . ( $signed ? ' is-signed' : '' ) . '" aria-label="' . esc_attr__( 'How signing works', 'lwsd' ) . '">';
		foreach ( $steps as $i => $s ) {
			$out .= '<li><span>' . ( $i + 1 ) . '</span>' . esc_html( $s ) . '</li>';
		}
		return $out . '</ol>';
	}

	/* ------------------------------------------------------------------ */
	/* Ready messages                                                     */
	/* ------------------------------------------------------------------ */

	public static function messages( $uid ) {
		$msgs = get_posts(
			array(
				'post_type'      => 'wic_message',
				'post_status'    => 'publish',
				'posts_per_page' => 200,
				'orderby'        => 'title',
				'order'          => 'ASC',
			)
		);
		$cats   = get_terms( array( 'taxonomy' => 'wic_message_cat', 'hide_empty' => true ) );
		$fields = array();
		foreach ( $msgs as $m ) {
			if ( preg_match_all( '/\[([^\]\[]{2,30})\]/', $m->post_content, $mm ) ) {
				foreach ( $mm[1] as $f ) {
					$f            = strtolower( trim( $f ) );
					$fields[ $f ] = isset( $fields[ $f ] ) ? $fields[ $f ] + 1 : 1;
				}
			}
		}
		arsort( $fields );
		$fields = array_slice( array_keys( $fields ), 0, 8 );
		$me     = wp_get_current_user();
		$prefill = array(
			'clinic name' => wic_user_clinic_name( $uid ),
			'staff name'  => $me->first_name ? $me->first_name : $me->display_name,
		);
		?>
		<div class="lwsd-pagehead">
			<h2 class="wic-h"><?php esc_html_e( 'Ready messages', 'lwsd' ); ?></h2>
			<p class="lwsd-lede"><?php esc_html_e( 'Approved wording for texting and emailing participants. Fill in the details once — every message updates — then copy the one you need.', 'lwsd' ); ?></p>
		</div>

		<div class="lwsd-msgs" data-lwsd-msgs>
			<aside class="lwsd-msgs__side">
				<?php if ( $fields ) : ?>
					<section class="lwsd-panel lwsd-tone--sky" aria-labelledby="lwsd-fill-h">
						<h3 id="lwsd-fill-h"><?php esc_html_e( 'Fill in the details', 'lwsd' ); ?></h3>
						<p class="lwsd-help"><?php esc_html_e( 'Optional. Anything you leave blank stays highlighted in the message.', 'lwsd' ); ?></p>
						<?php foreach ( $fields as $i => $f ) : ?>
							<div class="lwsd-field">
								<label for="lwsd-f-<?php echo (int) $i; ?>"><?php echo esc_html( ucfirst( $f ) ); ?></label>
								<input type="text" id="lwsd-f-<?php echo (int) $i; ?>" data-lwsd-field="<?php echo esc_attr( $f ); ?>" value="<?php echo esc_attr( isset( $prefill[ $f ] ) ? $prefill[ $f ] : '' ); ?>" autocomplete="off">
							</div>
						<?php endforeach; ?>
						<button type="button" class="wic-btn wic-btn--small" data-lwsd-clear><?php esc_html_e( 'Clear details', 'lwsd' ); ?></button>
					</section>
				<?php endif; ?>
			</aside>

			<div class="lwsd-msgs__main">
				<div class="lwsd-msgs__tools">
					<div class="lwsd-chips" role="group" aria-label="<?php esc_attr_e( 'Show messages about', 'lwsd' ); ?>">
						<button type="button" class="lwsd-chipbtn" aria-pressed="true" data-lwsd-cat=""><?php esc_html_e( 'All', 'lwsd' ); ?> <span><?php echo count( $msgs ); ?></span></button>
						<?php foreach ( (array) $cats as $c ) : ?>
							<button type="button" class="lwsd-chipbtn" aria-pressed="false" data-lwsd-cat="<?php echo esc_attr( $c->slug ); ?>"><?php echo esc_html( $c->name ); ?> <span><?php echo (int) $c->count; ?></span></button>
						<?php endforeach; ?>
					</div>
					<label class="lwsd-search"><span class="screen-reader-text"><?php esc_html_e( 'Search messages', 'lwsd' ); ?></span><input type="search" placeholder="<?php esc_attr_e( 'Search messages…', 'lwsd' ); ?>" data-lwsd-msg-search></label>
				</div>

				<div class="lwsd-msglist">
					<?php foreach ( $msgs as $m ) : ?>
						<?php
						$text    = trim( wp_strip_all_tags( $m->post_content ) );
						$terms   = wp_get_post_terms( $m->ID, 'wic_message_cat' );
						$slugs   = wp_list_pluck( $terms, 'slug' );
						$names   = wp_list_pluck( $terms, 'name' );
						$isemail = false !== stripos( $m->post_title, 'email' ) || false !== stripos( $text, 'thank you,' ) || preg_match( '/^(hello|dear)\b/i', $text );
						$kind    = $isemail ? 'email' : 'text';
						?>
						<article class="lwsd-msg lwsd-msg--<?php echo esc_attr( $kind ); ?>" data-cats="<?php echo esc_attr( implode( ' ', $slugs ) ); ?>" data-text="<?php echo esc_attr( strtolower( $m->post_title . ' ' . $text ) ); ?>">
							<header>
								<span class="lwsd-msg__kind"><?php echo self::ico( $isemail ? 'mail' : 'chat' ); // phpcs:ignore ?><?php echo $isemail ? esc_html__( 'Email', 'lwsd' ) : esc_html__( 'Text message', 'lwsd' ); ?></span>
								<?php if ( $names ) : ?><span class="lwsd-chip"><?php echo esc_html( implode( ', ', $names ) ); ?></span><?php endif; ?>
							</header>
							<h3><?php echo esc_html( $m->post_title ); ?></h3>
							<div class="lwsd-msg__bubble" id="lwsd-msg-<?php echo (int) $m->ID; ?>" data-lwsd-template="<?php echo esc_attr( $text ); ?>"><?php echo nl2br( esc_html( $text ) ); ?></div>
							<footer>
								<?php if ( ! $isemail ) : ?>
									<span class="lwsd-msg__count" data-lwsd-count></span>
								<?php endif; ?>
								<button type="button" class="wic-btn wic-btn--small wic-btn--primary" data-lwsd-copy="lwsd-msg-<?php echo (int) $m->ID; ?>"><?php esc_html_e( 'Copy', 'lwsd' ); ?><span class="screen-reader-text"> <?php echo esc_html( $m->post_title ); ?></span></button>
							</footer>
						</article>
					<?php endforeach; ?>
				</div>
				<p class="lwsd-empty" data-lwsd-msg-empty hidden><?php esc_html_e( 'No messages match. Try another word or show all.', 'lwsd' ); ?></p>
			</div>
		</div>
		<div class="lwsd-toast" role="status" aria-live="polite" data-lwsd-toast></div>
		<?php
	}
}
