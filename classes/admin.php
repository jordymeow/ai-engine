<?php

class Meow_MWAI_Admin extends MeowKit_MWAI_Admin {
  public $core;
  public $contentGeneratorEnabled;
  public $imagesGeneratorEnabled;
  public $videosGeneratorEnabled;
  public $playgroundEnabled;
  public $suggestionsEnabled;

  public function __construct( $core ) {
    $this->core = $core;
    parent::__construct( MWAI_PREFIX, MWAI_ENTRY, MWAI_DOMAIN, class_exists( 'MeowPro_MWAI_Core' ) );
    if ( is_admin() ) {
      $this->contentGeneratorEnabled = $this->core->get_option( 'module_generator_content' );
      $this->imagesGeneratorEnabled = $this->core->get_option( 'module_generator_images' );
      $this->videosGeneratorEnabled = $this->core->get_option( 'module_generator_videos' );
      $this->playgroundEnabled = $this->core->get_option( 'module_playground' );
      $can_access_settings = $this->core->can_access_settings();
      $can_access_features = $this->core->can_access_features();

      if ( $can_access_settings || $can_access_features ) {
        add_action( 'admin_enqueue_scripts', [ $this, 'admin_enqueue_scripts' ] );
      }

      if ( $can_access_settings ) {
        add_action( 'admin_menu', [ $this, 'app_menu' ] );
        add_action( 'admin_init', [ $this, 'review_moments' ] );
      }

      add_action( 'admin_notices', [ $this, 'mcp_onboarding_notice' ] );
      add_action( 'admin_notices', [ $this, 'prompt_mode_notice' ] );
      add_action( 'admin_notices', [ $this, 'retired_models_notice' ] );
      add_action( 'admin_post_mwai_mcp_onboarding', [ $this, 'mcp_onboarding_action' ] );

      if ( $can_access_features ) {
        add_action( 'admin_menu', [ $this, 'admin_menu' ] );

        // Only if the Suggestions are enabled.
        $this->suggestionsEnabled = $this->core->get_option( 'module_suggestions' );
        if ( $this->suggestionsEnabled ) {
          add_filter( 'post_row_actions', [ $this, 'post_row_actions' ], 10, 2 );
          add_filter( 'page_row_actions', [ $this, 'post_row_actions' ], 10, 2 );
        }

        if ( $this->imagesGeneratorEnabled ) {
          add_filter( 'media_row_actions', [ $this, 'media_row_actions' ], 10, 2 );
        }

        add_action( 'admin_footer', [ $this, 'admin_footer' ] );
      }
    }
  }

  public function admin_menu() {

    // Generate New (under Posts)
    if ( $this->contentGeneratorEnabled ) {
      add_submenu_page(
        'edit.php',
        'Generate New',
        'Generate New',
        'read',
        'mwai_content_generator',
        [ $this, 'ai_content_generator' ],
        2
      );
    }

    // In Tools
    if ( $this->playgroundEnabled ) {
      add_management_page(
        'Playground',
        __( 'Playground', 'ai-engine' ),
        'read',
        'mwai_dashboard',
        [ $this, 'ai_playground' ]
      );
    }
    if ( $this->contentGeneratorEnabled ) {
      add_management_page(
        'Generate Content',
        'Generate Content',
        'read',
        'mwai_content_generator',
        [ $this, 'ai_content_generator' ]
      );
    }
    if ( $this->imagesGeneratorEnabled ) {
      add_management_page(
        'Generate Images',
        'Generate Images',
        'read',
        'mwai_images_generator',
        [ $this, 'ai_image_generator' ]
      );
    }
    if ( $this->videosGeneratorEnabled ) {
      add_management_page(
        'Generate Videos',
        'Generate Videos',
        'read',
        'mwai_videos_generator',
        [ $this, 'ai_video_generator' ]
      );
    }

    // In the Admin Bar:
    add_action( 'admin_bar_menu', [ $this, 'admin_bar_menu' ], 100 );
  }

