<?php

namespace Drupal\needtome_ai_chat\Common;

/**
 * Provides the WidgetTag shared functionality.
 */
class WidgetTag {

  /**
   * Per-chat settings the storefront widget reads.
   */
  const WIDGET_KEYS = ['widget_key', 'widget_options', 'remote_greet_popup'];

  /**
   * Performs the options operation.
   */
  public function options(Host $host, string $lang, ?string $requestUri = NULL): ?array {
    $base = $host instanceof ScopedHost ? $host->baseHost() : $host;
    if (!method_exists($base, 'preloadSettings')) {
      return $this->collect($host, $lang, $requestUri);
    }
    try {
      // One query for a single chat, two when more chats are registered.
      $base->preloadSettings(array_merge(['chat_registry', 'site_home', 'base', 'widget_version'], self::WIDGET_KEYS));
      $more = [];
      foreach ((new ChatRegistry($base))->ids() as $id) {
        if ($id !== 'chat1') {
          foreach (self::WIDGET_KEYS as $key) {
            $more[] = 'chat:' . $id . ':' . $key;
          }
        }
      }
      if ($more) {
        $base->preloadSettings($more);
      }
      return $this->collect($host, $lang, $requestUri);
    }
    finally {
      $base->releaseSettings();
    }
  }

  /**
   * Builds the options of every chat shown on this page.
   */
  private function collect(Host $host, string $lang, ?string $requestUri): ?array {
    $registry = new ChatRegistry($host instanceof ScopedHost ? $host->baseHost() : $host);
    $ids = $host instanceof ScopedHost ? [$host->chatId()] : $registry->ids();
    $chats = [];
    foreach ($ids as $id) {
      $chat = $host instanceof ScopedHost ? $host : $registry->scoped($id);
      if (!$chat || !$chat->registered()) {
        continue;
      }
      $options = $this->singleOptions($chat, $lang, $requestUri);
      if ($options !== NULL) {
        $chats[] = $options;
      }
    }
    if (!$chats) {
      return NULL;
    }
    usort($chats, static function (array $a, array $b): int {
      return (int) ($a['stack_order'] ?? 0) <=> (int) ($b['stack_order'] ?? 0);
    });
    $base = rtrim($host->base(), '/');
    $version = $host->settingGet('widget_version') ?: gmdate('Ymd');
    if (count($chats) === 1) {
      // Preserve fields used by cached loaders and include the new chats array.
      return array_merge($chats[0], ['base' => $base, 'widget_version' => $version, 'chats' => $chats]);
    }
    return [
      'base' => $base,
      'lang' => $chats[0]['lang'],
      'widget_version' => $version,
      'chats' => $chats,
    ];
  }

  /**
   * Performs the singleOptions operation.
   */
  private function singleOptions(ScopedHost $host, string $lang, ?string $requestUri): ?array {
    $key = $host->settingGet('widget_key');
    if (!is_string($key) || !preg_match('/^wk_[A-Za-z0-9]{24}$/', $key)) {
      return NULL;
    }
    $stored = $host->settingGet('widget_options', []);
    $stored = is_array($stored) ? $stored : [];
    if (!(bool) ($stored['enabled'] ?? FALSE) || !$this->pageAllowed($host, $stored, $requestUri)) {
      return NULL;
    }
    $defaults = [
      'theme' => 'classic',
      'color' => '#4f46e5',
      'position' => 'right',
      'load' => 'interaction',
      'delay' => 5,
    ];
    $options = array_replace($defaults, $stored);
    $options['key'] = $key;
    $options['base'] = rtrim($host->base(), '/');
    $options['lang'] = in_array(strtolower($lang), ['ru', 'en', 'uk'], TRUE) ? strtolower($lang) : 'auto';
    unset($options['widgetVersion'], $options['widget_version']);
    $options['widget_version'] = $host->settingGet('widget_version') ?: gmdate('Ymd');
    $options['stack_order'] = max(0, (int) ($stored['stack_order'] ?? 0));
    $options['stack'] = !array_key_exists('stack', $stored) || (bool) $stored['stack'];
    $localGreeting = $stored['greet_popup'] ?? NULL;
    $options['greet_popup'] = $localGreeting === NULL ? (bool) $host->settingGet('remote_greet_popup', FALSE) : (bool) $localGreeting;
    if (isset($stored['privacy_url'])) {
      $options['privacyUrl'] = $stored['privacy_url'];
    }
    if (isset($stored['siteOffsetX'])) {
      $options['offset_x'] = $stored['siteOffsetX'];
    }
    if (isset($stored['siteOffsetY'])) {
      $options['offset_y'] = $stored['siteOffsetY'];
    }
    unset($options['pages'], $options['pages_mode'], $options['privacy_url'], $options['enabled'], $options['chat_id'], $options['chat_name'], $options['sync']);
    return $options;
  }

