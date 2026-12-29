<?php

namespace Drupal\needtome_ai_chat\Common;

/**
 * Provides the HttpResponse shared functionality.
 */
class HttpResponse {
  /**
   * Stores the status value.
   *
   * @var mixed
   */
  public $status;
  /**
   * Stores the body value.
   *
   * @var mixed
   */
  public $body;
  /**
   * Stores the headers value.
   *
   * @var mixed
   */
  public $headers;

  /**
   * Constructs the HttpResponse instance.
   */
  public function __construct(int $status, string $body = '', array $headers = []) {
    $this->status = $status;
    $this->body = $body;
    $clean = [];
    foreach ($headers as $key => $value) {
      $clean[strtolower((string) $key)] = is_array($value) ? implode(', ', $value) : (string) $value;
    }
    $this->headers = $clean;
  }

  /**
   * Performs the json operation.
   */
  public function json(): ?array {
    $value = json_decode($this->body, TRUE);
    return is_array($value) ? $value : NULL;
  }

  /**
   * Performs the retryAfter operation.
   */
  public function retryAfter(): int {
    $value = isset($this->headers['retry-after']) ? trim((string) $this->headers['retry-after']) : '';
    if ($value !== '' && is_numeric($value)) {
      return max(0, (int) $value);
    }
    if ($value !== '') {
      $timestamp = strtotime($value);
      if ($timestamp !== FALSE) {
        return max(0, $timestamp - time());
      }
    }
    $json = $this->json();
    return is_array($json) && isset($json['retry_after']) ? max(0, (int) $json['retry_after']) : 0;
  }

}
