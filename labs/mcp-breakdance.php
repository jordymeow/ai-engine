<?php

// Breakdance (and Oxygen 6, same code base) bring their own agent tools through the WordPress
// Abilities API, and labs/mcp-abilities.php already turns them into MCP tools. This class adds
// what that bridge cannot know, and registers no tool of its own:
//
// 1. Instructions. Breakdance gives its ground rules ("call get-instructions first") to the MCP
//    Adapter only. They are appended to ours, with the names its tools have here.
// 2. Undo, for its tools that rewrite one page, restored through Breakdance's own save.
//
// The guard that keeps our content tools off its pages is in labs/mcp-builders.php, with the
// other builders, and works whether or not its agent tools are on.
//
// Found and specified by a user running both (HS 3515976198, 2026-11-16). Every call into
// Breakdance is guarded: without it, or after it renames a function, that part does nothing.
class Meow_MWAI_Labs_MCP_Breakdance {
  // Claude cuts a server's instructions at about 4 KB. Ours come first, so the vendor's rules
  // get what is left, cut at the end of a sentence.
  private const BUDGET = 3800;

  // Breakdance tools that rewrite the tree of one page (they all take post_id).
  private const TREE_TOOLS = [ 'edit-post', 'html-to-page', 'set-element-interactions', 'set-element-animations',
    'set-element-form', 'set-element-conditions', 'set-element-variable-overrides' ];

  public function __construct() {
    add_filter( 'mwai_mcp_instructions', [ $this, 'instructions' ] );
    add_filter( 'mwai_mcp_undo_targets', [ $this, 'undo_targets' ], 10, 3 );
    add_filter( 'mwai_mcp_undo_kinds', [ $this, 'undo_kinds' ] );
  }

  #region Breakdance
  public static function active(): bool {
    return function_exists( '\Breakdance\Data\get_meta' );
  }

  // "breakdance" or "oxygen", the prefix of its tools. Null when its agent tools are off.
  public static function tool_prefix(): ?string {
    if ( !self::active() || !function_exists( 'breakdance_mcp_ability_namespace' ) ) {
      return null;
    }
    $ns = (string) breakdance_mcp_ability_namespace();
    return $ns !== '' ? $ns : null;
  }

  public static function label(): string {
    return defined( 'BREAKDANCE_MODE' ) && BREAKDANCE_MODE === 'oxygen' ? 'Oxygen' : 'Breakdance';
  }

  // The post meta a page is kept in: _breakdance_data, or its Oxygen equivalent.
  public static function data_key(): string {
    $bdox = '\Breakdance\BreakdanceOxygen\Strings\__bdox';
    $prefix = function_exists( $bdox ) ? call_user_func( $bdox, '_meta_prefix' ) : null;
    return ( is_string( $prefix ) && $prefix !== '' ? $prefix : '_breakdance_' ) . 'data';
  }

  // The page as Breakdance stores it (a JSON string), or null when it has none.
  private static function read_tree( int $post_id ): ?string {
    if ( !$post_id || !self::active() ) {
      return null;
    }
    $json = call_user_func( '\Breakdance\Data\get_meta', $post_id, self::data_key(), 'tree_json_string' );
    return is_string( $json ) && $json !== '' ? $json : null;
  }

  // Whether Breakdance shows this page from its own layout.
  public static function owns( int $post_id ): bool {
    $tree = json_decode( (string) self::read_tree( $post_id ), true );
    return is_array( $tree ) && !empty( $tree['root']['children'] );
  }

  // The same three steps as Breakdance's save_document(), which also takes eight arguments we
  // have no business sending: store the tree, touch the post (its revision), rebuild the CSS.
  private static function write_tree( int $post_id, ?string $json ): void {
    if ( $json === null ) {
      delete_post_meta( $post_id, self::data_key() );
      clean_post_cache( $post_id );
      return;
    }
    if ( !function_exists( '\Breakdance\Data\set_meta' ) ) {
      throw new Exception( self::label() . ' is not active, so this page cannot be restored.' );
    }
    call_user_func( '\Breakdance\Data\set_meta', $post_id, self::data_key(), [ 'tree_json_string' => $json ] );
    wp_update_post( [ 'ID' => $post_id ] );
    if ( function_exists( '\Breakdance\Render\generateCacheForPost' ) ) {
      call_user_func( '\Breakdance\Render\generateCacheForPost', $post_id );
    }
  }
  #endregion

