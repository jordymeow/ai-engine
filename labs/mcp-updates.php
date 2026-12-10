<?php

// Updates over MCP: see what waits, update one plugin or theme, all of them, or WordPress
// itself. Free, like updating from the Plugins screen is (Jordy, 2026-11-28). They use
// WordPress's own upgrader and the update sources WordPress already knows, nothing else.
// The Pro plugin and theme modules reuse the helpers here for their installers.
class Meow_MWAI_Labs_MCP_Updates {
  public function __construct() {
    add_action( 'rest_api_init', [ $this, 'rest_api_init' ] );
  }

  public function rest_api_init() {
    add_filter( 'mwai_mcp_tools', [ $this, 'register_tools' ] );
    add_filter( 'mwai_mcp_callback', [ $this, 'handle_call' ], 10, 4 );
  }

  #region Helpers
  public static function plugin_file_for_slug( string $slug ): string {
    if ( !$slug ) {
      return '';
    }
    if ( !function_exists( 'get_plugins' ) ) {
      require_once ABSPATH . 'wp-admin/includes/plugin.php';
    }
    foreach ( array_keys( get_plugins() ) as $file ) {
      $dir = dirname( $file );
      $found = $dir !== '.' ? $dir : basename( $file, '.php' );
      // Slugs arrive lowercased (sanitize_key), folders are not always: "LayerSlider".
      if ( strtolower( $found ) === strtolower( $slug ) ) {
        return $file;
      }
    }
    return '';
  }

  /** Load the wp-admin pieces the installer and the updater need: REST does not load them. */
  public static function load_upgrader(): void {
    if ( !function_exists( 'get_plugins' ) ) {
      require_once ABSPATH . 'wp-admin/includes/plugin.php';
    }
    if ( !function_exists( 'themes_api' ) ) {
      require_once ABSPATH . 'wp-admin/includes/theme.php';
    }
    if ( !function_exists( 'plugins_api' ) ) {
      require_once ABSPATH . 'wp-admin/includes/plugin-install.php';
    }
    if ( !function_exists( 'request_filesystem_credentials' ) ) {
      require_once ABSPATH . 'wp-admin/includes/file.php';
    }
    if ( !function_exists( 'show_message' ) ) {
      require_once ABSPATH . 'wp-admin/includes/misc.php';
    }
    if ( !class_exists( 'Plugin_Upgrader' ) ) {
      require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
    }
  }

  /**
  * What has an update waiting: WordPress, plugins and themes. Forces a fresh check: the cached
  * answer WordPress keeps is refreshed twice a day only, so a listing could be 12 hours late.
  */
  public static function pending_updates(): array {
    self::load_upgrader();
    require_once ABSPATH . 'wp-admin/includes/update.php';
    global $wp_version;
    wp_version_check( [], true );
    wp_clean_plugins_cache( true );
    wp_update_plugins();
    wp_clean_themes_cache( true );
    wp_update_themes();

    $core = null;
    $branch = implode( '.', array_slice( explode( '.', $wp_version ), 0, 2 ) );
    foreach ( (array) get_core_updates() as $offer ) {
      if ( ( $offer->response ?? '' ) === 'upgrade' && !empty( $offer->current ) && ( !$core || version_compare( $offer->current, $core, '>' ) ) ) {
        $core = $offer->current;
      }
    }
    $plugins = [];
    $all = get_plugins();
    $updates = get_site_transient( 'update_plugins' );
    foreach ( (array) ( $updates->response ?? [] ) as $file => $info ) {
      if ( empty( $all[ $file ] ) || empty( $info->new_version ) ) {
        continue;
      }
      $plugins[] = [
        'slug' => dirname( $file ) !== '.' ? dirname( $file ) : basename( $file, '.php' ),
        'file' => $file,
        'name' => $all[ $file ]['Name'],
        'version' => $all[ $file ]['Version'],
        'update' => $info->new_version,
        'active' => is_plugin_active( $file ),
        // False when the update cannot be downloaded, usually a Pro plugin without an active licence.
        'package' => !empty( $info->package ),
      ];
    }
    $themes = [];
    $updates = get_site_transient( 'update_themes' );
    foreach ( (array) ( $updates->response ?? [] ) as $slug => $info ) {
      $theme = wp_get_theme( $slug );
      if ( !$theme->exists() || empty( $info['new_version'] ) ) {
        continue;
      }
      $themes[] = [
        'slug' => $slug,
        'name' => $theme->get( 'Name' ),
        'version' => $theme->get( 'Version' ),
        'update' => $info['new_version'],
        'active' => get_stylesheet() === $slug || get_template() === $slug,
        'package' => !empty( $info['package'] ),
      ];
    }
    return [
      'wordpress' => [
        'version' => $wp_version,
        'update' => $core,
        'major' => $core ? implode( '.', array_slice( explode( '.', $core ), 0, 2 ) ) !== $branch : false,
      ],
      'plugins' => $plugins,
      'themes' => $themes,
      'total' => count( $plugins ) + count( $themes ) + ( $core ? 1 : 0 ),
    ];
  }

