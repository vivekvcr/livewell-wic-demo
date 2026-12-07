<?php
/**
 * Word-level text diff for update offers: what changed in a shared slide, shown so a
 * screen reader hears it too. Removed words are <del>, added words are <ins>, and each
 * carries a visually hidden "removed:"/"added:" label, because the strike-through and
 * underline alone are not announced by most screen readers.
 */

defined( 'ABSPATH' ) || exit;

class WIC_Text_Diff {

	/** Above this many words per side the diff falls back to "old text / new text". */
	const MAX_WORDS = 1500;

	/** Words and the spaces between them, so the output keeps the original spacing. */
	private static function tokens( $text ) {
		$parts = preg_split( '/(\s+)/u', (string) $text, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY );
		return $parts ? $parts : array();
	}

	/**
	 * Operations turning $a into $b: array( op, text ) with op = eq|del|ins.
	 */
	public static function ops( $a, $b ) {
		$x = self::tokens( $a );
		$y = self::tokens( $b );
		$n = count( $x );
		$m = count( $y );
		if ( $n > self::MAX_WORDS * 2 || $m > self::MAX_WORDS * 2 ) {
			return array_values( array_filter( array( array( 'del', (string) $a ), array( 'ins', (string) $b ) ), function ( $o ) { return '' !== $o[1]; } ) );
		}
		// Trim the common start and end first: most edits touch a few words.
		$pre = 0;
		while ( $pre < $n && $pre < $m && $x[ $pre ] === $y[ $pre ] ) {
			$pre++;
		}
		$suf = 0;
		while ( $suf < $n - $pre && $suf < $m - $pre && $x[ $n - 1 - $suf ] === $y[ $m - 1 - $suf ] ) {
			$suf++;
		}
		$xs = array_slice( $x, $pre, $n - $pre - $suf );
		$ys = array_slice( $y, $pre, $m - $pre - $suf );
		$p  = count( $xs );
		$q  = count( $ys );
		if ( $p * $q > 250000 ) {
			// Too large to compare word by word within memory: show the changed middle as a whole.
			$ops = array();
			if ( $pre ) {
				$ops[] = array( 'eq', implode( '', array_slice( $x, 0, $pre ) ) );
			}
			if ( $p ) {
				$ops[] = array( 'del', implode( '', $xs ) );
			}
			if ( $q ) {
				$ops[] = array( 'ins', implode( '', $ys ) );
			}
			if ( $suf ) {
				$ops[] = array( 'eq', implode( '', array_slice( $x, $n - $suf ) ) );
			}
			return $ops;
		}
		// Longest common subsequence table, bottom-up.
		$l = array_fill( 0, $p + 1, array_fill( 0, $q + 1, 0 ) );
		for ( $i = $p - 1; $i >= 0; $i-- ) {
			for ( $j = $q - 1; $j >= 0; $j-- ) {
				$l[ $i ][ $j ] = $xs[ $i ] === $ys[ $j ] ? $l[ $i + 1 ][ $j + 1 ] + 1 : max( $l[ $i + 1 ][ $j ], $l[ $i ][ $j + 1 ] );
			}
		}
		$ops = array();
		if ( $pre ) {
			$ops[] = array( 'eq', implode( '', array_slice( $x, 0, $pre ) ) );
		}
		$i = 0;
		$j = 0;
		while ( $i < $p && $j < $q ) {
			if ( $xs[ $i ] === $ys[ $j ] ) {
				$ops[] = array( 'eq', $xs[ $i ] );
				$i++;
				$j++;
			} elseif ( $l[ $i + 1 ][ $j ] >= $l[ $i ][ $j + 1 ] ) {
				$ops[] = array( 'del', $xs[ $i++ ] );
			} else {
				$ops[] = array( 'ins', $ys[ $j++ ] );
			}
		}
		while ( $i < $p ) {
			$ops[] = array( 'del', $xs[ $i++ ] );
		}
		while ( $j < $q ) {
			$ops[] = array( 'ins', $ys[ $j++ ] );
		}
		if ( $suf ) {
			$ops[] = array( 'eq', implode( '', array_slice( $x, $n - $suf ) ) );
		}
		// Group each change: all removed words, then all added words, so "as soon as" → "the
		// moment" reads as one replacement. A lone space between two changes joins them.
		$out = array();
		$del = '';
		$ins = '';
		$cnt = count( $ops );
		for ( $k = 0; $k < $cnt; $k++ ) {
			$o = $ops[ $k ];
			if ( 'del' === $o[0] ) {
				$del .= $o[1];
			} elseif ( 'ins' === $o[0] ) {
				$ins .= $o[1];
			} elseif ( ( '' !== $del || '' !== $ins ) && '' === trim( $o[1] ) && $k + 1 < $cnt && 'eq' !== $ops[ $k + 1 ][0] ) {
				$del .= $o[1];
				$ins .= $o[1];
			} else {
				if ( '' !== trim( $del ) ) {
					$out[] = array( 'del', $del );
				}
				if ( '' !== trim( $ins ) ) {
					$out[] = array( 'ins', $ins );
				}
				$del   = '';
				$ins   = '';
				$out[] = $o;
			}
		}
		if ( '' !== trim( $del ) ) {
			$out[] = array( 'del', $del );
		}
		if ( '' !== trim( $ins ) ) {
			$out[] = array( 'ins', $ins );
		}
		return $out;
	}

