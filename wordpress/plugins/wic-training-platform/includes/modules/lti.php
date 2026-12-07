<?php
/**
 * LTI 1.3 tool launch (#34): "lets our courses appear inside another system … with people
 * staying logged in." DECISION FIRST — off until agreed (`decision_lti`).
 *
 * IMPORTANT: written to the IMS LTI 1.3 Core / Security Framework specifications and tested
 * here only with locally generated keys and tokens, NOT against a real LMS. Run it end to end
 * with the agency's LMS (Moodle, Canvas, Blackboard, D2L …) before relying on it.
 *
 * Flow (resource link launch only; no Deep Linking, Names and Roles or Grade services yet):
 *  1. The LMS calls /wic/v1/lti/login (OIDC third-party login initiation) with iss,
 *     login_hint, target_link_uri and optionally lti_message_hint / client_id / deployment.
 *  2. We store a one-time state and nonce and send the browser to the platform's auth URL.
 *  3. The platform posts an id_token (a JWT) to /wic/v1/lti/launch. We check the RS256
 *     signature against the platform's published keys (JWKS, fetched and cached) or a key
 *     pasted in by the administrator, then iss, aud/azp, exp/iat, nonce (single use),
 *     deployment_id, message type and LTI version.
 *  4. The person is matched to an account: first by the LTI identity (issuer + subject) seen
 *     before, then by email. Unknown people get a learner account that is PENDING — the usual
 *     approval-before-they-get-in rule — unless the administrator marked the platform trusted.
 *     Supervisor, author and administrator accounts can never be opened this way.
 *  5. They are signed in and sent to the course: custom parameter course_id, else the
 *     resource-link mapping, else the platform's default course, else the portal.
 *
 * Staying logged in inside an LMS iframe depends on third-party cookies, which many browsers
 * block; LMS placements should be set to open in a new window.
 */

defined( 'ABSPATH' ) || exit;

add_filter(
	'wic_agency_defaults',
	function ( $d ) {
		$d['decision_lti'] = 0;
		return $d;
	}
);

add_filter(
	'wic_agency_fields',
	function ( $f ) {
		$f['decision_lti'] = array( __( 'Open courses from another learning system (LTI 1.3)', 'wic-tp' ), 'checkbox', __( 'Agree first: which LMS, and whether people it sends are trusted or still need approval. Not yet tested with a real LMS. Platforms are registered under Agency → LTI connections.', 'wic-tp' ) );
		return $f;
	}
);

class WIC_LTI {

