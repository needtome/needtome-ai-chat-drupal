<?php

namespace Drupal\needtome_ai_chat;

use Drush\Drush;
use Drupal\user\Entity\User;
use Drupal\Core\Url;
use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Cache\CacheTagsInvalidatorInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\StatementInterface;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityChangedInterface;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\Sql\SqlContentEntityStorage;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\KeyValueStore\KeyValueFactoryInterface;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\Core\Render\RendererInterface;
use Drupal\Core\Queue\QueueFactory;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\Core\Session\AccountSwitcherInterface;
use Drupal\Core\Site\Settings;
use Drupal\needtome_ai_chat\Common\AbstractHost;
use Drupal\needtome_ai_chat\Common\HtmlToText;
use Drupal\needtome_ai_chat\Common\TokenCrypto;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Drupal services and content export implementation for php-common.
 */
class DrupalHost extends AbstractHost {

  /**
   * Settings stored in Drupal configuration rather than the key-value table.
   *
   * Secrets and sync progress stay in key-value storage.
   */
  private const CONFIG_SETTINGS = [
    'chat_registry',
    'chat_id',
    'chat_name',
    'remote_greet_popup',
    'widget_options',
    'sync_options',
  ];

  /**
   * Maximum ID count passed to a database IN condition or entity load.
   */
  private const ID_BATCH_SIZE = 100;

  /**
   * The adapter's key-value storage wrapper.
   *
   * @var \Drupal\needtome_ai_chat\DrupalStorage
   */
  private DrupalStorage $storage;

  public function __construct(
    private readonly ConfigFactoryInterface $configFactory,
    KeyValueFactoryInterface $keyValueFactory,
    private readonly CacheBackendInterface $cache,
    private readonly CacheTagsInvalidatorInterface $cacheTagsInvalidator,
    LockBackendInterface $lock,
    private readonly RequestStack $requestStack,
    private readonly AccountProxyInterface $currentUser,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly AccountSwitcherInterface $accountSwitcher,
    private readonly RendererInterface $renderer,
    private readonly LanguageManagerInterface $languageManager,
    private readonly ModuleHandlerInterface $moduleHandler,
    private readonly Connection $database,
    private readonly QueueFactory $queueFactory,
    private readonly EntityFieldManagerInterface $entityFieldManager,
  ) {
    $this->storage = new DrupalStorage($keyValueFactory->get('needtome_ai_chat'), $lock);
  }

  /**
   * Returns the Drupal platform machine name.
   */
  public function platform(): string {
    return 'drupal';
  }

  /**
   * Returns the human-readable platform name.
   */
  public function platformLabel(): string {
    return 'Drupal';
  }

  /**
   * Returns the adapter version.
   */
  public function version(): string {
    return '1.0.15';
  }

  /**
   * Returns the configured AI Worker base URL.
   */
  public function base(): string {
    $override = defined('NEEDTOME_AI_CHAT_BASE_URL') ? trim((string) constant('NEEDTOME_AI_CHAT_BASE_URL')) : '';
    if ($override !== '') {
      return self::normalizeBase($override);
    }
    return self::normalizeBase((string) $this->configFactory->get('needtome_ai_chat.settings')->get('base'));
  }

  /**
   * Returns the normalized public URL of this Drupal site.
   */
  public function siteHome(): string {
    $configured = trim((string) $this->configFactory->get('needtome_ai_chat.settings')->get('site_url'));
    if ($configured !== '') {
      return self::normalizeSiteUrl($configured);
    }
    $stored = trim((string) $this->settingGet('site_home', ''));
    if ($stored !== '') {
      return self::normalizeSiteUrl($stored);
    }
    $drushUri = $this->drushUri();
    if ($drushUri !== '') {
      return self::normalizeSiteUrl($drushUri);
    }
    throw new \RuntimeException('Set the Site URL in NeedToMe AI Chat settings or visit the admin page once before syncing.');
  }

  /**
   * Returns the host name of this Drupal site.
   */
  public function siteHost(): string {
    return strtolower((string) parse_url($this->siteHome(), PHP_URL_HOST));
  }

  /**
   * Returns the absolute OAuth callback URL.
   */
  public function callbackUrl(): string {
    return Url::fromRoute('needtome_ai_chat.api.callback', [], ['absolute' => TRUE])->toString();
  }

  /**
   * Builds the absolute administration page URL.
   */
  public function adminPageUrl(array $query = []): string {
    return Url::fromRoute('needtome_ai_chat.admin', [], ['absolute' => TRUE, 'query' => $query])->toString();
  }

  /**
   * Returns the normalized administration language code.
   */
  public function adminLanguage(): string {
    return self::normalizeLanguage($this->languageManager->getCurrentLanguage()->getId());
  }

  /**
   * Returns the raw administration language code (e.g. de, pt-br).
   *
   * This value is not reduced to ru/en/uk.
   */
  public function adminLocale(): string {
    return $this->languageManager->getCurrentLanguage()->getId();
  }

  /**
   * Returns the current Drupal user identifier.
   */
  public function userKey(): string {
    return 'uid:' . (string) $this->currentUser->id();
  }

  /**
   * Returns the site hash salt used to encrypt OAuth tokens.
   */
  public function secret(): string {
    return Settings::getHashSalt();
  }

  /**
   * Creates the OAuth token encryption service.
   */
  public function createTokenCrypto(): TokenCrypto {
    return new TokenCrypto($this->secret());
  }

  /**
   * Reads a value from config or the key-value store.
   */
  public function settingGet(string $key, $default = NULL) {
    $config = $this->settingConfig($key);
    if ($config !== NULL) {
      $value = $this->configFactory->get($config[0])->get($config[1]);
      return $value ?? $default;
    }
    return $this->storage->get($key, $default);
  }

  /**
   * Stores a value and invalidates related widget caches.
   */
  public function settingPut(string $key, $value): void {
    $config = $this->settingConfig($key);
    if ($config !== NULL) {
      $this->configFactory->getEditable($config[0])->set($config[1], $value)->save();
    }
    else {
      $this->storage->put($key, $value);
    }
    if (self::shouldInvalidateWidgetSetting($key)) {
      $this->invalidateWidget();
    }
  }

  /**
   * Removes a stored value and invalidates related widget caches.
   */
  public function settingForget(string $key): void {
    $config = $this->settingConfig($key);
    if ($config !== NULL) {
      $this->configFactory->getEditable($config[0])->clear($config[1])->save();
    }
    else {
      $this->storage->forget($key);
    }
    if (self::shouldInvalidateWidgetSetting($key)) {
      $this->invalidateWidget();
    }
  }

