<?php

namespace Drupal\needtome_ai_chat\Common;

/**
 * Host decorator that scopes chat settings and locks while leaving OAuth/account metadata site-wide. */
/**
 * Provides the ScopedHost shared functionality.
 */
class ScopedHost extends AbstractHost {
  /**
   * Stores the inner value.
   *
   * @var mixed
   */
  private $inner;
  /**
   * Stores the id value.
   *
   * @var mixed
   */
  private $id;
  /**
   * Stores the registry value.
   *
   * @var mixed
   */
  private $registry;

  /**
   * Constructs the ScopedHost instance.
   */
  public function __construct(Host $inner, string $id, ChatRegistry $registry) {
    $this->inner = $inner;
    $this->id = $id;
    $this->registry = $registry;
  }

  /**
   * Performs the chatId operation.
   */
  public function chatId(): string {
    return $this->id;
  }

  /**
   * Performs the baseHost operation.
   */
  public function baseHost(): Host {
    return $this->inner;
  }

  /**
   * Performs the registered operation.
   */
  public function registered(): bool {
    return $this->registry->contains($this->id);
  }

  /**
   * Performs the scopedKey operation.
   */
  private function scopedKey(string $key): bool {
    return in_array($key, ChatRegistry::CHAT_KEYS, TRUE) || strpos($key, 'cache:') === 0;
  }

  /**
   * Performs the storageKey operation.
   */
  private function storageKey(string $key): string {
    return $this->id === 'chat1' ? $key : 'chat:' . $this->id . ':' . $key;
  }

  /**
   * Performs the platform operation.
   */
  public function platform(): string {
    return $this->inner->platform();
  }

  /**
   * Performs the platformLabel operation.
   */
  public function platformLabel(): string {
    return $this->inner->platformLabel();
  }

  /**
   * Performs the version operation.
   */
  public function version(): string {
    return $this->inner->version();
  }

  /**
   * Performs the base operation.
   */
  public function base(): string {
    return $this->inner->base();
  }

  /**
   * Performs the siteHome operation.
   */
  public function siteHome(): string {
    return $this->inner->siteHome();
  }

  /**
   * Performs the siteHost operation.
   */
  public function siteHost(): string {
    return $this->inner->siteHost();
  }

  /**
   * Performs the callbackUrl operation.
   */
  public function callbackUrl(): string {
    return $this->inner->callbackUrl();
  }

  /**
   * Performs the adminPageUrl operation.
   */
  public function adminPageUrl(array $query = []): string {
    return $this->inner->adminPageUrl($query);
  }

  /**
   * Performs the adminLanguage operation.
   */
  public function adminLanguage(): string {
    return $this->inner->adminLanguage();
  }

  /**
   * Performs the userKey operation.
   */
  public function userKey(): string {
    return $this->inner->userKey();
  }

  /**
   * Performs the secret operation.
   */
  public function secret(): string {
    return $this->inner->secret();
  }

  /**
   * Performs the settingGet operation.
   */
  public function settingGet(string $key, $default = NULL) {
    if (!$this->registered()) {
      return $default;
    }
    return $this->inner->settingGet($this->scopedKey($key) ? $this->storageKey($key) : $key, $default);
  }

  /**
   * Performs the settingPut operation.
   */
  public function settingPut(string $key, $value): void {
    if (!$this->registered()) {
      return;
    }
    $storageKey = $this->scopedKey($key) ? $this->storageKey($key) : $key;
    if ($this->scopedKey($key) && !$this->registry->track($this->id, $storageKey)) {
      throw new \RuntimeException('Could not register chat setting for storage.');
    }
    $this->inner->settingPut($storageKey, $value);
  }

  /**
   * Performs the settingForget operation.
   */
  public function settingForget(string $key): void {
    if (!$this->registered()) {
      return;
    }
    $this->inner->settingForget($this->scopedKey($key) ? $this->storageKey($key) : $key);
  }

  /**
   * Performs the settingsClear operation.
   */
  public function settingsClear(): void {
    $this->registry->clearData($this->id);
  }

  /**
   * Performs the lockAcquire operation.
   */
  public function lockAcquire(string $name, int $ttl): bool {
    $lock = $this->id === 'chat1' ? $name : 'chat:' . $this->id . ':' . $name;
    return $this->registered() && $this->inner->lockAcquire($lock, $ttl);
  }

  /**
   * Performs the lockRelease operation.
   */
  public function lockRelease(string $name): void {
    $this->inner->lockRelease($this->id === 'chat1' ? $name : 'chat:' . $this->id . ':' . $name);
  }

