<?php

namespace Drupal\needtome_ai_chat\Common;

/**
 * Provides the Pkce shared functionality.
 */
class Pkce {

  /**
   * Performs the verifier operation.
   */
  public function verifier(): string {
    return $this->base64Url(random_bytes(32));
  }

  /**
   * Performs the challenge operation.
   */
  public function challenge(string $verifier): string {
    return $this->base64Url(hash('sha256', $verifier, TRUE));
  }

  /**
   * Performs the state operation.
   */
  public function state(): string {
    return bin2hex(random_bytes(24));
  }

  /**
   * Performs the base64Url operation.
   */
  private function base64Url(string $value): string {
    return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
  }

}
