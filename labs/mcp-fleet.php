<?php

// A site in a fleet: the link between this site and a platform that runs many sites (Run WP).
//
// The platform never signs in as a WordPress user here. What it may do is narrow and named:
// see the calls waiting for approval and decide them (the same decision an administrator makes
// in the MCP tab). Each request is signed with the platform's Ed25519 key, whose public half
// was pinned on this site when an administrator paired it. Nothing here runs a tool: a decided
// call still has to be made again by the assistant, signed in as its own WordPress user.
//
// The signed string, agreed with the platform (v2, 2026-12-01):
//   v2.<site id>.<unix time>.<nonce>.<HTTP method>.<REST route>.<sha256 hex of the body>
// The site id is the one the platform gave this site at pairing. Without it (v1), a request
// signed for one site of a fleet was just as valid on every other site of that fleet.
// Headers: RunWP-Timestamp, RunWP-Nonce (32 to 64 hex), RunWP-Signature (base64), RunWP-Key-Id.
// The route is the REST route (/mwai/v1/mcp/fleet/approvals), not the URL: a site in a
// subfolder or with plain permalinks reaches it by a different address, and both sides must
// sign the same thing. Time within 300 seconds, each nonce once (remembered 10 minutes).
class Meow_MWAI_Labs_MCP_Fleet {
  public const OPTION = 'mwai_mcp_fleet';
  public const PLATFORM = 'https://runwp.ai';
  public const MAX_KEYS = 2;
  public const TOLERANCE = 300;
  public const NONCE_TTL = 10 * MINUTE_IN_SECONDS;
  private $namespace = 'mwai/v1';

  public function __construct() {
    add_action( 'rest_api_init', [ $this, 'rest_api_init' ] );
  }

  public function rest_api_init() {
    register_rest_route( $this->namespace, '/mcp/fleet/approvals', [
      'methods' => [ 'GET', 'POST' ],
      'permission_callback' => [ $this, 'is_platform' ],
      'callback' => [ $this, 'rest_approvals' ],
    ] );
    // The site's own administrator: pair, finish, change the access, leave.
    foreach ( [ 'status' => 'GET', 'start' => 'POST', 'finish' => 'POST', 'access' => 'POST', 'leave' => 'POST' ] as $step => $method ) {
      register_rest_route( $this->namespace, '/mcp/fleet/' . $step, [
        'methods' => $method,
        'permission_callback' => function () {
          return current_user_can( 'manage_options' );
        },
        'callback' => [ $this, 'rest_' . $step ],
      ] );
    }
  }

  #region The link
  // [ 'platform' => 'https://runwp.ai', 'keys' => [ [ 'id' => ..., 'public' => base64 ] ], 'paired_by' => user id, 'paired_at' => time ]
  public static function link(): ?array {
    $link = get_option( self::OPTION, null );
    return is_array( $link ) && !empty( $link['keys'] ) ? $link : null;
  }

  // Pins a platform key. The newest two are kept, so the platform can rotate: it signs with
  // the new key and names it, while the old one still works until the next rotation.
  public static function pin_key( string $platform, string $keyId, string $publicKey, int $userId ): bool {
    $raw = base64_decode( $publicKey, true );
    if ( $raw === false || strlen( $raw ) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES || !preg_match( '/^[A-Za-z0-9_-]{1,64}$/', $keyId ) ) {
      return false;
    }
    $link = self::link() ?: [ 'keys' => [] ];
    $keys = array_values( array_filter( $link['keys'], function ( $key ) use ( $keyId ) {
      return $key['id'] !== $keyId;
    } ) );
    $keys[] = [ 'id' => $keyId, 'public' => base64_encode( $raw ) ];
    update_option( self::OPTION, [
      'platform' => esc_url_raw( $platform ),
      'keys' => array_slice( $keys, -self::MAX_KEYS ),
      'paired_by' => $link['paired_by'] ?? $userId,
      'paired_at' => $link['paired_at'] ?? time(),
    ] + $link, false );
    return true;
  }

  public static function leave() {
    $link = get_option( self::OPTION, null );
    $oauth = Meow_MWAI_Labs_MCP_OAuth::instance();
    if ( is_array( $link ) && !empty( $link['client_id'] ) && $oauth ) {
      $oauth->revoke_connection( (string) $link['client_id'], (int) ( $link['paired_by'] ?? 0 ) );
    }
    delete_option( self::OPTION );
  }

