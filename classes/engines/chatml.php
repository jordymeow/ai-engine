<?php

/**
* Base implementation of the ChatML API.
* This was first introduced by OpenAI and many providers keep compatibility with it.
* Engines relying on this original API can extend this class.
*
*/

class Meow_MWAI_Engines_ChatML extends Meow_MWAI_Engines_Core {
  // Base (OpenAI)
  protected $apiKey = null;
  protected $organizationId = null;

  // Azure
  private $azureDeployments = null;
  protected $azureApiVersion = 'api-version=2024-12-01-preview';

  // Response
  protected $inModel = null;
  protected $inId = null;
  protected $inThreadId = null;

  // Streaming
  protected $streamFunctionCall = null;
  protected $streamToolCalls = [];
  protected $streamLastMessage = null;
  protected $streamAnnotations = [];
  protected $streamImageIds = [];
  protected $streamThinking = null;  // For reasoning/thinking content
  protected $streamThinkTag = 0;     // Inside an inline <think> block (Qwen-style models)

  protected $streamInTokens = null;
  protected $streamOutTokens = null;
  protected $streamCost = null;
  protected $cachedInTokens = null; // Input tokens served from the prompt cache (see read_cached_tokens).
  protected $streamStartEmitted = false;
  protected $streamFinishReason = null;
  // The provider's own usage block and processing tier, as received (see Reply::$providerUsage).
  protected $streamRawUsage = null;
  protected $streamServiceTier = null;

  public function __construct( $core, $env ) {
    parent::__construct( $core, $env );
    $this->set_environment();
  }

  public function reset_stream() {
    $this->streamContent = null;
    $this->streamBuffer = null;
    $this->streamFunctionCall = null;
    $this->streamToolCalls = [];
    $this->streamLastMessage = null;
    $this->streamThinking = null;
    $this->streamThinkTag = 0;
    $this->streamInTokens = null;
    $this->streamOutTokens = null;
    $this->cachedInTokens = null;
    $this->inModel = null;
    $this->inId = null;
    $this->emittedFunctionResults = [];
    $this->streamStartEmitted = false;
    $this->streamFinishReason = null;
    $this->streamRawUsage = null;
    $this->streamServiceTier = null;
  }

  protected function set_environment() {
    $env = $this->env;
    $this->apiKey = $env['apikey'];

    if ( isset( $env['organizationId'] ) ) {
      $this->organizationId = $env['organizationId'];
    }
    if ( $this->envType === 'azure' ) {
      $this->azureDeployments = isset( $env['deployments'] ) ? $env['deployments'] : [];
    }
  }

  protected function get_azure_deployment_name( $model ) {
    foreach ( $this->azureDeployments as $deployment ) {
      if ( $deployment['model'] === $model && !empty( $deployment['name'] ) ) {
        return $deployment['name'];
      }
    }
    throw new Exception( 'Unknown deployment for model: ' . $model );
  }

  protected function get_service_name() {
    return $this->envType === 'azure' ? 'Azure' : 'OpenAI';
  }

  private function is_o1_model( $model ) {
    $modelDef = $this->retrieve_model_info( $model );
    return !empty( $modelDef['tags'] ) && in_array( 'o1-model', $modelDef['tags'] );
  }

  private function is_gpt5_model( $model ) {
    // Check if the model is a GPT-5 variant
    return strpos( $model, 'gpt-5' ) === 0;
  }

  private function requires_developer_roles( $model ) {
    return false;
  }

  private function is_realtime_model( $model ) {
    $modelDef = $this->retrieve_model_info( $model );
    return !empty( $modelDef['family'] ) && $modelDef['family'] === 'realtime';
  }

  protected function build_messages( $query ) {
    $messages = [];

    // First, we need to add the first message (the instructions).
    if ( !empty( $query->instructions ) ) {
      //if ( !$this->is_o1_model( $query->model ) ) {
      $messages[] = [ 'role' => 'system', 'content' => $query->instructions ];
      //}
    }

    // Then, if any, we need to add the 'messages', they are already formatted.
    foreach ( $query->messages as $message ) {
      $messages[] = $message;
    }

    // If there is a context, we need to add it with proper framing.
    if ( !empty( $query->context ) ) {
      $framedContext = $this->core->frame_context( $query->context );
      $messages[] = [ 'role' => 'system', 'content' => $framedContext ];
    }

    // Finally, we need to add the message, but if there is an image, we need to add it as a system message.
    // The follow-up after a function call does not carry the files itself: they are read from
    // the first query. Without this the image sent with the question was gone after a function
    // call, and the model answered "I don't have an image" (found with the smoke gate, 2026-11-26).
    $fileSource = $query;
    while ( $fileSource instanceof Meow_MWAI_Query_Feedback && !empty( $fileSource->originalQuery ) ) {
      $fileSource = $fileSource->originalQuery;
    }
    $attachments = method_exists( $fileSource, 'getAttachments' ) ? $fileSource->getAttachments() : [];
    if ( !empty( $attachments ) ) {
      // The message can be empty when the user only sends files; in that case the
      // text part is skipped entirely, as some providers reject empty text parts.
      $content = [];
      $message = $query->get_message();
      if ( $message !== null && $message !== '' ) {
        $content[] = [
          'type' => 'text',
          'text' => $message
        ];
      }

      // Handle all attachments (unified approach)
      foreach ( $attachments as $file ) {
        // Check file type BEFORE trying to access file data
        // Images can be loaded via URL or base64, but PDFs might use OpenAI file_id references
        $mimeType = $file->get_mimeType() ?? '';
        $isImage = strpos( $mimeType, 'image/' ) === 0;

        if ( $isImage ) {
          $finalUrl = null;
          if ( $fileSource->image_remote_upload === 'url' ) {
            $finalUrl = $file->get_url();
          }
          else {
            $finalUrl = $file->get_inline_base64_url();
          }

          $content[] = [
            'type' => 'image_url',
            'image_url' => [
              'url' => $finalUrl
            ]
          ];
        }
        // Skip non-images for Chat Completions API
      }

      // If every attachment was skipped and there was no message, fall back to an
      // empty text part rather than sending an invalid empty content array.
      if ( empty( $content ) ) {
        $content[] = [ 'type' => 'text', 'text' => '' ];
      }

      $messages[] = [
        'role' => 'user',
        'content' => $content
      ];
    }
    else {
      $messages[] = [ 'role' => 'user', 'content' => $query->get_message() ];
    }

    // We need to convert all the 'system' role into 'developer' role.
    if ( $this->requires_developer_roles( $query->model ) ) {
      foreach ( $messages as &$message ) {
        if ( $message['role'] === 'system' ) {
          $message['role'] = 'developer';
        }
      }
    }
    // But otherwise, if it's o1, we need to remove the message which are 'system'
    else if ( $this->is_o1_model( $query->model ) ) {
      $hasChanges = false;
      foreach ( $messages as $index => $message ) {
        if ( $message['role'] === 'system' ) {
          unset( $messages[$index] );
          $hasChanges = true;
        }
      }
      if ( $hasChanges ) {
        $messages = array_values( $messages );
        Meow_MWAI_Logging::warn( 'The model ' . $query->model . ' doesn\'t support System nor Developer messages. They were removed.' );
      }
    }

    return $messages;
  }

  /**
  * Convert functions to Responses API tools format.
  * Shared by OpenAI and OpenRouter engines.
  */
  protected function build_responses_tools( $functions ) {
    $tools = [];
    foreach ( $functions as $function ) {
      $functionData = $function->serializeForOpenAI();
      if ( !isset( $functionData['name'] ) || empty( $functionData['name'] ) ) {
        Meow_MWAI_Logging::warn( 'Function missing required name field' );
        continue;
      }
      $parameters = $functionData['parameters'] ?? null;
      if ( !$parameters ) {
        $parameters = [
          'type' => 'object',
          'properties' => new stdClass(),
          'required' => []
        ];
      }
      else {
        if ( isset( $parameters['properties'] ) &&
              is_array( $parameters['properties'] ) &&
                  empty( $parameters['properties'] ) ) {
          $parameters['properties'] = new stdClass();
        }
      }
      $tool = [
        'type' => 'function',
        'name' => $functionData['name'],
        'description' => $functionData['description'] ?? '',
        'parameters' => $parameters,
        'strict' => false
      ];
      $tools[] = $tool;
    }
    return $tools;
  }

  /**
  * Built-in tools this engine can honor on the Chat Completions path. Empty here: the
  * OpenAI engine only honors them on its Responses path, which never reaches this builder.
  * Subclasses that map a tool onto something native (OpenRouter's web plugin) override it.
  */
  protected function supported_builtin_tools(): array {
    return [];
  }

  /**
  * The OpenAI-style built-in tools (web_search, image_generation, code_interpreter) only
  * exist on the Responses API. A Chat Completions body has nowhere to put them, so any that
  * reach this builder are dropped. Dropping them silently produced reports of "Web Search
  * is enabled but the model says it cannot browse" with nothing in the logs, because the
  * model never even saw the tool. Say what happened and why, once per request.
  *
  * Logged as an error on purpose: warn() only reaches the plugin's own log when Dev Tools
  * and Server Debug Mode are both on, which nobody has on by default. error() always
  * reaches PHP's error_log, which is the first place anyone looks.
  */
  protected function warn_dropped_builtin_tools( $query ): void {
    if ( empty( $query->tools ) || !is_array( $query->tools ) ) {
      return;
    }
    $builtin = [ 'web_search', 'image_generation', 'code_interpreter' ];
    $dropped = array_values( array_diff( array_intersect( $query->tools, $builtin ), $this->supported_builtin_tools() ) );
    if ( empty( $dropped ) ) {
      return;
    }
    Meow_MWAI_Logging::error( sprintf(
      'Built-in tool(s) %s were enabled for model "%s", but this request went through the Chat Completions API, which cannot carry them, so they were dropped. They need the native OpenAI environment with a Responses-capable model whose id matches a built-in entry exactly (for example gpt-5.6-luna), or OpenRouter for web search.',
      implode( ', ', $dropped ),
      $query->model
    ) );
  }

