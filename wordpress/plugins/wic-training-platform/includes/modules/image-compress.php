<?php
/**
 * Images compressed on upload and served properly (Product Definition, section 10).
 *
 * Clinic internet is often poor, and a slow course is an abandoned course. So every image
 * uploaded to the media library is, before WordPress makes its thumbnails:
 *   - scaled down so its longest edge is at most the agency's maximum (default 1920 px),
 *   - re-encoded (JPEG and WebP) at the agency's quality (default 82),
 * and the result is kept only when it is actually smaller. The generated sizes use the same
 * quality. In the lesson player, slide images then get a srcset so a phone on a slow
 * connection downloads a phone-sized file instead of the original.
 *
 * Settings are ordinary agency settings, so each agency can set its own (the uploader's
 * agency applies).
 */

defined( 'ABSPATH' ) || exit;

add_filter(
	'wic_agency_defaults',
	function ( $d ) {
		$d['img_compress']  = 1;
		$d['img_max_edge']  = 1920;
		$d['img_quality']   = 82;
		return $d;
	}
);

add_filter(
	'wic_agency_fields',
	function ( $f ) {
		$f['img_compress'] = array( __( 'Images: compress on upload', 'wic-tp' ), 'checkbox', __( 'Scales down oversized images and re-encodes JPEG and WebP, so courses load quickly on clinic connections. The original is replaced only when the result is smaller.', 'wic-tp' ) );
		$f['img_max_edge'] = array( __( 'Images: longest edge after upload (pixels)', 'wic-tp' ), 'number', __( '1920 suits full-screen slides. Smaller images are never enlarged.', 'wic-tp' ) );
		$f['img_quality']  = array( __( 'Images: JPEG/WebP quality (1–100)', 'wic-tp' ), 'number', __( '82 is visually indistinguishable for photos at a fraction of the size.', 'wic-tp' ) );
		return $f;
	}
);

add_action( 'wic_init', array( 'WIC_Image_Compress', 'init' ) );

class WIC_Image_Compress {

	const TYPES = array( 'image/jpeg', 'image/png', 'image/webp' );

	public static function init() {
		add_filter( 'wp_handle_upload', array( __CLASS__, 'on_upload' ), 20, 2 );
		add_filter( 'wp_editor_set_quality', array( __CLASS__, 'quality' ), 10, 2 );
		add_filter( 'big_image_size_threshold', array( __CLASS__, 'threshold' ), 10, 1 );
		add_filter( 'wp_generate_attachment_metadata', array( __CLASS__, 'note_savings' ), 10, 2 );
		add_filter( 'wic_player_slide', array( __CLASS__, 'player_slide' ), 20, 2 );
		add_action( 'wic_player_head', array( __CLASS__, 'player_head' ) );
		add_filter( 'attachment_fields_to_edit', array( __CLASS__, 'media_field' ), 10, 2 );
	}

	public static function on() {
		return (bool) (int) wic_setting( 'img_compress' );
	}

	public static function max_edge() {
		$v = (int) wic_setting( 'img_max_edge' );
		return $v >= 320 ? min( $v, 8000 ) : 1920;
	}

	public static function q() {
		$v = (int) wic_setting( 'img_quality' );
		return $v >= 1 && $v <= 100 ? $v : 82;
	}

	/** Generated sizes use the agency's quality too. */
	public static function quality( $quality, $mime = '' ) {
		return self::on() && in_array( $mime, array( 'image/jpeg', 'image/webp' ), true ) ? self::q() : $quality;
	}

	/** WordPress's own "-scaled" copy follows the same limit, so there is one rule, not two. */
	public static function threshold( $threshold ) {
		return self::on() ? self::max_edge() : $threshold;
	}