  #region Instructions
  public function instructions( $instructions ) {
    $instructions = is_string( $instructions ) ? trim( $instructions ) : '';
    if ( !self::active() ) {
      return $instructions;
    }
    $builder = self::label();
    $prefix = self::tool_prefix();
    if ( !$prefix ) {
      return $instructions . ' ' . sprintf( 'Pages built with %1$s are shown from its layout, not from post_content, and the agent tools of %1$s are off on this site: the content of those pages cannot be edited from here (title, slug and status can). Say so instead of trying another tool.', $builder );
    }
    $ours = sprintf(
      '%1$s is installed and its tools are here with the "%2$s_" prefix: where its guidance says get-instructions or edit-post, call %2$s_get-instructions or %2$s_edit-post, and so on. A page built with %1$s is shown from its layout, not from post_content: read it with %2$s_get-post-tree and change it only with the %2$s_ tools (title, slug and status stay editable with wp_update_post).',
      $builder,
      $prefix
    );
    $out = $instructions . ' ' . $ours;
    $rules = function_exists( 'breakdance_mcp_server_description' ) ? (string) breakdance_mcp_server_description() : '';
    $rules = trim( (string) preg_replace( '/\s+/', ' ', $rules ) );
    if ( $rules === '' ) {
      return $out;
    }
    $budget = max( 0, (int) apply_filters( 'mwai_mcp_breakdance_instructions_budget', self::BUDGET ) );
    $room = $budget - strlen( $out ) - 1;
    if ( !$budget || strlen( $rules ) <= $room ) {
      return $out . ' ' . $rules;
    }
    $note = sprintf( '(Shortened to fit; the rest is in %s_get-instructions.)', $prefix );
    $kept = '';
    foreach ( (array) preg_split( '/(?<=[.!?])\s+/', $rules ) as $sentence ) {
      if ( strlen( $kept ) + strlen( $sentence ) + strlen( $note ) + 2 > $room ) {
        break;
      }
      $kept = trim( $kept . ' ' . $sentence );
    }
    return $kept !== '' ? $out . ' ' . $kept . ' ' . $note : $out;
  }
  #endregion

  #region Undo (labs/mcp-undo.php)
  private function post_id_of( array $a ): int {
    foreach ( [ 'ID', 'post_id', 'id' ] as $key ) {
      if ( isset( $a[$key] ) && is_scalar( $a[$key] ) && $a[$key] !== '' ) {
        return (int) $a[$key];
      }
    }
    return 0;
  }

  public function undo_targets( $targets, $tool, $a ) {
    $prefix = self::tool_prefix();
    if ( !$prefix || !is_string( $tool ) || !is_array( $a ) || strpos( $tool, $prefix . '_' ) !== 0 ) {
      return $targets;
    }
    if ( !in_array( substr( $tool, strlen( $prefix ) + 1 ), self::TREE_TOOLS, true ) ) {
      return $targets;
    }
    $post_id = $this->post_id_of( $a );
    return $post_id ? [ [ 'kind' => 'breakdance', 'id' => $post_id ] ] : $targets;
  }

  public function undo_kinds( $kinds ) {
    if ( !is_array( $kinds ) ) {
      return $kinds;
    }
    $kinds['breakdance'] = [
      // A page that had no builder data gets it back by a plain write, and the other way round.
      'recreates' => true,
      'read' => function ( $t ) { return self::read_tree( (int) $t['id'] ); },
      'write' => function ( $t, $state ) {
        if ( $state !== null && !is_string( $state ) ) {
          throw new Exception( 'The previous version of this page could not be read.' );
        }
        self::write_tree( (int) $t['id'], $state );
      },
      // Breakdance's own tools ask for manage_options: putting a page back asks for no less.
      'can' => function ( $t ) { return current_user_can( 'manage_options' ) && current_user_can( 'edit_post', (int) $t['id'] ); },
      'title' => function ( $t ) { return Meow_MWAI_Labs_MCP_Undo::post_title( (int) $t['id'] ); },
    ];
    return $kinds;
  }
  #endregion
}
