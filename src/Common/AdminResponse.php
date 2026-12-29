<?php

namespace Drupal\needtome_ai_chat\Common;

/**
 * Provides the AdminResponse shared functionality.
 */
class AdminResponse {
  /**
   * Stores the status value.
   *
   * @var mixed
   */
  public $status;
  /**
   * Stores the json value.
   *
   * @var mixed
   */
  public $json;
  /**
   * Stores the redirect value.
   *
   * @var mixed
   */
  public $redirect;

  /**
   * Constructs the AdminResponse instance.
   */
  public function __construct(int $status = 200, ?array $json = NULL, ?string $redirect = NULL) {
    $this->status = $status;
    $this->json = $json;
    $this->redirect = $redirect;
  }

  /**
   * Performs the headers operation.
   */
  public function headers(): array {
    return [
      'Content-Type' => 'application/json; charset=utf-8',
      'Cache-Control' => 'no-store',
      'X-Content-Type-Options' => 'nosniff',
    ];
  }

}
