<?php

namespace Drupal\Tests\needtome_ai_chat\Unit;

/**
 * Policy double with the CSP module's fallback-aware append behavior.
 */
final class FallbackAwarePolicyDouble {

  /**
   * Policy directives keyed by directive name.
   *
   * @var array<string, array<int, string>>
   */
  public array $directives;

  /**
   * Recorded append calls: directive name and sources.
   *
   * @var array<int, array{0: string, 1: array<int, string>}>
   */
  public array $calls = [];

  /**
   * Constructs the policy double.
   *
   * @param array<string, array<int, string>> $directives
   *   Initial policy directives.
   */
  public function __construct(array $directives = []) {
    $this->directives = $directives;
  }

  /**
   * Checks whether a directive is supported by this test policy.
   */
  public static function isValidDirectiveName(string $directive): bool {
    return in_array($directive, [
      'default-src',
      'script-src',
      'connect-src',
      'img-src',
      'trusted-types',
    ], TRUE);
  }

  /**
   * Appends sources only when a directive or its fallback is enabled.
   */
  public function fallbackAwareAppendIfEnabled(string $directive, array|string $sources): void {
    $sources = is_array($sources) ? $sources : [$sources];
    $this->calls[] = [$directive, $sources];
    if (!isset($this->directives[$directive])) {
      $hasFallback = in_array($directive, ['script-src', 'connect-src', 'img-src'], TRUE);
      if (!$hasFallback || !isset($this->directives['default-src'])) {
        return;
      }
      $this->directives[$directive] = $this->directives['default-src'];
    }
    $this->directives[$directive] = array_merge($this->directives[$directive], $sources);
  }

}
