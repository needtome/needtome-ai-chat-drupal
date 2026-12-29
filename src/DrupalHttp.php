<?php

namespace Drupal\needtome_ai_chat;

use Drupal\Core\Site\Settings;
use Drupal\needtome_ai_chat\Common\HttpInterface;
use Drupal\needtome_ai_chat\Common\HttpResponse;
use GuzzleHttp\ClientInterface;

/**
 * Sends bounded requests through Drupal's configured HTTP client.
 */
final class DrupalHttp implements HttpInterface {

  private const MAX_RESPONSE_BYTES = 8388608;

  /**
   * Constructs a Drupal HTTP adapter.
   *
   * @param \GuzzleHttp\ClientInterface $client
   *   Drupal's configured HTTP client.
   * @param \Drupal\Core\Site\Settings $settings
   *   Read-only site settings used to preserve explicit HTTP client timeouts.
   */
  public function __construct(
    private readonly ClientInterface $client,
    private readonly Settings $settings,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function send(string $method, string $url, array $options = []): HttpResponse {
    $query = isset($options['query']) && is_array($options['query']) ? $options['query'] : [];
    if ($query !== []) {
      $queryString = http_build_query($query, '', '&', PHP_QUERY_RFC3986);
      $url .= (str_contains($url, '?') ? '&' : '?') . $queryString;
    }
    $parts = parse_url($url);
    if (!is_array($parts)
      || !isset($parts['scheme'], $parts['host'])
      || !in_array(strtolower($parts['scheme']), ['http', 'https'], TRUE)
      || isset($parts['user'])
      || isset($parts['pass'])) {
      return new HttpResponse(0, '', []);
    }

    $headers = $this->safeHeaders($options['headers'] ?? []);
    $headers['User-Agent'] = 'NeedToMe-AI-Chat/Drupal';
    $siteHttpConfig = $this->settings->get('http_client_config', []);
    $siteHttpConfig = is_array($siteHttpConfig) ? $siteHttpConfig : [];
    $verify = $siteHttpConfig['verify'] ?? NULL;
    $caPath = is_string($verify) && trim($verify) !== '' && is_dir($verify) && is_readable($verify);
    $request = [
      'allow_redirects' => FALSE,
      'http_errors' => FALSE,
      // Older Guzzle StreamHandler versions treat CA directories as files.
      'stream' => !$caPath,
      'verify' => is_string($verify) && trim($verify) !== '' && file_exists($verify)
        && is_readable($verify) ? $verify : TRUE,
      'headers' => $headers,
    ];
    foreach (['timeout', 'connect_timeout'] as $timeoutKey) {
      $siteValue = $siteHttpConfig[$timeoutKey] ?? NULL;
      $siteValueIsValid = is_numeric($siteValue) && is_finite((float) $siteValue) && (float) $siteValue > 0;
      if (!$siteValueIsValid && isset($options[$timeoutKey])) {
        $request[$timeoutKey] = max(1, (int) $options[$timeoutKey]);
      }
    }

    if (isset($options['multipart']) && is_array($options['multipart'])) {
      $multipart = $options['multipart'];
      $field = preg_replace('/[^A-Za-z0-9_-]/', '', (string) ($multipart['name'] ?? 'file')) ?: 'file';
      $filename = preg_replace('/[^A-Za-z0-9._-]/', '_', (string) ($multipart['filename'] ?? 'upload.bin')) ?: 'upload.bin';
      $mime = preg_replace('/[^A-Za-z0-9!#$&^_.+-]/', '', (string) ($multipart['mime'] ?? 'application/octet-stream')) ?: 'application/octet-stream';
      $request['multipart'] = [[
        'name' => $field,
        'contents' => (string) ($multipart['bytes'] ?? ''),
        'filename' => $filename,
        'headers' => ['Content-Type' => $mime],
      ]];
    }
    elseif (isset($options['json']) && is_array($options['json'])) {
      $request['json'] = $options['json'];
    }
    elseif (isset($options['form']) && is_array($options['form'])) {
      $request['form_params'] = $options['form'];
    }

    try {
      $response = $this->client->request(strtoupper($method), $url, $request);
      $body = $response->getBody();
      $content = '';
      while (!$body->eof()) {
        $chunk = $body->read(min(65536, self::MAX_RESPONSE_BYTES + 1 - strlen($content)));
        if ($chunk === '' && !$body->eof()) {
          return new HttpResponse(0, '', []);
        }
        $content .= $chunk;
        if (strlen($content) > self::MAX_RESPONSE_BYTES) {
          return new HttpResponse(0, '', []);
        }
      }
      $length = $response->getHeaderLine('Content-Length');
      $encoding = strtolower($response->getHeaderLine('Content-Encoding'));
      if (($encoding === '' || $encoding === 'identity')
        && $length !== ''
        && (!ctype_digit($length) || (int) $length !== strlen($content))) {
        return new HttpResponse(0, '', []);
      }
      $responseHeaders = [];
      foreach ($response->getHeaders() as $name => $values) {
        $responseHeaders[strtolower($name)] = implode(', ', $values);
      }
      return new HttpResponse($response->getStatusCode(), $content, $responseHeaders);
    }
    catch (\Throwable) {
      return new HttpResponse(0, '', []);
    }
  }

  /**
   * Filters request headers to the module's established allowlist.
   *
   * @param array $headers
   *   Request headers supplied by the shared HTTP contract.
   *
   * @return array
   *   Safe, title-cased request headers.
   */
  private function safeHeaders(array $headers): array {
    $allowed = ['authorization', 'accept', 'content-type', 'x-aiw-platform'];
    $safe = [];
    foreach ($headers as $name => $value) {
      $name = strtolower((string) $name);
      if (in_array($name, $allowed, TRUE) && is_scalar($value)) {
        $value = trim((string) preg_replace('/[\r\n]+/', '', (string) $value));
        $safe[implode('-', array_map('ucfirst', explode('-', $name)))] = $value;
      }
    }
    $safe['Accept'] ??= 'application/json';
    return $safe;
  }

}
