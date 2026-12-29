<?php

/**
 * @file
 * Provides generated Drupal shared code.
 */

namespace Drupal\needtome_ai_chat\Common;

/**
 * Provides the backwards-compatible HTTP contract alias.
 */
if (!interface_exists(HttpInterface::class)) {
  require_once __DIR__ . '/HttpInterface.php';
}

class_alias(HttpInterface::class, __NAMESPACE__ . '\\Http');
