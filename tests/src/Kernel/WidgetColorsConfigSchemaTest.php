<?php

namespace Drupal\Tests\needtome_ai_chat\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\SchemaCheckTestTrait;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the widget color configuration schema.
 *
 * @group needtome_ai_chat
 */
#[RunTestsInSeparateProcesses]
final class WidgetColorsConfigSchemaTest extends KernelTestBase {

  use SchemaCheckTestTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'needtome_ai_chat'];

  /**
   * Tests named, additional, and empty colors in both config scopes.
   */
  public function testWidgetColorsConfigSchema(): void {
    $this->installConfig(['needtome_ai_chat']);
    $settingsName = 'needtome_ai_chat.settings';
    $chatName = 'needtome_ai_chat.chat.c0123456789abcdef';
    $colors = [
      'header_bg' => '#112233',
      'accent_text' => 'auto',
      'custom_name' => '#aabbcc',
    ];

    $this->config($settingsName)->set('widget_options.colors', $colors)->save();
    $this->config($chatName)->set('widget_options.colors', $colors)->save();
    $this->config('needtome_ai_chat.chat.c1111111111111111')->set('widget_options.colors', [])->save();

    $typedConfig = $this->container->get('config.typed');
    foreach ([$settingsName, $chatName, 'needtome_ai_chat.chat.c1111111111111111'] as $configName) {
      $config = $this->config($configName);
      $this->assertConfigSchema($typedConfig, $configName, $config->get());
    }
  }

}
