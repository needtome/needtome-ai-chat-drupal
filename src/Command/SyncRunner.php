<?php

namespace Drupal\needtome_ai_chat\Command;

use Drupal\needtome_ai_chat\Common\SyncEngine;
use Drupal\needtome_ai_chat\DrupalHost;

/**
 * Runs a content synchronization for either supported command-line interface.
 */
final class SyncRunner {

  public function __construct(
    private readonly DrupalHost $host,
    private readonly SyncEngine $syncEngine,
  ) {}

  /**
   * Runs the synchronization and returns its structured result.
   *
   * @return array<string, mixed>
   *   Synchronization result.
   */
  public function run(bool $dryRun, bool $force, bool $pages, bool $products): array {
    $this->host->siteHome();
    $pages = $pages || !$products;

    return $this->syncEngine->run($pages, $products, $dryRun, $force, 'daily');
  }

}
