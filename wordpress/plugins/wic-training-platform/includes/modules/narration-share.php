<?php
/**
 * Narration matched to the script, not the agency (Product Definition § 05).
 *
 * Every narration recording is stored against a hash of its normalised script, its
 * language and its voice. When a slide's script matches a script that already has audio —
 * in any agency's course, a fork, or the shared library — the slide reuses that audio
 * instead of anyone recording, uploading or generating it again.
 *
 * Reusing recorded audio always works. Generating new audio stays behind the open
 * decision `decision_generated_narration`: only when it is on is the
 * `wic_narration_generate` filter asked for a new file (no generator ships with the
 * platform; the player's browser voice is not stored).
 */

defined( 'ABSPATH' ) || exit;

add_filter(
	'wic_table_sql',
	function ( $sql, $c ) {
		$sql[] = 'CREATE TABLE ' . wic_table( 'narration_audio' ) . " (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  script_hash char(40) NOT NULL,
  lang varchar(20) NOT NULL DEFAULT 'en',
  voice varchar(60) NOT NULL DEFAULT '',
  audio_url text NOT NULL,
  duration int(11) NOT NULL DEFAULT 0,
  created datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY script (script_hash,lang,voice)
) $c;";
		return $sql;
	},
	10,
	2
);

class WIC_Narration {

	/** Slide meta for the script hash. `_wicn_` so it never travels in packages or version fingerprints. */
	const HASH_META = '_wicn_script_hash';
	const FROM_META = '_wicn_reused';

	/** Recorded (uploaded) audio has no named voice. */
	const RECORDED = '';

	/** slide ID => audio URL before the save in progress, so a deliberate removal is respected. */
	private static $before = array();

	public static function init() {
		add_action( 'pre_post_update', array( __CLASS__, 'remember_before' ), 10, 1 );
		add_action( 'wic_author_slide_saved', array( __CLASS__, 'portal_saved' ), 20, 1 );
		add_action( 'save_post', array( __CLASS__, 'admin_saved' ), 50, 2 );
		add_action( 'admin_init', array( __CLASS__, 'backfill' ) );
	}

	/** Same words, same audio: tags, entities, case, curly quotes and spacing do not matter. */
	public static function normalise( $script ) {
		$t = html_entity_decode( wp_strip_all_tags( (string) $script ), ENT_QUOTES, 'UTF-8' );
		$t = str_replace( array( "\u{2018}", "\u{2019}", "\u{201C}", "\u{201D}", "\u{2013}", "\u{2014}" ), array( "'", "'", '"', '"', '-', '-' ), $t );
		$t = preg_replace( '/\s+/u', ' ', $t );
		$t = trim( $t );
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( $t, 'UTF-8' ) : strtolower( $t );
	}

	public static function hash( $script ) {
		$n = self::normalise( $script );
		return '' === $n ? '' : sha1( $n );
	}

	/** Language of a slide's main script. Translation modules may answer for other fields. */
	public static function lang( $slide_id ) {
		return (string) apply_filters( 'wic_narration_lang', 'en', $slide_id );
	}