  public function admin_bar_menu( $wp_admin_bar ) {

    $admin_bar = $this->core->get_option( 'admin_bar' );
    $settings = isset( $admin_bar['settings'] ) && $admin_bar['settings'];
    $playground = isset( $admin_bar['playground'] ) && $admin_bar['playground'];
    $content_generator = isset( $admin_bar['content_generator'] ) && $admin_bar['content_generator'];
    $images_generator = isset( $admin_bar['images_generator'] ) && $admin_bar['images_generator'];
    $videos_generator = isset( $admin_bar['videos_generator'] ) && $admin_bar['videos_generator'];
    // Workspace is checked by default (a missing key counts as enabled), but
    // only appears when the module is on and its class is loaded. The Workspace
    // itself is free core; Knowledge, MCP Servers and Functions inside it are Pro.
    $workspace = ( !isset( $admin_bar['workspace'] ) || $admin_bar['workspace'] ) &&
      $this->core->get_option( 'module_workspace' ) &&
      class_exists( 'Meow_MWAI_Modules_Workspace' ) &&
      current_user_can( 'manage_options' );

    if ( $settings ) {
      $wp_admin_bar->add_node( [
        'id' => 'mwai-settings',
        'title' => '<span class="ab-icon dashicons-before dashicons-admin-settings" style="top: 2px;"></span>' . __( 'AI Engine', 'ai-engine' ),
        'href' => admin_url( 'admin.php?page=mwai_settings' ),
        'meta' => [ 'class' => 'mwai-settings' ],
      ] );
    }

    if ( $content_generator ) {
      $wp_admin_bar->add_node( [
        'id' => 'mwai-content-generator',
        'title' => MWAI_IMG_WAND_HTML . __( 'Content', 'ai-engine' ),
        'href' => admin_url( 'tools.php?page=mwai_content_generator' ),
        'meta' => [ 'class' => 'mwai-content-generator' ],
      ] );
    }
    if ( $images_generator ) {
      $wp_admin_bar->add_node( [
        'id' => 'mwai-image-generator',
        'title' => MWAI_IMG_WAND_HTML . __( 'Images', 'ai-engine' ),
        'href' => admin_url( 'tools.php?page=mwai_images_generator' ),
        'meta' => [ 'class' => 'mwai-images-generator' ],
      ] );
    }
    if ( $videos_generator ) {
      $wp_admin_bar->add_node( [
        'id' => 'mwai-video-generator',
        'title' => MWAI_IMG_WAND_HTML . __( 'Videos', 'ai-engine' ),
        'href' => admin_url( 'tools.php?page=mwai_videos_generator' ),
        'meta' => [ 'class' => 'mwai-videos-generator' ],
      ] );
    }

    // The Global Magic Wand
    // if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
    //   $wp_admin_bar->add_node( array(
    //     'id' => 'mwai-debug',
    //     'title' => MWAI_IMG_WAND_HTML . __( 'Magic Wand', 'ai-engine' ),
    //     //'href' => admin_url( 'tools.php?page=mwai_debug' ),
    //     'meta' => array( 'class' => 'mwai-debug' ),
    //   ) );
    // }

    if ( $playground ) {
      $wp_admin_bar->add_node( [
        'id' => 'mwai-playground',
        'title' => MWAI_IMG_WAND_HTML . __( 'Playground', 'ai-engine' ),
        'href' => admin_url( 'tools.php?page=mwai_dashboard' ),
        'meta' => [ 'class' => 'mwai-playground' ],
      ] );
    }

    if ( $workspace ) {
      $nyao = "<img style='height: 20px; margin-bottom: -5px; margin-right: 8px;' src='" .
        MWAI_URL . "images/chat-nyao-1.svg' alt='Workspace' />";
      $wp_admin_bar->add_node( [
        'id' => 'mwai-workspace',
        'title' => $nyao . __( 'Workspace', 'ai-engine' ),
        'href' => admin_url( 'admin.php?page=mwai_workspace' ),
        'meta' => [ 'class' => 'mwai-workspace' ],
      ] );
    }
  }

  public function ai_playground() {
    echo '<div id="mwai-playground"></div>';
  }

  public function ai_content_generator() {
    echo '<div id="mwai-content-generator"></div>';
  }

  public function ai_image_generator() {
    echo '<div id="mwai-image-generator"></div>';
  }

  public function ai_video_generator() {
    echo '<div id="mwai-video-generator"></div>';
  }

  public function post_row_actions( $actions, $post ) {
    $actions['ai_magic_wand'] = '<span class="mwai-magic-wand-action" data-id="' . $post->ID . '" data-title="' . esc_attr( $post->post_title ) . '">
      <a href="#" class="mwai-magic-wand-trigger">' . MWAI_IMG_WAND_HTML_XS . ' ' . __( 'Magic Wand', 'ai-engine' ) . '</a>
      <div class="mwai-magic-wand-dropdown" style="display: none;">
        <a class="mwai-link-title" href="#" data-id="' . $post->ID . '" data-title="' . esc_attr( $post->post_title ) . '">
          <span class="dashicons dashicons-edit" style="font-size: 14px; line-height: 1.4; margin-right: 4px; pointer-events: none;"></span>' . __( 'Generate Title', 'ai-engine' ) . '
        </a>
        <a class="mwai-link-excerpt" href="#" data-id="' . $post->ID . '" data-title="' . esc_attr( $post->post_title ) . '">
          <span class="dashicons dashicons-text" style="font-size: 14px; line-height: 1.4; margin-right: 4px; pointer-events: none;"></span>' . __( 'Generate Excerpt', 'ai-engine' ) . '
        </a>
      </div>
    </span>';
    return $actions;
  }

