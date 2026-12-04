<?php

// What every MCP tool needs to know about page builders, in one place: which builder owns a
// page, which generic tools would wreck it, which tools to use instead, and what to clear
// after an edit. It registers no tool.
//
// A page owned by a builder is not ordinary content. On some (Elementor, Beaver Builder,
// Bricks, Breakdance, Oxygen, SiteOrigin) the visitor sees a layout kept in custom fields, and
// post_content is only a copy: an assistant edited the copy, reported success, and nothing
// changed. On others (Divi, WPBakery, Avada, Flatsome) the content is the layout itself, and
// replacing it with blocks or prose loses the design. The guard below refuses those calls and
// names the right tool, on every site, whatever tool sets are on.
class Meow_MWAI_Labs_MCP_Builders {
  // How a builder keeps a page: in custom fields ("meta": post_content is a copy), as its own
  // shortcodes in post_content, or as its own blocks in post_content.
  private const BUILDERS = [
    'elementor' => [ 'name' => 'Elementor', 'storage' => 'meta', 'keys' => [ '_elementor_data', '_elementor_page_settings' ] ],
    'beaver' => [ 'name' => 'Beaver Builder', 'storage' => 'meta',
      'keys' => [ '_fl_builder_data', '_fl_builder_draft', '_fl_builder_data_settings', '_fl_builder_draft_settings' ] ],
    'bricks' => [ 'name' => 'Bricks', 'storage' => 'meta',
      'keys' => [ '_bricks_page_content_2', '_bricks_page_header_2', '_bricks_page_footer_2' ] ],
    'breakdance' => [ 'name' => 'Breakdance', 'storage' => 'meta', 'keys' => [] ],
    'siteorigin' => [ 'name' => 'SiteOrigin Page Builder', 'storage' => 'meta', 'keys' => [ 'panels_data' ] ],
    'divi' => [ 'name' => 'Divi', 'storage' => 'shortcodes', 'keys' => [] ],
    'wpbakery' => [ 'name' => 'WPBakery', 'storage' => 'shortcodes', 'keys' => [] ],
    'avada' => [ 'name' => 'Avada', 'storage' => 'shortcodes', 'keys' => [] ],
    'flatsome' => [ 'name' => 'Flatsome', 'storage' => 'shortcodes', 'keys' => [] ],
    'divi5' => [ 'name' => 'Divi 5', 'storage' => 'blocks', 'keys' => [] ],
  ];

  public function __construct() {
    // Before the tools themselves (priority 10), so a refused call never runs.
    add_filter( 'mwai_mcp_callback', [ $this, 'guard' ], 4, 3 );
    add_action( 'mwai_mcp_post_changed', [ __CLASS__, 'clear_builder_cache' ] );
    add_filter( 'mwai_mcp_instructions', [ $this, 'instructions' ] );
  }

  // Bricks writes its guidance for the MCP Adapter, where its tools have other names. Its own
  // guide stays the reference (bricks_start-here): this only says how its names read here.
  public function instructions( $instructions ) {
    $instructions = is_string( $instructions ) ? trim( $instructions ) : '';
    if ( !self::active( 'bricks' ) ) {
      return $instructions;
    }
    if ( !self::has_tool( 'bricks_start-here' ) ) {
      return $instructions . ' Pages built with Bricks are shown from its layout, not from post_content, and the AI tools of Bricks are off on this site: the content of those pages cannot be edited from here (title, slug and status can). Say so instead of trying another tool.';
    }
    return $instructions . ' Bricks is installed and its own tools are here with the "bricks_" prefix. Call bricks_start-here before your first Bricks change and follow it: where it writes a tool as "bricks-name", call "bricks_name" here, and where it says "mcp-adapter-execute-ability", call bricks_execute-ability. A page built with Bricks is shown from its layout, not from post_content: change it only with the bricks_ tools (title, slug and status stay editable with wp_update_post).';
  }

