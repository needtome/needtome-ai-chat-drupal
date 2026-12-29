<?php

/**
 * @file
 * Provides generated Drupal shared code.
 */

/**
 * Registers the shared Common class loader.
 *
 * @file
 */
namespace Drupal\needtome_ai_chat\Common;

// phpcs:disable PSR1.Files.SideEffects
if (empty($GLOBALS['needtome_ai_chat_common_autoloader'])) {
  $GLOBALS['needtome_ai_chat_common_autoloader'] = TRUE;
  spl_autoload_register(function ($class) {
      $prefix = __NAMESPACE__ . '\\';
    if (strpos($class, $prefix) !== 0) {
      return;
    }
      $relative = substr($class, strlen($prefix));
      $file = __DIR__ . '/' . str_replace('\\', '/', $relative) . '.php';
    if (is_file($file)) {
      require_once $file;
    }
  }, TRUE, TRUE);
}
// phpcs:enable PSR1.Files.SideEffects