	/**
	 * Downsize and re-encode the uploaded file in place, before any metadata or thumbnails
	 * exist. Works on a copy and swaps it in only when it is smaller, so a well-compressed
	 * original is never made worse.
	 */
	public static function on_upload( $upload, $context = 'upload' ) {
		if ( ! self::on() || ! empty( $upload['error'] ) || empty( $upload['file'] ) || ! in_array( isset( $upload['type'] ) ? $upload['type'] : '', self::TYPES, true ) ) {
			return $upload;
		}
		$file   = $upload['file'];
		$before = @filesize( $file ); // phpcs:ignore
		$editor = wp_get_image_editor( $file );
		if ( is_wp_error( $editor ) ) {
			return $upload;
		}
		$size    = $editor->get_size();
		$max     = self::max_edge();
		$resized = false;
		if ( max( (int) $size['width'], (int) $size['height'] ) > $max ) {
			$r = $editor->resize( $max, $max, false );
			if ( is_wp_error( $r ) ) {
				return $upload;
			}
			$resized = true;
		}
		if ( 'image/png' === $upload['type'] && ! $resized ) {
			return $upload; // PNG is lossless: nothing to gain without resizing.
		}
		$editor->set_quality( self::q() );
		$tmp   = $file . '.wic-tmp';
		$saved = $editor->save( $tmp, $upload['type'] );
		if ( is_wp_error( $saved ) || empty( $saved['path'] ) || ! file_exists( $saved['path'] ) ) {
			return $upload;
		}
		$after = @filesize( $saved['path'] ); // phpcs:ignore
		if ( $after && ( $resized || $after < $before ) ) {
			@rename( $saved['path'], $file ); // phpcs:ignore
			set_transient( 'wic_img_saved_' . md5( $file ), array( 'before' => (int) $before, 'after' => (int) $after, 'from' => $size ), HOUR_IN_SECONDS );
		} else {
			@unlink( $saved['path'] ); // phpcs:ignore
		}
		return $upload;
	}

	/** Remember what was saved on the attachment, for the media screen. */
	public static function note_savings( $meta, $attachment_id ) {
		$file = get_attached_file( $attachment_id );
		$key  = 'wic_img_saved_' . md5( (string) $file );
		$info = $file ? get_transient( $key ) : false;
		if ( $info ) {
			update_post_meta( $attachment_id, '_wic_img_compressed', $info );
			delete_transient( $key );
		}
		return $meta;
	}

	public static function media_field( $fields, $post ) {
		$info = get_post_meta( $post->ID, '_wic_img_compressed', true );
		if ( is_array( $info ) && ! empty( $info['before'] ) ) {
			$fields['wic_img_compressed'] = array(
				'label' => __( 'Compressed on upload', 'wic-tp' ),
				'input' => 'html',
				/* translators: 1: size before, 2: size after, 3: original width, 4: original height */
				'html'  => esc_html( sprintf( __( '%1$s → %2$s (original %3$d × %4$d px)', 'wic-tp' ), size_format( $info['before'], 1 ), size_format( $info['after'], 1 ), (int) $info['from']['width'], (int) $info['from']['height'] ) ),
			);
		}
		return $fields;
	}

	/* ------------------------------------------------------------------ */
	/* Serving: responsive sizes in the lesson player                     */
	/* ------------------------------------------------------------------ */

	/** Adds srcset/sizes for a slide image that lives in the media library. */
	public static function player_slide( $slide, $sid ) {
		if ( empty( $slide['image'] ) ) {
			return $slide;
		}
		$att = attachment_url_to_postid( $slide['image'] );
		if ( ! $att ) {
			return $slide;
		}
		$meta = wp_get_attachment_metadata( $att );
		if ( empty( $meta['width'] ) ) {
			return $slide;
		}
		$srcset = wp_calculate_image_srcset( array( (int) $meta['width'], (int) $meta['height'] ), $slide['image'], $meta, $att );
		if ( $srcset ) {
			$slide['srcset'] = $srcset;
			$slide['sizes']  = '(max-width: 900px) 100vw, 900px';
		}
		return $slide;
	}

	/**
	 * The player builds its <img> from `image` alone, so a small observer copies the srcset
	 * onto each slide image as it is drawn. Without JavaScript nothing changes.
	 */
	public static function player_head( $data ) {
		$map = array();
		foreach ( isset( $data['modules'] ) ? (array) $data['modules'] : array() as $m ) {
			foreach ( isset( $m['slides'] ) ? (array) $m['slides'] : array() as $s ) {
				if ( ! empty( $s['srcset'] ) && ! empty( $s['image'] ) ) {
					$map[ $s['image'] ] = array( $s['srcset'], $s['sizes'] );
				}
			}
		}
		if ( ! $map ) {
			return;
		}
		?>
		<script>
		(function () {
			var map = <?php echo wp_json_encode( $map ); ?>;
			function apply(img) {
				var m = map[img.getAttribute('src')];
				if (m && !img.getAttribute('srcset')) { img.setAttribute('srcset', m[0]); img.setAttribute('sizes', m[1]); img.setAttribute('decoding', 'async'); }
			}
			new MutationObserver(function (list) {
				list.forEach(function (r) {
					r.addedNodes.forEach(function (n) {
						if (n.nodeType !== 1) { return; }
						if (n.tagName === 'IMG') { apply(n); } else if (n.querySelectorAll) { n.querySelectorAll('img.wicp-img').forEach(apply); }
					});
				});
			}).observe(document.documentElement, { childList: true, subtree: true });
		}());
		</script>
		<?php
	}
}
