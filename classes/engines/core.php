<?php

class Meow_MWAI_Engines_Core {
  /**
  * Whether this engine can hand MCP servers to the model. Only the engines that really
  * forward them say yes: a model that silently gets no tools answers from imagination,
  * which looks exactly like a working tool call.
  */
  public function supports_mcp_servers() {
    return false;
  }

  protected $core = null;
  public $env = null;
  public $envId = null;
  public $envType = null;

  // Streaming
  protected $streamCallback = null;
  protected $streamTemporaryBuffer = '';
  protected $streamBuffer = '';
  protected $streamHeaders = [];
  protected $streamContent = '';

  // Debug mode for stream events
  protected $currentDebugMode = false;
  protected $currentQuery = null;
  protected $emittedFunctionResults = [];

  /**
   * Input tokens the provider served from its prompt cache, read from any usage shape
   * we know, or null when the response says nothing about caching. Every provider
   * except Anthropic already counts these inside its input tokens.
   */
  public static function read_cached_tokens( $usage ) {
    if ( !is_array( $usage ) ) {
      return null;
    }
    $candidates = [
      $usage['prompt_tokens_details']['cached_tokens'] ?? null, // OpenAI Chat Completions, OpenRouter
      $usage['input_tokens_details']['cached_tokens'] ?? null, // OpenAI Responses
      $usage['prompt_cache_hit_tokens'] ?? null, // DeepSeek
      $usage['cache_read_input_tokens'] ?? null, // Anthropic
      $usage['cachedContentTokenCount'] ?? null, // Gemini
    ];
    foreach ( $candidates as $value ) {
      if ( is_numeric( $value ) ) {
        return (int) $value;
      }
    }
    return null;
  }

  public function __construct( $core, $env ) {
    $this->core = $core;
    $this->env = $env;
    $this->envId = isset( $env['id'] ) ? $env['id'] : null;
    $this->envType = isset( $env['type'] ) ? $env['type'] : null;
  }

  /**
   * Reset all request-specific state variables.
   * This should be called at the start of each new request to prevent
   * state leakage between requests.
   */
  protected function reset_request_state() {
    // Reset streaming state
    $this->streamCallback = null;
    $this->streamTemporaryBuffer = '';
    $this->streamBuffer = '';
    $this->streamHeaders = [];
    $this->streamContent = '';

    // Reset debug/event state
    $this->currentDebugMode = false;
    $this->currentQuery = null;
    $this->emittedFunctionResults = [];
  }

  /**
   * Safely encode data to JSON for API requests with UTF-8 error handling.
   *
   * WordPress content can contain malformed UTF-8 characters from various sources:
   * - Copy-paste from Microsoft Word or other rich text editors
   * - Database migrations from different character sets
   * - Old content created before proper UTF-8 handling
   * - User input with mixed encodings
   * - WooCommerce product descriptions with special characters
   *
   * Without proper handling, json_encode() silently returns FALSE when encountering
   * invalid UTF-8, causing API requests to fail cryptically with no error message.
   *
   * This method:
   * 1. Uses JSON_INVALID_UTF8_SUBSTITUTE to replace invalid UTF-8 with � (U+FFFD)
   * 2. Detects encoding failures and logs detailed debugging information
   * 3. Throws descriptive exceptions instead of failing silently
   *
   * The replacement character (�) is handled correctly by all modern AI APIs and is
   * far better than complete request failure.
   *
   * @param mixed $data The data to encode (array, object, string, etc.)
   * @param string $context Optional context for error messages (e.g., 'request body', 'query')
   * @return string The JSON-encoded string
   * @throws Exception If JSON encoding fails even with UTF-8 substitution
   */
  protected function safe_json_encode( $data, $context = 'data' ) {
    // Use JSON_INVALID_UTF8_SUBSTITUTE to handle malformed UTF-8 gracefully
    // This flag replaces invalid sequences with the Unicode replacement character (U+FFFD)
    $json = json_encode( $data, JSON_INVALID_UTF8_SUBSTITUTE );

    if ( $json === false ) {
      // Encoding failed even with UTF-8 substitution - log detailed debug info
      $error_msg = json_last_error_msg();
      error_log( "[AI Engine] JSON encode failed for {$context}: {$error_msg}" );
      error_log( '[AI Engine] Data type: ' . gettype( $data ) );

      if ( is_array( $data ) || is_object( $data ) ) {
        // Log structure (limited to prevent massive logs)
        $structure = print_r( $data, true );
        $preview = substr( $structure, 0, 1000 );
        if ( strlen( $structure ) > 1000 ) {
          $preview .= "\n... (truncated, total length: " . strlen( $structure ) . ' chars)';
        }
        error_log( "[AI Engine] Data structure: {$preview}" );
      }

      throw new Exception( "Failed to encode {$context} as JSON: {$error_msg}" );
    }

    return $json;
  }

  /**
   * Prepare query before execution.
   * This method is called BEFORE any streaming hooks are set up.
   * Engines should override this to perform preliminary tasks like:
   * - Uploading files to provider APIs
   * - Preprocessing data
   * - Validating query parameters
   *
   * @param Meow_MWAI_Query_Base $query The query to prepare
   */
  protected function prepare_query( $query ) {
    // Base implementation does nothing
    // Child engines can override to add provider-specific preparation
  }

