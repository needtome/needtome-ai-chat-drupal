<?php

namespace Drupal\needtome_ai_chat\Common;

/**
 * Provides the Sleeper shared functionality.
 */
class Sleeper {

  /**
   * Performs the wait operation.
   */
  public function wait(int $seconds): void {
    if ($seconds > 0) {
      sleep($seconds);
    }
  }

}