  protected function build_body( $query, $streamCallback = null, $extra = null ) {
    if ( $query instanceof Meow_MWAI_Query_Text ) {
      $this->warn_dropped_builtin_tools( $query );
      $body = [
        'model' => $query->model,
        'stream' => !is_null( $streamCallback ),
      ];

      if ( !empty( $query->maxTokens ) ) {
        // max_tokens has been deprecated in favor of max_completion_tokens in 2025.
        $body['max_completion_tokens'] = $query->maxTokens;
      }

      // Null means "not set"; 0 is a valid temperature and must still be sent.
      if ( isset( $query->temperature ) ) {
        // Models that reject temperature say so with the 'no-temperature' tag. The o1 and
        // GPT-5 name checks predate the tag and stay for the entries that do not carry it;
        // a name check alone misses every future family (GPT-6 rejects it too).
        $modelInfo = $this->retrieve_model_info( $query->model );
        $noTemperature = !empty( $modelInfo['tags'] ) &&
          in_array( 'no-temperature', $modelInfo['tags'], true );
        if ( !$noTemperature && !$this->is_o1_model( $query->model ) && !$this->is_gpt5_model( $query->model ) ) {
          $body['temperature'] = $query->temperature;
        }
        else if ( !$noTemperature && $this->is_o1_model( $query->model ) ) {
          // o1 models require temperature to be 1 if specified
          $body['temperature'] = 1;
        }
        // For GPT-5, GPT-6 and other no-temperature models, we simply don't include it.
      }

      if ( !empty( $query->maxResults ) ) {
        $body['n'] = $query->maxResults;
      }

      if ( !empty( $query->stop ) ) {
        $body['stop'] = $query->stop;
      }

      if ( !empty( $query->responseFormat ) ) {
        if ( $query->responseFormat === 'json' ) {
          $body['response_format'] = [ 'type' => 'json_object' ];
        }
      }

      // Usage Data (only for OpenAI)
      // https://cookbook.openai.com/examples/how_to_stream_completions#4-how-to-get-token-usage-data-for-streamed-chat-completion-response
      if ( !empty( $streamCallback ) && $this->envType === 'openai' ) {
        $body['stream_options'] = [
          'include_usage' => true,
        ];
      }

      if ( !empty( $query->functions ) ) {
        $model = $this->retrieve_model_info( $query->model );
        if ( !empty( $model['tags'] ) && !in_array( 'functions', $model['tags'] ) ) {
          Meow_MWAI_Logging::warn( 'The model ' . $query->model . ' doesn\'t support Function Calling.' );
        }
        else if ( strpos( $query->model, 'ft:' ) === 0 ) {
          Meow_MWAI_Logging::warn( 'OpenAI doesn\'t support Function Calling with fine-tuned models yet.' );
        }
        else {
          $body['tools'] = [];
          // Dynamic function: they will interactively enhance the completion (tools).
          foreach ( $query->functions as $function ) {
            $body['tools'][] = [
              'type' => 'function',
              'function' => $function->serializeForOpenAI()
            ];
          }
          // Static functions: they will be executed at the end of the completion.
          //$body['function_call'] = $query->functionCall;
        }
      }
      $body['messages'] = $this->build_messages( $query );

      // Add the feedback if it's a feedback query.
      if ( $query instanceof Meow_MWAI_Query_Feedback ) {
        if ( !empty( $query->blocks ) ) {
          foreach ( $query->blocks as $feedback_block ) {
            $body['messages'][] = $feedback_block['rawMessage'];
            foreach ( $feedback_block['feedbacks'] as $feedback ) {
              // Ensure content is a string for the API
              $content = $feedback['reply']['value'];
              if ( !is_string( $content ) ) {
                $content = json_encode( $content );
              }

              $body['messages'][] = [
                'tool_call_id' => $feedback['request']['toolId'],
                'role' => 'tool',
                'name' => $feedback['request']['name'],
                'content' => $content
              ];

              // Note: Function result events are now emitted centrally in core.php
              // when the function is actually executed
            }
          }
        }
        return $body;
      }

      return $body;
    }
    else if ( $query instanceof Meow_MWAI_Query_Transcribe ) {
      // Determine filename and MIME type
      $filename = 'audio.mp3'; // default
      $mimeType = 'audio/mpeg'; // default
      $attachments = method_exists( $query, 'getAttachments' ) ? $query->getAttachments() : [];
      if ( !empty( $attachments ) ) {
        $firstAttachment = $attachments[0];
        if ( method_exists( $firstAttachment, 'get_filename' ) ) {
          $filename = $firstAttachment->get_filename();
        }
        if ( method_exists( $firstAttachment, 'get_mimeType' ) ) {
          $detectedMime = $firstAttachment->get_mimeType();
          if ( !empty( $detectedMime ) ) {
            $mimeType = $detectedMime;
          }
        }
      }
      else if ( !empty( $query->url ) ) {
        $filename = basename( $query->url );
      }

      // Guard against malformed filenames coming from form prompts/placeholders
      if ( empty( $filename ) ) {
        $filename = 'audio.mp3';
      }
      $filename = preg_replace( "/[\r\n]+/", '', $filename );
      $mimeType = preg_replace( "/[\r\n]+/", '', $mimeType );
      if ( empty( $mimeType ) ) {
        $mimeType = 'audio/mpeg';
      }

      $body = [
        'prompt' => $query->message,
        'model' => $query->model,
        'response_format' => 'text',
        'file' => $filename,
        'data' => $extra,
        'mime' => $mimeType
      ];
      return $body;
    }
    else if ( $query instanceof Meow_MWAI_Query_Embed ) {
      $body = [ 'input' => $query->message, 'model' => $query->model ];
      if ( $this->envType === 'azure' ) {
        $body = [ 'input' => $query->message ];
      }
      // Dimensions are only supported by v3 models
      if ( !empty( $query->dimensions ) && strpos( $query->model, 'ada-002' ) === false ) {
        $body['dimensions'] = $query->dimensions;
      }
      return $body;
    }
    else if ( $query instanceof Meow_MWAI_Query_EditImage ) {
      $resolution = !empty( $query->resolution ) ? $query->resolution : '1024x1024';
      $attachments = method_exists( $query, 'getAttachments' ) ? $query->getAttachments() : [];
      $firstFile = !empty( $attachments ) ? $attachments[0] : null;
      $filename = $firstFile ? $firstFile->get_filename() : '';
      $mimeType = $firstFile ? $firstFile->get_mimeType() : null;
      $body = [
        'prompt' => $query->message,
        'n' => $query->maxResults,
        'size' => $resolution,
        'image' => $filename,
        'data' => $extra
      ];
      if ( !empty( $mimeType ) ) {
        $body['mime'] = $mimeType;
      }

      // Add mask if provided
      if ( !empty( $query->mask ) ) {
        $maskData = $query->mask->get_data();
        $maskFilename = 'mask.png';
        $maskMimeType = $query->mask->get_mimeType();

        $body['mask'] = $maskFilename;
        $body['mask_data'] = $maskData;
        if ( !empty( $maskMimeType ) ) {
          $body['mask_mime'] = $maskMimeType;
        }
      }
      // 'response_format' => 'b64_json',
      if ( !empty( $query->model ) ) {
        $body['model'] = $query->model;
      }
      // Edits used to ignore the chosen quality and always ran at the API default. Only
      // models that declare qualities accept the parameter; the others answer 400.
      if ( !empty( $query->quality ) ) {
        try {
          $modelInfo = $this->retrieve_model_info( $query->model );
          if ( !empty( $modelInfo['qualities'] ) ) {
            $body['quality'] = $query->quality;
          }
        }
        catch ( Exception $e ) {
          // Unknown model: leave the quality out rather than risk a refused request.
        }
      }
      return $body;
    }
    else if ( $query instanceof Meow_MWAI_Query_Image ) {
      $model = $query->model;
      $resolution = !empty( $query->resolution ) ? $query->resolution : '1024x1024';
      $body = [
        'model' => $model,
        'prompt' => $query->message,
        'n' => $query->maxResults,
        'size' => $resolution,
        'moderation' => 'low',
      ];
      // Only forward 'quality' when the caller (or final_checks) resolved one.
      // Letting the API default decide ('auto' for gpt-image-*) keeps costs predictable
      // and avoids forcing 'high' on every request.
      if ( !empty( $query->quality ) ) {
        $body['quality'] = $query->quality;
      }
      return $body;
    }
  }

  protected function build_url( $query, $endpoint = null ) {
    $url = '';
    $env = $this->env;
    // This endpoint is basically OpenAI or Azure, but in the case this class
    // is overriden, we can pass the endpoint directly (for OpenRouter or HuggingFace, for example).
    if ( empty( $endpoint ) ) {
      if ( $this->envType === 'openai' ) {
        $endpoint = apply_filters( 'mwai_openai_endpoint', 'https://api.openai.com/v1', $this->env );
        $this->organizationId = isset( $env['organizationId'] ) ? $env['organizationId'] : null;
      }
      else if ( $this->envType === 'azure' ) {
        $endpoint = isset( $env['endpoint'] ) ? $env['endpoint'] : null;
        // Ensure the endpoint has the proper protocol if it's just a domain
        if ( $endpoint && strpos( $endpoint, 'http' ) !== 0 ) {
          $endpoint = 'https://' . $endpoint;
        }
      }
      else {
        if ( empty( $this->envType ) ) {
          throw new Exception( 'Endpoint is not defined, and this envType is not known.' );
        }
        throw new Exception( 'Endpoint is not defined, and this envType is not known: ' . $this->envType );
      }
    }
    // Add the base API to the URL
    if ( $query instanceof Meow_MWAI_Query_Text || $query instanceof Meow_MWAI_Query_Feedback ) {
      if ( $this->envType === 'azure' ) {
        $deployment_name = $this->get_azure_deployment_name( $query->model );
        $url = trailingslashit( $endpoint ) . 'openai/deployments/' . $deployment_name;
        $url .= '/chat/completions?' . $this->azureApiVersion;
      }
      else {
        $url .= trailingslashit( $endpoint ) . 'chat/completions';
      }
      return $url;
    }
    else if ( $query instanceof Meow_MWAI_Query_Transcribe ) {
      $modeEndpoint = $query->feature === 'translation' ? 'translations' : 'transcriptions';
      $url .= trailingslashit( $endpoint ) . 'audio/' . $modeEndpoint;
      return $url;
    }
    else if ( $query instanceof Meow_MWAI_Query_Embed ) {
      $url .= trailingslashit( $endpoint ) . 'embeddings';
      if ( $this->envType === 'azure' ) {
        $deployment_name = $this->get_azure_deployment_name( $query->model );
        $url = trailingslashit( $endpoint ) . 'openai/deployments/' .
          $deployment_name . '/embeddings?' . $this->azureApiVersion;
      }
      return $url;
    }
    else if ( $query instanceof Meow_MWAI_Query_EditImage ) {
      $url .= trailingslashit( $endpoint ) . 'images/edits';
      if ( $this->envType === 'azure' ) {
        $deployment_name = $this->get_azure_deployment_name( $query->model );
        $url = trailingslashit( $endpoint ) . 'openai/deployments/' .
          $deployment_name . '/images/edits?' . $this->azureApiVersion;
      }
      return $url;
    }
    else if ( $query instanceof Meow_MWAI_Query_Image ) {
      $url .= trailingslashit( $endpoint ) . 'images/generations';
      if ( $this->envType === 'azure' ) {
        $deployment_name = $this->get_azure_deployment_name( $query->model );
        $url = trailingslashit( $endpoint ) . 'openai/deployments/' .
          $deployment_name . '/images/generations?' . $this->azureApiVersion;
      }
      return $url;
    }
    throw new Exception( 'The query is not supported by build_url().' );
  }

  protected function build_headers( $query ) {
    if ( $query->apiKey ) {
      $this->apiKey = $query->apiKey;
    }
    if ( empty( $this->apiKey ) ) {
      throw new Exception( 'No API Key provided. Please visit the Settings. (ChatML Engine)' );
    }
    $headers = [
      'Content-Type' => 'application/json',
      'Authorization' => 'Bearer ' . $this->apiKey,
    ];
    if ( $this->organizationId ) {
      $headers['OpenAI-Organization'] = $this->organizationId;
    }
    if ( $this->envType === 'azure' ) {
      $headers = [ 'Content-Type' => 'application/json', 'api-key' => $this->apiKey ];
    }
    return $headers;
  }

