<?php

namespace Drupal\needtome_ai_chat\Common;

/**
 * Provides the Uninstaller shared functionality.
 */
class Uninstaller {

  /**
   * Performs the run operation.
   */
  public function run(Host $host, OAuth $oauth): void {
    $oauth->disconnect();
    $host->settingsClear();
  }

}