  /**
   * Checks whether a setting affects rendered widget output.
   */
  public static function shouldInvalidateWidgetSetting(string $key): bool {
    if (in_array($key, ['widget_key', 'widget_options', 'sync_options', 'chat_registry'], TRUE)) {
      return TRUE;
    }
    return preg_match('/^chat:[^:]+:(?:widget_key|widget_options|sync_options)$/', $key) === 1;
  }

  /**
   * Resolves a public setting key to its config object and property.
   *
   * Widget and sync options are scoped per chat by ScopedHost. The chat1 scope
   * uses the module settings object; additional chats use their own config.
   * Secret keys and synchronization state are never returned here.
   *
   * @return array{0: string, 1: string}|null
   *   Config object name and property, or NULL for key-value backed data.
   */
  public static function settingConfig(string $key): ?array {
    if (in_array($key, self::CONFIG_SETTINGS, TRUE)) {
      return ['needtome_ai_chat.settings', $key];
    }
    if (preg_match('/^chat:(c[a-f0-9]{16}):(chat_id|chat_name|remote_greet_popup|widget_options|sync_options)$/', $key, $matches)) {
      return ['needtome_ai_chat.chat.' . $matches[1], $matches[2]];
    }
    return NULL;
  }

  /**
   * Removes all adapter settings.
   */
  public function settingsClear(): void {
    $chatIds = $this->settingGet('chat_registry', ['chat1']);
    if (is_array($chatIds)) {
      foreach ($chatIds as $chatId) {
        if (is_string($chatId) && preg_match('/^c[a-f0-9]{16}$/', $chatId)) {
          $this->configFactory->getEditable('needtome_ai_chat.chat.' . $chatId)->delete();
        }
      }
    }
    $this->configFactory->getEditable('needtome_ai_chat.settings')->delete();
    $this->storage->clear();
    $this->invalidateWidget();
    $this->cacheTagsInvalidator->invalidateTags(['needtome_ai_chat']);
  }

  /**
   * Reads an item from the adapter cache.
   */
  public function cacheGet(string $key) {
    $entry = $this->cache->get('needtome_ai_chat:' . hash('sha256', $key));
    return $entry ? $entry->data : NULL;
  }

  /**
   * Stores an item in the adapter cache.
   */
  public function cacheSet(string $key, $value, int $ttl): void {
    $this->cache->set('needtome_ai_chat:' . hash('sha256', $key), $value, time() + max(1, $ttl), ['needtome_ai_chat']);
  }

  /**
   * Removes an item from the adapter cache.
   */
  public function cacheDelete(string $key): void {
    $this->cache->delete('needtome_ai_chat:' . hash('sha256', $key));
  }

  /**
   * Acquires a namespaced lock for a limited time.
   */
  public function lockAcquire(string $name, int $ttl): bool {
    return $this->storage->acquire($name, $ttl);
  }

  /**
   * Releases a namespaced lock.
   */
  public function lockRelease(string $name): void {
    $this->storage->release($name);
  }

  /**
   * Adds a knowledge synchronization item to Drupal Queue API.
   */
  public function enqueueSync(array $data): bool {
    $this->queueFactory->get('needtome_ai_chat_sync')->createItem($data);
    return TRUE;
  }

  /**
   * Reads a value from the active Drupal session.
   */
  public function sessionGet(string $key) {
    $request = $this->requestStack->getCurrentRequest();
    return $request && $request->hasSession() ? $request->getSession()->get('needtome_ai_chat.' . $key) : NULL;
  }

  /**
   * Stores a value in the active Drupal session.
   */
  public function sessionPut(string $key, $value): void {
    $request = $this->requestStack->getCurrentRequest();
    if (!$request || !$request->hasSession()) {
      throw new \RuntimeException('An active Drupal session is required to start OAuth.');
    }
    $request->getSession()->set('needtome_ai_chat.' . $key, $value);
  }

  /**
   * Removes a value from the active Drupal session.
   */
  public function sessionForget(string $key): void {
    $request = $this->requestStack->getCurrentRequest();
    if ($request && $request->hasSession()) {
      $request->getSession()->remove('needtome_ai_chat.' . $key);
    }
  }

  /**
   * Save the active origin for later CLI and cron operations. */
  public function rememberSiteHome(Request $request): void {
    $this->settingPut('site_home', $request->getSchemeAndHttpHost() . $request->getBasePath() . '/');
  }

  /**
   * Return public node documents, one document for each public translation.
   */
  public function pageDocuments(): iterable {
    $this->exportBegin('pages');
    $storage = $this->entityTypeManager->getStorage('node');
    $bundles = $this->pageSources()['bundles'] ?? [];
    $query = $storage->getQuery()->accessCheck(FALSE)->condition('status', 1)->sort('nid');
    if ($bundles) {
      $query->condition('type', $bundles, 'IN');
    }
    $anonymous = User::getAnonymousUser();
    $converter = new HtmlToText();
    $count = 0;
    $nids = array_values($query->execute());
    $siteHome = $this->siteHome();
    $aliases = $this->pathAliasMarkers(array_map('intval', $nids));
    foreach (self::idBatches($nids) as $nidBatch) {
      foreach ($storage->loadMultiple($nidBatch) as $node) {
        $translations = [];
        foreach ($node->getTranslationLanguages() as $langcode => $language) {
          if (!$node->hasTranslation($langcode)) {
            continue;
          }
          $translation = $node->getTranslation($langcode);
          if (!$translation->isPublished() || !$translation->access('view', $anonymous)) {
            continue;
          }
          try {
            $translations[$langcode] = self::absolutePageUrl($siteHome, $aliases[(int) $node->id()][$langcode] ?? '/node/' . $node->id());
          }
          catch (\Throwable) {
            $this->exportFailed('pages', 'node:' . $node->id() . ':' . $langcode, 'url_failed');
            continue;
          }
        }
        foreach ($translations as $langcode => $url) {
          $translation = $node->getTranslation($langcode);
          try {
            $this->accountSwitcher->switchTo($anonymous);
            try {
              $render = $this->entityTypeManager->getViewBuilder('node')->view($translation, 'full', $langcode);
              $html = (string) $this->renderer->renderInIsolation($render);
            }
            finally {
              $this->accountSwitcher->switchBack();
            }
            if ($converter->isNoIndex($html)) {
              $this->exportOmitted('pages', 'node:' . $node->id() . ':' . $langcode);
              continue;
            }
            $converted = $converter->convert($html);
            $content = trim((string) ($converted['content'] ?? ''));
            if ($content === '') {
              $this->exportOmitted('pages', 'node:' . $node->id() . ':' . $langcode);
              continue;
            }
            yield self::pageDocument(
              (string) $translation->id(),
              $langcode,
              $url,
              (string) $translation->label(),
              (int) $translation->getChangedTime(),
              $content,
              $translations,
            );
            $count++;
          }
          catch (\Throwable) {
            // A rendering exception skips this translation without stopping
            // the queue. The walk is then incomplete, so the existing document
            // on kra.name stays.
            $this->exportFailed('pages', 'node:' . $node->id() . ':' . $langcode, 'render_failed');
          }
        }
      }
    }
  }