  public function run( $query, $streamCallback = null, $maxDepth = 5 ) {

    // Apply filter to allow overriding maxDepth (only on first call)
    if ( !isset( $query->_maxDepthConfigured ) ) {
      $maxDepth = apply_filters( 'mwai_function_call_max_depth', $maxDepth, $query );
      $query->_maxDepthConfigured = $maxDepth;
    }

    // Check if queries debug is enabled
    $queries_debug = $this->core->get_option( 'queries_debug_mode' );

    // Log query start if debug is enabled
    if ( $queries_debug ) {
      // We'll let the individual engines log the actual HTTP requests/responses
      // Just log a simple start marker here
      error_log( '[AI Engine Queries] ========================================' );
      $query_type = get_class( $query );
      error_log( '[AI Engine Queries] Starting ' . $query_type . ' to ' . ( $query->model ?? 'unknown model' ) );
    }

    // Check if the query is allowed. Filters refuse with a string (message) or
    // a WP_Error whose code carries the machine-readable reason (e.g.
    // mwai_over_limit), which REST layers use to flag clients.
    $limits = $this->core->get_option( 'limits' );
    $allowed = apply_filters( 'mwai_ai_allowed', true, $query, $limits );
    if ( $allowed !== true ) {
      if ( is_wp_error( $allowed ) ) {
        $reason = $allowed->get_error_code() === 'mwai_over_limit' ? 'limits' : null;
        throw new Meow_MWAI_RefusedException( $allowed->get_error_message(), $reason );
      }
      $message = is_string( $allowed ) ? $allowed : 'Unauthorized query.';
      throw new Meow_MWAI_RefusedException( $message );
    }

    // Important as it makes sure everything is consolidated in the query and the engine.
    $this->final_checks( $query );

    // Run the query
    $reply = null;
    if ( $query instanceof Meow_MWAI_Query_Text || $query instanceof Meow_MWAI_Query_Feedback ) {
      $reply = $this->run_completion_query( $query, $streamCallback );
    }
    else if ( $query instanceof Meow_MWAI_Query_Assistant || $query instanceof Meow_MWAI_Query_AssistFeedback ) {
      $reply = $this->run_assistant_query( $query, $streamCallback );
      if ( $reply === null ) {
        throw new Exception( 'Assistants are not supported in this version of AI Engine.' );
      }
    }
    else if ( $query instanceof Meow_MWAI_Query_Embed ) {
      $reply = $this->run_embedding_query( $query );
    }
    else if ( $query instanceof Meow_MWAI_Query_EditImage ) {
      $reply = $this->run_editimage_query( $query );
    }
    else if ( $query instanceof Meow_MWAI_Query_Image ) {
      $reply = $this->run_image_query( $query, $streamCallback );
    }
    else if ( $query instanceof Meow_MWAI_Query_Transcribe ) {
      $reply = $this->run_transcribe_query( $query );
    }
    else {
      throw new Exception( 'Unknown query type.' );
    }

    // Allow to modify the reply before it is sent.
    $reply = apply_filters( 'mwai_ai_reply', $reply, $query );

    // Log query completion if debug is enabled
    if ( $queries_debug && empty( $reply->needFeedbacks ) ) {
      // For embedding queries, just log the dimensions count
      if ( $query instanceof Meow_MWAI_Query_Embed && !empty( $reply->result ) && is_array( $reply->result ) ) {
        error_log( '[AI Engine Queries] Embedding completed with ' . count( $reply->result ) . ' dimensions' );
      }
      else {
        error_log( '[AI Engine Queries] Query completed' );
      }
      error_log( '[AI Engine Queries] ========================================' );
    }

    // Function Call Handling - This is where the magic happens!
    // When the AI model requests function calls, we execute them and send results back
    if ( !empty( $reply->needFeedbacks ) ) {

      // Debug: Log how many needFeedbacks we have
      if ( $queries_debug ) {
        error_log( '[AI Engine Queries] Core: Processing ' . count( $reply->needFeedbacks ) . ' needFeedbacks' );
        foreach ( $reply->needFeedbacks as $idx => $feedback ) {
          error_log( '[AI Engine Queries] Core: needFeedback[' . $idx . ']: name=' . $feedback['name'] . ', toolId=' . ( $feedback['toolId'] ?? 'none' ) );
        }
      }

      // Prevent infinite loops - each function call reduces maxDepth by 1
      if ( $maxDepth <= 0 ) {
        // Build call stack for better debugging
        $callStack = [];
        foreach ( $reply->needFeedbacks as $feedback ) {
          $callStack[] = $feedback['name'] ?? 'unknown';
        }

        throw Meow_MWAI_FunctionCallException::loop_detected(
          $query->_maxDepthConfigured ?? 5, // Use configured max depth
          $callStack
        );
      }

      // Create a feedback query if we're not already in one
      // This wraps the original query with function execution results
      if ( !( $query instanceof Meow_MWAI_Query_AssistFeedback ) && !( $query instanceof Meow_MWAI_Query_Feedback ) ) {
        $queryClass = $query instanceof Meow_MWAI_Query_Assistant ?
        Meow_MWAI_Query_AssistFeedback::class : Meow_MWAI_Query_Feedback::class;
        // Note: $reply->query contains the original query that produced this reply
        $query = new $queryClass( $reply, $reply->query );
      }
      else {
        // Already inside a feedback chain (recursion depth >= 2). Each new reply produces a
        // fresh response_id; the next request must reference THAT, not the original turn's id.
        // Otherwise OpenAI's Responses API rejects with "No tool output found" because, from
        // the original response's perspective, the new function_call_output answers a call
        // that doesn't exist in its chain. Refresh previousResponseId from the latest reply
        // so each recursion targets the immediately preceding turn.
        if ( !empty( $reply->id ) ) {
          $query->previousResponseId = $reply->id;
        }
        // The per-turn feedback blocks are reset (or kept, for stateless
        // providers) further down, right before they are repopulated.
      }

      // Determine whether every function call in this turn is "static" (no AI
      // feedback wanted). If so, we still execute the functions below but
      // skip the recursive AI round-trip: the AI's reply stands as-is.
      // Mixed turns degrade to dynamic for all calls, since OpenAI/Anthropic
      // tool-call protocols require a result for every requested call in the
      // same message.
      $all_static = true;
      foreach ( $reply->needFeedbacks as $needFeedback ) {
        $fn = $needFeedback['function'] ?? null;
        if ( !$fn || !isset( $fn->behavior ) || $fn->behavior !== 'static' ) {
          $all_static = false;
          break;
        }
      }

      // OpenAI's Responses API is stateful: when the next turn references previous_response_id,
      // every function_call from the prior response must have a matching function_call_output,
      // or the API rejects with "No tool output found for function call call_xxx". Skipping the
      // round-trip on all-static turns satisfies the local user-facing reply but leaves the
      // server-side conversation in a half-answered state, breaking any follow-up. So we
      // disable the static-skip optimization for stateful replies (OpenAI Responses
      // and Google Interactions), the round-trip stays mandatory there. Chat
      // Completions and Anthropic are stateless on tool calls and remain safe to skip.
      if ( $all_static && !empty( $reply->id ) && $this->core->responseIdManager->is_stateful_conversation_id( $reply->id ) ) {
        $all_static = false;
      }

      // Validate that all function calls have proper function definitions.
      // An unknown name is not fatal: models sometimes hallucinate a variant
      // (e.g. a "{MCP server}_{function}" mashup when MCP servers and local
      // functions are mixed). The error is returned to the AI as that call's
      // result so it can correct itself, instead of failing the whole reply.
      foreach ( $reply->needFeedbacks as $idx => $needFeedback ) {
        if ( !isset( $needFeedback['function'] ) ) {
          $functionName = $needFeedback['name'] ?? 'unknown';
          $availableFunctions = array_map( function ( $f ) { return $f->name; }, $query->functions );
          $errorMessage = sprintf(
            "Error: the function '%s' does not exist. The available functions are: %s.",
            $functionName,
            implode( ', ', $availableFunctions )
          );
          Meow_MWAI_Logging::warn( $errorMessage );
          $reply->needFeedbacks[$idx]['unknownFunction'] = $errorMessage;
        }
      }

      // Group function calls by their source message to maintain proper context
      // This ensures related function calls are processed together
      $feedback_blocks = [];

      // Special handling for Responses API - group all function calls together
      // Check if we're using Responses API by looking at the query's previous response ID or reply ID
      $isResponsesApi = false;

      // Method 1: Check if query has a previous response ID from Responses API
      if ( !empty( $query->previousResponseId ) && $this->core->responseIdManager->is_responses_api_id( $query->previousResponseId ) ) {
        $isResponsesApi = true;
      }

      // Method 2: Check if the reply has a Responses API response ID
      if ( !$isResponsesApi && !empty( $reply->id ) && $this->core->responseIdManager->is_responses_api_id( $reply->id ) ) {
        $isResponsesApi = true;
      }

      // Method 3: Check the model tags for 'responses' tag
      if ( !$isResponsesApi && !empty( $query->model ) ) {
        $modelInfo = $this->retrieve_model_info( $query->model );
        if ( $modelInfo && !empty( $modelInfo['tags'] ) && in_array( 'responses', $modelInfo['tags'] ) ) {
          $isResponsesApi = true;
        }
      }

      // Method 4: For OpenAI engine, check if we're already using Responses API
      // This is important for models that use Responses API but don't have the tag
      if ( !$isResponsesApi && method_exists( $this, 'should_use_responses_api' ) ) {
        // This is an OpenAI engine, check if it should use Responses API
        $isResponsesApi = $this->should_use_responses_api( $query->model );
      }

      // Debug: Log grouping information
      if ( $queries_debug ) {
        error_log( '[AI Engine Queries] Grouping ' . count( $reply->needFeedbacks ) . ' function calls' );
        error_log( '[AI Engine Queries] Is Responses API: ' . ( $isResponsesApi ? 'yes' : 'no' ) );
        error_log( '[AI Engine Queries] Detection methods:' );
        error_log( '[AI Engine Queries]   - previousResponseId: ' . ( $query->previousResponseId ?? 'null' ) );
        error_log( '[AI Engine Queries]   - reply->id: ' . ( $reply->id ?? 'null' ) );
        error_log( '[AI Engine Queries]   - model: ' . ( $query->model ?? 'null' ) );
        error_log( '[AI Engine Queries]   - method_exists should_use_responses_api: ' . ( method_exists( $this, 'should_use_responses_api' ) ? 'yes' : 'no' ) );
        error_log( '[AI Engine Queries]   - engine class: ' . get_class( $this ) );
        if ( $isResponsesApi ) {
          error_log( '[AI Engine Queries] All function calls will be grouped together for Responses API' );
        }
      }

      foreach ( $reply->needFeedbacks as $idx => $needFeedback ) {
        // For Responses API, use a single key to group all function calls together
        $rawMessageKey = md5( serialize( $needFeedback['rawMessage'] ) );

        if ( $queries_debug ) {
          error_log( '[AI Engine Queries] Function call ' . $idx . ': ' . $needFeedback['name'] . ' (key: ' . substr( $rawMessageKey, 0, 8 ) . ')' );
        }

        // Initialize the feedback block for this rawMessage if it hasn't been initialized yet
        if ( !isset( $feedback_blocks[$rawMessageKey] ) ) {
          $feedback_blocks[$rawMessageKey] = [
            'rawMessage' => $needFeedback['rawMessage'],
            'feedbacks' => []
          ];
        }

        // Unknown function: skip execution and hand the error back to the AI
        // as this call's result, so it can retry with a valid name.
        if ( isset( $needFeedback['unknownFunction'] ) ) {
          $feedback_blocks[$rawMessageKey]['feedbacks'][] = [
            'request' => $needFeedback,
            'reply' => [ 'value' => $needFeedback['unknownFunction'] ]
          ];
          $reply->add_tool_call(
            $needFeedback['name'] ?? 'unknown',
            $needFeedback['arguments'] ?? [],
            $needFeedback['unknownFunction'],
            false
          );
          continue;
        }

        // Allow modifying function call arguments before execution
        $needFeedback['arguments'] = apply_filters(
          'mwai_function_call_params',
          $needFeedback['arguments'],
          $needFeedback,
          $reply
        );

        // Get the value related to this feedback (usually, a function call).
        // A function that throws must not kill the whole turn: feed the error
        // back to the model as this function's result, so one failing tool does
        // not lose the results that succeeded and the model can recover (report
        // the failure, retry, or answer from what it has). Mirrors the
        // Workspace/MCP path, which already returns tool crashes as a result.
        // The two control-flow exceptions keep propagating: the Workspace throws
        // ApprovalRequiredException here to pause the turn for user approval, and
        // RefusedException carries a user-facing refusal.
        $callSucceeded = true;
        try {
          $value = apply_filters( 'mwai_ai_feedback', null, $needFeedback, $reply );
        }
        catch ( Meow_MWAI_ApprovalRequiredException $e ) {
          throw $e;
        }
        catch ( Meow_MWAI_RefusedException $e ) {
          throw $e;
        }
        catch ( Exception $e ) {
          Meow_MWAI_Logging::error( "The function '{$needFeedback['name']}' threw an exception: " . $e->getMessage() );
          $value = "The function '{$needFeedback['name']}' failed with an error: " . $e->getMessage();
          $callSucceeded = false;
        }

        if ( $value === null ) {
          // Check if the function handler exists
          if ( !has_filter( 'mwai_ai_feedback' ) ) {
            Meow_MWAI_Logging::error(
              Meow_MWAI_FunctionCallException::missing_function_handler(
                $needFeedback['name']
              )->getMessage()
            );
          }
          else {
            Meow_MWAI_Logging::warn( "The returned value for '{$needFeedback['name']}' was null." );
          }
          $value = '[NO VALUE RETURNED - DO NOT SHOW THIS]';
        }

        // Emit "Got result" event and log for debugging
        if ( $this->currentDebugMode ) {
          // Format the result preview
          $resultPreview = is_array( $value ) ? json_encode( $value ) : (string) $value;
          if ( strlen( $resultPreview ) > 100 ) {
            $resultPreview = substr( $resultPreview, 0, 100 ) . '...';
          }

          // Log the function result for debugging
          Meow_MWAI_Logging::log( "Function '{$needFeedback['name']}' returned: " . $resultPreview );

          // Emit function result event if we have a callback
          if ( !empty( $streamCallback ) ) {
            // Load event helper if not already loaded
            if ( !class_exists( 'Meow_MWAI_Event' ) ) {
              require_once MWAI_PATH . '/classes/event.php';
            }

            $functionName = $needFeedback['name'];

            $event = Meow_MWAI_Event::function_result( $functionName )
              ->set_metadata( 'result', $resultPreview )
              ->set_metadata( 'tool_id', $needFeedback['toolId'] ?? null );
            call_user_func( $streamCallback, $event );
          }
        }

        $reply->add_tool_call( $needFeedback['name'], $needFeedback['arguments'], $value, $callSucceeded );

        // Add the feedback information to the appropriate feedback block
        $feedback_blocks[$rawMessageKey]['feedbacks'][] = [
          'request' => $needFeedback,
          'reply' => [ 'value' => $value ]
        ];
      }

      // Stateless providers (Anthropic, Chat Completions, classic Gemini)
      // replay the whole tool exchange from the blocks on every request, so on
      // recursion the earlier rounds must be KEPT and the new one appended.
      // Resetting them every round made the model forget every result of the
      // turn, re-issue the same calls, and trip the loop detector. Stateful
      // providers (OpenAI Responses, Google Interactions) hold the prior
      // rounds server-side via previousResponseId and must only receive the
      // new results; Assistants runs also start fresh.
      $keepBlocks = $query instanceof Meow_MWAI_Query_Feedback &&
        isset( $query->blocks ) &&
        !( !empty( $reply->id ) && $this->core->responseIdManager->is_stateful_conversation_id( $reply->id ) );
      if ( !$keepBlocks ) {
        $query->clear_feedback_blocks();
      }
      foreach ( $feedback_blocks as $feedback_block ) {
        $query->add_feedback_block( $feedback_block );
      }

      // Log feedback query if debug is enabled
      if ( $queries_debug ) {
        error_log( '[AI Engine Queries] Created ' . count( $feedback_blocks ) . ' feedback blocks from ' . count( $reply->needFeedbacks ) . ' function calls' );
        foreach ( $feedback_blocks as $key => $block ) {
          error_log( '[AI Engine Queries] Block ' . substr( $key, 0, 8 ) . ' has ' . count( $block['feedbacks'] ) . ' feedbacks' );
        }
      }

      // Static-only turn: functions executed above for their side effects;
      // skip the recursive AI feedback so the original reply stands.
      if ( $all_static ) {
        if ( $queries_debug ) {
          error_log( '[AI Engine Queries] All function calls are static. Skipping AI feedback round-trip.' );
        }
        return $reply;
      }

      // Run the feedback query. The recursion returns a brand new reply (the final,
      // tool-free round), so the calls executed above would be lost with the old one.
      // Prepend them to keep the whole turn's chain in chronological order.
      $executedToolCalls = $reply->toolCalls;
      $reply = $this->run( $query, $streamCallback, $maxDepth - 1 );
      $reply->toolCalls = array_merge( $executedToolCalls, $reply->toolCalls );
    }

    return $reply;
  }

