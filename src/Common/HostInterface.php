<?php

namespace Drupal\needtome_ai_chat\Common;

/**
 * Provides the host contract shared by CMS adapters.
 *
 * @phpcsSuppress Generic.NamingConventions.InterfaceNameSuffix.Missing
 */
interface HostInterface {

  /**
   * Performs the platform operation.
   */
  public function platform(): string;

  /**
   * Performs the platformLabel operation.
   */
  public function platformLabel(): string;

  /**
   * Performs the version operation.
   */
  public function version(): string;

  /**
   * Performs the base operation.
   */
  public function base(): string;

  /**
   * Performs the siteHome operation.
   */
  public function siteHome(): string;

  /**
   * Performs the siteHost operation.
   */
  public function siteHost(): string;

  /**
   * Performs the callbackUrl operation.
   */
  public function callbackUrl(): string;

  /**
   * Performs the adminPageUrl operation.
   */
  public function adminPageUrl(array $query = []): string;

  /**
   * Performs the adminLanguage operation.
   */
  public function adminLanguage(): string;

  /**
   * Performs the userKey operation.
   */
  public function userKey(): string;

  /**
   * Performs the secret operation.
   */
  public function secret(): string;

  /**
   * Performs the settingGet operation.
   */
  public function settingGet(string $key, $default = NULL);

  /**
   * Performs the settingPut operation.
   */
  public function settingPut(string $key, $value): void;

  /**
   * Performs the settingForget operation.
   */
  public function settingForget(string $key): void;

  /**
   * Performs the settingsClear operation.
   */
  public function settingsClear(): void;

  /**
   * Performs the cacheGet operation.
   */
  public function cacheGet(string $key);

  /**
   * Performs the cacheSet operation.
   */
  public function cacheSet(string $key, $value, int $ttl): void;

  /**
   * Performs the cacheDelete operation.
   */
  public function cacheDelete(string $key): void;

  /**
   * Performs the lockAcquire operation.
   */
  public function lockAcquire(string $name, int $ttl): bool;

  /**
   * Performs the lockRelease operation.
   */
  public function lockRelease(string $name): void;

  /**
   * Performs the sessionGet operation.
   */
  public function sessionGet(string $key);

  /**
   * Performs the sessionPut operation.
   */
  public function sessionPut(string $key, $value): void;

  /**
   * Performs the sessionForget operation.
   */
  public function sessionForget(string $key): void;

  /**
   * Performs the pageDocuments operation.
   */
  public function pageDocuments(): iterable;

  /**
   * Performs the productsAvailable operation.
   */
  public function productsAvailable(): bool;

  /**
   * Performs the productRows operation.
   */
  public function productRows(int $cap): iterable;

  /**
   * Performs the exportReport operation.
   */
  public function exportReport(string $kind): array;

  /**
   * Performs the sanitizePageSources operation.
   */
  public function sanitizePageSources(array $input): array;

  /**
   * Performs the pageSources operation.
   */
  public function pageSources(): array;

  /**
   * Enqueue an immediate platform-native background sync when the host has a queue. */

  /**
   * Performs the enqueueSync operation.
   */
  public function enqueueSync(array $data): bool;

}
