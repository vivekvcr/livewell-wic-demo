<?php
/**
 * Course content in more than one language, narration recorded in-house or generated,
 * and video with captions and a second audio track (#55–#62, #127, #148).
 *
 * Language is a field on the slide, not a copy of the course: slide meta `_wic_i18n` holds
 * { lang: { title, html, script, audio, vtt, alt_audio, question, needs_review, reviewed_at } }.
 * The default language is the slide itself. When the default wording changes, every
 * translation is flagged needs_review, so a stale Spanish slide is visible, not silent.
 *
 * The check runs on EVERY save of a slide — WP-admin, the portal editor
 * (`wic_author_slide_saved`), or any code calling wp_update_post — because it compares a
 * stored snapshot of the source wording (`_wic_src_text`) with the slide as it is now.
 * The snapshot taken when a translation was flagged is kept on the translation (`src_old`)
 * so the reviewer sees exactly what changed.
 *
 * Captions (#33) carry a per-language review state in `_wic_caption_review`: a track is
 * a draft until a person marks it human-checked, and editing the track sends it back to
 * draft. A course can only be marked caption-ready when every track in it is checked.
 */

defined( 'ABSPATH' ) || exit;

add_filter(
	'wic_agency_defaults',
	function ( $d ) {
		$d['content_languages']            = 'en:English';
		$d['pronunciations']               = '';
		$d['decision_generated_narration'] = 0;
		return $d;
	}
);

add_filter(
	'wic_agency_fields',
	function ( $f ) {
		$f['content_languages']            = array( __( 'Course languages', 'wic-tp' ), 'text', __( 'Comma-separated code:name pairs, default language first, e.g. "en:English, es:Español". Each slide can then carry a translation per language.', 'wic-tp' ) );
		$f['pronunciations']               = array( __( 'Pronunciation list', 'wic-tp' ), 'textarea', __( 'One per line: term = how to say it, e.g. "WIC = wick". Applied to generated narration.', 'wic-tp' ) );
		$f['decision_generated_narration'] = array( __( 'Generated narration', 'wic-tp' ), 'checkbox', __( 'Decision first (#61): whether generated narration is acceptable for official state training is unanswered (asked 3 September). While off, only recorded audio plays. When on, slides with a script but no recording offer a clearly labelled generated voice in the learner\'s browser.', 'wic-tp' ) );
		return $f;
	}
);

add_filter(
	'wic_slide_layouts',
	function ( $layouts ) {
		if ( ! in_array( 'video', $layouts, true ) ) {
			$layouts[] = 'video';
		}
		return $layouts;
	}
);

class WIC_I18n {

	public static function init() {
		// Stale-translation check on every save, whatever screen it came from (no nonce needed: it only reads the slide).
		add_action( 'save_post_wic_slide', array( __CLASS__, 'on_slide_saved' ), 99, 2 );
		add_action( 'wic_author_slide_saved', array( __CLASS__, 'on_author_slide_saved' ), 10, 1 );
		add_action( 'init', array( __CLASS__, 'backfill_baseline' ), 99 );
		add_filter( 'wic_portal_views', array( __CLASS__, 'views' ) );
		add_filter( 'wic_portal_icon', array( __CLASS__, 'icon' ), 10, 2 );
		add_filter( 'wic_flash_messages', array( __CLASS__, 'messages' ) );
		add_action( 'admin_post_wic_i18n_reviewed', array( __CLASS__, 'handle_reviewed' ) );
		add_action( 'admin_post_wic_caption_check', array( __CLASS__, 'handle_caption_check' ) );
		add_action( 'admin_post_wic_caption_ready', array( __CLASS__, 'handle_caption_ready' ) );
		add_filter( 'manage_wic_slide_posts_columns', array( __CLASS__, 'columns' ), 20 );
		add_action( 'manage_wic_slide_posts_custom_column', array( __CLASS__, 'column_value' ), 10, 2 );
		add_filter( 'wic_player_slide', array( __CLASS__, 'player_slide' ), 20, 4 );
		add_filter( 'wic_player_data', array( __CLASS__, 'player_data' ), 20, 3 );
		add_filter( 'wic_question_for_learner', array( __CLASS__, 'question_for_learner' ), 10, 3 );
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
		add_action( 'wp_ajax_wic_upload_voice', array( __CLASS__, 'upload_voice' ) );
		add_action( 'admin_footer-post.php', array( __CLASS__, 'admin_script' ) );
		add_action( 'admin_footer-post-new.php', array( __CLASS__, 'admin_script' ) );
	}

	/* ------------------------------------------------------------ languages */

	/** code => label, default first. */
	public static function languages() {
		$out = array();
		foreach ( explode( ',', (string) wic_setting( 'content_languages' ) ) as $pair ) {
			$parts = array_map( 'trim', explode( ':', $pair, 2 ) );
			$code  = sanitize_key( $parts[0] );
			if ( $code ) {
				$out[ $code ] = isset( $parts[1] ) && '' !== $parts[1] ? $parts[1] : strtoupper( $code );
			}
		}
		return $out ? $out : array( 'en' => 'English' );
	}

	public static function default_lang() {
		$langs = self::languages();
		return (string) key( $langs );
	}

	public static function user_lang( $user_id ) {
		$lang  = (string) get_user_meta( $user_id, 'wic_content_lang', true );
		$langs = self::languages();
		return isset( $langs[ $lang ] ) ? $lang : self::default_lang();
	}

	public static function get( $slide_id ) {
		$v = json_decode( (string) get_post_meta( $slide_id, '_wic_i18n', true ), true );
		return is_array( $v ) ? $v : array();
	}

	/** lang => date flagged, for every translation that is out of date with the default wording. */
	public static function needs_review( $slide_id ) {
		$out = array();
		foreach ( self::get( $slide_id ) as $lang => $t ) {
			if ( ! empty( $t['needs_review'] ) ) {
				$out[ $lang ] = $t['needs_review'];
			}
		}
		return $out;
	}

	private static function has_content( $t ) {
		foreach ( array( 'title', 'html', 'script', 'audio', 'vtt', 'question' ) as $k ) {
			if ( ! empty( $t[ $k ] ) ) {
				return true;
			}
		}
		return false;
	}