  // The model to use in place of one that is past its shutdown date, or null.
  // Only the providers' own environments: Azure deployments carry their own names and retire on
  // Azure's own dates, and OpenRouter or Bedrock-like gateways keep their own lists.
  public static function replacement_for( $model_info, $envType ): ?string {
    if ( !is_array( $model_info ) || empty( $model_info['shutdown'] ) || empty( $model_info['replacement'] ) || !in_array( $envType, [ 'openai', 'anthropic' ], true ) ) {
      return null;
    }
    return time() >= strtotime( $model_info['shutdown'] . ' 00:00:00 UTC' ) ? (string) $model_info['replacement'] : null;
  }

  // A model its provider has shut down: the request runs on its replacement, so a chatbot saved
  // with it keeps answering. The saved setting is not touched, and the admins are told
  // (Meow_MWAI_Admin::retired_models_notice). Returns the model info that applies.
  // TODO: Check after 2027-07-22: remove if no model in constants/models.php has a 'shutdown' any more.
  protected function swap_retired_model( Meow_MWAI_Query_Base $query, $model_info ) {
    $replacement = self::replacement_for( $model_info, $this->envType );
    if ( $replacement && ( $replacement_info = $this->retrieve_model_info( $replacement ) ) ) {
      Meow_MWAI_Logging::warn( sprintf( "The model '%s' was shut down by its provider on %s: using '%s' in its place. Choose a model in the settings to stop seeing this.", $query->model, $model_info['shutdown'], $replacement ) );
      $query->set_model( $replacement );
      return $replacement_info;
    }
    return $model_info;
  }

