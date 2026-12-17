<?php

// Params for the chatbot (front and server)
define( 'MWAI_CHATBOT_FRONT_PARAMS', [ 'id', 'customId', 'aiName', 'userName', 'guestName', 'aiAvatar', 'userAvatar', 'guestAvatar', 'aiAvatarUrl', 'userAvatarUrl', 'guestAvatarUrl', 'textSend', 'textClear', 'imageUpload', 'fileUpload', 'multiUpload', 'maxUploads', 'fileUploads', 'fileSearch', 'allowedMimeTypes', 'mode', 'textInputPlaceholder', 'textEmptyHint', 'textInputMaxLength', 'textCompliance', 'startSentence', 'localMemory', 'themeId', 'window', 'icon', 'iconText', 'iconTextDelay', 'iconTextDuration', 'iconTextOnce', 'iconAlt', 'iconPosition', 'iconSize', 'centerOpen', 'width', 'maxHeight', 'openDelay', 'iconBubble', 'windowAnimation', 'fullscreen', 'copyButton', 'pdfButton', 'documentButton', 'speech', 'headerSubtitle', 'popupTitle', 'containerType', 'headerType', 'messagesType', 'inputType', 'footerType', 'talkMode' ] );

define( 'MWAI_CHATBOT_SERVER_PARAMS', [ 'id', 'envId', 'scope', 'mode', 'contentAware', 'context', 'startSentence', 'embeddingsEnvId', 'embeddingsIndex', 'embeddingsNamespace', 'assistantId', 'instructions', 'resolution', 'voice', 'talkMode', 'model', 'temperature', 'maxTokens', 'contextMaxLength', 'maxResults', 'apiKey', 'functions', 'mcpServers', 'tools', 'historyStrategy', 'previousResponseId', 'parentBotId', 'crossSite', 'promptId', 'promptVariables', 'reasoningEffort', 'verbosity' ] );

// Params for the discussions (front and server)
define( 'MWAI_DISCUSSIONS_FRONT_PARAMS', [ 'themeId', 'textNewChat' ] );
define( 'MWAI_DISCUSSIONS_SERVER_PARAMS', [ 'customId' ] );

class Meow_MWAI_Modules_Chatbot {
  private $core = null;
  private $namespace = 'mwai-ui/v1';
  private $siteWideChatId = null;
  // Popup chatbots rendered during this request, so wp_footer can tell whether they collide.
  private $renderedPopups = [];
  private $renderedInline = [];
  // Posts whose content is being rendered right now (a stack, since the_content can nest).
  private $renderingPosts = [];

  public function __construct() {
    global $mwai_core;
    $this->core = $mwai_core;
    $this->siteWideChatId = $this->core->get_option( 'botId' );

    add_shortcode( 'mwai_chatbot', [ $this, 'chat_shortcode' ] );
    // Blocks render at priority 9 and shortcodes at 11, so these wrap both.
    add_filter( 'the_content', [ $this, 'content_render_start' ], 0 );
    add_filter( 'the_content', [ $this, 'content_render_end' ], PHP_INT_MAX );
    add_action( 'rest_api_init', [ $this, 'rest_api_init' ] );
    // Late, so every shortcode in the content and the site-wide injection have all run.
    add_action( 'wp_footer', [ $this, 'warn_about_stacked_popups' ], 99 );
    add_action( 'wp_enqueue_scripts', [ $this, 'register_scripts' ] );
    add_action( 'admin_enqueue_scripts', [ $this, 'register_scripts' ] );
    if ( $this->core->get_option( 'chatbot_discussions' ) ) {
      add_shortcode( 'mwai_discussions', [ $this, 'chatbot_discussions' ] );
    }
  }

  public function register_scripts() {
    // Load JS
    $physical_file = trailingslashit( MWAI_PATH ) . 'app/chatbot.js';
    $cache_buster = file_exists( $physical_file ) ? filemtime( $physical_file ) : MWAI_VERSION;
    wp_register_script( 'mwai_chatbot', trailingslashit( MWAI_URL )
        . 'app/chatbot.js', [ 'wp-element', 'wp-i18n' ], $cache_buster, false );

    // Actual loading of the scripts
    $hasSiteWideChat = $this->siteWideChatId && $this->siteWideChatId !== 'none';

    if ( is_admin() ) {
      // In the admin, the chatbot widget and its theme CSS are only needed for the
      // preview on AI Engine's own screens. Loading them on every admin page pushed
      // the frontend theme stylesheets into the block-editor iframe, which WordPress
      // warns about ("added to the iframe incorrectly"), so scope them to our pages.
      $current_screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
      $is_ai_engine_page = $current_screen && strpos( $current_screen->id, 'mwai' ) !== false;
      if ( $is_ai_engine_page ) {
        $this->enqueue_scripts( null );
      }
      return;
    }

    $hasSiteWideChat = $hasSiteWideChat && !$this->is_page_builder_preview();
    $hasSiteWideChat = apply_filters( 'mwai_chatbot_sitewide_enabled', $hasSiteWideChat, $this->siteWideChatId );

    if ( $hasSiteWideChat ) {
      $bot = $this->core->get_chatbot( $this->siteWideChatId );
      $themeId = ( $bot && isset( $bot['themeId'] ) ) ? $bot['themeId'] : null;
      $this->enqueue_scripts( $themeId );
      // Chatbot Injection
      add_action( 'wp_footer', [ $this, 'inject_chat' ] );
    }
  }

  // Page builders edit the real front-end page (in an iframe), so wp_footer runs there too and the
  // site-wide chatbot floated over the editor and its preview (Divi 5, 2026-12).
  private function is_page_builder_preview() {
    if ( function_exists( 'et_core_is_fb_enabled' ) && et_core_is_fb_enabled() ) {
      return true;
    }
    // Divi (et_fb, et_pb_preview), Elementor, Beaver Builder, Bricks, Oxygen.
    foreach ( [ 'et_fb', 'et_pb_preview', 'elementor-preview', 'fl_builder', 'bricks', 'ct_builder' ] as $arg ) {
      if ( isset( $_GET[$arg] ) ) {
        return true;
      }
    }
    return false;
  }

  public function enqueue_scripts( $themeId = null ) {
    wp_enqueue_script( 'mwai_chatbot' );
    if ( $this->core->get_option( 'syntax_highlight' ) ) {
      wp_enqueue_script( 'mwai_highlight' );
    }
    if ( $themeId ) {
      $this->core->enqueue_theme( $themeId );
    }
    else {
      $this->core->enqueue_themes();
    }
  }

  /**
   * Helper method to create REST responses with automatic token refresh
   *
   * @param array $data The response data
   * @param int $status HTTP status code
   * @return WP_REST_Response
   */
  protected function create_rest_response( $data, $status = 200 ) {
    // Always check if we need to provide a new nonce
    $current_nonce = $this->core->get_nonce( true );
    $request_nonce = isset( $_SERVER['HTTP_X_WP_NONCE'] ) ? $_SERVER['HTTP_X_WP_NONCE'] : null;

    // Check if nonce is approaching expiration (WordPress nonces last 12-24 hours)
    // We'll refresh if the nonce is older than 10 hours to be safe
    $should_refresh = false;

    if ( $request_nonce ) {
      // Try to determine the age of the nonce
      // WordPress uses a tick system where each tick is 12 hours
      // If we're in the second half of the nonce's life, refresh it
      $time = time();
      $nonce_tick = wp_nonce_tick();

      // Verify if the nonce is still valid but getting old
      $verify = wp_verify_nonce( $request_nonce, 'wp_rest' );
      if ( $verify === 2 ) {
        // Nonce is valid but was generated 12-24 hours ago
        $should_refresh = true;
        // Log will be written when token is included in response
      }
    }

    // If the nonce has changed or should be refreshed, include the new one
    if ( $should_refresh || ( $request_nonce && $current_nonce !== $request_nonce ) ) {
      $data['new_token'] = $current_nonce;

      // Log if server debug mode is enabled
      if ( $this->core->get_option( 'server_debug_mode' ) ) {
        error_log( '[AI Engine] Token refresh: Nonce refreshed (12-24 hours old)' );
      }
    }

    return new WP_REST_Response( $data, $status );
  }

  public function rest_api_init() {
    register_rest_route( $this->namespace, '/chats/submit', [
      'methods' => 'POST',
      'callback' => [ $this, 'rest_chat' ],
      'permission_callback' => [ $this->core, 'check_rest_nonce' ]
    ] );
  }

  public function basics_security_check( $botId, $customId, $newMessage, $newFileId, $newFileIds = [] ) {
    if ( !$botId && !$customId ) {
      Meow_MWAI_Logging::warn( 'The query was rejected - no botId nor id was specified.' );
      return false;
    }

    // An empty message is acceptable when files are attached (single or multi upload).
    if ( $newFileId || !empty( $newFileIds ) ) {
      return true;
    }

    // Handle null or convert to string for strlen
    $messageStr = $newMessage === null ? '' : (string) $newMessage;
    $length = strlen( $messageStr );
    if ( $length < 1 ) {
      Meow_MWAI_Logging::warn( 'The query was rejected - message was too short.' );
      return false;
    }
    return true;
  }

  public function build_final_res( $botId, $newMessage, $newFileId, $params, $reply, $images, $actions, $usage, $responseId = null, $resetResponseId = false ) {
    $filterParams = [
      'step' => 'reply',
      'botId' => $botId,
      'reply' => $reply,
      'images' => $images,
      'newMessage' => $newMessage,
      'newFileId' => $newFileId,
      'params' => $params,
      'usage' => $usage,
      'messages' => $params['messages'] ?? [],
      'isNewConversation' => empty( $params['messages'] ) || count( $params['messages'] ) <= 1,
    ];
    $actions = apply_filters( 'mwai_chatbot_actions', $actions, $filterParams );
    $blocks = apply_filters( 'mwai_chatbot_blocks', [], $filterParams );
    $shortcuts = apply_filters( 'mwai_chatbot_shortcuts', [], $filterParams );
    $actions = $this->sanitize_actions( $actions );
    $blocks = $this->sanitize_blocks( $blocks );
    $shortcuts = $this->sanitize_shortcuts( $shortcuts );
    $shortcuts = $this->prepare_shortcuts_for_client( $shortcuts, $botId );
    $result = [
      'success' => true,
      'reply' => $reply,
      'images' => $images,
      'actions' => $actions,
      'shortcuts' => $shortcuts,
      'blocks' => $blocks,
      'usage' => $usage
    ];

    // Proof that this text came from this chatbot, for the Listen button (premium/speech.php).
    if ( $this->core->speech ) {
      $speechToken = $this->core->speech->reply_token( $botId, $params['customId'] ?? null, $reply );
      if ( $speechToken ) {
        $result['speechToken'] = $speechToken;
      }
    }

    // Add response ID if available
    if ( !empty( $responseId ) ) {
      $result['responseId'] = $responseId;
    }
    // Tell the client to forget the id it was chaining on. An absent responseId is not
    // enough of a signal: the client keeps its previous one, which is a valid id, so the
    // provider would accept it and silently resume from BEFORE this turn, losing the
    // user's last message from the model's view. This flag is explicit for that reason.
    else if ( $resetResponseId ) {
      $result['resetResponseId'] = true;
    }

    // Check if token needs refresh
    $current_nonce = $this->core->get_nonce( true );
    $request_nonce = isset( $_SERVER['HTTP_X_WP_NONCE'] ) ? $_SERVER['HTTP_X_WP_NONCE'] : null;

    $should_refresh = false;
    if ( $request_nonce ) {
      $verify = wp_verify_nonce( $request_nonce, 'wp_rest' );
      if ( $verify === 2 ) {
        // Nonce is valid but was generated 12-24 hours ago
        $should_refresh = true;
      }
    }

    if ( $should_refresh || ( $request_nonce && $current_nonce !== $request_nonce ) ) {
      $result['new_token'] = $current_nonce;
    }

    return $result;
  }

