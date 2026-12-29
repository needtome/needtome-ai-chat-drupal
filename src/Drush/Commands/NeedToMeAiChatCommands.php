<?php

namespace Drupal\needtome_ai_chat\Drush\Commands;

use Drupal\needtome_ai_chat\Command\SyncRunner;
use Drupal\needtome_ai_chat\Common\SyncEngine;
use Drupal\needtome_ai_chat\DrupalHost;
use Drush\Attributes as CLI;
use Drush\Commands\DrushCommands;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Drush 13 command adapter for content synchronization.
 */
final class NeedToMeAiChatCommands extends DrushCommands {

  /**
   * Executes the shared synchronization flow.
   *
   * @var \Drupal\needtome_ai_chat\Command\SyncRunner
   */
  private readonly SyncRunner $syncRunner;

  public function __construct(DrupalHost $host, SyncEngine $syncEngine) {
    parent::__construct();
    $this->syncRunner = new SyncRunner($host, $syncEngine);
  }

  /**
   * Creates this command with the module's shared synchronization runner.
   */
  public static function create(ContainerInterface $container): static {
    return new static($container->get('needtome_ai_chat.host'), $container->get('needtome_ai_chat.sync_engine'));
  }

  /**
   * Synchronizes Drupal pages and optional Commerce products.
   */
  #[CLI\Command(name: 'needtome_ai_chat:sync')]
  #[CLI\Help(description: 'Sync this Drupal site\'s public pages and optional Commerce products to AI Worker.')]
  #[CLI\Option(name: 'dry-run', description: 'Show the export plan without sending data.')]
  #[CLI\Option(name: 'force', description: 'Send every public document, ignoring saved hashes.')]
  #[CLI\Option(name: 'pages', description: 'Sync published public Drupal nodes.')]
  #[CLI\Option(name: 'products', description: 'Sync Commerce products when product sync is enabled.')]
  public function sync(array $options = ['dry-run' => FALSE, 'force' => FALSE, 'pages' => FALSE, 'products' => FALSE]): int {
    try {
      $result = $this->syncRunner->run(
        (bool) ($options['dry-run'] ?? FALSE),
        (bool) ($options['force'] ?? FALSE),
        (bool) ($options['pages'] ?? FALSE),
        (bool) ($options['products'] ?? FALSE),
      );
    }
    catch (\Throwable $exception) {
      $this->logger()->error($exception->getMessage());
      return 1;
    }

    $dryRun = (bool) ($options['dry-run'] ?? FALSE);
    $this->logger()->notice(($dryRun ? 'Dry run' : 'Sync') . ': ' . (!empty($result['ok']) ? 'ready' : 'stopped'));
    $multiChat = isset($result['chats']) && is_array($result['chats']);
    if ($multiChat) {
      foreach ($result['chats'] as $id => $chat) {
        $level = !empty($chat['ok']) || !empty($chat['skipped']) ? 'notice' : 'error';
        $this->logger()->log($level, '{chat}: {status}; Pages: {pages}; products: {products}; batches: pages {page_batches}, products {product_batches}', [
          'chat' => (string) $id,
          'status' => !empty($chat['ok']) ? 'ready' : (string) ($chat['reason'] ?? $chat['error'] ?? 'stopped'),
          'pages' => (int) ($chat['pages'] ?? 0),
          'products' => (int) ($chat['products'] ?? 0),
          'page_batches' => (int) ($chat['page_batches'] ?? 0),
          'product_batches' => (int) ($chat['product_batches'] ?? 0),
        ]);
      }
    }
    else {
      $this->logger()->notice('Pages: {pages}; products: {products}; batches: pages {page_batches}, products {product_batches}', [
        'pages' => (int) ($result['pages'] ?? 0),
        'products' => (int) ($result['products'] ?? 0),
        'page_batches' => (int) ($result['page_batches'] ?? 0),
        'product_batches' => (int) ($result['product_batches'] ?? 0),
      ]);
    }
    if (empty($result['ok'])) {
      if (!$multiChat) {
        $this->logger()->error('Sync stopped: {reason}', ['reason' => (string) ($result['error'] ?? $result['reason'] ?? 'unknown error')]);
      }
      return 1;
    }
    return 0;
  }

}