  public function retrieve_model_info( $model ) {
    $models = $this->get_models();
    foreach ( $models as $currentModel ) {
      if ( $currentModel['model'] === $model ) {
        return $currentModel;
      }
    }
    return false;
  }

  public function final_checks( Meow_MWAI_Query_Base $query ) {
    $query->final_checks();
    //$found = false;

    // Check if the model is available, except if it's an assistant
    if ( !( $query instanceof Meow_MWAI_Query_Assistant ) ) {
      // TODO: Remove the ft: bypass after 2027-02 (OpenAI ends fine-tune job creation on 2027-01-06). Until then we skip model validation for fine-tunes so user-created models still resolve.
      if ( substr( $query->model, 0, 3 ) === 'ft:' ) {
        return;
      }
      $model_info = $this->swap_retired_model( $query, $this->retrieve_model_info( $query->model ) );
      if ( $model_info === false ) {
        // Provide a more helpful error message for embeddings queries without a configured environment
        if ( $query instanceof Meow_MWAI_Query_Embed && empty( $query->envId ) ) {
          throw new Exception( __( 'No embeddings environment is configured. Please go to Settings > Default Environments for AI > Embeddings and select an environment.', 'ai-engine' ) );
        }
        throw new Exception( sprintf( __( "The model '%s' is not available.", 'ai-engine' ), $query->model ) );
      }
      if ( isset( $model_info['mode'] ) ) {
        $query->mode = $model_info['mode'];
      }
    }
  }