  public function media_row_actions( $actions, $post ) {
    if ( strpos( $post->post_mime_type, 'image/' ) === 0 ) {
      $url = admin_url( 'tools.php?page=mwai_images_generator&editId=' . $post->ID );
      $actions['mwai_remix'] = '<a href="' . $url . '">' . MWAI_IMG_WAND_HTML_XS . ' ' . __( 'Edit', 'ai-engine' ) . '</a>';
    }
    return $actions;
  }

  public function admin_footer() {
    // Don't add our admin footer div on the Site Editor
    $current_screen = get_current_screen();
    if ( $current_screen && $current_screen->base === 'site-editor' ) {
      return;
    }
    echo '<div id="mwai-admin-postsList"></div>';

    // Add CSS for Magic Wand dropdown
    ?>
    <style>
      .mwai-magic-wand-action {
        position: relative;
        display: inline-block;
      }
      
      .mwai-magic-wand-trigger {
        text-decoration: none;
      }
      
      .mwai-magic-wand-dropdown {
        position: absolute;
        top: 100%;
        left: 0;
        background: #fff;
        border: 1px solid #c3c4c7;
        border-radius: 4px;
        box-shadow: 0 2px 5px rgba(0,0,0,0.15);
        min-width: 150px;
        z-index: 1000;
        margin-top: 4px;
      }
      
      .mwai-magic-wand-dropdown a {
        display: flex;
        align-items: center;
        padding: 8px 12px;
        text-decoration: none;
        color: #2271b1;
        border-bottom: 1px solid #f0f0f1;
        white-space: nowrap;
      }
      
      .mwai-magic-wand-dropdown a .dashicons {
        width: 16px;
        height: 16px;
        font-size: 14px;
      }
      
      .mwai-magic-wand-dropdown a:last-child {
        border-bottom: none;
      }
      
      .mwai-magic-wand-dropdown a:hover {
        background: #f0f6fc;
        color: #135e96;
      }
      
      /* Ensure dropdown stays visible when hovering over it */
      .mwai-magic-wand-action:hover .mwai-magic-wand-dropdown {
        display: block !important;
      }
    </style>
    <?php
  }

  /**
  * Strip the site's secrets out of the options before they are localized.
  *
  * This script is enqueued for can_access_features(), which is Editor or above, but the
  * Settings screen behind it is manage_options. Without this, an Editor opening any
  * wp-admin page could read every provider API key and both bearer tokens straight from
  * the page source. Administrators keep the real values so Settings still works.
  *
  * The secrets are masked rather than removed: helpers-admin.js only tests whether a key
  * is a non-empty string to decide if an environment is configured, so dropping them
  * would show Editors a false "no API key" warning.
  */
  private const SECRET_FIELD_PATTERN = '/(apikey|api_key|bearer_token|token|secret|password)/i';

  /**
  * Mask the secret-looking fields of a single flat row, leaving everything else alone.
  */
  private function mask_secret_fields( $row ) {
    if ( !is_array( $row ) ) {
      return $row;
    }
    foreach ( $row as $field => $value ) {
      if ( is_string( $value ) && $value !== '' && preg_match( self::SECRET_FIELD_PATTERN, $field ) ) {
        $row[$field] = '********';
      }
    }
    return $row;
  }

  private function redact_secrets( $options ) {
    if ( !is_array( $options ) || $this->core->can_access_settings() ) {
      return $options;
    }
    $options = $this->mask_secret_fields( $options );
    foreach ( [ 'ai_envs', 'embeddings_envs', 'mcp_envs' ] as $envKey ) {
      if ( empty( $options[$envKey] ) || !is_array( $options[$envKey] ) ) {
        continue;
      }
      foreach ( $options[$envKey] as $i => $env ) {
        $options[$envKey][$i] = $this->mask_secret_fields( $env );
      }
    }
    return $options;
  }

  /**
  * Chatbots ride in the same localized blob as the options, and a chatbot row carries its
  * own apiKey that Meow_MWAI_Query_Base::inject_params() honours as a provider-key
  * override. Redacting only the options left that one readable by any Editor. No shipped
  * bundle writes the field, so it is normally empty, but the chatbots REST route accepts
  * it, so it is reachable.
  */
  private function redact_chatbot_secrets( $chatbots ) {
    if ( !is_array( $chatbots ) || $this->core->can_access_settings() ) {
      return $chatbots;
    }
    foreach ( $chatbots as $i => $chatbot ) {
      $chatbots[$i] = $this->mask_secret_fields( $chatbot );
    }
    return $chatbots;
  }