  public function rest_chat( $request ) {
    $params = $request->get_json_params();
    $botId = $params['botId'] ?? null;
    $customId = $params['customId'] ?? null;
    $stream = $params['stream'] ?? false;
    $newMessage = trim( $params['newMessage'] ?? '' );
    $newFileId = $params['newFileId'] ?? null;
    $newFileIds = $params['newFileIds'] ?? [];
    $crossSite = $params['crossSite'] ?? false;
    $shortcutId = $params['shortcutId'] ?? null;

    // If shortcutId is provided, look up the actual message
    if ( $shortcutId && empty( $newMessage ) ) {
      $shortcutMessage = $this->get_shortcut_message( $shortcutId, $botId );
      if ( $shortcutMessage ) {
        $newMessage = $shortcutMessage;
      }
      else {
        return $this->create_rest_response( [
          'success' => false,
          'message' => 'Invalid or expired shortcut.'
        ], 400 );
      }
    }

    if ( !$this->basics_security_check( $botId, $customId, $newMessage, $newFileId, $newFileIds ) ) {
      return $this->create_rest_response( [
        'success' => false,
        'message' => apply_filters( 'mwai_ai_exception', 'Sorry, your query has been rejected.' )
      ], 403 );
    }

    try {
      $data = $this->chat_submit( $botId, $newMessage, $newFileId, $params, $stream, $newFileIds );
      $final_res = $this->build_final_res(
        $botId,
        $newMessage,
        $newFileId,
        $params,
        $data['reply'],
        $data['images'],
        $data['actions'],
        $data['usage'],
        $data['responseId'] ?? null,
        !empty( $data['resetResponseId'] )
      );
      // A paused turn waiting for a tool approval (Workspace WordPress Tools).
      if ( !empty( $data['approval'] ) ) {
        $final_res['approval'] = $data['approval'];
      }
      return $this->create_rest_response( $final_res, 200 );
    }
    catch ( Exception $e ) {
      $message = apply_filters( 'mwai_ai_exception', $e->getMessage() );
      // Refusals (limits, security) carry a user-facing message; overLimit lets
      // the frontend lock the input instead of accepting doomed messages.
      $isRefusal = $e instanceof Meow_MWAI_RefusedException;
      $overLimit = $isRefusal && $e->reason === 'limits';

      // If we're in streaming mode, send the error through the stream
      if ( $stream ) {
        // Log the error
        error_log( '[AI Engine Chatbot Error] ' . Meow_MWAI_Core::log_safe( $e->getMessage() ) . ' in ' . $e->getFile() . ':' . $e->getLine() );

        // Send error event through stream. Internal errors stay generic for
        // visitors; a refusal message is meant for them, so pass it through.
        // Admins get the real error (they can act on it, e.g. in the Workspace).
        $errorData = [
          'type' => 'error',
          'data' => ( $isRefusal || current_user_can( 'manage_options' ) ) ? $message
            : Meow_MWAI_Core::get_public_error_message( $e ),
          'overLimit' => $overLimit
        ];
        echo 'data: ' . json_encode( $errorData ) . "\n\n";
        if ( ob_get_level() > 0 ) {
          ob_end_flush();
        }
        flush();
        die();
      }

      // For non-streaming, same rule as the streaming branch above: a refusal is
      // written for the visitor and passes through, but an internal error (a
      // provider failure, a function-call loop, etc.) must not leak its details
      // to visitors. Mask it to a generic message for non-admins (the real one
      // is logged); admins still see it so they can debug.
      if ( !$isRefusal && !current_user_can( 'manage_options' ) ) {
        error_log( '[AI Engine Chatbot Error] ' . Meow_MWAI_Core::log_safe( $e->getMessage() ) . ' in ' . $e->getFile() . ':' . $e->getLine() );
        $message = Meow_MWAI_Core::get_public_error_message( $e );
      }
      return $this->create_rest_response( [
        'success' => false,
        'message' => $message,
        'overLimit' => $overLimit
      ], $overLimit ? 429 : 500 );
    }
  }

  private function sanitize_items( $items, $supported_types, $type_name ) {
    if ( empty( $items ) ) {
      return $items;
    }
    $sanitized_items = [];
    foreach ( $items as $item ) {
      if ( isset( $supported_types[$item['type']] ) ) {
        $is_valid = true;
        foreach ( $supported_types[$item['type']] as $param ) {
          if ( !isset( $item['data'][$param] ) ) {
            $is_valid = false;
            Meow_MWAI_Logging::warn( "The query was rejected - missing required parameter '{$param}' for {$type_name} type: {$item['type']}." );
            break;
          }
        }
        if ( $is_valid ) {
          $sanitized_items[] = $item;
        }
      }
      else {
        Meow_MWAI_Logging::warn( "The query was rejected - unsupported {$type_name} type: {$item['type']}." );
      }
    }
    return $sanitized_items;
  }

  public function sanitize_actions( $actions ) {
    $supported_action_types = [
      'function' => ['name', 'args'],
      'javascript' => ['snippet'],
    ];
    return $this->sanitize_items( $actions, $supported_action_types, 'action' );
  }

  public function sanitize_blocks( $blocks ) {
    $supported_block_types = [
      'content' => ['html'],
    ];
    return $this->sanitize_items( $blocks, $supported_block_types, 'block' );
  }

  public function sanitize_shortcuts( $shortcuts ) {
    $supported_shortcut_types = [
      'message' => ['label', 'message'],
      'action' => ['label', 'message', 'action'],
      'callback' => ['label', 'onClick'],
    ];
    return $this->sanitize_items( $shortcuts, $supported_shortcut_types, 'shortcut' );
  }

  /**
   * Get the encryption key derived from WordPress salts.
   *
   * @return string The 32-byte encryption key.
   */
  private function get_shortcut_encryption_key() {
    return substr( hash( 'sha256', wp_salt( 'auth' ) . 'mwai_shortcuts' ), 0, 32 );
  }

  /**
   * Encrypt shortcut data for safe transmission to the client.
   *
   * @param array $data The data to encrypt (message, botId).
   * @return string|null The base64-encoded encrypted payload, or null on failure.
   */
  private function encrypt_shortcut_data( $data ) {
    $key = $this->get_shortcut_encryption_key();
    $iv = openssl_random_pseudo_bytes( 16 );
    $json = json_encode( $data );
    $encrypted = openssl_encrypt( $json, 'aes-256-cbc', $key, OPENSSL_RAW_DATA, $iv );
    if ( $encrypted === false ) {
      return null;
    }
    return base64_encode( $iv . $encrypted );
  }

  /**
   * Decrypt shortcut data received from the client.
   *
   * @param string $payload The base64-encoded encrypted payload.
   * @return array|null The decrypted data, or null on failure.
   */
  private function decrypt_shortcut_data( $payload ) {
    $key = $this->get_shortcut_encryption_key();
    $decoded = base64_decode( $payload, true );
    if ( $decoded === false || strlen( $decoded ) < 17 ) {
      return null;
    }
    $iv = substr( $decoded, 0, 16 );
    $encrypted = substr( $decoded, 16 );
    $decrypted = openssl_decrypt( $encrypted, 'aes-256-cbc', $key, OPENSSL_RAW_DATA, $iv );
    if ( $decrypted === false ) {
      return null;
    }
    return json_decode( $decrypted, true );
  }

  /**
   * Prepare shortcuts for client by replacing messages with encrypted shortcutIds.
   * The messages are encrypted and can only be decrypted server-side.
   * This keeps the prompt content private and not exposed in the browser.
   *
   * @param array $shortcuts The shortcuts to prepare.
   * @param string $botId The bot ID for validation.
   * @return array The prepared shortcuts with encrypted shortcutIds instead of messages.
   */
  public function prepare_shortcuts_for_client( $shortcuts, $botId ) {
    if ( empty( $shortcuts ) ) {
      return $shortcuts;
    }

    $prepared = [];
    foreach ( $shortcuts as $shortcut ) {
      $type = $shortcut['type'] ?? '';
      $data = $shortcut['data'] ?? [];

      // Only process shortcuts that have a message (not callbacks)
      if ( isset( $data['message'] ) && !empty( $data['message'] ) ) {
        // Encrypt the message and botId
        $shortcutId = $this->encrypt_shortcut_data( [
          'message' => $data['message'],
          'botId' => $botId,
        ] );

        if ( $shortcutId ) {
          // Replace message with encrypted shortcutId
          unset( $data['message'] );
          $data['shortcutId'] = $shortcutId;
        }
      }

      $prepared[] = [
        'type' => $type,
        'data' => $data,
      ];
    }

    return $prepared;
  }

  /**
   * Decrypt and retrieve a shortcut message from its encrypted ID.
   *
   * @param string $shortcutId The encrypted shortcut ID.
   * @param string $botId The bot ID for validation.
   * @return string|null The message, or null if decryption fails or botId mismatches.
   */
  public function get_shortcut_message( $shortcutId, $botId ) {
    if ( empty( $shortcutId ) ) {
      return null;
    }

    $shortcut_data = $this->decrypt_shortcut_data( $shortcutId );

    if ( !$shortcut_data || !isset( $shortcut_data['message'] ) ) {
      Meow_MWAI_Logging::warn( "Shortcut decryption failed for botId: {$botId}" );
      return null;
    }

    // Validate botId matches (security check)
    if ( isset( $shortcut_data['botId'] ) && $shortcut_data['botId'] !== $botId ) {
      Meow_MWAI_Logging::warn( "Shortcut botId mismatch: expected {$shortcut_data['botId']}, got {$botId}" );
      return null;
    }

    return $shortcut_data['message'];
  }

  #region Messages Integrity Check