  // What the platform may do through its connection: "read", "full", or null when the
  // connection was revoked or the administrator who paired the site is no longer one.
  public static function access(): ?string {
    $link = self::link();
    $oauth = Meow_MWAI_Labs_MCP_OAuth::instance();
    $userId = (int) ( $link['paired_by'] ?? 0 );
    if ( !$link || empty( $link['client_id'] ) || !$oauth || !$userId || !user_can( $userId, 'manage_options' ) ) {
      return null;
    }
    return $oauth->connection_access( (string) $link['client_id'], $userId );
  }

  // Where the platform lives. A filter, so a local copy of the platform can be used in tests.
  public static function platform(): string {
    return untrailingslashit( (string) apply_filters( 'mwai_fleet_platform', self::PLATFORM ) );
  }

  private static function base64url( string $raw ): string {
    return rtrim( strtr( base64_encode( $raw ), '+/', '-_' ), '=' );
  }

  // What the MCP tab shows. Never the keys or the tokens.
  public static function status(): array {
    $link = self::link();
    if ( !$link ) {
      return [ 'paired' => false, 'platform' => self::platform() ];
    }
    $user = get_userdata( (int) ( $link['paired_by'] ?? 0 ) );
    return [
      'paired' => true,
      'platform' => $link['platform'] ?? '',
      'fleet' => $link['fleet'] ?? '',
      'siteId' => $link['site_id'] ?? '',
      // Read from the connection itself, never kept beside it: Connections can change or
      // revoke it too. null = revoked there, the platform can no longer reach the site.
      'access' => self::access(),
      'pairedAt' => (int) ( $link['paired_at'] ?? 0 ),
      'pairedBy' => $user ? $user->display_name : '',
      'mine' => (int) ( $link['paired_by'] ?? 0 ) === get_current_user_id(),
    ];
  }
  #endregion

  #region Pairing (the administrator's side)
  // Pairing, agreed with the platform (2026-11-28):
  // 1. start: the browser goes to <platform>/pair with a state and the hash of a secret
  //    (the verifier) that never leaves this server until step 3.
  // 2. The person signs in there and confirms; the platform sends the browser back here with
  //    a one-time code and the state.
  // 3. finish: this server calls <platform>/api/pair with the code, the verifier and a
  //    connection made for this administrator, READ-ONLY. The platform answers with its
  //    public key, which is pinned. The code alone is useless without the verifier, so
  //    someone who only saw the browser's address cannot finish the pairing elsewhere.
  // Full access is a separate, explicit step on this site (rest_access): the site sets its
  // own ceiling, and a platform that was broken into cannot raise it.
  public function rest_status() {
    return new WP_REST_Response( [ 'success' => true ] + self::status(), 200 );
  }

  public function rest_start( WP_REST_Request $request ) {
    if ( !is_ssl() && strpos( home_url(), 'https://' ) !== 0 ) {
      return new WP_REST_Response( [ 'success' => false, 'message' => 'Pairing needs a site served over HTTPS.' ], 200 );
    }
    $state = bin2hex( random_bytes( 16 ) );
    $verifier = self::base64url( random_bytes( 32 ) );
    set_transient( 'mwai_fleet_pair_' . get_current_user_id(), [ 'state' => $state, 'verifier' => $verifier ], 10 * MINUTE_IN_SECONDS );
    $url = add_query_arg( array_map( 'rawurlencode', [
      'v' => '1',
      'site' => home_url(),
      'rest' => rest_url(),
      'return' => admin_url( 'admin.php?page=mwai_settings&nekoTab=mcp' ),
      'state' => $state,
      'challenge' => self::base64url( hash( 'sha256', $verifier, true ) ),
      'name' => get_bloginfo( 'name' ),
    ] ), self::platform() . '/pair' );
    return new WP_REST_Response( [ 'success' => true, 'url' => $url ], 200 );
  }

