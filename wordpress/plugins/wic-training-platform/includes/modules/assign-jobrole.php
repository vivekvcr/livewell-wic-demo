<?php
/**
 * "Assign a course" by job role.
 *
 * WIC_Actions::assign() resolves `jobrole:<key>` targets (people whose job role is that key,
 * inside the assigner's scope). The form itself is built in assign-rules.php; until it
 * lists job roles itself, this adds a "Job role" group to its target list in the browser.
 * If assign-rules.php starts printing `jobrole:` options, this script leaves it alone.
 */

defined( 'ABSPATH' ) || exit;

add_action(
	'wic_portal_enqueue',
	function () {
		if ( ! function_exists( 'wic_job_roles' ) || ! is_user_logged_in() || ! current_user_can( 'wic_view_team' ) ) {
			return;
		}
		$roles = wic_job_roles();
		if ( ! $roles ) {
			return;
		}
		$data = array(
			'label' => __( 'Job role', 'wic-tp' ),
			'roles' => $roles,
		);
		wp_add_inline_script(
			'wic-portal',
			'(function(d){document.addEventListener("DOMContentLoaded",function(){'
			. 'document.querySelectorAll("form input[name=action][value=wic_assign]").forEach(function(a){'
			. 'var s=a.form.querySelector("select[name=target]");if(!s||s.querySelector("option[value^=\'jobrole:\']")){return;}'
			. 'var g=document.createElement("optgroup");g.label=d.label;'
			. 'Object.keys(d.roles).forEach(function(k){var o=document.createElement("option");o.value="jobrole:"+k;o.textContent=d.roles[k];g.appendChild(o);});'
			. 'var p=s.querySelector("optgroup:last-of-type");s.insertBefore(g,p);});});}(' . wp_json_encode( $data ) . '));'
		);
	}
);