  /**
   * Performs the sessionGet operation.
   */
  public function sessionGet(string $key) {
    return $this->inner->sessionGet($key);
  }

  /**
   * Performs the sessionPut operation.
   */
  public function sessionPut(string $key, $value): void {
    $this->inner->sessionPut($key, $value);
  }

  /**
   * Performs the sessionForget operation.
   */
  public function sessionForget(string $key): void {
    $this->inner->sessionForget($key);
  }

  /**
   * Performs the productsAvailable operation.
   */
  public function productsAvailable(): bool {
    return $this->inner->productsAvailable();
  }

  /**
   * Performs the enqueueSync operation.
   */
  public function enqueueSync(array $data): bool {
    return $this->inner->enqueueSync($data + ['chat' => $this->id]);
  }

  /**
   * Performs the exportReport operation.
   */
  public function exportReport(string $kind): array {
    return $this->inner->exportReport($kind);
  }

  /**
   * Performs the sanitizePageSources operation.
   */
  public function sanitizePageSources(array $input): array {
    return $this->inner->sanitizePageSources($input);
  }

  /**
   * Performs the pageSources operation.
   */
  public function pageSources(): array {
    return $this->scopedPageSources();
  }

  /**
   * Performs the scopedPageSources operation.
   */
  public function scopedPageSources(): array {
    $options = $this->settingGet('sync_options', []);
    return is_array($options) && isset($options['pages']['sources']) && is_array($options['pages']['sources']) ? $options['pages']['sources'] : [];
  }

  /**
   * Performs the inChatContext operation.
   */
  private function inChatContext(callable $callback) {
    $before = $GLOBALS['needtome_ai_chat_scoped_host'] ?? NULL;
    $GLOBALS['needtome_ai_chat_scoped_host'] = $this;
    try {
      return $callback();
    }
    finally {
      if ($before === NULL) {
        unset($GLOBALS['needtome_ai_chat_scoped_host']);
      }
      else {
        $GLOBALS['needtome_ai_chat_scoped_host'] = $before;
      }
    }
  }

  /**
   * Performs the scopedIterable operation.
   */
  private function scopedIterable(callable $callback): iterable {
    $scope = $this;
    return (static function () use ($scope, $callback) {
        $before = $GLOBALS['needtome_ai_chat_scoped_host'] ?? NULL;
        $GLOBALS['needtome_ai_chat_scoped_host'] = $scope;
      try {
        foreach ($callback() as $row) {
          yield $row;
        }
      }
      finally {
        if ($before === NULL) {
          unset($GLOBALS['needtome_ai_chat_scoped_host']);
        }
        else {
          $GLOBALS['needtome_ai_chat_scoped_host'] = $before;
        }
      }
    })();
  }

  /**
   * Performs the pageDocuments operation.
   */
  public function pageDocuments(): iterable {
    return $this->scopedIterable(function () {
      return $this->inner->pageDocuments();
    });
  }

  /**
   * Performs the productRows operation.
   */
  public function productRows(int $cap): iterable {
    return $this->scopedIterable(function () use ($cap) {
      return $this->inner->productRows($cap);
    });
  }

  /**
   * Performs the pageIndex operation.
   */
  public function pageIndex() {
    $index = $this->inChatContext(function () {
      return method_exists($this->inner, 'pageIndex') ? $this->inner->pageIndex() : NULL;
    });
    return is_iterable($index) ? $this->scopedIterable(function () use ($index) {
      return $index;
    }) : NULL;
  }

  /**
   * Performs the pageDocumentsByIds operation.
   */
  public function pageDocumentsByIds(array $ids): iterable {
    if (method_exists($this->inner, 'pageDocumentsByIds')) {
      return $this->scopedIterable(function () use ($ids) {
            return $this->inChatContext(function () use ($ids) {
              return $this->inner->pageDocumentsByIds($ids);
            });
      });
    }
    return parent::pageDocumentsByIds($ids);
  }

  /**
   * Performs the productIndex operation.
   */
  public function productIndex() {
    $index = $this->inChatContext(function () {
      return method_exists($this->inner, 'productIndex') ? $this->inner->productIndex() : NULL;
    });
    return is_iterable($index) ? $this->scopedIterable(function () use ($index) {
      return $index;
    }) : NULL;
  }

  /**
   * Performs the productDocumentsByIds operation.
   */
  public function productDocumentsByIds(array $ids): iterable {
    if (method_exists($this->inner, 'productDocumentsByIds')) {
      return $this->scopedIterable(function () use ($ids) {
            return $this->inChatContext(function () use ($ids) {
              return $this->inner->productDocumentsByIds($ids);
            });
      });
    }
    return parent::productDocumentsByIds($ids);
  }

}