  protected function build_options( $headers, $json = null, $forms = null, $method = 'POST' ) {
    $body = null;
    if ( !empty( $forms ) ) {
      $boundary = wp_generate_password( 24, false );
      $headers['Content-Type'] = 'multipart/form-data; boundary=' . $boundary;
      $body = $this->build_form_body( $forms, $boundary );
    }
    else if ( !empty( $json ) ) {
      $body = $this->safe_json_encode( $json, 'request body' );
    }
    $options = [
      'headers' => $headers,
      'method' => $method,
      'timeout' => MWAI_TIMEOUT,
      'body' => $body,
      'sslverify' => MWAI_SSL_VERIFY
    ];
    return $options;
  }
  // object: "thread.message.delta"
  protected function stream_data_handler( $json ) {
    $content = null;
    $handledCondition = false;  // Track if we entered any condition

    // Get additional data from the JSON
    if ( isset( $json['model'] ) ) {
      $this->inModel = $json['model'];
    }
    if ( isset( $json['id'] ) ) {
      $this->inId = $json['id'];

      // Send start event if debug mode is enabled and not already sent
      if ( $this->currentDebugMode && $this->streamCallback && !$this->streamStartEmitted ) {
        $this->streamStartEmitted = true;
        $event = Meow_MWAI_Event::status( 'Starting stream...' )
          ->set_metadata( 'model', $this->inModel )
            ->set_metadata( 'id', $this->inId );
        call_user_func( $this->streamCallback, $event );
      }
    }

    // Providers send no-op frames (keepalive, ping) purely to hold the SSE connection
    // open through proxies. They carry no content and there is nothing to handle, so
    // return before the "unhandled streaming JSON structure" log at the end of this
    // method reports them as a parsing problem. They are expected traffic, not errors.
    $eventType = $json['type'] ?? null;
    if ( in_array( $eventType, [ 'keepalive', 'ping' ], true ) ) {
      return null;
    }

    $object = $json['object'] ?? null;

    if ( $object === 'thread.run' ) {
      $handledCondition = true;
      $this->inThreadId = $json['thread_id'];
      if ( $json['status'] === 'failed' ) {
        $error = $json['last_error']['message'] ?? 'The run failed.';
        throw new Exception( $error );
      }
    }
    else if ( $object === 'thread.run.step.delta' ) {
      $handledCondition = true;
      if ( $json['delta']['step_details']['type'] === 'tool_calls' ) {
        foreach ( $json['delta']['step_details']['tool_calls'] as $tool_call ) {
          $index = $tool_call['index'] ?? null;
          // unset (not "= null") to break the reference from the previous loop
          // iteration. Assigning null would null out the tool call we just stored
          // in $this->streamToolCalls, leaving a null hole for parallel tool calls
          // (Mistral rejects that with a 422; OpenAI silently tolerates it).
          unset( $currentStreamToolCall );
          if ( $index !== null && isset( $this->streamToolCalls[$index] ) ) {
            $currentStreamToolCall = &$this->streamToolCalls[$index];
          }
          else {
            $this->streamToolCalls[] = [
              'id' => null,
              'type' => null,
              'function' => [ 'name' => '', 'arguments' => '' ],
              'code_interpreter' => [ 'input' => '', 'outputs' => [] ],
            ];
            end( $this->streamToolCalls );
            $currentStreamToolCall = &$this->streamToolCalls[ key( $this->streamToolCalls ) ];

            // Send tool call initiated event
            if ( $this->currentDebugMode && $this->streamCallback ) {
              $event = Meow_MWAI_Event::status( 'Initiating tool call...' );
              call_user_func( $this->streamCallback, $event );
            }
          }
          if ( !empty( $tool_call['id'] ) ) {
            $currentStreamToolCall['id'] = $tool_call['id'];
          }
          if ( !empty( $tool_call['type'] ) ) {
            $currentStreamToolCall['type'] = $tool_call['type'];
          }
          if ( isset( $tool_call['function'] ) ) {
            $function = $tool_call['function'];
            if ( isset( $function['name'] ) ) {
              $currentStreamToolCall['function']['name'] .= $function['name'];
            }
            if ( isset( $function['arguments'] ) ) {
              $currentStreamToolCall['function']['arguments'] .= $function['arguments'];
            }
          }
          if ( isset( $tool_call['code_interpreter'] ) ) {
            $code_interpreter = $tool_call['code_interpreter'];
            if ( isset( $code_interpreter['input'] ) ) {
              $currentStreamToolCall['code_interpreter']['input'] .= $code_interpreter['input'];
            }
            if ( isset( $code_interpreter['outputs'] ) ) {
              $currentStreamToolCall['code_interpreter']['outputs'] = $code_interpreter['outputs'];
            }
          }
          $this->streamLastMessage['tool_calls'] = $this->streamToolCalls;
        }
      }
    }
    else if ( $object === 'thread.message.delta' ) {
      $handledCondition = true;
      $delta = $json['delta']['content'][0] ?? null;
      if ( $delta ) {
        switch ( $delta['type'] ?? null ) {
          case 'text':
            if ( !empty( $delta['value'] ) && is_string( $delta['value'] ) ) {
              $content = $delta['value'];
            }
            else if ( !empty( $delta['text'] ) && is_string( $delta['text'] ) ) {
              $content = $delta['text'];
            }
            else if ( !empty( $delta['text'] ) && is_array( $delta['text'] ) ) {
              $text = $delta['text'];
              if ( !empty( $text['annotations'] ) ) {
                $this->streamAnnotations = array_merge( $this->streamAnnotations, $text['annotations'] );
              }
              if ( isset( $text['value'] ) ) {
                $content = $text['value'];
              }
            }
            else {
              error_log( 'AI Engine: Unknown text format: ' . json_encode( $delta ) );
            }
            break;
          case 'image':
            $content = $delta['url'];
            break;
          case 'image_file':
            $fileId = $delta['image_file']['file_id'];
            $content = '<!-- IMG #' . $fileId . ' -->';
            $this->streamImageIds[] = $fileId;
            break;
          case 'function_call':
            // TODO: Re-evaluate after 2027-01-26. This is the deprecated OpenAI
            // "function_call" streaming format, superseded by "tool_calls". It decodes
            // each delta and replaces (instead of concatenating like the tool_calls
            // path), so a provider that streams fragmented args here would lose them.
            // Confirm no supported provider still uses this format, then remove it.
            if ( empty( $this->streamFunctionCall ) ) {
              $this->streamFunctionCall = [ 'name' => '', 'arguments' => [] ];
            }
            $this->streamFunctionCall['name'] = $delta['function_call']['name'] ?? $this->streamFunctionCall['name'];
            if ( isset( $delta['function_call']['arguments'] ) ) {
              $args = json_decode( $delta['function_call']['arguments'], true );
              $this->streamFunctionCall['arguments'] = $args ?? [];
            }
            break;
          case 'tool_call':
            $tool_call = $delta['tool_call'];
            $index = $tool_call['index'] ?? null;
            // unset (not "= null") to break the reference from the previous loop
            // iteration. Assigning null would null out the tool call we just stored
            // in $this->streamToolCalls, leaving a null hole for parallel tool calls
            // (Mistral rejects that with a 422; OpenAI silently tolerates it).
            unset( $currentStreamToolCall );
            if ( $index !== null && isset( $this->streamToolCalls[$index] ) ) {
              $currentStreamToolCall = &$this->streamToolCalls[$index];
            }
            else {
              $this->streamToolCalls[] = [
                'id' => null,
                'type' => null,
                'function' => [ 'name' => '', 'arguments' => '' ]
              ];
              end( $this->streamToolCalls );
              $currentStreamToolCall = &$this->streamToolCalls[ key( $this->streamToolCalls ) ];
            }
            break;
        }
      }
    }
    else if ( $object === 'thread.run.step' ) {
      $handledCondition = true;
      //$type = $json['step'];
      // Could be tool_calls, means an OpenAI Assistant is doing something.
    }
    else {
      if ( !empty( $json['choices'][0]['finish_reason'] ) ) {
        $this->streamFinishReason = $json['choices'][0]['finish_reason'];
      }
      if ( isset( $json['choices'][0]['text'] ) ) {
        $handledCondition = true;
        $content = $json['choices'][0]['text'];
      }
      else if ( isset( $json['choices'][0]['delta']['content'] ) ) {
        $handledCondition = true;
        $content = $json['choices'][0]['delta']['content'];
        // Thinking models (Mistral Large) stream a list of parts: the thinking goes with the
        // thinking, and only the "text" parts are the reply.
        if ( is_array( $content ) ) {
          foreach ( $content as $part ) {
            if ( is_array( $part ) && ( $part['type'] ?? '' ) === 'thinking' ) {
              $thought = Meow_MWAI_Reply::text_from_content( $part['thinking'] ?? '' );
              if ( $thought !== '' ) {
                $this->streamThinking = ( $this->streamThinking ?? '' ) . $thought;
              }
            }
          }
          $content = Meow_MWAI_Reply::text_from_content( $content );
        }
      }
      else if ( isset( $json['choices'][0]['delta']['function_call'] ) ) {
        // TODO: Re-evaluate after 2027-01-26. Deprecated "function_call" stream path
        // (same deprecation as the object-based case above); remove once no provider uses it.
        $handledCondition = true;
        if ( empty( $this->streamFunctionCall ) ) {
          $this->streamFunctionCall = [ 'name' => '', 'arguments' => [] ];
        }
        $this->streamFunctionCall['name'] = $json['choices'][0]['delta']['function_call']['name'] ?? $this->streamFunctionCall['name'];
        if ( isset( $json['choices'][0]['delta']['function_call']['arguments'] ) ) {
          $args = json_decode( $json['choices'][0]['delta']['function_call']['arguments'], true );
          $this->streamFunctionCall['arguments'] = $args ?? [];
        }
      }
      else if ( isset( $json['choices'][0]['delta']['tool_calls'] ) ) {
        $handledCondition = true;
        // New schema detected – drop any half-built legacy call to prevent duplicates
        $this->streamFunctionCall = null;

        foreach ( $json['choices'][0]['delta']['tool_calls'] as $tool_call ) {
          $index = $tool_call['index'] ?? null;
          // unset (not "= null") to break the reference from the previous loop
          // iteration. Assigning null would null out the tool call we just stored
          // in $this->streamToolCalls, leaving a null hole for parallel tool calls
          // (Mistral rejects that with a 422; OpenAI silently tolerates it).
          unset( $currentStreamToolCall );
          if ( $index !== null && isset( $this->streamToolCalls[$index] ) ) {
            $currentStreamToolCall = &$this->streamToolCalls[$index];
          }
          else {
            $this->streamToolCalls[] = [
              'id' => null,
              'type' => null,
              'function' => [ 'name' => '', 'arguments' => '' ]
            ];
            end( $this->streamToolCalls );
            $currentStreamToolCall = &$this->streamToolCalls[ key( $this->streamToolCalls ) ];
          }
          if ( !empty( $tool_call['id'] ) ) {
            $currentStreamToolCall['id'] = $tool_call['id'];
          }
          if ( !empty( $tool_call['type'] ) ) {
            $currentStreamToolCall['type'] = $tool_call['type'];
          }
          if ( isset( $tool_call['function'] ) ) {
            $function = $tool_call['function'];
            if ( isset( $function['name'] ) ) {
              $currentStreamToolCall['function']['name'] .= $function['name'];
            }
            if ( isset( $function['arguments'] ) ) {
              $currentStreamToolCall['function']['arguments'] .= $function['arguments'];
            }
          }
          $this->streamLastMessage['tool_calls'] = $this->streamToolCalls;
        }
      }
      else if ( isset( $json['choices'][0]['delta']['role'] ) ) {
        $handledCondition = true;
        $this->streamLastMessage = [
          'role' => $json['choices'][0]['delta']['role'],
          'content' => null
        ];
      }

      // Handle thinking/reasoning content (from Ollama and potentially other models)
      // This can appear alongside or instead of regular content
      if ( isset( $json['choices'][0]['delta']['reasoning'] ) ) {
        $handledCondition = true;
        $thinking = $json['choices'][0]['delta']['reasoning'];
        if ( !empty( $thinking ) ) {
          $this->streamThinking = ( $this->streamThinking ?? '' ) . $thinking;
        }
      }
      // Also check for 'thinking' field (OpenAI's o1 models use this)
      else if ( isset( $json['choices'][0]['delta']['thinking'] ) ) {
        $handledCondition = true;
        $thinking = $json['choices'][0]['delta']['thinking'];
        if ( !empty( $thinking ) ) {
          $this->streamThinking = ( $this->streamThinking ?? '' ) . $thinking;
        }
      }
    }

    $usage = $json['usage'] ?? [];
    if ( isset( $usage['prompt_tokens'], $usage['completion_tokens'] ) ) {
      $this->streamInTokens = (int) $usage['prompt_tokens'];
      $this->streamOutTokens = (int) $usage['completion_tokens'];
      $this->cachedInTokens = Meow_MWAI_Engines_Core::read_cached_tokens( $usage );

      if ( isset( $usage['cost'] ) ) {
        $this->streamCost = (float) $usage['cost'];
      }
    }

    // If content is an array, let's try to convert it into a string. Normally, there would be a 'value' key.
    if ( is_array( $content ) ) {
      if ( isset( $content['value'] ) ) {
        $content = $content['value'];
      }
      else {
        throw new Exception( 'Could not read this: ' . json_encode( $content ) );
      }
    }

    // Log unhandled JSON in dev mode
    if ( !$handledCondition && $this->core->get_option( 'dev_mode' ) ) {
      error_log( '[AI Engine] Unhandled streaming JSON structure: ' . json_encode( $json ) );
    }

    // Avoid some endings
    $endings = [ '', '</s>' ];
    if ( in_array( $content, $endings ) ) {
      $content = null;
    }

    if ( $content !== '0' && empty( $content ) ) {
      return null;
    }
    if ( is_string( $content ) ) {
      $content = $this->filter_inline_thinking( $content );
      if ( $content === '' ) {
        return null;
      }
    }
    return $content;
  }

