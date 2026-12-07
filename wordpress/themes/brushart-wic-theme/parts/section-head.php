<?php
/**
 * Kicker, heading and intro shared by the home sections. $args = kicker, heading, lede, id, light, row.
 */

defined( 'ABSPATH' ) || exit;

$bawic_h = wp_parse_args( $args, array( 'kicker' => '', 'heading' => '', 'lede' => '', 'id' => '', 'light' => false ) );
$bawic_l = $bawic_h['light'] ? ' ba-kicker--light' : '';
?>
<?php if ( $bawic_h['kicker'] ) : ?>
	<p class="ba-kicker<?php echo esc_attr( $bawic_l ); ?>"><?php echo esc_html( $bawic_h['kicker'] ); ?></p>
<?php endif; ?>
<h2 id="<?php echo esc_attr( $bawic_h['id'] ); ?>-title" class="ba-h2"><?php echo esc_html( $bawic_h['heading'] ); ?></h2>
<?php if ( $bawic_h['lede'] ) : ?>
	<p class="ba-section__lede"><?php echo esc_html( $bawic_h['lede'] ); ?></p>
<?php endif; ?>
