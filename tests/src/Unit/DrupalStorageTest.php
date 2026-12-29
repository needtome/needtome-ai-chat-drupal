<?php

namespace Drupal\Tests\needtome_ai_chat\Unit;

use Drupal\needtome_ai_chat\DrupalStorage;
use Drupal\Core\KeyValueStore\KeyValueStoreInterface;
use Drupal\Core\Lock\LockBackendInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for the Drupal key-value storage adapter.
 */
#[Group('needtome_ai_chat')]
class DrupalStorageTest extends TestCase {

  /**
   * Tests delegation to Drupal key-value and lock services.
   */
  public function testKeyValueAndLockServicesAreDelegated(): void {
    $keyValue = $this->createMock(KeyValueStoreInterface::class);
    $keyValue->expects(self::once())
      ->method('set')
      ->with('value', ['a' => 1]);
    $keyValue->expects(self::once())
      ->method('get')
      ->with('value')
      ->willReturn(['a' => 1]);
    $keyValue->expects(self::once())->method('delete')->with('value');
    $keyValue->expects(self::once())->method('deleteAll');
    $lock = $this->createMock(LockBackendInterface::class);
    $lock->expects(self::once())
      ->method('acquire')
      ->with('needtome_ai_chat:refresh', 45)
      ->willReturn(TRUE);
    $lock->expects(self::once())
      ->method('release')
      ->with('needtome_ai_chat:refresh');

    $storage = new DrupalStorage($keyValue, $lock);
    $storage->put('value', ['a' => 1]);
    self::assertSame(['a' => 1], $storage->get('value'));
    self::assertTrue($storage->acquire('refresh', 45));
    $storage->release('refresh');
    $storage->forget('value');
    $storage->clear();
  }

}