  /**
  * Qwen-style open models emit their reasoning INLINE in the content as
  * <think>...</think>. Route it to streamThinking (with a single thinking
  * event per block) so the visible reply only contains the actual answer.
  */
  protected function filter_inline_thinking( $content ) {
    if ( $this->streamThinkTag === 0 &&
         strpos( $content, '<think>' ) === false && strpos( $content, '</think>' ) === false ) {
      return $content;
    }
    $out = '';
    $thought = '';
    $remaining = $content;
    while ( $remaining !== '' ) {
      if ( $this->streamThinkTag === 0 ) {
        $pos = strpos( $remaining, '<think>' );
        if ( $pos === false ) {
          $out .= $remaining;
          break;
        }
        $out .= substr( $remaining, 0, $pos );
        $remaining = substr( $remaining, $pos + 7 );
        $this->streamThinkTag = 1;
        if ( $this->currentDebugMode && !empty( $this->streamCallback ) ) {
          call_user_func( $this->streamCallback, Meow_MWAI_Event::thinking( 'Thinking...' ) );
        }
      }
      else {
        $pos = strpos( $remaining, '</think>' );
        if ( $pos === false ) {
          $thought .= $remaining;
          break;
        }
        $thought .= substr( $remaining, 0, $pos );
        // The answer usually follows the block after blank lines.
        $remaining = ltrim( substr( $remaining, $pos + 8 ), "\n" );
        $this->streamThinkTag = 0;
      }
    }
    if ( $thought !== '' ) {
      $this->streamThinking = ( $this->streamThinking ?? '' ) . $thought;
    }
    return $out;
  }

  /**
  * Same cleanup for non-streaming replies: closed blocks are removed, and a
  * trailing unclosed block (the model spent its whole budget thinking) too.
  */
  public static function strip_inline_thinking( $text ) {
    if ( !is_string( $text ) || strpos( $text, '<think>' ) === false ) {
      return $text;
    }
    $text = preg_replace( '/<think>.*?<\/think>/s', '', $text );
    $text = preg_replace( '/<think>.*$/s', '', $text );
    return ltrim( $text );
  }

  public function run( $query, $streamCallback = null, $maxDepth = 5 ) {
    // Check if this is a realtime model being used with chat completions
    if ( $this->is_realtime_model( $query->model ) ) {
      throw new Exception(
        'Realtime models (like ' . $query->model . ') are designed for voice/audio interactions and cannot be used with this API.'
      );
    }

    return parent::run( $query, $streamCallback, $maxDepth );
  }

