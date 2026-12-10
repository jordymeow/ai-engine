<?php

/**
 * Exposes abilities from the WordPress Abilities API (WP 6.9+) as MCP tools.
 *
 * An ability is included when it opts into public exposure: `meta.mcp.public`
 * (the MCP Adapter convention) or `meta.show_in_rest`. Plugins like Easy Digital
 * Downloads only set `show_in_rest`, so checking `mcp.public` alone hides them.
 * An explicit `meta.mcp.public = false` always wins.
 *
 * Permissions stay with the ability: WP_Ability::execute() runs its own
 * permission_callback against the MCP user.
 */
class Meow_MWAI_Labs_MCP_Abilities {
  // Page builders that bring their own agent tools. The "Page builders" switch passes these
  // on even when Abilities is off: the owner already turned them on inside the builder.
  // Only builders whose tools were tried on a real install. Elementor (about 40 abilities, for
  // its newer "atomic" elements only) and SeedProd bring theirs too: add them once tested.
  public const BUILDER_NAMESPACES = [ 'bricks', 'breakdance', 'oxygen', 'siteorigin-panels' ];

  /** MCP tool name → ability name. */
  private $tool_map = [];

  /** Tool names whose ability takes a non-object input, wrapped as { input }. */
  private $wrapped = [];

  /** Dispatcher tool name → the abilities it runs, for builders with too many to list. */
  private $dispatchers = [];

  private $builders_only = false;

  public function __construct( bool $builders_only = false ) {
    $this->builders_only = $builders_only;
    if ( !function_exists( 'wp_get_abilities' ) ) {
      return;
    }
    add_action( 'rest_api_init', [ $this, 'rest_api_init' ] );
  }

  public function rest_api_init() {
    // Late, so every other module's tools are known before an ability claims
    // a name, and so abilities only answer calls no other module handled.
    add_filter( 'mwai_mcp_tools', [ $this, 'register_tools' ], 99 );
    add_filter( 'mwai_mcp_callback', [ $this, 'handle_call' ], 99, 4 );
  }

  /** Whether this ability belongs to a page builder ("bricks/get-design-context"). */
  public static function is_builder_ability( string $name ): bool {
    return in_array( strtok( $name, '/' ), self::BUILDER_NAMESPACES, true );
  }

  /**
   * The abilities that opted into public exposure, after `mwai_mcp_abilities`.
   * With $builders_only, only the ones a page builder brings.
   */
  public static function exposed( bool $builders_only = false ): array {
    if ( !function_exists( 'wp_get_abilities' ) ) {
      return [];
    }
    $abilities = array_filter( wp_get_abilities(), function ( $ability ) use ( $builders_only ) {
      if ( $builders_only && !self::is_builder_ability( $ability->get_name() ) ) {
        return false;
      }
      $meta = $ability->get_meta();
      $mcp_public = $meta['mcp']['public'] ?? null;
      // An ability that runs PHP it is given (Bricks' "bricks/execute-php", AI Godmode's
      // "godmode/run-php") is a shell. AI Engine never ships one, and only passes another plugin's
      // on when the owner chose both: Beast Mode on, and the ability marked mcp.public itself
      // (John Pozadzides, 12-07). Exposed through show_in_rest alone, it stays out.
      if ( preg_match( '#/(execute|run|eval)-php$#', $ability->get_name() ) ) {
        return $mcp_public === true && self::beast_mode_on();
      }
      if ( $mcp_public === false ) {
        return false;
      }
      return $mcp_public === true || !empty( $meta['show_in_rest'] );
    } );
    $abilities = apply_filters( 'mwai_mcp_abilities', $abilities );
    return is_array( $abilities ) ? $abilities : [];
  }

  /**
   * Bricks registers about 170 abilities and means only a dozen to be tools of their own: the
   * rest are run by name through a dispatcher. Its own list decides which, so an assistant is
   * not handed 170 tools. Null for a builder that has no such list.
   */
  private static function beast_mode_on(): bool {
    global $mwai_core;
    return $mwai_core && $mwai_core->get_option( 'mcp_beast' ) && class_exists( 'MeowPro_MWAI_Core' );
  }

