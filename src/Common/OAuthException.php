<?php

namespace Drupal\needtome_ai_chat\Common;

/**
 * Provides the OAuthException shared functionality.
 */
class OAuthException extends \RuntimeException {
  /**
   * Stores the status value.
   *
   * @var mixed
   */
  public $status;

  /**
   * Constructs the OAuthException instance.
   */
  public function __construct(string $message, int $status = 502, ?\Throwable $previous = NULL) {
    $this->status = $status;
    parent::__construct($message, 0, $previous);
  }

}