  public function messages_integrity_diff( $messages1, $messages2 ) {
    // Ensure both parameters are arrays
    if ( !is_array( $messages1 ) ) {
      $messages1 = [];
    }
    if ( !is_array( $messages2 ) ) {
      $messages2 = [];
    }

    // Collect messages with role not 'user' from messages1
    $messagesList1 = [];
    foreach ( $messages1 as $msg ) {
      $role = isset( $msg->role ) ? $msg->role : ( isset( $msg['role'] ) ? $msg['role'] : null );
      $content = isset( $msg->content ) ? $msg->content : ( isset( $msg['content'] ) ? $msg['content'] : null );
      if ( $role && $role != 'user' ) {
        $messageData = [ 'role' => $role, 'content' => $content ];
        $messagesList1[] = $messageData;
      }
    }

    // Collect messages with role not 'user' from messages2
    $messagesList2 = [];
    foreach ( $messages2 as $msg ) {
      $role = isset( $msg->role ) ? $msg->role : ( isset( $msg['role'] ) ? $msg['role'] : null );
      $content = isset( $msg->content ) ? $msg->content : ( isset( $msg['content'] ) ? $msg['content'] : null );
      if ( $role && $role != 'user' ) {
        $messageData = [ 'role' => $role, 'content' => $content ];
        $messagesList2[] = $messageData;
      }
    }

    // Count occurrences of each message in messagesList1
    $counts1 = [];
    foreach ( $messagesList1 as $msg ) {
      $key = serialize( $msg );
      if ( isset( $counts1[ $key ] ) ) {
        $counts1[ $key ]++;
      }
      else {
        $counts1[ $key ] = 1;
      }
    }

    // Count occurrences of each message in messagesList2
    $counts2 = [];
    foreach ( $messagesList2 as $msg ) {
      $key = serialize( $msg );
      if ( isset( $counts2[ $key ] ) ) {
        $counts2[ $key ]++;
      }
      else {
        $counts2[ $key ] = 1;
      }
    }

    // Compare counts to find unmatched messages
    $all_keys = array_unique( array_merge( array_keys( $counts1 ), array_keys( $counts2 ) ) );

    $diffs = [];
    foreach ( $all_keys as $key ) {
      $count1 = isset( $counts1[ $key ] ) ? $counts1[ $key ] : 0;
      $count2 = isset( $counts2[ $key ] ) ? $counts2[ $key ] : 0;
      if ( $count1 != $count2 ) {
        $message = unserialize( $key );
        $diffs[] = [
          'message' => $message,
          'count_in_messages1' => $count1,
          'count_in_messages2' => $count2
        ];
      }
    }

    return $diffs;
  }

  private function calculate_messages_checksum( $messages ) {
    $messages_to_hash = [];
    foreach ( $messages as $msg ) {
      $role = is_array( $msg ) ? ( $msg['role'] ?? '' ) : ( is_object( $msg ) ? ( $msg->role ?? '' ) : '' );
      $content = is_array( $msg ) ? ( $msg['content'] ?? '' ) : ( is_object( $msg ) ? ( $msg->content ?? '' ) : '' );
      if ( in_array( $role, ['assistant', 'system'] ) ) {
        $messages_to_hash[] = [ 'role' => $role, 'content' => $content ];
      }
    }
    return md5( json_encode( $messages_to_hash ) );
  }

  #endregion