  #region Detection
  // Whether the builder's code is running on this site.
  private static function active( string $slug ): bool {
    switch ( $slug ) {
      case 'elementor':
        return defined( 'ELEMENTOR_VERSION' );
      case 'beaver':
        return class_exists( 'FLBuilderModel' );
      case 'bricks':
        return defined( 'BRICKS_VERSION' );
      case 'breakdance':
        return Meow_MWAI_Labs_MCP_Breakdance::active();
      case 'siteorigin':
        return class_exists( 'SiteOrigin_Panels' );
      case 'divi5':
        return defined( 'ET_BUILDER_VERSION' ) || defined( 'ET_BUILDER_PLUGIN_VERSION' );
    }
    return in_array( self::BUILDERS[$slug]['name'], Meow_MWAI_Labs_MCP_Shortcodes::builders(), true );
  }

  private static function describe( string $slug ): array {
    $builder = self::BUILDERS[$slug] + [ 'slug' => $slug ];
    if ( $slug === 'breakdance' ) {
      $builder['name'] = Meow_MWAI_Labs_MCP_Breakdance::label();
      $builder['keys'] = [ Meow_MWAI_Labs_MCP_Breakdance::data_key() ];
    }
    return $builder;
  }

  // The builder that owns this page ([ slug, name, storage, keys ]), or null for ordinary
  // content. A builder that is installed but not used on this page does not own it.
  public static function of( $post ): ?array {
    $post = get_post( $post );
    if ( !$post ) {
      return null;
    }
    $id = (int) $post->ID;
    if ( self::active( 'elementor' ) && get_post_meta( $id, '_elementor_edit_mode', true ) === 'builder' ) {
      return self::describe( 'elementor' );
    }
    if ( self::active( 'beaver' ) && get_post_meta( $id, '_fl_builder_enabled', true ) ) {
      return self::describe( 'beaver' );
    }
    // Bricks shows its own layout unless the page was switched back to the WordPress editor.
    if ( self::active( 'bricks' ) && get_post_meta( $id, '_bricks_editor_mode', true ) !== 'wordpress'
      && !empty( get_post_meta( $id, '_bricks_page_content_2', true ) ) ) {
      return self::describe( 'bricks' );
    }
    if ( self::active( 'breakdance' ) && Meow_MWAI_Labs_MCP_Breakdance::owns( $id ) ) {
      return self::describe( 'breakdance' );
    }
    if ( self::active( 'siteorigin' ) ) {
      $panels = get_post_meta( $id, 'panels_data', true );
      if ( is_array( $panels ) && !empty( $panels['widgets'] ) ) {
        return self::describe( 'siteorigin' );
      }
    }
    $content = (string) $post->post_content;
    if ( strpos( $content, '<!-- wp:divi/' ) !== false && self::active( 'divi5' ) ) {
      return self::describe( 'divi5' );
    }
    $shortcodes = Meow_MWAI_Labs_MCP_Shortcodes::builder_of( $content );
    return $shortcodes ? self::describe( strtolower( $shortcodes ) ) : null;
  }

  // Whether this content still carries the builder's own layout.
  private static function keeps_layout( array $builder, string $content ): bool {
    if ( $builder['storage'] === 'blocks' ) {
      return strpos( $content, '<!-- wp:divi/' ) !== false;
    }
    return Meow_MWAI_Labs_MCP_Shortcodes::builder_of( $content ) === $builder['name'];
  }
  #endregion

  #region Which tools to use
  private static function tool_names(): array {
    static $names = null;
    if ( $names === null ) {
      $names = array_column( (array) apply_filters( 'mwai_mcp_tools', [] ), 'name' );
    }
    return $names;
  }

  private static function has_tool( string $name ): bool {
    return in_array( $name, self::tool_names(), true );
  }

  private static function has_tool_prefix( string $prefix ): bool {
    foreach ( self::tool_names() as $name ) {
      if ( is_string( $name ) && strpos( $name, $prefix ) === 0 ) {
        return true;
      }
    }
    return false;
  }