  public function rest_finish( WP_REST_Request $request ) {
    $params = $request->get_json_params();
    $code = (string) ( $params['code'] ?? '' );
    $state = (string) ( $params['state'] ?? '' );
    $userId = get_current_user_id();
    $pending = get_transient( 'mwai_fleet_pair_' . $userId );
    delete_transient( 'mwai_fleet_pair_' . $userId );
    $fail = function ( string $message ) {
      return new WP_REST_Response( [ 'success' => false, 'message' => $message ] + self::status(), 200 );
    };
    if ( !is_array( $pending ) || !preg_match( '/^[0-9a-f]{16,128}$/', $code ) || !hash_equals( (string) $pending['state'], $state ) ) {
      return $fail( 'This pairing has expired or was not started from here. Start again.' );
    }
    // Pairing again starts from nothing: the previous connection is revoked and its keys are
    // forgotten, so an older pairing (another administrator's, another fleet's) cannot linger.
    self::leave();
    $oauth = Meow_MWAI_Labs_MCP_OAuth::instance();
    $access = $oauth ? $oauth->mint_connection( $userId, 'Run WP', Meow_MWAI_Labs_MCP_OAuth::SCOPE_READ ) : null;
    if ( !$access ) {
      return $fail( 'Could not create the connection for the platform.' );
    }
    $response = wp_remote_post( self::platform() . '/api/pair', [
      'timeout' => 30,
      'headers' => [ 'Content-Type' => 'application/json' ],
      'body' => wp_json_encode( [ 'code' => $code, 'verifier' => $pending['verifier'], 'site' => home_url(), 'access' => $access ] ),
    ] );
    $answer = is_wp_error( $response ) ? null : json_decode( wp_remote_retrieve_body( $response ), true );
    $status = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
    $pinned = $status === 200 && is_array( $answer )
      && self::pin_key( self::platform(), (string) ( $answer['key_id'] ?? '' ), (string) ( $answer['public_key'] ?? '' ), $userId );
    $siteId = is_array( $answer ) ? sanitize_text_field( (string) ( $answer['site_id'] ?? '' ) ) : '';
    if ( $pinned && $siteId === '' ) {
      // Every request names the site it is for: a pairing without a site id could never be used.
      delete_option( self::OPTION );
      $pinned = false;
      $answer['error'] = 'the platform gave this site no id';
    }
    if ( !$pinned ) {
      // Nothing may outlive a pairing that did not complete: the platform may already hold the tokens.
      $oauth->revoke_connection( $access['client_id'], $userId );
      $reason = is_wp_error( $response ) ? $response->get_error_message() : ( is_array( $answer ) && !empty( $answer['error'] ) ? (string) $answer['error'] : 'HTTP ' . $status );
      return $fail( 'The platform did not accept the pairing: ' . sanitize_text_field( $reason ) );
    }
    $link = self::link();
    $link['client_id'] = $access['client_id'];
    $link['site_id'] = $siteId;
    $link['fleet'] = sanitize_text_field( (string) ( $answer['fleet'] ?? '' ) );
    update_option( self::OPTION, $link, false );
    return new WP_REST_Response( [ 'success' => true ] + self::status(), 200 );
  }

  // { full: true|false }. The same connection, read-only or allowed to make changes.
  public function rest_access( WP_REST_Request $request ) {
    $link = self::link();
    $oauth = Meow_MWAI_Labs_MCP_OAuth::instance();
    if ( !$link || empty( $link['client_id'] ) || !$oauth ) {
      return new WP_REST_Response( [ 'success' => false, 'message' => 'This site is not part of a fleet.' ] + self::status(), 200 );
    }
    $full = !empty( $request->get_json_params()['full'] );
    // Same rule as Connections: the platform acts as the administrator who paired the site,
    // so only that person may let it make changes. Anyone may take that back.
    if ( $full && (int) $link['paired_by'] !== get_current_user_id() ) {
      return new WP_REST_Response( [ 'success' => false, 'message' => 'Only the person who paired this site can allow changes.' ] + self::status(), 200 );
    }
    $oauth->set_connection_scope( (string) $link['client_id'], (int) $link['paired_by'], !$full );
    return new WP_REST_Response( [ 'success' => true ] + self::status(), 200 );
  }

  public function rest_leave() {
    self::leave();
    return new WP_REST_Response( [ 'success' => true ] + self::status(), 200 );
  }
  #endregion