  private static function own_tools_of( string $namespace ): ?array {
    if ( $namespace !== 'bricks' || !class_exists( '\Bricks\Abilities\Manager' ) ) {
      return null;
    }
    $manager = '\Bricks\Abilities\Manager';
    $named = apply_filters( 'bricks/abilities/named_tools', constant( $manager . '::NAMED_TOOLS_ON_DEFAULT_SERVER' ) );
    $always = defined( $manager . '::ALWAYS_ON_ABILITIES' ) ? constant( $manager . '::ALWAYS_ON_ABILITIES' ) : [];
    return array_merge( is_array( $named ) ? $named : [], is_array( $always ) ? $always : [] );
  }

  /**
   * Category label → number of exposed abilities, for the Settings screen. With
   * $builders_only, builder name → number of its abilities. False when this WordPress has
   * no Abilities API.
   */
  public static function summary( bool $builders_only = false ) {
    if ( !function_exists( 'wp_get_abilities' ) ) {
      return false;
    }
    $summary = [];
    foreach ( self::exposed( $builders_only ) as $ability ) {
      $label = $builders_only ? ucwords( str_replace( '-', ' ', (string) strtok( $ability->get_name(), '/' ) ) ) : self::category_label( $ability );
      $summary[ $label ] = ( $summary[ $label ] ?? 0 ) + 1;
    }
    arsort( $summary );
    return $summary;
  }

  /**
   * The ability's category label, used to group tools in MCP Tools & Abilities and
   * Workspace. Core's own categories ("Site", "User") mean nothing next to
   * plugin names, so core abilities share one group.
   */
  private static function category_label( $ability ): string {
    if ( strpos( $ability->get_name(), 'core/' ) === 0 ) {
      return 'WordPress Abilities';
    }
    $slug = $ability->get_category();
    $category = function_exists( 'wp_get_ability_category' ) ? wp_get_ability_category( $slug ) : null;
    return $category ? $category->get_label() : $slug;
  }