	private static function ready() {
		static $ready = null;
		if ( null === $ready ) {
			global $wpdb;
			$t     = wic_table( 'narration_audio' );
			$ready = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $t ) ) === $t;
		}
		return $ready;
	}

	/** Existing audio for a script, recorded audio first. */
	public static function find( $hash, $lang, $voice = null ) {
		global $wpdb;
		if ( ! $hash || ! self::ready() ) {
			return null;
		}
		if ( null === $voice ) {
			return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . wic_table( 'narration_audio' ) . " WHERE script_hash = %s AND lang = %s ORDER BY voice = '' DESC, id ASC LIMIT 1", $hash, $lang ) );
		}
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . wic_table( 'narration_audio' ) . ' WHERE script_hash = %s AND lang = %s AND voice = %s ORDER BY id ASC LIMIT 1', $hash, $lang, $voice ) );
	}

	/** Remember audio for a script. The same file for the same script is stored once. */
	public static function remember( $hash, $lang, $voice, $url, $duration ) {
		global $wpdb;
		if ( ! $hash || ! $url || ! self::ready() ) {
			return 0;
		}
		$id = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . wic_table( 'narration_audio' ) . ' WHERE script_hash = %s AND lang = %s AND voice = %s AND audio_url = %s LIMIT 1', $hash, $lang, $voice, $url ) );
		if ( $id ) {
			if ( $duration ) {
				$wpdb->update( wic_table( 'narration_audio' ), array( 'duration' => (int) $duration ), array( 'id' => $id ) );
			}
			return $id;
		}
		$wpdb->insert(
			wic_table( 'narration_audio' ),
			array(
				'script_hash' => $hash,
				'lang'        => $lang,
				'voice'       => $voice,
				'audio_url'   => esc_url_raw( $url ),
				'duration'    => (int) $duration,
				'created'     => wic_now(),
			)
		);
		return (int) $wpdb->insert_id;
	}

	/**
	 * Bring one slide in line: remember its audio, or reuse audio recorded for the same
	 * script elsewhere. Returns 'stored', 'reused', 'generated' or ''.
	 */
	public static function sync_slide( $slide_id ) {
		$script = (string) get_post_meta( $slide_id, '_wic_script', true );
		$hash   = self::hash( $script );
		if ( ! $hash ) {
			delete_post_meta( $slide_id, self::HASH_META );
			return '';
		}
		update_post_meta( $slide_id, self::HASH_META, $hash );
		$lang = self::lang( $slide_id );
		$url  = (string) get_post_meta( $slide_id, '_wic_audio_url', true );
		$sec  = (int) get_post_meta( $slide_id, '_wic_seconds', true );
		$from = (int) get_post_meta( $slide_id, self::FROM_META, true );
		$old  = array_key_exists( (int) $slide_id, self::$before ) ? self::$before[ (int) $slide_id ] : null;
		if ( $url && $from ) {
			global $wpdb;
			$src = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . wic_table( 'narration_audio' ) . ' WHERE id = %d', $from ) );
			if ( $src && $src->audio_url === $url && $src->script_hash !== $hash ) {
				// The script changed, so the borrowed recording no longer says these words.
				update_post_meta( $slide_id, '_wic_audio_url', '' );
				delete_post_meta( $slide_id, self::FROM_META );
				$url  = '';
				$from = 0;
				$old  = null;
			} elseif ( ! $src || $src->audio_url !== $url ) {
				delete_post_meta( $slide_id, self::FROM_META ); // A new file was put in its place.
				$from = 0;
			}
		}
		if ( $url ) {
			if ( ! $from ) {
				self::remember( $hash, $lang, self::RECORDED, $url, $sec );
			}
			return 'stored';
		}
		delete_post_meta( $slide_id, self::FROM_META );
		if ( $old ) {
			// The author removed the audio on purpose: do not put shared audio straight back,
			// and forget the recording once no slide uses that file any more.
			self::forget_unused( $old );
			return '';
		}
		$row = self::find( $hash, $lang );
		if ( ! $row && (int) wic_setting( 'decision_generated_narration' ) ) {
			$voice = (string) apply_filters( 'wic_narration_voice', 'default', $slide_id );
			$gen   = apply_filters( 'wic_narration_generate', null, $script, $lang, $voice, $slide_id );
			if ( is_array( $gen ) && ! empty( $gen['url'] ) ) {
				$id  = self::remember( $hash, $lang, $voice, $gen['url'], isset( $gen['duration'] ) ? (int) $gen['duration'] : 0 );
				$row = self::find( $hash, $lang, $voice );
				if ( $row ) {
					self::apply( $slide_id, $row );
					wic_audit( 'narration_generated', 'slide', $slide_id, array( 'audio' => $id ) );
					return 'generated';
				}
			}
		}
		if ( ! $row ) {
			delete_post_meta( $slide_id, self::FROM_META );
			return '';
		}
		self::apply( $slide_id, $row );
		wic_audit( 'narration_reused', 'slide', $slide_id, array( 'audio' => (int) $row->id ) );
		return 'reused';
	}

	private static function apply( $slide_id, $row ) {
		update_post_meta( $slide_id, '_wic_audio_url', esc_url_raw( $row->audio_url ) );
		if ( $row->duration && ! (int) get_post_meta( $slide_id, '_wic_seconds', true ) ) {
			update_post_meta( $slide_id, '_wic_seconds', (string) (int) $row->duration );
		}
		update_post_meta( $slide_id, self::FROM_META, (int) $row->id );
	}

	public static function remember_before( $post_id ) {
		if ( 'wic_slide' === get_post_type( $post_id ) ) {
			self::$before[ (int) $post_id ] = (string) get_post_meta( $post_id, '_wic_audio_url', true );
		}
	}

	/** Drop stored recordings of a file that no slide uses any more. */
	private static function forget_unused( $url ) {
		global $wpdb;
		if ( ! $url || ! self::ready() ) {
			return;
		}
		$used = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} m JOIN {$wpdb->posts} p ON p.ID = m.post_id WHERE m.meta_key = '_wic_audio_url' AND m.meta_value = %s AND p.post_status NOT IN ('trash','auto-draft')", $url ) );
		if ( ! $used ) {
			$wpdb->delete( wic_table( 'narration_audio' ), array( 'audio_url' => $url ) );
		}
	}

	public static function portal_saved( $slide_id ) {
		self::sync_slide( $slide_id );
	}

	/** WP-admin saves: after ACF (save_post priority 10) has written the fields. */
	public static function admin_saved( $post_id, $post ) {
		if ( ! $post || 'wic_slide' !== $post->post_type || wp_is_post_revision( $post_id ) || ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) ) {
			return;
		}
		if ( ! did_action( 'load-post.php' ) && ! did_action( 'load-post-new.php' ) && ! ( isset( $_POST['action'] ) && 'editpost' === $_POST['action'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification -- only decides whether to react.
			return;
		}
		self::sync_slide( $post_id );
	}

	/** Once: record the audio that existed before this table did, and hash every script. */
	public static function backfill() {
		if ( get_option( 'wic_narration_backfilled' ) || ! self::ready() || ! current_user_can( 'wic_manage_content' ) ) {
			return;
		}
		update_option( 'wic_narration_backfilled', 1, false );
		$ids = get_posts(
			array(
				'post_type'        => 'wic_slide',
				'post_status'      => array( 'publish', 'draft', 'pending' ),
				'posts_per_page'   => 2000,
				'fields'           => 'ids',
				'suppress_filters' => true,
				'meta_query'       => array(
					array(
						'key'     => '_wic_script',
						'value'   => '',
						'compare' => '!=',
					),
				),
			)
		);
		foreach ( $ids as $id ) {
			$hash = self::hash( get_post_meta( $id, '_wic_script', true ) );
			if ( ! $hash ) {
				continue;
			}
			update_post_meta( $id, self::HASH_META, $hash );
			$url = (string) get_post_meta( $id, '_wic_audio_url', true );
			if ( $url ) {
				self::remember( $hash, self::lang( $id ), self::RECORDED, $url, (int) get_post_meta( $id, '_wic_seconds', true ) );
			}
		}
	}

	/** How many agencies use a slide's narration: every slide with the same script and audio. */
	public static function usage( $slide_id ) {
		global $wpdb;
		$hash = (string) get_post_meta( $slide_id, self::HASH_META, true );
		$url  = (string) get_post_meta( $slide_id, '_wic_audio_url', true );
		if ( $url && ! $hash ) {
			self::sync_slide( $slide_id ); // Saved by a route that did not hash it (an import, a copy).
			$hash = (string) get_post_meta( $slide_id, self::HASH_META, true );
		}
		if ( $hash && $url && ! self::find( $hash, self::lang( $slide_id ) ) && ! get_post_meta( $slide_id, self::FROM_META, true ) ) {
			self::remember( $hash, self::lang( $slide_id ), self::RECORDED, $url, (int) get_post_meta( $slide_id, '_wic_seconds', true ) );
		}
		if ( ! $hash || ! $url || ! self::find( $hash, self::lang( $slide_id ) ) ) {
			return null;
		}
		$slides   = $wpdb->get_col( $wpdb->prepare( "SELECT p.ID FROM {$wpdb->posts} p JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = %s WHERE m.meta_value = %s AND p.post_type = 'wic_slide' AND p.post_status NOT IN ('trash','auto-draft')", self::HASH_META, $hash ) );
		$agencies = array();
		foreach ( $slides as $sid ) {
			if ( (string) get_post_meta( $sid, '_wic_audio_url', true ) === '' ) {
				continue;
			}
			$course = WIC_Agencies::course_of( $sid );
			if ( $course ) {
				$agencies[ WIC_Agencies::course_agency( $course ) ] = true;
			}
		}
		return array(
			'agencies' => count( $agencies ),
			'slides'   => count( $slides ),
			'reused'   => (bool) get_post_meta( $slide_id, self::FROM_META, true ),
		);
	}

	/** The line shown in the slide editor. */
	public static function editor_note( $slide_id ) {
		$u = self::usage( $slide_id );
		if ( ! $u ) {
			$hash = (string) get_post_meta( $slide_id, self::HASH_META, true );
			echo '<p class="wic-help">' . esc_html( $hash ? __( 'No recording exists yet for this exact script. Once one is added here or in any agency, every slide with the same script reuses it.', 'wic-tp' ) : __( 'Write the script first: audio is matched to the script, so the same words are only ever recorded once.', 'wic-tp' ) ) . '</p>';
			return;
		}
		echo '<p class="wic-narration-shared"><span class="wic-badge wic-badge--complete">' . esc_html( sprintf( _n( 'Shared narration (used by %d agency)', 'Shared narration (used by %d agencies)', $u['agencies'], 'wic-tp' ), $u['agencies'] ) ) . '</span> ';
		echo esc_html( $u['reused'] ? __( 'This slide reuses audio recorded for the same script elsewhere. Change the script and it will need its own recording.', 'wic-tp' ) : sprintf( _n( 'This script\'s audio is stored once and used on %d slide.', 'This script\'s audio is stored once and used on %d slides.', $u['slides'], 'wic-tp' ), $u['slides'] ) ) . '</p>';
	}
}

add_action( 'wic_init', array( 'WIC_Narration', 'init' ) );