  #region Signature
  // Why a request is not the platform's, or null when it is. Public and static so the pieces
  // that come later (jobs, recovery) check a request the same way.
  public static function refusal( WP_REST_Request $request ): ?string {
    $link = self::link();
    if ( !$link ) {
      return 'This site is not part of a fleet.';
    }
    // The platform acts through the connection of the administrator who paired the site. Once
    // that connection is revoked, or that person is no longer an administrator, nothing of the
    // link may keep working, signed or not.
    if ( self::access() === null ) {
      return 'This site no longer accepts the platform: its connection was revoked, or the person who paired it is no longer an administrator.';
    }
    $time = (string) $request->get_header( 'RunWP-Timestamp' );
    $nonce = (string) $request->get_header( 'RunWP-Nonce' );
    $signature = base64_decode( (string) $request->get_header( 'RunWP-Signature' ), true );
    $keyId = (string) $request->get_header( 'RunWP-Key-Id' );
    if ( !ctype_digit( $time ) || !preg_match( '/^[0-9a-f]{32,64}$/', $nonce ) || $signature === false
      || strlen( $signature ) !== SODIUM_CRYPTO_SIGN_BYTES ) {
      return 'The request is not signed.';
    }
    if ( abs( time() - (int) $time ) > self::TOLERANCE ) {
      return 'The signature is too old, or the clocks disagree.';
    }
    $public = null;
    foreach ( $link['keys'] as $key ) {
      // No key named: only acceptable while a single key is pinned.
      if ( $key['id'] === $keyId || ( $keyId === '' && count( $link['keys'] ) === 1 ) ) {
        $public = base64_decode( $key['public'], true );
      }
    }
    if ( !$public ) {
      return 'The signing key is not known to this site.';
    }
    $siteId = (string) ( $link['site_id'] ?? '' );
    if ( $siteId === '' ) {
      return 'This site was paired before requests named their site. Disconnect it and connect it again.';
    }
    $signed = implode( '.', [ 'v2', $siteId, $time, $nonce, strtoupper( $request->get_method() ), $request->get_route(), hash( 'sha256', (string) $request->get_body() ) ] );
    try {
      $valid = sodium_crypto_sign_verify_detached( $signature, $signed, $public );
    }
    catch ( Throwable $e ) {
      $valid = false;
    }
    if ( !$valid ) {
      return 'The signature does not match.';
    }
    // Checked last, so an unsigned request cannot burn nonces. Two identical requests landing
    // in the same instant could both pass this; what they ask for is decided once anyway
    // (see Approvals::decide), so a replay gains nothing.
    $seen = 'mwai_fleet_nonce_' . $nonce;
    if ( get_transient( $seen ) || !set_transient( $seen, 1, self::NONCE_TTL ) ) {
      return 'This request was already received.';
    }
    return null;
  }

  public function is_platform( WP_REST_Request $request ) {
    $refusal = self::refusal( $request );
    return $refusal === null ? true : new WP_Error( 'mwai_fleet_refused', $refusal, [ 'status' => 401 ] );
  }
  #endregion

  #region Approvals
  // GET: what waits for a decision. POST { key, approve }: decide one, then the list again.
  // A platform that may only look (the pairing starts that way) sees what waits, never the
  // arguments of the calls (they can hold content of the site), and decides nothing.
  public function rest_approvals( WP_REST_Request $request ) {
    $full = self::access() === 'full';
    $pending = function () use ( $full ) {
      return array_map( function ( $item ) use ( $full ) {
        // The summary is written from the arguments (a post's title, the SQL of a query): a
        // platform that may only look gets which tool waits and since when, nothing of the call.
        if ( !$full ) {
          unset( $item['args'], $item['summary'], $item['user'] );
        }
        return $item;
      }, Meow_MWAI_Labs_MCP_Approvals::pending() );
    };
    if ( $request->get_method() === 'POST' ) {
      if ( !$full ) {
        return new WP_REST_Response( [ 'success' => false, 'message' => 'This site only lets the platform look: an administrator must allow changes on the site before it can decide.',
          'pending' => $pending() ], 200 );
      }
      $params = $request->get_json_params();
      $key = sanitize_key( (string) ( $params['key'] ?? '' ) );
      $decided = $key !== '' && Meow_MWAI_Labs_MCP_Approvals::decide( $key, !empty( $params['approve'] ), 'platform' );
      if ( !$decided ) {
        return new WP_REST_Response( [ 'success' => false, 'message' => 'This request has expired or was already decided.', 'pending' => $pending() ], 200 );
      }
    }
    return new WP_REST_Response( [ 'success' => true, 'level' => Meow_MWAI_Labs_MCP_Approvals::level(), 'access' => $full ? 'full' : 'read', 'pending' => $pending() ], 200 );
  }
  #endregion
}
