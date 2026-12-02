<?php

namespace Drupal\Tests\needtome_ai_chat\Unit;

use Drupal\needtome_ai_chat\DrupalHost;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for language-specific Commerce variation markers.
 */
#[Group('needtome_ai_chat')]
class CommerceVariationMarkerTest extends TestCase {

  /**
   * Tests that a translated variation change only changes its language marker.
   */
  public function testTranslatedVariationMarkerOnlyChangesForItsLanguage(): void {
    $markers = [
      9 => [
        'default_langcode' => 'en',
        'rows' => [
          'en' => [
            'variation_id' => 9,
            'langcode' => 'en',
            'changed' => 10,
            'price_number' => '12.00',
          ],
          'fr' => [
            'variation_id' => 9,
            'langcode' => 'fr',
            'changed' => 11,
            'price_number' => '13.00',
          ],
        ],
      ],
    ];
    $english = DrupalHost::productVariationMarkersForLanguage([9], $markers, 'en');
    $french = DrupalHost::productVariationMarkersForLanguage([9], $markers, 'fr');
    $updatedMarkers = $markers;
    $updatedMarkers[9]['rows']['fr']['changed'] = 12;
    $updatedFrench = DrupalHost::productVariationMarkersForLanguage([9], $updatedMarkers, 'fr');
    $updatedEnglish = DrupalHost::productVariationMarkersForLanguage([9], $updatedMarkers, 'en');

    self::assertSame($english, $updatedEnglish);
    self::assertNotSame($french, $updatedFrench);
    self::assertSame(
      DrupalHost::productMarker(['variations' => $english]),
      DrupalHost::productMarker(['variations' => $updatedEnglish]),
    );
    self::assertNotSame(
      DrupalHost::productMarker(['variations' => $french]),
      DrupalHost::productMarker(['variations' => $updatedFrench]),
    );
  }

  /**
   * Tests default-language fallback and missing variation marker rows.
   */
  public function testVariationMarkerFallsBackToDefaultLanguage(): void {
    $defaultRow = [
      'variation_id' => 12,
      'langcode' => 'en',
      'changed' => 2,
      'price_number' => '4.00',
    ];
    $markers = [
      12 => [
        'default_langcode' => 'en',
        'rows' => ['en' => $defaultRow],
      ],
    ];

    $frenchFallback = DrupalHost::productVariationMarkersForLanguage([12], $markers, 'fr');
    self::assertSame([$defaultRow], $frenchFallback);
    self::assertSame(
      [['variation_id' => 99, 'missing' => TRUE]],
      DrupalHost::productVariationMarkersForLanguage([99], [], 'fr'),
    );
  }

}
