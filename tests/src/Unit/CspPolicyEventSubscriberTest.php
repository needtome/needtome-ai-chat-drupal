<?php

namespace Drupal\Tests\needtome_ai_chat\Unit;

use Drupal\needtome_ai_chat\Hook\NeedToMeAiChatHooks;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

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