  /**
   * Builds the index of eligible Drupal pages.
   */
  public function pageIndex(): iterable {
    $this->exportBegin('pages');
    $storage = $this->entityTypeManager->getStorage('node');
    $bundles = $this->pageSources()['bundles'] ?? [];
    $anonymous = User::getAnonymousUser();
    $this->accountSwitcher->switchTo($anonymous);
    try {
      $query = $storage->getQuery()->accessCheck(TRUE)->condition('status', 1)->sort('nid');
      if ($bundles) {
        $query->condition('type', $bundles, 'IN');
      }
      $nids = array_values($query->execute());
    }
    catch (\Throwable) {
      $this->exportFailed('pages', 'query', 'query_failed');
      return [];
    }
    finally {
      $this->accountSwitcher->switchBack();
    }
    if (!$nids) {
      return [];
    }

    try {
      $database = $this->database;
      $records = [];
      foreach (self::idBatches($nids) as $nidBatch) {
        $query = $database->select('node_field_data', 'n')
          ->fields('n', ['nid', 'langcode', 'title', 'changed', 'status', 'type', 'vid', 'default_langcode'])
          ->condition('nid', $nidBatch, 'IN')->condition('status', 1)->orderBy('nid')->orderBy('langcode');
        if ($bundles) {
          $query->condition('type', $bundles, 'IN');
        }
        $records = array_merge($records, $this->fetchAssociativeRows($query->execute()));
      }
    }
    catch (\Throwable) {
      $this->exportFailed('pages', 'query', 'query_failed');
      return [];
    }

    $aliases = $this->pathAliasMarkers($nids);
    $references = $this->nodeReferenceMarkers($nids);
    $translations = [];
    foreach ($records as $record) {
      $nid = (int) $record['nid'];
      $langcode = (string) $record['langcode'];
      $translations[$nid][$langcode] = $aliases[$nid][$langcode] ?? '/node/' . $nid;
    }
    $index = [];
    foreach ($records as $record) {
      $nid = (int) $record['nid'];
      $langcode = (string) $record['langcode'];
      $record['alias'] = $aliases[$nid][$langcode] ?? '/node/' . $nid;
      $record['translations'] = $translations[$nid] ?? [];
      $record['references'] = $references[$nid]['values'] ?? [];
      $marker = !empty($references[$nid]['trustworthy']) ? self::pageMarker($record) : NULL;
      $index[] = ['id' => 'node:' . $nid . ':' . $langcode, 'marker' => $marker];
    }
    return $index;
  }

  /**
   * Exports selected publicly viewable Drupal pages.
   */
  public function pageDocumentsByIds(array $ids): iterable {
    $requested = [];
    foreach ($ids as $id) {
      if (preg_match('/^node:(\d+):([A-Za-z0-9_-]+)$/', (string) $id, $match)) {
        $requested[(int) $match[1]][$match[2]] = TRUE;
      }
    }
    if (!$requested) {
      return [];
    }
    $nids = array_keys($requested);
    try {
      $records = [];
      foreach (self::idBatches($nids) as $nidBatch) {
        $query = $this->database->select('node_field_data', 'n')
          ->fields('n', ['nid', 'langcode', 'title', 'changed', 'status', 'type'])
          ->condition('nid', $nidBatch, 'IN')->condition('status', 1)->orderBy('nid')->orderBy('langcode');
        $records = array_merge($records, $this->fetchAssociativeRows($query->execute()));
      }
    }
    catch (\Throwable) {
      $this->exportFailed('pages', 'query', 'query_failed');
      return [];
    }
    $nodeStorage = $this->entityTypeManager->getStorage('node');
    $nodes = [];
    foreach (self::idBatches($nids) as $nidBatch) {
      $nodes += $nodeStorage->loadMultiple($nidBatch);
    }
    $recordsByNid = [];
    foreach ($records as $record) {
      $recordsByNid[(int) $record['nid']][] = $record;
    }
    $anonymous = User::getAnonymousUser();
    $converter = new HtmlToText();
    $documents = [];
    $aliases = $this->pathAliasMarkers($nids);
    $siteHome = $this->siteHome();
    $resolved = [];
    foreach ($nids as $nid) {
      $node = $nodes[$nid] ?? NULL;
      if (!$node) {
        continue;
      }
      foreach ($recordsByNid[(int) $nid] ?? [] as $record) {
        $langcode = (string) $record['langcode'];
        if (empty($requested[(int) $node->id()][$langcode]) || !$node->hasTranslation($langcode)) {
          continue;
        }
        $id = 'node:' . $node->id() . ':' . $langcode;
        $resolved[$id] = TRUE;
        $translation = $node->getTranslation($langcode);
        if (!$translation->isPublished() || !$translation->access('view', $anonymous)) {
          $this->exportOmitted('pages', $id);
          continue;
        }
        try {
          $this->accountSwitcher->switchTo($anonymous);
          try {
            $render = $this->entityTypeManager->getViewBuilder('node')->view($translation, 'full', $langcode);
            $html = (string) $this->renderer->renderInIsolation($render);
          }
          finally {
            $this->accountSwitcher->switchBack();
          }
          if ($converter->isNoIndex($html)) {
            $this->exportOmitted('pages', $id);
            continue;
          }
          $converted = $converter->convert($html);
          $content = trim((string) ($converted['content'] ?? ''));
          if ($content === '') {
            $this->exportOmitted('pages', $id);
            continue;
          }
          $translationUrls = [];
          foreach ($node->getTranslationLanguages() as $translationCode => $unused) {
            $translationUrls[$translationCode] = self::absolutePageUrl($siteHome, $aliases[(int) $node->id()][$translationCode] ?? '/node/' . $node->id());
          }
          $url = self::absolutePageUrl($siteHome, $aliases[(int) $node->id()][$langcode] ?? '/node/' . $node->id());
          $documents[] = self::pageDocument((string) $translation->id(), $langcode,
            $url, (string) $translation->label(),
            (int) $translation->getChangedTime(), $content, $translationUrls);
        }
        catch (\Throwable) {
          $this->exportFailed('pages', 'node:' . $node->id() . ':' . $langcode, 'render_failed');
        }
      }
    }
    foreach ($requested as $nid => $languages) {
      foreach ($languages as $langcode => $unused) {
        $id = 'node:' . $nid . ':' . $langcode;
        if (!isset($resolved[$id])) {
          $this->exportOmitted('pages', $id);
        }
      }
    }
    return $documents;
  }