  // What to do with a page of this builder, in one or two sentences for the assistant.
  public static function next_step( array $builder ): string {
    $cannot = 'so the content of this page cannot be edited from here; its title, slug and status still can. Tell the user instead of trying another tool.';
    $common = 'Read it with wp_builder_get_page and change it with the other wp_builder_ tools.';
    // The common builder tools, when they are on, are the ones to use on the builders they cover.
    if ( self::has_tool( 'wp_builder_get_page' ) && !in_array( $builder['slug'], [ 'bricks', 'breakdance', 'siteorigin' ], true ) ) {
      return $common;
    }
    switch ( $builder['slug'] ) {
      case 'elementor':
      case 'beaver':
        return 'The page builder tools are off on this site (AI Engine → Settings → MCP → Tools), ' . $cannot;
      case 'bricks':
        return self::has_tool( 'bricks_start-here' )
          ? 'Read and change it with the bricks_ tools only: call bricks_start-here first if you have not, and follow it.'
          : 'The AI tools of Bricks are off on this site (Bricks → AI in the WordPress admin, and "Page builders" in AI Engine → Settings → MCP), ' . $cannot;
      case 'breakdance':
        $prefix = Meow_MWAI_Labs_MCP_Breakdance::tool_prefix();
        return $prefix && self::has_tool( $prefix . '_edit-post' )
          ? sprintf( 'Read the page with %1$s_get-post-tree and edit it with %1$s_edit-post (call %1$s_get-instructions first if you have not).', $prefix )
          : sprintf( 'The agent tools of %s are off on this site, ', $builder['name'] ) . $cannot;
      case 'siteorigin':
        return self::has_tool( 'siteorigin-panels_layout-update' )
          ? 'Read it with siteorigin-panels_layout-get and change it with siteorigin-panels_layout-update.'
          : 'SiteOrigin\'s own tools are not available here (they need "Abilities" in AI Engine → Settings → MCP), ' . $cannot;
      case 'divi5':
        return 'Read it with wp_get_blocks and change it with wp_edit_blocks, which keep the Divi modules.';
    }
    return 'Read it with wp_get_shortcodes and change it with wp_edit_shortcodes, which keep the layout.';
  }

  // What wp_get_post says about a builder page, so the assistant picks the right tool at once.
  public static function note( array $builder ): string {
    $what = [
      'meta' => 'what visitors see is its layout, and post_content is only a copy',
      'shortcodes' => 'the content is a tree of its shortcodes, so do not replace it with blocks or plain HTML',
      'blocks' => 'the content is made of its own blocks, so do not replace it with other blocks or plain HTML',
    ][ $builder['storage'] ];
    return sprintf( 'Built with %s: %s. %s', $builder['name'], $what, self::next_step( $builder ) );
  }
  #endregion

  #region Guard
  private static function post_id_of( array $a ): int {
    foreach ( [ 'ID', 'post_id', 'id' ] as $key ) {
      if ( isset( $a[$key] ) && is_scalar( $a[$key] ) && $a[$key] !== '' ) {
        return (int) $a[$key];
      }
    }
    return 0;
  }

  // An object argument, which some clients send as a JSON string.
  private static function object_arg( $value ): array {
    $value = is_string( $value ) ? json_decode( $value, true ) : $value;
    return is_array( $value ) ? $value : [];
  }

  // The post_content a wp_update_post call would write, or null when it leaves it alone.
  private static function new_content( array $a ): ?string {
    $fields = self::object_arg( $a['fields'] ?? null );
    if ( array_key_exists( 'post_content', $fields ) ) {
      return (string) $fields['post_content'];
    }
    return array_key_exists( 'post_content', $a ) ? (string) $a['post_content'] : null;
  }

  // The builder's own custom field this call would write or delete, or null.
  private static function layout_key( string $tool, array $a, array $keys ): ?string {
    $named = [];
    if ( $tool === 'wp_update_post' ) {
      $named = array_keys( self::object_arg( $a['meta_input'] ?? null ) );
    }
    elseif ( $tool === 'wp_update_post_meta' || $tool === 'wp_delete_post_meta' ) {
      $named = array_keys( self::object_arg( $a['meta'] ?? null ) );
      if ( isset( $a['key'] ) && is_string( $a['key'] ) ) {
        $named[] = $a['key'];
      }
    }
    $hit = array_values( array_intersect( $keys, $named ) );
    return $hit ? $hit[0] : null;
  }