	public static function pronunciations() {
		$out = array();
		foreach ( preg_split( '/\r\n|\r|\n/', (string) wic_setting( 'pronunciations' ) ) as $line ) {
			$parts = array_map( 'trim', explode( '=', $line, 2 ) );
			if ( 2 === count( $parts ) && '' !== $parts[0] && '' !== $parts[1] ) {
				$out[] = array( $parts[0], $parts[1] );
			}
		}
		return $out;
	}

	/** Captions as a data URL, so they work offline and need no authenticated request. */
	public static function vtt_url( $vtt ) {
		$vtt = trim( (string) $vtt );
		if ( '' === $vtt ) {
			return '';
		}
		if ( 0 !== strpos( $vtt, 'WEBVTT' ) ) {
			$vtt = "WEBVTT\n\n" . $vtt;
		}
		return 'data:text/vtt;charset=utf-8;base64,' . base64_encode( $vtt );
	}

	/* ---------------------------------------------------- saving (ACF screen) */

	/**
	 * Posted translations (lang => title, html, script, audio, vtt, alt_audio, question, reviewed)
	 * merged onto what the slide already has. Used by the ACF edit screen (acf-slide.php).
	 *
	 * @return array array( new _wic_i18n array, languages marked reviewed in this save )
	 */
	public static function merge_translations( $post_id, $in ) {
		$old     = self::get( $post_id );
		$langs   = self::languages();
		$default = self::default_lang();
		$new     = $old;
		foreach ( $in as $code => $t ) {
			$code = sanitize_key( $code );
			if ( ! isset( $langs[ $code ] ) || $code === $default || ! is_array( $t ) ) {
				continue;
			}
			$q = isset( $t['question'] ) ? trim( (string) $t['question'] ) : '';
			if ( '' !== $q && null === json_decode( $q, true ) ) {
				set_transient( 'wic_notice_' . get_current_user_id(), sprintf( __( 'The %s question wording is not valid JSON and was not saved.', 'wic-tp' ), $langs[ $code ] ), 60 );
				$q = isset( $old[ $code ]['question'] ) ? $old[ $code ]['question'] : '';
			}
			$entry = array_merge(
				isset( $old[ $code ] ) && is_array( $old[ $code ] ) ? $old[ $code ] : array(),
				array(
				'title'        => sanitize_text_field( isset( $t['title'] ) ? $t['title'] : '' ),
				'html'         => wp_kses_post( isset( $t['html'] ) ? $t['html'] : '' ),
				'script'       => sanitize_textarea_field( isset( $t['script'] ) ? $t['script'] : '' ),
				'audio'        => esc_url_raw( isset( $t['audio'] ) ? $t['audio'] : '' ),
				'vtt'          => sanitize_textarea_field( isset( $t['vtt'] ) ? $t['vtt'] : '' ),
				'alt_audio'    => esc_url_raw( isset( $t['alt_audio'] ) ? $t['alt_audio'] : '' ),
				'question'     => $q,
				'needs_review' => isset( $old[ $code ]['needs_review'] ) ? $old[ $code ]['needs_review'] : '',
				'reviewed_at'  => isset( $old[ $code ]['reviewed_at'] ) ? $old[ $code ]['reviewed_at'] : '',
				)
			);
			if ( ! empty( $t['reviewed'] ) ) {
				$entry['needs_review'] = '';
				$entry['reviewed_at']  = wic_now();
				$entry['reviewed_by']  = get_current_user_id();
				unset( $entry['src_old'] );
				wic_audit( 'translation_reviewed', 'slide', $post_id, array( 'lang' => $code ) );
			}
			$new[ $code ] = $entry;
		}

		$just_reviewed = array();
		foreach ( $in as $code => $t ) {
			if ( is_array( $t ) && ! empty( $t['reviewed'] ) ) {
				$just_reviewed[] = sanitize_key( $code );
			}
		}
		return array( $new, $just_reviewed );
	}

	/* ------------------------------------------- stale translations (#13) */

	/** The default-language wording a translation is made from. */
	public static function source_text( $post_id ) {
		$post = get_post( $post_id );
		if ( ! $post ) {
			return array( 'title' => '', 'content' => '', 'script' => '' );
		}
		return array(
			'title'   => (string) $post->post_title,
			'content' => (string) $post->post_content,
			'script'  => (string) get_post_meta( $post_id, '_wic_script', true ),
		);
	}

	/** Same formula as the original `_wic_src_hash`, so hashes stored before this change still compare. */
	private static function hash_of( $src ) {
		return md5( $src['title'] . "\n" . $src['content'] . "\n" . $src['script'] );
	}

	/**
	 * Compare the slide's wording with the last snapshot; if it changed, flag every translation
	 * that has content. A translation already flagged keeps its first snapshot, so the reviewer
	 * sees everything that changed since they last checked, not just the latest edit.
	 *
	 * @param int      $post_id Slide.
	 * @param string[] $skip    Languages just marked reviewed in this same save.
	 * @return string[] Languages newly flagged.
	 */
	public static function sync_source( $post_id, $skip = array() ) {
		if ( 'wic_slide' !== get_post_type( $post_id ) ) {
			return array();
		}
		$cur  = self::source_text( $post_id );
		$hash = self::hash_of( $cur );
		$snap = json_decode( (string) get_post_meta( $post_id, '_wic_src_text', true ), true );
		$snap = is_array( $snap ) && isset( $snap['title'], $snap['content'], $snap['script'] ) ? $snap : null;
		$base = $snap ? self::hash_of( $snap ) : (string) get_post_meta( $post_id, '_wic_src_hash', true );
		$done = array();
		if ( $base && $base !== $hash ) {
			$data    = self::get( $post_id );
			$default = self::default_lang();
			foreach ( $data as $code => $t ) {
				if ( $code === $default || ! is_array( $t ) || ! self::has_content( $t ) || in_array( $code, (array) $skip, true ) ) {
					continue;
				}
				if ( empty( $t['needs_review'] ) ) {
					$data[ $code ]['needs_review'] = wic_now();
					$data[ $code ]['src_old']      = $snap; // null when only an old hash was on record.
					$done[]                        = $code;
				}
			}
			if ( $done ) {
				update_post_meta( $post_id, '_wic_i18n', wp_slash( wp_json_encode( $data ) ) );
				wic_audit( 'translation_flagged', 'slide', $post_id, array( 'langs' => $done ) );
			}
		}
		update_post_meta( $post_id, '_wic_src_hash', $hash );
		update_post_meta( $post_id, '_wic_src_text', wp_slash( wp_json_encode( $cur ) ) );
		return $done;
	}

