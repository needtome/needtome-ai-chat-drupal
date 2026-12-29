<?php

namespace Drupal\needtome_ai_chat\Common;

/**
 * Provides the AdminRequest shared functionality.
 */
class AdminRequest {
  /**
   * Stores the route value.
   *
   * @var mixed
   */
  public $route;
  /**
   * Stores the method value.
   *
   * @var mixed
   */
  public $method;
  /**
   * Stores the json value.
   *
   * @var mixed
   */
  public $json;
  /**
   * Stores the rawLength value.
   *
   * @var mixed
   */
  public $rawLength;
  /**
   * Stores the file value.
   *
   * @var mixed
   */
  public $file;
  /**
   * Stores the query value.
   *
   * @var mixed
   */
  public $query;
  /**
   * Stores the csrfValid value.
   *
   * @var mixed
   */
  public $csrfValid;
  /**
   * Stores the allowed value.
   *
   * @var mixed
   */
  public $allowed;

  /**
   * Constructs the AdminRequest instance.
   */
  public function __construct(string $route, string $method = 'GET', ?array $json = NULL, int $rawLength = 0, ?array $file = NULL, array $query = [], bool $csrfValid = FALSE, bool $allowed = FALSE) {
    $this->route = $route;
    $this->method = strtoupper($method);
    $this->json = $json;
    $this->rawLength = $rawLength;
    $this->file = $file;
    $this->query = $query;
    $this->csrfValid = $csrfValid;
    $this->allowed = $allowed;
  }

}
