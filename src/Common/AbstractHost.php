<?php

namespace Drupal\needtome_ai_chat\Common;

/**
 * Provides the AbstractHost shared functionality.
 */
abstract class AbstractHost implements Host {
  /**
   * Stores the exported values by key.
   *
   * @var array
   */
  private $exports = [];

  /**
   * Settings read ahead for one storefront render: name => [exists, value].
   *
   * @var array
   */
  private $preloaded = [];

  /**
   * Reads the named settings with one query. NULL: the host cannot batch.
   */
  protected function readSettings(array $names): ?array {
    return NULL;
  }

  /**
   * Keeps the named settings until releaseSettings() or a write.
   *
   * Only WidgetTag uses it. Everything else reads fresh values, because long
   * requests (sync, locks, token refresh) must see other processes.
   */
  public function preloadSettings(array $names): void {
    $found = $this->readSettings($names);
    if ($found === NULL) {
      return;
    }
    foreach ($names as $name) {
      $this->preloaded[$name] = [array_key_exists($name, $found), $found[$name] ?? NULL];
    }
  }

  /**
   * Drops everything read ahead.
   */
  public function releaseSettings(): void {
    $this->preloaded = [];
  }

  /**
   * Returns [exists, value] of a preloaded setting, or NULL to read it now.
   */
  protected function preloadedSetting(string $name): ?array {
    return $this->preloaded[$name] ?? NULL;
  }

  /**
   * Forgets one preloaded setting after it was written.
   */
  protected function forgetPreloaded(string $name): void {
    unset($this->preloaded[$name]);
  }

  /**
   * Performs the enqueueSync operation.
   */
  public function enqueueSync(array $data): bool {
    return FALSE;
  }

  /**
   * Performs the sanitizePageSources operation.
   */
  public function sanitizePageSources(array $input): array {
    return [];
  }

  /**
   * Performs the pageSources operation.
   */
  public function pageSources(): array {
    $scope = $GLOBALS['needtome_ai_chat_scoped_host'] ?? NULL;
    if ($scope instanceof ScopedHost && $scope->baseHost() === $this) {
      return $scope->scopedPageSources();
    }
    $options = $this->settingGet('sync_options', []);
    return is_array($options) && isset($options['pages']['sources']) && is_array($options['pages']['sources'])
            ? $options['pages']['sources'] : [];
  }

  /**
   * Performs the productsAvailable operation.
   */
  public function productsAvailable(): bool {
    return FALSE;
  }

  /**
   * Performs the productRows operation.
   */
  public function productRows(int $cap): iterable {
    return [];
  }

  /**
   * Performs the pageIndex operation.
   */
  public function pageIndex() {
    return NULL;
  }

  /**
   * Performs the pageDocumentsByIds operation.
   */
  public function pageDocumentsByIds(array $ids): iterable {
    $wanted = array_fill_keys(array_map('strval', $ids), TRUE);
    foreach ($this->pageDocuments() as $document) {
      if (is_array($document) && isset($document['id']) && isset($wanted[(string) $document['id']])) {
        yield $document;
      }
    }
  }

  /**
   * Performs the productIndex operation.
   */
  public function productIndex() {
    return NULL;
  }

  /**
   * Performs the productDocumentsByIds operation.
   */
  public function productDocumentsByIds(array $ids): iterable {
    $wanted = array_fill_keys(array_map('strval', $ids), TRUE);
    foreach ($this->productRows(PHP_INT_MAX) as $product) {
      if (is_array($product) && isset($product['id']) && isset($wanted[(string) $product['id']])) {
        yield $product;
      }
    }
  }

  /**
   * Reports how the last walk of pages or products ended.
   *
   * A document missing from an incomplete walk may still exist on the site.
   * SyncEngine removes nothing after one incomplete walk.
   * The cursor is where a walk stopped at a limit.
   */
  public function exportReport(string $kind): array {
    return $this->exports[$kind] ?? [
      'complete' => TRUE,
      'errors' => 0,
      'failed' => [],
      'omitted' => [],
      'cursor' => NULL,
    ];
  }

  /**
   * Performs the exportBegin operation.
   */
  protected function exportBegin(string $kind): void {
    unset($this->exports[$kind]);
  }

  /**
   * A public document could not be read. Documents a site hides on purpose (noindex, no access) are not failures. */

  /**
   * Performs the exportFailed operation.
   */
  protected function exportFailed(string $kind, string $id, string $reason): void {
    $report = $this->exportReport($kind);
    $report['complete'] = FALSE;
    $report['errors']++;
    if (count($report['failed']) < 20) {
      $report['failed'][] = ['id' => $id, 'reason' => $reason];
    }
    $this->exports[$kind] = $report;
  }

  /**
   * A public source record intentionally produced no document, for example because it has no exportable body. */

