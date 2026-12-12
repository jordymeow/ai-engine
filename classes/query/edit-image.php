<?php

class Meow_MWAI_Query_EditImage extends Meow_MWAI_Query_Image {
  public ?Meow_MWAI_Query_DroppedFile $mask = null;
  public ?int $mediaId = null;
  // What to do with the image: 'edit' (from the instruction, the default), 'upscale' (enlarge it
  // to the imageSize, nothing else changes) or 'select' (return a black and white mask of the
  // object at $point). Upscale and select: models tagged image-upscale / image-select.
  public string $task = 'edit';
  // Where the user clicked, from 0 to 1 across and down the image (task 'select').
  public ?array $point = null;

  public function set_task( string $task ): void {
    $this->task = in_array( $task, [ 'upscale', 'select' ], true ) ? $task : 'edit';
  }

  public function set_point( float $x, float $y ): void {
    $this->point = [ max( 0, min( 1, $x ) ), max( 0, min( 1, $y ) ) ];
  }

  public function set_mask( Meow_MWAI_Query_DroppedFile $mask ): void {
    $this->mask = $mask;
  }

  public function set_media_id( int $mediaId ) {
    $this->mediaId = $mediaId;
  }

  #[\ReturnTypeWillChange]
  public function jsonSerialize(): array {
    $json = parent::jsonSerialize();
    if ( !empty( $this->mediaId ) ) {
      $json['mediaId'] = $this->mediaId;
    }
    return $json;
  }

  public function inject_params( array $params ): void {
    parent::inject_params( $params );
    $params = $this->convert_keys( $params );
    if ( !empty( $params['task'] ) && is_string( $params['task'] ) ) {
      $this->set_task( $params['task'] );
    }
    // "0.51,0.78" (a form field) or [ 0.51, 0.78 ].
    $point = $params['point'] ?? null;
    if ( is_string( $point ) ) {
      $point = explode( ',', $point );
    }
    if ( is_array( $point ) && count( $point ) === 2 && is_numeric( $point[0] ) && is_numeric( $point[1] ) ) {
      $this->set_point( (float) $point[0], (float) $point[1] );
    }
    // Check both camelCase and snake_case
    $mediaId = $params['mediaId'] ?? $params['media_id'] ?? null;
    if ( !empty( $mediaId ) ) {
      $this->set_media_id( intval( $mediaId ) );
      // The id comes from the client, and this is the line that turns it into a file on disk and
      // hands the contents to the AI provider. Resolving it through the helper keeps the read
      // inside what the current user is allowed to see, so a private file or one attached to an
      // unpublished post cannot be pulled out by guessing an id. The REST route checks the same
      // thing before building this query; doing it here as well covers every other way in.
      try {
        $path = Meow_MWAI_Core::get_readable_attachment_path( $this->mediaId, true );
        $this->add_file( Meow_MWAI_Query_DroppedFile::from_path( $path, 'analysis' ) );
      }
      catch ( Exception $e ) {
        error_log( 'EditImage: mediaId ' . $this->mediaId . ' was not used: ' . $e->getMessage() );
      }
    }
  }
}