  /** Turn an Automatic_Upgrader_Skin transcript into one readable line. */
  public static function upgrader_error( $skin, string $fallback ): string {
    $messages = [];
    if ( method_exists( $skin, 'get_upgrade_messages' ) ) {
      foreach ( (array) $skin->get_upgrade_messages() as $message ) {
        $message = trim( wp_strip_all_tags( (string) $message ) );
        if ( $message !== '' ) {
          $messages[] = $message;
        }
      }
    }
    if ( method_exists( $skin, 'get_errors' ) ) {
      $errors = $skin->get_errors();
      if ( is_wp_error( $errors ) && $errors->has_errors() ) {
        $messages[] = $errors->get_error_message();
      }
    }
    return $messages ? implode( ' ', array_slice( $messages, -3 ) ) : $fallback;
  }

  /** AI Engine cannot replace its own files while it is serving the request doing it. */
  public static function assert_not_self( string $slug ): void {
    if ( $slug === dirname( plugin_basename( MWAI_ENTRY ) ) ) {
      throw new Exception(
        'AI Engine cannot install or update itself over MCP: the files being replaced are the ones '
        . 'running this request. Use the WordPress Plugins screen for that.'
      );
    }
  }

  /**
  * Update one plugin and leave it as active as it was. Plugin_Upgrader::upgrade() switches an
  * active plugin off before replacing its files, and only the Plugins screen switches it back
  * on (in an iframe): from here every updated plugin stayed off (found in review, 2026-12-01,
  * confirmed on a test site). It is switched back on the way it was switched off: silently,
  * without running the plugin's activation hooks, and network-wide when it was.
  * Returns [ what upgrade() returned, a note when it could not be switched back on ].
  */
  private static function upgrade_plugin( string $file, $skin ): array {
    $wasActive = is_plugin_active( $file );
    $wasNetwork = is_multisite() && is_plugin_active_for_network( $file );
    $updated = ( new Plugin_Upgrader( $skin ) )->upgrade( $file );
    wp_clean_plugins_cache( false );
    $note = '';
    if ( $wasActive && !is_plugin_active( $file ) ) {
      $back = activate_plugin( $file, '', $wasNetwork, true );
      if ( is_wp_error( $back ) ) {
        $note = ' It was active before and could not be switched back on: ' . $back->get_error_message();
      }
    }
    return [ $updated, $note ];
  }
  #endregion