  /**
   * Performs the pageAllowed operation.
   */
  private function pageAllowed(Host $host, array $options, ?string $requestUri): bool {
    $mode = (string) ($options['pages_mode'] ?? 'all');
    if ($mode === 'all') {
      return TRUE;
    }
    $rules = is_array($options['pages'] ?? NULL) ? $options['pages'] : preg_split('/\\r\\n|\\r|\\n/', (string) ($options['pages'] ?? ''));
    $requestUri = $requestUri ?? '/';
    $path = (string) preg_replace('#^[a-z][a-z0-9+.\\-]*://[^/?\\#]*#i', '', $requestUri);
    $path = (string) strtok($path, '?#');
    if ($path === '' || $path[0] !== '/') {
      $path = '/' . $path;
    }
    $homePath = (string) (parse_url($host->siteHome(), PHP_URL_PATH) ?: '/');
    $homePath = rtrim($homePath, '/');
    if ($homePath !== '' && ($path === $homePath || strpos($path, $homePath . '/') === 0)) {
      $path = substr($path, strlen($homePath)) ?: '/';
    }
    $normalize = static function (string $value): string {
      $value = rawurldecode($value);
      return $value === '/' ? '/' : rtrim($value, '/');
    };
    $path = $normalize($path);
    $hit = FALSE;
    foreach ($rules as $rule) {
      if (!is_string($rule) || trim($rule) === '') {
        continue;
      }
      $pattern = '#^' . str_replace('\\*', '.*', preg_quote($normalize($rule), '#')) . '$#iu';
      if (@preg_match($pattern, $path) === 1) {
        $hit = TRUE;
        break;
      }
    }
    return $mode === 'only' ? $hit : !$hit;
  }

  /**
   * Performs the render operation.
   */
  public function render(Host $host, string $loaderUrl, string $lang, ?string $nonce = NULL, ?string $requestUri = NULL): string {
    $options = $this->options($host, $lang, $requestUri);
    if ($options === NULL) {
      return '';
    }
    $json = json_encode($options, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if (!is_string($json)) {
      return '';
    }
    $src = htmlspecialchars($loaderUrl, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $attribute = htmlspecialchars($json, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $nonceAttribute = is_string($nonce) && $nonce !== '' ? ' nonce="' . htmlspecialchars($nonce, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '"' : '';
    return '<script src="' . $src . '" data-aiworker-chat-options="' . $attribute . '" defer' . $nonceAttribute . '></script>';
  }

  /**
   * Performs the cspSources operation.
   */
  public function cspSources(string $base): array {
    $origin = $this->origin($base);
    $base = rtrim($base, '/') . '/';
    return [
      'script-src' => ["'self'", $base],
      'connect-src' => [$base],
      'img-src' => [$origin, 'blob:'],
      'trusted-types' => ['aiworker-chat', 'aiworker-chat-loader'],
    ];
  }

  /**
   * Performs the cspHeader operation.
   */
  public function cspHeader(string $base): string {
    $sources = $this->cspSources($base);
    $parts = [];
    foreach ($sources as $directive => $values) {
      $parts[] = $directive . ' ' . implode(' ', $values);
    }
    return implode('; ', $parts);
  }

  /**
   * Performs the origin operation.
   */
  private function origin(string $base): string {
    $parts = parse_url($base);
    if (!is_array($parts)
      || !isset($parts['scheme'], $parts['host'])
      || !in_array(strtolower($parts['scheme']), ['http', 'https'], TRUE)
      || isset($parts['user'])
      || isset($parts['pass'])) {
      return '';
    }
    $origin = strtolower($parts['scheme']) . '://' . strtolower($parts['host']);
    if (isset($parts['port'])) {
      $origin .= ':' . (int) $parts['port'];
    }
    return $origin;
  }

}
