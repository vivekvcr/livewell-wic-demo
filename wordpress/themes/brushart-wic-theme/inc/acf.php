<?php
/**
 * ACF: the theme's editable content.
 *
 * Field groups live as JSON in acf-json/ (saved there by the ACF UI, so they sync between
 * sites): Site settings (options page), Home page sections (flexible content on the front
 * page) and Page intro. Every value has a default in this file, so the site still renders
 * the same when ACF is missing or a field has never been saved.
 */

defined( 'ABSPATH' ) || exit;

const BAWIC_OPTIONS = 'bawic_site';

/* ------------------------------------------------------------------ */
/* Wiring                                                             */
/* ------------------------------------------------------------------ */

add_filter(
	'acf/settings/save_json',
	function () {
		return get_template_directory() . '/acf-json';
	}
);

add_filter(
	'acf/settings/load_json',
	function ( $paths ) {
		$paths[] = get_template_directory() . '/acf-json';
		return array_unique( $paths );
	}
);

add_action(
	'acf/init',
	function () {
		if ( function_exists( 'acf_add_options_page' ) ) {
			acf_add_options_page(
				array(
					'page_title'  => __( 'Site settings', 'brushart-wic' ),
					'menu_title'  => __( 'Site settings', 'brushart-wic' ),
					'menu_slug'   => 'bawic-site-settings',
					'parent_slug' => 'themes.php',
					'capability'  => 'edit_theme_options',
					'post_id'     => BAWIC_OPTIONS,
					'autoload'    => true,
				)
			);
		}
	}
);

/** Tell a front-page editor where the content went. */
add_action(
	'admin_notices',
	function () {
		if ( ! function_exists( 'get_field' ) && current_user_can( 'activate_plugins' ) ) {
			echo '<div class="notice notice-warning"><p>' . esc_html__( 'The BrushArt WIC theme edits its home page, header and footer with Advanced Custom Fields. Activate ACF Pro or Secure Custom Fields to change them; until then the built-in wording is shown.', 'brushart-wic' ) . '</p></div>';
		}
	}
);

/* ------------------------------------------------------------------ */
/* Reading                                                            */
/* ------------------------------------------------------------------ */

/** A Site settings value, with the theme default when ACF is off or the field is empty. */
function bawic_option( $name ) {
	$defaults = bawic_option_defaults();
	$value    = function_exists( 'get_field' ) ? get_field( $name, BAWIC_OPTIONS ) : null;
	if ( null === $value || '' === $value || false === $value ) {
		return isset( $defaults[ $name ] ) ? $defaults[ $name ] : '';
	}
	return $value;
}

function bawic_option_defaults() {
	return array(
		'product_label'    => __( 'WIC Training', 'brushart-wic' ),
		'signin_label'     => __( 'Sign in', 'brushart-wic' ),
		'signed_in_label'  => __( 'My training', 'brushart-wic' ),
		'footer_tagline'   => __( 'Staff training for WIC clinics, presented by', 'brushart-wic' ),
		'presenter_name'   => __( 'Brush Art', 'brushart-wic' ),
		'presenter_url'    => 'https://www.brushart.com',
		'copyright_holder' => __( 'Brush Art Corporation', 'brushart-wic' ),
		'footer_note'      => '',
		'help_heading'     => __( 'Training help desk', 'brushart-wic' ),
		'help_phone'       => '',
		'help_email'       => '',
		'help_hours'       => '',
	);
}

/** The home page sections: the saved ones, or the defaults while nothing has been saved. */
function bawic_home_sections( $page_id = 0 ) {
	$page_id = $page_id ? $page_id : (int) get_option( 'page_on_front' );
	if ( $page_id && function_exists( 'get_field' ) ) {
		// Once the page has been saved, even with every section removed, it is the editor's page.
		if ( metadata_exists( 'post', $page_id, 'home_sections' ) ) {
			$rows = get_field( 'home_sections', $page_id );
			return is_array( $rows ) ? $rows : array();
		}
	}
	return bawic_home_defaults();
}

