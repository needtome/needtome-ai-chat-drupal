<?php

namespace Drupal\needtome_ai_chat\Common;

/**
 * Provides the KraClient shared functionality.
 */
class KraClient {
  /**
   * Stores the host value.
   *
   * @var mixed
   */
  private $host;
  /**
   * Stores the http value.
   *
   * @var mixed
   */
  private $http;
  /**
   * Stores the oauth value.
   *
   * @var mixed
   */
  private $oauth;

  /**
   * Constructs the KraClient instance.
   */
  public function __construct(Host $host, HttpInterface $http, OAuth $oauth) {
    $this->host = $host;
    $this->http = $http;
    $this->oauth = $oauth;
  }

  /**
   * Performs the request operation.
   */
  public function request(string $method, string $path, array $query = [], ?array $body = NULL): array {
    $path = trim($path, '/');
    $method = strtoupper($method);
    $rules = new ProxyRules();
    if (!($path === 'plugin/link' && $method === 'POST') && !$rules->allows($method, $path)) {
      return ['status' => 403, 'body' => ['error' => 'not_allowed'], 'retry_after' => 0];
    }
    $timeout = $rules->isAssistantPath($path) ? 60 : 20;
    return $this->authorizedRequest($method, rtrim($this->host->base(), '/') . '/api/v1/' . $path, $query, $body, $timeout, NULL);
  }

  /**
   * Performs the screen operation.
   */
  public function screen(array $query): array {
    return $this->authorizedRequest('GET', rtrim($this->host->base(), '/') . '/api/v1/plugin/screen', $query, NULL, 20, NULL);
  }

  /**
   * Performs the checkWidgetKey operation.
   */
  public function checkWidgetKey(string $key, string $lang): array {
    if (!preg_match('/^wk_[A-Za-z0-9]{24}$/', $key)) {
      return ['status' => 422, 'ok' => FALSE, 'name' => '', 'setup_required' => FALSE];
    }
    $site = parse_url($this->host->siteHome());
    $validScheme = is_array($site)
            && isset($site['scheme'])
            && in_array(strtolower($site['scheme']), ['http', 'https'], TRUE);
    if (!$validScheme || !isset($site['host'])) {
      return ['status' => 0, 'ok' => FALSE, 'name' => '', 'setup_required' => FALSE];
    }
    $origin = strtolower($site['scheme']) . '://' . strtolower($site['host']);
    if (isset($site['port'])) {
      $origin .= ':' . (int) $site['port'];
    }
    $url = rtrim($this->host->base(), '/') . '/api/web/' . rawurlencode($key) . '/config';
    $response = $this->http->send('GET', $url, [
      'query' => ['lang' => in_array($lang, ['ru', 'en', 'uk'], TRUE) ? $lang : 'en'],
      'headers' => ['Accept' => 'application/json', 'Origin' => $origin],
      'timeout' => 10,
      'connect_timeout' => 5,
    ]);
    $body = $response->json();
    return [
      'status' => $response->status,
      'ok' => $response->status === 200 && is_array($body) && !empty($body['ok']),
      'name' => $response->status === 200 && is_array($body) && is_scalar($body['name'] ?? NULL) ? (string) $body['name'] : '',
      'setup_required' => $response->status === 200 && is_array($body) && !empty($body['setup_required']),
    ];
  }

  /**
   * Performs the siteKnowledge operation.
   */
  public function siteKnowledge(string $key, string $path, string $method = 'GET', array $query = [], ?array $body = NULL, int $timeout = 60): array {
    $path = trim($path, '/');
    $allowed = [
      'status',
      'documents',
      'documents/reconcile',
      'documents/delete',
      'products/status',
      'products',
      'products/reconcile',
      'products/delete',
    ];
    $method = strtoupper($method);
    $read = in_array($path, ['status', 'products/status'], TRUE);
    if (!in_array($path, $allowed, TRUE) || !preg_match('/^wk_[A-Za-z0-9]{24}$/', $key) || ($read && $method !== 'GET') || (!$read && $method !== 'POST')) {
      return ['status' => 403, 'body' => ['error' => 'not_allowed'], 'retry_after' => 0];
    }
    $url = rtrim($this->host->base(), '/') . '/api/web/' . $key . '/kb/site/' . $path;
    if ($method === 'GET') {
      $query['platform'] = $this->host->platform();
    }
    else {
      $body = is_array($body) ? $body : [];
      $body['platform'] = $this->host->platform();
    }
    return $this->authorizedRequest($method, $url, $query, $body, max(1, min(60, $timeout)), $this->host->platform());
  }