  public function admin_enqueue_scripts() {
    // Previously bailed entirely on the Site Editor to avoid conflicts, but that left
    // our block types unregistered there - patterns created via Appearance > Editor saved
    // broken "Unsupported" placeholders for every AI Form/Chatbot block. The conditional
    // dependency logic below already keeps wp-edit-post out of the Site Editor dep list,
    // so the bundle can safely load here for block registration while the admin UI
    // render targets (mwai-admin-settings, etc.) simply don't exist.
    $current_screen = get_current_screen();

    // vendor.js (NekoUI) can change without index.js, so the version follows the newer of the
    // two; with index.js alone, a NekoUI-only rebuild stayed cached in browsers.
    $mtimes = array_filter( array_map( function ( $file ) {
      return file_exists( MWAI_PATH . $file ) ? filemtime( MWAI_PATH . $file ) : 0;
    }, [ '/app/index.js', '/app/vendor.js' ] ) );
    $cache_buster = $mtimes ? max( $mtimes ) : MWAI_VERSION;

    // Cache override: Force cache refresh when ?mwai_cache=1 is in URL
    if ( isset( $_GET['mwai_cache'] ) ) {
      $cache_buster = time(); // Use current timestamp for guaranteed cache bust
    }

    wp_register_script( 'mwai-vendor', MWAI_URL . 'app/vendor.js', null, $cache_buster );

    // Base dependencies
    $deps = [ 'mwai-vendor', 'wp-element', 'wp-components', 'wp-plugins', 'wp-i18n' ];

    // Check if we're on AI Engine admin pages
    $is_ai_engine_page = $current_screen && (
      strpos( $current_screen->id, 'mwai_settings' ) !== false ||
      strpos( $current_screen->id, 'meowapps_page_mwai' ) !== false ||
      $current_screen->id === 'meowapps_page_mwai_settings' ||
      $current_screen->id === 'meowapps_page_mwai-ui' ||
      strpos( $current_screen->id, 'meowapps' ) !== false && strpos( $_GET['page'] ?? '', 'mwai' ) !== false
    );

    // Only add wp-edit-post on the block editor itself. On a Classic Editor screen it registers the
    // core/edit-post store, and plugins that detect Gutenberg that way (HTML Editor Syntax
    // Highlighter checks wp.data.select( 'core/edit-post' )) then skip the classic textarea.
    $is_post_editor = $current_screen && in_array( $current_screen->base, [ 'post', 'page' ] )
      && method_exists( $current_screen, 'is_block_editor' ) && $current_screen->is_block_editor();
    if ( $is_post_editor ) {
      $deps[] = 'wp-edit-post';
    }

    // Load block editor deps if:
    // 1. We're on AI Engine admin pages (Forms.js component is always imported by Settings.js) OR
    // 2. We are on a block editor screen (Edit Post)
    $forms_module_enabled = $this->core->get_option( 'module_forms' );
    $load_forms_editor = $forms_module_enabled && $this->core->get_option( 'forms_editor' );
    $on_block_editor = function_exists( 'wp_should_load_block_editor_scripts_and_styles' ) && wp_should_load_block_editor_scripts_and_styles();

    // Always load block editor deps on AI Engine admin pages because Forms.js is always imported
    if ( $is_ai_engine_page || $on_block_editor ) {
      $deps = array_merge( $deps, [ 'wp-blocks', 'wp-block-editor', 'wp-format-library', 'wp-block-library', 'wp-editor' ] );
    }

    wp_register_script( 'mwai', MWAI_URL . 'app/index.js', $deps, $cache_buster );
    wp_enqueue_script( 'mwai' );

    // Ensure core editor styles are available for embedded block editor UIs
    // This helps Popovers, Inspector, and toolbars match Gutenberg styling
    if ( function_exists( 'wp_enqueue_style' ) ) {
      // Only load wp-edit-post styles on actual post/page editor screens
      if ( $is_post_editor ) {
        @wp_enqueue_style( 'wp-edit-post' );
      }
      @wp_enqueue_style( 'wp-components' );

      // Load block editor styles if we're on AI Engine pages or on block editor
      if ( $is_ai_engine_page || $on_block_editor ) {
        @wp_enqueue_style( 'wp-block-editor' );
        @wp_enqueue_style( 'wp-block-library' );
      }
    }
    // Make sure core blocks and format tools are registered/available
    if ( function_exists( 'wp_enqueue_script' ) ) {
      if ( $is_ai_engine_page || $on_block_editor ) {
        @wp_enqueue_script( 'wp-format-library' );
        @wp_enqueue_script( 'wp-block-library' );
        @wp_enqueue_script( 'wp-editor' );
      }
    }

    // The MD5 of the translation file built by WP uses app/i18n.js instead of app/index.js
    add_filter( 'load_script_translation_file', function ( $file, $handle, $domain ) {
      if ( $domain !== 'ai-engine' ) {
        return $file;
      }
      $file = str_replace( md5( 'app/index.js' ), md5( 'app/i18n.js' ), $file );
      return $file;
    }, 10, 3 );

    // This is useless for AI Engine, but it avoids issues when themes and plugin calls
    // wp_enqueue_media too late (usually, they call it in the footer). Until someone
    // figures out what the issue is, let's load it here.
    wp_enqueue_media();

    wp_set_script_translations( 'mwai', 'ai-engine' );

    // Prepare localization data
    // Get build reference for asset management
    $build_ref = null;
    if ( class_exists( 'MeowKitPro_MWAI_Integrity' ) ) {
      $integrity = new MeowKitPro_MWAI_Integrity( MWAI_PREFIX, MWAI_PATH );
      $build_ref = $integrity->get_build_ref( MWAI_VERSION );
    }

    $localize_data = [
      'api_url' => get_rest_url( null, 'mwai/v1' ),
      'rest_url' => get_rest_url(),
      'home_url' => home_url(),
      // Cloudflare adds CF-Ray to every request it proxies. Its bot challenge is the most common
      // reason Claude or ChatGPT cannot connect, and the Connection Test, run from the site itself,
      // often bypasses Cloudflare, so the MCP tab shows a hint whenever the site is behind it.
      'behind_cloudflare' => !empty( $_SERVER['HTTP_CF_RAY'] ),
      'plugin_url' => MWAI_URL,
      'user_data' => $this->core->get_user_data(),
      'prefix' => MWAI_PREFIX,
      'domain' => MWAI_DOMAIN,
      'is_pro' => class_exists( 'MeowPro_MWAI_Core' ),
      'is_registered' => !!$this->is_registered(),
      // Installed vs latest version for the header line, from common/premium/renewal.php (Pro only;
      // the filter has no callback on the free plugin, so this stays null there).
      'version_info' => apply_filters( 'mwai_meowapps_version_info', null ),
      'build_ref' => $build_ref,
      'rest_nonce' => wp_create_nonce( 'wp_rest' ),
      // The "Run WP" card of the MCP tab, while the fleet link is behind its switch (classes/core.php).
      'fleet' => (bool) apply_filters( 'mwai_fleet_enabled', defined( 'MWAI_FLEET' ) && MWAI_FLEET ),
      'session' => $this->core->get_session_id(),
      // The dashboard's SEO figures only on AI Engine's own screens, where they are shown.
      'options' => $this->redact_secrets( $is_ai_engine_page
        ? $this->core->with_seo_overview( $this->core->get_all_options() ) : $this->core->get_all_options() ),
      'chatbots' => $this->redact_chatbot_secrets( $this->core->get_chatbots() ),
      'chatbots_revision' => $this->core->get_chatbots_revision(),
      'themes' => $this->core->get_themes(),
      'stream' => $this->core->get_option( 'ai_streaming' ),
      'cache_buster' => $cache_buster, // Pass cache buster for lazy-loaded chunks
      'fallback_models' => [
        'default' => MWAI_FALLBACK_MODEL,
        'fast' => MWAI_FALLBACK_MODEL_FAST,
        'vision' => MWAI_FALLBACK_MODEL_VISION,
        'json' => MWAI_FALLBACK_MODEL_JSON,
        'images' => MWAI_FALLBACK_MODEL_IMAGES,
        'audio' => MWAI_FALLBACK_MODEL_AUDIO,
        'embeddings' => MWAI_FALLBACK_MODEL_EMBEDDINGS,
      ],
      'audiences' => $this->core->get_audiences(),
      'integrations' => [
        'polylang' => function_exists( 'pll_get_post_language' ),
        'wpml' => defined( 'ICL_SITEPRESS_VERSION' ),
        'woocommerce' => class_exists( 'WooCommerce' ),
        // Built into the WordPress tool set and switched on by themselves when the plugin is active
        // (labs/mcp-seo.php, mcp-acf.php, mcp-extras.php, mcp-shortcodes.php): shown, never toggled.
        'builtin' => [
          'seo' => [
            'Yoast SEO' => defined( 'WPSEO_VERSION' ),
            'Rank Math' => class_exists( 'RankMath' ),
            'All in One SEO' => function_exists( 'aioseo' ),
            'SEOPress' => defined( 'SEOPRESS_VERSION' ),
            'The SEO Framework' => defined( 'THE_SEO_FRAMEWORK_VERSION' ),
            'Slim SEO' => defined( 'SLIM_SEO_VER' ) || class_exists( '\SlimSEO\Plugin' ),
            'SEO Engine' => defined( 'MWSEO_VERSION' ),
          ],
          'builders' => [
            'Elementor' => defined( 'ELEMENTOR_VERSION' ),
            'Divi' => defined( 'ET_BUILDER_VERSION' ) || defined( 'ET_BUILDER_PLUGIN_VERSION' ),
            'WPBakery' => defined( 'WPB_VC_VERSION' ),
            'Avada' => defined( 'FUSION_BUILDER_VERSION' ),
            'Beaver Builder' => class_exists( 'FLBuilderModel' ),
            'Bricks' => defined( 'BRICKS_VERSION' ),
            'Breakdance' => function_exists( '\\Breakdance\\Data\\get_meta' ),
            'SiteOrigin' => class_exists( 'SiteOrigin_Panels' ),
            'Flatsome' => defined( 'UX_BUILDER_VERSION' ),
          ],
          'forms' => [
            'Contact Form 7 + Flamingo' => class_exists( 'Flamingo_Inbound_Message' ),
            'Fluent Forms' => defined( 'FLUENTFORM' ),
            'Ninja Forms' => function_exists( 'Ninja_Forms' ),
          ],
          'other' => [
            'ACF' => function_exists( 'acf_get_field_groups' ),
            'Redirection' => class_exists( 'Red_Item' ),
          ],
        ],
        // Only when MCP is on: listing abilities runs every plugin's registration code.
        'abilities' => $this->core->get_option( 'module_mcp' ) ? Meow_MWAI_Labs_MCP_Abilities::summary() : null,
        'builder_abilities' => $this->core->get_option( 'module_mcp' ) ? Meow_MWAI_Labs_MCP_Abilities::summary( true ) : null,
      ],
      'dismissed_cards' => $this->core->get_dismissed_dashboard_cards(),
      // So the admin can render stored UTC timestamps in the site's timezone.
      'timezone' => [
        'string' => get_option( 'timezone_string' ),
        'offset' => (float) get_option( 'gmt_offset' ),
      ],
    ];

    wp_localize_script( 'mwai', 'mwai', $localize_data );
  }