/** Intro line under an ordinary page title. */
function bawic_page_lede( $post_id = 0 ) {
	if ( ! function_exists( 'get_field' ) ) {
		return '';
	}
	return (string) get_field( 'page_lede', $post_id ? $post_id : get_the_ID() );
}

/** URL for a button row: a platform page key, news, or a typed address. */
function bawic_button_url( $row ) {
	$to = isset( $row['link_to'] ) ? $row['link_to'] : 'portal';
	if ( 'url' === $to ) {
		return isset( $row['url'] ) ? (string) $row['url'] : '';
	}
	if ( 'news' === $to ) {
		return post_type_exists( 'wic_news' ) ? (string) get_post_type_archive_link( 'wic_news' ) : '';
	}
	$url = bawic_page_url( $to );
	return ( ! $url && 'portal' === $to ) ? wp_login_url() : $url;
}

/** Print a row of buttons; rows whose destination does not exist are skipped. */
function bawic_buttons( $buttons, $size = 'lg' ) {
	$out = '';
	foreach ( (array) $buttons as $b ) {
		$url = bawic_button_url( $b );
		if ( ! $url || empty( $b['label'] ) ) {
			continue;
		}
		$style = ! empty( $b['style'] ) ? $b['style'] : 'red';
		$ext   = 'url' === ( isset( $b['link_to'] ) ? $b['link_to'] : '' ) && 0 !== strpos( $url, home_url() );
		$out  .= sprintf(
			'<a class="ba-btn ba-btn--%1$s ba-btn--%2$s" href="%3$s"%5$s>%4$s</a>',
			esc_attr( $style ),
			esc_attr( $size ),
			esc_url( $url ),
			esc_html( $b['label'] ),
			$ext ? ' rel="noopener"' : ''
		);
	}
	if ( $out ) {
		echo '<p class="ba-actions">' . $out . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts above.
	}
}

/* ------------------------------------------------------------------ */
/* Defaults and first fill                                            */
/* ------------------------------------------------------------------ */