  /**
   * Performs the uploadIcon operation.
   */
  public function uploadIcon(string $bytes, string $filename, int $chatId, string $lang): array {
    if (strlen($bytes) > 1024 * 1024 || !$this->validImage($bytes)) {
      return ['status' => 422, 'body' => ['error' => 'invalid_image'], 'retry_after' => 0];
    }
    return $this->authorizedRequest(
          'POST',
          rtrim($this->host->base(), '/') . '/api/v1/plugin/chat/launcher-icon',
          ['chat_id' => $chatId, 'lang' => $lang],
          NULL,
          20,
          NULL,
          [
            'multipart' => [
              'name' => 'file',
              'filename' => basename($filename),
              'bytes' => $bytes,
              'mime' => $this->imageMime($bytes),
            ],
          ]
      );
  }

  /**
   * Performs the authorizedRequest operation.
   */
  private function authorizedRequest(string $method, string $url, array $query, ?array $body, int $timeout, ?string $platform, array $extra = []): array {
    $tokens = $this->oauth->tokens();
    if (!$tokens) {
      return ['status' => 401, 'body' => ['error' => 'not_connected'], 'retry_after' => 0];
    }
    $first = $this->send($method, $url, $query, $body, (string) $tokens['access_token'], $timeout, $platform, $extra);
    if ($first['status'] !== 401) {
      return $first;
    }
    try {
      $fresh = $this->oauth->refresh((string) $tokens['access_token']);
    }
    catch (OAuthException $exception) {
      return ['status' => $exception->status, 'body' => ['error' => 'refresh_failed'], 'retry_after' => 0];
    }
    if (!$fresh || empty($fresh['access_token'])) {
      return ['status' => 401, 'body' => ['error' => 'not_connected'], 'retry_after' => 0];
    }
    return $this->send($method, $url, $query, $body, (string) $fresh['access_token'], $timeout, $platform, $extra);
  }

  /**
   * Performs the send operation.
   */
  private function send(string $method, string $url, array $query, ?array $body, string $token, int $timeout, ?string $platform, array $extra): array {
    $headers = ['Authorization' => 'Bearer ' . $token, 'Accept' => 'application/json'];
    if ($platform !== NULL) {
      $headers['X-AIW-Platform'] = $platform;
    }
    $options = ['query' => $query, 'headers' => $headers, 'timeout' => $timeout, 'connect_timeout' => 10];
    if ($body !== NULL && strtoupper($method) !== 'GET') {
      $options['json'] = $body;
    }
    foreach ($extra as $key => $value) {
      $options[$key] = $value;
    }
    $response = $this->http->send($method, $url, $options);
    $decoded = $response->json();
    if (!is_array($decoded)) {
      $decoded = $response->body === '' ? [] : ['message' => function_exists('mb_substr') ? mb_substr($response->body, 0, 2000, 'UTF-8') : substr($response->body, 0, 2000)];
    }
    return ['status' => $response->status, 'body' => $decoded, 'retry_after' => $response->retryAfter()];
  }

  /**
   * Performs the validImage operation.
   */
  private function validImage(string $bytes): bool {
    return strpos($bytes, "\x89PNG\r\n\x1a\n") === 0 || strpos($bytes, "\xff\xd8\xff") === 0 || (strlen($bytes) >= 12 && substr($bytes, 0, 4) === 'RIFF' && substr($bytes, 8, 4) === 'WEBP');
  }

  /**
   * Performs the imageMime operation.
   */
  private function imageMime(string $bytes): string {
    if (strpos($bytes, "\x89PNG\r\n\x1a\n") === 0) {
      return 'image/png';
    }
    if (strpos($bytes, "\xff\xd8\xff") === 0) {
      return 'image/jpeg';
    }
    return 'image/webp';
  }

}