  // Streamline the messages:
  // - Concatenate consecutive model messages into a single message for the model role
  // - Make sure the first message is a user message
  // - Make sure the last message is a user message
  protected function streamline_messages( $messages, $systemRole = 'assistant', $messageType = 'content' ) {
    $processedMessages = [];
    $lastRole = '';
    $concatenatedText = '';

    // Determine the way to access message content based on messageType
    $getContent = function ( $message ) use ( $messageType ) {
      if ( $messageType == 'parts' ) {
        return $message['parts'][0]['text'];
      }
      else { // Default to 'content'
        return $message['content'];
      }
    };

    // Set content to a message depending on the messageType
    $setContent = function ( &$message, $content ) use ( $messageType ) {
      if ( $messageType == 'parts' ) {
        $message['parts'] = [['text' => $content]];
      }
      else { // Default to 'content'
        $message['content'] = $content;
      }
    };

    // Concatenate consecutive model messages into a single message for the model role
    foreach ( $messages as $message ) {
      if ( $message['role'] == $systemRole ) {
        if ( $lastRole == $systemRole ) {
          $concatenatedText .= "\n" . $getContent( $message );
        }
        else {
          if ( $concatenatedText !== '' ) {
            $newMessage = [ 'role' => $systemRole ];
            $setContent( $newMessage, $concatenatedText );
            $processedMessages[] = $newMessage;
          }
          $concatenatedText = $getContent( $message );
        }
      }
      else {
        if ( $lastRole == $systemRole ) {
          $newMessage = [ 'role' => $systemRole ];
          $setContent( $newMessage, $concatenatedText );
          $processedMessages[] = $newMessage;
          $concatenatedText = '';
        }
        $processedMessages[] = $message;
      }
      $lastRole = $message['role'];
    }
    if ( $lastRole == $systemRole && $concatenatedText !== '' ) {
      $newMessage = [ 'role' => $systemRole ];
      $setContent( $newMessage, $concatenatedText );
      $processedMessages[] = $newMessage;
    }

    // Make sure the last message is a user message, if not, throw an exception
    if ( end( $processedMessages )['role'] !== 'user' ) {
      throw new Exception( __( 'The last message must be a user message.', 'ai-engine' ) );
    }

    // Make sure the first message is a user message, if not, add an empty user message
    if ( $processedMessages[0]['role'] !== 'user' ) {
      $newMessage = [ 'role' => 'user' ];
      $setContent( $newMessage, '' );
      array_unshift( $processedMessages, $newMessage );
    }

    return $processedMessages;
  }