  public function chat_submit( $botId, $newMessage, $newFileId = null, $params = [], $stream = false, $newFileIds = [] ) {
    $query = null; // Initialize query variable to avoid undefined variable errors
    try {
      $chatbot = null;
      $customId = $params['customId'] ?? null;

      // Server params (model, envId, instructions, apiKey, tools, mcpServers...)
      // are configured server-side and only reach a request through the resolved
      // chatbot: a registered botId, or the customId transient that a shortcode
      // override stores. They must never be trusted from the request body, or a
      // hand-crafted call to this public endpoint could force an expensive model,
      // swap the environment (and its API key), or replace the system prompt on
      // someone else's site. Callers who can configure chatbots anyway (the
      // Workspace, admins) are exempt so their per-conversation overrides keep
      // working. See MWAI_CHATBOT_SERVER_PARAMS and the shortcode override path.
      //
      // This runs BEFORE the chatbot is resolved, and that ordering is the point. The
      // mwai_internal_chatbot filter below reads $params to build its chatbot, so when
      // the strip ran after it the Editor Assistant had already baked a caller-supplied
      // envId into the resolved chatbot and stripping $params afterwards was too late:
      // a guest could still pick which environment (and API key) paid for the query.
      // Only $customId is read before this point, and it is not a server param.
      $allowClientServerParams = apply_filters(
        'mwai_chatbot_allow_client_server_params',
        $this->core->can_access_settings(),
        $botId,
        $params
      );
      if ( !$allowClientServerParams && is_array( $params ) ) {
        $params = Meow_MWAI_Query_Base::client_params( $params, MWAI_CHATBOT_SERVER_PARAMS );
        // The history in the body is display context, not a control channel.
        // build_messages() appends these verbatim right after the real system
        // prompt, so a 'system' (or 'developer'/'tool') turn smuggled in here
        // would re-open the prompt-override hole from a second door. Keep only
        // the user/assistant turns a real conversation is made of.
        if ( !empty( $params['messages'] ) && is_array( $params['messages'] ) ) {
          $params['messages'] = array_values( array_filter( $params['messages'], function ( $m ) {
            $role = is_array( $m ) ? ( $m['role'] ?? '' ) : ( is_object( $m ) ? ( $m->role ?? '' ) : '' );
            return in_array( $role, [ 'user', 'assistant' ], true );
          } ) );
        }
      }

      // Custom Chatbot
      if ( $customId ) {
        $chatbot = $this->get_custom_chatbot( $customId );
      }
      // Registered Chatbot
      if ( !$chatbot && $botId ) {
        $chatbot = $this->core->get_chatbot( $botId );
      }
      // Internal Chatbots (reserved mwai_ prefix)
      if ( !$chatbot && $botId && strpos( $botId, 'mwai_' ) === 0 ) {
        $chatbot = apply_filters( 'mwai_internal_chatbot', null, $botId, $params );
      }
      // Fall back to default chatbot if no chatbot found yet
      if ( !$chatbot ) {
        $chatbot = $this->core->get_chatbot( 'default' );
      }

      if ( !$chatbot ) {
        Meow_MWAI_Logging::warn( 'The query was rejected - no chatbot was found.' );
        throw new Exception( 'Sorry, your query has been rejected.' );
      }

      // A custom chatbot follows the access of the registered chatbot it is based on.
      $accessBot = $customId ? $this->core->get_chatbot( ( $chatbot['parentBotId'] ?? null ) ?: ( $botId ?: 'default' ) ) : $chatbot;
      if ( !$this->user_can_use_chatbot( $accessBot ) ) {
        throw new Meow_MWAI_RefusedException( __( 'This chatbot is reserved for members.', 'ai-engine' ) );
      }

      $textInputMaxLength = $chatbot['textInputMaxLength'] ?? null;
      if ( $textInputMaxLength && $this->core->safe_strlen( $newMessage ) > (int) $textInputMaxLength ) {
        Meow_MWAI_Logging::warn( 'The query was rejected - message was too long.' );
        throw new Exception( 'Sorry, your query has been rejected.' );
      }

      // We need to check the integrity of the messages sent by the client.
      // This is important to ensure that the messages are not tampered with.

      // Messages Integrity Check with Checksums
      $chatId = $params['chatId'] ?? 'default';
      $checksum_key = 'mwai_chatbot_checksum_' . $chatId;
      $stored_checksum = get_transient( $checksum_key );
      $client_messages = $params['messages'] ?? [];
      $client_checksum = $this->calculate_messages_checksum( $client_messages );
      if ( $stored_checksum && $stored_checksum !== $client_checksum ) {
        Meow_MWAI_Logging::warn( 'Integrity Check: Messages integrity check failed. Assistant or system messages sent by the client do not match stored messages. Please enable the Discussions module for better logs.' );
      }

      // Messages Integrity Check with Discussions
      if ( $this->core->get_option( 'chatbot_discussions' ) && $this->core->discussions && isset( $params['chatId'] ) ) {
        $discussion = $this->core->discussions->get_discussion( $botId ? $botId : $customId, $params['chatId'] );
        if ( $discussion ) {
          $messages = $discussion['messages'];
          $clientMessages = isset( $params['messages'] ) ? $params['messages'] : [];
          $diffs = $this->messages_integrity_diff( $messages, $clientMessages );
          if ( count( $diffs ) > 0 ) {
            Meow_MWAI_Logging::warn( "Integrity Check: It seems the messages in the discussion #{$discussion['id']} do not match the ones sent by the client." );
          }

          // Maintain conversation state for the Responses API by restoring the
          // stored response id when the client did not send one. Two things must
          // both hold, and both were wrong before:
          //   1. The keys. Discussions store previousResponseId / previousResponseDate
          //      (see discussions.php), not responseId / responseDate, so this
          //      restore silently never ran.
          //   2. Ownership. A response id resumes the whole conversation server-side
          //      at the provider, so restoring it for a chatId that belongs to
          //      someone else would replay their private conversation to whoever
          //      supplies the chatId. get_discussion() is intentionally not
          //      owner-scoped, so gate the restore on ownership here: the same
          //      logged-in user, or the same guest session that created it. The
          //      official UI already restores previousResponseId client-side, so
          //      this stays a safe server-side fallback, not the primary path.
          if ( empty( $params['previousResponseId'] ) && !empty( $discussion['extra'] ) ) {
            $extra = json_decode( $discussion['extra'], true );
            $storedResponseId = $extra['previousResponseId'] ?? null;
            if ( !empty( $storedResponseId ) ) {
              $currentUserId = get_current_user_id();
              $ownsDiscussion = false;
              if ( $currentUserId && !empty( $discussion['userId'] )
                  && (int) $discussion['userId'] === (int) $currentUserId ) {
                $ownsDiscussion = true;
              }
              else if ( !$currentUserId && !empty( $params['session'] ) && !empty( $extra['session'] )
                  && hash_equals( (string) $extra['session'], (string) $params['session'] ) ) {
                $ownsDiscussion = true;
              }
              // Response IDs expire after 30 days per OpenAI's policy.
              $responseDate = !empty( $extra['previousResponseDate'] )
                ? strtotime( $extra['previousResponseDate'] ) : 0;
              $thirtyDaysAgo = time() - ( 30 * 24 * 60 * 60 );
              if ( $ownsDiscussion && $responseDate > $thirtyDaysAgo ) {
                $params['previousResponseId'] = $storedResponseId;
              }
            }
          }
        }
        else {
          // No discussion yet? We still need to check the startSentence.
          $startSentence = isset( $chatbot['startSentence'] ) ? $chatbot['startSentence'] : null;
          $messages = [];
          if ( !empty( $startSentence ) ) {
            $messages[] = [ 'role' => 'assistant', 'content' => $startSentence ];
          }
          $clientMessages = isset( $params['messages'] ) ? $params['messages'] : [];
          $diffs = $this->messages_integrity_diff( $messages, $clientMessages );
          if ( count( $diffs ) > 0 ) {
            Meow_MWAI_Logging::warn( 'Integrity Check: It seems the messages in the discussion do not match the ones sent by the client: ' . json_encode( $diffs ) );
          }
        }
      }

      // Create QueryText
      $context = null;
      $streamCallback = null;
      $mode = $chatbot['mode'] ?? 'chat';

      if ( $mode === 'images' ) {
        // Check for uploaded files
        $fileForImage = null;
        if ( !empty( $newFileIds ) && is_array( $newFileIds ) ) {
          $fileForImage = $newFileIds[0];
        }
        elseif ( !empty( $newFileId ) ) {
          $fileForImage = $newFileId;
        }

        // If there's an uploaded file, use EditImage query instead
        if ( !empty( $fileForImage ) ) {
          $query = new Meow_MWAI_Query_EditImage( $newMessage );

          // Handle the uploaded image
          $url = $this->core->files->get_url( $fileForImage );
          $mimeType = $this->core->files->get_mime_type( $fileForImage );
          $isIMG = in_array( $mimeType, [ 'image/jpeg', 'image/png', 'image/gif', 'image/webp' ] );

          if ( $isIMG ) {
            $query->add_file( Meow_MWAI_Query_DroppedFile::from_url( $url, 'analysis', $mimeType ) );
            $fileId = $this->core->files->get_id_from_refId( $fileForImage );
            $this->core->files->update_purpose( $fileId, 'analysis' );
          }
        }
        else {
          $query = new Meow_MWAI_Query_Image( $newMessage );
        }

        // Handle Params
        $newParams = [];
        foreach ( $chatbot as $key => $value ) {
          $newParams[$key] = $value;
        }
        if ( is_array( $params ) ) {
          foreach ( $params as $key => $value ) {
            $newParams[$key] = $value;
          }
        }

        // Map 'environment' field to 'envId' for compatibility
        if ( isset( $newParams['environment'] ) && !isset( $newParams['envId'] ) ) {
          $newParams['envId'] = $newParams['environment'];
        }

        $params = apply_filters( 'mwai_chatbot_params', $newParams );
        $params['scope'] = empty( $params['scope'] ) ? 'chatbot' : $params['scope'];

        // Debug log for embeddings
        if ( !empty( $params['embeddingsEnvId'] ) ) {
          Meow_MWAI_Logging::log( 'Chatbot: Setting embeddingsEnvId on query: ' . $params['embeddingsEnvId'] );
        }
        else {
          // Log all params to debug
          $paramKeys = array_keys( $params );
          Meow_MWAI_Logging::log( 'Chatbot: No embeddingsEnvId found. Available params: ' . implode( ', ', $paramKeys ) );
        }

        $query->inject_params( $params );
      }
      else {
        $query = $mode === 'assistant' ? new Meow_MWAI_Query_Assistant( $newMessage ) :
          new Meow_MWAI_Query_Text( $newMessage, 4096 );

        // Handle Params
        $newParams = [];
        foreach ( $chatbot as $key => $value ) {
          $newParams[$key] = $value;
        }
        if ( is_array( $params ) ) {
          foreach ( $params as $key => $value ) {
            $newParams[$key] = $value;
          }
        }

        // Map 'environment' field to 'envId' for compatibility
        if ( isset( $newParams['environment'] ) && !isset( $newParams['envId'] ) ) {
          $newParams['envId'] = $newParams['environment'];
        }

        $params = apply_filters( 'mwai_chatbot_params', $newParams );
        $params['scope'] = empty( $params['scope'] ) ? 'chatbot' : $params['scope'];

        // Debug log for embeddings
        if ( !empty( $params['embeddingsEnvId'] ) ) {
          Meow_MWAI_Logging::log( 'Chatbot: Setting embeddingsEnvId on query: ' . $params['embeddingsEnvId'] );
        }
        else {
          // Log all params to debug
          $paramKeys = array_keys( $params );
          Meow_MWAI_Logging::log( 'Chatbot: No embeddingsEnvId found. Available params: ' . implode( ', ', $paramKeys ) );
        }

        // In Prompt mode, clear out features that are not supported before injecting params
        if ( $mode === 'prompt' ) {
          // Clear embeddings/context settings
          unset( $params['embeddingsEnvId'] );
          unset( $params['embeddingsIndex'] );
          unset( $params['embeddingsNamespace'] );
          unset( $params['contentAware'] );
          unset( $params['context'] );

          // Clear function calling and MCP servers
          unset( $params['functions'] );
          unset( $params['mcpServers'] );

          // Clear tools
          unset( $params['tools'] );

          // Clear temperature, reasoning, verbosity as they're configured in the prompt
          unset( $params['temperature'] );
          unset( $params['reasoningEffort'] );
          unset( $params['verbosity'] );
          unset( $params['maxTokens'] );
        }

        $query->inject_params( $params );

        // Handle Prompt mode specifics
        if ( $mode === 'prompt' && !empty( $params['promptId'] ) ) {
          $promptData = [ 'id' => $params['promptId'] ];
          $query->setExtraParam( 'prompt', $promptData );
        }

        $storeId = null;
        if ( $mode === 'assistant' ) {
          $chatId = $params['chatId'] ?? null;
          if ( !empty( $chatId ) && $this->core->discussions ) {
            $discussion = $this->core->discussions->get_discussion( $query->botId, $chatId );
            if ( isset( $discussion['storeId'] ) ) {
              $storeId = $discussion['storeId'];
              $query->setStoreId( $storeId );
            }
          }
        }

        // Support for Multiple Uploaded Files
        $filesToProcess = [];
        if ( !empty( $newFileIds ) && is_array( $newFileIds ) ) {
          $filesToProcess = $newFileIds;
        }
        elseif ( !empty( $newFileId ) ) {
          $filesToProcess[] = $newFileId;
        }

        // Files from earlier turns of this discussion. Only stateful providers
        // (OpenAI Responses, Google Interactions) keep them server-side through
        // previousResponseId; everyone else gets the history as plain text, so
        // the image or PDF from turn one silently vanished on turn two.
        // Re-attach them here. Files are tagged with query_chatId below and are
        // found again only while they exist (see the image_expires option).
        // Note: discussions store every provider's last id as previousResponseId
        // (Anthropic's msg_..., too), so "has an id" is not "has server-side
        // history"; only resp_ / v1_ ids get chained by their engines.
        $serverSideHistory = !empty( $query->previousResponseId )
          && $query->historyStrategy !== 'internal'
          && $this->core->responseIdManager->is_stateful_conversation_id( $query->previousResponseId );
        if ( $mode !== 'assistant' && !$serverSideHistory ) {
          $chatId = $this->files_chat_id( $query, $params );
          $env = $this->core->get_ai_env( $query->envId );
          foreach ( $this->core->files->get_chat_files( $chatId ) as $earlierFile ) {
            $refId = $earlierFile['refId'];
            if ( in_array( $refId, $filesToProcess, true ) ) {
              continue;
            }
            $mimeType = $this->core->files->get_mime_type( $refId );
            $meta = $earlierFile['metadata'] ?? [];
            if ( in_array( $mimeType, [ 'image/jpeg', 'image/png', 'image/gif', 'image/webp' ] ) ) {
              $query->add_file( Meow_MWAI_Query_DroppedFile::from_url( $this->core->files->get_url( $refId ), 'analysis', $mimeType ) );
            }
            else if ( !empty( $meta['file_id'] ) && !empty( $meta['provider'] ) && $meta['provider'] === ( $env['type'] ?? null ) ) {
              // Already on the provider's Files API (Anthropic): reference it, no re-upload.
              $query->add_file( Meow_MWAI_Query_DroppedFile::from_provider_file_id( $meta['file_id'], 'analysis', $mimeType ) );
            }
            else {
              $query->add_file( Meow_MWAI_Query_DroppedFile::from_refId( $refId, 'analysis', $mimeType ) );
            }
          }
        }

        // Support for Uploaded Image/Files
        if ( !empty( $filesToProcess ) ) {
          // Process all files for multi-upload support
          foreach ( $filesToProcess as $fileToProcess ) {
            // Get extension and mime type
            $isImage = $this->core->files->is_image( $fileToProcess );

            if ( $mode === 'assistant' && !$isImage ) {
              // DEPRECATED: Assistants API and File Search are deprecated
              // After August 26, 2026, this entire block should be removed
              error_log( '[AI Engine] WARNING: Assistant File Search is deprecated and will be removed after August 26, 2026. Consider using regular chat with PDF uploads instead.' );

              $url = $this->core->files->get_path( $fileToProcess );
              $data = $this->core->files->get_data( $fileToProcess );
              $openai = Meow_MWAI_Engines_Factory::get_openai( $this->core, $query->envId );
              $filename = basename( $url );

              // Upload the file
              $file = $openai->upload_file( $filename, $data, 'assistants' );

              // Create a store
              if ( empty( $storeId ) ) {
                $chatbotName = 'mwai_' . strtolower( !empty( $chatbot['name'] ) ? $chatbot['name'] : 'default' );
                if ( !empty( $query->chatId ) ) {
                  $chatbotName .= '_' . $query->chatId;
                }
                $metadata = [];
                if ( !empty( $chatbot['assistantId'] ) ) {
                  $metadata['assistantId'] = $chatbot['assistantId'];
                }
                if ( !empty( $query->chatId ) ) {
                  $metadata['chatId'] = $query->chatId;
                }
                $expiry = $this->core->get_option( 'image_expires' );
                $storeId = $openai->create_vector_store( $chatbotName, $expiry, $metadata );
                $query->setStoreId( $storeId );
              }

              // Add the file to the store - wait a moment for store to be ready
              sleep( 1 );
              $storeFileId = $openai->add_vector_store_file( $storeId, $file['id'] );

              if ( empty( $storeFileId ) ) {
                throw new Exception( 'Failed to add file to vector store.' );
              }

              // Update the local file with the OpenAI RefId, StoreId and StoreFileId
              $openAiRefId = $file['id'];
              $internalFileId = $this->core->files->get_id_from_refId( $fileToProcess );
              $this->core->files->update_refId( $internalFileId, $openAiRefId );
              $this->core->files->update_envId( $internalFileId, $query->envId );
              $this->core->files->update_purpose( $internalFileId, 'analysis' );
              $this->core->files->add_metadata( $internalFileId, 'assistant_storeId', $storeId );
              $this->core->files->add_metadata( $internalFileId, 'assistant_storeFileId', $storeFileId );
              $fileToProcess = $openAiRefId;
              $scope = $params['fileSearch'];
              if ( $scope === 'discussion' || $scope === 'user' || $scope === 'assistant' ) {
                $id = $this->core->files->get_id_from_refId( $fileToProcess );
                $this->core->files->add_metadata( $id, 'assistant_scope', $scope );
              }
            }
            else {
              // Keep track of the internal file ID (before any OpenAI processing)
              // Important: $fileToProcess is our internal database refId, not OpenAI's file_id
              $internalRefId = $fileToProcess;
              $url = $this->core->files->get_url( $internalRefId );
              $mimeType = $this->core->files->get_mime_type( $internalRefId );
              $isIMG = in_array( $mimeType, [ 'image/jpeg', 'image/png', 'image/gif', 'image/webp' ] );

              // Create DroppedFile object - provider-agnostic approach
              // Images use URL (can be sent as base64 or URL in messages)
              // PDFs use refId (engines will upload to their Files API as needed)
              if ( $isIMG ) {
                $droppedFile = Meow_MWAI_Query_DroppedFile::from_url( $url, 'analysis', $mimeType );
              }
              else {
                // For PDFs and documents, use refId so engines can access file data directly
                $droppedFile = Meow_MWAI_Query_DroppedFile::from_refId( $internalRefId, 'analysis', $mimeType );
              }

              // IMPORTANT: Always use add_file() to add to attachedFiles array
              // This is the unified approach for both single and multi-file uploads
              // Engines will check attachedFiles array first, then fall back to attachedFile (legacy)
              $query->add_file( $droppedFile );

              // Update metadata using the internal refId (not OpenAI file ID)
              $fileId = $this->core->files->get_id_from_refId( $internalRefId );
              $this->core->files->update_envId( $fileId, $query->envId );
              $this->core->files->update_purpose( $fileId, 'analysis' );
              $this->core->files->add_metadata( $fileId, 'query_envId', $query->envId );
              $this->core->files->add_metadata( $fileId, 'query_session', $query->session );
              $this->core->files->add_metadata( $fileId, 'query_chatId', $this->files_chat_id( $query, $params ) );
            }
          }
        }

        // Takeover
        $takeoverAnswer = apply_filters( 'mwai_chatbot_takeover', null, $query, $params );
        if ( !empty( $takeoverAnswer ) ) {
          $reply = new Meow_MWAI_Reply( $query );
          $reply->result = $takeoverAnswer;
          $rawText = apply_filters( 'mwai_chatbot_reply', $takeoverAnswer, $reply, $params, [] );
          return [
            'reply' => $rawText,
            'chatId' => $this->core->fix_chat_id( $query, $params ),
            'images' => null,
            'actions' => [],
            'usage' => null
          ];
        }

        // Moderation. The setting is chatbot_moderation (the Moderation screen saves it); this read
        // the old name, shortcode_chat_moderation, which nothing has set since June 2024, so the
        // screen's tester flagged a message and the chatbot answered it anyway (HelpScout, 12-02).
        // The old name still counts for a site that stored it before the rename.
        $moderationEnabled = $this->core->get_option( 'module_moderation' ) && (
          $this->core->get_option( 'chatbot_moderation' ) || $this->core->get_option( 'shortcode_chat_moderation' )
        );
        if ( $moderationEnabled ) {
          global $mwai;
          $isFlagged = $mwai->moderationCheck( $query->get_message() );
          if ( $isFlagged ) {
            throw new Exception( 'Sorry, your message has been rejected by moderation.' );
          }
        }

        // Setup streaming if enabled (before embeddings to capture those events)
        $streamCallback = null;
        $debugEvents = [];

        if ( $stream ) {
          $streamCallback = function ( $reply ) use ( $query ) {
            // Support both legacy string data and new Event objects
            if ( is_string( $reply ) ) {
              $this->core->stream_push( [ 'type' => 'live', 'data' => $reply ], $query );
            }
            else {
              $this->core->stream_push( $reply, $query );
            }
          };
          if ( headers_sent( $filename, $linenum ) ) {
            throw new Exception( "Headers already sent in $filename on line $linenum. Cannot start streaming." );
          }
          header( 'Cache-Control: no-cache' );
          header( 'Content-Type: text/event-stream' );
          // This is useful to disable buffering in nginx through headers.
          header( 'X-Accel-Buffering: no' );
          ob_implicit_flush( true );
          if ( ob_get_level() > 0 ) {
            ob_end_flush();
          }
          // Usage and credits are committed (via the mwai_ai_reply filter) only
          // after the model stream finishes. Without this, a client that
          // disconnects mid-stream kills the PHP script on the next flush,
          // before recording anything: the provider tokens are spent but the
          // query is never counted and the limit never decremented, so aborting
          // repeatedly evades usage limits. Finish the request even if the
          // client left so the accounting stays honest.
          ignore_user_abort( true );
        }
        else if ( $this->core->get_option( 'module_devtools' ) && $this->core->get_option( 'debug_mode' ) ) {
          // For non-streaming debug mode, collect events
          $streamCallback = function ( $event ) use ( &$debugEvents ) {
            if ( is_object( $event ) && method_exists( $event, 'toArray' ) ) {
              $debugEvents[] = $event->toArray();
            }
          };
        }

        // Awareness & Embeddings
        $context = $this->core->retrieve_context( $params, $query, $streamCallback );
        if ( !empty( $context ) ) {
          $query->set_context( $context['content'] );
        }

        // Function Aware
        $query = apply_filters( 'mwai_chatbot_query', $query, $params );
      }

      // Process Query

      $reply = $this->core->run_query( $query, $streamCallback, true );
      $rawText = $reply->result;
      $extra = [];
      if ( $context ) {
        $extra = [ 'embeddings' => isset( $context['embeddings'] ) ? $context['embeddings'] : null ];
      }
      // Tools executed during this turn (functions, MCP, etc), so the Discussions
      // admin screen can show what ran and with which parameters.
      if ( !empty( $reply->toolCalls ) ) {
        $extra['toolCalls'] = $reply->toolCalls;
      }
      // Store response ID for Responses API stateful conversations
      // CRITICAL: Must store even when function calls are present
      // This enables the feedback query to use previous_response_id
      //
      // ...with one exception: client-side functions (target 'js'). Those are dispatched
      // to the browser and never produce a function_call_output, so the provider-side
      // conversation ends on a function_call that will never be answered. Stateful APIs
      // reject the NEXT turn outright with "No tool output found for function call
      // call_xxx" (invalid_request_error), which strands the whole discussion: the JS
      // tool ran fine, then every following message fails. So we deliberately break the
      // response-id chain here. The next turn falls back to sending the local history,
      // which costs a few more tokens and loses nothing the user can see.
      $hasUnresolvedClientActions = !empty( $reply->needClientActions )
        && !empty( $reply->id )
        && $this->core->responseIdManager->is_stateful_conversation_id( $reply->id );
      if ( !empty( $reply->id ) && !$hasUnresolvedClientActions ) {
        $extra['responseId'] = $reply->id;
        $extra['responseDate'] = gmdate( 'Y-m-d H:i:s' ); // Track age for 30-day expiry
      }
      else if ( $hasUnresolvedClientActions ) {
        // Explicit null (not merely absent) so the stored chain is cleared rather than
        // left pointing at an earlier turn. See store_chat() in discussions.php.
        $extra['responseId'] = null;
      }
      // The client keeps its own copy of the id (useChatSession), so it needs telling too.
      $resetResponseId = $hasUnresolvedClientActions;
      $rawText .= Meow_MWAI_Core::get_truncated_notice( $reply, 'chatbot' );
      $rawText = apply_filters( 'mwai_chatbot_reply', $rawText, $reply, $params, $extra );

      // Integrity Check: We need to store the checksum of the messages sent by the client.
      $stored_messages = $client_messages;
      $stored_messages[] = [ 'role' => 'user', 'content' => $newMessage ];
      $stored_messages[] = [ 'role' => 'assistant', 'content' => $rawText ];
      $stored_checksum = $this->calculate_messages_checksum( $stored_messages );
      set_transient( $checksum_key, $stored_checksum, 60 * 60 * 24 * 30 );

      // Actions
      $actions = [];
      if ( $reply->needClientActions ) {
        foreach ( $reply->needClientActions as $action ) {
          $actions[] = [
            'type' => 'function',
            'data' => [
              'name' => $action['function']->name,
              'args' => $action['arguments']
            ]
          ];
        }
      }

      $restRes = [
        'reply' => $rawText,
        'chatId' => $this->core->fix_chat_id( $query, $params ),
        'images' => $reply->get_type() === 'images' ? $reply->results : null,
        'actions' => $actions,
        'usage' => $reply->usage
      ];

      // Add debug events if collected
      if ( !empty( $debugEvents ) ) {
        $restRes['debugEvents'] = $debugEvents;
      }

      // Add response ID if available (for Responses API). Withheld when the turn ended
      // on an unanswered client-side function call, so clients that chain on it
      // (Workspace, useChatSession) do not send back an id the provider will reject.
      if ( !empty( $reply->id ) && !$hasUnresolvedClientActions ) {
        $restRes['responseId'] = $reply->id;
      }
      else if ( $resetResponseId ) {
        $restRes['resetResponseId'] = true;
      }

      // Process Reply
      if ( $stream ) {
        $final_res = $this->build_final_res(
          $botId,
          $newMessage,
          $newFileId,
          $params,
          $restRes['reply'],
          $restRes['images'],
          $restRes['actions'],
          $restRes['usage'],
          $restRes['responseId'] ?? null,
          !empty( $restRes['resetResponseId'] )
        );
        $this->core->stream_push( [ 'type' => 'end', 'data' => json_encode( $final_res ) ], $query );
        die();
      }
      else {
        return $restRes;
      }

    }
    catch ( Meow_MWAI_ApprovalRequiredException $e ) {
      // Not an error: the AI wants to run a tool that needs the user's
      // approval (Workspace WordPress Tools). Pause the turn, hand the pending
      // call to the UI, and store nothing; the turn is re-run once the user
      // decides (with their decision as a request param).
      $approval = [ 'tool' => $e->tool, 'args' => $e->args ];
      if ( $stream ) {
        $this->core->stream_push( [
          'type' => 'live',
          'subtype' => 'approval_request',
          'data' => 'Waiting for your approval to run ' . $e->tool . '...',
          'metadata' => $approval,
        ], $query );
        $final_res = $this->build_final_res( $botId, $newMessage, $newFileId, $params, '', null, [], [] );
        $final_res['approval'] = $approval;
        $this->core->stream_push( [ 'type' => 'end', 'data' => json_encode( $final_res ) ], $query );
        die();
      }
      return [ 'reply' => '', 'images' => null, 'actions' => [], 'usage' => [], 'approval' => $approval ];
    }
    catch ( Exception $e ) {
      $message = apply_filters( 'mwai_ai_exception', $e->getMessage() );
      if ( $stream ) {
        // In streaming mode this catch runs before rest_chat's, so the refusal
        // handling has to happen here too: overLimit lets the frontend lock the
        // input, and internal errors stay generic for visitors (admins get the
        // real one, they can act on it).
        $isRefusal = $e instanceof Meow_MWAI_RefusedException;
        $overLimit = $isRefusal && $e->reason === 'limits';
        if ( !$isRefusal && !current_user_can( 'manage_options' ) ) {
          if ( empty( $this->core->streamVisitorLeft ) ) {
            error_log( '[AI Engine Chatbot Error] ' . Meow_MWAI_Core::log_safe( $e->getMessage() ) . ' in ' . $e->getFile() . ':' . $e->getLine() );
          }
          $message = Meow_MWAI_Core::get_public_error_message( $e );
        }
        $this->core->stream_push( [
          'type' => 'error',
          'data' => $message,
          'overLimit' => $overLimit
        ], $query );
        die();
      }
      else {
        throw $e;
      }
    }
  }