  /**
   * Performs the exportOmitted operation.
   */
  protected function exportOmitted(string $kind, string $id): void {
    $report = $this->exportReport($kind);
    if (!in_array($id, $report['omitted'], TRUE)) {
      $report['omitted'][] = $id;
    }
    $this->exports[$kind] = $report;
  }

  /**
   * Performs the exportStopped operation.
   */
  protected function exportStopped(string $kind, string $cursor): void {
    $report = $this->exportReport($kind);
    $report['complete'] = FALSE;
    $report['cursor'] = $cursor;
    $this->exports[$kind] = $report;
  }

  /**
   * Performs the adminLanguage operation.
   */
  public function adminLanguage(): string {
    return self::normalizeLanguage((string) $this->settingGet('admin_language', 'en'));
  }

  const DEFAULT_BASE = 'https://kra.name/app';

  /**
   * Normalizes and validates the AI Worker base URL.
   *
   * HTTP is only allowed for localhost and loopback addresses. The URL must
   * have a valid hostname or IP and no credentials, query, or fragment. It
   * must not contain unsafe characters or a trailing slash. Invalid input
   * falls back to the production base.
   */
  public static function normalizeBase(?string $base): string {
    $base = (string) $base;
    if (preg_match('/[\x00-\x1f\x7f"<>\\\\]/', $base)) {
      return self::DEFAULT_BASE;
    }
    $base = trim($base);
    try {
      $parts = $base === '' ? FALSE : parse_url($base);
    }
    catch (\Throwable $exception) {
      return self::DEFAULT_BASE;
    }
    if (!is_array($parts) || !isset($parts['scheme'], $parts['host']) || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
      return self::DEFAULT_BASE;
    }
    $scheme = strtolower($parts['scheme']);
    $host = strtolower((string) $parts['host']);
    if (!self::isValidBaseHost($host)) {
      return self::DEFAULT_BASE;
    }
    $port = isset($parts['port']) ? (int) $parts['port'] : NULL;
    if ($port !== NULL && $port < 1) {
      return self::DEFAULT_BASE;
    }
    $local = in_array($host, ['localhost', '127.0.0.1', '[::1]', '::1'], TRUE);
    if ($scheme !== 'https' && !($scheme === 'http' && $local)) {
      return self::DEFAULT_BASE;
    }
    $path = isset($parts['path']) ? rtrim($parts['path'], '/') : '';
    if ($path !== '' && !preg_match('#^(/[A-Za-z0-9._~-]+)+$#', $path)) {
      return self::DEFAULT_BASE;
    }
    return $scheme . '://' . $host . ($port !== NULL ? ':' . $port : '') . $path;
  }

  /**
   * Performs the isValidBaseHost operation.
   */
  private static function isValidBaseHost(string $host): bool {
    if ($host === '') {
      return FALSE;
    }
    if ($host[0] === '[' && substr($host, -1) === ']') {
      return filter_var(substr($host, 1, -1), FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== FALSE;
    }
    if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== FALSE) {
      return TRUE;
    }
    // Numeric dotted forms that are not valid IPv4 addresses have ambiguous
    // resolver behavior.
    if (preg_match('/^[0-9.]+$/D', $host) || strlen($host) > 254) {
      return FALSE;
    }
    $hostname = substr($host, -1) === '.' ? substr($host, 0, -1) : $host;
    if ($hostname === '' || substr($hostname, -1) === '.' || strlen($hostname) > 253) {
      return FALSE;
    }
    foreach (explode('.', $hostname) as $label) {
      if (strlen($label) > 63 || !preg_match('/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/D', $label)) {
        return FALSE;
      }
    }
    return TRUE;
  }

  /**
   * Performs the normalizeLanguage operation.
   */
  public static function normalizeLanguage(string $locale): string {
    $language = strtolower((string) preg_split('/[_-]/', $locale, 2)[0]);
    return in_array($language, ['ru', 'en', 'uk'], TRUE) ? $language : 'en';
  }

  /**
   * Performs the cacheGet operation.
   */
  public function cacheGet(string $key) {
    $cacheKey = 'cache:' . sha1($key);
    $entry = $this->settingGet($cacheKey);
    if (!is_array($entry) || !array_key_exists('expires', $entry) || (int) $entry['expires'] <= time()) {
      if ($entry !== NULL) {
        $this->settingForget($cacheKey);
      }
      return NULL;
    }
    return array_key_exists('value', $entry) ? $entry['value'] : NULL;
  }

  /**
   * Performs the cacheSet operation.
   */
  public function cacheSet(string $key, $value, int $ttl): void {
    $this->settingPut('cache:' . sha1($key), ['expires' => time() + max(1, $ttl), 'value' => $value]);
  }

  /**
   * Performs the cacheDelete operation.
   */
  public function cacheDelete(string $key): void {
    $this->settingForget('cache:' . sha1($key));
  }

}
