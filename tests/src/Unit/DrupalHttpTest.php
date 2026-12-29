<?php

namespace Drupal\Tests\needtome_ai_chat\Unit;

use Drupal\Core\Site\Settings;
use Drupal\needtome_ai_chat\DrupalHttp;
use Drupal\Tests\UnitTestCase;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;

/**
 * Tests timeout selection in the Drupal HTTP adapter.
 *
 * @group needtome_ai_chat
 * @coversDefaultClass \Drupal\needtome_ai_chat\DrupalHttp
 */
final class DrupalHttpTest extends UnitTestCase {

  /**
   * Tests site timeout overrides and operation timeout fallbacks.
   *
   * @param string $option
   *   The timeout option being tested.
   * @param mixed $siteValue
   *   The configured site value, or NULL when it is absent.
   * @param bool $siteValueIsSet
   *   Whether the site value is present.
   * @param int|float $expected
   *   The timeout expected on the actual Guzzle request.
   *
   * @dataProvider timeoutCases
   */
  public function testTimeoutSelection(string $option, $siteValue, bool $siteValueIsSet, $expected): void {
    $history = [];
    $stack = HandlerStack::create(new MockHandler([new Response(200, [], 'ok')]));
    $stack->push(Middleware::history($history));
    $clientOptions = ['handler' => $stack];
    $siteConfig = [];
    if ($siteValueIsSet) {
      $siteConfig[$option] = $siteValue;
      if (is_numeric($siteValue) && is_finite((float) $siteValue) && (float) $siteValue > 0) {
        $clientOptions[$option] = $siteValue;
      }
    }
    $client = new Client($clientOptions);
    $settings = new Settings(['http_client_config' => $siteConfig]);
    $response = (new DrupalHttp($client, $settings))->send('GET', 'https://api.example.test/chat', [
      'timeout' => 17,
      'connect_timeout' => 5,
    ]);

    $this->assertSame(200, $response->status);
    $this->assertCount(1, $history);
    $this->assertEquals($expected, $history[0]['options'][$option]);
  }

  /**
   * Tests that usable CA paths pass through and select a compatible handler.
   *
   * Unsafe values cannot disable TLS.
   */
  public function testSiteCaBundleAndFailClosedFallback(): void {
    $bundle = tempnam(sys_get_temp_dir(), 'drupal-ca-');
    $this->assertNotFalse($bundle);
    try {
      $cases = [
        [[], TRUE, TRUE],
        [['verify' => $bundle], $bundle, TRUE],
        [['verify' => sys_get_temp_dir()], sys_get_temp_dir(), FALSE],
        [['verify' => FALSE], TRUE, TRUE],
        [['verify' => ''], TRUE, TRUE],
        [['verify' => '/missing/ca-bundle.pem'], TRUE, TRUE],
        [['verify' => new \stdClass()], TRUE, TRUE],
      ];
      foreach ($cases as [$siteConfig, $expected, $expectedStream]) {
        $history = [];
        $stack = HandlerStack::create(new MockHandler([new Response(200, [], 'ok')]));
        $stack->push(Middleware::history($history));
        $settings = new Settings(['http_client_config' => $siteConfig]);
        $response = (new DrupalHttp(new Client(['handler' => $stack]), $settings))->send('GET', 'https://api.example.test/chat');

        $this->assertSame(200, $response->status);
        $this->assertSame($expected, $history[0]['options']['verify']);
        $this->assertSame($expectedStream, $history[0]['options']['stream']);
      }
    }
    finally {
      unlink($bundle);
    }
  }

  /**
   * Tests that Drupal's proxy and certificate client defaults remain in effect.
   */
  public function testSiteProxyAndCertificateDefaultsAreNotOverridden(): void {
    $history = [];
    $stack = HandlerStack::create(new MockHandler([new Response(200, [], 'ok')]));
    $stack->push(Middleware::history($history));
    $client = new Client([
      'handler' => $stack,
      'proxy' => ['https' => 'http://proxy.example.test:8080'],
      'cert' => '/site/client-cert.pem',
      'ssl_key' => '/site/client-key.pem',
    ]);
    $response = (new DrupalHttp($client, new Settings([])))->send('GET', 'https://api.example.test/chat');

    $this->assertSame(200, $response->status);
    $this->assertSame(['https' => 'http://proxy.example.test:8080'], $history[0]['options']['proxy']);
    $this->assertSame('/site/client-cert.pem', $history[0]['options']['cert']);
    $this->assertSame('/site/client-key.pem', $history[0]['options']['ssl_key']);
    $this->assertFalse($history[0]['options']['allow_redirects']);
    $this->assertFalse($history[0]['options']['http_errors']);
    $this->assertTrue($history[0]['options']['stream']);
  }

  /**
   * Provides site and operation timeout combinations.
   *
   * @return array
   *   Timeout cases for both supported request options.
   */
  public static function timeoutCases(): array {
    $cases = [];
    foreach (['timeout' => 17, 'connect_timeout' => 5] as $option => $operationTimeout) {
      $cases["$option uses operation timeout when site value is absent"] = [$option, NULL, FALSE, $operationTimeout];
      foreach ([0, -2, 'not-a-number'] as $invalid) {
        $cases["$option uses operation timeout for invalid site value " . (string) $invalid] = [
          $option,
          $invalid,
          TRUE,
          $operationTimeout,
        ];
      }
      $cases["$option uses positive site value"] = [$option, 3.5, TRUE, 3.5];
    }
    return $cases;
  }

}
