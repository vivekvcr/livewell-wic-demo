<?php
/**
 * SCORM import (#34): "we hold content ourselves, but we can still read SCORM files in."
 *
 * An author uploads a SCORM 1.2 or 2004 zip. The manifest becomes a course — one module per
 * organization, one slide per item that launches a SCO or asset. Where an item's HTML is
 * plain reading material, its text becomes the slide body and narration script (so it is
 * searchable and translatable like everything else we hold) and its images go into the media
 * library. Items that are genuinely interactive are kept as a "package" slide that plays the
 * original files in a sandboxed frame, with a small SCORM runtime (assets/js/scorm-shim.js)
 * that reports status and score back to our own records.
 *
 * SECURITY, and why it is built this way:
 * - Only people with wic_manage_content can import. Zips are read entry by entry: no absolute
 *   paths, no "..", no server-executable files (a package containing one is refused
 *   outright), only an allow-list of extensions is written, and the uncompressed total and
 *   file count are capped — counted from the bytes actually written, not the zip headers.
 * - Extracted files live in uploads/wic-scorm/<random>/ behind a deny-all .htaccess. They are
 *   served through a REST route that checks a signed, expiring per-learner token and sends
 *   `Content-Security-Policy: sandbox`, so package HTML never runs with this site's origin —
 *   even if someone opens a file URL directly. Nginx ignores .htaccess; there the direct
 *   uploads URL is reachable, which is why the player never links to it.
 * - Because the frame is a unique (opaque) origin it cannot see the player's window.API, so
 *   the runtime is injected into each served HTML page and talks to the player by
 *   postMessage. The player checks the message came from the frame it created.
 */

defined( 'ABSPATH' ) || exit;

add_filter(
	'wic_table_sql',
	function ( $sql, $c ) {
		$sql[] = 'CREATE TABLE ' . wic_table( 'scorm_state' ) . " (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  user_id bigint(20) unsigned NOT NULL,
  course_id bigint(20) unsigned NOT NULL,
  run int(11) NOT NULL DEFAULT 1,
  slide_id bigint(20) unsigned NOT NULL,
  status varchar(20) NOT NULL DEFAULT 'not_attempted',
  score int(11) NULL,
  cmi longtext NULL,
  first_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY user_slide_run (user_id,slide_id,run),
  KEY course (course_id)
) $c;";
		return $sql;
	},
	10,
	2
);

class WIC_Scorm {

	const LAYOUT = 'package';
	const DIR    = 'wic-scorm';
	const OPT    = 'wic_scorm_packages';

	/** Written to disk. Anything else in the zip is skipped and listed in the report. */
	const ALLOWED = array( 'html', 'htm', 'xhtml', 'xml', 'xsd', 'dtd', 'js', 'css', 'json', 'txt', 'csv', 'png', 'jpg', 'jpeg', 'gif', 'svg', 'webp', 'bmp', 'ico', 'mp3', 'm4a', 'wav', 'oga', 'ogg', 'mp4', 'm4v', 'webm', 'ogv', 'vtt', 'srt', 'pdf', 'woff', 'woff2', 'ttf', 'otf', 'eot', 'map' );

	/** A package containing any of these is refused: it was not made to be played in a browser. */
	const DANGEROUS = array( 'php', 'php3', 'php4', 'php5', 'php7', 'php8', 'phtml', 'pht', 'phar', 'phps', 'cgi', 'pl', 'py', 'rb', 'sh', 'bash', 'exe', 'dll', 'bat', 'cmd', 'com', 'asp', 'aspx', 'jsp', 'jspx', 'shtml', 'htaccess', 'htpasswd', 'ini', 'so' );

	/** Images that may go into the media library (SVG can carry script, so it stays in the package). */
	const MEDIA = array( 'png', 'jpg', 'jpeg', 'gif', 'webp' );

	const MIME = array(
		'html'  => 'text/html; charset=utf-8',
		'htm'   => 'text/html; charset=utf-8',
		'xhtml' => 'application/xhtml+xml',
		'xml'   => 'application/xml',
		'xsd'   => 'application/xml',
		'dtd'   => 'application/xml-dtd',
		'js'    => 'text/javascript; charset=utf-8',
		'css'   => 'text/css; charset=utf-8',
		'json'  => 'application/json',
		'txt'   => 'text/plain; charset=utf-8',
		'csv'   => 'text/csv; charset=utf-8',
		'map'   => 'application/json',
		'png'   => 'image/png',
		'jpg'   => 'image/jpeg',
		'jpeg'  => 'image/jpeg',
		'gif'   => 'image/gif',
		'svg'   => 'image/svg+xml',
		'webp'  => 'image/webp',
		'bmp'   => 'image/bmp',
		'ico'   => 'image/x-icon',
		'mp3'   => 'audio/mpeg',
		'm4a'   => 'audio/mp4',
		'wav'   => 'audio/wav',
		'oga'   => 'audio/ogg',
		'ogg'   => 'audio/ogg',
		'mp4'   => 'video/mp4',
		'm4v'   => 'video/mp4',
		'webm'  => 'video/webm',
		'ogv'   => 'video/ogg',
		'vtt'   => 'text/vtt',
		'srt'   => 'text/plain; charset=utf-8',
		'pdf'   => 'application/pdf',
		'woff'  => 'font/woff',
		'woff2' => 'font/woff2',
		'ttf'   => 'font/ttf',
		'otf'   => 'font/otf',
		'eot'   => 'application/vnd.ms-fontobject',
	);

	public static function init() {
		add_filter( 'wic_slide_layouts', array( __CLASS__, 'layout' ) );
		add_filter( 'wic_portal_views', array( __CLASS__, 'views' ) );
		add_filter( 'wic_flash_messages', array( __CLASS__, 'messages' ) );
		add_filter( 'wic_player_slide', array( __CLASS__, 'player_slide' ), 10, 4 );
		add_filter( 'wic_evaluate_result', array( __CLASS__, 'evaluate' ), 20, 4 );
		add_action( 'wic_course_completed', array( __CLASS__, 'blend_score' ), 1 );
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
		add_action( 'admin_post_wic_scorm_import', array( __CLASS__, 'handle_import' ) );
	}

	public static function layout( $layouts ) {
		$layouts[] = self::LAYOUT;
		return $layouts;
	}

	/** Upper limits, filterable for agencies with very large packages. */
	public static function limits() {
		return apply_filters(
			'wic_scorm_limits',
			array(
				'zip'      => min( 200 * MB_IN_BYTES, wp_max_upload_size() ),
				'unzipped' => 500 * MB_IN_BYTES,
				'files'    => 5000,
			)
		);
	}

	private static function base_dir() {
		$u = wp_upload_dir( null, false );
		return trailingslashit( $u['basedir'] ) . self::DIR;
	}

	/* ------------------------------------------------------------------ */
	/* Safe extraction                                                    */
	/* ------------------------------------------------------------------ */

	/**
	 * A zip entry name as a safe relative path, or false. Rejects absolute paths, drive letters,
	 * "..", NUL bytes and control characters; normalises backslashes and "./".
	 */
	public static function safe_rel( $name ) {
		$name = str_replace( '\\', '/', (string) $name );
		if ( '' === $name || preg_match( '/[\x00-\x1f]/', $name ) || '/' === $name[0] || preg_match( '#^[a-zA-Z]:#', $name ) ) {
			return false;
		}
		$out = array();
		foreach ( explode( '/', $name ) as $part ) {
			if ( '' === $part || '.' === $part ) {
				continue;
			}
			if ( '..' === $part ) {
				return false;
			}
			$out[] = $part;
		}
		return $out ? implode( '/', $out ) : false;
	}

	/** Resolve a (possibly ../-relative) href against a directory inside the package. False if it leaves the package. */
	public static function resolve( $dir, $href ) {
		$href = preg_replace( '/[?#].*$/', '', (string) $href );
		$href = rawurldecode( str_replace( '\\', '/', $href ) );
		if ( '' === $href || preg_match( '#^([a-z][a-z0-9+.-]*:|//)#i', $href ) ) {
			return false;
		}
		$parts = '/' === $href[0] ? array() : array_filter( explode( '/', trim( (string) $dir, '/' ) ), 'strlen' );
		foreach ( explode( '/', $href ) as $p ) {
			if ( '' === $p || '.' === $p ) {
				continue;
			}
			if ( '..' === $p ) {
				if ( ! $parts ) {
					return false;
				}
				array_pop( $parts );
				continue;
			}
			$parts[] = $p;
		}
		return $parts ? implode( '/', $parts ) : false;
	}

	private static function ext( $path ) {
		$base = strtolower( basename( (string) $path ) );
		if ( in_array( $base, array( '.htaccess', '.htpasswd', '.user.ini', 'web.config' ), true ) ) {
			return 'htaccess';
		}
		return strtolower( (string) pathinfo( $base, PATHINFO_EXTENSION ) );
	}

