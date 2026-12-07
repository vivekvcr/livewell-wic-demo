<?php
/**
 * Every page view saved as its own record (Product Definition, section 09).
 *
 * The positions table keeps one row per person per run — where they are now and what they
 * have seen. That answers "how far", but not "how long on which page" or "in what order".
 * Here every slide change writes one row: who, which course, run and version, which slide,
 * when, and how long they spent on the slide before it. Time per page and drop-off then
 * become plain queries instead of features.
 *
 * Cost: one insert per slide change, in the same request that already updates the position.
 * Rows are never updated or deleted.
 */

defined( 'ABSPATH' ) || exit;

add_filter(
	'wic_table_sql',
	function ( $sql, $c ) {
		$sql[] = 'CREATE TABLE ' . wic_table( 'page_views' ) . " (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  user_id bigint(20) unsigned NOT NULL,
  course_id bigint(20) unsigned NOT NULL,
  run int(10) unsigned NOT NULL DEFAULT 1,
  course_version int(10) unsigned NOT NULL DEFAULT 1,
  slide_id bigint(20) unsigned NOT NULL,
  prev_slide bigint(20) unsigned NOT NULL DEFAULT 0,
  prev_seconds int(10) unsigned NOT NULL DEFAULT 0,
  viewed_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY user_course (user_id,course_id),
  KEY course_slide (course_id,slide_id),
  KEY course_prev (course_id,prev_slide)
) $c;";
		return $sql;
	},
	10,
	2
);

add_action( 'wic_init', array( 'WIC_Page_Views', 'init' ) );

class WIC_Page_Views {

	public static function init() {
		// Fires inside WIC_Records::touch() before the position row is updated, so the
		// position still holds the previous slide and when it was opened.
		add_action( 'wic_position_touched', array( __CLASS__, 'record' ), 10, 3 );
	}

	public static function record( $user_id, $course_id, $slide_id ) {
		global $wpdb;
		$run  = WIC_Records::current_run( $user_id, $course_id );
		$pos  = WIC_Records::position( $user_id, $course_id, $run );
		$prev = 0;
		$secs = 0;
		if ( $pos && (int) $pos->current_slide ) {
			$prev = (int) $pos->current_slide;
			// Same idle cap as the position's time_spent, so the two never disagree.
			$secs = max( 0, min( time() - strtotime( $pos->last_access . ' UTC' ), (int) wic_setting( 'idle_cap_seconds' ) ) );
		}
		$a = WIC_Records::active_assignment( $user_id, $course_id );
		$wpdb->insert(
			wic_table( 'page_views' ),
			array(
				'user_id'        => (int) $user_id,
				'course_id'      => (int) $course_id,
				'run'            => (int) $run,
				'course_version' => $a ? (int) $a->course_version : WIC_Content::course_version( $course_id ),
				'slide_id'       => (int) $slide_id,
				'prev_slide'     => $prev,
				'prev_seconds'   => (int) $secs,
				'viewed_at'      => wic_now(),
			)
		);
	}

	/**
	 * Time on each slide of a course for a set of people: slide_id => views, average and
	 * total seconds. A slide's time is known once the person moves on from it, so the last
	 * slide someone left the course on has views but no time yet.
	 */
	public static function slide_stats( $course_id, $user_ids ) {
		global $wpdb;
		$ids = array_filter( array_map( 'intval', (array) $user_ids ) );
		if ( ! $ids ) {
			return array();
		}
		$in  = implode( ',', $ids );
		$out = array();
		$t   = wic_table( 'page_views' );
		foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT slide_id, COUNT(*) AS views, COUNT(DISTINCT user_id) AS people FROM $t WHERE course_id = %d AND user_id IN ($in) GROUP BY slide_id", $course_id ) ) as $r ) { // phpcs:ignore WordPress.DB.PreparedSQL
			$out[ (int) $r->slide_id ] = array( 'views' => (int) $r->views, 'people' => (int) $r->people, 'timed' => 0, 'avg' => 0, 'total' => 0 );
		}
		foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT prev_slide, COUNT(*) AS n, SUM(prev_seconds) AS total FROM $t WHERE course_id = %d AND prev_slide > 0 AND user_id IN ($in) GROUP BY prev_slide", $course_id ) ) as $r ) { // phpcs:ignore WordPress.DB.PreparedSQL
			$sid = (int) $r->prev_slide;
			if ( ! isset( $out[ $sid ] ) ) {
				$out[ $sid ] = array( 'views' => 0, 'people' => 0, 'timed' => 0, 'avg' => 0, 'total' => 0 );
			}
			$out[ $sid ]['timed'] = (int) $r->n;
			$out[ $sid ]['total'] = (int) $r->total;
			$out[ $sid ]['avg']   = $r->n ? (int) round( $r->total / $r->n ) : 0;
		}
		return $out;
	}

	/** Seconds a person has spent across all their page views of one course (all runs). */
	public static function person_seconds( $user_id, $course_id ) {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT SUM(prev_seconds) FROM ' . wic_table( 'page_views' ) . ' WHERE user_id = %d AND course_id = %d', $user_id, $course_id ) );
	}

	/** "1m 05s" style for short durations. */
	public static function clock( $s ) {
		$s = (int) $s;
		return $s >= 60 ? sprintf( '%dm %02ds', floor( $s / 60 ), $s % 60 ) : sprintf( '%ds', $s );
	}
}