	/** Diff as accessible HTML. Everything is escaped here. */
	public static function html( $a, $b ) {
		if ( (string) $a === (string) $b ) {
			return '<span class="wic-diff__same">' . esc_html( '' === (string) $a ? __( '(empty)', 'wic-tp' ) : $a ) . '</span>';
		}
		$html = '';
		foreach ( self::ops( $a, $b ) as $o ) {
			if ( 'eq' === $o[0] ) {
				$html .= esc_html( $o[1] );
			} elseif ( 'del' === $o[0] ) {
				$html .= '<del class="wic-diff__del"><span class="screen-reader-text">' . esc_html__( '[removed:', 'wic-tp' ) . ' </span>' . esc_html( $o[1] ) . '<span class="screen-reader-text">]</span></del>';
			} else {
				$html .= '<ins class="wic-diff__ins"><span class="screen-reader-text">' . esc_html__( '[added:', 'wic-tp' ) . ' </span>' . esc_html( $o[1] ) . '<span class="screen-reader-text">]</span></ins>';
			}
		}
		return $html;
	}

	/** Slide HTML as readable text, one paragraph per line. */
	public static function plain( $html ) {
		$t = preg_replace( '#<\s*(br|/p|/li|/h[1-6]|/div)[^>]*>#i', "\n", (string) $html );
		$t = html_entity_decode( wp_strip_all_tags( $t ), ENT_QUOTES, 'UTF-8' );
		return trim( preg_replace( "/[ \t]+/", ' ', preg_replace( "/\n\s*\n+/", "\n", $t ) ) );
	}