	/**
	 * Extract a zip into a new folder under uploads. Returns array( slug, dir, skipped[], bytes )
	 * or WP_Error. Nothing is written until every entry name has been checked.
	 */
	public static function extract( $zip_path ) {
		if ( ! class_exists( 'ZipArchive' ) ) {
			return new WP_Error( 'wic_scorm_zip', __( 'This server cannot read zip files (the PHP zip extension is missing).', 'wic-tp' ) );
		}
		$limits = self::limits();
		$zip    = new ZipArchive();
		if ( true !== $zip->open( $zip_path ) ) {
			return new WP_Error( 'wic_scorm_zip', __( 'That file is not a readable zip.', 'wic-tp' ) );
		}
		if ( $zip->numFiles > $limits['files'] ) {
			$zip->close();
			/* translators: %d: maximum number of files */
			return new WP_Error( 'wic_scorm_zip', sprintf( __( 'The package has too many files (the limit is %d).', 'wic-tp' ), $limits['files'] ) );
		}
		$plan    = array();
		$skipped = array();
		$claimed = 0;
		for ( $i = 0; $i < $zip->numFiles; $i++ ) {
			$st = $zip->statIndex( $i );
			if ( ! $st ) {
				continue;
			}
			$raw = (string) $st['name'];
			if ( '/' === substr( $raw, -1 ) ) {
				continue; // A directory entry.
			}
			$rel = self::safe_rel( $raw );
			if ( false === $rel ) {
				$zip->close();
				/* translators: %s: file name inside the zip */
				return new WP_Error( 'wic_scorm_zip', sprintf( __( 'The package was refused: "%s" points outside the package.', 'wic-tp' ), $raw ) );
			}
			if ( 0 === strpos( $rel, '__MACOSX/' ) || '.DS_Store' === basename( $rel ) ) {
				continue;
			}
			$ext = self::ext( $rel );
			if ( in_array( $ext, self::DANGEROUS, true ) ) {
				$zip->close();
				/* translators: %s: file name inside the zip */
				return new WP_Error( 'wic_scorm_zip', sprintf( __( 'The package was refused: it contains a server file ("%s"), which a SCORM package never needs.', 'wic-tp' ), $rel ) );
			}
			if ( ! in_array( $ext, self::ALLOWED, true ) ) {
				$skipped[] = $rel;
				continue;
			}
			$claimed += (int) $st['size'];
			$plan[ $i ] = $rel;
		}
		if ( $claimed > $limits['unzipped'] ) {
			$zip->close();
			return new WP_Error( 'wic_scorm_zip', sprintf( __( 'The package is too large once unzipped (the limit is %s).', 'wic-tp' ), size_format( $limits['unzipped'] ) ) );
		}

		$slug = strtolower( wp_generate_password( 20, false, false ) );
		$dir  = self::base_dir() . '/' . $slug;
		if ( ! wp_mkdir_p( $dir ) ) {
			$zip->close();
			return new WP_Error( 'wic_scorm_zip', __( 'The uploads folder is not writable.', 'wic-tp' ) );
		}
		self::protect( self::base_dir() );
		$written = 0;
		foreach ( $plan as $i => $rel ) {
			$target = $dir . '/' . $rel;
			wp_mkdir_p( dirname( $target ) );
			$in  = $zip->getStream( $zip->getNameIndex( $i ) );
			$out = $in ? fopen( $target, 'wb' ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions
			if ( ! $in || ! $out ) {
				$skipped[] = $rel;
				continue;
			}
			// Count real bytes: a zip header can lie about the size (a "zip bomb").
			while ( ! feof( $in ) ) {
				$chunk    = fread( $in, 65536 ); // phpcs:ignore WordPress.WP.AlternativeFunctions
				$written += strlen( $chunk );
				if ( $written > $limits['unzipped'] ) {
					fclose( $in ); // phpcs:ignore
					fclose( $out ); // phpcs:ignore
					$zip->close();
					self::delete_dir( $dir );
					return new WP_Error( 'wic_scorm_zip', sprintf( __( 'The package is too large once unzipped (the limit is %s).', 'wic-tp' ), size_format( $limits['unzipped'] ) ) );
				}
				fwrite( $out, $chunk ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			}
			fclose( $in ); // phpcs:ignore
			fclose( $out ); // phpcs:ignore
		}
		$zip->close();
		return array(
			'slug'    => $slug,
			'dir'     => $dir,
			'skipped' => $skipped,
			'bytes'   => $written,
		);
	}

	/** Deny direct web access (Apache); files are served through the signed route instead. */
	private static function protect( $base ) {
		if ( ! file_exists( $base . '/.htaccess' ) ) {
			file_put_contents( $base . '/.htaccess', "# WIC Training Platform: SCORM files are served through the REST API with a sandbox policy.\n<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n" ); // phpcs:ignore
		}
		if ( ! file_exists( $base . '/index.php' ) ) {
			file_put_contents( $base . '/index.php', "<?php\n// Silence is golden.\n" ); // phpcs:ignore
		}
	}

	private static function delete_dir( $dir ) {
		if ( ! is_dir( $dir ) || 0 !== strpos( wp_normalize_path( realpath( $dir ) ), wp_normalize_path( realpath( self::base_dir() ) ) ) ) {
			return;
		}
		$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
		foreach ( $it as $f ) {
			$f->isDir() ? @rmdir( $f->getPathname() ) : @unlink( $f->getPathname() ); // phpcs:ignore
		}
		@rmdir( $dir ); // phpcs:ignore
	}

	/* ------------------------------------------------------------------ */
	/* Manifest                                                           */
	/* ------------------------------------------------------------------ */

	private static function xq( $xp, $expr, $ctx = null ) {
		$r = $ctx ? $xp->query( $expr, $ctx ) : $xp->query( $expr );
		return $r ? $r : array();
	}

	private static function xtext( $xp, $expr, $ctx = null ) {
		foreach ( self::xq( $xp, $expr, $ctx ) as $n ) {
			$t = trim( preg_replace( '/\s+/u', ' ', $n->textContent ) );
			if ( '' !== $t ) {
				return $t;
			}
		}
		return '';
	}

	/** An attribute by local name, whatever namespace prefix the tool used (adlcp:, xml:, none). */
	private static function attr( $el, $local ) {
		if ( ! $el || ! $el->attributes ) {
			return '';
		}
		foreach ( $el->attributes as $a ) {
			if ( strtolower( $a->localName ) === strtolower( $local ) ) {
				return trim( (string) $a->value );
			}
		}
		return '';
	}

	/**
	 * Read imsmanifest.xml into a plain array:
	 * version (1.2|2004), title, organizations[ title, items[ title, identifier, href, type, mastery, launch_data, seconds ] ].
	 */
	public static function parse_manifest( $xml, $root_rel = '' ) {
		$prev = libxml_use_internal_errors( true );
		$doc  = new DOMDocument();
		// LIBXML_NONET: never fetch a DTD or schema from the network. External entities are off by default in PHP 8.
		$ok = $doc->loadXML( $xml, LIBXML_NONET | LIBXML_NOBLANKS );
		libxml_clear_errors();
		libxml_use_internal_errors( $prev );
		if ( ! $ok || 'manifest' !== strtolower( (string) $doc->documentElement->localName ) ) {
			return new WP_Error( 'wic_scorm_manifest', __( 'imsmanifest.xml could not be read as a SCORM manifest.', 'wic-tp' ) );
		}
		$xp      = new DOMXPath( $doc );
		$m       = $doc->documentElement;
		$schema  = self::xtext( $xp, '/*/*[local-name()="metadata"]/*[local-name()="schemaversion"]' );
		$version = ( false !== stripos( $schema, '2004' ) || false !== stripos( $schema, 'CAM 1.3' ) || false !== strpos( $xml, 'adlcp_v1p3' ) || false !== strpos( $xml, 'imsss' ) ) ? '2004' : '1.2';

		// Resources: identifier => href (with xml:base applied), SCO or asset.
		$mbase = self::attr( $m, 'base' );
		$res   = array();
		foreach ( self::xq( $xp, '/*/*[local-name()="resources"]' ) as $rs ) {
			$rbase = self::attr( $rs, 'base' );
			foreach ( self::xq( $xp, '*[local-name()="resource"]', $rs ) as $r ) {
				$id = self::attr( $r, 'identifier' );
				if ( '' === $id ) {
					continue;
				}
				$type        = strtolower( self::attr( $r, 'scormtype' ) );
				$res[ $id ] = array(
					'href' => self::attr( $r, 'href' ),
					'base' => ltrim( $mbase . $rbase . self::attr( $r, 'base' ), '/' ),
					'sco'  => 'sco' === $type,
				);
			}
		}

		$orgs_el = null;
		foreach ( self::xq( $xp, '/*/*[local-name()="organizations"]' ) as $o ) {
			$orgs_el = $o;
		}
		$default = $orgs_el ? self::attr( $orgs_el, 'default' ) : '';
		$orgs    = array();
		if ( $orgs_el ) {
			foreach ( self::xq( $xp, '*[local-name()="organization"]', $orgs_el ) as $org ) {
				$items = array();
				self::walk_items( $xp, $org, $res, $version, $root_rel, $items, '' );
				$entry = array(
					'identifier' => self::attr( $org, 'identifier' ),
					'title'      => self::xtext( $xp, '*[local-name()="title"]', $org ),
					'items'      => $items,
				);
				// The default organization goes first, so it becomes module 1.
				if ( $default && $entry['identifier'] === $default ) {
					array_unshift( $orgs, $entry );
				} else {
					$orgs[] = $entry;
				}
			}
		}
		// A manifest with resources but no organization (allowed in 1.2 "resource packages"): one module of assets.
		if ( ! $orgs && $res ) {
			$items = array();
			foreach ( $res as $id => $r ) {
				if ( $r['href'] ) {
					$items[] = array(
						'identifier'  => $id,
						'title'       => $id,
						'href'        => self::join( $root_rel, $r['base'], $r['href'] ),
						'sco'         => $r['sco'],
						'mastery'     => null,
						'launch_data' => '',
						'seconds'     => 0,
					);
				}
			}
			$orgs[] = array( 'identifier' => '', 'title' => '', 'items' => $items );
		}
		$title = $orgs && $orgs[0]['title'] ? $orgs[0]['title'] : self::xtext( $xp, '//*[local-name()="general"]/*[local-name()="title"]' );
		return array(
			'version'       => $version,
			'title'         => $title,
			'description'   => self::xtext( $xp, '/*/*[local-name()="metadata"]//*[local-name()="general"]/*[local-name()="description"]' ),
			'organizations' => $orgs,
		);
	}

	private static function join( $root, $base, $href ) {
		$path = trim( $root, '/' );
		$b    = trim( (string) $base, '/' );
		return ltrim( ( $path ? $path . '/' : '' ) . ( $b ? $b . '/' : '' ) . ltrim( (string) $href, '/' ), '/' );
	}

	/** Depth-first: every item that points at a resource becomes a slide, in manifest order. */
	private static function walk_items( $xp, $parent, $res, $version, $root_rel, &$out, $prefix ) {
		foreach ( self::xq( $xp, '*[local-name()="item"]', $parent ) as $it ) {
			if ( 'false' === strtolower( self::attr( $it, 'isvisible' ) ) ) {
				continue;
			}
			$title = self::xtext( $xp, '*[local-name()="title"]', $it );
			$ref   = self::attr( $it, 'identifierref' );
			if ( $ref && isset( $res[ $ref ] ) && '' !== $res[ $ref ]['href'] ) {
				$href   = self::join( $root_rel, $res[ $ref ]['base'], $res[ $ref ]['href'] );
				$params = self::attr( $it, 'parameters' );
				if ( $params ) {
					$href .= ( '?' === $params[0] || '#' === $params[0] ) ? $params : ( false === strpos( $href, '?' ) ? '?' : '&' ) . ltrim( $params, '&' );
				}
				$mastery = null;
				if ( '1.2' === $version ) {
					$ms = self::xtext( $xp, '*[local-name()="masteryscore"]', $it );
					$mastery = '' !== $ms && is_numeric( $ms ) ? max( 0, min( 100, (int) round( (float) $ms ) ) ) : null;
				} else {
					foreach ( self::xq( $xp, './/*[local-name()="primaryObjective"]', $it ) as $po ) {
						if ( 'true' === strtolower( self::attr( $po, 'satisfiedByMeasure' ) ) ) {
							$mn = self::xtext( $xp, '*[local-name()="minNormalizedMeasure"]', $po );
							if ( '' !== $mn && is_numeric( $mn ) ) {
								$mastery = max( 0, min( 100, (int) round( (float) $mn * 100 ) ) );
							}
						}
					}
				}
				$out[] = array(
					'identifier'  => self::attr( $it, 'identifier' ),
					'title'       => $prefix . ( '' !== $title ? $title : $ref ),
					'href'        => $href,
					'sco'         => $res[ $ref ]['sco'],
					'mastery'     => $mastery,
					'launch_data' => self::xtext( $xp, '*[local-name()="datafromlms" or local-name()="dataFromLMS"]', $it ),
					'seconds'     => self::duration_seconds( self::xtext( $xp, '*[local-name()="typicallearningtime"]', $it ) ),
				);
			}
			// Nested items: a folder in the tree. Its children follow, titled "Folder — Child".
			self::walk_items( $xp, $it, $res, $version, $root_rel, $out, $ref ? $prefix : ( '' !== $title ? $prefix . $title . ' — ' : $prefix ) );
		}
	}

	/** "PT15M", "0000:15:00" or "00:15:00" → seconds. */
	public static function duration_seconds( $s ) {
		$s = trim( (string) $s );
		if ( preg_match( '/^P(?:(\d+)D)?T?(?:(\d+)H)?(?:(\d+)M)?(?:([\d.]+)S)?$/i', $s, $m ) && 'P' !== strtoupper( $s ) ) {
			return (int) ( ( isset( $m[1] ) ? (int) $m[1] : 0 ) * 86400 + ( isset( $m[2] ) ? (int) $m[2] : 0 ) * 3600 + ( isset( $m[3] ) ? (int) $m[3] : 0 ) * 60 + ( isset( $m[4] ) ? (float) $m[4] : 0 ) );
		}
		if ( preg_match( '/^(\d+):(\d{1,2}):(\d{1,2})(?:\.\d+)?$/', $s, $m ) ) {
			return (int) $m[1] * 3600 + (int) $m[2] * 60 + (int) $m[3];
		}
		return 0;
	}

	/* ------------------------------------------------------------------ */
	/* HTML → native content                                              */
	/* ------------------------------------------------------------------ */

	/**
	 * Decide whether one SCO page is reading material we can hold natively, and extract it.
	 * Returns array( convertible bool, reasons[], html, text, images[ rel, alt ] ).
	 *
	 * "Interactive" means anything a learner operates (forms, buttons, media, canvas, frames)
	 * or any script that does more than find the SCORM API and report status. Tracking-only
	 * scripts are dropped on conversion; completion then comes from the slide being seen.
	 */
	public static function analyse_html( $html, $page_rel ) {
		$out = array(
			'convertible' => false,
			'reasons'     => array(),
			'html'        => '',
			'text'        => '',
			'images'      => array(),
		);
		if ( '' === trim( $html ) ) {
			$out['reasons'][] = __( 'the page is empty', 'wic-tp' );
			return $out;
		}
		if ( ! preg_match( '/<meta[^>]+charset/i', $html ) ) {
			$html = '<meta http-equiv="Content-Type" content="text/html; charset=utf-8">' . $html;
		}
		$prev = libxml_use_internal_errors( true );
		$doc  = new DOMDocument();
		$doc->loadHTML( $html, LIBXML_NONET | LIBXML_NOWARNING | LIBXML_NOERROR );
		libxml_clear_errors();
		libxml_use_internal_errors( $prev );
		$xp = new DOMXPath( $doc );

		$interactive = array( 'form', 'input', 'button', 'select', 'textarea', 'canvas', 'iframe', 'frame', 'frameset', 'object', 'embed', 'video', 'audio', 'applet' );
		foreach ( $interactive as $tag ) {
			if ( $doc->getElementsByTagName( $tag )->length ) {
				/* translators: %s: HTML element name */
				$out['reasons'][] = sprintf( __( 'it contains <%s>', 'wic-tp' ), $tag );
			}
		}
		foreach ( self::xq( $xp, '//@*[starts-with(translate(name(),"ON","on"),"on")]' ) as $a ) {
			if ( ! in_array( strtolower( $a->nodeName ), array( 'onload', 'onunload', 'onbeforeunload', 'onpagehide' ), true ) ) {
				/* translators: %s: attribute such as onclick */
				$out['reasons'][] = sprintf( __( 'it reacts to clicks or keys (%s)', 'wic-tp' ), strtolower( $a->nodeName ) );
				break;
			}
		}
		foreach ( self::xq( $xp, '//script' ) as $s ) {
			$src  = strtolower( basename( (string) $s->getAttribute( 'src' ) ) );
			$code = (string) $s->textContent;
			if ( $src ) {
				if ( ! preg_match( '/(scorm|apiwrapper|api_wrapper|pipwerks|lmsapi|sco_?functions|^api\.js|^apifinder)/', $src ) ) {
					/* translators: %s: script file name */
					$out['reasons'][] = sprintf( __( 'it runs a script (%s)', 'wic-tp' ), $src );
				}
			} elseif ( '' !== trim( $code ) ) {
				$tracking = preg_match( '/(LMSInitialize|LMSSetValue|LMSFinish|doLMS|pipwerks|API_1484_11|findAPI|getAPI|\.Initialize\(|\.Terminate\(|SetValue\(|scorm)/i', $code );
				$dom      = preg_match( '/(getElementById|querySelector|innerHTML|document\.write|createElement|addEventListener|jQuery|\$\(|setTimeout|setInterval|\.style\.)/', $code );
				if ( ! $tracking || $dom ) {
					$out['reasons'][] = __( 'it runs its own script', 'wic-tp' );
				}
			}
		}

		// Strip everything that is not content.
		foreach ( array( 'script', 'style', 'noscript', 'link', 'meta', 'title', 'head' ) as $tag ) {
			$list = $doc->getElementsByTagName( $tag );
			for ( $i = $list->length - 1; $i >= 0; $i-- ) {
				$n = $list->item( $i );
				$n->parentNode->removeChild( $n );
			}
		}
		$dir = dirname( $page_rel );
		$dir = '.' === $dir ? '' : $dir;
		foreach ( $doc->getElementsByTagName( 'img' ) as $img ) {
			$src = (string) $img->getAttribute( 'src' );
			$rel = self::resolve( $dir, $src );
			$out['images'][] = array(
				'src' => $src,
				'rel' => $rel,
				'alt' => trim( (string) $img->getAttribute( 'alt' ) ),
			);
		}
		$body  = $doc->getElementsByTagName( 'body' )->item( 0 );
		$inner = '';
		if ( $body ) {
			foreach ( $body->childNodes as $child ) {
				$inner .= $doc->saveHTML( $child );
			}
		}
		$inner = trim( wp_kses_post( $inner ) );
		// Drop a heading that only repeats the item title; the player shows the slide title itself.
		$text = preg_replace( '#<(br|/p|/h[1-6]|/li|/div|/tr|/blockquote)[^>]*>#i', "$0\n", $inner );
		$text = html_entity_decode( wp_strip_all_tags( $text ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$text = trim( preg_replace( "/[ \t\x{00A0}]+/u", ' ', preg_replace( "/\s*\n\s*/", "\n", $text ) ) );

		$out['html'] = $inner;
		$out['text'] = $text;
		if ( mb_strlen( $text ) < 20 && ! $out['images'] ) {
			$out['reasons'][] = __( 'there is no readable text in the page', 'wic-tp' );
		}
		$out['reasons']     = array_values( array_unique( $out['reasons'] ) );
		$out['convertible'] = ! $out['reasons'];
		return $out;
	}

	/** Copy one package image into the media library. Returns the attachment URL, or ''. */
	private static function import_image( $abs, $alt, $parent_title ) {
		if ( ! is_file( $abs ) || ! in_array( self::ext( $abs ), self::MEDIA, true ) || false === @getimagesize( $abs ) ) { // phpcs:ignore
			return '';
		}
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
		$bits = wp_upload_bits( sanitize_file_name( basename( $abs ) ), null, (string) file_get_contents( $abs ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		if ( ! empty( $bits['error'] ) ) {
			return '';
		}
		$type = wp_check_filetype( $bits['file'] );
		$att  = wp_insert_attachment(
			array(
				'post_mime_type' => $type['type'],
				/* translators: %s: slide title */
				'post_title'     => sprintf( __( 'SCORM import: %s', 'wic-tp' ), $parent_title ),
				'post_status'    => 'inherit',
			),
			$bits['file'],
			0,
			true
		);
		if ( is_wp_error( $att ) ) {
			return '';
		}
		wp_update_attachment_metadata( $att, wp_generate_attachment_metadata( $att, $bits['file'] ) );
		if ( '' !== $alt ) {
			update_post_meta( $att, '_wp_attachment_image_alt', sanitize_text_field( $alt ) );
		}
		update_post_meta( $att, '_wic_scorm_source', 1 );
		return (string) wp_get_attachment_url( $att );
	}

	/* ------------------------------------------------------------------ */
	/* Import                                                             */
	/* ------------------------------------------------------------------ */

	/**
	 * The whole import: extract, read the manifest, build a WIC course package, create it.
	 * Returns array( course_id, report ) or WP_Error. On error the extracted files are removed.
	 */
	public static function import_zip( $zip_path, $opts = array() ) {
		$opts = wp_parse_args(
			$opts,
			array(
				'title'   => '',
				'agency'  => null,
				'convert' => true,
			)
		);
		$ex = self::extract( $zip_path );
		if ( is_wp_error( $ex ) ) {
			return $ex;
		}
		$dir = $ex['dir'];

		// The manifest belongs at the root; accept it one folder down (a common zipping mistake).
		$root = '';
		if ( ! is_file( $dir . '/imsmanifest.xml' ) ) {
			$found = glob( $dir . '/*/imsmanifest.xml' );
			if ( ! $found ) {
				self::delete_dir( $dir );
				return new WP_Error( 'wic_scorm_manifest', __( 'No imsmanifest.xml was found, so this is not a SCORM package.', 'wic-tp' ) );
			}
			$root = basename( dirname( $found[0] ) );
		}
		$man = self::parse_manifest( (string) file_get_contents( $dir . '/' . ( $root ? $root . '/' : '' ) . 'imsmanifest.xml' ), $root ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		if ( is_wp_error( $man ) ) {
			self::delete_dir( $dir );
			return $man;
		}
		$count = 0;
		foreach ( $man['organizations'] as $o ) {
			$count += count( $o['items'] );
		}
		if ( ! $count ) {
			self::delete_dir( $dir );
			return new WP_Error( 'wic_scorm_manifest', __( 'The manifest does not list anything to launch.', 'wic-tp' ) );
		}

		$report = array(
			'version'  => $man['version'],
			'package'  => $ex['slug'],
			'bytes'    => $ex['bytes'],
			'skipped'  => $ex['skipped'],
			'rows'     => array(),
			'warnings' => array(),
		);
		$course_title = $opts['title'] ? $opts['title'] : ( $man['title'] ? $man['title'] : __( 'Imported SCORM course', 'wic-tp' ) );
		$pkg          = array(
			'format'         => 'wic-course-package',
			'format_version' => 1,
			'course'         => array(
				'title'   => $course_title,
				'content' => $man['description'] ? '<p>' . esc_html( $man['description'] ) . '</p>' : '',
				'meta'    => array( '_wic_scorm_version' => $man['version'] ),
				'modules' => array(),
			),
		);
		$masteries = array();
		foreach ( $man['organizations'] as $oi => $org ) {
			$module = array(
				/* translators: %d: module number */
				'title'  => $org['title'] ? $org['title'] : ( count( $man['organizations'] ) > 1 ? sprintf( __( 'Part %d', 'wic-tp' ), $oi + 1 ) : $course_title ),
				'slides' => array(),
			);
			foreach ( $org['items'] as $item ) {
				$module['slides'][] = self::build_slide( $item, $ex['slug'], $dir, $man['version'], $opts['convert'], $module['title'], $report );
				if ( null !== $item['mastery'] ) {
					$masteries[] = $item['mastery'];
				}
			}
			$pkg['course']['modules'][] = $module;
		}
		// One mastery score across the package is the course's pass mark too, so certificates and cmi5 exports agree.
		if ( $masteries && 1 === count( array_unique( $masteries ) ) ) {
			$pkg['course']['meta']['_wic_pass_mark'] = (string) $masteries[0];
		}

		$res = WIC_Course_Package::import( $pkg, array( 'agency' => $opts['agency'], 'status' => 'draft' ) );
		if ( is_wp_error( $res ) ) {
			self::delete_dir( $dir );
			return $res;
		}
		$report['warnings'] = array_merge( $report['warnings'], $res['warnings'] );

		// Match report rows to the slides that were created, in the same order.
		$ids = array();
		foreach ( WIC_Content::children( $res['course_id'], 'wic_module' ) as $m ) {
			foreach ( get_posts( array( 'post_type' => 'wic_slide', 'post_parent' => $m->ID, 'post_status' => array( 'publish', 'draft' ), 'orderby' => array( 'menu_order' => 'ASC', 'ID' => 'ASC' ), 'posts_per_page' => -1, 'fields' => 'ids' ) ) as $sid ) {
				$ids[] = (int) $sid;
			}
		}
		foreach ( $report['rows'] as $i => $row ) {
			$report['rows'][ $i ]['slide'] = isset( $ids[ $i ] ) ? $ids[ $i ] : 0;
			$report['rows'][ $i ]['draft'] = isset( $ids[ $i ] ) && 'draft' === get_post_status( $ids[ $i ] );
		}
		// Kept out of the `_wic_` namespace on purpose, so the report never travels in a course package.
		update_post_meta( $res['course_id'], '_wicx_scorm_report', wp_slash( wp_json_encode( $report ) ) );
		update_post_meta( $res['course_id'], '_wicx_scorm_package', $ex['slug'] );

		$all                  = (array) get_option( self::OPT, array() );
		$all[ $ex['slug'] ] = array(
			'course'  => (int) $res['course_id'],
			'title'   => $course_title,
			'version' => $man['version'],
			'bytes'   => $ex['bytes'],
			'by'      => get_current_user_id(),
			'at'      => wic_now(),
		);
		update_option( self::OPT, $all, false );
		wic_audit( 'scorm_import', 'course', $res['course_id'], array( 'version' => $man['version'], 'slides' => count( $report['rows'] ), 'package' => $ex['slug'] ) );
		return array(
			'course_id' => (int) $res['course_id'],
			'report'    => $report,
		);
	}

	/** One manifest item → one slide in package format, plus its row in the import report. */
	private static function build_slide( $item, $slug, $dir, $version, $convert, $module_title, &$report ) {
		$rel_path = preg_replace( '/[?#].*$/', '', $item['href'] );
		$abs      = $dir . '/' . $rel_path;
		$ext      = self::ext( $rel_path );
		$is_html  = in_array( $ext, array( 'html', 'htm', 'xhtml' ), true );
		$row      = array(
			'module' => $module_title,
			'title'  => $item['title'],
			'href'   => $item['href'],
			'sco'    => $item['sco'],
			'mode'   => 'package',
			'reason' => '',
			'text'   => 0,
			'images' => 0,
		);
		$meta = array(
			'_wic_layout'         => self::LAYOUT,
			'_wic_scorm_pkg'      => $slug,
			'_wic_scorm_href'     => $item['href'],
			'_wic_scorm_version'  => $version,
			'_wic_scorm_sco'      => $item['sco'] ? '1' : '',
			'_wic_scorm_mastery'  => null === $item['mastery'] ? '' : (string) $item['mastery'],
			'_wic_scorm_launch'   => $item['launch_data'],
			'_wic_scorm_item'     => $item['identifier'],
		);
		if ( $item['seconds'] ) {
			$meta['_wic_seconds'] = (string) $item['seconds'];
		}
		$content = '';

		if ( ! is_file( $abs ) || false === self::resolve( '', $rel_path ) ) {
			$row['reason']        = __( 'the launch file is missing from the zip', 'wic-tp' );
			$report['warnings'][] = sprintf( __( '"%1$s": the launch file %2$s is missing from the package.', 'wic-tp' ), $item['title'], $rel_path );
		} elseif ( ! $is_html ) {
			$row['reason'] = __( 'the launch file is not a web page', 'wic-tp' );
		} else {
			$a           = self::analyse_html( (string) file_get_contents( $abs ), $rel_path ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			$row['text'] = mb_strlen( $a['text'] );
			// The words are ours either way: they feed the transcript, search and translation.
			$meta['_wic_script'] = $a['text'];
			if ( $a['convertible'] && $convert ) {
				$html   = $a['html'];
				$images = array();
				foreach ( $a['images'] as $img ) {
					if ( ! $img['rel'] ) {
						continue;
					}
					if ( ! in_array( self::ext( $img['rel'] ), self::MEDIA, true ) ) {
						$report['warnings'][] = sprintf( __( '"%1$s": %2$s was not copied to the media library (only PNG, JPEG, GIF and WebP are).', 'wic-tp' ), $item['title'], $img['rel'] );
						continue;
					}
					$url = self::import_image( $dir . '/' . $img['rel'], $img['alt'], $item['title'] );
					if ( ! $url ) {
						$report['warnings'][] = sprintf( __( '"%1$s": the image %2$s could not be imported.', 'wic-tp' ), $item['title'], $img['rel'] );
						continue;
					}
					$images[] = array( 'url' => $url, 'alt' => $img['alt'], 'src' => $img['src'] );
				}
				if ( 1 === count( $images ) && 1 === count( $a['images'] ) ) {
					// One picture: it becomes the slide image (lightbox, alt-text check) rather than inline.
					$html                   = preg_replace( '#<img[^>]*>#i', '', $html, 1 );
					$meta['_wic_layout']    = 'image';
					$meta['_wic_image_url'] = $images[0]['url'];
					$meta['_wic_image_alt'] = $images[0]['alt'];
				} else {
					$meta['_wic_layout'] = 'text';
					foreach ( $images as $im ) {
						$html = str_replace( array( 'src="' . $im['src'] . '"', "src='" . $im['src'] . "'" ), 'src="' . esc_url( $im['url'] ) . '"', $html );
					}
				}
				$content       = $html;
				$row['mode']   = 'native';
				$row['images'] = count( $images );
				foreach ( array( '_wic_scorm_pkg', '_wic_scorm_href', '_wic_scorm_sco', '_wic_scorm_mastery', '_wic_scorm_launch' ) as $k ) {
					unset( $meta[ $k ] );
				}
				if ( $item['sco'] && null !== $item['mastery'] ) {
					$report['warnings'][] = sprintf( __( '"%s" had a mastery score but no questions we could read; as native content it is complete once seen.', 'wic-tp' ), $item['title'] );
				}
			} else {
				$row['reason'] = $a['convertible'] ? __( 'conversion was switched off for this import', 'wic-tp' ) : implode( '; ', $a['reasons'] );
			}
		}
		$report['rows'][] = $row;
		return array(
			'title'   => $item['title'],
			'content' => $content,
			'status'  => 'publish',
			'meta'    => $meta,
		);
	}

	/* ------------------------------------------------------------------ */
	/* Serving package files                                              */
	/* ------------------------------------------------------------------ */

	/** A signed, expiring token naming the learner and slide. The file route needs nothing else. */
	public static function token( $user_id, $slide_id, $ttl = 43200 ) {
		$exp = time() + $ttl;
		$sig = substr( hash_hmac( 'sha256', (int) $user_id . '|' . (int) $slide_id . '|' . $exp, wp_salt( 'auth' ) . 'wic_scorm' ), 0, 32 );
		return (int) $user_id . '-' . (int) $slide_id . '-' . $exp . '-' . $sig;
	}

	public static function check_token( $token ) {
		if ( ! preg_match( '/^(\d+)-(\d+)-(\d+)-([a-f0-9]{32})$/', (string) $token, $m ) || (int) $m[3] < time() ) {
			return null;
		}
		$sig = substr( hash_hmac( 'sha256', $m[1] . '|' . $m[2] . '|' . $m[3], wp_salt( 'auth' ) . 'wic_scorm' ), 0, 32 );
		return hash_equals( $sig, $m[4] ) ? array( 'user' => (int) $m[1], 'slide' => (int) $m[2] ) : null;
	}

	public static function launch_url( $user_id, $slide_id ) {
		$slug = (string) get_post_meta( $slide_id, '_wic_scorm_pkg', true );
		$href = (string) get_post_meta( $slide_id, '_wic_scorm_href', true );
		if ( ! $slug || ! $href ) {
			return '';
		}
		$path = implode( '/', array_map( 'rawurlencode', explode( '/', preg_replace( '/[?#].*$/', '', $href ) ) ) );
		$qs   = preg_match( '/[?#].*$/', $href, $m ) ? $m[0] : '';
		return rest_url( WIC_Rest::NS . '/scorm/' . $slug . '/' . self::token( $user_id, $slide_id ) . '/' . $path ) . $qs;
	}

	public static function routes() {
		register_rest_route(
			WIC_Rest::NS,
			'/scorm/(?P<pkg>[a-z0-9]{8,40})/(?P<token>[0-9a-f-]{40,120})/(?P<path>.+)',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'serve' ),
				'permission_callback' => '__return_true', // The signed token is the permission; the frame has no cookies.
			)
		);
		register_rest_route(
			WIC_Rest::NS,
			'/scorm/commit',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'commit' ),
				'permission_callback' => array( 'WIC_Rest', 'can_learn' ),
				'args'                => array(
					'course' => array(
						'required'          => true,
						'sanitize_callback' => 'absint',
					),
					'slide'  => array(
						'required'          => true,
						'sanitize_callback' => 'absint',
					),
				),
			)
		);
	}

	private static function not_found() {
		status_header( 404 );
		header( 'Content-Type: text/plain; charset=utf-8' );
		echo 'Not found';
		exit;
	}

	/** GET /wic/v1/scorm/<pkg>/<token>/<path>: one package file, sandboxed. */
	public static function serve( WP_REST_Request $req ) {
		$tok = self::check_token( $req['token'] );
		$pkg = (string) $req['pkg'];
		if ( ! $tok || get_post_meta( $tok['slide'], '_wic_scorm_pkg', true ) !== $pkg ) {
			self::not_found();
		}
		$rel = self::safe_rel( rawurldecode( (string) $req['path'] ) );
		$ext = $rel ? self::ext( $rel ) : '';
		if ( ! $rel || ! isset( self::MIME[ $ext ] ) ) {
			self::not_found();
		}
		$base = realpath( self::base_dir() . '/' . $pkg );
		$file = realpath( self::base_dir() . '/' . $pkg . '/' . $rel );
		if ( ! $base || ! $file || 0 !== strpos( wp_normalize_path( $file ), trailingslashit( wp_normalize_path( $base ) ) ) || ! is_file( $file ) ) {
			self::not_found();
		}
		while ( ob_get_level() ) {
			ob_end_clean();
		}
		status_header( 200 );
		header( 'Content-Type: ' . self::MIME[ $ext ] );
		header( 'X-Content-Type-Options: nosniff' );
		// A unique origin for everything in the package, however the file is reached.
		header( 'Content-Security-Policy: sandbox allow-scripts allow-forms allow-popups allow-downloads' );
		header( 'Referrer-Policy: no-referrer' );
		header( 'Cache-Control: private, max-age=3600' );
		if ( in_array( $ext, array( 'html', 'htm', 'xhtml' ), true ) ) {
			echo self::inject( (string) file_get_contents( $file ), $tok['user'], $tok['slide'] ); // phpcs:ignore WordPress.Security.EscapeOutput, WordPress.WP.AlternativeFunctions -- author-supplied package page, sandboxed by CSP.
			exit;
		}
		header( 'Content-Length: ' . filesize( $file ) );
		readfile( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		exit;
	}

	/** Put the runtime (and this learner's saved data) at the very top of the page, before the SCO looks for an API. */
	private static function inject( $html, $user_id, $slide_id ) {
		$init   = array(
			'slide'   => (int) $slide_id,
			'version' => (string) get_post_meta( $slide_id, '_wic_scorm_version', true ),
			'origin'  => self::origin(),
			'data'    => self::initial_data( $user_id, $slide_id ),
		);
		$script = '<script>window.WIC_SCORM_INIT=' . wp_json_encode( $init, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES ) . ';</script>'
			. '<script src="' . esc_url( WIC_TP_URL . 'assets/js/scorm-shim.js?ver=' . WIC_TP_VERSION ) . '"></script>';
		if ( preg_match( '/<head[^>]*>/i', $html, $m, PREG_OFFSET_CAPTURE ) ) {
			$at = $m[0][1] + strlen( $m[0][0] );
			return substr( $html, 0, $at ) . $script . substr( $html, $at );
		}
		if ( preg_match( '/<html[^>]*>/i', $html, $m, PREG_OFFSET_CAPTURE ) ) {
			$at = $m[0][1] + strlen( $m[0][0] );
			return substr( $html, 0, $at ) . '<head>' . $script . '</head>' . substr( $html, $at );
		}
		return $script . $html;
	}

	private static function origin() {
		$p = wp_parse_url( home_url() );
		return $p['scheme'] . '://' . $p['host'] . ( isset( $p['port'] ) ? ':' . $p['port'] : '' );
	}

	/* ------------------------------------------------------------------ */
	/* Runtime data and records                                           */
	/* ------------------------------------------------------------------ */

	public static function state( $user_id, $slide_id, $run ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . wic_table( 'scorm_state' ) . ' WHERE user_id = %d AND slide_id = %d AND run = %d', $user_id, $slide_id, $run ) );
	}

	private static function course_of_slide( $slide_id ) {
		$module = (int) wp_get_post_parent_id( $slide_id );
		return $module ? (int) wp_get_post_parent_id( $module ) : 0;
	}

	/** What the SCO reads on LMSInitialize / Initialize: fixed learner values plus anything saved last time. */
	public static function initial_data( $user_id, $slide_id ) {
		$u       = get_userdata( $user_id );
		$course  = self::course_of_slide( $slide_id );
		$run     = $course ? WIC_Records::current_run( $user_id, $course ) : 1;
		$row     = self::state( $user_id, $slide_id, $run );
		$saved   = $row && $row->cmi ? (array) json_decode( $row->cmi, true ) : array();
		$version = (string) get_post_meta( $slide_id, '_wic_scorm_version', true );
		$mastery = (string) get_post_meta( $slide_id, '_wic_scorm_mastery', true );
		$launch  = (string) get_post_meta( $slide_id, '_wic_scorm_launch', true );
		$name    = $u ? trim( $u->last_name . ', ' . $u->first_name, ', ' ) : '';
		$name    = '' !== $name ? $name : ( $u ? $u->display_name : '' );
		$resume  = $row && ! empty( $saved['_suspended'] );
		if ( '2004' === $version ) {
			$fixed = array(
				'cmi.learner_id'           => (string) $user_id,
				'cmi.learner_name'         => $name,
				'cmi.credit'               => 'credit',
				'cmi.mode'                 => 'normal',
				'cmi.entry'                => $resume ? 'resume' : ( $row ? '' : 'ab-initio' ),
				'cmi.launch_data'          => $launch,
				'cmi.scaled_passing_score' => '' !== $mastery ? (string) round( (int) $mastery / 100, 2 ) : '',
				'cmi.completion_status'    => 'unknown',
				'cmi.success_status'       => 'unknown',
				'cmi.total_time'           => 'PT' . (int) ( isset( $saved['_total'] ) ? $saved['_total'] : 0 ) . 'S',
			);
		} else {
			$t     = (int) ( isset( $saved['_total'] ) ? $saved['_total'] : 0 );
			$fixed = array(
				'cmi.core.student_id'              => (string) $user_id,
				'cmi.core.student_name'            => $name,
				'cmi.core.credit'                  => 'credit',
				'cmi.core.lesson_mode'             => 'normal',
				'cmi.core.entry'                   => $resume ? 'resume' : ( $row ? '' : 'ab-initio' ),
				'cmi.core.lesson_status'           => 'not attempted',
				'cmi.launch_data'                  => $launch,
				'cmi.student_data.mastery_score'   => $mastery,
				'cmi.core.total_time'              => sprintf( '%04d:%02d:%02d', floor( $t / 3600 ), floor( $t / 60 ) % 60, $t % 60 ),
			);
		}
		$data = $fixed;
		foreach ( $saved as $k => $v ) {
			// Saved learner values win, except the ones only the LMS may set.
			if ( '_' !== $k[0] && ! in_array( $k, array( 'cmi.core.entry', 'cmi.entry', 'cmi.core.total_time', 'cmi.total_time', 'cmi.core.student_id', 'cmi.learner_id', 'cmi.core.student_name', 'cmi.learner_name', 'cmi.core.session_time', 'cmi.session_time', 'cmi.core.exit', 'cmi.exit' ), true ) ) {
				$data[ $k ] = (string) $v;
			}
		}
		return $data;
	}

	/** Normalise 1.2 and 2004 status fields to one of: not_attempted, incomplete, completed, passed, failed. Returns array( status, score|null ). */
	public static function derive( $data, $version, $mastery ) {
		$score = null;
		if ( '2004' === $version ) {
			if ( isset( $data['cmi.score.scaled'] ) && is_numeric( $data['cmi.score.scaled'] ) ) {
				$score = (int) round( (float) $data['cmi.score.scaled'] * 100 );
			} elseif ( isset( $data['cmi.score.raw'] ) && is_numeric( $data['cmi.score.raw'] ) ) {
				$min   = isset( $data['cmi.score.min'] ) && is_numeric( $data['cmi.score.min'] ) ? (float) $data['cmi.score.min'] : 0;
				$max   = isset( $data['cmi.score.max'] ) && is_numeric( $data['cmi.score.max'] ) ? (float) $data['cmi.score.max'] : 100;
				$score = $max > $min ? (int) round( ( (float) $data['cmi.score.raw'] - $min ) / ( $max - $min ) * 100 ) : null;
			}
			$c = isset( $data['cmi.completion_status'] ) ? $data['cmi.completion_status'] : 'unknown';
			$s = isset( $data['cmi.success_status'] ) ? $data['cmi.success_status'] : 'unknown';
			if ( 'unknown' === $s && null !== $score && '' !== $mastery ) {
				$s = $score >= (int) $mastery ? 'passed' : 'failed';
			}
			if ( 'failed' === $s ) {
				$status = 'failed';
			} elseif ( 'passed' === $s ) {
				$status = 'passed';
			} elseif ( 'completed' === $c ) {
				$status = 'completed';
			} elseif ( 'not attempted' === $c || 'unknown' === $c ) {
				$status = empty( $data ) ? 'not_attempted' : 'incomplete';
			} else {
				$status = 'incomplete';
			}
		} else {
			if ( isset( $data['cmi.core.score.raw'] ) && is_numeric( $data['cmi.core.score.raw'] ) ) {
				$min   = isset( $data['cmi.core.score.min'] ) && is_numeric( $data['cmi.core.score.min'] ) ? (float) $data['cmi.core.score.min'] : 0;
				$max   = isset( $data['cmi.core.score.max'] ) && is_numeric( $data['cmi.core.score.max'] ) && '' !== $data['cmi.core.score.max'] ? (float) $data['cmi.core.score.max'] : 100;
				$score = $max > $min ? (int) round( ( (float) $data['cmi.core.score.raw'] - $min ) / ( $max - $min ) * 100 ) : null;
			}
			$l = isset( $data['cmi.core.lesson_status'] ) ? $data['cmi.core.lesson_status'] : 'not attempted';
			// SCORM 1.2 RTE 3.4.4: with a mastery score, the LMS decides passed or failed from the score.
			if ( null !== $score && '' !== $mastery && in_array( $l, array( 'completed', 'passed', 'failed', 'incomplete' ), true ) ) {
				$l = $score >= (int) $mastery ? 'passed' : 'failed';
			}
			$map    = array(
				'passed'        => 'passed',
				'completed'     => 'completed',
				'failed'        => 'failed',
				'incomplete'    => 'incomplete',
				'browsed'       => 'completed',
				'not attempted' => 'not_attempted',
			);
			$status = isset( $map[ $l ] ) ? $map[ $l ] : 'incomplete';
		}
		return array( $status, null === $score ? null : max( 0, min( 100, $score ) ) );
	}

	/**
	 * POST /wic/v1/scorm/commit — the player relays what the SCO saved. Merges into this run's
	 * row, works out status and score, and marks the slide reached in the position record.
	 */
	public static function commit( WP_REST_Request $req ) {
		global $wpdb;
		$uid    = get_current_user_id();
		$course = (int) $req['course'];
		$slide  = (int) $req['slide'];
		$run    = WIC_Records::current_run( $uid, $course );
		$flat   = WIC_Records::learner_flat( $uid, $course, $run );
		if ( ! isset( $flat[ $slide ] ) || self::LAYOUT !== get_post_meta( $slide, '_wic_layout', true ) ) {
			return new WP_Error( 'wic_bad_slide', __( 'That activity is not part of this course.', 'wic-tp' ), array( 'status' => 400 ) );
		}
		$in = $req->get_param( 'data' );
		$in = is_array( $in ) ? $in : array();
		$row   = self::state( $uid, $slide, $run );
		$saved = $row && $row->cmi ? (array) json_decode( $row->cmi, true ) : array();
		$n     = 0;
		foreach ( $in as $k => $v ) {
			$k = (string) $k;
			if ( ++$n > 500 || ! preg_match( '/^(cmi|adl)\.[A-Za-z0-9_.]{1,200}$/', $k ) || ! is_scalar( $v ) ) {
				continue;
			}
			// suspend_data is 4 KB in 1.2 and 64 KB in 2004; nothing else needs more.
			$saved[ $k ] = substr( (string) $v, 0, false !== strpos( $k, 'suspend_data' ) ? 65536 : 4096 );
		}
		$version = (string) get_post_meta( $slide, '_wic_scorm_version', true );
		$exit    = isset( $in['cmi.core.exit'] ) ? $in['cmi.core.exit'] : ( isset( $in['cmi.exit'] ) ? $in['cmi.exit'] : null );
		if ( null !== $exit ) {
			$saved['_suspended'] = 'suspend' === $exit ? 1 : 0;
		}
		$session = isset( $in['cmi.core.session_time'] ) ? self::duration_seconds( $in['cmi.core.session_time'] ) : ( isset( $in['cmi.session_time'] ) ? self::duration_seconds( $in['cmi.session_time'] ) : 0 );
		if ( $session && $req->get_param( 'finished' ) ) {
			$saved['_total'] = (int) ( isset( $saved['_total'] ) ? $saved['_total'] : 0 ) + min( $session, DAY_IN_SECONDS );
		}
		list( $status, $score ) = self::derive(
			array_filter(
				$saved,
				function ( $k ) {
					return '_' !== $k[0];
				},
				ARRAY_FILTER_USE_KEY
			),
			$version,
			(string) get_post_meta( $slide, '_wic_scorm_mastery', true )
		);
		// Status only moves forward within a run: a SCO that re-sends "incomplete" after passing does not undo it.
		if ( $row && in_array( $row->status, array( 'completed', 'passed' ), true ) && ! in_array( $status, array( 'completed', 'passed', 'failed' ), true ) ) {
			$status = $row->status;
		}
		if ( null === $score && $row && null !== $row->score ) {
			$score = (int) $row->score;
		}
		$fields = array(
			'status'     => $status,
			'score'      => $score,
			'cmi'        => wp_json_encode( $saved ),
			'updated_at' => wic_now(),
		);
		if ( $row ) {
			$wpdb->update( wic_table( 'scorm_state' ), $fields, array( 'id' => $row->id ) );
		} else {
			$wpdb->insert(
				wic_table( 'scorm_state' ),
				$fields + array(
					'user_id'   => $uid,
					'course_id' => $course,
					'run'       => $run,
					'slide_id'  => $slide,
					'first_at'  => wic_now(),
				)
			);
		}
		if ( ! $row || $row->status !== $status ) {
			wic_audit( 'scorm_status', 'slide', $slide, array( 'user' => $uid, 'status' => $status, 'score' => $score ) );
		}
		// The position record: the activity counts as reached once it has been opened and saved.
		WIC_Records::touch( $uid, $course, $slide );
		return array(
			'ok'       => true,
			'status'   => $status,
			'score'    => $score,
			'done'     => in_array( $status, array( 'completed', 'passed' ), true ),
			'progress' => WIC_Records::progress_pct( $uid, $course, $run ),
		);
	}

	/** Player data for a package slide: the signed launch URL and where the learner is. */
	public static function player_slide( $slide, $sid, $uid, $course_id ) {
		if ( self::LAYOUT !== $slide['layout'] ) {
			return $slide;
		}
		$row              = self::state( $uid, $sid, WIC_Records::current_run( $uid, $course_id ) );
		$slide['package'] = array(
			'url'     => esc_url_raw( self::launch_url( $uid, $sid ) ),
			'version' => (string) get_post_meta( $sid, '_wic_scorm_version', true ),
			'status'  => $row ? $row->status : 'not_attempted',
			'score'   => $row && null !== $row->score ? (int) $row->score : null,
			'mastery' => (string) get_post_meta( $sid, '_wic_scorm_mastery', true ),
			'origin'  => self::origin(),
		);
		return $slide;
	}

	/** Package slides this learner has on this run. */
	private static function package_slides( $user_id, $course_id, $run ) {
		$out = array();
		foreach ( array_keys( WIC_Records::learner_flat( $user_id, $course_id, $run ) ) as $sid ) {
			if ( self::LAYOUT === get_post_meta( $sid, '_wic_layout', true ) && get_post_meta( $sid, '_wic_scorm_sco', true ) ) {
				$out[] = (int) $sid;
			}
		}
		return $out;
	}

	/** Completion is still decided on the server: an unfinished or failed SCO blocks it. */
	public static function evaluate( $result, $user_id, $course_id, $run ) {
		$scores = array();
		foreach ( self::package_slides( $user_id, $course_id, $run ) as $sid ) {
			$row = self::state( $user_id, $sid, $run );
			$url = wic_page_url( 'learn', array( 'course' => $course_id, 'slide' => $sid ) );
			if ( $row && null !== $row->score ) {
				$scores[] = (int) $row->score;
			}
			if ( $row && 'failed' === $row->status ) {
				$result['blockers'][] = array(
					/* translators: 1: activity title, 2: score, 3: needed */
					'label' => sprintf( __( 'Pass the activity "%1$s" (your score: %2$s%%, needed: %3$s%%).', 'wic-tp' ), get_the_title( $sid ), null === $row->score ? '–' : (int) $row->score, get_post_meta( $sid, '_wic_scorm_mastery', true ) ),
					'url'   => $url,
				);
			} elseif ( ! $row || ! in_array( $row->status, array( 'completed', 'passed' ), true ) ) {
				$result['blockers'][] = array(
					/* translators: %s: activity title */
					'label' => sprintf( __( 'Finish the activity "%s".', 'wic-tp' ), get_the_title( $sid ) ),
					'url'   => $url,
				);
			}
		}
		// Show the learner the score that will be recorded (see blend_score()).
		if ( $scores ) {
			$result['score'] = self::blended( $user_id, $course_id, $run, $scores );
		}
		return $result;
	}

	/** Each scored SCO counts like one default question (10 points); with no questions it is the SCO average. */
	private static function blended( $user_id, $course_id, $run, $scores ) {
		$got = 0;
		$max = 0;
		$ms  = array_filter( WIC_Records::module_scores( $user_id, $course_id, $run ), function ( $s ) { return empty( $s['pretest'] ); } ); // phpcs:ignore
		$as  = array_filter( $ms, function ( $s ) { return $s['assessment']; } ); // phpcs:ignore
		foreach ( ( $as ? $as : $ms ) as $s ) {
			$got += $s['got'];
			$max += $s['max'];
		}
		return (int) round( ( $got + array_sum( $scores ) / 10 ) / ( $max + 10 * count( $scores ) ) * 100 );
	}

	/**
	 * Fold SCO scores into the course score before the certificate is issued (priority 1).
	 * Each scored SCO counts like one default question (10 points) beside the course's own
	 * questions; a course with no questions takes the average of its SCO scores.
	 */
	public static function blend_score( $completion ) {
		global $wpdb;
		if ( 'online' !== $completion->source ) {
			return;
		}
		$scores = array();
		foreach ( self::package_slides( (int) $completion->user_id, (int) $completion->course_id, (int) $completion->run ) as $sid ) {
			$row = self::state( (int) $completion->user_id, $sid, (int) $completion->run );
			if ( $row && null !== $row->score ) {
				$scores[] = (int) $row->score;
			}
		}
		if ( ! $scores ) {
			return;
		}
		$score = self::blended( (int) $completion->user_id, (int) $completion->course_id, (int) $completion->run, $scores );
		$wpdb->update( wic_table( 'completions' ), array( 'score' => $score ), array( 'id' => $completion->id ) );
		$completion->score = $score; // Later listeners (certificate, xAPI) get the same object.
	}

	/* ------------------------------------------------------------------ */
	/* Screen                                                             */
	/* ------------------------------------------------------------------ */

	public static function views( $views ) {
		$views['scorm_import'] = array(
			'label'    => __( 'Import SCORM', 'wic-tp' ),
			'group'    => 'author',
			'cap'      => 'wic_manage_content',
			'callback' => array( __CLASS__, 'view' ),
			'order'    => 32,
		);
		return $views;
	}

	public static function messages( $m ) {
		$m['scorm_imported']   = __( 'The SCORM package was imported as a draft course. Check the report below, then review and publish it.', 'wic-tp' );
		$m['err_scorm_import'] = __( 'The SCORM package could not be imported.', 'wic-tp' );
		return $m;
	}

	public static function handle_import() {
		check_admin_referer( 'wic_scorm_import' );
		if ( ! current_user_can( 'wic_manage_content' ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'wic-tp' ), '', array( 'response' => 403 ) );
		}
		$uid    = get_current_user_id();
		$f      = isset( $_FILES['package'] ) ? $_FILES['package'] : null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		$limits = self::limits();
		$fail   = function ( $msg ) use ( $uid ) {
			set_transient( 'wic_scorm_error_' . $uid, $msg, 300 );
			WIC_Portal::back( 'scorm_import', 'err_scorm_import' );
		};
		if ( ! $f || ! empty( $f['error'] ) || empty( $f['tmp_name'] ) || ! is_uploaded_file( $f['tmp_name'] ) ) {
			$fail( __( 'Choose a .zip file. If you did, it may be larger than the server accepts.', 'wic-tp' ) );
		}
		if ( 'zip' !== strtolower( pathinfo( (string) $f['name'], PATHINFO_EXTENSION ) ) ) {
			$fail( __( 'A SCORM package is a .zip file.', 'wic-tp' ) );
		}
		if ( (int) $f['size'] > $limits['zip'] ) {
			$fail( sprintf( __( 'The file is larger than %s.', 'wic-tp' ), size_format( $limits['zip'] ) ) );
		}
		$fh    = fopen( $f['tmp_name'], 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$magic = $fh ? fread( $fh, 4 ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions
		if ( $fh ) {
			fclose( $fh ); // phpcs:ignore
		}
		if ( "PK\x03\x04" !== $magic ) {
			$fail( __( 'That file is not a zip.', 'wic-tp' ) );
		}
		$res = self::import_zip(
			$f['tmp_name'],
			array(
				'title'   => isset( $_POST['title'] ) ? sanitize_text_field( wp_unslash( $_POST['title'] ) ) : '',
				'agency'  => wic_user_agency_id( $uid ),
				'convert' => ! empty( $_POST['convert'] ),
			)
		);
		if ( is_wp_error( $res ) ) {
			$fail( $res->get_error_message() );
		}
		WIC_Portal::back( 'scorm_import', 'scorm_imported', array( 'course' => $res['course_id'] ) );
	}

	public static function view( $uid ) {
		$err = get_transient( 'wic_scorm_error_' . $uid );
		if ( $err ) {
			delete_transient( 'wic_scorm_error_' . $uid );
		}
		$course = isset( $_GET['course'] ) ? absint( $_GET['course'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification
		$report = $course && current_user_can( 'edit_post', $course ) ? json_decode( (string) get_post_meta( $course, '_wicx_scorm_report', true ), true ) : null;
		$limits = self::limits();
		?>
		<h2 class="wic-h"><?php esc_html_e( 'Import a SCORM package', 'wic-tp' ); ?></h2>
		<p class="wic-help"><?php esc_html_e( 'Upload a SCORM 1.2 or SCORM 2004 zip. It becomes a draft course: one module per organization in the package and one slide per lesson. Pages that are plain reading become our own slides — their text is searchable and can be translated, and their pictures go into the media library. Interactive lessons are kept as they are and play inside the lesson player, reporting completion and score to the learner\'s record.', 'wic-tp' ); ?></p>
		<?php if ( $err ) : ?>
			<div class="wic-notice wic-notice--err" role="alert"><p><?php echo esc_html( $err ); ?></p></div>
		<?php endif; ?>

		<?php if ( is_array( $report ) ) : ?>
			<?php self::report_html( $course, $report ); ?>
		<?php endif; ?>

		<section class="wic-section">
			<form method="post" enctype="multipart/form-data" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="wic-form wic-panel">
				<input type="hidden" name="action" value="wic_scorm_import">
				<?php wp_nonce_field( 'wic_scorm_import' ); ?>
				<div class="wic-field">
					<label for="wic-scorm-file"><?php esc_html_e( 'SCORM package (.zip)', 'wic-tp' ); ?></label>
					<input type="file" id="wic-scorm-file" name="package" accept=".zip,application/zip" required aria-describedby="wic-scorm-file-h">
					<p class="wic-help" id="wic-scorm-file-h"><?php echo esc_html( sprintf( __( 'Up to %1$s as a zip and %2$s once unzipped. Web pages, scripts, styles, images, audio, video, fonts and PDFs are kept; other file types are left out and listed in the report. A package containing server files (such as .php) is refused.', 'wic-tp' ), size_format( $limits['zip'] ), size_format( $limits['unzipped'] ) ) ); ?></p>
				</div>
				<div class="wic-field">
					<label for="wic-scorm-title"><?php esc_html_e( 'Course title (optional)', 'wic-tp' ); ?></label>
					<input type="text" id="wic-scorm-title" name="title" aria-describedby="wic-scorm-title-h">
					<p class="wic-help" id="wic-scorm-title-h"><?php esc_html_e( 'Leave empty to use the title in the package.', 'wic-tp' ); ?></p>
				</div>
				<label><input type="checkbox" name="convert" value="1" checked> <?php esc_html_e( 'Convert plain reading pages into our own slides (recommended)', 'wic-tp' ); ?></label>
				<p><button type="submit" class="wic-btn wic-btn--primary"><?php esc_html_e( 'Import', 'wic-tp' ); ?></button></p>
			</form>
		</section>
		<?php
		$all = array_reverse( (array) get_option( self::OPT, array() ), true );
		if ( $all ) :
			?>
			<section class="wic-section">
				<h3 class="wic-h3"><?php esc_html_e( 'Earlier imports', 'wic-tp' ); ?></h3>
				<div class="wic-table-wrap"><table class="wic-table">
					<thead><tr><th scope="col"><?php esc_html_e( 'Course', 'wic-tp' ); ?></th><th scope="col"><?php esc_html_e( 'SCORM', 'wic-tp' ); ?></th><th scope="col"><?php esc_html_e( 'Size', 'wic-tp' ); ?></th><th scope="col"><?php esc_html_e( 'Imported', 'wic-tp' ); ?></th><th scope="col"><?php esc_html_e( 'Report', 'wic-tp' ); ?></th></tr></thead>
					<tbody>
					<?php foreach ( array_slice( $all, 0, 25, true ) as $p ) : ?>
						<?php
						if ( ! get_post( $p['course'] ) || ! current_user_can( 'edit_post', $p['course'] ) ) {
							continue;
						}
						?>
						<tr>
							<td><?php echo esc_html( get_the_title( $p['course'] ) ); ?> <span class="wic-badge"><?php echo esc_html( get_post_status( $p['course'] ) ); ?></span></td>
							<td><?php echo esc_html( $p['version'] ); ?></td>
							<td><?php echo esc_html( size_format( (int) $p['bytes'] ) ); ?></td>
							<td><?php echo esc_html( wic_format_date( $p['at'] ) ); ?></td>
							<td><a href="<?php echo esc_url( wic_portal_url( 'scorm_import', array( 'course' => (int) $p['course'] ) ) ); ?>"><?php esc_html_e( 'View report', 'wic-tp' ); ?></a></td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table></div>
			</section>
			<?php
		endif;
	}

	private static function report_html( $course, $report ) {
		$native  = count( array_filter( $report['rows'], function ( $r ) { return 'native' === $r['mode']; } ) ); // phpcs:ignore
		$package = count( $report['rows'] ) - $native;
		$edit    = wic_portal_url( 'author_course', array( 'course' => $course ) );
		?>
		<section class="wic-section wic-panel" aria-labelledby="wic-scorm-report-h">
			<h3 class="wic-h3" id="wic-scorm-report-h"><?php echo esc_html( sprintf( __( 'Import report: %s', 'wic-tp' ), get_the_title( $course ) ) ); ?></h3>
			<div class="wic-stats">
				<div class="wic-stat"><strong><?php echo (int) $native; ?></strong> <span><?php esc_html_e( 'converted to our own slides', 'wic-tp' ); ?></span></div>
				<div class="wic-stat"><strong><?php echo (int) $package; ?></strong> <span><?php esc_html_e( 'kept as interactive packages', 'wic-tp' ); ?></span></div>
				<div class="wic-stat"><strong><?php echo esc_html( 'SCORM ' . $report['version'] ); ?></strong> <span><?php echo esc_html( size_format( (int) $report['bytes'] ) ); ?></span></div>
			</div>
			<p>
				<a class="wic-btn wic-btn--small" href="<?php echo esc_url( $edit ); ?>"><?php esc_html_e( 'Review and publish the course', 'wic-tp' ); ?></a>
				<a class="wic-btn wic-btn--small" href="<?php echo esc_url( wic_page_url( 'learn', array( 'course' => $course ) ) ); ?>"><?php esc_html_e( 'Open in the player', 'wic-tp' ); ?></a>
			</p>
			<p class="wic-help"><?php esc_html_e( 'The player opens a course once it is published.', 'wic-tp' ); ?></p>
			<div class="wic-table-wrap"><table class="wic-table">
				<thead><tr>
					<th scope="col"><?php esc_html_e( 'Module', 'wic-tp' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Slide', 'wic-tp' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Result', 'wic-tp' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Why', 'wic-tp' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Text kept', 'wic-tp' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Images', 'wic-tp' ); ?></th>
				</tr></thead>
				<tbody>
				<?php foreach ( $report['rows'] as $r ) : ?>
					<tr>
						<td><?php echo esc_html( $r['module'] ); ?></td>
						<td>
							<?php if ( ! empty( $r['slide'] ) ) : ?>
								<a href="<?php echo esc_url( wic_portal_url( 'author_slide', array( 'slide' => (int) $r['slide'] ) ) ); ?>"><?php echo esc_html( $r['title'] ); ?></a>
							<?php else : ?>
								<?php echo esc_html( $r['title'] ); ?>
							<?php endif; ?>
							<?php if ( ! empty( $r['draft'] ) ) : ?> <span class="wic-badge wic-badge--overdue"><?php esc_html_e( 'draft', 'wic-tp' ); ?></span><?php endif; ?>
							<br><code><?php echo esc_html( $r['href'] ); ?></code>
						</td>
						<td>
							<?php if ( 'native' === $r['mode'] ) : ?>
								<span class="wic-badge wic-badge--complete"><?php esc_html_e( 'Converted', 'wic-tp' ); ?></span>
							<?php else : ?>
								<span class="wic-badge wic-badge--in_progress"><?php esc_html_e( 'Kept as package', 'wic-tp' ); ?></span>
							<?php endif; ?>
						</td>
						<td><?php echo esc_html( $r['reason'] ? $r['reason'] : '—' ); ?></td>
						<td><?php echo esc_html( sprintf( _n( '%d character', '%d characters', (int) $r['text'], 'wic-tp' ), (int) $r['text'] ) ); ?></td>
						<td><?php echo (int) $r['images']; ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table></div>
			<?php if ( $report['warnings'] || $report['skipped'] ) : ?>
				<h4><?php esc_html_e( 'Things to check', 'wic-tp' ); ?></h4>
				<ul class="wic-list">
					<?php foreach ( $report['warnings'] as $w ) : ?>
						<li><?php echo esc_html( $w ); ?></li>
					<?php endforeach; ?>
					<?php if ( $report['skipped'] ) : ?>
						<li><?php echo esc_html( sprintf( __( 'Left out (file type not allowed): %s', 'wic-tp' ), implode( ', ', array_slice( $report['skipped'], 0, 30 ) ) . ( count( $report['skipped'] ) > 30 ? ' …' : '' ) ) ); ?></li>
					<?php endif; ?>
				</ul>
			<?php endif; ?>
			<p class="wic-help"><?php esc_html_e( 'Text from interactive packages is kept as the slide\'s narration script, so it appears in the transcript and search; a translation of it changes the transcript, not the package itself.', 'wic-tp' ); ?></p>
		</section>
		<?php
	}
}

add_action( 'wic_init', array( 'WIC_Scorm', 'init' ) );