  public function is_registered() {
    return apply_filters( MWAI_PREFIX . '_meowapps_is_registered', false, MWAI_PREFIX );
  }

  #region MCP onboarding notice
  // A site installed by hand to connect ChatGPT or Claude (the Torii gateway sends people to
  // Plugins → Add New when it cannot install AI Engine itself) still had to find Modules to turn
  // on MCP. Fresh installs only (first week, see mwai_first_activated in core): existing sites
  // with MCP off are never shown this.
  private function mcp_onboarding_applies() {
    if ( $this->core->get_option( 'module_mcp' ) || !$this->core->can_access_settings() ) {
      return false;
    }
    if ( get_option( 'mwai_mcp_notice_dismissed' ) ) {
      return false;
    }
    $first = (int) get_option( 'mwai_first_activated', 0 );
    return $first > 0 && ( time() - $first ) < 7 * DAY_IN_SECONDS;
  }

  public function mcp_onboarding_notice() {
    $screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
    $onOurScreens = $screen && ( $screen->id === 'plugins' || strpos( $screen->id, 'mwai' ) !== false );
    if ( !$onOurScreens ) {
      return;
    }
    if ( isset( $_GET['mwai_mcp_enabled'] ) && $this->core->get_option( 'module_mcp' ) ) {
      echo '<div class="notice notice-success is-dismissible"><p>'
        . esc_html__( 'MCP is on. You can go back to ChatGPT or Claude and continue.', 'ai-engine' )
        . '</p></div>';
      return;
    }
    if ( !$this->mcp_onboarding_applies() ) {
      return;
    }
    $action = esc_url( admin_url( 'admin-post.php' ) );
    $nonce = wp_nonce_field( 'mwai_mcp_onboarding', '_wpnonce', true, false );
    $back = '<input type="hidden" name="back" value="' . esc_attr( $screen->id === 'plugins' ? 'plugins' : 'settings' ) . '">';
    echo '<div class="notice notice-info"><p><strong>'
      . esc_html__( 'Connecting ChatGPT or Claude to this site?', 'ai-engine' ) . '</strong> '
      . esc_html__( 'Turn on MCP to finish. You can turn it off any time in AI Engine → Modules.', 'ai-engine' )
      . '</p><div style="display:flex;gap:8px;margin:0 0 10px;">'
      . '<form method="post" action="' . $action . '" style="margin:0;">' . $nonce . $back
      . '<input type="hidden" name="action" value="mwai_mcp_onboarding"><input type="hidden" name="do" value="enable">'
      . '<button type="submit" class="button button-primary">' . esc_html__( 'Turn on MCP', 'ai-engine' ) . '</button></form>'
      . '<form method="post" action="' . $action . '" style="margin:0;">' . $nonce . $back
      . '<input type="hidden" name="action" value="mwai_mcp_onboarding"><input type="hidden" name="do" value="dismiss">'
      . '<button type="submit" class="button">' . esc_html__( 'No thanks', 'ai-engine' ) . '</button></form>'
      . '</div></div>';
  }

