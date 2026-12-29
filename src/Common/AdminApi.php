<?php

namespace Drupal\needtome_ai_chat\Common;

/**
 * Provides the AdminApi shared functionality.
 */
class AdminApi {
  /**
   * Stores the host value.
   *
   * @var mixed
   */
  private $host;
  /**
   * Stores the siteHost value.
   *
   * @var mixed
   */
  private $siteHost;
  /**
   * Stores the oauth value.
   *
   * @var mixed
   */
  private $oauth;
  /**
   * Stores the kra value.
   *
   * @var mixed
   */
  private $kra;
  /**
   * Stores the sync value.
   *
   * @var mixed
   */
  private $sync;
  /**
   * Stores the baseSync value.
   *
   * @var mixed
   */
  private $baseSync;
  /**
   * Stores the rules value.
   *
   * @var mixed
   */
  private $rules;
  /**
   * Stores the limiter value.
   *
   * @var mixed
   */
  private $limiter;

  /**
   * Constructs the AdminApi instance.
   */
  public function __construct(Host $host, OAuth $oauth, KraClient $kra, SyncEngine $sync, ProxyRules $rules, RateLimiter $limiter) {
    $this->host = $host;
    $this->siteHost = $host;
    $this->oauth = $oauth;
    $this->kra = $kra;
    $this->sync = $sync;
    $this->baseSync = $sync;
    $this->rules = $rules;
    $this->limiter = $limiter;
  }

  /**
   * Performs the handle operation.
   */
  public function handle(AdminRequest $request): AdminResponse {
    $this->host = $this->siteHost;
    $this->sync = $this->baseSync;
    if (!$request->allowed) {
      return $this->json(['error' => 'forbidden'], 403);
    }
    $route = trim(ltrim($request->route, '/'), '/');
    $methods = [
      'state' => 'GET', 'batch' => 'POST', 'api' => 'POST', 'icon' => 'POST', 'connect' => 'GET', 'callback' => 'GET',
      'disconnect' => 'POST', 'link' => 'POST', 'settings' => 'POST', 'sync' => 'POST', 'sync/status' => 'GET',
      'chats/add' => 'POST', 'chats/remove' => 'POST', 'key' => 'POST',
    ];
    // A host may require POST (and so the CSRF check) for routes that other
    // platforms serve with GET: an optional method, the others are unchanged.
    if (method_exists($this->siteHost, 'postOnlyRoutes')) {
      foreach ($this->siteHost->postOnlyRoutes() as $name) {
        if (isset($methods[$name])) {
          $methods[$name] = 'POST';
        }
      }
    }
    if (!isset($methods[$route])) {
      return $this->json(['error' => 'not_found'], 404);
    }
    if ($request->method !== $methods[$route]) {
      return $this->json(['error' => 'method_not_allowed'], 405);
    }
    if (($request->method !== 'GET' || $route === 'sync/status') && !$request->csrfValid) {
      return $this->json(['error' => 'csrf'], 403);
    }
    $limit = $route === 'icon' ? 1024 * 1024 + 4096 : 65536;
    if ($this->requestLength($request) > $limit) {
      return $this->json(['error' => 'body_too_large'], 413);
    }
    $registry = new ChatRegistry($this->siteHost);
    $perChat = ['batch', 'api', 'icon', 'link', 'settings', 'sync', 'sync/status', 'chats/remove', 'key'];
    $requestedChat = NULL;
    if (isset($request->json['chat']) && is_string($request->json['chat'])) {
      $requestedChat = $request->json['chat'];
    }
    elseif (isset($request->query['chat']) && is_string($request->query['chat'])) {
      $requestedChat = $request->query['chat'];
    }
    if ($route === 'state' && $requestedChat === NULL) {
      $requestedChat = $registry->ids()[0] ?? NULL;
    }
    if (in_array($route, $perChat, TRUE) && $requestedChat === NULL) {
      return $this->json(['error' => 'chat_required'], 422);
    }
    if ($requestedChat !== NULL) {
      $scoped = $registry->scoped($requestedChat);
      if (!$scoped) {
        return $this->json(['error' => 'unknown_chat'], 404);
      }
      $this->host = $scoped;
      $this->sync = $this->baseSync->forHost($scoped);
    }
    if (!$this->limiter->hit('all', 120, 60)) {
      return $this->json(['error' => 'rate_limit', 'retry_after' => 60], 429);
    }
    if ($route === 'api' && isset($request->json['path']) && $this->rules->normalizePath((string) $request->json['path']) === 'plugin/assistant/ask' && !$this->limiter->hit('assistant-ask', 20, 60)) {
      return $this->json(['error' => 'rate_limit', 'retry_after' => 60], 429);
    }
    if ($route === 'icon' && !$this->limiter->hit('icon', 10, 60)) {
      return $this->json(['error' => 'rate_limit', 'retry_after' => 60], 429);
    }
    switch ($route) {
      case 'state':

        return $this->json($this->state());

      case 'batch':

        return $this->batch($request);

      case 'api':

        return $this->api($request);

      case 'icon':

        return $this->icon($request);

      case 'connect':
        try {
          return new AdminResponse(302, NULL, $this->oauth->beginAuthorization());
        }
        catch (\Throwable $exception) {
          return new AdminResponse(302, NULL, $this->host->adminPageUrl(['needtome_ai_chat_error' => 'connect_failed']));
        }
      case 'callback':

        return $this->callback($request);

      case 'disconnect':
        $this->oauth->disconnect();
        $this->clearScreenCache();
        return $this->json(['connected' => FALSE]);

      case 'link':

        return $this->link($request);

      case 'settings':

        return $this->settings($request);

      case 'sync':

        return $this->sync($request);

      case 'sync/status':

        return $this->syncStatus();

      case 'chats/add':

        return $this->addChat();

      case 'chats/remove':

        return $this->removeChat((string) $requestedChat);

      case 'key':

        return $this->saveKey($request, (string) $requestedChat);
    }
  }