  // Check for a JSON-formatted error in the data, and throw an exception if it's the case.
  public function stream_error_check( $data ) {
    if ( strpos( $data, 'error' ) === false ) {
      return;
    }

    $data = trim( $data );
    $jsonPart = $data;
    if ( strpos( $jsonPart, 'data:' ) === 0 ) {
      $jsonPart = trim( substr( $jsonPart, strlen( 'data:' ) ) );
    }

    $json = json_decode( $jsonPart, true );
    if ( json_last_error() !== JSON_ERROR_NONE ) {
      return; // not valid JSON, nothing to do
    }
    // 1. OpenAI style: { error: {...} }
    $error = null;
    if ( isset( $json['error'] ) ) {
      $error = $json['error'];
    }
    // 2. Google style: [ { error: {...} } ]
    else if ( is_array( $json ) ) {
      foreach ( $json as $item ) {
        if ( isset( $item['error'] ) ) {
          $error = $item['error'];
          break;
        }
      }
    }
    // 3. Some APIs return { type: "error", message: ... }
    else if ( isset( $json['type'] ) && $json['type'] === 'error' ) {
      $error = $json;
    }

    if ( is_null( $error ) ) {
      return;
    }

    $message = $error['message'] ?? ( is_string( $error ) ? $error : null );
    $code = $error['code'] ?? null;
    // Google uses "status" instead of "type" – accept both
    $type = $error['type'] ?? ( $error['status'] ?? null );
    if ( is_null( $message ) ) {
      throw new Exception( 'Unknown error (stream_error_check).' );
    }

    $errorMessage = "Error: $message";
    if ( !is_null( $code ) ) {
      $errorMessage .= " ($code)";
    }
    if ( !is_null( $type ) ) {
      $errorMessage .= " ($type)";
    }

    throw new Exception( $errorMessage );
  }

  protected function init_debug_mode( $query ) {
    // Check if server debug mode or event logs are enabled in settings.
    // The Workspace always gets rich stream events: it renders a live
    // activity trail (function/MCP calls) from them.
    $this->currentDebugMode = ( $this->core->get_option( 'module_devtools' ) && $this->core->get_option( 'server_debug_mode' ) ) ||
      $this->core->get_option( 'event_logs' ) ||
      ( isset( $query->scope ) && $query->scope === 'workspace' );
    $this->currentQuery = $query;
  }

  /**
  * A stream is cut when it goes silent, not when it gets long. The total MWAI_TIMEOUT used to
  * apply to streams too, so a long answer from a slow model (Claude Opus, reasoning models)
  * died at exactly 5 minutes while still streaming ("cURL error 28 ... 300001 ms with 45203
  * bytes received"). Providers send keep-alive pings, so a live stream is never silent for
  * MWAI_TIMEOUT; a stuck one still stops then, and MWAI_STREAM_MAX_TIME caps the rest.
  */
  /**
  * Google retires generation parameters (notice of 2026-10-07): sampling (temperature, top_p,
  * top_k) has had no effect since Gemini 3.6 and upcoming models reject it with a 400, and
  * thinking_budget is only remapped by Gemini 3 and rejected after. Aliases such as
  * gemini-flash-latest point at the newest models, so they count as new. Not Gemini: null.
  */
  protected function gemini_version( $model ) {
    if ( !is_string( $model ) || stripos( $model, 'gemini' ) === false ) {
      return null;
    }
    return preg_match( '/gemini-(\d+(?:\.\d+)?)/i', $model, $m ) ? $m[1] : '99';
  }

