<?php

namespace Drupal\needtome_ai_chat\Common;

/**
 * Provides the RateLimiter shared functionality.
 */
class RateLimiter {
  /**
   * Stores the host value.
   *
   * @var mixed
   */
  private $host;

  /**
   * Constructs the RateLimiter instance.
   */
  public function __construct(Host $host) {
    $this->host = $host;
  }

  /**
   * Performs the hit operation.
   */
  public function hit(string $bucket, int $max, int $window = 60): bool {
    $key = 'rate:' . sha1($this->host->userKey() . '|' . $bucket);
    $now = time();
    $state = $this->host->cacheGet($key);
    if (!is_array($state) || !isset($state['expires']) || (int) $state['expires'] <= $now) {
      $state = ['count' => 0, 'expires' => $now + max(1, $window)];
    }
    if ((int) $state['count'] >= $max) {
      return FALSE;
    }
    $state['count'] = (int) $state['count'] + 1;
    $this->host->cacheSet($key, $state, max(1, (int) $state['expires'] - $now));
    return TRUE;
  }

}
