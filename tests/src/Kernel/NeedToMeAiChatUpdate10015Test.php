<?php

namespace Drupal\Tests\needtome_ai_chat\Kernel;

use Drupal\Core\KeyValueStore\KeyValueStoreInterface;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests migration of legacy chat settings into Drupal configuration.
 *
 * @group needtome_ai_chat
 */
#[RunTestsInSeparateProcesses]
final class NeedToMeAiChatUpdate10015Test extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'needtome_ai_chat'];

  /**
   * Tests migration when the module's factory config is installed.
   */
  public function testMigrationWithFactoryConfig(): void {
    $this->installConfig(['needtome_ai_chat']);
    $this->config('needtome_ai_chat.settings')
      ->set('widget_options', ['color' => '#abcdef'])
      ->save();
    $store = $this->legacyStore();
    $global = [
      'chat_registry' => ['chat1', 'c0123456789abcdef'],
      'chat_id' => 17,
      'chat_name' => 'Support',
      'remote_greet_popup' => TRUE,
      'widget_options' => ['color' => '#112233'],
      'sync_options' => ['pages' => ['enabled' => TRUE]],
    ];
    foreach ($global as $key => $value) {
      $store->set($key, $value);
    }
    $chat = 'c0123456789abcdef';
    $scoped = [
      "chat:$chat:chat_id" => 42,
      "chat:$chat:chat_name" => 'Chat 42',
      "chat:$chat:remote_greet_popup" => FALSE,
      "chat:$chat:widget_options" => ['theme' => 'panel'],
      "chat:$chat:sync_options" => ['products' => ['enabled' => TRUE]],
      "chat:$chat:widget_key" => 'wk_abcdefghijklmnopqrstuvwx',
      "chat:$chat:oauth_tokens" => ['access_token' => 'private-chat-access'],
    ];
    foreach ($scoped as $key => $value) {
      $store->set($key, $value);
    }
    $store->set('widget_key', 'wk_123456789012345678901234');
    $store->set('oauth_tokens', ['access_token' => 'private-access']);

    $this->runMigration();
    $globalConfig = $this->config('needtome_ai_chat.settings');
    foreach ($global as $key => $value) {
      $this->assertSame($value, $globalConfig->get($key));
      $this->assertFalse($store->has($key));
    }
    $this->assertSame(['chat1', 'c0123456789abcdef'], $globalConfig->get('chat_registry'));
    $chatConfig = $this->config("needtome_ai_chat.chat.$chat");
    foreach (['chat_id', 'chat_name', 'remote_greet_popup', 'widget_options', 'sync_options'] as $key) {
      $this->assertSame($scoped["chat:$chat:$key"], $chatConfig->get($key));
      $this->assertFalse($store->has("chat:$chat:$key"));
    }
    foreach (['widget_key', 'oauth_tokens', "chat:$chat:widget_key", "chat:$chat:oauth_tokens"] as $secretKey) {
      $this->assertTrue($store->has($secretKey));
    }
    $this->assertNull($globalConfig->get('widget_key'));
    $this->assertNull($globalConfig->get('oauth_tokens'));
    $this->assertNull($chatConfig->get('widget_key'));
    $this->assertNull($chatConfig->get('oauth_tokens'));

    $beforeGlobal = $globalConfig->getRawData();
    $beforeChat = $chatConfig->getRawData();
    $this->runMigration();
    $this->assertSame($beforeGlobal, $globalConfig->getRawData());
    $this->assertSame($beforeChat, $chatConfig->getRawData());
  }

  /**
   * Tests migration from 1.0.13 without module factory configuration.
   */
  public function testMigrationWithoutFactoryConfig(): void {
    $store = $this->legacyStore();
    $store->set('chat_registry', ['c0123456789abcdef']);
    $store->set('chat_name', 'Legacy support');
    $store->set('widget_options', ['color' => '#123456']);

    $this->runMigration();

    $config = $this->config('needtome_ai_chat.settings');
    $this->assertSame(['c0123456789abcdef'], $config->get('chat_registry'));
    $this->assertSame('Legacy support', $config->get('chat_name'));
    $this->assertSame(['color' => '#123456'], $config->get('widget_options'));
    $this->assertFalse($store->has('chat_registry'));
    $this->assertFalse($store->has('chat_name'));
    $this->assertFalse($store->has('widget_options'));
  }

  /**
   * Tests that a chat added before the update remains registered.
   */
  public function testMigrationKeepsChatAddedBeforeUpdate(): void {
    $this->installConfig(['needtome_ai_chat']);
    $this->config('needtome_ai_chat.settings')
      ->set('chat_registry', ['chat1', 'c1111111111111111'])
      ->save();
    $this->config('needtome_ai_chat.chat.c1111111111111111')
      ->set('chat_name', 'Added before update')
      ->save();
    $store = $this->legacyStore();
    $store->set('chat_registry', ['c0123456789abcdef', 'c0123456789abcdef']);
    $store->set('chat:c0123456789abcdef:chat_name', 'Legacy chat');

    $this->runMigration();

    $this->assertSame(
      ['c0123456789abcdef', 'chat1', 'c1111111111111111'],
      $this->config('needtome_ai_chat.settings')->get('chat_registry'),
    );
    $this->assertSame('Added before update', $this->config('needtome_ai_chat.chat.c1111111111111111')->get('chat_name'));
    $this->assertSame('Legacy chat', $this->config('needtome_ai_chat.chat.c0123456789abcdef')->get('chat_name'));
    $this->assertFalse($store->has('chat_registry'));
    $this->assertFalse($store->has('chat:c0123456789abcdef:chat_name'));
  }

  /**
   * Gets the legacy settings collection.
   */
  private function legacyStore(): KeyValueStoreInterface {
    return $this->container->get('keyvalue')->get('needtome_ai_chat');
  }

  /**
   * Runs the module update hook.
   */
  private function runMigration(): void {
    $this->container->get('module_handler')->loadInclude('needtome_ai_chat', 'install');
    needtome_ai_chat_update_10015();
  }

}