  protected function gemini_rejects_sampling( $model ) {
    $version = $this->gemini_version( $model );
    return $version !== null && version_compare( $version, '3.6', '>=' );
  }

  protected function gemini_rejects_thinking_budget( $model ) {
    $version = $this->gemini_version( $model );
    return $version !== null && version_compare( $version, '3', '>=' );
  }

  protected function apply_stream_timeouts( $handle ) {
    $maxTime = defined( 'MWAI_STREAM_MAX_TIME' ) ? (int) MWAI_STREAM_MAX_TIME : HOUR_IN_SECONDS;
    curl_setopt( $handle, CURLOPT_TIMEOUT, $maxTime );
    curl_setopt( $handle, CURLOPT_LOW_SPEED_LIMIT, 1 );
    curl_setopt( $handle, CURLOPT_LOW_SPEED_TIME, MWAI_TIMEOUT );
    if ( function_exists( 'set_time_limit' ) ) {
      @set_time_limit( $maxTime );
    }
    // curl calls this about once a second, even while the provider sends nothing.
    $this->core->lastStreamPush = time();
    curl_setopt( $handle, CURLOPT_NOPROGRESS, false );
    // CURLOPT_XFERINFOFUNCTION needs cURL 7.32+. Older builds (cURL 7.29 on Xserver, CentOS 7)
    // don't define it and every streamed reply fataled. PROGRESSFUNCTION gets the same arguments.
    $progressOption = defined( 'CURLOPT_XFERINFOFUNCTION' ) ? CURLOPT_XFERINFOFUNCTION : CURLOPT_PROGRESSFUNCTION;
    curl_setopt( $handle, $progressOption, [ $this, 'stream_keepalive' ] );
  }

  /**
  * While a tool runs (Code Interpreter, a long MCP call) or a model thinks, the provider may send
  * nothing the browser sees for minutes, and Cloudflare (~100s) or a host proxy (~120s) cuts the
  * idle connection: "error after 2 minutes" (Jake, HelpScout 3471419117). An SSE comment keeps it
  * alive; browsers ignore it. Only on a real SSE response: anywhere else it would corrupt the body.
  * When the visitor is gone, the provider call stops so the rest of the answer is not paid for,
  * except in the Workspace, which recovers replies after a disconnect.
  */
  public function stream_keepalive( $handle, $dlTotal = 0, $dlNow = 0, $ulTotal = 0, $ulNow = 0 ) {
    $isWorkspace = isset( $this->currentQuery->scope ) && $this->currentQuery->scope === 'workspace';
    if ( !$isWorkspace && connection_aborted() ) {
      if ( !$this->core->streamVisitorLeft ) {
        $this->core->streamVisitorLeft = true;
        Meow_MWAI_Logging::log( 'The visitor left during a streamed reply, so the provider call was stopped.' );
      }
      return 1;
    }
    $last = (int) ( $this->core->lastStreamPush ?? 0 );
    $interval = (int) apply_filters( 'mwai_stream_keepalive_interval', 15 );
    if ( time() - $last < max( 1, $interval ) || !$this->is_sse_response() ) {
      return 0;
    }
    $this->core->lastStreamPush = time();
    echo ": keepalive\n\n";
    if ( ob_get_level() > 0 ) {
      @ob_flush();
    }
    flush();
    return 0;
  }

  // headers_list() includes headers queued but not sent yet. Requiring headers_sent() meant a
  // stream silent from its first second (reasoning, Code Interpreter) never got a keepalive,
  // so nginx cut it at 120 s: the SSE headers only go out with the first byte.
  private function is_sse_response() {
    foreach ( headers_list() as $header ) {
      if ( stripos( $header, 'content-type:' ) === 0 && stripos( $header, 'text/event-stream' ) !== false ) {
        return true;
      }
    }
    return false;
  }