  /**
   * Performs the mountConfig operation.
   */
  public function mountConfig(string $endpoint, string $csrfHeader, string $csrfToken, ?string $scheduleUrl = NULL, ?string $adminLocale = NULL): array {
    $base = rtrim($this->host->base(), '/');
    $config = [
      'endpoint' => $endpoint,
      'csrf' => ['header' => $csrfHeader, 'token' => $csrfToken],
      'lang' => $this->host->adminLanguage(),
      'platform' => $this->host->platform(),
      'version' => $this->host->version(),
      'widgetBase' => $base,
      'panelBase' => $base . '/panel',
    ];
    if (is_string($scheduleUrl) && $scheduleUrl !== '') {
      $config['scheduleUrl'] = $scheduleUrl;
    }
    // The raw CMS admin locale is used by the shared UI to open the text tab.
    if (is_string($adminLocale) && preg_match('/^[A-Za-z]{2,3}(?:[-_][A-Za-z0-9]{2,8})*$/D', $adminLocale) === 1) {
      $config['adminLocale'] = $adminLocale;
    }
    return $config;
  }

  /**
   * Performs the state operation.
   */
  private function state(): array {
    $this->adoptManualKey();
    $currentChat = $this->host instanceof ScopedHost ? $this->host->chatId() : NULL;
    $registry = new ChatRegistry($this->siteHost);
    $chats = [];
    foreach ($registry->ids() as $id) {
      $chat = $registry->scoped($id);
      if (!$chat) {
        continue;
      }
      $chats[] = [
        'id' => $id,
        'name' => (string) $chat->settingGet('chat_name', ''),
        'key' => $chat->settingGet('widget_key'),
        'chat_id' => (int) $chat->settingGet('chat_id', 0),
        'linked' => (int) $chat->settingGet('chat_id', 0) > 0,
      ];
    }
    $widget = $this->host->settingGet('widget_options', []);
    $widget = is_array($widget) ? $widget : [];
    $widgetState = array_intersect_key($widget, array_flip([
      'theme', 'color', 'position', 'load', 'delay', 'scheme', 'colors', 'mount', 'height',
      'siteOffsetX', 'siteOffsetY', 'pages_mode', 'pages', 'voice', 'rating', 'privacy_url', 'stack_order', 'stack', 'greet_popup',
    ]));
    $widgetState['enabled'] = (bool) ($widget['enabled'] ?? FALSE);
    if (!array_key_exists('greet_popup', $widgetState) || $widgetState['greet_popup'] === NULL) {
      $widgetState['greet_popup'] = (bool) $this->host->settingGet('remote_greet_popup', FALSE);
    }
    $widgetState['key'] = $this->host->settingGet('widget_key');
    $keyCheck = $this->currentSetupKeyCheck($widgetState['key']);
    if (is_array($keyCheck)) {
      $widgetState['key_check'] = array_intersect_key(
        $keyCheck,
        array_flip(['ok', 'name', 'setup_required', 'status', 'unreachable']),
      );
    }
    $syncState = $this->host->settingGet('sync_state', []);
    $syncState = is_array($syncState) ? $syncState : [];
    $syncOptions = $this->host->settingGet('sync_options', []);
    $syncOptions = is_array($syncOptions) ? $syncOptions : [];
    $pages = isset($syncOptions['pages']) && is_array($syncOptions['pages']) ? $syncOptions['pages'] : [];
    $products = isset($syncOptions['products']) && is_array($syncOptions['products']) ? $syncOptions['products'] : [];
    return [
      'connected' => $this->oauth->tokens() !== NULL,
      'platform' => $this->host->platform(),
      'version' => $this->host->version(),
      'lang' => $this->host->adminLanguage(),
      'site' => [
        'host' => $this->host->siteHost(),
        'home' => rtrim($this->host->siteHome(), '/'),
      ],
      'chat_id' => $this->host->settingGet('chat_id'),
      'current_chat' => $currentChat,
      'chats' => $chats,
      'chat_name' => $this->host->settingGet('chat_name', ''),
      'key_only' => (bool) $this->host->settingGet('widget_key') && (int) $this->host->settingGet('chat_id', 0) < 1,
      'widget' => $widgetState,
      'sync' => [
        'pages' => [
          'enabled' => array_key_exists('enabled', $pages) ? (bool) $pages['enabled'] : TRUE,
          'sources' => $this->host->pageSources(),
        ],
        'products' => [
          'enabled' => (bool) ($products['enabled'] ?? FALSE),
          'available' => $this->host->productsAvailable(),
        ],
        'last_run' => $syncState['last_run'] ?? NULL,
        'last_success' => $syncState['last_success'] ?? NULL,
        'next_run' => $syncState['next_run'] ?? NULL,
        'running' => (bool) ($syncState['running'] ?? FALSE),
        'error' => $syncState['error'] ?? NULL,
        'job_id' => $syncState['manual_job_id'] ?? NULL,
        'job_status' => $syncState['manual_job_status'] ?? NULL,
        'job_next_run' => $syncState['manual_job_next_run'] ?? NULL,
      ],
      'account' => $this->host->settingGet('account'),
    ];
  }

  /**
   * Performs the currentSetupKeyCheck operation.
   */
  private function currentSetupKeyCheck($key): ?array {
    if (!is_string($key) || !preg_match('/^wk_[A-Za-z0-9]{24}$/', $key)) {
      return NULL;
    }
    $cacheKey = $this->setupKeyCheckCacheKey($key);
    $check = $this->host->cacheGet($cacheKey);
    if (is_array($check)) {
      return $check;
    }
    try {
      $check = $this->kra->checkWidgetKey($key, $this->host->adminLanguage());
    }
    catch (\Throwable $ignored) {
      $check = ['status' => 0, 'ok' => FALSE, 'name' => '', 'setup_required' => FALSE];
    }
    $status = (int) ($check['status'] ?? 0);
    $check['unreachable'] = $status === 0 || $status >= 500;
    $check = array_intersect_key($check, array_flip(['ok', 'name', 'setup_required', 'status', 'unreachable']));
    $this->host->cacheSet($cacheKey, $check, 300);
    return $check;
  }

  /**
   * Performs the setupKeyCheckCacheKey operation.
   */
  private function setupKeyCheckCacheKey(string $key): string {
    return 'setup-key-check:' . sha1($this->host->siteHome() . '|' . $this->host->adminLanguage() . '|' . $key);
  }

  /**
   * Link a manually entered public key after OAuth only when this host identifies one matching chat. */