	public static function on_slide_saved( $post_id, $post ) {
		if ( ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || wp_is_post_revision( $post_id ) || 'auto-draft' === $post->post_status ) {
			return;
		}
		self::sync_source( $post_id );
	}

	/** The portal editor writes the narration script after wp_update_post(), so check again once it has. */
	public static function on_author_slide_saved( $slide_id ) {
		self::sync_source( (int) $slide_id );
	}

	/**
	 * Once: give every slide a snapshot to compare against, so the first portal edit of a slide
	 * that was translated before this check existed is still caught.
	 */
	public static function backfill_baseline() {
		if ( get_option( 'wic_i18n_src_baseline' ) ) {
			return;
		}
		update_option( 'wic_i18n_src_baseline', 1, false );
		$ids = get_posts(
			array(
				'post_type'      => 'wic_slide',
				'post_status'    => 'any',
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'meta_query'     => array(
					array(
						'key'     => '_wic_src_text',
						'compare' => 'NOT EXISTS',
					),
				),
			)
		);
		foreach ( $ids as $id ) {
			self::sync_source( $id );
		}
	}

	/** Mark one translation reviewed against the current wording. */
	public static function mark_reviewed( $slide_id, $lang ) {
		$data = self::get( $slide_id );
		if ( ! isset( $data[ $lang ] ) ) {
			return false;
		}
		$data[ $lang ]['needs_review'] = '';
		$data[ $lang ]['reviewed_at']  = wic_now();
		$data[ $lang ]['reviewed_by']  = get_current_user_id();
		unset( $data[ $lang ]['src_old'] );
		update_post_meta( $slide_id, '_wic_i18n', wp_slash( wp_json_encode( $data ) ) );
		wic_audit( 'translation_reviewed', 'slide', $slide_id, array( 'lang' => $lang ) );
		return true;
	}

	/* ------------------------------------------------- caption review (#33) */

	/** lang => WebVTT text, for every caption track this slide has. */
	public static function caption_tracks( $slide_id ) {
		$out   = array();
		$langs = self::languages();
		$def   = self::default_lang();
		$vtt   = trim( (string) get_post_meta( $slide_id, '_wic_vtt', true ) );
		if ( '' !== $vtt ) {
			$out[ $def ] = $vtt;
		}
		foreach ( self::get( $slide_id ) as $code => $t ) {
			if ( isset( $langs[ $code ] ) && $code !== $def && ! empty( $t['vtt'] ) && '' !== trim( (string) $t['vtt'] ) ) {
				$out[ $code ] = trim( (string) $t['vtt'] );
			}
		}
		return $out;
	}

	private static function caption_reviews( $slide_id ) {
		$v = json_decode( (string) get_post_meta( $slide_id, '_wic_caption_review', true ), true );
		return is_array( $v ) ? $v : array();
	}

	/**
	 * array( state => none|draft|checked, by => user id, at => datetime ). A check only counts
	 * for the exact text that was checked: any edit (or a fresh draft from the script) is a draft again.
	 */
	public static function caption_state( $slide_id, $lang ) {
		$tracks = self::caption_tracks( $slide_id );
		if ( ! isset( $tracks[ $lang ] ) ) {
			return array( 'state' => 'none', 'by' => 0, 'at' => '' );
		}
		$r = self::caption_reviews( $slide_id );
		if ( isset( $r[ $lang ]['hash'] ) && md5( $tracks[ $lang ] ) === $r[ $lang ]['hash'] && 'checked' === $r[ $lang ]['state'] ) {
			return array( 'state' => 'checked', 'by' => (int) $r[ $lang ]['by'], 'at' => (string) $r[ $lang ]['at'] );
		}
		return array( 'state' => 'draft', 'by' => 0, 'at' => '' );
	}

	public static function caption_state_text( $slide_id, $lang ) {
		$st = self::caption_state( $slide_id, $lang );
		if ( 'none' === $st['state'] ) {
			return __( 'Caption review: no captions yet.', 'wic-tp' );
		}
		if ( 'draft' === $st['state'] ) {
			return __( 'Caption review: draft — needs a human check (Translations report in the portal).', 'wic-tp' );
		}
		$u = get_userdata( $st['by'] );
		return sprintf( __( 'Caption review: human-checked by %1$s on %2$s.', 'wic-tp' ), $u ? $u->display_name : '—', wic_format_date( $st['at'] ) );
	}

	public static function set_caption_state( $slide_id, $lang, $checked ) {
		$tracks = self::caption_tracks( $slide_id );
		if ( ! isset( $tracks[ $lang ] ) ) {
			return false;
		}
		$r          = self::caption_reviews( $slide_id );
		$r[ $lang ] = array(
			'state' => $checked ? 'checked' : 'draft',
			'by'    => get_current_user_id(),
			'at'    => wic_now(),
			'hash'  => md5( $tracks[ $lang ] ),
		);
		update_post_meta( $slide_id, '_wic_caption_review', wp_slash( wp_json_encode( $r ) ) );
		wic_audit( $checked ? 'caption_checked' : 'caption_draft', 'slide', $slide_id, array( 'lang' => $lang ) );
		return true;
	}

	/** slide_id => array( lang => state ) for every caption track in a course. */
	public static function course_caption_tracks( $course_id ) {
		$out = array();
		foreach ( array_keys( WIC_Content::flat_slides( $course_id ) ) as $sid ) {
			foreach ( array_keys( self::caption_tracks( $sid ) ) as $lang ) {
				$out[ $sid ][ $lang ] = self::caption_state( $sid, $lang );
			}
		}
		return $out;
	}

	/** Count of caption tracks in a course still in draft. */
	public static function course_caption_drafts( $course_id ) {
		$n = 0;
		foreach ( self::course_caption_tracks( $course_id ) as $langs ) {
			foreach ( $langs as $st ) {
				$n += 'checked' === $st['state'] ? 0 : 1;
			}
		}
		return $n;
	}

	/** Caption-ready holds only while every track is still the checked version. */
	public static function course_caption_ready( $course_id ) {
		return (bool) get_post_meta( $course_id, '_wic_caption_ready', true ) && self::course_caption_tracks( $course_id ) && 0 === self::course_caption_drafts( $course_id );
	}

	/* ------------------------------------------------ translations report */