	/** A question's JSON as the text a learner reads, so a changed option or answer shows as words. */
	public static function question_text( $json ) {
		$q = is_array( $json ) ? $json : json_decode( (string) $json, true );
		if ( ! is_array( $q ) || empty( $q ) ) {
			return '';
		}
		$lines = array();
		if ( ! empty( $q['prompt'] ) ) {
			$lines[] = self::plain( $q['prompt'] );
		}
		foreach ( (array) ( $q['options'] ?? array() ) as $o ) {
			$lines[] = ( ! empty( $o['correct'] ) ? __( '(correct)', 'wic-tp' ) . ' ' : '- ' ) . self::plain( $o['text'] ?? '' ) . ( ! empty( $o['feedback'] ) ? ' — ' . self::plain( $o['feedback'] ) : '' );
		}
		if ( 'tf' === ( $q['type'] ?? '' ) && empty( $q['options'] ) ) {
			$lines[] = ! empty( $q['answer'] ) ? __( 'Answer: true', 'wic-tp' ) : __( 'Answer: false', 'wic-tp' );
		}
		$cats = array_values( (array) ( $q['categories'] ?? array() ) );
		foreach ( (array) ( $q['items'] ?? array() ) as $it ) {
			$lines[] = ( $it['text'] ?? '' ) . ' → ' . ( $cats[ (int) ( $it['category'] ?? 0 ) ] ?? '' );
		}
		foreach ( (array) ( $q['pairs'] ?? array() ) as $p ) {
			$lines[] = ( $p['left'] ?? '' ) . ' = ' . ( $p['right'] ?? '' );
		}
		foreach ( array( 'feedback_correct' => __( 'If right:', 'wic-tp' ), 'feedback_incorrect' => __( 'If wrong:', 'wic-tp' ), 'hint' => __( 'Hint:', 'wic-tp' ) ) as $k => $label ) {
			if ( ! empty( $q[ $k ] ) ) {
				$lines[] = $label . ' ' . self::plain( $q[ $k ] );
			}
		}
		if ( isset( $q['points'] ) || isset( $q['attempts'] ) ) {
			$lines[] = sprintf( __( 'Points %1$d, attempts %2$d', 'wic-tp' ), (int) ( $q['points'] ?? 10 ), (int) ( $q['attempts'] ?? 2 ) );
		}
		return implode( "\n", $lines );
	}

	/**
	 * The four things an author compares on a slide.
	 *
	 * @param array|null $s array( title, content, meta ) as in a course snapshot, or null.
	 */
	public static function slide_fields( $s ) {
		if ( ! $s ) {
			return array(
				'title'    => '',
				'body'     => '',
				'script'   => '',
				'question' => '',
			);
		}
		$meta = (array) ( $s['meta'] ?? array() );
		return array(
			'title'    => (string) ( $s['title'] ?? '' ),
			'body'     => self::plain( $s['content'] ?? '' ),
			'script'   => trim( (string) ( $meta['_wic_script'] ?? '' ) ),
			'question' => 'question' === ( $meta['_wic_layout'] ?? '' ) || ! empty( $meta['_wic_question'] ) ? self::question_text( $meta['_wic_question'] ?? '' ) : '',
		);
	}

	public static function field_labels() {
		return array(
			'title'    => __( 'Title', 'wic-tp' ),
			'body'     => __( 'Slide text', 'wic-tp' ),
			'script'   => __( 'Narration script', 'wic-tp' ),
			'question' => __( 'Question', 'wic-tp' ),
		);
	}

	/**
	 * A definition list of field diffs between two slides; unchanged fields are listed as
	 * such so the author knows they were compared.
	 */
	public static function slide_html( $old, $new ) {
		$a    = self::slide_fields( $old );
		$b    = self::slide_fields( $new );
		$html = '<dl class="wic-diff">';
		$any  = false;
		foreach ( self::field_labels() as $k => $label ) {
			if ( '' === $a[ $k ] && '' === $b[ $k ] ) {
				continue;
			}
			$same  = $a[ $k ] === $b[ $k ];
			$any   = $any || ! $same;
			$html .= '<dt>' . esc_html( $label ) . ( $same ? ' <span class="wic-meta">' . esc_html__( '(unchanged)', 'wic-tp' ) . '</span>' : '' ) . '</dt>';
			$html .= '<dd class="wic-diff__text">' . ( $same ? '<span class="wic-diff__same">' . esc_html( $a[ $k ] ) . '</span>' : self::html( $a[ $k ], $b[ $k ] ) ) . '</dd>';
		}
		if ( ! $any ) {
			$html .= '<dt>' . esc_html__( 'Other settings', 'wic-tp' ) . '</dt><dd>' . esc_html__( 'Only media, layout, layers or other settings changed — the words are the same.', 'wic-tp' ) . '</dd>';
		}
		return $html . '</dl>';
	}
}