	const OPT_PLATFORMS = 'wic_lti_platforms';
	const OPT_KEY       = 'wic_lti_tool_key';
	const CLAIM         = 'https://purl.imsglobal.org/spec/lti/claim/';
	const LEEWAY        = 60;

	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
		add_filter( 'wic_portal_views', array( __CLASS__, 'views' ) );
		add_filter( 'wic_flash_messages', array( __CLASS__, 'messages' ) );
		foreach ( array( 'lti_save', 'lti_delete', 'lti_keygen' ) as $a ) {
			add_action( 'admin_post_wic_' . $a, array( __CLASS__, $a ) );
		}
	}

	public static function enabled() {
		return (bool) (int) wic_setting( 'decision_lti' );
	}

	/* ------------------------------------------------------------------ */
	/* Platforms and keys                                                 */
	/* ------------------------------------------------------------------ */

	public static function platforms() {
		return (array) get_option( self::OPT_PLATFORMS, array() );
	}

	public static function platform( $id ) {
		$all = self::platforms();
		return isset( $all[ $id ] ) ? $all[ $id ] : null;
	}

	/** The platform for an issuer (and client ID, when the LMS sends one — one issuer can host several registrations). */
	public static function find_platform( $iss, $client_id = '' ) {
		foreach ( self::platforms() as $id => $p ) {
			if ( untrailingslashit( $p['issuer'] ) === untrailingslashit( (string) $iss ) && ( '' === (string) $client_id || $p['client_id'] === (string) $client_id ) ) {
				$p['id'] = $id;
				return $p;
			}
		}
		return null;
	}

	public static function b64url_encode( $s ) {
		return rtrim( strtr( base64_encode( $s ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
	}

	public static function b64url_decode( $s ) {
		$s = strtr( (string) $s, '-_', '+/' );
		return (string) base64_decode( $s . str_repeat( '=', ( 4 - strlen( $s ) % 4 ) % 4 ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
	}

	private static function der_len( $l ) {
		if ( $l < 128 ) {
			return chr( $l );
		}
		$s = ltrim( pack( 'N', $l ), "\0" );
		return chr( 0x80 | strlen( $s ) ) . $s;
	}

	/** A JWK's modulus and exponent as a PEM public key openssl can read (SubjectPublicKeyInfo, DER by hand). */
	public static function jwk_to_pem( $jwk ) {
		if ( empty( $jwk['n'] ) || empty( $jwk['e'] ) || ( isset( $jwk['kty'] ) && 'RSA' !== $jwk['kty'] ) ) {
			return '';
		}
		$int = function ( $b ) {
			$b = ltrim( $b, "\0" );
			if ( '' === $b || ord( $b[0] ) > 0x7f ) {
				$b = "\0" . $b;
			}
			return "\x02" . self::der_len( strlen( $b ) ) . $b;
		};
		$rsa  = $int( self::b64url_decode( $jwk['n'] ) ) . $int( self::b64url_decode( $jwk['e'] ) );
		$rsa  = "\x30" . self::der_len( strlen( $rsa ) ) . $rsa;
		$bits = "\x03" . self::der_len( strlen( $rsa ) + 1 ) . "\0" . $rsa;
		$alg  = "\x30\x0d\x06\x09\x2a\x86\x48\x86\xf7\x0d\x01\x01\x01\x05\x00";
		$spki = "\x30" . self::der_len( strlen( $alg . $bits ) ) . $alg . $bits;
		return "-----BEGIN PUBLIC KEY-----\n" . chunk_split( base64_encode( $spki ), 64, "\n" ) . "-----END PUBLIC KEY-----\n"; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
	}

	/**
	 * The platform's public keys as kid => PEM. A pasted key (PEM or a JWKS document) wins;
	 * otherwise the JWKS URL is fetched and cached for an hour. $refresh skips the cache, used
	 * once when a token names a key we have not seen (the platform rotated its keys).
	 */
	public static function platform_keys( $p, $refresh = false ) {
		$keys  = array();
		$paste = trim( (string) ( isset( $p['public_key'] ) ? $p['public_key'] : '' ) );
		if ( '' !== $paste ) {
			if ( false !== strpos( $paste, 'BEGIN PUBLIC KEY' ) ) {
				return array( '*' => $paste );
			}
			$doc = json_decode( $paste, true );
		} else {
			if ( empty( $p['jwks_url'] ) ) {
				return array();
			}
			$tkey = 'wic_lti_jwks_' . md5( $p['jwks_url'] );
			$doc  = $refresh ? false : get_transient( $tkey );
			if ( ! is_array( $doc ) ) {
				$res = wp_remote_get( $p['jwks_url'], array( 'timeout' => 10, 'redirection' => 2 ) );
				$doc = is_wp_error( $res ) || 200 !== (int) wp_remote_retrieve_response_code( $res ) ? null : json_decode( wp_remote_retrieve_body( $res ), true );
				if ( is_array( $doc ) ) {
					set_transient( $tkey, $doc, HOUR_IN_SECONDS );
				}
			}
		}
		$list = is_array( $doc ) && isset( $doc['keys'] ) ? $doc['keys'] : ( is_array( $doc ) && isset( $doc['n'] ) ? array( $doc ) : array() );
		foreach ( (array) $list as $i => $jwk ) {
			if ( isset( $jwk['use'] ) && 'sig' !== $jwk['use'] ) {
				continue;
			}
			$pem = self::jwk_to_pem( (array) $jwk );
			if ( $pem ) {
				$keys[ isset( $jwk['kid'] ) ? (string) $jwk['kid'] : '#' . $i ] = $pem;
			}
		}
		return $keys;
	}

	/** Our own key pair (for LTI services and platforms that require a tool JWKS). */
	public static function tool_key() {
		$k = get_option( self::OPT_KEY );
		return is_array( $k ) && ! empty( $k['private'] ) ? $k : null;
	}

	public static function generate_key() {
		if ( ! function_exists( 'openssl_pkey_new' ) ) {
			return false;
		}
		$args = array(
			'private_key_bits' => 2048,
			'private_key_type' => OPENSSL_KEYTYPE_RSA,
			'digest_alg'       => 'sha256',
		);
		$res  = openssl_pkey_new( $args );
		if ( ! $res ) {
			// Some PHP builds (Windows, WebAssembly) ship without an openssl.cnf; a minimal one is enough.
			$cnf = trailingslashit( get_temp_dir() ) . 'wic-openssl.cnf';
			file_put_contents( $cnf, "[req]\ndistinguished_name = dn\n[dn]\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			$args['config'] = $cnf;
			$res            = openssl_pkey_new( $args );
		}
		$private = '';
		if ( ! $res || ! openssl_pkey_export( $res, $private, null, isset( $args['config'] ) ? array( 'config' => $args['config'] ) : array() ) ) {
			$err = '';
			while ( $e = openssl_error_string() ) { // phpcs:ignore WordPress.CodeAnalysis.AssignmentInCondition
				$err .= $e . ' ';
			}
			update_option( 'wic_lti_key_error', substr( $err, 0, 500 ), false );
			return false;
		}
		$d = openssl_pkey_get_details( $res );
		update_option(
			self::OPT_KEY,
			array(
				'kid'     => wp_generate_password( 16, false, false ),
				'private' => $private, // Stored in wp_options, like other site secrets; never shown on screen.
				'public'  => $d['key'],
				'n'       => self::b64url_encode( $d['rsa']['n'] ),
				'e'       => self::b64url_encode( $d['rsa']['e'] ),
				'created' => wic_now(),
			),
			false
		);
		return true;
	}

	/* ------------------------------------------------------------------ */
	/* The JWT check                                                      */
	/* ------------------------------------------------------------------ */

	/**
	 * Verify an id_token for a platform. Returns the claims array or WP_Error (code says why).
	 * Nonce checking is the caller's job, because the expected nonce comes from the state.
	 */
	public static function verify_jwt( $jwt, $p, $now = null ) {
		$now   = null === $now ? time() : (int) $now;
		$parts = explode( '.', (string) $jwt );
		if ( 3 !== count( $parts ) ) {
			return new WP_Error( 'lti_format', 'Not a JWT' );
		}
		$head   = json_decode( self::b64url_decode( $parts[0] ), true );
		$claims = json_decode( self::b64url_decode( $parts[1] ), true );
		$sig    = self::b64url_decode( $parts[2] );
		if ( ! is_array( $head ) || ! is_array( $claims ) || '' === $sig ) {
			return new WP_Error( 'lti_format', 'Unreadable JWT' );
		}
		// Only RS256: never "none", never HS256 (which would let a public key act as a shared secret).
		if ( ! isset( $head['alg'] ) || 'RS256' !== $head['alg'] ) {
			return new WP_Error( 'lti_alg', 'Algorithm must be RS256' );
		}
		$kid  = isset( $head['kid'] ) ? (string) $head['kid'] : '';
		$keys = self::platform_keys( $p );
		if ( $kid && ! isset( $keys[ $kid ] ) && ! isset( $keys['*'] ) ) {
			$keys = self::platform_keys( $p, true );
		}
		if ( isset( $keys['*'] ) ) {
			$try = array( $keys['*'] );
		} elseif ( $kid ) {
			$try = isset( $keys[ $kid ] ) ? array( $keys[ $kid ] ) : array();
		} else {
			$try = array_values( $keys );
		}
		if ( ! $try ) {
			return new WP_Error( 'lti_key', 'No platform key for kid ' . $kid );
		}
		$ok = false;
		foreach ( $try as $pem ) {
			$pub = openssl_pkey_get_public( $pem );
			if ( $pub && 1 === openssl_verify( $parts[0] . '.' . $parts[1], $sig, $pub, OPENSSL_ALGO_SHA256 ) ) {
				$ok = true;
				break;
			}
		}
		if ( ! $ok ) {
			return new WP_Error( 'lti_signature', 'Signature does not verify' );
		}
		if ( ! isset( $claims['iss'] ) || untrailingslashit( (string) $claims['iss'] ) !== untrailingslashit( $p['issuer'] ) ) {
			return new WP_Error( 'lti_iss', 'Wrong issuer' );
		}
		$aud = isset( $claims['aud'] ) ? (array) $claims['aud'] : array();
		if ( ! in_array( $p['client_id'], $aud, true ) ) {
			return new WP_Error( 'lti_aud', 'Wrong audience' );
		}
		if ( count( $aud ) > 1 && ( ! isset( $claims['azp'] ) || $claims['azp'] !== $p['client_id'] ) ) {
			return new WP_Error( 'lti_azp', 'Several audiences and azp is not this tool' );
		}
		if ( empty( $claims['exp'] ) || (int) $claims['exp'] < $now - self::LEEWAY ) {
			return new WP_Error( 'lti_exp', 'Token expired' );
		}
		if ( empty( $claims['iat'] ) || (int) $claims['iat'] > $now + self::LEEWAY ) {
			return new WP_Error( 'lti_iat', 'Token issued in the future' );
		}
		$dep  = isset( $claims[ self::CLAIM . 'deployment_id' ] ) ? (string) $claims[ self::CLAIM . 'deployment_id' ] : '';
		$deps = array_filter( array_map( 'trim', preg_split( '/[\s,]+/', (string) $p['deployment_ids'] ) ) );
		if ( '' === $dep || ! in_array( $dep, $deps, true ) ) {
			return new WP_Error( 'lti_deployment', 'Unknown deployment' );
		}
		if ( ( isset( $claims[ self::CLAIM . 'message_type' ] ) ? $claims[ self::CLAIM . 'message_type' ] : '' ) !== 'LtiResourceLinkRequest' ) {
			return new WP_Error( 'lti_message', 'Only resource link launches are supported' );
		}
		if ( ( isset( $claims[ self::CLAIM . 'version' ] ) ? $claims[ self::CLAIM . 'version' ] : '' ) !== '1.3.0' ) {
			return new WP_Error( 'lti_version', 'LTI version must be 1.3.0' );
		}
		if ( empty( $claims['sub'] ) ) {
			return new WP_Error( 'lti_sub', 'Anonymous launches are not supported' );
		}
		return $claims;
	}

	/* ------------------------------------------------------------------ */
	/* Endpoints                                                          */
	/* ------------------------------------------------------------------ */

	public static function login_url() {
		return rest_url( WIC_Rest::NS . '/lti/login' );
	}

	public static function launch_url() {
		return rest_url( WIC_Rest::NS . '/lti/launch' );
	}

	public static function jwks_url() {
		return rest_url( WIC_Rest::NS . '/lti/jwks' );
	}

	public static function routes() {
		// The LMS and the learner's browser call these without a WordPress login; each checks its own proof.
		register_rest_route( WIC_Rest::NS, '/lti/login', array( 'methods' => array( 'GET', 'POST' ), 'callback' => array( __CLASS__, 'login' ), 'permission_callback' => '__return_true' ) );
		register_rest_route( WIC_Rest::NS, '/lti/launch', array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'launch' ), 'permission_callback' => '__return_true' ) );
		register_rest_route( WIC_Rest::NS, '/lti/jwks', array( 'methods' => 'GET', 'callback' => array( __CLASS__, 'jwks' ), 'permission_callback' => '__return_true' ) );
	}

	private static function refuse( $code, $msg, $status = 400 ) {
		wic_audit( 'lti_refused', 'user', 0, array( 'reason' => $code ) );
		wp_die( esc_html( $msg ), esc_html__( 'Course could not be opened', 'wic-tp' ), array( 'response' => $status ) );
	}

	public static function jwks() {
		$k = self::enabled() ? self::tool_key() : null;
		$keys = $k ? array( array( 'kty' => 'RSA', 'alg' => 'RS256', 'use' => 'sig', 'kid' => $k['kid'], 'n' => $k['n'], 'e' => $k['e'] ) ) : array();
		return new WP_REST_Response( array( 'keys' => $keys ), 200 );
	}

	/** Step 1–2: OIDC login initiation. */
	public static function login( WP_REST_Request $req ) {
		if ( ! self::enabled() ) {
			self::refuse( 'off', __( 'Opening courses from another learning system is not switched on for this agency.', 'wic-tp' ), 403 );
		}
		$iss    = (string) $req->get_param( 'iss' );
		$hint   = (string) $req->get_param( 'login_hint' );
		$target = esc_url_raw( (string) $req->get_param( 'target_link_uri' ) );
		$p      = self::find_platform( $iss, (string) $req->get_param( 'client_id' ) );
		if ( ! $p || '' === $hint ) {
			self::refuse( 'unknown_platform', __( 'This learning system is not registered with the training platform.', 'wic-tp' ) );
		}
		$dep = (string) $req->get_param( 'lti_deployment_id' );
		if ( '' !== $dep && ! in_array( $dep, array_filter( array_map( 'trim', preg_split( '/[\s,]+/', (string) $p['deployment_ids'] ) ) ), true ) ) {
			self::refuse( 'unknown_deployment', __( 'This learning system is not registered with the training platform.', 'wic-tp' ) );
		}
		$state = wp_generate_password( 32, false, false );
		$nonce = wp_generate_password( 32, false, false );
		set_transient(
			'wic_lti_state_' . $state,
			array(
				'platform' => $p['id'],
				'nonce'    => $nonce,
				'target'   => $target,
			),
			10 * MINUTE_IN_SECONDS
		);
		// Bind the state to this browser where cookies allow it (an LMS iframe may block this; see launch()).
		if ( ! headers_sent() ) {
			setcookie(
				'wic_lti_state',
				$state,
				array(
					'expires'  => time() + 600,
					'path'     => '/',
					'secure'   => is_ssl(),
					'httponly' => true,
					'samesite' => is_ssl() ? 'None' : 'Lax',
				)
			);
		}
		$args = array(
			'scope'         => 'openid',
			'response_type' => 'id_token',
			'response_mode' => 'form_post',
			'prompt'        => 'none',
			'client_id'     => $p['client_id'],
			'redirect_uri'  => self::launch_url(),
			'login_hint'    => $hint,
			'state'         => $state,
			'nonce'         => $nonce,
		);
		if ( null !== $req->get_param( 'lti_message_hint' ) ) {
			$args['lti_message_hint'] = (string) $req->get_param( 'lti_message_hint' );
		}
		$to = $p['auth_url'] . ( false === strpos( $p['auth_url'], '?' ) ? '?' : '&' ) . http_build_query( $args, '', '&', PHP_QUERY_RFC3986 );
		wp_redirect( $to ); // phpcs:ignore WordPress.Security.SafeRedirect -- the registered platform's own login URL.
		exit;
	}

	/** Step 3–5: the id_token launch. */
	public static function launch( WP_REST_Request $req ) {
		if ( ! self::enabled() ) {
			self::refuse( 'off', __( 'Opening courses from another learning system is not switched on for this agency.', 'wic-tp' ), 403 );
		}
		$state = preg_replace( '/[^A-Za-z0-9]/', '', (string) $req->get_param( 'state' ) );
		$saved = $state ? get_transient( 'wic_lti_state_' . $state ) : false;
		delete_transient( 'wic_lti_state_' . $state ); // Single use, whatever happens next.
		if ( ! is_array( $saved ) ) {
			self::refuse( 'state', __( 'This launch has expired or was already used. Open the course again from your learning system.', 'wic-tp' ) );
		}
		$cookie = isset( $_COOKIE['wic_lti_state'] ) ? preg_replace( '/[^A-Za-z0-9]/', '', wp_unslash( $_COOKIE['wic_lti_state'] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		if ( '' !== $cookie && ! hash_equals( $cookie, $state ) ) {
			self::refuse( 'state_cookie', __( 'This launch was started in a different browser window. Open the course again from your learning system.', 'wic-tp' ) );
		}
		$p = self::platform( $saved['platform'] );
		if ( ! $p ) {
			self::refuse( 'unknown_platform', __( 'This learning system is not registered with the training platform.', 'wic-tp' ) );
		}
		$p['id']  = $saved['platform'];
		$claims   = self::verify_jwt( (string) $req->get_param( 'id_token' ), $p );
		if ( is_wp_error( $claims ) ) {
			wic_audit( 'lti_refused', 'user', 0, array( 'reason' => $claims->get_error_code(), 'platform' => $p['id'] ) );
			wp_die( esc_html__( 'The learning system\'s sign-in could not be verified. Please try again, or ask your administrator to check the LTI connection.', 'wic-tp' ), esc_html__( 'Course could not be opened', 'wic-tp' ), array( 'response' => 401 ) );
		}
		if ( empty( $claims['nonce'] ) || ! hash_equals( (string) $saved['nonce'], (string) $claims['nonce'] ) ) {
			self::refuse( 'nonce', __( 'The learning system\'s sign-in could not be verified. Please try again.', 'wic-tp' ), 401 );
		}
		$nkey = 'wic_lti_nonce_' . md5( $p['issuer'] . '|' . $claims['nonce'] );
		if ( get_transient( $nkey ) ) {
			self::refuse( 'replay', __( 'This launch was already used. Open the course again from your learning system.', 'wic-tp' ), 401 );
		}
		set_transient( $nkey, 1, max( 60, (int) $claims['exp'] - time() + self::LEEWAY ) );
		if ( $cookie && ! headers_sent() ) {
			setcookie( 'wic_lti_state', '', time() - 3600, '/' );
		}

		$uid = self::match_user( $claims, $p );
		if ( is_wp_error( $uid ) ) {
			$status = 'pending' === $uid->get_error_code() ? 200 : 403;
			wp_die( esc_html( $uid->get_error_message() ), esc_html__( 'Training portal', 'wic-tp' ), array( 'response' => $status ) );
		}

		$course = self::resolve_course( $claims, $p );
		if ( $course && ! WIC_Records::active_assignment( $uid, $course ) && ! WIC_Records::latest_completion( $uid, $course ) ) {
			WIC_Records::assign( $uid, $course, 'lti' );
		}
		wp_set_current_user( $uid );
		wp_set_auth_cookie( $uid, false );
		wic_audit(
			'lti_launch',
			'course',
			$course,
			array(
				'user'     => $uid,
				'platform' => $p['id'],
				'link'     => isset( $claims[ self::CLAIM . 'resource_link' ]['id'] ) ? sanitize_text_field( $claims[ self::CLAIM . 'resource_link' ]['id'] ) : '',
			)
		);
		wp_safe_redirect( $course ? wic_page_url( 'learn', array( 'course' => $course ) ) : wic_page_url( 'portal' ) );
		exit;
	}

	/** The account for this LTI person, or WP_Error with a message the person can read. */
	public static function match_user( $claims, $p ) {
		$lid   = md5( untrailingslashit( $p['issuer'] ) . '|' . $claims['sub'] );
		$found = get_users(
			array(
				'meta_key'   => 'wic_lti_id',
				'meta_value' => $lid,
				'number'     => 1,
				'fields'     => 'ID',
			)
		);
		$user  = $found ? get_userdata( (int) $found[0] ) : null;
		$email = isset( $claims['email'] ) ? sanitize_email( (string) $claims['email'] ) : '';
		if ( ! $user && is_email( $email ) ) {
			$user = get_user_by( 'email', $email );
		}
		$agency = isset( $p['agency'] ) ? (int) $p['agency'] : 0;
		if ( $user ) {
			$elevated = user_can( $user, 'wic_view_team' ) || user_can( $user, 'wic_manage_content' ) || user_can( $user, 'manage_options' ) || user_can( $user, 'wic_manage_people' ) || user_can( $user, 'wic_manage_settings' );
			if ( $elevated ) {
				return new WP_Error( 'elevated', __( 'This account cannot be opened from another system. Please sign in to the training portal directly.', 'wic-tp' ) );
			}
			if ( wic_user_agency_id( $user->ID ) !== $agency ) {
				return new WP_Error( 'agency', __( 'This account belongs to a different agency. Please sign in to the training portal directly.', 'wic-tp' ) );
			}
			$status = wic_user_status( $user->ID );
			if ( 'pending' === $status ) {
				return new WP_Error( 'pending', __( 'Your account is waiting for approval. You will get an email when it is approved; then open the course again.', 'wic-tp' ) );
			}
			if ( 'active' !== $status ) {
				return new WP_Error( 'inactive', __( 'This account is not active. Please contact your supervisor.', 'wic-tp' ) );
			}
			if ( ! in_array( $lid, (array) get_user_meta( $user->ID, 'wic_lti_id' ), true ) ) {
				add_user_meta( $user->ID, 'wic_lti_id', $lid );
			}
			return (int) $user->ID;
		}
		if ( ! is_email( $email ) ) {
			return new WP_Error( 'noemail', __( 'Your learning system did not send an email address, so an account could not be matched. Ask your administrator to share email addresses with this tool.', 'wic-tp' ) );
		}
		$first = isset( $claims['given_name'] ) ? sanitize_text_field( $claims['given_name'] ) : '';
		$last  = isset( $claims['family_name'] ) ? sanitize_text_field( $claims['family_name'] ) : '';
		if ( '' === $first && isset( $claims['name'] ) ) {
			$first = sanitize_text_field( $claims['name'] );
		}
		if ( class_exists( 'WIC_People' ) ) {
			$id = WIC_People::create_user( $email, $first ? $first : current( explode( '@', $email ) ), $last, 'wic_learner' );
		} else {
			$id = wp_insert_user( array( 'user_login' => sanitize_user( current( explode( '@', $email ) ) . wp_rand( 100, 999 ), true ), 'user_email' => $email, 'user_pass' => wp_generate_password( 32, true, true ), 'first_name' => $first, 'last_name' => $last, 'role' => 'wic_learner' ) );
			$id = is_wp_error( $id ) ? 0 : (int) $id;
		}
		if ( ! $id ) {
			return new WP_Error( 'create', __( 'Your account could not be created. Please contact your administrator.', 'wic-tp' ) );
		}
		update_user_meta( $id, 'wic_agency_id', $agency );
		update_user_meta( $id, 'wic_reports_to', 0 );
		add_user_meta( $id, 'wic_lti_id', $lid );
		update_user_meta( $id, 'wic_lti_provisioned', wic_now() );
		if ( ! empty( $p['trusted'] ) ) {
			update_user_meta( $id, 'wic_status', 'active' );
			wic_audit( 'register', 'user', $id, array( 'via' => 'lti', 'platform' => $p['id'], 'trusted' => 1 ) );
			return (int) $id;
		}
		// The usual rule: nobody gets in before someone approves them.
		update_user_meta( $id, 'wic_status', 'pending' );
		delete_user_meta( $id, 'wic_approved_at' );
		wic_audit( 'register', 'user', $id, array( 'via' => 'lti', 'platform' => $p['id'] ) );
		if ( class_exists( 'WIC_Registration' ) ) {
			foreach ( WIC_Registration::approvers_for( $id ) as $approver ) {
				/* translators: 1: email, 2: LMS name */
				WIC_Notify::event( $approver, 'approval_waiting', $id, sprintf( __( '%1$s opened a course from %2$s and is waiting for approval.', 'wic-tp' ), $email, $p['name'] ), true );
			}
		}
		return new WP_Error( 'pending', __( 'Your account has been created and is waiting for approval. You will get an email when it is approved; then open the course again.', 'wic-tp' ) );
	}

	/** custom course_id, then the resource-link map, then the platform default. Only published courses of the platform's agency. */
	public static function resolve_course( $claims, $p ) {
		$custom = isset( $claims[ self::CLAIM . 'custom' ] ) && is_array( $claims[ self::CLAIM . 'custom' ] ) ? $claims[ self::CLAIM . 'custom' ] : array();
		$link   = isset( $claims[ self::CLAIM . 'resource_link' ]['id'] ) ? (string) $claims[ self::CLAIM . 'resource_link' ]['id'] : '';
		$try    = array();
		if ( ! empty( $custom['course_id'] ) ) {
			$try[] = absint( $custom['course_id'] );
		}
		$map = self::parse_links( isset( $p['links'] ) ? $p['links'] : '' );
		if ( $link && isset( $map[ $link ] ) ) {
			$try[] = $map[ $link ];
		}
		$try[] = isset( $p['course'] ) ? (int) $p['course'] : 0;
		foreach ( $try as $cid ) {
			if ( ! $cid || 'wic_course' !== get_post_type( $cid ) || 'publish' !== get_post_status( $cid ) ) {
				continue;
			}
			if ( class_exists( 'WIC_Agencies' ) && method_exists( 'WIC_Agencies', 'course_visible' ) && ! WIC_Agencies::course_visible( $cid, isset( $p['agency'] ) ? (int) $p['agency'] : 0 ) ) {
				continue;
			}
			return (int) $cid;
		}
		return 0;
	}

	/** "resource_link_id = course ID", one per line. */
	public static function parse_links( $text ) {
		$map = array();
		foreach ( preg_split( '/\r\n|\r|\n/', (string) $text ) as $line ) {
			if ( preg_match( '/^\s*(\S+)\s*[=:,]\s*(\d+)\s*$/', $line, $m ) ) {
				$map[ $m[1] ] = (int) $m[2];
			}
		}
		return $map;
	}

	/* ------------------------------------------------------------------ */
	/* Admin screen                                                       */
	/* ------------------------------------------------------------------ */

	private static function guard( $nonce ) {
		check_admin_referer( $nonce );
		if ( ! current_user_can( 'wic_manage_settings' ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'wic-tp' ), '', array( 'response' => 403 ) );
		}
	}

	public static function lti_save() {
		self::guard( 'wic_lti_save' );
		$all = self::platforms();
		$id  = isset( $_POST['id'] ) ? sanitize_key( wp_unslash( $_POST['id'] ) ) : '';
		if ( ! $id || ! isset( $all[ $id ] ) ) {
			$id = 'p' . strtolower( wp_generate_password( 8, false, false ) );
		}
		$t = function ( $k ) {
			return isset( $_POST[ $k ] ) ? sanitize_text_field( wp_unslash( $_POST[ $k ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- guard() above.
		};
		$u = function ( $k ) {
			return isset( $_POST[ $k ] ) ? esc_url_raw( trim( wp_unslash( $_POST[ $k ] ) ), array( 'https', 'http' ) ) : ''; // phpcs:ignore
		};
		$p = array(
			'name'           => $t( 'name' ),
			'issuer'         => untrailingslashit( $u( 'issuer' ) ),
			'client_id'      => $t( 'client_id' ),
			'deployment_ids' => $t( 'deployment_ids' ),
			'auth_url'       => $u( 'auth_url' ),
			'jwks_url'       => $u( 'jwks_url' ),
			'public_key'     => isset( $_POST['public_key'] ) ? trim( sanitize_textarea_field( wp_unslash( $_POST['public_key'] ) ) ) : '',
			'trusted'        => empty( $_POST['trusted'] ) ? 0 : 1,
			'agency'         => isset( $_POST['agency'] ) ? absint( $_POST['agency'] ) : wic_current_agency_id(),
			'course'         => isset( $_POST['course'] ) ? absint( $_POST['course'] ) : 0,
			'links'          => isset( $_POST['links'] ) ? sanitize_textarea_field( wp_unslash( $_POST['links'] ) ) : '',
			'updated'        => wic_now(),
		);
		if ( ! $p['issuer'] || ! $p['client_id'] || ! $p['deployment_ids'] || ! $p['auth_url'] || ( ! $p['jwks_url'] && ! $p['public_key'] ) ) {
			WIC_Portal::back( 'lti', 'err_lti_fields' );
		}
		$all[ $id ] = $p;
		update_option( self::OPT_PLATFORMS, $all, false );
		wic_audit( 'lti_platform_saved', 'settings', 0, array( 'platform' => $id, 'issuer' => $p['issuer'], 'trusted' => $p['trusted'] ) );
		WIC_Portal::back( 'lti', 'saved' );
	}

	public static function lti_delete() {
		self::guard( 'wic_lti_delete' );
		$all = self::platforms();
		$id  = isset( $_POST['id'] ) ? sanitize_key( wp_unslash( $_POST['id'] ) ) : '';
		unset( $all[ $id ] );
		update_option( self::OPT_PLATFORMS, $all, false );
		wic_audit( 'lti_platform_deleted', 'settings', 0, array( 'platform' => $id ) );
		WIC_Portal::back( 'lti', 'lti_deleted' );
	}

	public static function lti_keygen() {
		self::guard( 'wic_lti_keygen' );
		$ok = self::generate_key();
		wic_audit( 'lti_key_generated', 'settings', 0, array( 'ok' => $ok ? 1 : 0 ) );
		WIC_Portal::back( 'lti', $ok ? 'lti_key' : 'err_lti_key' );
	}

	public static function messages( $m ) {
		$m['lti_deleted']    = __( 'The learning system was removed. Launches from it are now refused.', 'wic-tp' );
		$m['lti_key']        = __( 'A new tool key pair was generated. Give the platform the new key set URL if it asks for one.', 'wic-tp' );
		$m['err_lti_key']    = __( 'The key pair could not be generated: this server\'s OpenSSL is not available.', 'wic-tp' );
		$m['err_lti_fields'] = __( 'Issuer, client ID, deployment ID, login URL and either a key set URL or a public key are all needed.', 'wic-tp' );
		return $m;
	}

	public static function views( $views ) {
		$views['lti'] = array(
			'label'    => __( 'LTI connections', 'wic-tp' ),
			'group'    => 'agency',
			'cap'      => 'wic_manage_settings',
			'callback' => array( __CLASS__, 'view' ),
			'order'    => 82,
		);
		return $views;
	}

	public static function view( $uid ) {
		$post    = esc_url( admin_url( 'admin-post.php' ) );
		$key     = self::tool_key();
		$edit_id = isset( $_GET['edit'] ) ? sanitize_key( wp_unslash( $_GET['edit'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$edit    = $edit_id ? self::platform( $edit_id ) : null;
		$courses = get_posts( array( 'post_type' => 'wic_course', 'post_status' => 'publish', 'posts_per_page' => -1, 'orderby' => 'title', 'order' => 'ASC' ) );
		$agencies = class_exists( 'WIC_Agencies' ) ? WIC_Agencies::all() : array();
		$v       = function ( $k, $d = '' ) use ( $edit ) {
			return $edit && isset( $edit[ $k ] ) ? $edit[ $k ] : $d;
		};
		?>
		<h2 class="wic-h"><?php esc_html_e( 'LTI connections', 'wic-tp' ); ?></h2>
		<p class="wic-help"><?php esc_html_e( 'Let another learning system (LMS) open our courses with LTI 1.3. People arrive signed in; someone new gets a learner account that still needs approval, unless you mark their system as trusted. Supervisor and administrator accounts can never be opened this way.', 'wic-tp' ); ?></p>
		<?php if ( ! self::enabled() ) : ?>
			<div class="wic-notice wic-notice--warn"><p><?php esc_html_e( 'Off: every launch is refused until the "Open courses from another learning system (LTI 1.3)" decision is switched on in agency settings.', 'wic-tp' ); ?></p></div>
		<?php endif; ?>
		<div class="wic-notice wic-notice--warn"><p><?php esc_html_e( 'Not yet tested with a real LMS. Run a launch end to end with the agency\'s LMS before relying on it, and set the LMS link to open in a new window.', 'wic-tp' ); ?></p></div>

		<section class="wic-section wic-panel">
			<h3 class="wic-h3"><?php esc_html_e( 'Give these to the LMS administrator', 'wic-tp' ); ?></h3>
			<dl class="wic-dl">
				<dt><?php esc_html_e( 'Login initiation URL', 'wic-tp' ); ?></dt><dd><code><?php echo esc_html( self::login_url() ); ?></code></dd>
				<dt><?php esc_html_e( 'Redirect / launch URL', 'wic-tp' ); ?></dt><dd><code><?php echo esc_html( self::launch_url() ); ?></code></dd>
				<dt><?php esc_html_e( 'Target link URI', 'wic-tp' ); ?></dt><dd><code><?php echo esc_html( self::launch_url() ); ?></code></dd>
				<dt><?php esc_html_e( 'Tool key set (JWKS) URL', 'wic-tp' ); ?></dt><dd><code><?php echo esc_html( self::jwks_url() ); ?></code></dd>
				<dt><?php esc_html_e( 'Custom parameter to open one course', 'wic-tp' ); ?></dt><dd><code>course_id=123</code></dd>
			</dl>
			<p class="wic-help">
				<?php
				echo $key
					? esc_html( sprintf( __( 'Tool key pair created %1$s (key ID %2$s). The private key is stored on the server and never shown.', 'wic-tp' ), wic_format_date( $key['created'] ), $key['kid'] ) )
					: esc_html__( 'No tool key pair yet. Plain course launches do not need one; some LMSs ask for the tool key set URL anyway.', 'wic-tp' );
				?>
			</p>
			<form method="post" action="<?php echo $post; // phpcs:ignore ?>" class="wic-inline-form">
				<input type="hidden" name="action" value="wic_lti_keygen"><?php wp_nonce_field( 'wic_lti_keygen' ); ?>
				<button type="submit" class="wic-btn wic-btn--small"><?php echo $key ? esc_html__( 'Replace the key pair', 'wic-tp' ) : esc_html__( 'Generate a key pair', 'wic-tp' ); ?></button>
			</form>
		</section>

		<section class="wic-section">
			<h3 class="wic-h3"><?php esc_html_e( 'Registered learning systems', 'wic-tp' ); ?></h3>
			<?php if ( ! self::platforms() ) : ?>
				<p class="wic-empty"><?php esc_html_e( 'None yet.', 'wic-tp' ); ?></p>
			<?php else : ?>
				<div class="wic-table-wrap"><table class="wic-table">
					<thead><tr><th scope="col"><?php esc_html_e( 'Name', 'wic-tp' ); ?></th><th scope="col"><?php esc_html_e( 'Issuer', 'wic-tp' ); ?></th><th scope="col"><?php esc_html_e( 'Client ID', 'wic-tp' ); ?></th><th scope="col"><?php esc_html_e( 'New people', 'wic-tp' ); ?></th><th scope="col"><?php esc_html_e( 'Default course', 'wic-tp' ); ?></th><th scope="col"><span class="screen-reader-text"><?php esc_html_e( 'Actions', 'wic-tp' ); ?></span></th></tr></thead>
					<tbody>
					<?php foreach ( self::platforms() as $id => $p ) : ?>
						<tr>
							<td><?php echo esc_html( $p['name'] ? $p['name'] : $id ); ?></td>
							<td><code><?php echo esc_html( $p['issuer'] ); ?></code></td>
							<td><code><?php echo esc_html( $p['client_id'] ); ?></code></td>
							<td><?php echo ! empty( $p['trusted'] ) ? esc_html__( 'Trusted — let straight in', 'wic-tp' ) : esc_html__( 'Need approval', 'wic-tp' ); ?></td>
							<td><?php echo $p['course'] ? esc_html( get_the_title( $p['course'] ) ) : '—'; ?></td>
							<td>
								<a class="wic-btn wic-btn--small" href="<?php echo esc_url( wic_portal_url( 'lti', array( 'edit' => $id ) ) ); ?>"><?php esc_html_e( 'Edit', 'wic-tp' ); ?></a>
								<form method="post" action="<?php echo $post; // phpcs:ignore ?>" class="wic-inline-form">
									<input type="hidden" name="action" value="wic_lti_delete"><input type="hidden" name="id" value="<?php echo esc_attr( $id ); ?>"><?php wp_nonce_field( 'wic_lti_delete' ); ?>
									<button type="submit" class="wic-btn wic-btn--small"><?php esc_html_e( 'Remove', 'wic-tp' ); ?></button>
								</form>
							</td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table></div>
			<?php endif; ?>
		</section>

		<section class="wic-section">
			<form method="post" action="<?php echo $post; // phpcs:ignore ?>" class="wic-form wic-panel">
				<h3 class="wic-h3"><?php echo $edit ? esc_html__( 'Edit learning system', 'wic-tp' ) : esc_html__( 'Register a learning system', 'wic-tp' ); ?></h3>
				<input type="hidden" name="action" value="wic_lti_save"><?php wp_nonce_field( 'wic_lti_save' ); ?>
				<input type="hidden" name="id" value="<?php echo esc_attr( $edit ? $edit_id : '' ); ?>">
				<div class="wic-field"><label for="wic-lti-name"><?php esc_html_e( 'Name', 'wic-tp' ); ?></label><input type="text" id="wic-lti-name" name="name" value="<?php echo esc_attr( $v( 'name' ) ); ?>" placeholder="<?php esc_attr_e( 'e.g. State LMS (Moodle)', 'wic-tp' ); ?>"></div>
				<div class="wic-field"><label for="wic-lti-iss"><?php esc_html_e( 'Issuer (platform ID)', 'wic-tp' ); ?></label><input type="url" id="wic-lti-iss" name="issuer" required value="<?php echo esc_attr( $v( 'issuer' ) ); ?>" placeholder="https://lms.example.gov"></div>
				<div class="wic-field"><label for="wic-lti-cid"><?php esc_html_e( 'Client ID', 'wic-tp' ); ?></label><input type="text" id="wic-lti-cid" name="client_id" required value="<?php echo esc_attr( $v( 'client_id' ) ); ?>"></div>
				<div class="wic-field"><label for="wic-lti-dep"><?php esc_html_e( 'Deployment ID(s)', 'wic-tp' ); ?></label><input type="text" id="wic-lti-dep" name="deployment_ids" required value="<?php echo esc_attr( $v( 'deployment_ids' ) ); ?>" aria-describedby="wic-lti-dep-h"><p class="wic-help" id="wic-lti-dep-h"><?php esc_html_e( 'Comma separated. Launches from any other deployment are refused.', 'wic-tp' ); ?></p></div>
				<div class="wic-field"><label for="wic-lti-auth"><?php esc_html_e( 'Platform authentication (login) URL', 'wic-tp' ); ?></label><input type="url" id="wic-lti-auth" name="auth_url" required value="<?php echo esc_attr( $v( 'auth_url' ) ); ?>"></div>
				<div class="wic-field"><label for="wic-lti-jwks"><?php esc_html_e( 'Platform key set (JWKS) URL', 'wic-tp' ); ?></label><input type="url" id="wic-lti-jwks" name="jwks_url" value="<?php echo esc_attr( $v( 'jwks_url' ) ); ?>" aria-describedby="wic-lti-jwks-h"><p class="wic-help" id="wic-lti-jwks-h"><?php esc_html_e( 'Fetched when needed and kept for an hour.', 'wic-tp' ); ?></p></div>
				<div class="wic-field"><label for="wic-lti-pk"><?php esc_html_e( 'Or: platform public key', 'wic-tp' ); ?></label><textarea id="wic-lti-pk" name="public_key" rows="4" class="code" aria-describedby="wic-lti-pk-h"><?php echo esc_textarea( $v( 'public_key' ) ); ?></textarea><p class="wic-help" id="wic-lti-pk-h"><?php esc_html_e( 'A PEM public key or a JWKS document. When filled in, it is used instead of the key set URL.', 'wic-tp' ); ?></p></div>
				<?php if ( $agencies ) : ?>
					<div class="wic-field"><label for="wic-lti-ag"><?php esc_html_e( 'Agency', 'wic-tp' ); ?></label>
						<select id="wic-lti-ag" name="agency">
							<option value="0"><?php echo esc_html( WIC_Agencies::label( 0 ) ); ?></option>
							<?php foreach ( $agencies as $a ) : ?>
								<option value="<?php echo (int) $a->id; ?>" <?php selected( (int) $v( 'agency', wic_current_agency_id() ), (int) $a->id ); ?>><?php echo esc_html( $a->name ); ?></option>
							<?php endforeach; ?>
						</select>
					</div>
				<?php endif; ?>
				<div class="wic-field"><label for="wic-lti-course"><?php esc_html_e( 'Default course', 'wic-tp' ); ?></label>
					<select id="wic-lti-course" name="course">
						<option value="0"><?php esc_html_e( '— The portal home page —', 'wic-tp' ); ?></option>
						<?php foreach ( $courses as $c ) : ?>
							<option value="<?php echo (int) $c->ID; ?>" <?php selected( (int) $v( 'course', 0 ), $c->ID ); ?>><?php echo esc_html( $c->post_title ); ?></option>
						<?php endforeach; ?>
					</select>
				</div>
				<div class="wic-field"><label for="wic-lti-links"><?php esc_html_e( 'Resource links to courses', 'wic-tp' ); ?></label><textarea id="wic-lti-links" name="links" rows="3" class="code" aria-describedby="wic-lti-links-h"><?php echo esc_textarea( $v( 'links' ) ); ?></textarea><p class="wic-help" id="wic-lti-links-h"><?php esc_html_e( 'One per line: resource_link_id = course ID. Used when the link has no course_id custom parameter.', 'wic-tp' ); ?></p></div>
				<label><input type="checkbox" name="trusted" value="1" <?php checked( (int) $v( 'trusted', 0 ), 1 ); ?>> <?php esc_html_e( 'Trusted: new people from this system are let straight in, without approval', 'wic-tp' ); ?></label>
				<p><button type="submit" class="wic-btn wic-btn--primary"><?php esc_html_e( 'Save', 'wic-tp' ); ?></button></p>
			</form>
		</section>
		<?php
	}
}

add_action( 'wic_init', array( 'WIC_LTI', 'init' ) );