	public static function can_review( $uid ) {
		return user_can( $uid, 'wic_translate' ) || user_can( $uid, 'wic_manage_content' );
	}

	/** Every flagged translation: array of array( slide, course, lang, entry ). */
	public static function flagged() {
		$out   = array();
		$langs = self::languages();
		$ids   = get_posts(
			array(
				'post_type'      => 'wic_slide',
				'post_status'    => array( 'publish', 'draft', 'pending' ),
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'meta_query'     => array(
					array(
						'key'     => '_wic_i18n',
						'value'   => '"needs_review":"2',
						'compare' => 'LIKE',
					),
				),
			)
		);
		foreach ( $ids as $sid ) {
			foreach ( self::needs_review( $sid ) as $lang => $at ) {
				if ( isset( $langs[ $lang ] ) ) {
					$data  = self::get( $sid );
					$out[] = array(
						'slide'  => (int) $sid,
						'course' => class_exists( 'WIC_Agencies' ) ? WIC_Agencies::course_of( $sid ) : 0,
						'lang'   => $lang,
						'at'     => $at,
						'old'    => isset( $data[ $lang ]['src_old'] ) && is_array( $data[ $lang ]['src_old'] ) ? $data[ $lang ]['src_old'] : null,
					);
				}
			}
		}
		usort(
			$out,
			function ( $a, $b ) {
				return strcmp( $a['at'], $b['at'] );
			}
		);
		return $out;
	}

	/** Word-level difference as HTML: removed words struck through, added words marked. */
	public static function diff_html( $old, $new ) {
		$a = preg_split( '/\s+/u', trim( wp_strip_all_tags( (string) $old ) ), -1, PREG_SPLIT_NO_EMPTY );
		$b = preg_split( '/\s+/u', trim( wp_strip_all_tags( (string) $new ) ), -1, PREG_SPLIT_NO_EMPTY );
		if ( count( $a ) * count( $b ) > 250000 ) {
			return '<del>' . esc_html( implode( ' ', $a ) ) . '</del> <ins>' . esc_html( implode( ' ', $b ) ) . '</ins>';
		}
		$n = count( $a );
		$m = count( $b );
		$l = array_fill( 0, $n + 1, array_fill( 0, $m + 1, 0 ) );
		for ( $i = $n - 1; $i >= 0; $i-- ) {
			for ( $j = $m - 1; $j >= 0; $j-- ) {
				$l[ $i ][ $j ] = $a[ $i ] === $b[ $j ] ? $l[ $i + 1 ][ $j + 1 ] + 1 : max( $l[ $i + 1 ][ $j ], $l[ $i ][ $j + 1 ] );
			}
		}
		$out = array();
		$i   = 0;
		$j   = 0;
		while ( $i < $n || $j < $m ) {
			if ( $i < $n && $j < $m && $a[ $i ] === $b[ $j ] ) {
				$out[] = esc_html( $a[ $i ] );
				++$i;
				++$j;
			} elseif ( $j < $m && ( $i >= $n || $l[ $i ][ $j + 1 ] >= $l[ $i + 1 ][ $j ] ) ) {
				$out[] = '<ins>' . esc_html( $b[ $j ] ) . '</ins>';
				++$j;
			} else {
				$out[] = '<del>' . esc_html( $a[ $i ] ) . '</del>';
				++$i;
			}
		}
		return implode( ' ', $out );
	}

	public static function views( $views ) {
		$views['translation_review'] = array(
			'label'    => __( 'Translations needing review', 'wic-tp' ),
			'group'    => 'author',
			'cap'      => array( __CLASS__, 'can_review' ),
			'callback' => array( __CLASS__, 'view_review' ),
			'order'    => 70,
			'badge'    => function () {
				return count( self::flagged() );
			},
		);
		return $views;
	}

	public static function icon( $icon, $key ) {
		return 'translation_review' === $key ? 'list' : $icon;
	}

	public static function messages( $m ) {
		$m['i18n_reviewed']       = __( 'Marked reviewed. The translation is up to date with the current wording.', 'wic-tp' );
		$m['caption_checked']     = __( 'Caption track marked human-checked.', 'wic-tp' );
		$m['caption_draft']       = __( 'Caption track set back to draft.', 'wic-tp' );
		$m['caption_ready']       = __( 'Course marked caption-ready.', 'wic-tp' );
		$m['err_caption_pending'] = __( 'Not caption-ready yet: every caption track in the course must be human-checked first.', 'wic-tp' );
		$m['err_caption_none']    = __( 'This course has no caption tracks to check.', 'wic-tp' );
		return $m;
	}

	private static function slide_links( $sid ) {
		$html = '<a href="' . esc_url( wic_portal_url( 'author_slide', array( 'slide' => $sid ) ) ) . '">' . esc_html( get_the_title( $sid ) ) . '</a>';
		if ( current_user_can( 'edit_post', $sid ) ) {
			$html .= ' · <a href="' . esc_url( get_edit_post_link( $sid ) ) . '">' . esc_html__( 'Translation fields', 'wic-tp' ) . '</a>';
		}
		return $html;
	}