  // Why this call must not run on a page of this builder, or null when it is harmless there.
  private static function refusal( string $tool, array $a, array $builder ): ?string {
    $key = self::layout_key( $tool, $a, $builder['keys'] );
    if ( $key !== null ) {
      return 'the "' . $key . '" custom field is the builder\'s saved layout, and writing it directly can break the page';
    }
    $dry = !empty( $a['dry_run'] );
    if ( $builder['storage'] === 'meta' ) {
      $no_effect = 'its visible content is the builder\'s layout, not post_content, so this would change nothing on the page';
      switch ( $tool ) {
        case 'wp_write_blocks':
        case 'wp_edit_blocks':
        case 'wp_insert_block_pattern':
        case 'wp_edit_shortcodes':
          return $dry ? null : $no_effect;
        case 'wp_alter_post':
          return ( $a['field'] ?? 'post_content' ) === 'post_content' ? $no_effect : null;
        case 'wp_update_post':
          return self::new_content( $a ) !== null ? $no_effect : null;
      }
      return null;
    }
    // The content is the layout: text edits inside it are fine, replacing it is not.
    $lost = 'its content is the builder\'s layout, and this would replace it or write ordinary blocks next to it';
    switch ( $tool ) {
      case 'wp_write_blocks':
      case 'wp_insert_block_pattern':
        return $dry ? null : $lost;
      case 'wp_edit_blocks':
        return $builder['storage'] === 'shortcodes' && !$dry ? $lost : null;
      case 'wp_update_post':
        $content = self::new_content( $a );
        return $content !== null && !self::keeps_layout( $builder, $content )
          ? 'its content is the builder\'s layout, and the new content no longer has it, so the design would be lost' : null;
    }
    return null;
  }

  // Never answers a call: it throws, which the MCP server reports to the assistant as a failed
  // tool, or passes $prev on untouched.
  public function guard( $prev, $tool, $args ) {
    if ( $prev !== null || !is_string( $tool ) || !is_array( $args ) || strpos( $tool, 'wp_' ) !== 0 ) {
      return $prev;
    }
    $post_id = self::post_id_of( $args );
    $builder = $post_id ? self::of( $post_id ) : null;
    $reason = $builder ? self::refusal( $tool, $args, $builder ) : null;
    if ( $reason === null ) {
      return $prev;
    }
    throw new Exception( sprintf( 'Post #%1$d is built with %2$s: %3$s. Nothing was changed. %4$s', $post_id, $builder['name'], $reason, self::next_step( $builder ) ) );
  }
  #endregion

  #region After an edit
  // Every tool that changes a page calls this: WordPress's own cache, the page cache plugins,
  // then (through the action) the builder's own files.
  public static function purge( int $post_id, array $context = [] ): void {
    static $done = [];
    if ( $post_id <= 0 || isset( $done[$post_id] ) ) {
      return;
    }
    $done[$post_id] = true;
    clean_post_cache( $post_id );
    $context = wp_parse_args( $context, [ 'source' => 'mcp', 'tool' => null, 'batch' => false ] );
    do_action( 'mwai_mcp_post_changed', $post_id, $context );
    do_action( 'litespeed_purge_post', $post_id );
    if ( function_exists( 'rocket_clean_post' ) ) {
      rocket_clean_post( $post_id );
    }
  }

  // Builders keep a CSS file per page, built from the content: without this an edit could
  // show with the old styles, or not show at all. Each call is the builder's own, guarded.
  public static function clear_builder_cache( $post_id ): void {
    $post_id = (int) $post_id;
    $builder = $post_id ? self::of( $post_id ) : null;
    if ( !$builder ) {
      return;
    }
    switch ( $builder['slug'] ) {
      case 'divi':
      case 'divi5':
        if ( class_exists( 'ET_Core_PageResource' ) && is_callable( [ 'ET_Core_PageResource', 'remove_static_resources' ] ) ) {
          ET_Core_PageResource::remove_static_resources( $post_id, 'all' );
        }
        break;
      case 'wpbakery':
        // WPBakery rebuilds its CSS on the next view when these two are missing.
        delete_post_meta( $post_id, '_wpb_shortcodes_default_css_updated' );
        delete_post_meta( $post_id, '_wpb_shortcodes_custom_css_updated' );
        break;
      case 'avada':
        if ( function_exists( 'fusion_reset_all_caches' ) ) {
          fusion_reset_all_caches( [ 'compiled_css' => true, 'all_caches' => false ] );
        }
        break;
    }
  }
  #endregion