  #region Tools
  private function tools(): array {
    return [
      'wp_update_plugin' => [
        'name' => 'wp_update_plugin',
        'description' => 'Update an installed plugin to its latest version, whatever update source WordPress knows for it (the .org directory or the plugin own updater). Returns the version before and after.',
        'inputSchema' => [
          'type' => 'object',
          'properties' => [ 'slug' => [ 'type' => 'string' ] ],
          'required' => [ 'slug' ],
        ],
        'annotations' => [ 'readOnlyHint' => false, 'destructiveHint' => false, 'openWorldHint' => true ],
        'accessLevel' => 'admin',
      ],

      'wp_update_theme' => [
        'name' => 'wp_update_theme',
        'description' => 'Update an installed theme to its latest version, whatever update source WordPress knows for it. Returns the version before and after.',
        'inputSchema' => [
          'type' => 'object',
          'properties' => [ 'slug' => [ 'type' => 'string' ] ],
          'required' => [ 'slug' ],
        ],
        'annotations' => [ 'readOnlyHint' => false, 'destructiveHint' => false, 'openWorldHint' => true ],
        'accessLevel' => 'admin',
      ],

      'wp_list_updates' => [
        'name' => 'wp_list_updates',
        'description' => 'Everything that has an update waiting on this site, in one answer: WordPress itself, plugins and themes, each with its current and new version. Checks for updates first, so the answer is fresh. Use it before wp_update_all, and after it to verify.',
        'inputSchema' => [ 'type' => 'object', 'properties' => (object) [] ],
        'annotations' => [ 'readOnlyHint' => true, 'destructiveHint' => false, 'openWorldHint' => true ],
        'accessLevel' => 'admin',
      ],

      'wp_update_core' => [
        'name' => 'wp_update_core',
        'description' => 'Update WordPress itself. By default only to the latest release of the version it is on (7.1.2 to 7.1.5: fixes and security). Pass major=true to move to a new version (7.1 to 7.2), which can break plugins and themes: check with the user first. Returns the version before and after.',
        'inputSchema' => [
          'type' => 'object',
          'properties' => [ 'major' => [ 'type' => 'boolean', 'description' => 'Allow moving to a new WordPress version (default false).' ] ],
        ],
        'annotations' => [ 'readOnlyHint' => false, 'destructiveHint' => false, 'openWorldHint' => true ],
        'accessLevel' => 'admin',
      ],

      'wp_update_all' => [
        'name' => 'wp_update_all',
        'description' => 'Update every plugin and theme that has an update waiting (see wp_list_updates), one after the other, and report each result with its version before and after. A failure does not stop the others. Pass only=["slug", ...] to limit it to some plugins or themes. WordPress itself is not included: use wp_update_core. An update cannot be undone from here.',
        'inputSchema' => [
          'type' => 'object',
          'properties' => [
            'only' => [ 'type' => 'array', 'items' => [ 'type' => 'string' ], 'description' => 'Slugs of the plugins or themes to update. Leave out to update everything.' ],
            'plugins' => [ 'type' => 'boolean', 'description' => 'Update plugins (default true).' ],
            'themes' => [ 'type' => 'boolean', 'description' => 'Update themes (default true).' ],
          ],
        ],
        'annotations' => [ 'readOnlyHint' => false, 'destructiveHint' => false, 'openWorldHint' => true ],
        'accessLevel' => 'admin',
      ],
    ];
  }

  public function register_tools( array $prev ): array {
    $tools = $this->tools();
    foreach ( $tools as &$tool ) {
      $tool['category'] = 'Updates';
    }
    return array_merge( $prev, array_values( $tools ) );
  }