  public function stream_handler( $handle, $args, $url ) {
    // Streaming requests carry the provider API key in the Authorization header,
    // so they must verify certificates by default, exactly like the non-streaming
    // path. This used to disable verification unconditionally, which silently
    // overrode the 'sslverify' => MWAI_SSL_VERIFY the callers already pass.
    // Only relax it when the site has explicitly opted out via MWAI_SSL_VERIFY.
    if ( !MWAI_SSL_VERIFY ) {
      curl_setopt( $handle, CURLOPT_SSL_VERIFYPEER, false );
      curl_setopt( $handle, CURLOPT_SSL_VERIFYHOST, false );
    }

    $this->apply_stream_timeouts( $handle );

    curl_setopt( $handle, CURLOPT_WRITEFUNCTION, function ( $curl, $data ) use ( $url ) {
      $length = strlen( $data );

      // Log streaming data if queries debug is enabled
      $queries_debug = $this->core->get_option( 'queries_debug_mode' );
      static $logged_url = false;
      if ( $queries_debug && !$logged_url ) {
        error_log( '[AI Engine Queries] Streaming from: ' . $url );
        $logged_url = true;
      }

      // Bufferize the unfinished stream (if it's the case)
      $this->streamTemporaryBuffer .= $data;
      $this->streamBuffer .= $data;

      // Error Management
      $this->stream_error_check( $this->streamBuffer );

      $lines = explode( "\n", $this->streamTemporaryBuffer );
      if ( substr( $this->streamTemporaryBuffer, -1 ) !== "\n" ) {
        $this->streamTemporaryBuffer = array_pop( $lines );
      }
      else {
        $this->streamTemporaryBuffer = '';
      }

      foreach ( $lines as $line ) {
        if ( $line === '' ) {
          continue;
        }
        if ( strpos( $line, 'data:' ) === 0 ) {
          $line = trim( substr( $line, 5 ) );
          $json = json_decode( trim( $line ), true );

          if ( json_last_error() === JSON_ERROR_NONE ) {
            // Log individual streaming event if queries debug is enabled
            static $event_count = 0;
            if ( $queries_debug && $event_count < 10 ) {
              // Log only the event type and key data, not the entire response
              $event_log = [
                'type' => $json['type'] ?? 'unknown'
              ];

              // Add specific details based on event type
              if ( isset( $json['type'] ) ) {
                if ( $json['type'] === 'response.output_item.added' && isset( $json['item'] ) ) {
                  $event_log['item_type'] = $json['item']['type'] ?? 'unknown';
                  $event_log['name'] = $json['item']['name'] ?? null;
                  $event_log['call_id'] = $json['item']['call_id'] ?? null;
                }
                elseif ( strpos( $json['type'], 'response.function_call' ) === 0 ) {
                  $event_log['call_id'] = $json['call_id'] ?? $json['item_id'] ?? null;
                }
                elseif ( $json['type'] === 'response.output_item.done' && isset( $json['item'] ) ) {
                  $event_log['item_type'] = $json['item']['type'] ?? 'unknown';
                  if ( isset( $json['item']['call_id'] ) ) {
                    $event_log['call_id'] = $json['item']['call_id'];
                  }
                }
              }

              error_log( '[AI Engine Queries] Event: ' . json_encode( $event_log ) );
              $event_count++;
            }

            $content = $this->stream_data_handler( $json );
            if ( !is_null( $content ) ) {

              // Check if content is an Event object
              if ( is_object( $content ) && $content instanceof Meow_MWAI_Event ) {
                // For Event objects, pass the object directly to callback
                // Don't accumulate in streamContent as it's not regular text
                call_user_func( $this->streamCallback, $content );
              }
              else if ( !empty( $content ) || $content === '0' ) {
                // For regular string content - only process non-empty strings (but allow '0')

                // TO CHECK: Not sure why we need to do this to make sure there is a line return in the chatbot
                // If we don't do this, HuggingFace streams "\n" as a token without anything else, and the
                // chatbot doesn't display it.
                if ( $content === "\n" ) {
                  $content = "  \n";
                }

                $this->streamContent .= $content;
                call_user_func( $this->streamCallback, $content );
              }
            }
          }
          else if ( $line !== '[DONE]' && !empty( $line ) ) {
            $this->streamTemporaryBuffer .= $line . "\n";
          }
        }
      }
      return $length;
    } );
  }

  protected function stream_header_handler( $header ) {

  }

  protected function stream_data_handler( $json ) {
    throw new Exception( 'Not implemented.' );
  }

  public function get_models() {
    throw new Exception( 'Not implemented.' );
  }

  public function retrieve_models() {
    throw new Exception( 'Not implemented.' );
  }

  public function run_completion_query( Meow_MWAI_Query_Base $query, $streamCallback = null ): Meow_MWAI_Reply {
    throw new Exception( 'Not implemented.' );
  }

  public function run_assistant_query( Meow_MWAI_Query_Assistant $query, $streamCallback = null ): Meow_MWAI_Reply {
    throw new Exception( 'Not implemented, or not supported in this version of AI Engine.' );
  }

  public function run_embedding_query( Meow_MWAI_Query_Base $query ) {
    throw new Exception( 'Not implemented.' );
  }

  public function run_image_query( Meow_MWAI_Query_Base $query, $streamCallback = null ) {
    throw new Exception( 'Not implemented.' );
  }

  public function run_editimage_query( Meow_MWAI_Query_Base $query ) {
    throw new Exception( 'Not implemented.' );
  }

  public function run_transcribe_query( Meow_MWAI_Query_Base $query ) {
    throw new Exception( 'Not implemented.' );
  }

  public function get_price( Meow_MWAI_Query_Base $query, Meow_MWAI_Reply $reply ) {
    throw new Exception( 'Not implemented.' );
  }

  /**
   * Check the connection to the AI service.
   * This should be a minimal, cost-free API call to verify credentials and connectivity.
   *
   * @return array {
   *     @type bool   $success      Whether the connection test was successful
   *     @type string $service      The service name (e.g., 'OpenAI', 'Anthropic')
   *     @type string $message      A human-readable message about the test result
   *     @type array  $details      Additional service-specific details
   *     @type string $error        Error message if the test failed
   * }
   */
  public function connection_check() {
    throw new Exception( 'Connection check not implemented for this service.' );
  }
}