  /**
  * OpenAI shuts its reusable prompts down on 2026-11-30, and a chatbot in Prompt mode stops
  * answering that day. The warning in the chatbot's own settings only reaches whoever opens
  * them, so the site's admins are told here too, on the Dashboard, the Plugins screen and
  * AI Engine's screens, until no chatbot uses the mode any more.
  * TODO: remove with the Prompt mode itself, after 2027-05-30.
  */
  public function prompt_mode_notice() {
    if ( !$this->core->can_access_settings() ) {
      return;
    }
    $screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
    $shown = $screen && ( in_array( $screen->id, [ 'dashboard', 'plugins' ], true ) || strpos( $screen->id, 'mwai' ) !== false );
    if ( !$shown ) {
      return;
    }
    $names = [];
    foreach ( (array) $this->core->get_chatbots() as $chatbot ) {
      if ( ( $chatbot['mode'] ?? '' ) === 'prompt' ) {
        $names[] = $chatbot['name'] ?? $chatbot['botId'] ?? '';
      }
    }
    $names = array_unique( array_filter( $names ) );
    if ( empty( $names ) ) {
      return;
    }
    $over = time() >= strtotime( '2026-11-30 00:00:00 UTC' );
    $title = $over
      ? __( 'OpenAI has removed its Prompts.', 'ai-engine' )
      : __( 'OpenAI is removing its Prompts on November 30, 2026.', 'ai-engine' );
    $text = sprintf(
      /* translators: %s is a list of chatbot names. */
      $over
        ? _n( 'This chatbot uses the Prompt mode and no longer answers: %s.', 'These chatbots use the Prompt mode and no longer answer: %s.', count( $names ), 'ai-engine' )
        : _n( 'This chatbot uses the Prompt mode and stops answering on that date: %s.', 'These chatbots use the Prompt mode and stop answering on that date: %s.', count( $names ), 'ai-engine' ),
      implode( ', ', $names )
    );
    $how = __( 'In AI Engine → Chatbots, switch their Mode to Chat and paste the prompt\'s text into Instructions.', 'ai-engine' );
    echo '<div class="notice ' . ( $over ? 'notice-error' : 'notice-warning' ) . '"><p><strong>'
      . esc_html( $title ) . '</strong> ' . esc_html( $text ) . ' ' . esc_html( $how ) . '</p></div>';
  }