  /**
   * Builds an absolute page URL from a site URL and path.
   */
  public static function absolutePageUrl(string $siteHome, string $path): string {
    return rtrim($siteHome, '/') . '/' . ltrim($path, '/');
  }

  /**
   * Creates a change marker for an indexed page.
   */
  public static function pageMarker(array $record): string {
    $markerFields = [
      'nid',
      'langcode',
      'title',
      'changed',
      'status',
      'type',
      'vid',
      'default_langcode',
      'alias',
      'translations',
      'references',
    ];
    $fields = array_intersect_key($record, array_flip($markerFields));
    return hash('sha256', json_encode($fields, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
  }

  /**
   * Builds change markers for selected Drupal path aliases.
   */
  private function pathAliasMarkers(array $nids): array {
    if (!$nids || !$this->database->schema()->tableExists('path_alias')) {
      return [];
    }
    $paths = array_map(static fn ($nid) => '/node/' . (int) $nid, $nids);
    $records = [];
    foreach (self::idBatches($paths) as $pathBatch) {
      $query = $this->database->select('path_alias', 'p')
        ->fields('p', ['path', 'langcode', 'alias', 'status', 'id'])
        ->condition('path', $pathBatch, 'IN')->condition('status', 1)->orderBy('id');
      $records = array_merge($records, $this->fetchAssociativeRows($query->execute()));
    }
    $aliases = [];
    foreach ($records as $record) {
      if (preg_match('#^/node/(\d+)$#', (string) $record['path'], $match)) {
        $aliases[(int) $match[1]][(string) $record['langcode']] = (string) $record['alias'];
      }
    }
    return $aliases;
  }

  /**
   * Builds change markers for referenced node fields.
   */
  private function nodeReferenceMarkers(array $nids): array {
    $result = [];
    foreach ($nids as $nid) {
      $result[(int) $nid] = ['values' => [], 'trustworthy' => TRUE];
    }
    try {
      $definitions = $this->entityFieldManager->getFieldStorageDefinitions('node');
      $database = $this->database;
      foreach ($definitions as $name => $definition) {
        if (!in_array($definition->getType(), ['entity_reference', 'entity_reference_revisions'], TRUE)) {
          continue;
        }
        $mapping = $this->entityTypeManager->getStorage('node')->getTableMapping();
        $columns = self::mappedReferenceColumns($mapping, $definition);
        if ($columns === NULL || !$database->schema()->tableExists($columns['table']) || !$database->schema()->fieldExists($columns['table'], $columns['target_id'])) {
          foreach ($result as &$item) {
            $item['trustworthy'] = FALSE;
          }
          unset($item);
          continue;
        }
        $rows = [];
        foreach (self::idBatches($nids) as $nidBatch) {
          $query = $database->select($columns['table'], 'r')->fields('r', ['entity_id', 'langcode'])->condition('entity_id', $nidBatch, 'IN')->orderBy('entity_id')->orderBy('delta');
          $query->addField('r', $columns['target_id'], 'target_id');
          if ($columns['target_revision_id'] !== NULL && $database->schema()->fieldExists($columns['table'], $columns['target_revision_id'])) {
            $query->addField('r', $columns['target_revision_id'], 'target_revision_id');
          }
          $rows = array_merge($rows, $this->fetchAssociativeRows($query->execute()));
        }
        $targetType = (string) $definition->getSetting('target_type');
        $entityType = $this->entityTypeManager->getDefinition($targetType, FALSE);
        $baseTable = $entityType ? $entityType->getDataTable() ?: $entityType->getBaseTable() : NULL;
        $idKey = $entityType ? $entityType->getKey('id') : NULL;
        $hasChanged = $baseTable && $database->schema()->fieldExists($baseTable, 'changed');
        foreach ($rows as $row) {
          $nid = (int) $row['entity_id'];
          $entry = [
            'field' => (string) $name,
            'target_id' => (string) $row['target_id'],
            'target_revision_id' => (string) ($row['target_revision_id'] ?? ''),
          ];
          if ($hasChanged && $idKey) {
            $entry['target_changed'] = (int) $database->select($baseTable, 't')->fields('t', ['changed'])->condition($idKey, $row['target_id'])->range(0, 1)->execute()->fetchField();
          }
          else {
            $result[$nid]['trustworthy'] = FALSE;
          }
          $result[$nid]['values'][] = $entry;
        }
      }
    }
    catch (\Throwable) {
      foreach ($result as &$row) {
        $row['trustworthy'] = FALSE;
      }
      unset($row);
    }
    return $result;
  }

  /**
   * Resolve logical reference columns to Drupal's physical field-table columns. */
  public static function mappedReferenceColumns($tableMapping, $definition): ?array {
    try {
      $table = $tableMapping->getFieldTableName($definition);
      $target = $tableMapping->getFieldColumnName($definition, 'target_id');
      $fieldColumns = method_exists($definition, 'getColumns') ? (array) $definition->getColumns() : [];
      $revision = array_key_exists('target_revision_id', $fieldColumns)
        ? $tableMapping->getFieldColumnName($definition, 'target_revision_id') : NULL;
      if (!is_string($table) || $table === '' || !is_string($target) || $target === '') {
        return NULL;
      }
      return [
        'table' => $table,
        'target_id' => $target,
        'target_revision_id' => is_string($revision) ? $revision : NULL,
      ];
    }
    catch (\Throwable) {
      return NULL;
    }
  }

  /**
   * Formats an exported Drupal page document.
   */
  public static function pageDocument(string $nid, string $langcode, string $url, string $title, int $changed, string $content, array $translations = []): array {
    $doc = [
      'id' => 'node:' . $nid . ':' . $langcode,
      'url' => $url,
      'title' => $title,
      'lang' => $langcode,
      'type' => 'page',
      'modified' => gmdate('c', $changed),
      'content' => $content,
    ];
    if (count($translations) > 1) {
      $doc['translations'] = $translations;
    }
    return $doc;
  }

  /**
   * Checks whether Drupal Commerce Product is enabled.
   */
  public function productsAvailable(): bool {
    return $this->moduleHandler->moduleExists('commerce_product');
  }

  /**
   * Builds the index of eligible Commerce products.
   */
  public function productIndex(): iterable {
    $this->exportBegin('products');
    if (!$this->productsAvailable()) {
      return [];
    }
    try {
      $storage = $this->entityTypeManager->getStorage('commerce_product');
      $anonymous = User::getAnonymousUser();
      $database = $this->database;
      $lastId = NULL;
      while (TRUE) {
        $query = $storage->getQuery()->accessCheck(FALSE)->condition('status', 1)->sort('product_id');
        if ($lastId !== NULL) {
          $query->condition('product_id', $lastId, '>');
        }
        $query->range(0, self::ID_BATCH_SIZE);
        $ids = array_values($query->execute());
        $batchCount = count($ids);
        if (!$batchCount) {
          return;
        }
        $lastId = end($ids);

        $loadedProducts = $storage->loadMultiple($ids);
        $publicLanguages = [];
        $defaultLanguages = [];
        foreach ($ids as $id) {
          $product = $loadedProducts[$id] ?? NULL;
          if (!$product instanceof ContentEntityInterface || !method_exists($product, 'getVariations') || !self::anonymousCanView($product, $anonymous)) {
            continue;
          }
          $defaultLangcode = (string) $product->getUntranslated()->language()->getId();
          $translations = self::publicProductTranslations($product, $defaultLangcode, $anonymous);
          if (!$translations) {
            continue;
          }
          $publicLanguages[(int) $id] = array_fill_keys(array_keys($translations), TRUE);
          $defaultLanguages[(int) $id] = $defaultLangcode;
        }
        if (!$publicLanguages) {
          if ($batchCount < self::ID_BATCH_SIZE) {
            return;
          }
          continue;
        }
        $ids = array_values(array_filter($ids, static fn ($id) => isset($publicLanguages[(int) $id])));

        $productRows = [];
        foreach (self::idBatches($ids) as $idBatch) {
          $query = $database->select('commerce_product_field_data', 'p')
            ->fields('p', ['product_id', 'langcode', 'title', 'changed', 'status', 'type', 'default_langcode'])
            ->condition('product_id', $idBatch, 'IN')->condition('status', 1)->orderBy('product_id')->orderBy('langcode');
          $productRows = array_merge($productRows, $this->fetchAssociativeRows($query->execute()));
        }
        $links = [];
        foreach (self::idBatches($ids) as $idBatch) {
          $query = $database->select('commerce_product__variations', 'v')
            ->fields('v', ['entity_id', 'langcode', 'delta', 'variations_target_id'])
            ->condition('entity_id', $idBatch, 'IN')->orderBy('entity_id')->orderBy('delta');
          $links = array_merge($links, $this->fetchAssociativeRows($query->execute()));
        }
        $links = array_values(array_filter($links, static fn ($link) => ($defaultLanguages[(int) $link['entity_id']] ?? NULL) === (string) $link['langcode']));
        $variationIds = array_values(array_unique(array_map(static fn ($row) => (int) $row['variations_target_id'], $links)));
        $variations = $this->productVariationMarkers($variationIds, $anonymous);
        $byProduct = [];
        foreach ($links as $link) {
          $variationId = (int) $link['variations_target_id'];
          $byProduct[(int) $link['entity_id']][] = $variationId;
        }
        $aliases = $this->productPathAliasMarkers($ids);
        $references = $this->productReferenceMarkers($ids);
        foreach ($productRows as $row) {
          $productId = (int) $row['product_id'];
          $langcode = (string) $row['langcode'];
          if (empty($publicLanguages[$productId][$langcode])) {
            continue;
          }
          $externalId = self::productDocumentId((string) $productId, $langcode, $defaultLanguages[$productId]);
          $markerRow = [
            'id' => $externalId,
            'langcode' => $langcode,
            'title' => (string) $row['title'],
            'changed' => (int) $row['changed'],
            'status' => (int) $row['status'],
            'type' => (string) $row['type'],
            'default_langcode' => (int) $row['default_langcode'],
            'alias' => $aliases[$productId][$langcode] ?? '/product/' . $productId,
            'references' => $references[$productId]['values'] ?? [],
            'variations' => self::productVariationMarkersForLanguage(
              $byProduct[$productId] ?? [],
              $variations,
              $langcode,
            ),
          ];
          $marker = !empty($references[$productId]['trustworthy']) ? self::productMarker($markerRow) : NULL;
          yield [
            'id' => $externalId,
            'marker' => $marker,
            'variation_ids' => array_map(static fn ($variation) => (string) $variation['variation_id'], $markerRow['variations']),
          ];
        }
        if ($batchCount < self::ID_BATCH_SIZE) {
          return;
        }
      }
    }
    catch (\Throwable) {
      $this->exportFailed('products', 'query', 'query_failed');
      return;
    }
  }

  /**
   * Exports selected Commerce products.
   */
  public function productDocumentsByIds(array $ids): iterable {
    return $this->productRowsForIds(count($ids), $ids);
  }

  /**
   * Creates a change marker for an indexed product.
   */
  public static function productMarker(array $row): string {
    return hash('sha256', json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
  }

  /**
   * Selects each linked variation's marker row for one product language.
   *
   * If a variation has no matching translation, its own default-language row
   * is used. A missing variation remains represented in the marker.
   *
   * @param array<int, int> $variationIds
   *   Linked variation IDs for the product.
   * @param array<int, array{rows: array<string, array>, default_langcode?: string}> $markers
   *   Variation marker rows grouped by variation ID and language.
   * @param string $langcode
   *   Product translation language.
   *
   * @return array<int, array>
   *   Marker rows for the requested product language.
   */
  public static function productVariationMarkersForLanguage(
    array $variationIds,
    array $markers,
    string $langcode,
  ): array {
    $result = [];
    foreach ($variationIds as $variationId) {
      $variationId = (int) $variationId;
      $variationMarkers = $markers[$variationId] ?? [];
      $rows = is_array($variationMarkers['rows'] ?? NULL) ? $variationMarkers['rows'] : [];
      $defaultLangcode = (string) ($variationMarkers['default_langcode'] ?? '');
      $row = $rows[$langcode] ?? NULL;
      if ($row === NULL && $defaultLangcode !== '') {
        $row = $rows[$defaultLangcode] ?? NULL;
      }
      $result[] = is_array($row) ? $row : [
        'variation_id' => $variationId,
        'missing' => TRUE,
      ];
    }
    return $result;
  }

  /**
   * Builds change markers for selected product aliases.
   */
  private function productPathAliasMarkers(array $productIds): array {
    $database = $this->database;
    if (!$productIds || !$database->schema()->tableExists('path_alias')) {
      return [];
    }
    $paths = array_map(static fn ($id) => '/product/' . (int) $id, $productIds);
    $records = [];
    foreach (self::idBatches($paths) as $pathBatch) {
      $query = $database->select('path_alias', 'p')
        ->fields('p', ['path', 'langcode', 'alias', 'status', 'id'])
        ->condition('path', $pathBatch, 'IN')->condition('status', 1)->orderBy('id');
      $records = array_merge($records, $this->fetchAssociativeRows($query->execute()));
    }
    $aliases = [];
    foreach ($records as $record) {
      if (preg_match('#^/product/(\d+)$#', (string) $record['path'], $match)) {
        $aliases[(int) $match[1]][(string) $record['langcode']] = (string) $record['alias'];
      }
    }
    return $aliases;
  }

  /**
   * Builds change markers for referenced product fields.
   */
  private function productReferenceMarkers(array $productIds): array {
    $result = [];
    foreach ($productIds as $productId) {
      $result[(int) $productId] = ['values' => [], 'trustworthy' => TRUE];
    }
    try {
      $definitions = $this->entityFieldManager->getFieldStorageDefinitions('commerce_product');
      $database = $this->database;
      foreach ($definitions as $name => $definition) {
        if (!in_array($definition->getType(), ['entity_reference', 'entity_reference_revisions'], TRUE)) {
          continue;
        }
        $storage = $this->entityTypeManager->getStorage('commerce_product');
        if (!$storage instanceof SqlContentEntityStorage) {
          foreach ($result as &$item) {
            $item['trustworthy'] = FALSE;
          }
          unset($item);

          return $result;
        }
        $mapping = $storage->getTableMapping();
        $columns = self::mappedReferenceColumns($mapping, $definition);
        if ($columns === NULL || !$database->schema()->tableExists($columns['table']) || !$database->schema()->fieldExists($columns['table'], $columns['target_id'])) {
          foreach ($result as &$item) {
            $item['trustworthy'] = FALSE;
          }
          unset($item);
          continue;
        }
        $rows = [];
        foreach (self::idBatches($productIds) as $productIdBatch) {
          $query = $database->select($columns['table'], 'r')->fields('r', ['entity_id', 'langcode'])->condition('entity_id', $productIdBatch, 'IN')->orderBy('entity_id')->orderBy('delta');
          $query->addField('r', $columns['target_id'], 'target_id');
          if ($columns['target_revision_id'] !== NULL && $database->schema()->fieldExists($columns['table'], $columns['target_revision_id'])) {
            $query->addField('r', $columns['target_revision_id'], 'target_revision_id');
          }
          $rows = array_merge($rows, $this->fetchAssociativeRows($query->execute()));
        }
        $targetType = (string) $definition->getSetting('target_type');
        $entityType = $this->entityTypeManager->getDefinition($targetType, FALSE);
        $baseTable = $entityType ? ($entityType->getDataTable() ?: $entityType->getBaseTable()) : NULL;
        $idKey = $entityType ? $entityType->getKey('id') : NULL;
        $hasChanged = $baseTable && $database->schema()->fieldExists($baseTable, 'changed');
        foreach ($rows as $row) {
          $productId = (int) $row['entity_id'];
          $entry = [
            'field' => (string) $name,
            'target_id' => (string) $row['target_id'],
            'target_revision_id' => (string) ($row['target_revision_id'] ?? ''),
          ];
          if ($hasChanged && $idKey) {
            $entry['target_changed'] = (int) $database->select($baseTable, 't')->fields('t', ['changed'])->condition($idKey, $row['target_id'])->range(0, 1)->execute()->fetchField();
          }
          else {
            $result[$productId]['trustworthy'] = FALSE;
          }
          $result[$productId]['values'][] = $entry;
        }
      }
    }
    catch (\Throwable) {
      foreach ($result as &$row) {
        $row['trustworthy'] = FALSE;
      }
      unset($row);
    }
    return $result;
  }

  /**
   * Builds marker rows for published, anonymously viewable Commerce variations.
   */
  private function productVariationMarkers(array $variationIds, $anonymous): array {
    if (!$variationIds) {
      return [];
    }
    $storage = $this->entityTypeManager->getStorage('commerce_product_variation');
    $result = [];
    foreach (self::idBatches(array_values(array_unique($variationIds))) as $variationIdBatch) {
      $entities = $storage->loadMultiple($variationIdBatch);
      $query = $this->database->select('commerce_product_variation_field_data', 'v')
        ->fields('v', [
          'variation_id',
          'langcode',
          'default_langcode',
          'sku',
          'price_number',
          'price_currency_code',
          'status',
          'changed',
        ])
        ->condition('variation_id', $variationIdBatch, 'IN')
        ->orderBy('variation_id')
        ->orderBy('langcode');
      foreach ($this->fetchAssociativeRows($query->execute()) as $row) {
        $variationId = (int) $row['variation_id'];
        $variation = $entities[$variationId] ?? NULL;
        if ((int) ($row['status'] ?? 0) !== 1 || !self::anonymousCanView($variation, $anonymous)) {
          continue;
        }
        $langcode = (string) $row['langcode'];
        $result[$variationId]['rows'][$langcode] = $row;
        if ((int) ($row['default_langcode'] ?? 0) === 1) {
          $result[$variationId]['default_langcode'] = $langcode;
        }
      }
    }
    return $result;
  }

  /**
   * Loads published Commerce products for synchronization.
   */
  public function productRows(int $cap): iterable {
    return $this->productRowsForIds($cap, []);
  }

  /**
   * Loads selected published Commerce products.
   */
  private function productRowsForIds(int $cap, array $filterIds): iterable {
    if (!$filterIds) {
      $this->exportBegin('products');
    }
    if (!$this->productsAvailable() || $cap < 1) {
      return;
    }
    $storage = $this->entityTypeManager->getStorage('commerce_product');
    $anonymous = User::getAnonymousUser();
    $converter = new HtmlToText();
    $requestedOrder = [];
    if ($filterIds) {
      $seen = [];
      foreach ($filterIds as $filterId) {
        $externalId = (string) $filterId;
        $parts = self::parseProductDocumentId($externalId);
        if ($parts === NULL) {
          $this->exportOmitted('products', $externalId);
          continue;
        }
        if (isset($seen[$externalId])) {
          continue;
        }
        $seen[$externalId] = TRUE;
        $requestedOrder[] = $externalId;
      }
      if (!$requestedOrder) {
        return;
      }

      // Build and yield selected documents in bounded chunks. This retains the
      // caller's order without keeping the whole catalog's document bodies in
      // memory while still batching entity queries and loads.
      foreach (array_chunk($requestedOrder, self::ID_BATCH_SIZE) as $requestedIdBatch) {
        $requestedBatchByProduct = [];
        foreach ($requestedIdBatch as $externalId) {
          $parts = self::parseProductDocumentId($externalId);
          if ($parts !== NULL) {
            $requestedBatchByProduct[(string) $parts['product_id']][] = [
              'id' => $externalId,
              'langcode' => $parts['langcode'],
            ];
          }
        }
        $documentsById = [];
        foreach ($this->commerceProductIdBatches($storage, array_keys($requestedBatchByProduct)) as $productIdBatch) {
          $products = $storage->loadMultiple($productIdBatch);
          foreach ($productIdBatch as $productId) {
            $product = $products[$productId] ?? NULL;
            if (!$product instanceof ContentEntityInterface || !method_exists($product, 'getVariations') || !self::anonymousCanView($product, $anonymous)) {
              continue;
            }
            $defaultLangcode = (string) $product->getUntranslated()->language()->getId();
            $translations = self::publicProductTranslations($product, $defaultLangcode, $anonymous);
            foreach ($requestedBatchByProduct[(string) $productId] ?? [] as $item) {
              $langcode = $item['langcode'] ?? $defaultLangcode;
              if (!isset($translations[$langcode]) || self::productDocumentId((string) $productId, $langcode, $defaultLangcode) !== $item['id']) {
                continue;
              }
              $documentsById[$item['id']] = $this->productDocumentForTranslation($translations[$langcode], $item['id'], $langcode, $converter, $anonymous);
            }
          }
        }
        foreach ($requestedIdBatch as $externalId) {
          if (isset($documentsById[$externalId])) {
            yield $documentsById[$externalId];
          }
          else {
            $this->exportOmitted('products', $externalId);
          }
        }
      }
      return;
    }
    $documentCount = 0;
    foreach ($this->commerceProductIdBatches($storage, []) as $productIdBatch) {
      $products = $storage->loadMultiple($productIdBatch);
      foreach ($productIdBatch as $productId) {
        $product = $products[$productId] ?? NULL;
        if (!$product instanceof ContentEntityInterface || !method_exists($product, 'getVariations')) {
          continue;
        }
        $productId = (string) $product->id();
        if (!self::anonymousCanView($product, $anonymous)) {
          $this->exportOmitted('products', $productId);
          continue;
        }
        $defaultLangcode = (string) $product->getUntranslated()->language()->getId();
        $translations = self::publicProductTranslations($product, $defaultLangcode, $anonymous);
        $langcodes = array_keys($translations);
        sort($langcodes, SORT_STRING);
        foreach ($langcodes as $langcode) {
          $externalId = self::productDocumentId($productId, $langcode, $defaultLangcode);
          yield $this->productDocumentForTranslation($translations[$langcode], $externalId, $langcode, $converter, $anonymous);
          if (++$documentCount >= $cap) {
            return;
          }
        }
      }
    }
  }

  /**
   * Returns published Commerce product IDs in bounded query batches.
   */
  private function commerceProductIdBatches($storage, array $filterIds): iterable {
    if ($filterIds) {
      foreach (self::idBatches($filterIds) as $filterBatch) {
        $query = $storage->getQuery()->accessCheck(FALSE)->condition('status', 1)->condition('product_id', $filterBatch, 'IN')->sort('product_id');
        $published = array_fill_keys(array_map('strval', array_values($query->execute())), TRUE);
        $ordered = array_values(array_filter($filterBatch, static fn ($id) => isset($published[(string) $id])));
        if ($ordered) {
          yield $ordered;
        }
      }
      return;
    }
    $lastId = NULL;
    while (TRUE) {
      $query = $storage->getQuery()->accessCheck(FALSE)->condition('status', 1)->sort('product_id');
      if ($lastId !== NULL) {
        $query->condition('product_id', $lastId, '>');
      }
      $query->range(0, self::ID_BATCH_SIZE);
      $ids = array_values($query->execute());
      if (!$ids) {
        return;
      }
      yield $ids;
      $lastId = end($ids);
      if (count($ids) < self::ID_BATCH_SIZE) {
        return;
      }
    }
  }

  /**
   * Builds a product document from one already checked language translation.
   */
  private function productDocumentForTranslation($translation, string $externalId, string $langcode, HtmlToText $converter, $anonymous): array {
    $variations = [];
    foreach ($translation->getVariations() as $variation) {
      if ((method_exists($variation, 'isPublished') && !$variation->isPublished()) || !self::anonymousCanView($variation, $anonymous)) {
        continue;
      }
      $variations[] = self::variationRow($variation);
    }
    $body = self::fieldText($translation, ['body', 'description']);
    $converted = $body !== '' ? $converter->convert($body) : ['content' => ''];
    $url = '';
    try {
      $url = $translation->toUrl('canonical', ['absolute' => TRUE])->toString();
    }
    catch (\Throwable) {
    }
    return self::productDocument([
      'id' => $externalId,
      'title' => (string) $translation->label(),
      'url' => $url,
      'lang' => $langcode,
      'price' => $variations[0]['price'] ?? NULL,
      'currency' => $variations[0]['currency'] ?? NULL,
      'sku' => $variations[0]['sku'] ?? NULL,
      'short_text' => self::fieldText($translation, ['summary', 'field_summary']),
      'description' => (string) ($converted['content'] ?? ''),
      'modified_at' => gmdate('c', (int) $translation->getChangedTime()),
      'variations' => $variations,
      'categories' => self::taxonomyLabels($translation, 'category'),
      'tags' => self::taxonomyLabels($translation, 'tag'),
    ]);
  }

  /**
   * Formats an exported Commerce product document.
   */
  public static function productDocument(array $row): array {
    return [
      'id' => (string) ($row['id'] ?? ''),
      'sku' => $row['sku'] ?? NULL,
      'title' => (string) ($row['title'] ?? ''),
      'url' => (string) ($row['url'] ?? ''),
      'lang' => (string) ($row['lang'] ?? 'en'),
      'price' => $row['price'] ?? NULL,
      'regular_price' => $row['price'] ?? NULL,
      'sale_price' => NULL,
      'currency' => $row['currency'] ?? NULL,
      'stock_status' => 'unknown',
      'stock_qty' => NULL,
      'categories' => array_values((array) ($row['categories'] ?? [])),
      'tags' => array_values((array) ($row['tags'] ?? [])),
      'attributes' => [],
      'image_url' => NULL,
      'short_text' => (string) ($row['short_text'] ?? ''),
      'description' => (string) ($row['description'] ?? ''),
      'modified_at' => (string) ($row['modified_at'] ?? gmdate('c')),
      'variations' => array_values((array) ($row['variations'] ?? [])),
    ];
  }

  /**
   * Checks view access using the anonymous account context. */
  public static function anonymousCanView($entity, $anonymous): bool {
    try {
      return is_object($entity) && method_exists($entity, 'access') && $entity->access('view', $anonymous) === TRUE;
    }
    catch (\Throwable) {
      return FALSE;
    }
  }

  /**
   * Returns the unique catalog ID for one Drupal Commerce language version.
   */
  public static function productDocumentId(string $productId, string $langcode, string $defaultLangcode): string {
    return $langcode === $defaultLangcode ? $productId : $productId . ':' . $langcode;
  }

  /**
   * Parses a catalog product ID into an entity and optional language.
   */
  private static function parseProductDocumentId(string $externalId): ?array {
    if (!preg_match('/^(\d+)(?::([A-Za-z0-9_-]+))?$/D', $externalId, $matches)) {
      return NULL;
    }
    return [
      'product_id' => (int) $matches[1],
      'langcode' => $matches[2] ?? NULL,
    ];
  }

  /**
   * Returns published, anonymously viewable product translations.
   */
  private static function publicProductTranslations($product, string $defaultLangcode, $anonymous): array {
    $translations = [];
    foreach ($product->getTranslationLanguages() as $langcode => $language) {
      $langcode = (string) $langcode;
      if (!self::productLanguageSelected($langcode, $defaultLangcode) || !$product->hasTranslation($langcode)) {
        continue;
      }
      $translation = $product->getTranslation($langcode);
      if (!$translation instanceof EntityChangedInterface || !method_exists($translation, 'getVariations')) {
        continue;
      }
      if ((method_exists($translation, 'isPublished') && !$translation->isPublished()) || !self::anonymousCanView($translation, $anonymous)) {
        continue;
      }
      $translations[$langcode] = $translation;
    }
    return $translations;
  }

  /**
   * Checks whether a product language has a supported unique catalog ID.
   */
  public static function productLanguageSelected(string $langcode, string $defaultLangcode): bool {
    $pattern = '/^[A-Za-z0-9_-]+$/D';
    return preg_match($pattern, $langcode) === 1 && preg_match($pattern, $defaultLangcode) === 1;
  }

  /**
   * Normalizes the configured content type selection.
   */
  public function sanitizePageSources(array $input): array {
    $requested = $input['bundles'] ?? [];
    if (!is_array($requested)) {
      return ['bundles' => []];
    }
    $available = $this->entityTypeManager->getStorage('node_type')->loadMultiple();
    $bundles = [];
    foreach ($requested as $bundle) {
      $bundle = (string) $bundle;
      if (isset($available[$bundle]) && preg_match('/^[a-z0-9_]{1,32}$/', $bundle)) {
        $bundles[] = $bundle;
      }
    }
    return ['bundles' => array_values(array_unique($bundles))];
  }

  /**
   * Invalidates caches for the public widget.
   */
  private function invalidateWidget(): void {
    $this->cacheTagsInvalidator->invalidateTags(['needtome_ai_chat', 'needtome_ai_chat_widget']);
  }

  /**
   * Returns the current Drush site URL when available.
   */
  private function drushUri(): string {
    if (class_exists('\Drush\Drush')) {
      try {
        $uri = Drush::config()->get('options.uri');
        if (is_string($uri) && $uri !== '') {
          return $uri;
        }
      }
      catch (\Throwable) {
      }
    }
    return '';
  }

  /**
   * Validates and normalizes an absolute site URL.
   */
  private static function normalizeSiteUrl(string $url): string {
    $parts = parse_url($url);
    if (
      !is_array($parts)
      || empty($parts['scheme'])
      || empty($parts['host'])
      || isset($parts['user'])
      || isset($parts['pass'])
      || isset($parts['query'])
      || isset($parts['fragment'])
      || !in_array(strtolower($parts['scheme']), ['http', 'https'], TRUE)
    ) {
      throw new \RuntimeException('The configured Drupal site URL must be an absolute HTTP or HTTPS URL without credentials, query, or fragment.');
    }
    return rtrim($url, '/');
  }

  /**
   * Converts Drupal's default query result objects to associative rows.
   *
   * @return array<int, array<string, mixed>>
   *   The result rows.
   */
  private function fetchAssociativeRows(StatementInterface $statement): array {
    return array_map(static fn ($row): array => (array) $row, $statement->fetchAll());
  }

  /**
   * Splits identifiers into bounded, order-preserving database batches.
   */
  private static function idBatches(array $ids): \Generator {
    $count = count($ids);
    for ($offset = 0; $offset < $count; $offset += self::ID_BATCH_SIZE) {
      yield array_slice($ids, $offset, self::ID_BATCH_SIZE);
    }
  }

  /**
   * Formats a Commerce product variation row.
   */
  private static function variationRow($variation): array {
    $price = NULL;
    $currency = NULL;
    if (method_exists($variation, 'getPrice') && $variation->getPrice()) {
      $priceObject = $variation->getPrice();
      $price = method_exists($priceObject, 'getNumber') ? (string) $priceObject->getNumber() : NULL;
      $currency = method_exists($priceObject, 'getCurrencyCode') ? (string) $priceObject->getCurrencyCode() : NULL;
    }
    return [
      'id' => (string) $variation->id(),
      'sku' => method_exists($variation, 'getSku') ? (string) $variation->getSku() : '',
      'title' => (string) $variation->label(),
      'price' => $price,
      'regular_price' => $price,
      'sale_price' => NULL,
      'currency' => $currency,
      'stock_status' => 'unknown',
      'attributes' => [],
    ];
  }

  /**
   * Extracts readable text from the selected entity fields.
   */
  private static function fieldText($entity, array $names): string {
    foreach ($names as $name) {
      if (!$entity->hasField($name) || $entity->get($name)->isEmpty()) {
        continue;
      }
      $item = $entity->get($name)->first();
      $value = $item->value ?? $item->summary ?? '';
      if (is_string($value) && trim($value) !== '') {
        return trim($value);
      }
    }
    return '';
  }

  /**
   * Returns matching taxonomy labels for an entity.
   */
  private static function taxonomyLabels($entity, string $needle): array {
    $labels = [];
    foreach ($entity->getFieldDefinitions() as $name => $definition) {
      if ($definition->getType() !== 'entity_reference' || stripos((string) $name, $needle) === FALSE || $definition->getSetting('target_type') !== 'taxonomy_term' || !$entity->hasField($name)) {
        continue;
      }
      foreach ($entity->get($name)->referencedEntities() as $term) {
        $labels[] = (string) $term->label();
      }
    }
    return array_values(array_unique($labels));
  }

}
