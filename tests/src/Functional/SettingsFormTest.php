<?php

namespace Drupal\Tests\needtome_ai_chat\Functional;

use Drupal\Tests\BrowserTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests Drupal settings form persistence.
 */
#[Group('needtome_ai_chat')]
#[RunTestsInSeparateProcesses]
class SettingsFormTest extends BrowserTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['needtome_ai_chat'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * Tests that the site URL is loaded and normalized when saved.
   */
  public function testSiteUrlIsSavedAndNormalized(): void {
    $this->config('needtome_ai_chat.settings')
      ->set('site_url', 'https://previous.example/path')
      ->save();

    $this->drupalLogin($this->drupalCreateUser(['administer needtome_ai_chat']));
    $this->drupalGet('/admin/config/services/aiworker-chat/settings');
    $this->assertSession()->fieldValueEquals('site_url', 'https://previous.example/path');

    $this->submitForm(
      ['site_url' => " \thttps://example.com/path/// \t"],
      'Save configuration',
    );

    $this->assertSession()->pageTextContains('The configuration options have been saved.');
    $this->assertSame('https://example.com/path', $this->config('needtome_ai_chat.settings')->get('site_url'));
  }

}