  public function inject_chat() {
    // The page already placed this same chatbot as a popup: injecting it again stacked two identical
    // launchers (same element id) on the same corner. Different chatbots are left to the warning below.
    if ( in_array( "id={$this->siteWideChatId}", $this->renderedPopups, true ) ) {
      return null;
    }
    // The page shows this same chatbot inline ([mwai_chatbot id="..." window="false"]): the popup
    // would be a second copy of the same conversation next to it (Craig, HS 3536143360).
    if ( in_array( "id={$this->siteWideChatId}", $this->renderedInline, true ) ) {
      return null;
    }
    $params = $this->core->get_chatbot( $this->siteWideChatId );
    $clean_params = [];
    if ( !empty( $params ) ) {
      $clean_params['window'] = true;
      $clean_params['id'] = $this->siteWideChatId;
      echo $this->chat_shortcode( $clean_params );
    }
    return null;
  }

  // Two popups on one page put their launchers on the same pixel, which reads as a chatbot that is
  // open and minimised at the same time. We do not pick one for you: the page might want that, and
  // silently dropping a chatbot someone placed on purpose would be worse. So we say it, to the
  // people who can fix it. Runs at wp_footer, after the_content, so the list is complete.
  public function warn_about_stacked_popups() {
    if ( count( $this->renderedPopups ) < 2 ) {
      return;
    }
    $list = implode( ', ', array_map( 'sanitize_text_field', $this->renderedPopups ) );
    $message = 'AI Engine: this page renders ' . count( $this->renderedPopups ) . " popup chatbots ({$list}). "
      . 'Their launchers overlap in the same corner, so opening one reveals the other underneath. '
      . 'Set the shortcode to window="false", or turn off the site-wide chatbot for this page.';
    // Unlike a config error, this fires on every single view of the offending page, so logging it
    // unconditionally would fill a busy site's error log with the same line. Editors get it on
    // screen, which is the actionable path; the log is for whoever is actually debugging.
    if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
      error_log( '[AI Engine] ' . $message );
    }
    if ( current_user_can( 'edit_posts' ) ) {
      echo '<div class="mwai-stacked-popups-notice" style="position:fixed;bottom:0;left:0;right:0;z-index:10000000;'
        . 'background:#8a2f12;color:#fff;font:13px/1.5 -apple-system,BlinkMacSystemFont,\'Segoe UI\',sans-serif;'
        . 'padding:10px 14px;text-align:center">' . esc_html( $message ) . '</div>';
    }
  }

  public function build_front_params( $botId, $customId, $crossSite = false ) {
    $frontSystem = [
      'botId' => ( $customId && $customId !== '' ) ? null : sanitize_text_field( $botId ),
      'customId' => ( $customId && $customId !== '' ) ? sanitize_text_field( $customId ) : null,
      'userData' => $this->core->get_user_data(),
      // For logged-out users we deliberately do NOT embed a sessionId at HTML
      // render time. Page caches (WP Rocket, Cloudflare, Varnish, etc.) and
      // multi-backend setups would otherwise freeze one sessionId into the
      // cached markup and serve it to every visitor, collapsing per-visitor
      // rate limits, file ownership, and stats. The frontend fetches a fresh
      // sessionId via /start_session on first interaction, and the server
      // always derives session from the mwai_session_id cookie anyway
      // (Query_Base::__construct + inject_params ignore empty client values).
      'sessionId' => is_user_logged_in() ? $this->core->get_session_id() : null,
      // IMPORTANT: REST nonce handling differs by user state:
      // - Logged-in users: get_nonce() returns a user-specific nonce created in current session context
      // - Logged-out users: get_nonce() returns null, they'll fetch via /start_session endpoint
      // This prevents rest_cookie_invalid_nonce errors for logged-in users by ensuring the nonce
      // matches their authentication context from the start.
      'restNonce' => $crossSite ? null : $this->core->get_nonce(),
      'contextId' => is_singular() ? get_the_ID() : null,
      'pluginUrl' => untrailingslashit( MWAI_URL ),
      'restUrl' => untrailingslashit( get_rest_url() ),
      'stream' => $this->core->get_option( 'ai_streaming' ),
      'debugMode' => $this->core->get_option( 'module_devtools' ) && $this->core->get_option( 'debug_mode' ),
      'eventLogs' => $this->core->get_option( 'event_logs' ),
      'speech_recognition' => $this->core->get_option( 'speech_recognition' ),
      'speech_synthesis' => $this->core->get_option( 'speech_synthesis' ),
      'typewriter' => $this->core->get_option( 'chatbot_typewriter' ),
      'crossSite' => $crossSite,
      'texts' => $this->get_front_texts()
    ];
    return $frontSystem;
  }

  /**
  * The strings the chatbot says on its own, translated here and sent to the front end in the
  * system object, keyed by their English source (app/js/chatbot/texts.js reads them). The chatbot
  * script does not load wp-i18n, on purpose (one script less on every page), so this is how its
  * strings get translated, Cross-Site embeds included. Add a string here and in the JavaScript;
  * forgetting one side only means English for that string. The filter lets a site change any of
  * them without a translation file.
  */
  public function get_front_texts() {
    $texts = [
      'Ask me anything!' => __( 'Ask me anything!', 'ai-engine' ),
      'Jump to the latest message' => __( 'Jump to the latest message', 'ai-engine' ),
      'Try again' => __( 'Try again', 'ai-engine' ),
      'Conversation cleared.' => __( 'Conversation cleared.', 'ai-engine' ),
      'Undo' => __( 'Undo', 'ai-engine' ),
      'Listen' => __( 'Listen', 'ai-engine' ),
      'Stop' => __( 'Stop', 'ai-engine' ),
      'Download as Word' => __( 'Download as Word', 'ai-engine' ),
      'Save as PDF' => __( 'Save as PDF', 'ai-engine' ),
      'Done!' => __( 'Done!', 'ai-engine' ),
      'New Chat' => __( 'New Chat', 'ai-engine' ),
      'No messages yet' => __( 'No messages yet', 'ai-engine' ),
      'Rename' => __( 'Rename', 'ai-engine' ),
      'Delete' => __( 'Delete', 'ai-engine' ),
      'Your text was cut at %d characters.' => __( 'Your text was cut at %d characters.', 'ai-engine' ),
      'Hold to Talk' => __( 'Hold to Talk', 'ai-engine' ),
      'Release to Send' => __( 'Release to Send', 'ai-engine' ),
      'Press Space to talk' => __( 'Press Space to talk', 'ai-engine' ),
      'Start session to upload images' => __( 'Start session to upload images', 'ai-engine' ),
      'Usage limit exceeded' => __( 'Usage limit exceeded', 'ai-engine' ),
      'Connection failed' => __( 'Connection failed', 'ai-engine' ),
      'The voice connection could not start. Your network may be blocking it, as some school and office networks do: please try from another network.' => __( 'The voice connection could not start. Your network may be blocking it, as some school and office networks do: please try from another network.', 'ai-engine' ),
      'Connection lost. Reconnecting...' => __( 'Connection lost. Reconnecting...', 'ai-engine' ),
      'Connection lost while uploading image. Please try again.' => __( 'Connection lost while uploading image. Please try again.', 'ai-engine' ),
      'Could not start realtime session.' => __( 'Could not start realtime session.', 'ai-engine' ),
      'An error occurred while starting the realtime session.' => __( 'An error occurred while starting the realtime session.', 'ai-engine' ),
      'An error occurred while processing your request. Please try again.' => __( 'An error occurred while processing your request. Please try again.', 'ai-engine' ),
      'An error occurred while committing the stats.' => __( 'An error occurred while committing the stats.', 'ai-engine' ),
      'An error occurred while committing the discussion.' => __( 'An error occurred while committing the discussion.', 'ai-engine' ),
      'An error occurred while executing the function.' => __( 'An error occurred while executing the function.', 'ai-engine' ),
      'Error uploading image. Please try again.' => __( 'Error uploading image. Please try again.', 'ai-engine' ),
      'Failed to access microphone: ' => __( 'Failed to access microphone: ', 'ai-engine' ),
      'Failed to access microphone. Please ensure microphone permissions are granted and try again.' => __( 'Failed to access microphone. Please ensure microphone permissions are granted and try again.', 'ai-engine' ),
      'Failed to establish connection with OpenAI servers. Please try again.' => __( 'Failed to establish connection with OpenAI servers. Please try again.', 'ai-engine' ),
      'Failed to read image file.' => __( 'Failed to read image file.', 'ai-engine' ),
      'Failed to send image. Please try again.' => __( 'Failed to send image. Please try again.', 'ai-engine' ),
      'Failed to upload image.' => __( 'Failed to upload image.', 'ai-engine' ),
      'Image file size must be less than 20MB.' => __( 'Image file size must be less than 20MB.', 'ai-engine' ),
      'MediaDevices API not available. Please ensure you are using HTTPS and a modern browser.' => __( 'MediaDevices API not available. Please ensure you are using HTTPS and a modern browser.', 'ai-engine' ),
      'Please select an image file.' => __( 'Please select an image file.', 'ai-engine' ),
      'Please start a session before uploading images.' => __( 'Please start a session before uploading images.', 'ai-engine' ),
    ];
    return apply_filters( 'mwai_chatbot_texts', $texts );
  }

  public function resolveBotInfo( &$atts ) {
    $chatbot = null;
    $botId = $atts['id'] ?? null;
    $customId = $atts['custom_id'] ?? null;
    $parentBotId = null;

    if ( !$botId && !$customId ) {
      $botId = 'default';
    }
    if ( $botId ) {
      $chatbot = $this->core->get_chatbot( $botId );
      if ( !$chatbot ) {
        $botId = $botId ?: 'N/A';
        $safe_botId = esc_html( $botId );
        return [
          'error' => "AI Engine: Chatbot '{$safe_botId}' not found. If you meant to set an ID for your custom chatbot, please use 'custom_id' instead of 'id'.",
        ];
      }
    }
    $chatbot = $chatbot ?: $this->core->get_chatbot( 'default' );

    if ( !empty( $customId ) ) {
      if ( $botId !== null ) {
        $parentBotId = $botId;
        $botId = null;
      }
    }

    unset( $atts['id'] );
    return [
      'chatbot' => $chatbot,
      'botId' => $botId,
      'customId' => $customId,
      'parentBotId' => $parentBotId
    ];
  }

  public function content_render_start( $content ) {
    $this->renderingPosts[] = get_the_ID();
    return $content;
  }

  public function content_render_end( $content ) {
    array_pop( $this->renderingPosts );
    return $content;
  }

  // A shortcode's server overrides (instructions, model, env, API key) are saved under its
  // custom_id and shared by every visitor of that id. Inside post content, only authors who
  // can edit others' posts may set them: otherwise a Contributor previewing a draft with the
  // same custom_id took over a live chatbot (Patchstack, dzaku, 2026-10). Widgets, templates
  // and theme code are written by admins, so they are not restricted on a normal page load.
  // AJAX and REST calls are different: there the shortcode text can come from the request itself
  // (core's parse-embed runs do_shortcode() on what a Contributor posts, outside the_content), so
  // with no post being rendered the caller must be allowed to post unfiltered HTML (Patchstack,
  // Ahmad Naseem, 2026-10). Requiring a capability on page loads too would break custom chatbots
  // in widgets and templates, since anonymous visits are what save their parameters.
  private function can_override_server_params() {
    $postId = end( $this->renderingPosts );
    if ( empty( $postId ) ) {
      if ( current_user_can( 'unfiltered_html' ) ) {
        return true;
      }
      $isRequestDriven = wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST );
      return !$isRequestDriven && !$this->request_carries_shortcode();
    }
    $post = get_post( $postId );
    if ( !$post ) {
      return true;
    }
    return user_can( (int) $post->post_author, 'edit_others_posts' );
  }

  // Core renders visitor text in widgets and passes it through do_shortcode(): on a classic theme
  // the Search block shows the search term, so /?s=[mwai_chatbot custom_id=x instructions=...]
  // stored an anonymous visitor's prompt, model and environment (Patchstack, hinhlx, 2026-12).
  // A shortcode an admin placed never travels in the request, so a request that carries one gets
  // no server overrides. Decoded a few times: the plugin urldecodes attribute values itself.
  private function request_carries_shortcode() {
    $sources = [ $_SERVER['REQUEST_URI'] ?? '', $_SERVER['QUERY_STRING'] ?? '' ];
    foreach ( [ $_GET, $_POST, $_COOKIE ] as $values ) {
      $sources[] = wp_json_encode( $values );
    }
    foreach ( $sources as $text ) {
      $text = (string) $text;
      for ( $i = 0; $i < 3; $i++ ) {
        if ( stripos( str_replace( '\\', '', $text ), 'mwai_chatbot' ) !== false ) {
          return true;
        }
        $decoded = urldecode( $text );
        if ( $decoded === $text ) {
          break;
        }
        $text = $decoded;
      }
    }
    return false;
  }

  /**
   * A custom chatbot's server parameters (instructions, model, environment, MCP servers...),
   * saved when its shortcode is rendered and read by the chat, Realtime and Speech endpoints.
   *
   * Who may save them depends on where the shortcode is rendered. Inside post content, its author
   * decides (can_override_server_params). Outside it (widgets, templates, theme code) nothing tells
   * who wrote the shortcode, and core renders visitor text there too, so only a page view by
   * someone who can post unfiltered HTML saves them; visitors' views read what was saved.
   * Settings that a visitor's view finds already live and identical (saved before this rule) are
   * kept. Kept as an option, not a 24-hour transient: an admin-placed chatbot must not lose its
   * settings because no admin opened the page that day.
   */
  /**
   * Chatbot → Access: who may use this chatbot. Empty is everyone; otherwise "Any logged-in user"
   * ('loggedin') and/or roles and membership levels (Core::get_audiences()). Administrators always
   * may, so they can test it. Checked when the chatbot is rendered and again on every chat request.
   */
  public function user_can_use_chatbot( $chatbot ): bool {
    $audiences = is_array( $chatbot ) ? ( $chatbot['accessAudiences'] ?? [] ) : [];
    if ( empty( $audiences ) || !is_array( $audiences ) || current_user_can( 'manage_options' ) ) {
      return true;
    }
    $userId = get_current_user_id();
    if ( !$userId ) {
      return false;
    }
    foreach ( $audiences as $audience ) {
      if ( $audience === 'loggedin' || $this->core->user_in_audience( $userId, $audience ) ) {
        return true;
      }
    }
    return false;
  }

  public function get_custom_chatbot( $customId ) {
    if ( empty( $customId ) ) {
      return null;
    }
    $params = get_option( 'mwai_custom_chatbot_' . $customId, null );
    if ( !is_array( $params ) ) {
      $params = get_transient( 'mwai_custom_chatbot_' . $customId );
    }
    return is_array( $params ) ? $params : null;
  }

  private function store_custom_chatbot( $customId, $serverParams ) {
    $key = 'mwai_custom_chatbot_' . $customId;
    $stored = get_option( $key, null );
    if ( $stored === $serverParams ) {
      return;
    }
    $trusted = !empty( end( $this->renderingPosts ) ) || current_user_can( 'unfiltered_html' );
    if ( !$trusted ) {
      // A visitor's view only carries over settings that are already live and identical.
      if ( $stored !== null || get_transient( $key ) != $serverParams ) {
        return;
      }
    }
    update_option( $key, $serverParams, false );
  }

  // The chat id that files of this conversation are filed under. It follows the discussion: when
  // the client sends a chat id that belongs to another chatbot, this conversation lives under its
  // own derived id, and so must its files, or one bot re-attached the other bot's uploads.
  private function files_chat_id( $query, $params ) {
    $chatId = $this->core->fix_chat_id( $query, $params );
    if ( empty( $this->core->discussions ) ) {
      return $chatId;
    }
    $botId = !empty( $params['customId'] ) ? $params['customId'] : ( $params['botId'] ?? null );
    return $this->core->discussions->resolve_chat_id( $chatId, $botId );
  }

  public function chat_shortcode( $atts ) {
    $atts = empty( $atts ) ? [] : $atts;

    foreach ( $atts as $key => $value ) {
      $atts[ $key ] = urldecode( $value );
    }

    // Let the user override the chatbot params
    $atts = apply_filters( 'mwai_chatbot_params', $atts );

    // Resolve the bot info
    $resolvedBot = $this->resolveBotInfo( $atts );
    if ( isset( $resolvedBot['error'] ) ) {
      // Config mistakes are for the people who can fix them: show the error to
      // editors, keep it out of visitors' pages (it used to print publicly).
      error_log( '[AI Engine] ' . wp_strip_all_tags( $resolvedBot['error'] ) );
      if ( current_user_can( 'edit_posts' ) ) {
        return $resolvedBot['error'];
      }
      return '';
    }
    $chatbot = $resolvedBot['chatbot'];
    $botId = $resolvedBot['botId'];
    $customId = $resolvedBot['customId'];
    $parentBotId = $resolvedBot['parentBotId'];

    if ( !$this->user_can_use_chatbot( $chatbot ) ) {
      return '';
    }

    // Rename the keys of the atts into camelCase to match the internal params system.
    $atts = array_map( function ( $key, $value ) {
      $key = str_replace( '_', ' ', $key );
      $key = ucwords( $key );
      $key = str_replace( ' ', '', $key );
      $key = lcfirst( $key );
      return [ $key => $value ];
    }, array_keys( $atts ), $atts );
    $atts = array_merge( ...$atts );

    if ( !empty( $parentBotId ) ) {
      $atts['parentBotId'] = $parentBotId;
    }

    $frontParams = [];
    // Define text parameters that need sanitization (excluding those that support HTML)
    $textParams = ['aiName', 'userName', 'guestName', 'textSend', 'textClear', 'textInputPlaceholder', 'textEmptyHint',
      'startSentence', 'iconText', 'iconTextOnce', 'iconAlt', 'headerSubtitle', 'popupTitle', 'allowedMimeTypes', 'maxHeight', 'iconSize'];
    // Parameters that support HTML content
    $htmlParams = ['textCompliance'];
    // Boolean parameters that need special handling
    $booleanParams = ['window', 'copyButton', 'pdfButton', 'documentButton', 'speech', 'fullscreen', 'localMemory', 'iconBubble', 'centerOpen',
      'imageUpload', 'fileUpload', 'multiUpload', 'fileSearch'];

    foreach ( MWAI_CHATBOT_FRONT_PARAMS as $param ) {
      // Let's go through the overriden or custom params first (the ones passed in the shortcode)
      if ( isset( $atts[$param] ) ) {
        if ( $param === 'localMemory' ) {
          $frontParams[$param] = $atts[$param] === 'true';
        }
        else if ( in_array( $param, $textParams ) ) {
          // Sanitize text parameters to prevent XSS
          $frontParams[$param] = sanitize_text_field( $atts[$param] );
        }
        else if ( in_array( $param, $htmlParams ) ) {
          // For HTML parameters, use wp_kses_post to allow safe HTML
          $frontParams[$param] = wp_kses_post( $atts[$param] );
        }
        else if ( in_array( $param, $booleanParams ) ) {
          // Convert to proper boolean
          // Handle various boolean representations from shortcode attributes
          $value = $atts[$param];
          if ( is_bool( $value ) ) {
            $frontParams[$param] = $value;
          }
          else if ( is_string( $value ) ) {
            $frontParams[$param] = !empty( $value ) && $value !== 'false' && $value !== '0' && $value !== 'no';
          }
          else {
            $frontParams[$param] = !empty( $value );
          }
        }
        else {
          $frontParams[$param] = $atts[$param];
        }
      }
      // If not, let's use the chatbot's default values
      else if ( isset( $chatbot[$param] ) ) {
        if ( in_array( $param, $booleanParams ) ) {
          // Convert to proper boolean for chatbot defaults too
          // Handle various boolean representations
          $value = $chatbot[$param];

          if ( is_bool( $value ) ) {
            $frontParams[$param] = $value;
          }
          else if ( is_string( $value ) ) {
            $frontParams[$param] = !empty( $value ) && $value !== 'false' && $value !== '0';
          }
          else {
            $frontParams[$param] = !empty( $value );
          }
        }
        else {
          $frontParams[$param] = $chatbot[$param];
        }
      }

      // Apply the placeholders
      if ( in_array( $param, ['startSentence', 'iconText'] ) ) {
        $frontParams[$param] = $this->core->do_placeholders( $frontParams[$param] );
      }
    }

    // Ensure upload params are synced
    // fileUpload (checkbox) determines if uploads are enabled
    // maxUploads (number) determines how many files can be uploaded
    $fileUploadEnabled = !empty( $frontParams['fileUpload'] ) || !empty( $frontParams['imageUpload'] );
    // The upload route refuses visitors on sites that offer no uploads. A shortcode can turn
    // uploads on for a chatbot that has them off, so remember it was offered at least once.
    if ( $fileUploadEnabled && !get_option( 'mwai_uploads_offered' ) ) {
      update_option( 'mwai_uploads_offered', 1 );
    }
    $maxFiles = isset( $frontParams['maxUploads'] ) ? max( 1, (int) $frontParams['maxUploads'] ) : 1;

    // Sync all params for backward compatibility
    $frontParams['fileUpload'] = $fileUploadEnabled;
    $frontParams['imageUpload'] = $fileUploadEnabled;
    $frontParams['fileUploads'] = $fileUploadEnabled ? $maxFiles : 0;
    $frontParams['multiUpload'] = $fileUploadEnabled && $maxFiles > 1;
    $frontParams['maxUploads'] = $maxFiles;

    // Server Params
    // NOTE: We don't need the server params for the chatbot if there are no overrides, it means
    // we are using the default or a specific chatbot.
    $isSiteWide = $this->siteWideChatId && $botId === $this->siteWideChatId;

    // Parameters that are purely visual/UI and shouldn't trigger custom ID
    $visualOnlyParams = [
      // Bot selectors
      'id', 'custom_id',
      // System-added params
      'crossSite',
      // Visual/UI parameters that don't affect AI behavior
      'aiName', 'userName', 'guestName',  // Display names
      'aiAvatar', 'userAvatar', 'guestAvatar', 'aiAvatarUrl', 'userAvatarUrl', 'guestAvatarUrl',  // Avatars
      'textSend', 'textClear', 'textInputPlaceholder', 'textEmptyHint', 'textCompliance',  // UI text labels
      'textInputMaxLength',  // Input constraint (visual)
      'themeId',  // Theme selection
      'window', 'icon', 'iconText', 'iconTextDelay', 'iconTextDuration', 'iconTextOnce', 'iconAlt', 'iconPosition',  // Window/icon settings
      'centerOpen', 'width', 'openDelay', 'iconBubble', 'windowAnimation', 'fullscreen',  // Window behavior
      'copyButton', 'pdfButton', 'documentButton', 'speech', 'headerSubtitle', 'popupTitle',  // UI features
      'containerType', 'headerType', 'messagesType', 'inputType', 'footerType'  // UI style variants
    ];

    // Remove visual-only params from override detection
    $attsForOverrideCheck = array_diff_key( $atts, array_flip( $visualOnlyParams ) );

    // Only these front params affect behavior and should trigger custom ID:
    // - mode: chat vs. prompt mode
    // - startSentence: initial AI message
    // - localMemory: affects data persistence
    // - imageUpload, fileUpload, multiUpload, fileSearch: affect capabilities
    $behavioralFrontParams = ['mode', 'startSentence', 'localMemory', 'imageUpload', 'fileUpload', 'multiUpload', 'fileSearch'];

    $hasServerOverrides = count( array_intersect( array_keys( $attsForOverrideCheck ), MWAI_CHATBOT_SERVER_PARAMS ) ) > 0;
    $hasBehavioralFrontOverrides = count( array_intersect( array_keys( $attsForOverrideCheck ), $behavioralFrontParams ) ) > 0;
    $hasOverrides = !$isSiteWide && ( $hasServerOverrides || $hasBehavioralFrontOverrides )
      && $this->can_override_server_params();

    $serverParams = [];
    if ( $hasOverrides ) {
      // Server parameters don't need sanitization as they're processed server-side
      // and not rendered in HTML. They may contain code, HTML, etc. for AI context.
      foreach ( MWAI_CHATBOT_SERVER_PARAMS as $param ) {
        if ( isset( $atts[$param] ) ) {
          $serverParams[$param] = $atts[$param];
        }
        else {
          // For custom chatbots, don't inherit embeddingsEnvId from the default chatbot
          if ( $param === 'embeddingsEnvId' && !empty( $customId ) ) {
            $serverParams[$param] = '';
          }
          else {
            $serverParams[$param] = $chatbot[$param] ?? null;
          }
        }
      }
    }

    // Front Params
    $frontSystem = $this->build_front_params( $botId, $customId );

    // Clean Params
    $frontParams = $this->clean_params( $frontParams );
    $frontSystem = $this->clean_params( $frontSystem );
    $serverParams = $this->clean_params( $serverParams );

    // Server-side: Keep the System Params
    if ( $hasOverrides ) {
      if ( empty( $customId ) ) {
        $customId = md5( json_encode( $serverParams ) );
        $frontSystem['customId'] = $customId;
      }
      $this->store_custom_chatbot( $customId, $serverParams );
    }

    // Retrieve the actions, shortcuts, and blocks we want to inject at the beginning
    $filterParams = [
      'step' => 'init',
      'botId' => $botId,
      'params' => array_merge( $frontParams, $frontSystem, $serverParams )
    ];
    $actions = apply_filters( 'mwai_chatbot_actions', [], $filterParams );
    $blocks = apply_filters( 'mwai_chatbot_blocks', [], $filterParams );
    $shortcuts = apply_filters( 'mwai_chatbot_shortcuts', [], $filterParams );
    $frontSystem['actions'] = $this->sanitize_actions( $actions );
    $frontSystem['blocks'] = $this->sanitize_blocks( $blocks );
    $shortcuts = $this->sanitize_shortcuts( $shortcuts );
    $shortcuts = $this->prepare_shortcuts_for_client( $shortcuts, $botId );
    $frontSystem['shortcuts'] = $shortcuts;

    // Client-side: Prepare JSON for Front Params and System Params
    $theme = isset( $frontParams['themeId'] ) ? $this->core->get_theme( $frontParams['themeId'] ) : null;
    $jsonFrontParams = htmlspecialchars( json_encode( $frontParams ), ENT_QUOTES, 'UTF-8' );
    $jsonFrontSystem = htmlspecialchars( json_encode( $frontSystem ), ENT_QUOTES, 'UTF-8' );
    $jsonFrontTheme = htmlspecialchars( json_encode( $theme ), ENT_QUOTES, 'UTF-8' );
    //$jsonAttributes = htmlspecialchars(json_encode($atts), ENT_QUOTES, 'UTF-8');

    $this->enqueue_scripts( $frontParams['themeId'] ?? null );

    // Every popup on the page anchors its launcher to the same corner with the same offsets, so
    // two of them land on the exact same pixel. The visitor sees one icon, opens it, and the one
    // underneath is revealed next to the open window. Remember them so we can say so below.
    if ( !empty( $frontParams['window'] ) ) {
      $this->renderedPopups[] = $customId ? "custom_id={$customId}" : "id={$botId}";
    }
    else if ( !$customId ) {
      $this->renderedInline[] = "id={$botId}";
    }

    $containerClass = !empty( $frontParams['window'] ) ? 'mwai-chatbot-container mwai-popup-container' : 'mwai-chatbot-container';
    $config = $this->container_config( $frontParams, $frontSystem, $theme );
    return "<div class='{$containerClass}' data-params='{$jsonFrontParams}' data-system='{$jsonFrontSystem}' data-theme='{$jsonFrontTheme}'>{$config}</div>";
  }

  /**
   * The settings of a container, as the one copy the front-end script trusts.
   *
   * The script used to trust the data-* attributes of any element with the container's class,
   * and those can be written by hand: a Contributor's post keeps a div with class and data-*
   * (core KSES allows them), so a forged container handed the script its own blocks, actions
   * and HTML, which run code (Patchstack 40511). A script element cannot be written by a user
   * without unfiltered_html, so the settings printed here are the server's. It sits inside the
   * container, which keeps page caches, fragment caches and AJAX-loaded content working.
   *
   * The data-* attributes stay for pages cached before this change and for custom code that
   * reads them: a container without this element still mounts, but restricted (no blocks, no
   * actions, no shortcut callbacks from it).
   * TODO: after 2027-05-21, stop printing the data-* attributes (the script reads this only).
   */
  private function container_config( $params, $system, $theme ) {
    $json = wp_json_encode( [ 'params' => $params, 'system' => $system, 'theme' => $theme ], JSON_HEX_TAG | JSON_HEX_AMP );
    return $json ? '<script type="application/json" class="mwai-config">' . $json . '</script>' : '';
  }

  public function chatbot_discussions( $atts ) {
    $atts = empty( $atts ) ? [] : $atts;

    // Resolve the bot info
    $resolvedBot = $this->resolveBotInfo( $atts );
    if ( isset( $resolvedBot['error'] ) ) {
      // Config mistakes are for the people who can fix them: show the error to
      // editors, keep it out of visitors' pages (it used to print publicly).
      error_log( '[AI Engine] ' . wp_strip_all_tags( $resolvedBot['error'] ) );
      if ( current_user_can( 'edit_posts' ) ) {
        return $resolvedBot['error'];
      }
      return '';
    }
    $chatbot = $resolvedBot['chatbot'];
    $botId = $resolvedBot['botId'];
    $customId = $resolvedBot['customId'];

    // Rename the keys of the atts into camelCase to match the internal params system.
    $atts = array_map( function ( $key, $value ) {
      $key = str_replace( '_', ' ', $key );
      $key = ucwords( $key );
      $key = str_replace( ' ', '', $key );
      $key = lcfirst( $key );
      return [ $key => $value ];
    }, array_keys( $atts ), $atts );
    $atts = array_merge( ...$atts );

    // Front Params
    $frontParams = [];
    // All discussion params are text params that need sanitization
    $textParams = ['textNewChat'];

    foreach ( MWAI_DISCUSSIONS_FRONT_PARAMS as $param ) {
      if ( isset( $atts[$param] ) ) {
        // Sanitize text parameters
        $frontParams[$param] = in_array( $param, $textParams ) ? sanitize_text_field( $atts[$param] ) : $atts[$param];
      }
      else if ( isset( $chatbot[$param] ) ) {
        $frontParams[$param] = $chatbot[$param];
      }
    }

    // Server Params
    $serverParams = [];
    foreach ( MWAI_DISCUSSIONS_SERVER_PARAMS as $param ) {
      if ( isset( $atts[$param] ) ) {
        $serverParams[$param] = $atts[$param];
      }
    }

    // Front System
    $frontSystem = $this->build_front_params( $botId, $customId );
    // Get refresh interval from settings
    $refresh_interval = $this->core->get_option( 'chatbot_discussions_refresh_interval' );
    if ( $refresh_interval === 'Never' ) {
      $frontSystem['refreshInterval'] = 0;
    }
    elseif ( $refresh_interval === 'Manual' ) {
      $frontSystem['refreshInterval'] = -1;
    }
    elseif ( is_numeric( $refresh_interval ) ) {
      $frontSystem['refreshInterval'] = intval( $refresh_interval ) * 1000; // Convert to milliseconds
    }
    else {
      $frontSystem['refreshInterval'] = 5000; // Default to 5 seconds
    }
    $frontSystem['refreshInterval'] = apply_filters( 'mwai_discussions_refresh_interval', $frontSystem['refreshInterval'] );

    // Get paging setting
    $paging_option = $this->core->get_option( 'chatbot_discussions_paging' );
    if ( $paging_option === 'None' ) {
      $frontSystem['paging'] = 0; // No pagination
    }
    else {
      $frontSystem['paging'] = is_numeric( $paging_option ) ? intval( $paging_option ) : 10; // Default to 10
    }

    // Get metadata settings
    $frontSystem['metadata'] = [
      'enabled' => $this->core->get_option( 'chatbot_discussions_metadata_enabled' ),
      'startDate' => $this->core->get_option( 'chatbot_discussions_metadata_start_date' ),
      'lastUpdate' => $this->core->get_option( 'chatbot_discussions_metadata_last_update' ),
      'messageCount' => $this->core->get_option( 'chatbot_discussions_metadata_message_count' )
    ];

    // Clean Params
    $frontParams = $this->clean_params( $frontParams );
    $frontSystem = $this->clean_params( $frontSystem );
    $serverParams = $this->clean_params( $serverParams );

    $theme = isset( $frontParams['themeId'] ) ? $this->core->get_theme( $frontParams['themeId'] ) : null;
    $jsonFrontParams = htmlspecialchars( json_encode( $frontParams ), ENT_QUOTES, 'UTF-8' );
    $jsonFrontSystem = htmlspecialchars( json_encode( $frontSystem ), ENT_QUOTES, 'UTF-8' );
    $jsonFrontTheme = htmlspecialchars( json_encode( $theme ), ENT_QUOTES, 'UTF-8' );

    $config = $this->container_config( $frontParams, $frontSystem, $theme );
    return "<div class='mwai-discussions-container' data-params='{$jsonFrontParams}' data-system='{$jsonFrontSystem}' data-theme='{$jsonFrontTheme}'>{$config}</div>";
  }

  public function clean_params( &$params ) {
    foreach ( $params as $param => $value ) {
      if ( $param === 'restNonce' ) {
        continue;
      }
      // Skip only if value is null or an array - but not if it's false or 0
      if ( is_null( $value ) || is_array( $value ) ) {
        continue;
      }
      // Handle empty strings
      if ( $value === '' ) {
        continue;
      }
      $lowerCaseValue = is_string( $value ) ? strtolower( $value ) : '';
      if ( $lowerCaseValue === 'true' || $lowerCaseValue === 'false' || is_bool( $value ) ) {
        $params[$param] = filter_var( $value, FILTER_VALIDATE_BOOLEAN );
      }
      else if ( is_numeric( $value ) ) {
        $params[$param] = filter_var( $value, FILTER_VALIDATE_FLOAT );
      }
    }
    return $params;
  }

}