  public function register_tools( $prev_tools ) {
    $taken = array_column( $prev_tools, 'name' );
    $own = [];
    $this->dispatchers = [];
    foreach ( self::exposed( $this->builders_only ) as $ability ) {
      $namespace = (string) strtok( $ability->get_name(), '/' );
      if ( !array_key_exists( $namespace, $own ) ) {
        $own[$namespace] = self::own_tools_of( $namespace );
      }
      if ( $own[$namespace] !== null && !in_array( $ability->get_name(), $own[$namespace], true ) ) {
        $this->dispatchers[ $this->tool_name( $namespace . '/execute-ability' ) ][] = $ability->get_name();
        continue;
      }
      $tool_name = $this->tool_name( $ability->get_name() );
      if ( in_array( $tool_name, $taken, true ) ) {
        // Once a day per ability: a lasting clash would otherwise log on every tools/list.
        $warned = 'mwai_mcp_ability_clash_' . md5( $ability->get_name() );
        if ( !get_transient( $warned ) ) {
          error_log( '[AI Engine MCP] ⚠️ Ability "' . $ability->get_name() . '" skipped: the tool name "' . $tool_name . '" is already used.' );
          set_transient( $warned, 1, DAY_IN_SECONDS );
        }
        continue;
      }
      $taken[] = $tool_name;
      $this->tool_map[ $tool_name ] = $ability->get_name();

      $schema = $ability->get_input_schema();
      if ( empty( $schema ) ) {
        $schema = [ 'type' => 'object', 'properties' => (object) [] ];
      }
      elseif ( ( $schema['type'] ?? 'object' ) !== 'object' ) {
        $this->wrapped[ $tool_name ] = true;
        $schema = [
          'type' => 'object',
          'properties' => [ 'input' => $schema ],
          'required' => [ 'input' ],
        ];
      }
      $schema = self::to_json_schema( $schema );

      $hints = $ability->get_meta()['annotations'] ?? [];
      $annotations = [ 'title' => $ability->get_label() ];
      foreach ( [ 'readonly' => 'readOnlyHint', 'destructive' => 'destructiveHint', 'idempotent' => 'idempotentHint' ] as $from => $to ) {
        if ( isset( $hints[ $from ] ) ) {
          $annotations[ $to ] = (bool) $hints[ $from ];
        }
      }

      $prev_tools[] = [
        'name' => $tool_name,
        'description' => $ability->get_description() ?: $ability->get_label(),
        'category' => self::category_label( $ability ),
        'inputSchema' => $schema,
        'annotations' => $annotations,
        'accessLevel' => $this->access_level( $hints ),
        // Lets MCP Tools & Abilities label it; MCP clients never see these keys.
        'source' => 'ability',
        'ability' => $ability->get_name(),
      ];
    }
    foreach ( $this->dispatchers as $tool_name => $names ) {
      if ( in_array( $tool_name, $taken, true ) ) {
        unset( $this->dispatchers[$tool_name] );
        continue;
      }
      $namespace = (string) strtok( $names[0], '/' );
      $prev_tools[] = [
        'name' => $tool_name,
        'description' => sprintf(
          'Run one of the %1$d other %2$s abilities that are not tools of their own here, by its name (for example "%3$s"), with its parameters. This is what the guidance of %2$s calls the "mcp-adapter-execute-ability" dispatcher.',
          count( $names ),
          ucfirst( $namespace ),
          $names[0]
        ),
        'category' => ucfirst( $namespace ),
        'inputSchema' => [
          'type' => 'object',
          'properties' => [
            'ability_name' => [ 'type' => 'string', 'description' => 'The ability to run, with its "' . $namespace . '/" prefix.' ],
            'parameters' => [ 'type' => 'object', 'description' => 'The input of that ability.', 'additionalProperties' => true ],
          ],
          'required' => [ 'ability_name' ],
        ],
        'annotations' => [ 'title' => ucfirst( $namespace ) . ': run an ability', 'readOnlyHint' => false, 'destructiveHint' => true ],
        // It can run anything the builder offers, so it is held to the strictest level.
        'accessLevel' => 'admin',
        'source' => 'ability',
        'ability' => $namespace . '/*',
      ];
    }
    return $prev_tools;
  }

  public function handle_call( $result, $tool, $args, $id ) {
    if ( $result !== null ) {
      return $result;
    }
    if ( empty( $this->tool_map ) ) {
      $this->register_tools( [] );
    }
    $args = is_array( $args ) ? $args : [];
    if ( isset( $this->dispatchers[ $tool ] ) ) {
      $name = (string) ( $args['ability_name'] ?? '' );
      if ( !in_array( $name, $this->dispatchers[ $tool ], true ) ) {
        $direct = array_search( $name, $this->tool_map, true );
        throw new Exception( $direct !== false
          ? "\"{$name}\" is a tool of its own here: call {$direct}."
          : "\"{$name}\" is not an ability this tool can run. Check the name, prefix included." );
      }
      $parameters = $args['parameters'] ?? [];
      // Some MCP clients send objects as JSON strings.
      $parameters = is_string( $parameters ) ? json_decode( $parameters, true ) : $parameters;
      $args = is_array( $parameters ) ? $parameters : [];
      $this->tool_map[ $tool ] = $name;
    }
    if ( !isset( $this->tool_map[ $tool ] ) ) {
      return $result;
    }
    $ability = wp_get_ability( $this->tool_map[ $tool ] );
    if ( !$ability ) {
      throw new Exception( "The ability behind \"{$tool}\" is no longer registered." );
    }

    if ( isset( $this->wrapped[ $tool ] ) ) {
      $input = $args['input'] ?? null;
    }
    else {
      // Abilities without an input schema expect null, not an empty array.
      $input = empty( $args ) && empty( $ability->get_input_schema() ) ? null : $args;
    }

    $output = $ability->execute( $input );
    if ( is_wp_error( $output ) ) {
      $message = $output->get_error_message();
      $denied = $output->get_error_code() === 'ability_invalid_permissions';
      // An administrator refused by an ability is almost always a plugin keeping
      // this action off in its own settings (EDD: Downloads → Tools → AI), not a
      // missing role. Say so, or the model can only report "permission error".
      if ( $denied && current_user_can( 'manage_options' ) ) {
        $message .= ' Your account is an administrator, so ' . self::category_label( $ability )
          . ' probably keeps this action switched off in its own settings.';
      }
      throw new Exception( $message, $denied ? Meow_MWAI_Labs_MCP::DENIED_CODE : 0 );
    }
    if ( is_string( $output ) ) {
      return $output;
    }
    // Wrapped here, not left to format_tool_result(): it takes any array with a
    // `content` key as a ready MCP result, and an ability returning a post has one.
    $json = wp_json_encode( $output, JSON_PRETTY_PRINT );
    $result = [ 'content' => [ [ 'type' => 'text', 'text' => $json ] ] ];
    if ( is_array( $output ) ) {
      $result['data'] = $output;
    }
    return $result;
  }