  /**
   * Performs the adoptManualKey operation.
   */
  private function adoptManualKey(): void {
    $key = $this->host->settingGet('widget_key');
    if ($this->oauth->tokens() === NULL || $this->host->settingGet('chat_id') || !is_string($key) || !preg_match('/^wk_[A-Za-z0-9]{24}$/', $key)) {
      return;
    }
    $attemptKey = 'manual-key-adopt:' . sha1($this->host->siteHost());
    if ($this->host->cacheGet($attemptKey) === TRUE) {
      return;
    }
    $this->host->cacheSet($attemptKey, TRUE, 600);

    $me = $this->kra->request('GET', 'plugin/me');
    if ($me['status'] < 200 || $me['status'] >= 300 || !is_array($me['body'])) {
      return;
    }
    $this->host->settingPut('account', $me['body']['account'] ?? []);
    if (array_key_exists('widget_version', $me['body'])) {
      $this->host->settingPut('widget_version', $me['body']['widget_version']);
    }
    $host = $this->host->siteHost();
    $matching = array_values(array_filter($me['body']['chats'] ?? [], static function ($chat) use ($host): bool {
        return is_array($chat) && filter_var($chat['id'] ?? NULL, FILTER_VALIDATE_INT) && in_array($host, is_array($chat['site_domains'] ?? NULL) ? $chat['site_domains'] : [], TRUE);
    }));
    if (count($matching) !== 1) {
      return;
    }

    $chatId = (int) $matching[0]['id'];
    $link = $this->kra->request('POST', 'plugin/link', [], ['chat_id' => $chatId, 'site' => $host]);
    $linkedKey = $link['body']['key'] ?? NULL;
    if ($link['status'] < 200 || $link['status'] >= 300 || !is_string($linkedKey) || !hash_equals($key, $linkedKey)) {
      return;
    }
    $this->host->settingPut('chat_id', $chatId);
    $this->host->settingForget('widget_key_check');
    $this->clearScreenCache();
  }

  /**
   * Performs the batch operation.
   */
  private function batch(AdminRequest $request): AdminResponse {
    $input = is_array($request->json) ? $request->json : [];
    $blocks = isset($input['blocks']) && is_array($input['blocks']) ? array_values(array_unique(array_map('strval', $input['blocks']))) : [];
    if (!$blocks || count($blocks) > 8 || count(array_diff($blocks, ProxyRules::BLOCKS)) > 0) {
      return $this->json(['error' => 'not_allowed'], 403);
    }
    $unlinkedBlocks = array_diff($blocks, ['me', 'assistant']) === [];
    $allowUnlinked = (int) $this->host->settingGet('chat_id', 0) < 1 && !$this->host->settingGet('widget_key') && $unlinkedBlocks;
    $query = $this->proxyQuery(isset($input['query']) && is_array($input['query']) ? $input['query'] : [], $allowUnlinked);
    if ($query === NULL) {
      return $this->json(['error' => 'not_allowed'], 403);
    }
    $results = [];
    $missing = [];
    foreach ($blocks as $block) {
      $key = $this->screenCacheKey($block, $query);
      $cached = in_array($block, ProxyRules::CACHED_BLOCKS, TRUE) ? $this->host->cacheGet($key) : NULL;
      if (is_array($cached) && isset($cached['status'])) {
        $results[$block] = $cached;
      }
      else {
        $missing[] = $block;
      }
    }
    if ($missing) {
      $remote = $this->kra->screen($query + [
        'blocks' => implode(',', $missing),
      ]);
      // kra.name answers /plugin/screen with a blocks envelope. The results
      // envelope and bare map remain supported for older servers.
      // Preserve every returned block status and body when unwrapping.
      $remoteBody = is_array($remote['body']) ? $remote['body'] : [];
      $remoteResults = isset($remoteBody['blocks']) && is_array($remoteBody['blocks'])
        ? $remoteBody['blocks']
        : (isset($remoteBody['results']) && is_array($remoteBody['results'])
          ? $remoteBody['results']
          : $remoteBody);
      foreach ($missing as $block) {
        $result = isset($remoteResults[$block]) && is_array($remoteResults[$block])
          ? $remoteResults[$block]
          : ['status' => $remote['status'], 'body' => $remote['body']];
        $results[$block] = ['status' => (int) ($result['status'] ?? $remote['status']), 'body' => $result['body'] ?? []];
        if ($block === 'me' && $results[$block]['status'] >= 200 && $results[$block]['status'] < 300) {
          $body = $results[$block]['body'];
          if (is_array($body)) {
            $this->host->settingPut('account', $body['account'] ?? []);
            if (isset($body['widget_version'])) {
              $this->host->settingPut('widget_version', $body['widget_version']);
            }
          }
        }
        if (in_array($block, ProxyRules::CACHED_BLOCKS, TRUE) && $remote['status'] >= 200 && $remote['status'] < 300) {
          $key = $this->screenCacheKey($block, $query);
          $this->host->cacheSet($key, $results[$block], 60);
          $this->indexScreenCache($key);
        }
      }
    }
    return $this->json(['results' => $results]);
  }