  public function handle_call( $prev, string $tool, array $a, int|string|null $id ) {
    if ( !empty( $prev ) || !isset( $this->tools()[ $tool ] ) ) {
      return $prev;
    }
    // These tools act on the whole site, so they refuse rather than run as another user.
    if ( !current_user_can( 'manage_options' ) ) {
      throw new Exception( 'This tool needs an account that can manage the site.', Meow_MWAI_Labs_MCP::DENIED_CODE );
    }
    switch ( $tool ) {
      case 'wp_update_plugin':
        $slug = sanitize_key( $a['slug'] ?? '' );
        self::assert_not_self( $slug );
        if ( !current_user_can( 'update_plugins' ) ) {
          throw new Exception(
            'This site does not allow updating plugins. That is the update_plugins capability, which '
            . 'the DISALLOW_FILE_MODS constant also removes.'
          );
        }
        self::load_upgrader();
        $path = self::plugin_file_for_slug( $slug );
        if ( !$path ) {
          throw new Exception( 'There is no installed plugin with the slug "' . $slug . '".' );
        }
        $before = get_plugins()[ $path ]['Version'] ?? 'unknown';

        // The update transient is only refreshed twice a day, so a plugin updated minutes ago
        // still looks current here. Force the check before deciding there is nothing to do.
        wp_clean_plugins_cache( true );
        wp_update_plugins();
        $updates = get_site_transient( 'update_plugins' );
        if ( empty( $updates->response[ $path ] ) ) {
          return 'The plugin "' . $slug . '" is already up to date (version ' . $before . ').';
        }

        $skin = new Automatic_Upgrader_Skin();
        [ $updated, $note ] = self::upgrade_plugin( $path, $skin );
        if ( is_wp_error( $updated ) ) {
          throw new Exception( $updated->get_error_message() . $note );
        }
        if ( !$updated ) {
          throw new Exception( self::upgrader_error( $skin, 'The update failed.' ) . $note );
        }
        $after = get_plugins()[ $path ]['Version'] ?? 'unknown';
        return 'Updated "' . $slug . '" from ' . $before . ' to ' . $after . '.' . $note;
        break;

      case 'wp_list_updates':
        return wp_json_encode( self::pending_updates(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );
        break;

      case 'wp_update_core':
        if ( !current_user_can( 'update_core' ) ) {
          throw new Exception(
            'This site does not allow updating WordPress. That is the update_core capability, which '
            . 'the DISALLOW_FILE_MODS constant also removes.'
          );
        }
        self::load_upgrader();
        require_once ABSPATH . 'wp-admin/includes/update.php';
        global $wp_version;
        $before = $wp_version;
        wp_version_check( [], true );
        $offer = null;
        foreach ( (array) get_core_updates() as $candidate ) {
          if ( ( $candidate->response ?? '' ) !== 'upgrade' || empty( $candidate->current ) ) {
            continue;
          }
          $sameBranch = implode( '.', array_slice( explode( '.', $candidate->current ), 0, 2 ) ) === implode( '.', array_slice( explode( '.', $before ), 0, 2 ) );
          if ( !$sameBranch && !rest_sanitize_boolean( $a['major'] ?? false ) ) {
            $majorWaiting = $candidate->current;
            continue;
          }
          if ( !$offer || version_compare( $candidate->current, $offer->current, '>' ) ) {
            $offer = $candidate;
          }
        }
        if ( !$offer ) {
          return 'WordPress is up to date (version ' . $before . ').'
            . ( !empty( $majorWaiting ) ? ' A new version, ' . $majorWaiting . ', is available: call again with major=true to move to it, after checking with the user.' : '' );
        }
        $skin = new Automatic_Upgrader_Skin();
        $upgrader = new Core_Upgrader( $skin );
        $result = $upgrader->upgrade( $offer );
        if ( is_wp_error( $result ) ) {
          throw new Exception( $result->get_error_message() );
        }
        if ( !$result ) {
          throw new Exception( self::upgrader_error( $skin, 'The WordPress update failed.' ) );
        }
        // The running request still holds the old version in memory: read it from the new file.
        $after = is_string( $result ) ? $result : $offer->current;
        return 'Updated WordPress from ' . $before . ' to ' . $after . '. Database changes, if any, run on the next visit to the admin.';
        break;

      case 'wp_update_all':
        self::load_upgrader();
        $only = array_values( array_filter( array_map( function ( $slug ) {
          return is_string( $slug ) ? sanitize_key( $slug ) : '';
        }, (array) ( $a['only'] ?? [] ) ) ) );
        // A list was given but nothing usable is in it: that must never mean "everything".
        if ( !empty( $a['only'] ) && empty( $only ) ) {
          throw new Exception( '"only" must be a list of plugin or theme slugs. Leave it out to update everything.' );
        }
        $wanted = function ( string $slug ) use ( $only ) {
          return empty( $only ) || in_array( sanitize_key( $slug ), $only, true );
        };
        // An assistant can send "false" as text, which PHP reads as true.
        foreach ( [ 'plugins', 'themes' ] as $kind ) {
          if ( isset( $a[ $kind ] ) ) {
            $a[ $kind ] = rest_sanitize_boolean( $a[ $kind ] );
          }
        }
        $pending = self::pending_updates();
        $self = dirname( plugin_basename( MWAI_ENTRY ) );
        $results = [];
        if ( !isset( $a['plugins'] ) || $a['plugins'] ) {
          if ( !empty( $pending['plugins'] ) && !current_user_can( 'update_plugins' ) ) {
            throw new Exception( 'This site does not allow updating plugins (the update_plugins capability, which DISALLOW_FILE_MODS also removes).' );
          }
          foreach ( $pending['plugins'] as $item ) {
            if ( !$wanted( $item['slug'] ) ) {
              continue;
            }
            $row = [ 'type' => 'plugin', 'slug' => $item['slug'], 'name' => $item['name'], 'from' => $item['version'] ];
            if ( $item['slug'] === $self ) {
              $results[] = $row + [ 'status' => 'skipped', 'message' => 'AI Engine cannot update itself over MCP: use the Plugins screen.' ];
              continue;
            }
            $skin = new Automatic_Upgrader_Skin();
            [ $updated, $note ] = self::upgrade_plugin( $item['file'], $skin );
            $now = get_plugins()[ $item['file'] ]['Version'] ?? null;
            if ( $note !== '' ) {
              $row['note'] = trim( $note );
            }
            if ( is_wp_error( $updated ) || !$updated || $now === $item['version'] ) {
              $results[] = $row + [ 'status' => 'failed', 'message' => is_wp_error( $updated ) ? $updated->get_error_message() : self::upgrader_error( $skin, 'The update failed.' ) ];
            }
            else {
              $results[] = $row + [ 'to' => $now, 'status' => 'updated' ];
            }
          }
        }
        if ( !isset( $a['themes'] ) || $a['themes'] ) {
          if ( !empty( $pending['themes'] ) && !current_user_can( 'update_themes' ) ) {
            throw new Exception( 'This site does not allow updating themes (the update_themes capability, which DISALLOW_FILE_MODS also removes).' );
          }
          foreach ( $pending['themes'] as $item ) {
            if ( !$wanted( $item['slug'] ) ) {
              continue;
            }
            $row = [ 'type' => 'theme', 'slug' => $item['slug'], 'name' => $item['name'], 'from' => $item['version'] ];
            $skin = new Automatic_Upgrader_Skin();
            $updated = ( new Theme_Upgrader( $skin ) )->upgrade( $item['slug'] );
            wp_clean_themes_cache();
            $now = wp_get_theme( $item['slug'] )->get( 'Version' );
            if ( is_wp_error( $updated ) || !$updated || $now === $item['version'] ) {
              $results[] = $row + [ 'status' => 'failed', 'message' => is_wp_error( $updated ) ? $updated->get_error_message() : self::upgrader_error( $skin, 'The update failed.' ) ];
            }
            else {
              $results[] = $row + [ 'to' => $now, 'status' => 'updated' ];
            }
          }
        }
        $count = function ( string $status ) use ( $results ) {
          return count( array_filter( $results, function ( $r ) use ( $status ) { return $r['status'] === $status; } ) );
        };
        return wp_json_encode( [
          'summary' => empty( $results ) ? 'Nothing to update.' : sprintf( '%d updated, %d failed, %d skipped.', $count( 'updated' ), $count( 'failed' ), $count( 'skipped' ) ),
          'results' => $results,
          'wordpress' => $pending['wordpress']['update'] ? 'WordPress ' . $pending['wordpress']['update'] . ' is available: use wp_update_core.' : 'WordPress is up to date.',
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );
        break;

      case 'wp_update_theme':
        $slug = sanitize_key( $a['slug'] ?? '' );
        if ( !current_user_can( 'update_themes' ) ) {
          throw new Exception(
            'This site does not allow updating themes. That is the update_themes capability, which '
            . 'the DISALLOW_FILE_MODS constant also removes.'
          );
        }
        self::load_upgrader();
        // The slug arrives lowercased, the folder is not always: "Divi", "Avada".
        foreach ( array_keys( wp_get_themes() ) as $folder ) {
          if ( strtolower( (string) $folder ) === $slug ) {
            $slug = (string) $folder;
          }
        }
        $theme = wp_get_theme( $slug );
        if ( !$slug || !$theme->exists() ) {
          throw new Exception( 'There is no installed theme with the slug "' . $slug . '".' );
        }
        $before = $theme->get( 'Version' );

        // The update transient is only refreshed twice a day, so a theme updated minutes ago
        // still looks current here. Force the check before deciding there is nothing to do.
        wp_clean_themes_cache( true );
        wp_update_themes();
        $updates = get_site_transient( 'update_themes' );
        if ( empty( $updates->response[ $slug ] ) ) {
          return 'The theme "' . $slug . '" is already up to date (version ' . $before . ').';
        }

        $skin = new Automatic_Upgrader_Skin();
        $upgrader = new Theme_Upgrader( $skin );
        $updated = $upgrader->upgrade( $slug );
        if ( is_wp_error( $updated ) ) {
          throw new Exception( $updated->get_error_message() );
        }
        if ( !$updated ) {
          throw new Exception( self::upgrader_error( $skin, 'The update failed.' ) );
        }
        wp_clean_themes_cache( false );
        $after = wp_get_theme( $slug )->get( 'Version' );
        return 'Updated "' . $slug . '" from ' . $before . ' to ' . $after . '.';
        break;
    }
    return $prev;
  }
  #endregion
}