  #region For the site's summary
  // The builders installed on this site, for wp_get_diagnostics: what a fleet needs to plan a
  // job. "pages" counts published and draft pages each builder owns.
  public static function installed(): array {
    global $wpdb;
    $versions = [
      'elementor' => defined( 'ELEMENTOR_VERSION' ) ? ELEMENTOR_VERSION : null,
      'beaver' => defined( 'FL_BUILDER_VERSION' ) ? FL_BUILDER_VERSION : null,
      'bricks' => defined( 'BRICKS_VERSION' ) ? BRICKS_VERSION : null,
      'breakdance' => defined( '__BREAKDANCE_VERSION' ) ? __BREAKDANCE_VERSION : null,
      'siteorigin' => defined( 'SITEORIGIN_PANELS_VERSION' ) ? SITEORIGIN_PANELS_VERSION : null,
      'divi' => defined( 'ET_BUILDER_PRODUCT_VERSION' ) ? ET_BUILDER_PRODUCT_VERSION : ( defined( 'ET_BUILDER_VERSION' ) ? ET_BUILDER_VERSION : null ),
      'wpbakery' => defined( 'WPB_VC_VERSION' ) ? WPB_VC_VERSION : null,
      'avada' => defined( 'FUSION_BUILDER_VERSION' ) ? FUSION_BUILDER_VERSION : null,
      'flatsome' => defined( 'UX_BUILDER_VERSION' ) ? UX_BUILDER_VERSION : null,
    ];
    $versions['divi5'] = $versions['divi'];
    $live = "post_status IN ('publish','draft','pending','private','future') AND post_type NOT IN ('revision','nav_menu_item')";
    $by_meta = [
      'elementor' => [ '_elementor_edit_mode', 'builder' ], 'beaver' => [ '_fl_builder_enabled', '1' ],
      'bricks' => [ '_bricks_page_content_2', null ], 'siteorigin' => [ 'panels_data', null ],
    ];
    $by_content = [ 'divi' => '[et_pb_', 'wpbakery' => '[vc_', 'avada' => '[fusion_', 'flatsome' => '[ux_', 'divi5' => '<!-- wp:divi/' ];
    $out = [];
    foreach ( array_keys( self::BUILDERS ) as $slug ) {
      if ( !self::active( $slug ) ) {
        continue;
      }
      $builder = self::describe( $slug );
      if ( isset( $by_meta[$slug] ) ) {
        list( $key, $value ) = $by_meta[$slug];
        $sql = "SELECT COUNT(DISTINCT p.ID) FROM {$wpdb->posts} p JOIN {$wpdb->postmeta} m ON m.post_id = p.ID WHERE $live AND m.meta_key = %s";
        $pages = $value === null ? $wpdb->get_var( $wpdb->prepare( $sql . " AND m.meta_value <> ''", $key ) )
          : $wpdb->get_var( $wpdb->prepare( $sql . ' AND m.meta_value = %s', $key, $value ) );
      }
      elseif ( $slug === 'breakdance' ) {
        $pages = $wpdb->get_var( $wpdb->prepare(
          "SELECT COUNT(DISTINCT p.ID) FROM {$wpdb->posts} p JOIN {$wpdb->postmeta} m ON m.post_id = p.ID WHERE $live AND m.meta_key = %s AND m.meta_value <> ''",
          $builder['keys'][0]
        ) );
      }
      else {
        $pages = $wpdb->get_var( $wpdb->prepare(
          "SELECT COUNT(*) FROM {$wpdb->posts} WHERE $live AND post_content LIKE %s",
          '%' . $wpdb->esc_like( $by_content[$slug] ) . '%'
        ) );
      }
      $out[] = [ 'slug' => $slug, 'name' => $builder['name'], 'version' => $versions[$slug] ?? null, 'pages' => (int) $pages ];
    }
    return $out;
  }
  #endregion
}
