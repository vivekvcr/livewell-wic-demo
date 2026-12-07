<?php
/**
 * ACF edit screen for training videos. Same meta keys as the old "Video details" box
 * (training-videos.php); the YouTube link and the hh:mm:ss length are converted on save.
 */

defined( 'ABSPATH' ) || exit;

add_action(
	'acf/include_fields',
	function () {
		if ( ! class_exists( 'WIC_Training_Videos' ) || ! WIC_ACF::active() ) {
			return;
		}
		$k = 'wic_tv';
		WIC_ACF::group(
			$k,
			__( 'Video details', 'wic-tp' ),
			array(
				array(
					'name'          => '_wic_tv_day',
					'label'         => __( 'Day or section number', 'wic-tp' ),
					'type'          => 'number',
					'min'           => 1,
					'default_value' => 1,
					'required'      => 1,
					'wrapper'       => array( 'width' => '25' ),
				),
				array(
					'name'         => '_wic_tv_module',
					'label'        => __( 'Module number', 'wic-tp' ),
					'type'         => 'text',
					'placeholder'  => '1.1',
					'instructions' => __( 'Rows are shown in the Order set under Page attributes.', 'wic-tp' ),
					'wrapper'      => array( 'width' => '25' ),
				),
				array(
					'name'         => '_wic_tv_duration',
					'label'        => __( 'Duration (hh:mm:ss)', 'wic-tp' ),
					'type'         => 'text',
					'placeholder'  => '00:12:30',
					'instructions' => __( 'Used to check completion on the server. Match the length shown on YouTube.', 'wic-tp' ),
					'wrapper'      => array( 'width' => '50' ),
				),
				array(
					'name'         => '_wic_tv_youtube',
					'label'        => __( 'YouTube video ID or link', 'wic-tp' ),
					'type'         => 'text',
					'instructions' => __( 'Paste the video link or its 11-character ID.', 'wic-tp' ),
				),
				array(
					'name'              => '_wic_tv_file',
					'label'             => __( 'Or: video file URL (MP4)', 'wic-tp' ),
					'type'              => 'url',
					'instructions'      => __( 'Used when there is no YouTube ID. Plays in the same popup with no seeking ahead.', 'wic-tp' ),
				),
				array(
					'name'         => '_wic_tv_thumb',
					'label'        => __( 'Thumbnail URL (optional)', 'wic-tp' ),
					'type'         => 'url',
					'instructions' => __( 'Leave empty to use the YouTube thumbnail.', 'wic-tp' ),
				),
			),
			WIC_ACF::on_type( WIC_Training_Videos::CPT ),
			array( 'position' => 'acf_after_title' )
		);
		// Stored as seconds; shown as a clock.
		WIC_ACF::json_bridge(
			'field_' . $k . '_wic_tv_duration',
			'_wic_tv_duration',
			function ( $v ) {
				return $v ? WIC_Training_Videos::clock( (int) $v, true ) : '';
			},
			function ( $v ) {
				return (string) WIC_Training_Videos::parse_clock( sanitize_text_field( (string) $v ) );
			}
		);
		// Stored as the bare ID, whatever was pasted.
		WIC_ACF::json_bridge(
			'field_' . $k . '_wic_tv_youtube',
			'_wic_tv_youtube',
			function ( $v ) {
				return (string) $v;
			},
			function ( $v ) {
				return WIC_Training_Videos::parse_youtube( sanitize_text_field( (string) $v ) );
			}
		);
	}
);