	public static function view_review( $uid ) {
		$langs   = self::languages();
		$flagged = self::flagged();
		$parts   = array(
			'title'   => __( 'Title', 'wic-tp' ),
			'content' => __( 'Slide text', 'wic-tp' ),
			'script'  => __( 'Narration script', 'wic-tp' ),
		);
		?>
		<h2 class="wic-h"><?php esc_html_e( 'Translations needing review', 'wic-tp' ); ?></h2>
		<p class="wic-help"><?php printf( esc_html__( 'When the %s wording of a slide changes — in WP-admin or the portal editor — every translation of it is flagged here until someone checks it. Learners still see the translation meanwhile.', 'wic-tp' ), esc_html( $langs[ self::default_lang() ] ) ); ?></p>
		<?php if ( 1 === count( $langs ) ) : ?>
			<div class="wic-notice wic-notice--warn"><?php esc_html_e( 'Only one course language is set up, so there is nothing to translate yet.', 'wic-tp' ); ?></div>
		<?php endif; ?>
		<?php if ( ! $flagged ) : ?>
			<div class="wic-empty"><p><?php esc_html_e( 'Every translation is up to date.', 'wic-tp' ); ?></p></div>
		<?php else : ?>
			<div class="wic-table-wrap"><table class="wic-table wic-i18n-review">
				<thead><tr>
					<th scope="col"><?php esc_html_e( 'Course › slide', 'wic-tp' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Language', 'wic-tp' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Flagged', 'wic-tp' ); ?></th>
					<th scope="col"><?php esc_html_e( 'What changed', 'wic-tp' ); ?></th>
					<th scope="col"><span class="screen-reader-text"><?php esc_html_e( 'Action', 'wic-tp' ); ?></span></th>
				</tr></thead>
				<tbody>
				<?php foreach ( $flagged as $f ) : ?>
					<?php $now = self::source_text( $f['slide'] ); ?>
					<tr>
						<td><?php echo esc_html( $f['course'] ? get_the_title( $f['course'] ) : __( '(no course)', 'wic-tp' ) ); ?> › <?php echo self::slide_links( $f['slide'] ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in slide_links(). ?></td>
						<td><?php echo esc_html( $langs[ $f['lang'] ] ); ?></td>
						<td><?php echo esc_html( wic_format_date( $f['at'] ) ); ?></td>
						<td>
							<?php if ( ! $f['old'] ) : ?>
								<p class="wic-help"><?php esc_html_e( 'The wording changed before the earlier version was recorded. Compare the translation with the current text:', 'wic-tp' ); ?></p>
								<?php foreach ( $parts as $k => $label ) : ?>
									<?php if ( '' !== trim( $now[ $k ] ) ) : ?>
										<p><strong><?php echo esc_html( $label ); ?>:</strong> <?php echo esc_html( wp_trim_words( wp_strip_all_tags( $now[ $k ] ), 60 ) ); ?></p>
									<?php endif; ?>
								<?php endforeach; ?>
							<?php else : ?>
								<?php foreach ( $parts as $k => $label ) : ?>
									<?php
									if ( (string) $f['old'][ $k ] === (string) $now[ $k ] ) {
										continue;
									}
									?>
									<details class="wic-more" open>
										<summary><?php echo esc_html( $label ); ?></summary>
										<p class="wic-diff"><?php echo self::diff_html( $f['old'][ $k ], $now[ $k ] ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped word by word in diff_html(). ?></p>
										<p class="wic-meta"><strong><?php esc_html_e( 'Before:', 'wic-tp' ); ?></strong> <?php echo esc_html( wp_strip_all_tags( $f['old'][ $k ] ) ); ?></p>
										<p class="wic-meta"><strong><?php esc_html_e( 'Now:', 'wic-tp' ); ?></strong> <?php echo esc_html( wp_strip_all_tags( $now[ $k ] ) ); ?></p>
									</details>
								<?php endforeach; ?>
							<?php endif; ?>
						</td>
						<td>
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="wic-inline-form">
								<input type="hidden" name="action" value="wic_i18n_reviewed">
								<input type="hidden" name="slide" value="<?php echo (int) $f['slide']; ?>">
								<input type="hidden" name="lang" value="<?php echo esc_attr( $f['lang'] ); ?>">
								<?php wp_nonce_field( 'wic_i18n_rev_' . $f['slide'] . '_' . $f['lang'] ); ?>
								<button type="submit" class="wic-btn wic-btn--small wic-btn--primary"><?php esc_html_e( 'Mark reviewed', 'wic-tp' ); ?><span class="screen-reader-text"> <?php echo esc_html( get_the_title( $f['slide'] ) . ' — ' . $langs[ $f['lang'] ] ); ?></span></button>
							</form>
						</td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table></div>
		<?php endif; ?>

		<h2 class="wic-h" style="margin-top:2rem"><?php esc_html_e( 'Caption review', 'wic-tp' ); ?></h2>
		<p class="wic-help"><?php esc_html_e( 'Automatic or script-drafted captions do not meet the standard on their own. Each caption track, in each language, needs a person to check it against the video. Editing a checked track puts it back to draft.', 'wic-tp' ); ?></p>
		<?php
		$courses = get_posts(
			array(
				'post_type'      => 'wic_course',
				'post_status'    => array( 'publish', 'draft', 'pending' ),
				'posts_per_page' => -1,
				'orderby'        => 'title',
				'order'          => 'ASC',
			)
		);
		$any     = false;
		foreach ( $courses as $c ) :
			$tracks = self::course_caption_tracks( $c->ID );
			if ( ! $tracks ) {
				continue;
			}
			$any    = true;
			$drafts = self::course_caption_drafts( $c->ID );
			$was    = (bool) get_post_meta( $c->ID, '_wic_caption_ready', true );
			?>
			<section class="wic-panel wic-section">
				<h3 class="wic-h3"><?php echo esc_html( $c->post_title ); ?>
					<?php if ( self::course_caption_ready( $c->ID ) ) : ?>
						<span class="wic-badge wic-badge--complete"><?php esc_html_e( 'Caption-ready', 'wic-tp' ); ?></span>
					<?php elseif ( $was ) : ?>
						<span class="wic-badge wic-badge--overdue"><?php esc_html_e( 'Caption-ready lapsed: a track changed', 'wic-tp' ); ?></span>
					<?php else : ?>
						<span class="wic-badge wic-badge--pending"><?php echo esc_html( sprintf( _n( '%d track to check', '%d tracks to check', $drafts, 'wic-tp' ), $drafts ) ); ?></span>
					<?php endif; ?>
				</h3>
				<div class="wic-table-wrap"><table class="wic-table">
					<thead><tr><th scope="col"><?php esc_html_e( 'Slide', 'wic-tp' ); ?></th><th scope="col"><?php esc_html_e( 'Language', 'wic-tp' ); ?></th><th scope="col"><?php esc_html_e( 'Status', 'wic-tp' ); ?></th><th scope="col"><span class="screen-reader-text"><?php esc_html_e( 'Action', 'wic-tp' ); ?></span></th></tr></thead>
					<tbody>
					<?php foreach ( $tracks as $sid => $by_lang ) : ?>
						<?php foreach ( $by_lang as $lang => $st ) : ?>
							<?php $who = $st['by'] ? get_userdata( $st['by'] ) : null; ?>
							<tr>
								<td><?php echo self::slide_links( $sid ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in slide_links(). ?></td>
								<td><?php echo esc_html( isset( $langs[ $lang ] ) ? $langs[ $lang ] : $lang ); ?></td>
								<td>
									<?php if ( 'checked' === $st['state'] ) : ?>
										<span class="wic-badge wic-badge--complete"><?php esc_html_e( 'Human-checked', 'wic-tp' ); ?></span>
										<span class="wic-meta"><?php echo esc_html( sprintf( __( '%1$s, %2$s', 'wic-tp' ), $who ? $who->display_name : '—', wic_format_date( $st['at'] ) ) ); ?></span>
									<?php else : ?>
										<span class="wic-badge wic-badge--pending"><?php esc_html_e( 'Draft', 'wic-tp' ); ?></span>
									<?php endif; ?>
								</td>
								<td>
									<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="wic-inline-form">
										<input type="hidden" name="action" value="wic_caption_check">
										<input type="hidden" name="slide" value="<?php echo (int) $sid; ?>">
										<input type="hidden" name="lang" value="<?php echo esc_attr( $lang ); ?>">
										<input type="hidden" name="state" value="<?php echo 'checked' === $st['state'] ? 'draft' : 'checked'; ?>">
										<?php wp_nonce_field( 'wic_caption_' . $sid . '_' . $lang ); ?>
										<button type="submit" class="wic-btn wic-btn--small<?php echo 'checked' === $st['state'] ? '' : ' wic-btn--primary'; ?>"><?php echo 'checked' === $st['state'] ? esc_html__( 'Back to draft', 'wic-tp' ) : esc_html__( 'Mark human-checked', 'wic-tp' ); ?><span class="screen-reader-text"> <?php echo esc_html( get_the_title( $sid ) . ' — ' . ( isset( $langs[ $lang ] ) ? $langs[ $lang ] : $lang ) ); ?></span></button>
									</form>
								</td>
							</tr>
						<?php endforeach; ?>
					<?php endforeach; ?>
					</tbody>
				</table></div>
				<?php if ( ! self::course_caption_ready( $c->ID ) ) : ?>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="wic-toolbar" style="margin-top:1rem">
						<input type="hidden" name="action" value="wic_caption_ready">
						<input type="hidden" name="course" value="<?php echo (int) $c->ID; ?>">
						<?php wp_nonce_field( 'wic_caption_ready_' . $c->ID ); ?>
						<button type="submit" class="wic-btn" <?php disabled( $drafts > 0 ); ?>><?php esc_html_e( 'Mark course caption-ready', 'wic-tp' ); ?></button>
						<?php if ( $drafts ) : ?><p class="wic-help"><?php esc_html_e( 'Available once every track above is human-checked.', 'wic-tp' ); ?></p><?php endif; ?>
					</form>
				<?php endif; ?>
			</section>
		<?php endforeach; ?>
		<?php if ( ! $any ) : ?>
			<div class="wic-empty"><p><?php esc_html_e( 'No slide has captions yet.', 'wic-tp' ); ?></p></div>
		<?php endif; ?>
		<?php
	}

	private static function deny() {
		wp_die( esc_html__( 'You do not have permission to do that.', 'wic-tp' ), '', array( 'response' => 403 ) );
	}

	public static function handle_reviewed() {
		$sid  = isset( $_POST['slide'] ) ? absint( $_POST['slide'] ) : 0;
		$lang = isset( $_POST['lang'] ) ? sanitize_key( $_POST['lang'] ) : '';
		check_admin_referer( 'wic_i18n_rev_' . $sid . '_' . $lang );
		if ( ! self::can_review( get_current_user_id() ) || 'wic_slide' !== get_post_type( $sid ) ) {
			self::deny();
		}
		self::mark_reviewed( $sid, $lang );
		WIC_Portal::back( 'translation_review', 'i18n_reviewed' );
	}

	public static function handle_caption_check() {
		$sid  = isset( $_POST['slide'] ) ? absint( $_POST['slide'] ) : 0;
		$lang = isset( $_POST['lang'] ) ? sanitize_key( $_POST['lang'] ) : '';
		check_admin_referer( 'wic_caption_' . $sid . '_' . $lang );
		if ( ! self::can_review( get_current_user_id() ) || 'wic_slide' !== get_post_type( $sid ) ) {
			self::deny();
		}
		$checked = isset( $_POST['state'] ) && 'checked' === $_POST['state'];
		self::set_caption_state( $sid, $lang, $checked );
		WIC_Portal::back( 'translation_review', $checked ? 'caption_checked' : 'caption_draft' );
	}

	/** Refused while any caption track in the course is still a draft. */
	public static function handle_caption_ready() {
		$cid = isset( $_POST['course'] ) ? absint( $_POST['course'] ) : 0;
		check_admin_referer( 'wic_caption_ready_' . $cid );
		if ( ! self::can_review( get_current_user_id() ) || 'wic_course' !== get_post_type( $cid ) ) {
			self::deny();
		}
		if ( ! self::course_caption_tracks( $cid ) ) {
			WIC_Portal::back( 'translation_review', 'err_caption_none' );
		}
		if ( self::course_caption_drafts( $cid ) > 0 ) {
			WIC_Portal::back( 'translation_review', 'err_caption_pending' );
		}
		update_post_meta( $cid, '_wic_caption_ready', wic_now() );
		update_post_meta( $cid, '_wic_caption_ready_by', get_current_user_id() );
		wic_audit( 'course_caption_ready', 'course', $cid );
		WIC_Portal::back( 'translation_review', 'caption_ready' );
	}

	public static function columns( $cols ) {
		if ( count( self::languages() ) > 1 ) {
			$cols['wic_i18n'] = __( 'Translations', 'wic-tp' );
		}
		return $cols;
	}

	public static function column_value( $column, $post_id ) {
		if ( 'wic_i18n' !== $column ) {
			return;
		}
		$langs = self::languages();
		$data  = self::get( $post_id );
		$parts = array();
		foreach ( $langs as $code => $label ) {
			if ( $code === self::default_lang() ) {
				continue;
			}
			if ( empty( $data[ $code ] ) || ! self::has_content( $data[ $code ] ) ) {
				$parts[] = esc_html( $label ) . ': ' . esc_html__( 'missing', 'wic-tp' );
			} elseif ( ! empty( $data[ $code ]['needs_review'] ) ) {
				$parts[] = '<strong style="color:#b32d2e">' . esc_html( $label ) . ': ' . esc_html__( 'needs review', 'wic-tp' ) . '</strong>';
			} else {
				$parts[] = esc_html( $label ) . ': ' . esc_html__( 'up to date', 'wic-tp' );
			}
		}
		echo implode( '<br>', $parts ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped above.
	}

	/* ---------------------------------------------------------------- player */

	/** Overlay translated wording onto a question by position. Correctness is never read from a translation. */
	public static function overlay_question( $q, $tq ) {
		if ( ! is_array( $tq ) ) {
			return $q;
		}
		foreach ( array( 'prompt', 'hint', 'feedback_correct', 'feedback_incorrect' ) as $k ) {
			if ( ! empty( $tq[ $k ] ) ) {
				$q[ $k ] = (string) $tq[ $k ];
			}
		}
		if ( ! empty( $q['options'] ) ) {
			foreach ( $q['options'] as $i => $o ) {
				if ( ! empty( $tq['options'][ $i ] ) ) {
					$q['options'][ $i ]['text'] = (string) $tq['options'][ $i ];
				}
				if ( ! empty( $tq['feedback'][ $i ] ) ) {
					$q['options'][ $i ]['feedback'] = (string) $tq['feedback'][ $i ];
				}
			}
		}
		if ( ! empty( $q['categories'] ) && ! empty( $tq['categories'] ) ) {
			foreach ( $q['categories'] as $i => $c ) {
				if ( ! empty( $tq['categories'][ $i ] ) ) {
					$q['categories'][ $i ] = (string) $tq['categories'][ $i ];
				}
			}
		}
		if ( ! empty( $q['items'] ) && ! empty( $tq['items'] ) ) {
			foreach ( $q['items'] as $i => $it ) {
				if ( ! empty( $tq['items'][ $i ] ) ) {
					$q['items'][ $i ]['text'] = (string) $tq['items'][ $i ];
				}
			}
		}
		if ( ! empty( $q['pairs'] ) && ! empty( $tq['pairs'] ) ) {
			foreach ( $q['pairs'] as $i => $p ) {
				foreach ( array( 'left', 'right' ) as $side ) {
					if ( ! empty( $tq['pairs'][ $i ][ $side ] ) ) {
						$q['pairs'][ $i ][ $side ] = (string) $tq['pairs'][ $i ][ $side ];
					}
				}
			}
		}
		return $q;
	}

	public static function question_for_learner( $q, $slide_id, $lang ) {
		if ( ! $lang || $lang === self::default_lang() ) {
			return $q;
		}
		$data = self::get( $slide_id );
		if ( empty( $data[ $lang ]['question'] ) ) {
			return $q;
		}
		return self::overlay_question( $q, json_decode( $data[ $lang ]['question'], true ) );
	}

	public static function player_slide( $slide, $sid, $uid, $course_id ) {
		$video = esc_url_raw( (string) get_post_meta( $sid, '_wic_video_url', true ) );
		$langs = self::languages();
		$def   = self::default_lang();
		$data  = self::get( $sid );
		$i18n  = array();
		$q     = WIC_Content::question( $sid );
		foreach ( $data as $code => $t ) {
			if ( ! isset( $langs[ $code ] ) || $code === $def || ! self::has_content( $t ) ) {
				continue;
			}
			$entry = array(
				'title'       => isset( $t['title'] ) ? (string) $t['title'] : '',
				'html'        => ! empty( $t['html'] ) ? wp_kses_post( wpautop( $t['html'] ) ) : '',
				'script'      => isset( $t['script'] ) ? (string) $t['script'] : '',
				'audio'       => isset( $t['audio'] ) ? esc_url_raw( $t['audio'] ) : '',
				'altAudio'    => isset( $t['alt_audio'] ) ? esc_url_raw( $t['alt_audio'] ) : '',
				'needsReview' => ! empty( $t['needs_review'] ),
			);
			if ( $q && ! empty( $t['question'] ) ) {
				$entry['question'] = WIC_Content::public_question( self::overlay_question( $q, json_decode( $t['question'], true ) ) );
			}
			$i18n[ $code ] = $entry;
		}
		$slide['i18n'] = (object) $i18n;
		if ( $video ) {
			$tracks = array();
			$def_vtt = self::vtt_url( get_post_meta( $sid, '_wic_vtt', true ) );
			if ( $def_vtt ) {
				$tracks[] = array( 'lang' => $def, 'label' => $langs[ $def ], 'src' => $def_vtt );
			}
			foreach ( $data as $code => $t ) {
				if ( isset( $langs[ $code ] ) && $code !== $def && ! empty( $t['vtt'] ) ) {
					$tracks[] = array( 'lang' => $code, 'label' => $langs[ $code ], 'src' => self::vtt_url( $t['vtt'] ) );
				}
			}
			$slide['video'] = array(
				'url'    => $video,
				'poster' => esc_url_raw( (string) get_post_meta( $sid, '_wic_video_poster', true ) ),
				'tracks' => $tracks,
			);
		}
		return $slide;
	}

	public static function player_data( $data, $uid, $course_id ) {
		$langs = array();
		foreach ( self::languages() as $code => $label ) {
			$langs[] = array( 'code' => $code, 'label' => $label );
		}
		$data['languages']          = $langs;
		$data['defaultLang']        = self::default_lang();
		$data['lang']               = self::user_lang( $uid );
		$data['generatedNarration'] = (bool) (int) wic_setting( 'decision_generated_narration' );
		$data['pronunciations']     = self::pronunciations();
		return $data;
	}

	/* ------------------------------------------------------------------ REST */

	public static function routes() {
		register_rest_route(
			WIC_Rest::NS,
			'/pref',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'save_pref' ),
				'permission_callback' => function () {
					return is_user_logged_in() && 'active' === wic_user_status( get_current_user_id() );
				},
			)
		);
	}

	public static function save_pref( WP_REST_Request $req ) {
		$lang = sanitize_key( (string) $req->get_param( 'lang' ) );
		if ( ! isset( self::languages()[ $lang ] ) ) {
			return new WP_Error( 'wic_bad_lang', __( 'That language is not available.', 'wic-tp' ), array( 'status' => 400 ) );
		}
		update_user_meta( get_current_user_id(), 'wic_content_lang', $lang );
		return array( 'ok' => true, 'lang' => $lang );
	}

	/** Recorded narration: upload from the browser recorder into the media library. */
	public static function upload_voice() {
		$post_id = isset( $_POST['post_id'] ) ? absint( $_POST['post_id'] ) : 0;
		check_ajax_referer( 'wic_upload_voice_' . $post_id, 'nonce' );
		if ( ! $post_id || ! current_user_can( 'edit_post', $post_id ) || ! current_user_can( 'upload_files' ) || empty( $_FILES['audio'] ) ) {
			wp_send_json_error( array( 'message' => __( 'You cannot upload a recording for this slide.', 'wic-tp' ) ), 403 );
		}
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';
		$allow = function ( $mimes ) {
			$mimes['webm'] = 'audio/webm';
			$mimes['ogg']  = 'audio/ogg';
			$mimes['m4a']  = 'audio/mp4';
			return $mimes;
		};
		add_filter( 'upload_mimes', $allow );
		$id = media_handle_upload( 'audio', $post_id, array( 'post_title' => sprintf( __( 'Narration for "%s"', 'wic-tp' ), get_the_title( $post_id ) ) ), array( 'test_form' => false, 'test_type' => false ) );
		remove_filter( 'upload_mimes', $allow );
		if ( is_wp_error( $id ) ) {
			wp_send_json_error( array( 'message' => $id->get_error_message() ), 400 );
		}
		wic_audit( 'narration_recorded', 'slide', $post_id, array( 'attachment' => $id ) );
		wp_send_json_success( array( 'url' => wp_get_attachment_url( $id ) ) );
	}

	/** Recorder and caption-draft controls on the slide edit screen. */
	public static function admin_script() {
		$screen = get_current_screen();
		if ( ! $screen || 'wic_slide' !== $screen->post_type ) {
			return;
		}
		global $post;
		$cfg = array(
			'ajax'  => admin_url( 'admin-ajax.php' ),
			'post'  => $post ? (int) $post->ID : 0,
			'nonce' => $post ? wp_create_nonce( 'wic_upload_voice_' . $post->ID ) : '',
			'text'  => array(
				'recording' => __( 'Recording…', 'wic-tp' ),
				'stopped'   => __( 'Recorded. Listen, then choose "Use this recording".', 'wic-tp' ),
				'uploading' => __( 'Uploading…', 'wic-tp' ),
				'done'      => __( 'Uploaded. Save the slide to keep it.', 'wic-tp' ),
				'noMic'     => __( 'Recording is not available: the browser has no microphone access.', 'wic-tp' ),
				'failed'    => __( 'Upload failed.', 'wic-tp' ),
				'noScript'  => __( 'Write the narration script first.', 'wic-tp' ),
			),
		);
		?>
		<script>
		(function () {
			var C = <?php echo wp_json_encode( $cfg ); ?>;
			function pad(n, w) { n = String(n); while (n.length < w) { n = '0' + n; } return n; }
			function ts(s) { var ms = Math.round(s * 1000); return pad(Math.floor(ms / 3600000), 2) + ':' + pad(Math.floor(ms / 60000) % 60, 2) + ':' + pad(Math.floor(ms / 1000) % 60, 2) + '.' + pad(ms % 1000, 3); }
			document.querySelectorAll('.wic-vtt-draft').forEach(function (b) {
				b.addEventListener('click', function () {
					var src = document.querySelector(b.getAttribute('data-script'));
					var out = document.querySelector(b.getAttribute('data-target'));
					var text = src ? src.value.trim() : '';
					if (!text) { window.alert(C.text.noScript); return; }
					var parts = text.match(/[^.!?]+[.!?]*/g) || [text];
					parts = parts.map(function (p) { return p.trim(); }).filter(Boolean);
					var total = parseInt(b.getAttribute('data-seconds'), 10) || 45;
					var chars = parts.reduce(function (a, p) { return a + p.length; }, 0) || 1;
					var t = 0, lines = ['WEBVTT', ''];
					parts.forEach(function (p, i) {
						var d = total * p.length / chars;
						lines.push(String(i + 1), ts(t) + ' --> ' + ts(t + d), p, '');
						t += d;
					});
					out.value = lines.join('\n');
				});
			});
			document.querySelectorAll('.wic-rec').forEach(function (box) {
				var start = box.querySelector('.wic-rec-start'), stop = box.querySelector('.wic-rec-stop');
				var prev = box.querySelector('.wic-rec-preview'), use = box.querySelector('.wic-rec-use');
				var status = box.querySelector('.wic-rec-status');
				var rec = null, chunks = [], blob = null;
				start.addEventListener('click', function () {
					if (!navigator.mediaDevices || !window.MediaRecorder) { status.textContent = C.text.noMic; return; }
					navigator.mediaDevices.getUserMedia({ audio: true }).then(function (stream) {
						chunks = [];
						rec = new MediaRecorder(stream);
						rec.ondataavailable = function (e) { if (e.data.size) { chunks.push(e.data); } };
						rec.onstop = function () {
							stream.getTracks().forEach(function (t) { t.stop(); });
							blob = new Blob(chunks, { type: rec.mimeType || 'audio/webm' });
							prev.src = URL.createObjectURL(blob); prev.hidden = false; use.hidden = false;
							status.textContent = C.text.stopped;
						};
						rec.start(); start.disabled = true; stop.disabled = false; status.textContent = C.text.recording;
						stop.focus();
					}).catch(function () { status.textContent = C.text.noMic; });
				});
				stop.addEventListener('click', function () { if (rec) { rec.stop(); } stop.disabled = true; start.disabled = false; });
				use.addEventListener('click', function () {
					if (!blob) { return; }
					var ext = /ogg/.test(blob.type) ? 'ogg' : (/mp4/.test(blob.type) ? 'm4a' : 'webm');
					var fd = new FormData();
					fd.append('action', 'wic_upload_voice'); fd.append('post_id', C.post); fd.append('nonce', C.nonce);
					fd.append('audio', blob, 'narration-' + C.post + '-' + Date.now() + '.' + ext);
					status.textContent = C.text.uploading; use.disabled = true;
					fetch(C.ajax, { method: 'POST', credentials: 'same-origin', body: fd }).then(function (r) { return r.json(); }).then(function (j) {
						use.disabled = false;
						if (j && j.success) {
							var target = document.getElementById(box.getAttribute('data-target'));
							if (target) { target.value = j.data.url; }
							status.textContent = C.text.done;
						} else { status.textContent = (j && j.data && j.data.message) || C.text.failed; }
					}).catch(function () { use.disabled = false; status.textContent = C.text.failed; });
				});
			});
		})();
		</script>
		<?php
	}
}

add_action( 'wic_init', array( 'WIC_I18n', 'init' ) );
