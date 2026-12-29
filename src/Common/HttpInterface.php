<?php

namespace Drupal\needtome_ai_chat\Common;

/**
 * Provides the Http shared functionality.
 */
interface HttpInterface {

  /**
   * Performs the send operation.
   */
  public function send(string $method, string $url, array $options = []): HttpResponse;

}
