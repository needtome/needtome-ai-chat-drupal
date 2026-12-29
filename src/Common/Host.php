<?php

/**
 * @file
 * Provides generated Drupal shared code.
 */

namespace Drupal\needtome_ai_chat\Common;

/**
 * Provides the backwards-compatible host contract alias.
 */
if (!interface_exists(HostInterface::class)) {
  require_once __DIR__ . '/HostInterface.php';
}

class_alias(HostInterface::class, __NAMESPACE__ . '\\Host');
