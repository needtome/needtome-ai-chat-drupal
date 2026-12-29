<?php

namespace Drupal\needtome_ai_chat\Common;

/**
 * Provides the ProxyRules shared functionality.
 */
class ProxyRules {
  const QUERY_KEYS = ['chat_id', 'lang', 'period', 'from', 'to', 'id', 'index', 'blocks'];
  const BLOCKS = ['me', 'chat', 'usage', 'channels', 'sources', 'faq', 'stats', 'assistant'];
  const CACHED_BLOCKS = ['me', 'usage', 'channels', 'stats'];

  /**
   * Performs the normalizePath operation.
   */
  public function normalizePath(string $path): ?string {
    if (strpos($path, '..') !== FALSE || strpos($path, '%') !== FALSE || strpos($path, '//') !== FALSE || strpos($path, '\\') !== FALSE) {
      return NULL;
    }
    $path = ltrim($path, '/');
    return preg_match('#^plugin(/[a-z0-9-]+)*$#', $path) === 1 ? $path : NULL;
  }

  /**
   * Performs the allows operation.
   */
  public function allows(string $method, string $path): bool {
    $path = $this->normalizePath($path);
    if ($path === NULL) {
      return FALSE;
    }
    $method = strtoupper($method);
    $static = [
      'GET' => [
        'plugin/me',
        'plugin/chat',
        'plugin/channels',
        'plugin/usage',
        'plugin/stats',
        'plugin/assistant',
        'plugin/sources',
        'plugin/faq',
        'plugin/telegram-link',
      ],
      'PATCH' => ['plugin/chat', 'plugin/faq'],
      'POST' => [
        'plugin/assistant/ask',
        'plugin/assistant/apply',
        'plugin/assistant/discard',
        'plugin/assistant/clear',
        'plugin/chat/translate',
        'plugin/chat/leads/test',
        'plugin/sources',
        'plugin/faq',
      ],
      'DELETE' => ['plugin/faq', 'plugin/chat/launcher-icon'],
    ];
    if (isset($static[$method]) && in_array($path, $static[$method], TRUE)) {
      return TRUE;
    }
    if ($method === 'PATCH' || $method === 'DELETE') {
      return preg_match('#^plugin/sources/\d{1,10}$#', $path) === 1;
    }
    if ($method === 'POST') {
      return preg_match('#^plugin/sources/\d{1,10}/refresh$#', $path) === 1;
    }
    return FALSE;
  }

  /**
   * Performs the queryAllowed operation.
   */
  public function queryAllowed(array $query): bool {
    if (count(array_diff(array_keys($query), self::QUERY_KEYS)) !== 0) {
      return FALSE;
    }
    if (array_key_exists('chat_id', $query) && (!is_scalar($query['chat_id']) || filter_var($query['chat_id'], FILTER_VALIDATE_INT) === FALSE || (int) $query['chat_id'] < 1)) {
      return FALSE;
    }
    return TRUE;
  }

  /**
   * Performs the isAssistantPath operation.
   */
  public function isAssistantPath(string $path): bool {
    $path = $this->normalizePath($path);
    return $path !== NULL && ($path === 'plugin/assistant' || strpos($path, 'plugin/assistant/') === 0);
  }

}