  // Checks the chatbot and Knowledge moments once a day, in the admin only: counting on every
  // chatbot reply would add a write to each answer.
  public function review_moments() {
    if ( get_transient( 'mwai_review_moments_checked' ) ) {
      return;
    }
    set_transient( 'mwai_review_moments_checked', 1, DAY_IN_SECONDS );
    global $wpdb;
    $done = get_option( 'mwai_review_moments', [] );
    $done = is_array( $done ) ? $done : [];
    $exists = function ( $table ) use ( $wpdb ) {
      return $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) === $table;
    };
    $chats = $wpdb->prefix . 'mwai_chats';
    if ( empty( $done['chatbot'] ) && $exists( $chats ) && (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$chats}" ) >= 100 ) {
      Meow_MWAI_Core::bring_review_forward( 'chatbot' );
    }
    $vectors = $wpdb->prefix . 'mwai_vectors';
    if ( empty( $done['knowledge'] ) && $exists( $vectors ) ) {
      $ok = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$vectors} WHERE status = 'ok'" );
      $errors = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$vectors} WHERE status = 'error'" );
      if ( $ok >= 20 && $errors === 0 ) {
        Meow_MWAI_Core::bring_review_forward( 'knowledge' );
      }
    }
  }

  /**
  * A model the provider shuts down (constants/models.php: 'shutdown' and 'replacement'), still
  * chosen in a chatbot or as a site default. Before the date the admins are warned; after it
  * they are told which model answers in its place (the engine swaps it, the setting stays),
  * until they choose one themselves. Same screens as the notice above.
  * TODO: Check after 2027-07-22: remove if no model in constants/models.php has a 'shutdown' any more.
  */
  public function retired_models_notice() {
    if ( !$this->core->can_access_settings() ) {
      return;
    }
    $screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
    $shown = $screen && ( in_array( $screen->id, [ 'dashboard', 'plugins' ], true ) || strpos( $screen->id, 'mwai' ) !== false );
    if ( !$shown ) {
      return;
    }
    $providers = [
      'openai' => [ 'label' => 'OpenAI', 'models' => (array) apply_filters( 'mwai_openai_models', MWAI_OPENAI_MODELS ) ],
      'anthropic' => [ 'label' => 'Anthropic', 'models' => (array) apply_filters( 'mwai_anthropic_models', MWAI_ANTHROPIC_MODELS ) ],
    ];
    $retiring = [];
    $names = [];
    foreach ( $providers as $type => $provider ) {
      foreach ( $provider['models'] as $model ) {
        $names[ $model['model'] ] = $model['name'] ?? $model['model'];
        if ( !empty( $model['shutdown'] ) && !empty( $model['replacement'] ) ) {
          $retiring[ $model['model'] ] = $model + [ 'envType' => $type, 'provider' => $provider['label'] ];
        }
      }
    }
    $envTypes = [];
    foreach ( (array) $this->core->get_option( 'ai_envs' ) as $env ) {
      $envTypes[ $env['id'] ?? '' ] = $env['type'] ?? '';
    }
    $defaultEnv = (string) $this->core->get_option( 'ai_default_env' );
    $runsOn = function ( $model, $envId ) use ( $retiring, $envTypes, $defaultEnv ) {
      return isset( $retiring[ $model ] ) && ( $envTypes[ $envId ?: $defaultEnv ] ?? '' ) === $retiring[ $model ]['envType'];
    };
    // model => the places that use it
    $uses = [];
    foreach ( (array) $this->core->get_chatbots() as $chatbot ) {
      $model = (string) ( $chatbot['model'] ?? '' );
      if ( $runsOn( $model, (string) ( $chatbot['envId'] ?? '' ) ) ) {
        /* translators: %s is a chatbot name. */
        $uses[ $model ][] = sprintf( __( 'the chatbot "%s"', 'ai-engine' ), $chatbot['name'] ?? $chatbot['botId'] ?? '' );
      }
    }
    $defaults = [
      'ai_default' => __( 'the default model', 'ai-engine' ),
      'ai_fast_default' => __( 'the fast model', 'ai-engine' ),
      'ai_vision_default' => __( 'the vision model', 'ai-engine' ),
      'ai_json_default' => __( 'the JSON model', 'ai-engine' ),
    ];
    foreach ( $defaults as $key => $label ) {
      $model = (string) $this->core->get_option( $key . '_model' );
      if ( $runsOn( $model, (string) $this->core->get_option( $key . '_env' ) ) ) {
        $uses[ $model ][] = $label;
      }
    }
    foreach ( $uses as $id => $places ) {
      $over = time() >= strtotime( $retiring[ $id ]['shutdown'] . ' 00:00:00 UTC' );
      $date = date_i18n( get_option( 'date_format' ), strtotime( $retiring[ $id ]['shutdown'] . ' 12:00:00 UTC' ) );
      $replacement = $names[ $retiring[ $id ]['replacement'] ] ?? $retiring[ $id ]['replacement'];
      $title = sprintf(
        /* translators: %1$s is a provider (OpenAI, Anthropic), %2$s a model name, %3$s a date. */
        $over ? __( '%1$s shut %2$s down on %3$s.', 'ai-engine' ) : __( '%1$s shuts %2$s down on %3$s.', 'ai-engine' ),
        $retiring[ $id ]['provider'],
        $names[ $id ],
        $date
      );
      $text = sprintf(
        /* translators: %1$s is a list of places (chatbots, default models), %2$s the model used instead. */
        $over
          ? __( 'It is still chosen for %1$s, so AI Engine uses %2$s in its place. Choose a model there to decide yourself.', 'ai-engine' )
          : __( 'It is chosen for %1$s. From that day AI Engine will use %2$s in its place, so nothing stops working. Choose a model there to decide yourself.', 'ai-engine' ),
        implode( ', ', array_unique( $places ) ),
        $replacement
      );
      echo '<div class="notice notice-warning"><p><strong>' . esc_html( $title ) . '</strong> ' . esc_html( $text ) . '</p></div>';
    }
  }

  public function mcp_onboarding_action() {
    if ( !$this->core->can_access_settings() ) {
      wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'ai-engine' ), 403 );
    }
    check_admin_referer( 'mwai_mcp_onboarding' );
    $back = ( $_POST['back'] ?? '' ) === 'plugins' ? admin_url( 'plugins.php' ) : admin_url( 'admin.php?page=mwai_settings' );
    if ( ( $_POST['do'] ?? '' ) === 'enable' ) {
      $this->core->enable_mcp_module();
      $back = add_query_arg( 'mwai_mcp_enabled', '1', $back );
    }
    else {
      update_option( 'mwai_mcp_notice_dismissed', 1, false );
    }
    wp_safe_redirect( $back );
    exit;
  }
  #endregion

  public function app_menu() {
    // The menu is only registered when can_access_settings() passed (see __construct).
    // Pass a low cap here so WordPress doesn't hide the submenu from filter-approved
    // users who don't have manage_options. The page callback re-checks access for
    // defense in depth.
    add_submenu_page(
      'meowapps-main-menu',
      'AI Engine',
      'AI Engine',
      'read',
      'mwai_settings',
      [ $this, 'admin_settings' ]
    );
  }

  public function admin_settings() {
    if ( !$this->core->can_access_settings() ) {
      wp_die( __( 'Sorry, you are not allowed to access this page.', 'ai-engine' ), 403 );
    }
    echo '<div id="mwai-admin-settings"></div>';
  }
}