function bawic_home_defaults() {
	$cards = function ( $icon, $title, $items ) {
		return array(
			'icon'  => $icon,
			'title' => $title,
			'items' => array_map(
				function ( $t ) {
					return array( 'text' => $t );
				},
				$items
			),
		);
	};
	$feature = function ( $icon, $title, $text ) {
		return array( 'icon' => $icon, 'title' => $title, 'text' => $text );
	};
	$button = function ( $label, $to, $style ) {
		return array( 'label' => $label, 'link_to' => $to, 'url' => '', 'style' => $style );
	};

	return array(
		array(
			'acf_fc_layout' => 'hero',
			'kicker'        => __( 'WIC staff training', 'brushart-wic' ),
			'heading'       => __( 'Every WIC clinic, trained and ready.', 'brushart-wic' ),
			'lede'          => __( 'Your required courses, classroom sessions, signed policies and certificates in one place — assigned by your role and clinic, and kept on record for the management evaluation.', 'brushart-wic' ),
			'buttons'       => array(
				$button( __( 'Sign in to your training', 'brushart-wic' ), 'portal', 'red' ),
				$button( __( 'Verify a certificate', 'brushart-wic' ), 'verify', 'ghost' ),
			),
			'show_art'      => 1,
		),
		array(
			'acf_fc_layout' => 'facts',
			'items'         => array(
				array( 'value' => '24/7', 'label' => __( 'sign in from any device and pick up on the slide where you stopped', 'brushart-wic' ) ),
				array( 'value' => '2', 'label' => __( 'languages — switch between English and Español inside a lesson', 'brushart-wic' ) ),
				array( 'value' => '0', 'label' => __( 'training records deleted: when staff leave, their history is kept', 'brushart-wic' ) ),
				array( 'value' => 'AA', 'label' => __( 'WCAG 2.1 — every course works by keyboard and screen reader', 'brushart-wic' ) ),
			),
		),
		array(
			'acf_fc_layout' => 'cards',
			'kicker'        => __( 'Who uses the portal', 'brushart-wic' ),
			'heading'       => __( 'One portal for everyone in the program', 'brushart-wic' ),
			'lede'          => __( 'Staff see what they owe, supervisors see who is behind, and state and local administrators see the whole picture.', 'brushart-wic' ),
			'cards'         => array(
				$cards( 'user', __( 'Clinic staff', 'brushart-wic' ), array( __( 'Your assigned courses with due dates, most urgent first', 'brushart-wic' ), __( 'Transcript, narration speed and full screen in every lesson', 'brushart-wic' ), __( 'Reprint any certificate from your record', 'brushart-wic' ) ) ),
				$cards( 'people', __( 'Supervisors', 'brushart-wic' ), array( __( 'Who is overdue in your clinic, worst first', 'brushart-wic' ), __( 'Approve new staff and extend due dates with a reason', 'brushart-wic' ), __( 'Sign off competency checklists on a phone', 'brushart-wic' ) ) ),
				$cards( 'layers', __( 'Local agency administrators', 'brushart-wic' ), array( __( 'Manage the staff and clinics in your region only', 'brushart-wic' ), __( 'Schedule classroom sessions and take attendance', 'brushart-wic' ), __( 'Export your agency’s records at any time', 'brushart-wic' ) ) ),
				$cards( 'shield', __( 'State WIC office', 'brushart-wic' ), array( __( 'One compliance report: every person, every required course', 'brushart-wic' ), __( 'Assign by person, clinic, job role or everyone', 'brushart-wic' ), __( 'An audit log of who changed what, and when', 'brushart-wic' ) ) ),
				$cards( 'pen', __( 'Training authors', 'brushart-wic' ), array( __( 'Edit wording, questions, images and slide order in the portal', 'brushart-wic' ), __( 'Preview as a learner before publishing', 'brushart-wic' ), __( 'Changes to English flag the Spanish for review', 'brushart-wic' ) ) ),
				$cards( 'store', __( 'Authorized vendors', 'brushart-wic' ), array( __( 'A separate sign-in for WIC-authorized stores', 'brushart-wic' ), __( 'Annual vendor training that resets each calendar year', 'brushart-wic' ), __( 'A certificate code an inspector can check', 'brushart-wic' ) ) ),
			),
		),
		array(
			'acf_fc_layout' => 'features',
			'kicker'        => __( 'What is in the portal', 'brushart-wic' ),
			'heading'       => __( 'Everything WIC training needs', 'brushart-wic' ),
			'lede'          => __( 'From first-week orientation to evaluation day, in one place and one record.', 'brushart-wic' ),
			'tone'          => 'soft',
			'items'         => array(
				$feature( 'book', __( 'Required courses', 'brushart-wic' ), __( 'Assigned by job role and clinic, with due dates and reminders.', 'brushart-wic' ) ),
				$feature( 'play', __( 'Lessons that resume', 'brushart-wic' ), __( 'Narration, transcript and captions; carry on from any device.', 'brushart-wic' ) ),
				$feature( 'check', __( 'Knowledge checks', 'brushart-wic' ), __( 'Scored on the server, with a link back to the slide that explains it.', 'brushart-wic' ) ),
				$feature( 'award', __( 'Certificates', 'brushart-wic' ), __( 'With a QR code and a public page to check them.', 'brushart-wic' ) ),
				$feature( 'people', __( 'Classroom sessions', 'brushart-wic' ), __( 'Book a seat, get a reminder, attendance goes on your record.', 'brushart-wic' ) ),
				$feature( 'pen', __( 'Signed policies', 'brushart-wic' ), __( 'Confidentiality and civil-rights acknowledgements, signed by version.', 'brushart-wic' ) ),
				$feature( 'folder', __( 'Job aids and forms', 'brushart-wic' ), __( 'A searchable library of checklists, guides and templates.', 'brushart-wic' ) ),
				$feature( 'refresh', __( 'Short refreshers', 'brushart-wic' ), __( 'Two-minute reminders spaced out after you finish a course.', 'brushart-wic' ) ),
				$feature( 'globe', __( 'English and Español', 'brushart-wic' ), __( 'Switch language mid-course without losing your place.', 'brushart-wic' ) ),
				$feature( 'chart', __( 'Compliance reports', 'brushart-wic' ), __( 'Every person against every requirement, as a spreadsheet or PDF.', 'brushart-wic' ) ),
				$feature( 'store', __( 'Vendor training', 'brushart-wic' ), __( 'Application, approval and yearly training for authorized stores.', 'brushart-wic' ) ),
				$feature( 'access', __( 'Accessible throughout', 'brushart-wic' ), __( 'Keyboard alone, text enlargement, and nothing shown by colour alone.', 'brushart-wic' ) ),
			),
		),
		array(
			'acf_fc_layout' => 'steps',
			'kicker'        => __( 'New to WIC?', 'brushart-wic' ),
			'heading'       => __( 'Getting started', 'brushart-wic' ),
			'steps'         => array(
				array( 'title' => __( 'Register with your clinic', 'brushart-wic' ), 'text' => __( 'Choose your clinic and supervisor. Your supervisor approves the account, usually the same day.', 'brushart-wic' ) ),
				array( 'title' => __( 'Set your password', 'brushart-wic' ), 'text' => __( 'The approval email has a one-time link. Sign in from any computer, tablet or phone.', 'brushart-wic' ) ),
				array( 'title' => __( 'Work through your courses', 'brushart-wic' ), 'text' => __( 'Your required courses are already assigned, most urgent first. Save and exit whenever you need to.', 'brushart-wic' ) ),
				array( 'title' => __( 'Keep your certificates', 'brushart-wic' ), 'text' => __( 'Every completion lands on your record. Reprint a certificate any time, or share its check code.', 'brushart-wic' ) ),
			),
		),
		array(
			'acf_fc_layout' => 'numbers',
			'kicker'        => __( 'Across the program', 'brushart-wic' ),
			'heading'       => __( 'Training at a glance', 'brushart-wic' ),
			'note'          => __( 'Live counts from the training records.', 'brushart-wic' ),
		),
		array(
			'acf_fc_layout' => 'news',
			'kicker'        => __( 'News', 'brushart-wic' ),
			'heading'       => __( 'Latest from the program', 'brushart-wic' ),
			'count'         => 3,
		),
		array(
			'acf_fc_layout' => 'cta',
			'heading'       => __( 'Ready to start?', 'brushart-wic' ),
			'text'          => __( 'Sign in with your staff account. Joining a clinic? Register and your supervisor will approve you.', 'brushart-wic' ),
			'buttons'       => array(
				$button( __( 'Open the training portal', 'brushart-wic' ), 'portal', 'white' ),
				$button( __( 'Register as new staff', 'brushart-wic' ), 'register', 'ghost' ),
			),
		),
	);
}

/**
 * Write the default sections into the front page once, so an editor opens the page and
 * sees real rows to change rather than an empty field. Runs in wp-admin only, and never
 * again after the first fill (or after anyone has saved the page).
 */
function bawic_seed_home( $page_id = 0 ) {
	$page_id = $page_id ? (int) $page_id : (int) get_option( 'page_on_front' );
	if ( ! $page_id || ! function_exists( 'update_field' ) ) {
		return false;
	}
	$fill = ! metadata_exists( 'post', $page_id, 'home_sections' );
	if ( $fill ) {
		update_field( 'field_bawic_home_sections', bawic_home_defaults(), $page_id );
	}
	update_option( 'bawic_home_seeded', $page_id, false );
	return $fill;
}

add_action(
	'admin_init',
	function () {
		$front = (int) get_option( 'page_on_front' );
		if ( $front && (int) get_option( 'bawic_home_seeded' ) !== $front && current_user_can( 'edit_page', $front ) ) {
			bawic_seed_home( $front );
		}
	}
);
