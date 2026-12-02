<?php

namespace Drupal\Tests\needtome_ai_chat\Unit;

use Drupal\needtome_ai_chat\Hook\NeedToMeAiChatHooks;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Policy double with the CSP module's fallback-aware append behavior.
 */
final class FallbackAwarePolicyDouble {

  /** @var array<string, array<int, string>> */
  public array $directives;

  /** @var array<int, array{0: string, 1: array<int, string>}> */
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

/**
 * Unit tests for fallback-aware CSP additions.
 */
#[Group('needtome_ai_chat')]
class CspPolicyEventSubscriberTest extends TestCase {

  /**
   * Tests that inherited rules are copied before widget sources are appended.
   */
  public function testWidgetSourcesPreserveDefaultPolicyForImageDirective(): void {
    $defaultSources = ["'self'", 'data:'];
    $base = 'https://chat.example.test/app/';
    $origin = 'https://chat.example.test';
    $policy = new FallbackAwarePolicyDouble([
      'default-src' => $defaultSources,
      'trusted-types' => ['existing-policy'],
    ]);

    NeedToMeAiChatHooks::appendCspSourcesToPolicy($policy, [
      'script-src' => [$base],
      'connect-src' => [$base],
      'img-src' => [$origin, 'blob:'],
      'trusted-types' => ['aiworker-chat'],
    ]);

    self::assertSame($defaultSources, $policy->directives['default-src']);
    self::assertSame(array_merge($defaultSources, [$base]), $policy->directives['script-src']);
    self::assertSame(array_merge($defaultSources, [$base]), $policy->directives['connect-src']);
    self::assertSame(
      array_merge($defaultSources, [$origin, 'blob:']),
      $policy->directives['img-src'],
    );
    self::assertSame(['existing-policy', 'aiworker-chat'], $policy->directives['trusted-types']);
    self::assertCount(4, $policy->calls);
  }

  /**
   * Tests that a disabled directive without an enabled fallback stays disabled.
   */
  public function testWidgetSourcesDoNotEnablePolicyDirectives(): void {
    $policy = new FallbackAwarePolicyDouble();

    NeedToMeAiChatHooks::appendCspSourcesToPolicy($policy, [
      'img-src' => ['https://chat.example.test', 'blob:'],
    ]);

    self::assertSame([], $policy->directives);
  }

}
