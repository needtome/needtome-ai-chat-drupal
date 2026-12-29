<?php

namespace Drupal\needtome_ai_chat\Command;

use Drupal\needtome_ai_chat\Common\SyncEngine;
use Drupal\needtome_ai_chat\DrupalHost;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Synchronizes Drupal content with AI Worker from Drupal's core CLI.
 */
#[AsCommand(
  name: 'needtome-ai-chat:sync',
  description: 'Sync this Drupal site\'s public pages and optional Commerce products to AI Worker.',
  aliases: ['needtome_ai_chat:sync'],
)]
class NeedToMeAiChatSyncCommand {

  /**
   * Executes the shared synchronization flow.
   *
   * @var \Drupal\needtome_ai_chat\Command\SyncRunner
   */
  private readonly SyncRunner $syncRunner;

  public function __construct(
    #[Autowire(service: 'needtome_ai_chat.host')]
    DrupalHost $host,
    #[Autowire(service: 'needtome_ai_chat.sync_engine')]
    SyncEngine $syncEngine,
  ) {
    $this->syncRunner = new SyncRunner($host, $syncEngine);
  }

  /**
   * Runs the configured content synchronization.
   */
  public function __invoke(
    OutputInterface $output,
    #[Option(description: 'Show the export plan without sending data.')]
    bool $dryRun = FALSE,
    #[Option(description: 'Send every public document, ignoring saved hashes.')]
    bool $force = FALSE,
    #[Option(description: 'Sync published public Drupal nodes.')]
    bool $pages = FALSE,
    #[Option(description: 'Sync Commerce products when product sync is enabled.')]
    bool $products = FALSE,
  ): int {
    try {
      $result = $this->syncRunner->run($dryRun, $force, $pages, $products);
    }
    catch (\Throwable $exception) {
      $output->writeln('<error>' . OutputFormatter::escape($exception->getMessage()) . '</error>');
      return Command::FAILURE;
    }

    $output->writeln(($dryRun ? 'Dry run' : 'Sync') . ': ' . (!empty($result['ok']) ? 'ready' : 'stopped'));
    $multiChat = isset($result['chats']) && is_array($result['chats']);
    if ($multiChat) {
      foreach ($result['chats'] as $id => $chat) {
        $context = [
          'chat' => (string) $id,
          'status' => !empty($chat['ok']) ? 'ready' : (string) ($chat['reason'] ?? $chat['error'] ?? 'stopped'),
          'pages' => (int) ($chat['pages'] ?? 0),
          'products' => (int) ($chat['products'] ?? 0),
          'page_batches' => (int) ($chat['page_batches'] ?? 0),
          'product_batches' => (int) ($chat['product_batches'] ?? 0),
        ];
        $message = '{chat}: {status}; Pages: {pages}; products: {products}; batches: pages {page_batches}, products {product_batches}';
        $line = strtr($message, [
          '{chat}' => OutputFormatter::escape($context['chat']),
          '{status}' => OutputFormatter::escape($context['status']),
          '{pages}' => (string) $context['pages'],
          '{products}' => (string) $context['products'],
          '{page_batches}' => (string) $context['page_batches'],
          '{product_batches}' => (string) $context['product_batches'],
        ]);
        if (!empty($chat['ok']) || !empty($chat['skipped'])) {
          $output->writeln($line);
        }
        else {
          $output->writeln('<error>' . $line . '</error>');
        }
      }
    }
    else {
      $output->writeln(sprintf(
        'Pages: %d; products: %d; batches: pages %d, products %d',
        (int) ($result['pages'] ?? 0),
        (int) ($result['products'] ?? 0),
        (int) ($result['page_batches'] ?? 0),
        (int) ($result['product_batches'] ?? 0),
      ));
      if (!empty($result['would_send'])) {
        $output->writeln('Document IDs: ' . OutputFormatter::escape(implode(', ', array_slice((array) $result['would_send'], 0, 2000))));
      }
    }

    if (empty($result['ok'])) {
      if (!$multiChat) {
        $reason = (string) ($result['error'] ?? $result['reason'] ?? 'unknown error');
        $output->writeln('<error>Sync stopped: ' . OutputFormatter::escape($reason) . '</error>');
      }
      return Command::FAILURE;
    }
    return Command::SUCCESS;
  }

}