  public function run_query( $url, $options, $isStream = false ) {
    try {
      $options['stream'] = $isStream;
      if ( $isStream ) {
        $options['filename'] = tempnam( sys_get_temp_dir(), 'mwai-stream-' );
      }

      // Check if queries debug is enabled
      $queries_debug = $this->core->get_option( 'queries_debug_mode' );

      // Log the request if queries debug is enabled
      if ( $queries_debug ) {
        error_log( '[AI Engine Queries] --> Request to: ' . $url );

        if ( isset( $options['body'] ) ) {
          // This is the actual body being sent to the AI service
          $body_log = is_string( $options['body'] ) ? $options['body'] : json_encode( $options['body'] );

          // Pretty print JSON if possible
          $decoded = json_decode( $body_log, true );
          if ( json_last_error() === JSON_ERROR_NONE ) {
            error_log( json_encode( $decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
          }
          else {
            error_log( $body_log );
          }
        }
      }

      $res = wp_remote_get( $url, $options );

      if ( is_wp_error( $res ) ) {
        throw new Exception( $res->get_error_message() );
      }

      $responseCode = wp_remote_retrieve_response_code( $res );

      // For streaming requests the response body is written to a temp file, so
      // wp_remote_retrieve_body() comes back empty. Read it back here so provider
      // error details (e.g. a 422 from Mistral) aren't lost on streaming requests.
      $errorBody = wp_remote_retrieve_body( $res );
      if ( empty( $errorBody ) && $isStream && !empty( $options['filename'] ) && file_exists( $options['filename'] ) ) {
        $errorBody = file_get_contents( $options['filename'] );
      }

      if ( $responseCode === 404 ) {
        // A 404 here is almost always an invalid model name for this provider
        // (the endpoint URL is correct), so surface the provider's own message.
        $detail = !empty( $errorBody ) ? ' Response: ' . $errorBody : '';
        throw new Exception( 'The API returned 404 for ' . $url . '. This usually means the model is not valid for this provider.' . $detail );
      }
      else if ( $responseCode === 400 ) {
        error_log( '[AI Engine] 400 Bad Request - Full response body: ' . $errorBody );
        $message = !empty( $errorBody ) ? $errorBody : wp_remote_retrieve_response_message( $res );
        if ( empty( $message ) ) {
          $message = 'Bad Request';
        }
        throw new Exception( $message );
      }
      else if ( $responseCode >= 400 ) {
        // Any other 4xx/5xx (401, 403, 422, 429, 500, 502...). The body is thrown
        // raw on purpose: the callers run it through try_decode_error() to pull out
        // the provider's message, whatever its shape. Before this branch was generic,
        // a Mistral 403 (tier_not_allowed) fell through to the JSON path and only
        // ever surfaced as "Invalid response (no model information)".
        $message = !empty( $errorBody ) ? $errorBody : wp_remote_retrieve_response_message( $res );
        if ( empty( $message ) ) {
          $message = 'HTTP ' . $responseCode;
        }
        throw new Exception( $message );
      }

      if ( $isStream ) {
        return [ 'stream' => true ];
      }

      $response = wp_remote_retrieve_body( $res );
      $headersRes = wp_remote_retrieve_headers( $res );
      $headers = $headersRes->getAll();

      // Check if Content-Type is 'multipart/form-data' or 'text/plain'
      // If so, we don't need to decode the response
      $normalizedHeaders = array_change_key_case( $headers, CASE_LOWER );
      $resContentType = $normalizedHeaders['content-type'] ?? '';
      // A header sent twice (a proxy on the way can add one) comes back as an array, and every
      // request then failed on "strpos(): Argument #1 must be of type string" (Bobby, HS 3539490832).
      if ( is_array( $resContentType ) ) {
        $resContentType = implode( ', ', $resContentType );
      }
      if ( strpos( $resContentType, 'multipart/form-data' ) !== false || strpos( $resContentType, 'text/plain' ) !== false ) {
        // Log the response if queries debug is enabled
        if ( $queries_debug && !$isStream ) {
          error_log( '[AI Engine Queries] Response Headers: ' . json_encode( $headers ) );
          error_log( '[AI Engine Queries] Response Body (raw): ' . substr( $response, 0, 1000 ) . '...' );
        }
        return [ 'stream' => false, 'headers' => $headers, 'data' => $response ];
      }

      $data = json_decode( $response, true );
      $this->handle_response_errors( $data );

      // Log the response if queries debug is enabled
      if ( $queries_debug && !$isStream ) {
        // Log the raw response as received from the AI service
        error_log( '[AI Engine Queries] <-- Response:' );

        // Pretty print JSON if possible
        if ( json_last_error() === JSON_ERROR_NONE && is_array( $data ) ) {
          error_log( json_encode( $data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
        }
        else {
          error_log( $response );
        }
      }

      return [ 'headers' => $headers, 'data' => $data ];
    }
    catch ( Exception $e ) {
      $service = $this->get_service_name();
      Meow_MWAI_Logging::error( "$service: " . $e->getMessage() );

      // Log error response if queries debug is enabled
      if ( $queries_debug ) {
        error_log( '[AI Engine Queries] Error occurred: ' . $e->getMessage() );
      }

      throw $e;
    }
    finally {
      if ( $isStream && file_exists( $options['filename'] ) ) {
        unlink( $options['filename'] );
      }
    }
  }

  private function get_audio( $url ) {
    require_once( ABSPATH . 'wp-admin/includes/media.php' );

    // Validate URL scheme to prevent SSRF attacks
    $parts = wp_parse_url( $url );
    if ( !isset( $parts['scheme'] ) || !in_array( $parts['scheme'], [ 'http', 'https' ], true ) ) {
      throw new Exception( 'Invalid URL scheme; only HTTP/HTTPS allowed.' );
    }

    // Use wp_safe_remote_get to block localhost/private IPs (SSRF protection)
    $response = wp_safe_remote_get( $url, [
      'timeout' => 60,
      'redirection' => 0  // Prevent redirect-based bypass
    ] );
    if ( is_wp_error( $response ) ) {
      throw new Exception( 'Failed to download audio: ' . $response->get_error_message() );
    }
    $audio_data = wp_remote_retrieve_body( $response );
    if ( empty( $audio_data ) ) {
      throw new Exception( 'Failed to download audio: empty response.' );
    }

    $tmpFile = tempnam( sys_get_temp_dir(), 'audio_' );
    file_put_contents( $tmpFile, $audio_data );
    $length = null;
    $metadata = wp_read_audio_metadata( $tmpFile );
    if ( isset( $metadata['length'] ) ) {
      $length = $metadata['length'];
    }
    $data = file_get_contents( $tmpFile );
    unlink( $tmpFile );
    return [ 'data' => $data, 'length' => $length ];
  }

  public function run_transcribe_query( $query ) {
    $audioData = null;

    // Priority 1: Direct audio data
    if ( !empty( $query->audioData ) ) {
      $audioData = [
        'data' => $query->audioData,
        'length' => strlen( $query->audioData ) / 1024 // KB
      ];
    }
    // Priority 2: File path
    else if ( !empty( $query->path ) ) {
      // Last line of defense: REST callers never get to set this (the routes strip the
      // key), but simpleTranscribeAudio() is public PHP API, so a path can legitimately
      // arrive from site code. Confinement is not applied here on purpose: real callers
      // do transcribe files from outside the uploads directory. Stream wrappers are the
      // part that is never legitimate.
      $path = Meow_MWAI_Core::sanitize_file_path( $query->path );
      if ( !file_exists( $path ) ) {
        throw new Exception( 'Audio file not found: ' . $path );
      }
      if ( !is_readable( $path ) ) {
        throw new Exception( 'Audio file is not readable: ' . $path );
      }
      $audioData = [
        'data' => file_get_contents( $path ),
        'length' => filesize( $path ) / 1024 // KB
      ];
    }
    // Priority 3: Attached file object
    else if ( method_exists( $query, 'getAttachments' ) ) {
      $attachments = $query->getAttachments();
      if ( !empty( $attachments ) ) {
        $file = $attachments[0];
        $audioData = [
          'data' => $file->get_data(),
          'length' => strlen( $file->get_data() ) / 1024 // KB
        ];
      }
    }
    // Priority 4: URL (backward compatibility)
    else if ( !empty( $query->url ) ) {
      if ( !filter_var( $query->url, FILTER_VALIDATE_URL ) ) {
        throw new Exception( 'Invalid URL for transcription.' );
      }
      $audioData = $this->get_audio( $query->url );
    }
    else {
      throw new Exception( 'No audio source provided for transcription. Please provide either audioData, path, attachedFiles, or url.' );
    }

    $body = $this->build_body( $query, null, $audioData['data'] );
    $url = $this->build_url( $query );
    $headers = $this->build_headers( $query );
    $options = $this->build_options( $headers, null, $body );

    // Perform the request
    try {
      $res = $this->run_query( $url, $options );
      $data = $res['data'];
      if ( empty( $data ) ) {
        throw new Exception( 'Invalid data for transcription.' );
      }
      $usage = $this->core->record_audio_usage( $query->model, $audioData['length'] );
      $reply = new Meow_MWAI_Reply( $query );
      $reply->set_usage( $usage );
      $reply->set_choices( $data );
      return $reply;
    }
    catch ( Exception $e ) {
      $service = $this->get_service_name();
      Meow_MWAI_Logging::error( "$service: " . $e->getMessage() );
      throw new Exception( "$service: " . $e->getMessage() );
    }
  }

  public function run_embedding_query( $query ) {
    // Pre-validate token count against the embedding model's limit.
    // OpenAI embedding models (text-embedding-3-small/large, ada-002) all cap
    // at 8192 input tokens; sending a longer chunk yields an opaque
    // "Invalid 'input': maximum context length is 8192 tokens" error. Count
    // locally via tiktoken (bundled) so we fail with a clear message up front.
    $embedding_max_tokens = apply_filters( 'mwai_embedding_max_tokens', 8192, $query->model );
    if ( !empty( $query->message ) && $embedding_max_tokens > 0 ) {
      $token_count = Meow_MWAI_Core::estimate_tokens( $query->message, $query->model );
      if ( $token_count > $embedding_max_tokens ) {
        throw new Exception( sprintf(
          'Embedding input is %d tokens, exceeds the %d-token limit for %s. Split this entry into smaller chunks and try again.',
          $token_count,
          $embedding_max_tokens,
          $query->model
        ) );
      }
    }

    $body = $this->build_body( $query );
    $url = $this->build_url( $query );
    $headers = $this->build_headers( $query );
    $options = $this->build_options( $headers, $body );

    try {
      $res = $this->run_query( $url, $options );
      $data = $res['data'];
      if ( empty( $data ) || !isset( $data['data'] ) ) {
        throw new Exception( 'Invalid data for embedding.' );
      }
      $usage = $data['usage'];
      $this->core->record_tokens_usage( $query->model, $usage['prompt_tokens'] );
      $reply = new Meow_MWAI_Reply( $query );
      $reply->set_usage( $usage );
      $reply->set_choices( $data['data'] );
      return $reply;
    }
    catch ( Exception $e ) {
      $message = $e->getMessage();
      $error = $this->try_decode_error( $message );
      if ( !is_null( $error ) ) {
        $message = $error;
      }
      $service = $this->get_service_name();
      Meow_MWAI_Logging::error( "$service: " . $message );
      throw new Exception( "$service: " . $message );
    }
  }

  public function try_decode_error( $data ) {
    $json = json_decode( $data, true );
    return is_array( $json ) ? $this->extract_error_message( $json ) : null;
  }

  /**
  * Pulls the human-readable message out of a decoded provider error body, or null
  * when the body does not look like an error. Two shapes exist in the wild:
  * - OpenAI-style, nested: {"error": {"message": "...", "type": "..."}} (or "error" as a string)
  * - Mistral-style, flat: {"object": "error", "message": "...", "type": "...", "code": "..."}
  */
  protected function extract_error_message( array $json ): ?string {
    if ( !empty( $json['error'] ) ) {
      $err = $json['error'];
      if ( is_array( $err ) ) {
        return isset( $err['message'] ) ? (string) $err['message'] : json_encode( $err );
      }
      return (string) $err;
    }
    $isFlatError = ( $json['object'] ?? '' ) === 'error' || ( isset( $json['type'] ) && !isset( $json['choices'] ) );
    if ( $isFlatError && !empty( $json['message'] ) && is_string( $json['message'] ) ) {
      return $json['message'];
    }
    return null;
  }

  protected function finalize_choices( $choices, $responseData, $query ) {
    // Clean up duplicate function calls: prefer tool_calls over legacy function_call
    foreach ( $choices as &$choice ) {
      if ( isset( $choice['message'] ) ) {
        // If we have both tool_calls and function_call, remove function_call
        if ( isset( $choice['message']['tool_calls'] ) && !empty( $choice['message']['tool_calls'] ) &&
             isset( $choice['message']['function_call'] ) ) {
          unset( $choice['message']['function_call'] );
        }
      }
    }
    return $choices;
  }

  public function run_completion_query( $query, $streamCallback = null ): Meow_MWAI_Reply {
    // Check if this is a GPT-5 model - they don't support Chat Completions API
    if ( $this->is_gpt5_model( $query->model ) ) {
      throw new Exception( 'GPT-5 models only support the Responses API. Please enable "Use Responses API" in AI Engine settings to use ' . $query->model . '.' );
    }

    $isStreaming = !is_null( $streamCallback );

    // Initialize debug mode
    $this->init_debug_mode( $query );

    // Store the callback for event emission (both streaming and non-streaming debug mode)
    if ( !is_null( $streamCallback ) ) {
      $this->streamCallback = $streamCallback;
    }

    if ( $isStreaming ) {
      add_action( 'http_api_curl', [ $this, 'stream_handler' ], 10, 3 );
    }

    $this->reset_stream();
    $body = $this->build_body( $query, $streamCallback );
    $url = $this->build_url( $query );
    $headers = $this->build_headers( $query );
    $options = $this->build_options( $headers, $body );

    // Emit "Request sent" event for feedback queries
    if ( $this->currentDebugMode && !empty( $streamCallback ) &&
         ( $query instanceof Meow_MWAI_Query_Feedback || $query instanceof Meow_MWAI_Query_AssistFeedback ) ) {
      $event = Meow_MWAI_Event::request_sent()
        ->set_metadata( 'is_feedback', true )
        ->set_metadata( 'feedback_count', count( $query->blocks ) );
      call_user_func( $streamCallback, $event );
    }

    try {
      $res = $this->run_query( $url, $options, $streamCallback );
      $reply = new Meow_MWAI_Reply( $query );

      $returned_id = null;
      $returned_model = $this->inModel;
      $returned_in_tokens = null;
      $returned_out_tokens = null;
      $returned_price = null;
      $returned_choices = [];

      // Streaming Mode
      if ( $isStreaming ) {
        if ( empty( $this->streamContent ) ) {
          $error = $this->try_decode_error( $this->streamBuffer );
          if ( !is_null( $error ) ) {
            throw new Exception( $error );
          }
          // A stream that ends without a single chunk (no id, no content, no
          // tool call, no thinking) is a provider failure, not a reply. OVH
          // answers 200 with a lone [DONE] when it rejects a parameter, which
          // used to be saved as a silent empty message.
          if ( empty( $this->streamToolCalls ) && empty( $this->streamFunctionCall ) &&
               empty( $this->streamThinking ) && is_null( $this->inId ) ) {
            throw new Exception( 'The AI service closed the stream without sending a reply. A parameter (often Max Tokens) may exceed what this model supports.' );
          }
        }
        $returned_id = $this->inId;
        $returned_model = $this->inModel ? $this->inModel : $query->model;

        // Use regular content if available, otherwise fall back to thinking/reasoning
        $finalContent = $this->streamContent;
        // Not when Max Tokens ran out mid-thought: the reasoning is not an answer, and showing it
        // as one read like a broken reply. The truncated notice explains it instead.
        if ( empty( $finalContent ) && !empty( $this->streamThinking ) && $this->streamFinishReason !== 'length' ) {
          // Use thinking content as fallback when there's no regular content
          // This happens with Ollama when it returns only reasoning/thinking
          // Wrap in asterisks to show as italics in markdown
          $finalContent = '*' . $this->streamThinking . '*';

          // Log this for debugging
          if ( $this->core->get_option( 'queries_debug_mode' ) ) {
            error_log( '[AI Engine] Using thinking/reasoning content as fallback (no regular content available)' );
          }
        }

        $message = [ 'role' => 'assistant', 'content' => $finalContent ];
        // Prefer tool_calls; fall back to legacy only if necessary
        if ( !empty( $this->streamToolCalls ) ) {
          $message['tool_calls'] = $this->streamToolCalls;
        }
        elseif ( !empty( $this->streamFunctionCall ) ) {
          $message['function_call'] = $this->streamFunctionCall;
        }

        // Optionally include thinking as metadata if both content and thinking exist
        if ( !empty( $this->streamContent ) && !empty( $this->streamThinking ) ) {
          $message['thinking'] = $this->streamThinking;
        }
        if ( !is_null( $this->streamInTokens ) ) {
          $returned_in_tokens = $this->streamInTokens;
        }
        if ( !is_null( $this->streamOutTokens ) ) {
          $returned_out_tokens = $this->streamOutTokens;
        }
        if ( !is_null( $this->streamCost ) ) {
          $returned_price = $this->streamCost;
        }
        $returned_choices = [ [ 'message' => $message ] ];
        $returned_choices = $this->finalize_choices( $returned_choices, null, $query );

        // Log streaming response data if queries debug is enabled
        $queries_debug = $this->core->get_option( 'queries_debug_mode' );
        if ( $queries_debug ) {
          error_log( '[AI Engine Queries] Streaming Response Collected (ChatML):' );
          $streaming_data = [
            'id' => $returned_id,
            'model' => $returned_model,
            'content_length' => strlen( $this->streamContent ),
            'content_preview' => substr( $this->streamContent, 0, 200 ) . ( strlen( $this->streamContent ) > 200 ? '...' : '' ),
            'function_calls' => !empty( $this->streamFunctionCall ) ? '1 function call' : 'none',
            'tool_calls' => !empty( $this->streamToolCalls ) ? count( $this->streamToolCalls ) . ' tool calls' : 'none',
            'usage' => [
              'input_tokens' => $returned_in_tokens,
              'output_tokens' => $returned_out_tokens,
              'cost' => $returned_price
            ]
          ];

          // Log tool calls details if present
          if ( !empty( $this->streamToolCalls ) ) {
            $streaming_data['tool_calls_details'] = [];
            foreach ( $this->streamToolCalls as $tool_call ) {
              $streaming_data['tool_calls_details'][] = [
                'id' => $tool_call['id'] ?? 'unknown',
                'name' => $tool_call['function']['name'] ?? 'unknown',
                'arguments' => substr( $tool_call['function']['arguments'] ?? '{}', 0, 100 ) . '...'
              ];
            }
          }

          // Log function call if present
          if ( !empty( $this->streamFunctionCall ) ) {
            $streaming_data['function_call'] = [
              'name' => $this->streamFunctionCall['name'] ?? 'unknown',
              'arguments' => substr( $this->streamFunctionCall['arguments'] ?? '{}', 0, 100 ) . '...'
            ];
          }

          error_log( json_encode( $streaming_data, JSON_PRETTY_PRINT ) );
        }
      }
      // Standard Mode
      else {
        $data = $res['data'];
        if ( empty( $data ) ) {
          throw new Exception( 'No content received (res is null).' );
        }

        // Comprehensive logging for non-streaming mode - capture FULL response
        $queries_debug = $this->core->get_option( 'queries_debug_mode' );
        if ( $queries_debug ) {
          error_log( '[AI Engine Queries] ========================================' );
          error_log( '[AI Engine Queries] FULL RESPONSE STRUCTURE (Non-streaming ChatML):' );
          error_log( json_encode( $data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
          error_log( '[AI Engine Queries] ========================================' );

          // Look specifically for container_id
          $this->search_for_container_id_recursive( $data, '' );
        }

        if ( !$data['model'] ) {
          $service = $this->get_service_name();
          Meow_MWAI_Logging::error( "$service: Invalid response (no model information)." );
          Meow_MWAI_Logging::error( print_r( $data, 1 ) );
          throw new Exception( 'Invalid response (no model information).' );
        }
        $returned_id = $data['id'];
        $returned_model = $data['model'];
        $usage = $data['usage'] ?? [];
        $returned_in_tokens = $usage['prompt_tokens'] ?? null;
        $returned_out_tokens = $usage['completion_tokens'] ?? null;
        $returned_price = $usage['total_cost'] ?? $usage['cost'] ?? null;
        $this->cachedInTokens = Meow_MWAI_Engines_Core::read_cached_tokens( $usage );
        $returned_choices = $data['choices'];
        $returned_choices = $this->finalize_choices( $returned_choices, $data, $query );

        // Strip inline <think> reasoning (Qwen-style models) from the reply.
        foreach ( $returned_choices as &$choice ) {
          if ( isset( $choice['message']['content'] ) && is_array( $choice['message']['content'] ) ) {
            $choice['message']['content'] = Meow_MWAI_Reply::text_from_content( $choice['message']['content'] );
          }
          if ( isset( $choice['message']['content'] ) && is_string( $choice['message']['content'] ) ) {
            $choice['message']['content'] = self::strip_inline_thinking( $choice['message']['content'] );
          }
        }
        unset( $choice );
      }

      // Set the results.
      $reply->set_choices( $returned_choices );
      $finishReason = $isStreaming ? $this->streamFinishReason : ( $data['choices'][0]['finish_reason'] ?? null );
      if ( $finishReason === 'length' ) {
        $reply->set_truncated();
      }
      if ( !empty( $returned_id ) ) {
        $reply->set_id( $returned_id );
      }
      if ( !empty( $returned_id ) ) {
        $reply->set_id( $returned_id );
      }

      // Handle tokens.
      $this->handle_tokens_usage(
        $reply,
        $query,
        $returned_model,
        $returned_in_tokens,
        $returned_out_tokens,
        $returned_price
      );
      // After handle_tokens_usage(): its overrides replace the whole usage array.
      $reply->set_cached_tokens( $this->cachedInTokens );

      return $reply;
    }
    catch ( Exception $e ) {
      $service = $this->get_service_name();
      Meow_MWAI_Logging::error( "$service: " . $e->getMessage() );
      // A non-2xx body arrives raw (see execute()); show its message, not the JSON, as the
      // streaming path already does.
      $message = "$service: " . ( $this->try_decode_error( $e->getMessage() ) ?? $e->getMessage() );
      throw new Exception( $message );
    }
    finally {
      if ( !is_null( $streamCallback ) ) {
        remove_action( 'http_api_curl', [ $this, 'stream_handler' ] );
      }
    }
  }

  public function handle_tokens_usage(
    $reply,
    $query,
    $returned_model,
    $returned_in_tokens,
    $returned_out_tokens,
    $returned_price = null
  ) {
    $returned_in_tokens = !is_null( $returned_in_tokens ) ? $returned_in_tokens :
      $reply->get_in_tokens( $query );
    $returned_out_tokens = !is_null( $returned_out_tokens ) ? $returned_out_tokens :
      $reply->get_out_tokens();
    $returned_price = !is_null( $returned_price ) ? $returned_price :
      $reply->get_price();
    $usage = $this->core->record_tokens_usage(
      $returned_model,
      $returned_in_tokens,
      $returned_out_tokens,
      $returned_price
    );
    $reply->set_usage( $usage );

    // Store the actual model returned by the API
    $reply->set_model( $returned_model );

    // Set default accuracy to 'estimated' for engines that don't override
    // Most engines (Google, Anthropic, etc.) estimate tokens and calculate price
    $reply->set_usage_accuracy( 'estimated' );
  }

  // Request to the OpenAI Images API (gpt-image models, token-based pricing)
  public function run_image_query( $query, $streamCallback = null ) {
    $body = $this->build_body( $query );
    $url = $this->build_url( $query );
    $headers = $this->build_headers( $query );
    $options = $this->build_options( $headers, $body );

    try {
      $res = $this->run_query( $url, $options );
      $data = $res['data'];
      $choices = $data['data'];
      $reply = new Meow_MWAI_Reply( $query );
      $model = $query->model;

      // gpt-image models always return usage with input/output tokens
      // (Images API uses 'input_tokens'/'output_tokens', not 'prompt_tokens'/'completion_tokens')
      $usage = $data['usage'] ?? [];
      $promptTokens = $usage['input_tokens'] ?? $usage['prompt_tokens'] ?? 0;
      $completionTokens = $usage['output_tokens'] ?? $usage['completion_tokens'] ?? 0;
      $this->core->record_tokens_usage( $model, $promptTokens, $completionTokens );
      $usage['queries'] = 1;
      $usage['accuracy'] = 'tokens';
      $reply->set_usage( $usage );
      $reply->set_usage_accuracy( 'tokens' );

      $reply->set_choices( $choices );
      $reply->set_type( 'images' );
      if ( empty( $reply->results ) ) {
        throw new Exception( 'The model answered without an image.' );
      }

      if ( $query->localDownload === 'uploads' || $query->localDownload === 'library' ) {
        foreach ( $reply->results as &$result ) {
          $fileId = $this->core->files->upload_file( $result, null, 'generated', [
            'query_envId' => $query->envId,
            'query_session' => $query->session,
            'query_model' => $query->model,
          ], $query->envId, $query->localDownload, $query->localDownloadExpiry );
          $fileUrl = $this->core->files->get_url( $fileId );
          $result = $fileUrl;
        }
      }
      $reply->result = $reply->results[0];
      return $reply;
    }
    catch ( Exception $e ) {
      $service = $this->get_service_name();
      Meow_MWAI_Logging::error( "$service: " . $e->getMessage() );
      throw new Exception( "$service: " . $e->getMessage() );
    }
  }

  public function run_editimage_query( $query ) {
    if ( ( $query->task ?? 'edit' ) === 'upscale' ) {
      throw new Exception( 'This model cannot upscale images. Nano Banana 3 can.' );
    }
    if ( ( $query->task ?? 'edit' ) === 'select' ) {
      throw new Exception( 'This model cannot select objects. Nano Banana 3 can.' );
    }
    $attachments = method_exists( $query, 'getAttachments' ) ? $query->getAttachments() : [];
    if ( empty( $attachments ) ) {
      throw new Exception( 'No image provided for editing.' );
    }
    // Ensure the model supports image editing
    $modelInfo = $this->retrieve_model_info( $query->model );
    if ( empty( $modelInfo['tags'] ) || !in_array( 'image-edit', $modelInfo['tags'] ) ) {
      throw new Exception( 'The model ' . $query->model . ' does not support image editing.' );
    }
    $file = $attachments[0];
    $imageData = $file->get_data();
    $body = $this->build_body( $query, null, $imageData );
    $url = $this->build_url( $query );
    $headers = $this->build_headers( $query );
    $options = $this->build_options( $headers, null, $body );

    try {
      $res = $this->run_query( $url, $options );
      $data = $res['data'];
      $choices = $data['data'];
      $reply = new Meow_MWAI_Reply( $query );
      $model = $query->model;

      // gpt-image models always return usage with input/output tokens
      // (Images API uses 'input_tokens'/'output_tokens', not 'prompt_tokens'/'completion_tokens')
      $usage = $data['usage'] ?? [];
      $promptTokens = $usage['input_tokens'] ?? $usage['prompt_tokens'] ?? 0;
      $completionTokens = $usage['output_tokens'] ?? $usage['completion_tokens'] ?? 0;
      $this->core->record_tokens_usage( $model, $promptTokens, $completionTokens );
      $usage['queries'] = 1;
      $usage['accuracy'] = 'tokens';
      $reply->set_usage( $usage );
      $reply->set_usage_accuracy( 'tokens' );

      $reply->set_choices( $choices );
      $reply->set_type( 'images' );
      if ( empty( $reply->results ) ) {
        throw new Exception( 'The model answered without an image.' );
      }

      if ( $query->localDownload === 'uploads' || $query->localDownload === 'library' ) {
        foreach ( $reply->results as &$result ) {
          $fileId = $this->core->files->upload_file( $result, null, 'generated', [
            'query_envId' => $query->envId,
            'query_session' => $query->session,
            'query_model' => $query->model,
          ], $query->envId, $query->localDownload, $query->localDownloadExpiry );
          $fileUrl = $this->core->files->get_url( $fileId );
          $result = $fileUrl;
        }
      }
      $reply->result = $reply->results[0];
      return $reply;
    }
    catch ( Exception $e ) {
      $service = $this->get_service_name();
      Meow_MWAI_Logging::error( "$service: " . $e->getMessage() );
      throw new Exception( "$service: " . $e->getMessage() );
    }
  }

  /*
  This is the rest of the OpenAI API support, not related to the models directly.
  */

  // Check if there are errors in the response from OpenAI, and throw an exception if so.
  // OpenAI uses { error: { message: ... } }; some compatible providers (xAI, etc.) use a
  // plain string in the error field. Handle both shapes.
  protected function handle_response_errors( $data ) {
    $message = is_array( $data ) ? $this->extract_error_message( $data ) : null;
    if ( is_null( $message ) ) {
      return;
    }
    if ( preg_match( '/API key provided(: .*)\./', $message, $matches ) ) {
      $message = str_replace( $matches[1], '', $message );
    }
    throw new Exception( $message );
  }

  public function list_files( $purposeFilter = null ) {
    if ( empty( $purposeFilter ) ) {
      return $this->execute( 'GET', '/files' );
    }
    return $this->execute( 'GET', '/files', [ 'purpose' => $purposeFilter ] );
  }

  public static function get_suffix_for_model( $model ) {
    // Legacy fine-tuned models
    preg_match( "/:([a-zA-Z0-9\-]{1,40})-([0-9]{4})-([0-9]{2})-([0-9]{2})/", $model, $matches );
    if ( count( $matches ) > 0 ) {
      return $matches[1];
    }

    // New fine-tuned models
    preg_match( '/:([^:]+)(?=:[^:]+$)/', $model, $matches );
    if ( count( $matches ) > 0 ) {
      return $matches[1];
    }

    return 'N/A';
  }

  public static function get_model_without_release_date( $model ) {
    if ( empty( $model ) ) {
      return null;
    }
    return preg_replace( '/-\d{4}-\d{2}-\d{2}$/', '', $model );
  }

  // TODO: Remove every list_finetunes / cancel_finetune / delete_finetune / run_finetune method below after 2027-02 (OpenAI ends fine-tune job creation on 2027-01-06). The `finetunes` env keys in init.php and the `finetune` key on every entry in constants/models.php go with them.
  public function list_deleted_finetunes( $envId = null, $legacy = false ) {
    $finetunes = $this->list_finetunes( $legacy );
    $deleted = [];

    foreach ( $finetunes as $finetune ) {
      $name = $finetune['model'];
      $isSucceeded = $finetune['status'] === 'succeeded';
      if ( $isSucceeded ) {
        try {
          $finetune = $this->get_model( $name );
        }
        catch ( Exception $e ) {
          $deleted[] = $name;
        }
      }
    }
    if ( $legacy ) {
      $this->core->update_ai_env( $this->envId, 'legacy_finetunes_deleted', $deleted );
    }
    else {
      $this->core->update_ai_env( $this->envId, 'finetunes_deleted', $deleted );
    }
    return $deleted;
  }

  // TODO: This was used to retrieve the fine-tuned models, but not sure this is how we should
  // retrieve all the models since Summer 2023, let's see! WIP.
  public function list_finetunes( $legacy = false ) {
    if ( $legacy ) {
      $res = $this->execute( 'GET', '/fine-tunes' );
    }
    else {
      $res = $this->execute( 'GET', '/fine_tuning/jobs' );
    }
    $finetunes = $res['data'];

    // Add suffix
    $finetunes = array_map( function ( $finetune ) {
      if ( isset( $finetune['user_provided_suffix'] ) ) {
        $finetune['suffix'] = $finetune['user_provided_suffix'];
      }
      else {
        $finetune['suffix'] = self::get_suffix_for_model( $finetune['fine_tuned_model'] );
      }
      $finetune['createdOn'] = date( 'Y-m-d H:i:s', $finetune['created_at'] ) . ' UTC';
      if ( isset( $finetune['estimated_finish'] ) ) {
        $finetune['estimatedOn'] = date( 'Y-m-d H:i:s', $finetune['estimated_finish'] ) . ' UTC';
      }
      else {
        $finetune['estimatedOn'] = null;
      }
      //$finetune['updatedOn'] = date( 'Y-m-d H:i:s', $finetune['updated_at'] );
      $finetune['base_model'] = $finetune['model'];
      $finetune['model'] = $finetune['fine_tuned_model'];
      unset( $finetune['object'] );
      unset( $finetune['hyperparams'] );
      unset( $finetune['result_files'] );
      unset( $finetune['training_files'] );
      unset( $finetune['validation_files'] );
      unset( $finetune['created_at'] );
      unset( $finetune['updated_at'] );
      unset( $finetune['fine_tuned_model'] );
      return $finetune;
    }, $finetunes );

    usort( $finetunes, function ( $a, $b ) {
      return strtotime( $b['createdOn'] ) - strtotime( $a['createdOn'] );
    } );

    if ( $legacy ) {
      $this->core->update_ai_env( $this->envId, 'legacy_finetunes', $finetunes );
    }
    else {
      $this->core->update_ai_env( $this->envId, 'finetunes', $finetunes );
    }

    return $finetunes;
  }

  public function moderate( $input ) {
    $result = $this->execute( 'POST', '/moderations', [
      'input' => $input
    ] );
    return $result;
  }

  public function upload_file( $filename, $data, $purpose = 'fine-tune' ) {
    global $wp_filter;

    // Build multipart form data
    $boundary = wp_generate_password( 24, false );
    $body = '';
    $body .= "--$boundary\r\n";
    $body .= "Content-Disposition: form-data; name=\"purpose\"\r\n\r\n";
    $body .= $purpose . "\r\n";
    $body .= "--$boundary\r\n";
    $body .= "Content-Disposition: form-data; name=\"file\"; filename=\"{$filename}\"\r\n";
    $body .= "Content-Type: application/octet-stream\r\n\r\n";
    $body .= $data . "\r\n";
    $body .= "--$boundary--\r\n";

    // Temporarily remove ALL http_api_curl hooks to prevent streaming hook interference
    // Save current hooks
    $saved_hooks = null;
    if ( isset( $wp_filter['http_api_curl'] ) ) {
      $saved_hooks = $wp_filter['http_api_curl'];
      unset( $wp_filter['http_api_curl'] );
    }

    // Upload using WordPress HTTP API
    $url = 'https://api.openai.com/v1/files';
    $response = wp_remote_post( $url, [
      'headers' => [
        'Authorization' => 'Bearer ' . $this->apiKey,
        'Content-Type' => 'multipart/form-data; boundary=' . $boundary
      ],
      'body' => $body,
      'timeout' => 60
    ] );

    // Restore hooks
    if ( $saved_hooks !== null ) {
      $wp_filter['http_api_curl'] = $saved_hooks;
    }

    if ( is_wp_error( $response ) ) {
      throw new Exception( 'File upload failed: ' . $response->get_error_message() );
    }

    $response_body = wp_remote_retrieve_body( $response );
    return json_decode( $response_body, true );
  }

  public function create_vector_store( $name = null, $expiry = null, $metadata = null ) {
    $body = [
      'name' => !empty( $name ) ? $name : 'default',
      // Ensure metadata is an object (stdClass) for JSON encoding, not an array
      'metadata' => !empty( $metadata ) ? $metadata : new stdClass()
    ];
    if ( $expiry !== 'never' ) {
      if ( is_string( $expiry ) ) {
        error_log( 'AI Engine: Expiry is a string, setting it to 7 days.' );
        $expiry = 7;
      }
      $expiryInDays = $expiry ? max( 1, ceil( (int) $expiry / 86400 ) ) : 7;
      if ( $expiry && is_numeric( $expiry ) ) {
        $body['expires_after'] = [
          'anchor' => 'last_active_at',
          'days' => $expiryInDays
        ];
      }
    }
    $result = $this->execute( 'POST', '/vector_stores', $body, null, true, [ 'OpenAI-Beta' => 'assistants=v2' ] );
    return $result['id'];
  }

  public function get_vector_store( $vectorStoreId ) {
    return $this->execute( 'GET', '/vector_stores/' . $vectorStoreId, null, null, true, [ 'OpenAI-Beta' => 'assistants=v2' ] );
  }

  public function add_vector_store_file( $vectorStoreId, $fileId ) {
    $result = $this->execute( 'POST', '/vector_stores/' . $vectorStoreId . '/files', [
      'file_id' => $fileId
    ], null, true, [ 'OpenAI-Beta' => 'assistants=v2' ] );
    return $result['id'];

  }

  public function delete_file( $fileId ) {
    return $this->execute( 'DELETE', '/files/' . $fileId );
  }

  public function get_model( $modelId ) {
    return $this->execute( 'GET', '/models/' . $modelId );
  }

  public function cancel_finetune( $fineTuneId ) {
    return $this->execute( 'POST', '/fine-tunes/' . $fineTuneId . '/cancel' );
  }

  public function delete_finetune( $modelId ) {
    return $this->execute( 'DELETE', '/models/' . $modelId );
  }

  public function download_file( $fileId, $newFile = null ) {
    $fileInfo = $this->execute( 'GET', '/files/' . $fileId, null, null, false );
    $fileInfo = json_decode( (string) $fileInfo, true );
    if ( empty( $fileInfo ) ) {
      throw new Exception( 'File (' . ( $fileId ?? 'N/A' ) . ') not found.' );
    }
    $filename = $fileInfo['filename'];
    $extension = pathinfo( $filename, PATHINFO_EXTENSION );
    if ( empty( $newFile ) ) {
      include_once( ABSPATH . 'wp-admin/includes/file.php' );
      $tempFile = wp_tempnam( $filename );
      if ( !$tempFile ) {
        $tempFile = tempnam( sys_get_temp_dir(), 'download_' );
      }
      if ( pathinfo( $tempFile, PATHINFO_EXTENSION ) != $extension ) {
        $newFile = $tempFile . '.' . $extension;
      }
      else {
        $newFile = $tempFile;
      }
    }
    $data = $this->execute( 'GET', '/files/' . $fileId . '/content', null, null, false );
    file_put_contents( $newFile, $data );
    return $newFile;
  }

  public function run_finetune( $fileId, $model, $suffix, $hyperparams = [], $legacy = false ) {
    $n_epochs = isset( $hyperparams['nEpochs'] ) ? (int) $hyperparams['nEpochs'] : null;
    $batch_size = isset( $hyperparams['batchSize'] ) ? (int) $hyperparams['batchSize'] : null;
    $learning_rate_multiplier = isset( $hyperparams['learningRateMultiplier'] ) ?
        (float) $hyperparams['learningRateMultiplier'] : null;
    $prompt_loss_weight = isset( $hyperparams['promptLossWeight'] ) ?
        (float) $hyperparams['promptLossWeight'] : null;
    $arguments = [
      'training_file' => $fileId,
      'model' => $model,
      'suffix' => $suffix
    ];
    if ( $legacy ) {
      $result = $this->execute( 'POST', '/fine-tunes', $arguments );
    }
    else {
      if ( $n_epochs ) {
        $arguments['hyperparams'] = [];
        $arguments['hyperparams']['n_epochs'] = $n_epochs;
      }
      if ( $batch_size ) {
        if ( empty( $arguments['hyperparams'] ) ) {
          $arguments['hyperparams'] = [];
        }
        $arguments['hyperparams']['batch_size'] = $batch_size;
      }
      if ( $learning_rate_multiplier ) {
        if ( empty( $arguments['hyperparams'] ) ) {
          $arguments['hyperparams'] = [];
        }
        $arguments['hyperparams']['learning_rate_multiplier'] = $learning_rate_multiplier;
      }
      if ( $prompt_loss_weight ) {
        if ( empty( $arguments['hyperparams'] ) ) {
          $arguments['hyperparams'] = [];
        }
        $arguments['hyperparams']['prompt_loss_weight'] = $prompt_loss_weight;
      }
      if ( $model === 'turbo' ) {
        $arguments['model'] = 'gpt-3.5-turbo';
      }
      $result = $this->execute( 'POST', '/fine_tuning/jobs', $arguments );
    }
    return $result;
  }

  /**
  * Build the body of a form request.
  * If the field name is 'file', then the field value is the filename of the file to upload.
  * The file contents are taken from the 'data' field.
  *
  * @param array $fields
  * @param string $boundary
  * @return string
  */
  public function build_form_body( $fields, $boundary ) {
    $body = '';
    foreach ( $fields as $name => $value ) {
      if ( in_array( $name, [ 'data', 'mime', 'mask_data', 'mask_mime' ] ) ) {
        continue;
      }
      $body .= "--$boundary\r\n";
      $body .= "Content-Disposition: form-data; name=\"$name\"";
      if ( $name === 'image' || $name === 'file' ) {
        $body .= "; filename=\"{$value}\"\r\n";
        $mime = !empty( $fields['mime'] ) ? $fields['mime'] : 'application/octet-stream';
        $body .= "Content-Type: {$mime}\r\n\r\n";
        $body .= $fields['data'] . "\r\n";
      }
      else if ( $name === 'mask' ) {
        $body .= "; filename=\"{$value}\"\r\n";
        $mime = !empty( $fields['mask_mime'] ) ? $fields['mask_mime'] : 'application/octet-stream';
        $body .= "Content-Type: {$mime}\r\n\r\n";
        $body .= $fields['mask_data'] . "\r\n";
      }
      else {
        // JSON encode arrays and objects, keep scalars as-is
        $encodedValue = is_array( $value ) || is_object( $value ) ? json_encode( $value ) : $value;
        $body .= "\r\n\r\n$encodedValue\r\n";
      }
    }
    $body .= "--$boundary--\r\n";
    return $body;
  }

  /**
  * Run a request to the OpenAI API.
  * Fore more information about the $formFields, refer to the build_form_body method.
  *
  * @param string $method POST, PUT, GET, DELETE...
  * @param string $url The API endpoint
  * @param array $query The query parameters (json)
  * @param array $formFields The form fields (multipart/form-data)
  * @param bool $json Whether to return the response as json or not
  * @return array
  */
  public function execute(
    $method,
    $url,
    $query = null,
    $formFields = null,
    $json = true,
    $extraHeaders = null,
    $streamCallback = null
  ) {
    $isAzure = $this->envType === 'azure';
    $isOpenAI = !$isAzure;

    // Prepare the headers
    $headers = "Content-Type: application/json\r\n";
    if ( $isOpenAI ) {
      $headers .= 'Authorization: Bearer ' . $this->apiKey . "\r\n";
      if ( $this->organizationId ) {
        $headers .= 'OpenAI-Organization: ' . $this->organizationId . "\r\n";
      }
    }
    else if ( $isAzure ) {
      $headers .= 'api-key: ' . $this->apiKey . "\r\n";
    }

    // Prepare the body with json_encode, if it's not a string or null, otherwise we keep it as is.
    if ( !empty( $query ) && !is_string( $query ) ) {
      $body = $this->safe_json_encode( $query, 'query body' );
    }
    else {
      $body = $query;
    }

    // If we have form fields, we need to change the headers and the body.
    if ( !empty( $formFields ) ) {
      $boundary = wp_generate_password( 24, false );
      $headers = [
        'Content-Type' => 'multipart/form-data; boundary=' . $boundary
      ];
      if ( $isOpenAI ) {
        $headers['Authorization'] = 'Bearer ' . $this->apiKey;
        if ( $this->organizationId ) {
          $headers['OpenAI-Organization'] = $this->organizationId;
        }
      }
      else if ( $isAzure ) {
        $headers['api-key'] = $this->apiKey;
      }
      $body = $this->build_form_body( $formFields, $boundary );
    }

    // Maybe we should have headers always as an array... not sure why we have it as a string.
    if ( !empty( $extraHeaders ) ) {
      foreach ( $extraHeaders as $key => $value ) {
        if ( is_array( $headers ) ) {
          $headers[$key] = $value;
        }
        else {
          $headers .= "$key: $value\r\n";
        }
      }
    }

    // Create the URL
    if ( $isOpenAI ) {
      $url = 'https://api.openai.com/v1' . $url;
    }
    else if ( $isAzure ) {
      $url = trailingslashit( $this->env['endpoint'] ) . 'openai' . $url;
      $hasQuery = strpos( $url, '?' ) !== false;
      $url = $url . ( $hasQuery ? '&' : '?' ) . $this->azureApiVersion;
    }

    // If it's a GET, body should be null, and we should append the query to the URL.
    if ( $method === 'GET' ) {
      if ( !empty( $query ) ) {
        $hasQuery = strpos( $url, '?' ) !== false;
        $url = $url . ( $hasQuery ? '&' : '?' ) . http_build_query( $query );
      }
      $body = null;
    }

    $options = [
      'headers' => $headers,
      'method' => $method,
      'timeout' => MWAI_TIMEOUT,
      'body' => $body,
      'sslverify' => MWAI_SSL_VERIFY
    ];

    // Check if queries debug is enabled
    $queries_debug = $this->core->get_option( 'queries_debug_mode' );

    // Log the request if queries debug is enabled
    if ( $queries_debug ) {
      error_log( '[AI Engine Queries] HTTP Request to: ' . $url );

      if ( !empty( $body ) ) {
        error_log( '[AI Engine Queries] Request Body:' );
        error_log( $body );
      }

      if ( !is_null( $streamCallback ) ) {
        error_log( '[AI Engine Queries] (Streaming mode - response will be streamed)' );
      }
    }

    try {
      if ( !is_null( $streamCallback ) ) {
        $options['stream'] = true;
        $options['filename'] = tempnam( sys_get_temp_dir(), 'mwai-stream-' );
        // The stream handler calls the streamCallback every time there is content
        // TODO: For assistants, we should probably have a different stream handler to
        // handle the assistant's specific reply and perform the necessary actions.
        $this->streamCallback = $streamCallback;
        add_action( 'http_api_curl', [ $this, 'stream_handler' ], 10, 3 );
      }
      $res = wp_remote_request( $url, $options );
      if ( is_wp_error( $res ) ) {
        throw new Exception( $res->get_error_message() );
      }

      $res = wp_remote_retrieve_body( $res );

      // Handle empty responses for container LIST API only (not for file content downloads)
      if ( strpos( $url, '/containers/' ) !== false &&
           strpos( $url, '/files' ) !== false &&
           strpos( $url, '/content' ) === false &&  // Don't apply this to content downloads
           empty( $res ) ) {
        // Return empty array for empty container files LIST response
        $data = $json ? [] : '';
        error_log( '[AI Engine] Container LIST API returned empty response, treating as empty array' );
      }
      else {
        $data = $json ? json_decode( $res, true ) : $res;
      }

      // Debug logging for decoded data (skip for content downloads)
      if ( strpos( $url, '/containers/' ) !== false && strpos( $url, '/files' ) !== false && strpos( $url, '/content' ) === false ) {
        error_log( '[AI Engine] After json_decode:' );
        error_log( '[AI Engine] - Data type: ' . gettype( $data ) );
        error_log( '[AI Engine] - Data is null: ' . ( $data === null ? 'YES' : 'NO' ) );
        if ( $data !== null && is_array( $data ) ) {
          error_log( '[AI Engine] - Data keys: ' . implode( ', ', array_keys( $data ) ) );
          error_log( '[AI Engine] - Data count: ' . count( $data ) );
        }
        if ( $json && $data === null && !empty( $res ) ) {
          error_log( '[AI Engine] - JSON decode error: ' . json_last_error_msg() );
        }
      }

      $this->handle_response_errors( $data );

      // Log the response if queries debug is enabled
      if ( $queries_debug && is_null( $streamCallback ) ) {
        error_log( '[AI Engine Queries] Response Body:' );
        error_log( $res );
      }
      return $data;
    }
    catch ( Exception $e ) {
      $service = $this->get_service_name();
      Meow_MWAI_Logging::error( "$service: " . $e->getMessage() );
      throw new Exception( "$service: " . $e->getMessage() );
    }
    finally {
      if ( !is_null( $streamCallback ) ) {
        remove_action( 'http_api_curl', [ $this, 'stream_handler' ] );
      }
      if ( !empty( $options['stream'] ) && file_exists( $options['filename'] ) ) {
        unlink( $options['filename'] );
      }
    }
  }

  public function get_models() {
    $models = apply_filters( 'mwai_openai_models', MWAI_OPENAI_MODELS );
    // TODO: Drop the fine-tune injection loop below after 2027-02 (OpenAI ends fine-tune job creation on 2027-01-06).
    $finetunes = !empty( $this->env['finetunes'] ) ? $this->env['finetunes'] : [];
    foreach ( $finetunes as $finetune ) {
      if ( empty( $finetune['status'] ) || $finetune['status'] !== 'succeeded' ) {
        continue;
      }
      if ( empty( $finetune['base_model'] ) || empty( $finetune['model'] ) || empty( $finetune['suffix'] ) ) {
        continue;
      }
      $baseModel = self::get_model_without_release_date( $finetune['base_model'] );
      if ( !empty( $baseModel ) ) {
        $model = null;
        foreach ( $models as $currentModel ) {
          if ( $currentModel['model'] === $baseModel ) {
            $model = $currentModel;
            break;
          }
        }
        if ( !empty( $model ) ) {
          $model['model'] = $finetune['model'];
          $model['name'] = $finetune['suffix'];
          $models[] = $model;
        }
      }
    }
    return $models;
  }

  public static function get_models_static() {
    return MWAI_OPENAI_MODELS;
  }

  /**
   * Recursively search for container_id in the response data
   */
  protected function search_for_container_id_recursive( $data, $path = '' ) {
    if ( is_array( $data ) || is_object( $data ) ) {
      foreach ( $data as $key => $value ) {
        $currentPath = $path ? $path . '.' . $key : $key;

        // Check if this key is container_id
        if ( $key === 'container_id' ) {
          error_log( '[AI Engine Queries] *** FOUND container_id at path: ' . $currentPath . ' = ' . $value . ' ***' );
        }

        // Recursively search in nested structures
        if ( is_array( $value ) || is_object( $value ) ) {
          $this->search_for_container_id_recursive( $value, $currentPath );
        }
      }
    }
  }

  // TODO: After 2027-02 (OpenAI ends fine-tune job creation on 2027-01-06), drop the $finetune branch from calculate_price() and the finetune-detection block in get_price().
  private function calculate_price( $modelFamily, $inUnits, $outUnits, $resolution = null, $finetune = false, $cachedUnits = 0 ) {
    $modelFamily = self::get_model_without_release_date( $modelFamily );
    $models = $this->get_models();
    foreach ( $models as $currentModel ) {
      if ( $currentModel['model'] === $modelFamily ) {
        if ( $finetune ) {
          if ( isset( $currentModel['finetune']['price'] ) ) {
            $currentModel['price'] = $currentModel['finetune']['price'];
          }
          else if ( isset( $currentModel['finetune']['in'] ) ) {
            $currentModel['price'] = [
              'in' => $currentModel['finetune']['in'],
              'out' => $currentModel['finetune']['out']
            ];
          }
        }
        $inPrice = $currentModel['price'];
        $outPrice = $currentModel['price'];
        $cachedPrice = $currentModel['price'];
        if ( is_array( $currentModel['price'] ) ) {
          $inPrice = $currentModel['price']['in'];
          $outPrice = $currentModel['price']['out'];
          // Cached input is billed at the model's cached rate; without one, at the normal rate.
          $cachedPrice = $currentModel['price']['cached'] ?? $inPrice;
        }
        $cachedUnits = min( max( 0, (int) $cachedUnits ), (int) $inUnits );
        $inTotalPrice = $inPrice * $currentModel['unit'] * ( $inUnits - $cachedUnits )
          + $cachedPrice * $currentModel['unit'] * $cachedUnits;
        $outTotalPrice = $outPrice * $currentModel['unit'] * $outUnits;
        return $inTotalPrice + $outTotalPrice;
      }
    }
    Meow_MWAI_Logging::warn( "(OpenAI) Invalid model ($modelFamily)." );
    return null;
  }

  public function get_price( Meow_MWAI_Query_Base $query, Meow_MWAI_Reply $reply ) {
    $model = $query->model;
    $units = 0;
    $finetune = false;
    if ( is_a( $query, 'Meow_MWAI_Query_Text' ) || is_a( $query, 'Meow_MWAI_Query_Assistant' ) ) {
      if ( preg_match( '/^([a-zA-Z]{0,32}):/', $model, $matches ) ) {
        $finetune = true;
      }
      $inUnits = $reply->get_in_tokens( $query );
      $outUnits = $reply->get_out_tokens();
      return $this->calculate_price( $model, $inUnits, $outUnits, null, $finetune, $reply->get_cached_tokens() );
    }
    else if ( is_a( $query, 'Meow_MWAI_Query_Image' ) || is_a( $query, 'Meow_MWAI_Query_EditImage' ) ) {
      // gpt-image models are billed by input/output tokens like text models.
      // IMPORTANT: Images API uses 'input_tokens'/'output_tokens', not 'prompt_tokens'/'completion_tokens'
      $inUnits = $reply->usage['input_tokens'] ?? $reply->usage['prompt_tokens'] ?? 0;
      $outUnits = $reply->usage['output_tokens'] ?? $reply->usage['completion_tokens'] ?? 0;
      return $this->calculate_price( $model, $inUnits, $outUnits, null, $finetune );
    }
    else if ( is_a( $query, 'Meow_MWAI_Query_Transcribe' ) ) {
      $model = 'whisper';
      $units = $reply->get_units();
      return $this->calculate_price( $model, 0, $units, null, $finetune );
    }
    else if ( is_a( $query, 'Meow_MWAI_Query_Embed' ) ) {
      $units = $reply->get_total_tokens();
      return $this->calculate_price( $model, 0, $units, null, $finetune );
    }
    Meow_MWAI_Logging::warn( "(OpenAI) Cannot calculate price for $model." );
    return null;
  }
}