  /**
   * Performs the api operation.
   */
  private function api(AdminRequest $request): AdminResponse {
    $input = is_array($request->json) ? $request->json : [];
    $method = strtoupper((string) ($input['method'] ?? ''));
    $path = $this->rules->normalizePath((string) ($input['path'] ?? ''));
    if ($path === NULL || !$this->rules->allows($method, $path)) {
      return $this->json(['error' => 'not_allowed'], 403);
    }
    $assistant = $this->rules->isAssistantPath($path);
    $query = $this->proxyQuery(isset($input['query']) && is_array($input['query']) ? $input['query'] : [], $assistant);
    if ($query === NULL) {
      return $this->json(['error' => 'not_allowed'], 403);
    }
    $body = isset($input['body']) && is_array($input['body']) ? $input['body'] : [];
    if ($assistant) {
      if (isset($query['chat_id'])) {
        $body['chat_id'] = $query['chat_id'];
      }
      else {
        unset($body['chat_id']);
      }
      if (!isset($body['lang'])) {
        $body['lang'] = $query['lang'];
      }
    }
    if ($path === 'plugin/chat' && $method === 'PATCH') {
      $body = $this->boundChatSettings($body);
    }
    $bodySize = strlen((string) json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    if ($bodySize > 65536) {
      return $this->json(['error' => 'body_too_large'], 413);
    }
    $result = $this->kra->request($method, $path, $query, $method === 'GET' ? NULL : $body);
    if ($result['status'] >= 200 && $result['status'] < 300 && $method !== 'GET') {
      $this->clearScreenCache();
    }
    return $this->json(['status' => $result['status'], 'body' => $result['body']]);
  }

  /**
   * Performs the boundChatSettings operation.
   */
  private function boundChatSettings(array $body): array {
    if (isset($body['languages']) && is_array($body['languages'])) {
      $body['languages'] = array_slice($body['languages'], 0, 20);
    }
    elseif (isset($body['languages']) && is_string($body['languages'])) {
      $body['languages'] = implode(', ', array_slice(array_map('trim', explode(',', $body['languages'])), 0, 20));
    }
    if (isset($body['texts']) && is_array($body['texts'])) {
      $body['texts'] = array_slice($body['texts'], 0, 20, TRUE);
      foreach ($body['texts'] as &$text) {
        if (is_array($text) && isset($text['suggestions']) && is_array($text['suggestions'])) {
          $text['suggestions'] = array_slice($text['suggestions'], 0, 10);
        }
      }
      unset($text);
    }
    return $body;
  }

  /**
   * Performs the icon operation.
   */
  private function icon(AdminRequest $request): AdminResponse {
    $file = $request->file;
    if (!is_array($file) || !empty($file['error']) || !isset($file['bytes']) || !is_string($file['bytes']) || (int) ($file['size'] ?? strlen($file['bytes'])) > 1024 * 1024) {
      return $this->json(['error' => 'invalid_image'], 422);
    }
    $chatId = (int) $this->host->settingGet('chat_id', 0);
    if ($chatId < 1) {
      return $this->json(['error' => 'not_linked'], 422);
    }
    $result = $this->kra->uploadIcon($file['bytes'], (string) ($file['name'] ?? 'upload'), $chatId, $this->host->adminLanguage());
    if ($result['status'] >= 200 && $result['status'] < 300) {
      $this->clearScreenCache();
    }
    return $this->json(['status' => $result['status'], 'body' => $result['body']]);
  }

  /**
   * Performs the callback operation.
   */
  private function callback(AdminRequest $request): AdminResponse {
    if (!empty($request->query['error'])) {
      return new AdminResponse(302, NULL, $this->host->adminPageUrl(['needtome_ai_chat_error' => 'failed']));
    }
    try {
      $this->oauth->completeAuthorization((string) ($request->query['state'] ?? ''), (string) ($request->query['code'] ?? ''));
      return new AdminResponse(302, NULL, $this->host->adminPageUrl(['needtome_ai_chat_connected' => 1]));
    }
    catch (\Throwable $exception) {
      $notice = $exception instanceof OAuthException && $exception->status === 403 ? 'state' : 'failed';
      return new AdminResponse(302, NULL, $this->host->adminPageUrl(['needtome_ai_chat_error' => $notice]));
    }
  }

  /**
   * Performs the link operation.
   */
  private function link(AdminRequest $request): AdminResponse {
    $input = is_array($request->json) ? $request->json : [];
    $ids = isset($input['chat_ids']) && is_array($input['chat_ids']) ? $input['chat_ids'] : [$input['chat_id'] ?? NULL];
    $ids = array_values(array_unique(array_map('intval', $ids)));
    if (!$ids || count($ids) > 50 || count(array_filter($ids, static function ($id) {
      return $id > 0;
    })) !== count($ids)) {
      return $this->json(['error' => 'invalid_chat'], 422);
    }
    $registry = new ChatRegistry($this->siteHost);
    $currentId = $this->host instanceof ScopedHost
      ? $this->host->chatId()
      : '';
    // «Add chat» never selects the current chat; save only a linked chat.
    $adding = !empty($input['new']);
    $replaceCurrent = !empty($input['replace_current']) && !$adding && $currentId !== '';
    if ($replaceCurrent && count($ids) > 1) {
      return $this->json(['error' => 'invalid_chat'], 422);
    }
    $results = [];
    $succeeded = FALSE;
    foreach ($ids as $remoteId) {
      $boundLocalId = $registry->findByRemoteId($remoteId);
      if ($replaceCurrent && $boundLocalId !== NULL && $boundLocalId === $currentId) {
        $key = $this->host->settingGet('widget_key');
        $results[] = [
          'chat_id' => $remoteId, 'local_chat' => $currentId, 'status' => 200,
          'body' => ['key' => is_string($key) ? $key : ''], 'preserved' => TRUE,
          'changed' => FALSE, 'unchanged' => TRUE,
        ];
        continue;
      }
      $moveFrom = NULL;
      if ($boundLocalId !== NULL && $boundLocalId !== $currentId) {
        if (!$replaceCurrent || empty($input['confirm_move'])) {
          return $this->chatOnOtherTab($registry, $boundLocalId);
        }
        $moveFrom = $boundLocalId;
      }
      $localId = $moveFrom !== NULL ? $currentId : $boundLocalId;
      $alreadyLinked = $boundLocalId !== NULL && $moveFrom === NULL;
      $rebind = $moveFrom !== NULL;
      $preserve = $alreadyLinked || $moveFrom !== NULL;
      $currentRemote = (int) $this->host->settingGet('chat_id', 0);
      if ($localId === NULL && !$adding && $currentId !== ''
        && (!empty($input['replace_current']) || $currentRemote < 1)) {
        // «Change chat» replaces this tab's destination. An unlinked tab gets
        // its first binding. Both paths clear destination-specific state.
        $localId = $currentId;
        $rebind = TRUE;
        $preserve = TRUE;
      }
      $result = $this->kra->request('POST', 'plugin/link', [], [
        'chat_id' => $remoteId,
        'site' => $this->siteHost->siteHost(),
      ]);
      $body = is_array($result['body'] ?? NULL) ? $result['body'] : [];
      $key = $body['key'] ?? NULL;
      if ($result['status'] >= 200 && $result['status'] < 300 && is_string($key) && preg_match('/^wk_[A-Za-z0-9]{24}$/', $key)) {
        if (!$alreadyLinked) {
          if ($localId === NULL) {
            $localId = $registry->add();
          }
          if (!is_string($localId)) {
            $results[] = ['chat_id' => $remoteId, 'status' => 409, 'body' => ['error' => 'registry_busy']];
            continue;
          }
          $chatName = (string) ($body['name'] ?? ($body['chat']['name'] ?? ''));
          $saved = $moveFrom !== NULL
                        ? $registry->moveBinding($moveFrom, $localId, $key, $remoteId, $chatName)
                        : $registry->saveKey($localId, $key, $remoteId, $chatName, $rebind);
          if (!in_array($saved, ['saved', 'same', 'moved'], TRUE)) {
            if ($saved === 'stale') {
              $nowBound = $registry->findByRemoteId($remoteId);
              if ($nowBound !== NULL && $nowBound !== $currentId) {
                return $this->chatOnOtherTab($registry, $nowBound);
              }
            }
            $results[] = [
              'chat_id' => $remoteId,
              'local_chat' => $localId,
              'status' => 409,
              'body' => ['error' => $saved === 'duplicate' ? 'duplicate_key' : $saved],
            ];
            continue;
          }
          $target = $registry->scoped($localId);
          if ($target) {
            $target->settingForget('widget_key_check');
            $target->settingPut('widget_link', $body);
            $chatResponse = $this->kra->request('GET', 'plugin/chat', [
              'chat_id' => $remoteId,
              'lang' => $this->siteHost->adminLanguage(),
            ]);
            $remoteChat = $chatResponse['body']['chat'] ?? NULL;
            if ($chatResponse['status'] >= 200 && $chatResponse['status'] < 300 && is_array($remoteChat)) {
              if (isset($remoteChat['name']) && is_scalar($remoteChat['name'])) {
                $target->settingPut('chat_name', (string) $remoteChat['name']);
              }
              if (array_key_exists('greet_popup', $remoteChat)) {
                $target->settingPut('remote_greet_popup', (bool) $remoteChat['greet_popup']);
              }
            }
          }
          $preserve = TRUE;
        }
        $succeeded = TRUE;
      }
      $results[] = [
        'chat_id' => $remoteId,
        'local_chat' => $localId,
        'status' => (int) $result['status'],
        'body' => $body,
        'preserved' => $preserve,
        'changed' => !$alreadyLinked,
      ];
    }
    if ($succeeded) {
      $me = $this->kra->request('GET', 'plugin/me');
      if ($me['status'] >= 200 && $me['status'] < 300 && is_array($me['body'])) {
        $this->siteHost->settingPut('account', $me['body']['account'] ?? []);
        if (array_key_exists('widget_version', $me['body'])) {
          $this->siteHost->settingPut('widget_version', $me['body']['widget_version']);
        }
      }
      $this->clearScreenCache();
    }
    if (count($results) === 1) {
      return $this->json($results[0] + ['results' => $results]);
    }
    return $this->json(['results' => $results, 'linked' => $succeeded]);
  }

  /**
   * Performs the chatOnOtherTab operation.
   */
  private function chatOnOtherTab(ChatRegistry $registry, string $otherId): AdminResponse {
    $other = $registry->scoped($otherId);
    $name = $other ? trim((string) $other->settingGet('chat_name', '')) : '';
    if ($name === '') {
      $name = $otherId;
    }
    $messages = [
          // cspell:disable
      'ru' => 'Этот чат уже подключён на другой вкладке сайта. Подтвердите перенос, чтобы закрыть ту вкладку.',
      'en' => 'This chat is already connected on another site tab. Confirm the move to close that tab.',
      'uk' => 'Цей чат уже підключено на іншій вкладці сайту. Підтвердьте перенесення, щоб закрити ту вкладку.',
          // cspell:enable
    ];
    $language = $this->siteHost->adminLanguage();
    return $this->json([
      'error' => 'chat_on_other_tab', 'code' => 'chat_on_other_tab',
      'other_tab_id' => $otherId, 'other_tab_name' => $name,
      'message' => $messages[$language] ?? $messages['en'],
    ], 409);
  }

  /**
   * Performs the addChat operation.
   */
  private function addChat(): AdminResponse {
    $id = (new ChatRegistry($this->siteHost))->add();
    return $id === NULL ? $this->json(['error' => 'registry_busy'], 409) : $this->json(['added' => TRUE, 'chat' => $id]);
  }

  /**
   * Performs the removeChat operation.
   */
  private function removeChat(string $id): AdminResponse {
    $result = (new ChatRegistry($this->siteHost))->remove($id);
    if ($result === 'unknown') {
      return $this->json(['error' => 'unknown_chat'], 404);
    }
    if ($result !== 'removed') {
      return $this->json(['error' => $result], 409);
    }
    return $this->json(['removed' => TRUE, 'chats' => (new ChatRegistry($this->siteHost))->ids()]);
  }

  /**
   * Performs the saveKey operation.
   */
  private function saveKey(AdminRequest $request, string $id): AdminResponse {
    $input = is_array($request->json) ? $request->json : [];
    $key = trim((string) ($input['key'] ?? ''));
    if ($key !== '' && !preg_match('/^wk_[A-Za-z0-9]{24}$/', $key)) {
      return $this->json(['error' => 'invalid_chat_key'], 422);
    }
    if ($key !== '') {
      try {
        $check = $this->kra->checkWidgetKey($key, $this->siteHost->adminLanguage());
      }
      catch (\Throwable $ignored) {
        $check = ['status' => 0, 'ok' => FALSE, 'unreachable' => TRUE];
      }
      if (empty($check['ok'])) {
        $unavailable = (int) ($check['status'] ?? 0) === 0 || (int) ($check['status'] ?? 0) >= 500;
        return $this->json(['error' => $unavailable ? 'key_check_unavailable' : 'invalid_chat_key'], $unavailable ? 503 : 422);
      }
    }
    $registry = new ChatRegistry($this->siteHost);
    if (!empty($input['new'])) {
      // «Add chat»: the record appears only now, with its checked key
      if ($key === '') {
        return $this->json(['error' => 'invalid_chat_key'], 422);
      }
      if ($registry->findByKey($key) !== NULL) {
        return $this->json(['error' => 'duplicate_key'], 422);
      }
      $id = $registry->add();
      $scoped = $id === NULL ? NULL : $registry->scoped($id);
      if (!$scoped) {
        return $this->json(['error' => 'registry_busy'], 409);
      }
      $this->host = $scoped;
      $this->sync = $this->baseSync->forHost($scoped);
    }
    $saved = $registry->saveKey($id, $key);
    if (!empty($input['new']) && !in_array($saved, ['saved', 'same'], TRUE)) {
      $registry->remove($id);
    }
    if ($saved === 'duplicate') {
      return $this->json(['error' => 'duplicate_key'], 422);
    }
    if ($saved === 'unknown') {
      return $this->json(['error' => 'unknown_chat'], 404);
    }
    if (!in_array($saved, ['saved', 'same'], TRUE)) {
      return $this->json(['error' => $saved], 409);
    }
    if ($key === '') {
      $this->host->settingForget('widget_key_check');
    }
    else {
      $check = array_intersect_key($check, array_flip(['ok', 'name', 'setup_required', 'status']));
      $this->host->settingPut('widget_key_check', $check);
      $this->host->cacheSet($this->setupKeyCheckCacheKey($key), $check, 300);
    }
    $this->clearScreenCache();
    return $this->json(['saved' => TRUE, 'state' => $this->state()]);
  }

  /**
   * Performs the settings operation.
   */
  private function settings(AdminRequest $request): AdminResponse {
    $input = is_array($request->json) ? $request->json : [];
    // A stale sync form rejects the full request; nothing is saved.
    if (isset($input['sync']) && ($input['for_key'] ?? NULL) !== (string) $this->host->settingGet('widget_key', '')) {
      return $this->json(['error' => 'stale_form'], 409);
    }
    $storedWidget = $this->host->settingGet('widget_options', []);
    $storedWidget = is_array($storedWidget) ? $storedWidget : [];
    if (isset($input['widget']) && is_array($input['widget'])) {
      $widget = $input['widget'];
      $keyCheck = NULL;
      if (array_key_exists('key', $widget)) {
        $key = trim((string) $widget['key']);
        if ($key !== '' && !preg_match('/^wk_[A-Za-z0-9]{24}$/', $key)) {
          return $this->json(['error' => 'invalid_chat_key'], 422);
        }
        $registry = new ChatRegistry($this->siteHost);
        if ($key !== '' && $registry->findByKey($key, $this->host->chatId()) !== NULL) {
          return $this->json(['error' => 'duplicate_key'], 422);
        }
        try {
          $keyCheck = $key !== '' ? $this->kra->checkWidgetKey($key, $this->host->adminLanguage()) : NULL;
        }
        catch (\Throwable $ignored) {
          $keyCheck = ['status' => 0, 'ok' => FALSE, 'name' => '', 'setup_required' => FALSE, 'unreachable' => TRUE];
        }
        if ($key !== '' && empty($keyCheck['ok'])) {
          $unavailable = (int) ($keyCheck['status'] ?? 0) === 0 || (int) ($keyCheck['status'] ?? 0) >= 500;
          return $this->json(['error' => $unavailable ? 'key_check_unavailable' : 'invalid_chat_key'], $unavailable ? 503 : 422);
        }
        $savedKey = $registry->saveKey($this->host->chatId(), $key);
        if ($savedKey === 'duplicate') {
          return $this->json(['error' => 'duplicate_key'], 422);
        }
        if ($savedKey === 'unknown') {
          return $this->json(['error' => 'unknown_chat'], 404);
        }
        if (!in_array($savedKey, ['saved', 'same'], TRUE)) {
          return $this->json(['error' => $savedKey], 409);
        }
        $storedWidget = $this->host->settingGet('widget_options', []);
        $storedWidget = is_array($storedWidget) ? $storedWidget : [];
        if (is_array($keyCheck)) {
          $keyCheck['unreachable'] = FALSE;
          $this->host->settingPut('widget_key_check', $keyCheck);
          $this->host->cacheSet($this->setupKeyCheckCacheKey($key), $keyCheck, 300);
        }
        else {
          $this->host->settingForget('widget_key_check');
        }
        if ($key === '') {
          $storedWidget['enabled'] = FALSE;
        }
      }
      if (array_key_exists('enabled', $widget)) {
        $storedWidget['enabled'] = $this->boolValue($widget['enabled']) && (bool) $this->host->settingGet('widget_key');
      }
      if (in_array($widget['theme'] ?? NULL, ['classic', 'bar', 'panel', 'inline'], TRUE)) {
        $storedWidget['theme'] = $widget['theme'];
      }
      if (preg_match('/^#[0-9a-f]{6}$/i', (string) ($widget['color'] ?? ''))) {
        $storedWidget['color'] = strtolower((string) $widget['color']);
      }
      if (in_array($widget['position'] ?? NULL, ['left', 'right'], TRUE)) {
        $storedWidget['position'] = $widget['position'];
      }
      if (in_array($widget['scheme'] ?? NULL, ['', 'light', 'dim', 'dark', 'auto'], TRUE)) {
        $storedWidget['scheme'] = $widget['scheme'];
      }
      if (in_array($widget['load'] ?? NULL, ['immediate', 'interaction', 'delay'], TRUE)) {
        $storedWidget['load'] = $widget['load'];
      }
      elseif (!isset($storedWidget['load'])) {
        $storedWidget['load'] = 'interaction';
      }
      $rawDelay = $widget['delay'] ?? 5;
      $delay = is_scalar($rawDelay) && preg_match('/^-?\\d+$/', trim((string) $rawDelay)) ? (int) $rawDelay : 5;
      $storedWidget['delay'] = max(1, min(120, $delay));
      if (in_array($widget['pages_mode'] ?? NULL, ['all', 'only', 'except'], TRUE)) {
        $storedWidget['pages_mode'] = $widget['pages_mode'];
      }
      if (isset($widget['pages']) && is_string($widget['pages'])) {
        $storedWidget['pages'] = implode("\n", $this->normalizePageRules($widget['pages']));
      }
      foreach (['siteOffsetX', 'siteOffsetY'] as $offset) {
        if (array_key_exists($offset, $widget)) {
          $value = trim((string) $widget[$offset]);
          $storedWidget[$offset] = preg_match('/^-?\\d{1,3}$/', $value) ? (string) max(-300, min(300, (int) $value)) : '';
        }
      }
      foreach (['voice', 'rating'] as $toggle) {
        if (array_key_exists($toggle, $widget)) {
          $storedWidget[$toggle] = $this->boolValue($widget[$toggle]);
        }
      }
      if (isset($widget['privacy_url'])
        && is_string($widget['privacy_url'])
        && filter_var($widget['privacy_url'], FILTER_VALIDATE_URL)
        && in_array(strtolower((string) parse_url($widget['privacy_url'], PHP_URL_SCHEME)), ['http', 'https'], TRUE)) {
        $storedWidget['privacy_url'] = $widget['privacy_url'];
      }
      if (isset($widget['colors']) && is_array($widget['colors'])) {
        $colors = isset($storedWidget['colors']) && is_array($storedWidget['colors']) ? $storedWidget['colors'] : [];
        foreach ($widget['colors'] as $name => $hex) {
          if (!preg_match('/^[a-z_]{1,32}$/', (string) $name)) {
            continue;
          }
          if ($name === 'accent_text' && is_string($hex) && in_array($hex, ['auto', 'light', 'dark'], TRUE)) {
            $colors[$name] = $hex;
          }
          elseif (is_string($hex) && preg_match('/^#[0-9a-f]{6}$/i', $hex)) {
            $colors[$name] = strtolower($hex);
          }
          elseif ($hex === NULL || $hex === '') {
            unset($colors[$name]);
          }
        }
        $storedWidget['colors'] = $colors;
      }
      if (isset($widget['mount']) && is_string($widget['mount']) && preg_match('/^[.]?[A-Za-z][A-Za-z0-9_-]{0,63}$/', $widget['mount'])) {
        $storedWidget['mount'] = $widget['mount'];
      }
      if (isset($widget['height']) && preg_match('/^\d{2,4}$/', (string) $widget['height'])) {
        $height = (int) $widget['height'];
        if ($height >= 100 && $height <= 1200) {
          $storedWidget['height'] = $height;
        }
      }
      if (array_key_exists('stack_order', $widget) && filter_var($widget['stack_order'], FILTER_VALIDATE_INT) !== FALSE) {
        $storedWidget['stack_order'] = max(0, min(100, (int) $widget['stack_order']));
      }
      foreach (['stack', 'greet_popup'] as $multiToggle) {
        if (array_key_exists($multiToggle, $widget)) {
          $storedWidget[$multiToggle] = $this->boolValue($widget[$multiToggle]);
        }
      }
      $this->host->settingPut('widget_options', $storedWidget);
    }
    if (isset($input['sync']) && is_array($input['sync'])) {
      $sync = $input['sync'];
      $saved = $this->host->settingGet('sync_options', []);
      $saved = is_array($saved) ? $saved : [];
      $pages = isset($saved['pages']) && is_array($saved['pages']) ? $saved['pages'] : [];
      if (isset($sync['pages']) && is_array($sync['pages'])) {
        if (array_key_exists('enabled', $sync['pages'])) {
          $pages['enabled'] = $this->boolValue($sync['pages']['enabled']);
        }
        if (isset($sync['pages']['sources']) && is_array($sync['pages']['sources'])) {
          $pages['sources'] = $this->host->sanitizePageSources($sync['pages']['sources']);
        }
      }
      $saved['pages'] = $pages;
      if (isset($sync['products']) && is_array($sync['products']) && array_key_exists('enabled', $sync['products'])) {
        $saved['products'] = ['enabled' => $this->host->productsAvailable() && $this->boolValue($sync['products']['enabled'])];
      }
      $this->host->settingPut('sync_options', $saved);
    }
    $this->clearScreenCache();
    return $this->json(['saved' => TRUE, 'state' => $this->state(), 'key_check' => $keyCheck ?? NULL]);
  }

  /**
   * Performs the normalizePageRules operation.
   */
  private function normalizePageRules(string $raw): array {
    $rules = [];
    foreach (preg_split('/\\r\\n|\\r|\\n/', $raw) as $line) {
      $line = trim(strip_tags($line));
      if ($line === '') {
        continue;
      }
      if (preg_match('#^https?://#i', $line)) {
        $path = parse_url($line, PHP_URL_PATH);
        $line = is_string($path) && $path !== '' ? $path : '/';
      }
      if ($line[0] !== '/') {
        $line = '/' . $line;
      }
      $line = rawurldecode($line);
      $line = (string) preg_replace('#[^\\p{L}\\p{N}\\p{M}/_\\-.*~+]#u', '', $line);
      if ($line !== '' && !in_array($line, $rules, TRUE)) {
        if (function_exists('mb_substr')) {
          $line = mb_substr($line, 0, 300, 'UTF-8');
        }
        elseif (function_exists('iconv_substr')) {
          $part = @iconv_substr($line, 0, 300, 'UTF-8');
          if ($part !== FALSE) {
            $line = $part;
          }
        }
        $rules[] = $line;
      }
      if (count($rules) >= 200) {
        break;
      }
    }
    return $rules;
  }

  /**
   * Performs the sync operation.
   */
  private function sync(AdminRequest $request): AdminResponse {
    $input = is_array($request->json) ? $request->json : [];
    $scope = (string) ($input['scope'] ?? '');
    if (!in_array($scope, ['pages', 'products', 'all'], TRUE)) {
      return $this->json(['error' => 'invalid_scope'], 422);
    }
    $pages = in_array($scope, ['pages', 'all'], TRUE);
    $products = in_array($scope, ['products', 'all'], TRUE);
    $lock = 'manual-sync-enqueue:' . sha1($this->host->siteHome());
    if (!$this->host->lockAcquire($lock, 30)) {
      $state = $this->host->settingGet('sync_state', []);
      $state = is_array($state) ? $state : [];
      if ($this->activeManualJob($state)) {
        return $this->activeJobResponse($state);
      }
      return $this->json(['error' => 'sync_busy'], 409);
    }
    try {
      $state = $this->host->settingGet('sync_state', []);
      $state = is_array($state) ? $state : [];
      if ($this->activeManualJob($state)) {
        return $this->activeJobResponse($state);
      }
      $requestId = bin2hex(random_bytes(16));
      $requestData = ['id' => $requestId, 'scope' => $scope, 'pages' => $pages, 'products' => $products,
        'force' => TRUE, 'requested_at' => gmdate('c'), 'next_attempt_at' => NULL];
      $state['manual_request'] = $requestData;
      $state['manual_job_id'] = $requestId;
      $state['manual_job_status'] = 'queued';
      $state['manual_job_next_run'] = NULL;
      $state['manual_job_error'] = NULL;
      $state['manual_job_progress'] = NULL;
      $state['manual_job_summary'] = NULL;
      $state['manual_job_finished_at'] = NULL;
      $state['running'] = FALSE;
      $this->host->settingPut('sync_state', $state);
      // Drupal can enqueue directly. Other adapters consume the durable request
      // from cron or Task Scheduler.
      $this->host->enqueueSync(['manual' => TRUE, 'job_id' => $requestId]);
      return $this->json(['started' => TRUE, 'job_id' => $requestId, 'job_status' => 'queued']);
    }
    finally {
      $this->host->lockRelease($lock);
    }
  }

  /**
   * Performs the syncStatus operation.
   */
  private function syncStatus(): AdminResponse {
    $syncState = $this->host->settingGet('sync_state', []);
    $syncState = is_array($syncState) ? $syncState : [];
    $request = $syncState['manual_request'] ?? NULL;
    $jobStatus = (string) ($syncState['manual_job_status'] ?? '');
    if (is_array($request) && in_array($jobStatus, ['queued', 'retry_scheduled'], TRUE)) {
      $retryAt = isset($request['next_attempt_at']) ? strtotime((string) $request['next_attempt_at']) : FALSE;
      $requestedAt = isset($request['requested_at']) ? strtotime((string) $request['requested_at']) : FALSE;
      $due = $retryAt !== FALSE ? $retryAt <= time() : ($requestedAt !== FALSE && $requestedAt <= time() - 5);
      if ($due) {
        $this->sync->runManualSlice(20);
        $syncState = $this->host->settingGet('sync_state', []);
        $syncState = is_array($syncState) ? $syncState : [];
        $jobStatus = (string) ($syncState['manual_job_status'] ?? '');
      }
    }
    $chatId = $this->host->settingGet('chat_id');
    $cacheKey = 'sync-status:' . sha1($this->host->siteHome() . '|' . $chatId . '|' . (string) ($syncState['manual_job_id'] ?? '') . '|' . (string) ($syncState['manual_job_finished_at'] ?? ''));
    $isActive = in_array($jobStatus, ['queued', 'running', 'retry_scheduled'], TRUE);
    $result = $this->host->cacheGet($cacheKey);
    if ($isActive) {
      $result = ['site' => NULL, 'knowledge' => NULL, 'products' => NULL, 'status_pending' => TRUE];
    }
    elseif ((int) $chatId < 1) {
      $result = ['connected' => FALSE, 'key_only' => (bool) $this->host->settingGet('widget_key')];
    }
    elseif (!is_array($result)) {
      $key = $this->host->settingGet('widget_key');
      if (!is_string($key) || !preg_match('/^wk_[A-Za-z0-9]{24}$/', $key)) {
        $result = ['connected' => FALSE];
      }
      else {
        $site = rtrim($this->host->siteHome(), '/');
        $chatContext = ['site' => $site, 'lang' => $this->host->adminLanguage()];
        $chatContext['chat_id'] = (int) $chatId;
        $status = $this->kra->siteKnowledge($key, 'status', 'GET', $chatContext);
        $products = NULL;
        $options = $this->host->settingGet('sync_options', []);
        if (is_array($options) && !empty($options['products']['enabled']) && $this->host->productsAvailable()) {
          $products = $this->kra->siteKnowledge($key, 'products/status', 'GET', $chatContext);
        }
        // The UI reads docs, chars, indexing, and last_sync_at from site.
        // The wrappers remain for existing callers.
        $result = [
          'site' => ($status['status'] >= 200 && $status['status'] < 300 && is_array($status['body'])) ? $status['body'] : [],
          'knowledge' => $status,
          'products' => $products,
        ];
      }
      $this->host->cacheSet($cacheKey, $result, 15);
      $this->indexScreenCache($cacheKey);
    }
    $result['sync_job'] = [
      'id' => $syncState['manual_job_id'] ?? NULL,
      'status' => $syncState['manual_job_status'] ?? NULL,
      'next_run' => $syncState['manual_job_next_run'] ?? NULL,
      'error' => $syncState['manual_job_error'] ?? NULL,
      'progress' => $syncState['manual_job_progress'] ?? NULL,
      'result' => $syncState['manual_job_summary'] ?? NULL,
      'finished_at' => $syncState['manual_job_finished_at'] ?? NULL,
    ];
    $result['last_success'] = $syncState['last_success'] ?? NULL;
    return $this->json($result);
  }

  /**
   * Performs the activeManualJob operation.
   */
  private function activeManualJob(array $state): bool {
    return !empty($state['manual_job_id'])
      && in_array((string) ($state['manual_job_status'] ?? ''), ['queued', 'running', 'retry_scheduled'], TRUE);
  }

  /**
   * Performs the activeJobResponse operation.
   */
  private function activeJobResponse(array $state): AdminResponse {
    return $this->json(['started' => FALSE, 'active' => TRUE, 'job_id' => (string) ($state['manual_job_id'] ?? ''),
      'job_status' => (string) ($state['manual_job_status'] ?? 'queued')]);
  }

  /**
   * Performs the proxyQuery operation.
   */
  private function proxyQuery(array $query, bool $allowUnlinked = FALSE): ?array {
    if (!$this->rules->queryAllowed($query)) {
      return NULL;
    }
    $chatId = (int) $this->host->settingGet('chat_id', 0);
    if ($chatId < 1) {
      if (!$allowUnlinked || array_key_exists('chat_id', $query)) {
        return NULL;
      }
    }
    $query = array_filter($query, function ($value) {
      return is_scalar($value) && (string) $value !== '';
    });
    if ($chatId > 0) {
      $query['chat_id'] = $chatId;
    }
    if (!isset($query['lang'])) {
      $query['lang'] = $this->host->adminLanguage();
    }
    return $query;
  }

  /**
   * Performs the screenCacheKey operation.
   */
  private function screenCacheKey(string $block, array $query): string {
    ksort($query);
    return 'screen:' . sha1($this->host->siteHome() . '|' . $block . '|' . json_encode($query, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
  }

  /**
   * Performs the indexScreenCache operation.
   */
  private function indexScreenCache(string $key): void {
    $indexKey = 'screen-cache-index:' . sha1($this->host->siteHome());
    $keys = $this->host->cacheGet($indexKey);
    $keys = is_array($keys) ? $keys : [];
    $keys[] = $key;
    $this->host->cacheSet($indexKey, array_values(array_unique($keys)), 120);
  }

  /**
   * Performs the clearScreenCache operation.
   */
  private function clearScreenCache(): void {
    $indexKey = 'screen-cache-index:' . sha1($this->host->siteHome());
    $keys = $this->host->cacheGet($indexKey);
    if (is_array($keys)) {
      foreach ($keys as $key) {
        $this->host->cacheDelete((string) $key);
      }
    }
    $this->host->cacheDelete($indexKey);
  }

  /**
   * Performs the requestLength operation.
   */
  private function requestLength(AdminRequest $request): int {
    $length = $request->rawLength;
    if ($length === 0 && is_array($request->json)) {
      $encoded = json_encode($request->json, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
      $length = is_string($encoded) ? strlen($encoded) : 0;
    }
    return $length;
  }

  /**
   * Performs the boolValue operation.
   */
  private function boolValue($value): bool {
    if (is_string($value)) {
      return in_array(strtolower($value), ['1', 'true', 'yes', 'on'], TRUE);
    }
    return (bool) $value;
  }

  /**
   * Performs the json operation.
   */
  private function json(array $body, int $status = 200): AdminResponse {
    return new AdminResponse($status, $body);
  }

}