  /**
   * Abilities use WordPress REST schemas, which allow `required: true` on a
   * property (draft 3) and WP-only keys. OpenAI, Anthropic and Gemini reject
   * the whole request over one such schema (EDD's search tools have it), so
   * lift property-level `required` into the parent list and drop WP-only keys.
   */
  private static function to_json_schema( $schema ) {
    if ( !is_array( $schema ) ) {
      return $schema;
    }
    unset( $schema['context'], $schema['arg_options'], $schema['sanitize_callback'], $schema['validate_callback'], $schema['readonly'] );
    if ( isset( $schema['required'] ) && !is_array( $schema['required'] ) ) {
      unset( $schema['required'] );
    }
    if ( isset( $schema['properties'] ) && is_array( $schema['properties'] ) ) {
      $required = $schema['required'] ?? [];
      foreach ( $schema['properties'] as $key => $property ) {
        if ( is_array( $property ) && isset( $property['required'] ) && is_bool( $property['required'] ) ) {
          if ( $property['required'] ) {
            $required[] = $key;
          }
          unset( $property['required'] );
        }
        $schema['properties'][ $key ] = self::to_json_schema( $property );
      }
      if ( !empty( $required ) ) {
        $schema['required'] = array_values( array_unique( $required ) );
      }
    }
    foreach ( [ 'items', 'additionalProperties' ] as $key ) {
      if ( isset( $schema[ $key ] ) && is_array( $schema[ $key ] ) ) {
        $schema[ $key ] = self::to_json_schema( $schema[ $key ] );
      }
    }
    foreach ( [ 'anyOf', 'oneOf', 'allOf' ] as $key ) {
      if ( isset( $schema[ $key ] ) && is_array( $schema[ $key ] ) ) {
        $schema[ $key ] = array_map( [ self::class, 'to_json_schema' ], $schema[ $key ] );
      }
    }
    return $schema;
  }

  /** MCP clients only accept [a-zA-Z0-9_-]{1,64}: "edd/orders-read" → "edd_orders-read". */
  private function tool_name( string $ability_name ): string {
    $name = preg_replace( '/[^a-zA-Z0-9_-]/', '_', $ability_name );
    if ( strlen( $name ) <= 64 ) {
      return $name;
    }
    // A hash suffix keeps two long names that share their first 64 characters apart.
    return substr( $name, 0, 57 ) . '_' . substr( md5( $ability_name ), 0, 6 );
  }

  private function access_level( array $hints ): string {
    if ( !empty( $hints['readonly'] ) ) {
      return 'read';
    }
    // Unknown hints are treated as destructive: only an explicit "not destructive" is 'write'.
    return ( $hints['destructive'] ?? null ) === false ? 'write' : 'admin';
  }
}
