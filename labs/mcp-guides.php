<?php

// Guides for assistants: short Markdown pages on how to do a kind of work well on this site
// (edit blocks, edit a page made with Elementor...), read on demand through one tool,
// wp_get_guide. Tool descriptions say what a tool does; a guide says how to go about a task.
//
// A guide is a file of this plugin (labs/guides/*.md), or one a plugin adds with the
// "mwai_mcp_guides" filter. It is written by developers and never holds content of the site:
// an assistant trusts a guide more than the result of an ordinary tool, so text from a post, a
// comment or a setting must never find its way into one.
class Meow_MWAI_Labs_MCP_Guides {
  // Builder slugs (labs/mcp-builders.php) → the guide that covers them.
  private const BUILDER_GUIDES = [ 'elementor' => 'elementor', 'divi' => 'shortcode-builders', 'divi5' => 'shortcode-builders',
    'wpbakery' => 'shortcode-builders', 'avada' => 'shortcode-builders', 'flatsome' => 'shortcode-builders' ];

  public function __construct() {
    add_action( 'rest_api_init', [ $this, 'rest_api_init' ] );
  }

  public function rest_api_init() {
    add_filter( 'mwai_mcp_tools', [ $this, 'register_tools' ] );
    add_filter( 'mwai_mcp_callback', [ $this, 'handle_call' ], 10, 4 );
    add_filter( 'mwai_mcp_instructions', [ $this, 'instructions' ], 20 );
  }

  // topic → [ 'title', 'when' (one line: when to read it), 'file' or 'text' ], for this site.
  private static function guides(): array {
    $dir = MWAI_PATH . '/labs/guides/';
    $guides = [
      'blocks' => [ 'title' => 'The block editor', 'when' => 'Before changing a post or page made of blocks.', 'file' => $dir . 'blocks.md' ],
    ];
    $builders = array_column( Meow_MWAI_Labs_MCP_Builders::installed(), 'slug' );
    if ( $builders ) {
      $guides['page-builders'] = [ 'title' => 'Editing a page made with a page builder', 'when' => 'Before the first change to a page that wp_get_post marks with "builder".',
        'file' => $dir . 'page-builders.md' ];
    }
    if ( in_array( 'elementor', $builders, true ) ) {
      $guides['elementor'] = [ 'title' => 'Elementor', 'when' => 'Before adding an element to an Elementor page or changing more than a text.', 'file' => $dir . 'elementor.md' ];
    }
    if ( array_intersect( [ 'divi', 'divi5', 'wpbakery', 'avada', 'flatsome' ], $builders ) ) {
      $guides['shortcode-builders'] = [ 'title' => 'Divi, WPBakery, Avada and Flatsome', 'when' => 'Before adding an element to such a page or changing more than a text.',
        'file' => $dir . 'shortcode-builders.md' ];
    }
    $more = apply_filters( 'mwai_mcp_guides', [] );
    foreach ( is_array( $more ) ? $more : [] as $topic => $guide ) {
      $topic = sanitize_key( (string) $topic );
      if ( $topic !== '' && is_array( $guide ) && !isset( $guides[$topic] ) && ( !empty( $guide['file'] ) || !empty( $guide['text'] ) ) ) {
        $guides[$topic] = [ 'title' => (string) ( $guide['title'] ?? $topic ), 'when' => (string) ( $guide['when'] ?? '' ) ] + array_intersect_key( $guide, [ 'file' => 1, 'text' => 1 ] );
      }
    }
    return $guides;
  }

  // "divi", "wpbakery"... are names people use for a guide filed under another topic.
  private static function topic_of( string $asked, array $guides ): ?string {
    $asked = sanitize_key( str_replace( [ ' ', '_' ], '-', strtolower( trim( $asked ) ) ) );
    if ( isset( $guides[$asked] ) ) {
      return $asked;
    }
    $alias = self::BUILDER_GUIDES[ $asked ] ?? ( [ 'gutenberg' => 'blocks', 'block-editor' => 'blocks', 'builders' => 'page-builders', 'fusion' => 'shortcode-builders' ][ $asked ] ?? null );
    return $alias && isset( $guides[$alias] ) ? $alias : null;
  }

  public function register_tools( array $prev ): array {
    $prev[] = [
      'name' => 'wp_get_guide',
      'title' => 'Read a guide',
      'description' => 'Read a short guide on how to do a kind of work well on this site: the right tools in the right order, and the mistakes to avoid. Call it without a topic for the list of guides this site has (the block editor, page builders such as Elementor or Divi, and what plugins add). Read the matching guide before your first change of that kind.',
      'inputSchema' => [
        'type' => 'object',
        'properties' => [ 'topic' => [ 'type' => 'string', 'description' => 'The guide to read, from the list (for example "blocks", "page-builders", "elementor"). Leave it out for the list.' ] ],
        'required' => [],
      ],
      'category' => 'AI Engine (Guides)',
      'accessLevel' => 'read',
      'annotations' => [ 'readOnlyHint' => true, 'destructiveHint' => false, 'openWorldHint' => false ],
    ];
    return $prev;
  }

  public function handle_call( $prev, string $tool, array $args, $id ) {
    if ( !empty( $prev ) || $tool !== 'wp_get_guide' ) {
      return $prev;
    }
    $guides = self::guides();
    $asked = (string) ( $args['topic'] ?? '' );
    if ( trim( $asked ) === '' ) {
      $list = [];
      foreach ( $guides as $topic => $guide ) {
        $list[] = [ 'topic' => $topic, 'title' => $guide['title'], 'read_it' => $guide['when'] ];
      }
      return [ 'guides' => $list ];
    }
    $topic = self::topic_of( $asked, $guides );
    if ( !$topic ) {
      throw new Exception( 'There is no guide "' . sanitize_text_field( $asked ) . '" on this site. Guides: ' . implode( ', ', array_keys( $guides ) ) . '.' );
    }
    $guide = $guides[$topic];
    $text = isset( $guide['text'] ) ? (string) $guide['text'] : ( is_readable( (string) $guide['file'] ) ? (string) file_get_contents( (string) $guide['file'] ) : '' );
    if ( trim( $text ) === '' ) {
      throw new Exception( 'The guide "' . $topic . '" could not be read.' );
    }
    return trim( $text ) . self::site_note( $topic );
  }

  // What this site adds to a builder guide: which of the tools it names are really here.
  private static function site_note( string $topic ): string {
    if ( !in_array( $topic, [ 'page-builders', 'elementor', 'shortcode-builders' ], true ) ) {
      return '';
    }
    $names = array_column( (array) apply_filters( 'mwai_mcp_tools', [] ), 'name' );
    if ( in_array( 'wp_builder_get_page', $names, true ) ) {
      return '';
    }
    $note = "\n\n## On this site\n\nThe `wp_builder_` tools are off here (AI Engine → Settings → MCP → Tools).";
    if ( in_array( 'wp_get_shortcodes', $names, true ) ) {
      $note .= ' Pages made with Divi (classic), WPBakery, Avada or Flatsome can still be read with `wp_get_shortcodes` and changed with `wp_edit_shortcodes`, which work on the same positions.';
    }
    return $note . ' Divi 5 pages can be changed with `wp_get_blocks` and `wp_edit_blocks`. Pages of other builders cannot be edited from here: say so instead of trying another tool.';
  }

  public function instructions( $instructions ) {
    $instructions = is_string( $instructions ) ? trim( $instructions ) : '';
    return $instructions . ' Short guides on how to work well here are in wp_get_guide: read the matching one before your first change to blocks or to a page made with a page builder.';
  }
}
