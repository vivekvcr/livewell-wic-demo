<?php
/**
 * Front page: the "Home page sections" flexible-content field, one template part per
 * layout (parts/sections/{layout}.php). Until the page is saved the theme defaults show.
 */

defined( 'ABSPATH' ) || exit;

get_header();

foreach ( bawic_home_sections( get_queried_object_id() ) as $bawic_i => $bawic_row ) {
	$bawic_layout = isset( $bawic_row['acf_fc_layout'] ) ? sanitize_key( $bawic_row['acf_fc_layout'] ) : '';
	if ( $bawic_layout && locate_template( 'parts/sections/' . $bawic_layout . '.php' ) ) {
		get_template_part( 'parts/sections/' . $bawic_layout, null, array_merge( $bawic_row, array( 'id' => 'ba-' . $bawic_layout . '-' . $bawic_i ) ) );
	}
}

get_footer();
