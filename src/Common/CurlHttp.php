<?php

namespace Drupal\needtome_ai_chat\Common;

/**
 * Provides the CurlHttp shared functionality.
 */
class CurlHttp implements Http {
  const MAX_RESPONSE_BYTES = 8388608;
  /**
   * Stores the platform value.
   *
   * @var mixed
   */
  private $platform;

  /**
   * Constructs the CurlHttp instance.
   */
  public function __construct(string $platform = 'unknown') {
    $this->platform = preg_replace('/[^a-z0-9-]/i', '', $platform) ?: 'unknown';
  }

  /**
   * Performs the send operation.
   */
  public function send(
    string $method,
    string $url,
    array $options = [],
  ): HttpResponse {
    $url = $this->withQuery($url, isset($options['query']) && is_array($options['query']) ? $options['query'] : []);
    $parts = parse_url($url);
    $invalidUrl = !is_array($parts)
            || !isset($parts['scheme'], $parts['host'])
            || !in_array(strtolower($parts['scheme']), ['http', 'https'], TRUE)
            || isset($parts['user'])
            || isset($parts['pass']);
    if ($invalidUrl) {
      return new HttpResponse(0, '', []);
    }
    $method = strtoupper($method);
    $headers = $this->safeHeaders(isset($options['headers']) && is_array($options['headers']) ? $options['headers'] : []);
    if (isset($options['multipart'])) {
      unset($headers['content-type']);
    }
    if (!isset($headers['accept'])) {
      $headers['accept'] = 'application/json';
    }
    $body = '';
    if (isset($options['json']) && is_array($options['json'])) {
      $body = json_encode($options['json'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
      if (!isset($headers['content-type'])) {
        $headers['content-type'] = 'application/json';
      }
    }
    elseif (isset($options['form']) && is_array($options['form'])) {
      $body = http_build_query($options['form'], '', '&', PHP_QUERY_RFC3986);
      if (!isset($headers['content-type'])) {
        $headers['content-type'] = 'application/x-www-form-urlencoded';
      }
    }
    elseif (isset($options['multipart']) && is_array($options['multipart'])) {
      $body = NULL;
    }
    if (!is_string($body) && $body !== NULL) {
      return new HttpResponse(0, '', []);
    }
    $timeout = isset($options['timeout']) ? max(1, (int) $options['timeout']) : 20;
    $connectTimeout = isset($options['connect_timeout']) ? max(1, (int) $options['connect_timeout']) : 10;
    if (function_exists('curl_init')) {
      return $this->curlSend($method, $url, $options, $headers, $body, $timeout, $connectTimeout);
    }
    return $this->streamSend($method, $url, $options, $headers, $body, $timeout, $connectTimeout);
  }

  /**
   * Performs the curlSend operation.
   */
  private function curlSend(string $method, string $url, array $options, array $headers, $body, int $timeout, int $connectTimeout): HttpResponse {
    $handle = curl_init($url);
    if ($handle === FALSE) {
      return new HttpResponse(0, '', []);
    }
    $response = '';
    $responseHeaders = [];
    $curlHeaders = ['User-Agent: NeedToMe-AI-Chat/' . $this->platform];
    foreach ($headers as $name => $value) {
      $curlHeaders[] = $this->headerTitle($name) . ': ' . $value;
    }
    $temp = NULL;
    try {
      $postFields = $body;
      if (isset($options['multipart']) && is_array($options['multipart'])) {
        $multipart = $options['multipart'];
        $temp = tempnam(sys_get_temp_dir(), 'aiwc');
        if ($temp === FALSE || file_put_contents($temp, (string) ($multipart['bytes'] ?? '')) === FALSE) {
          return new HttpResponse(0, '', []);
        }
        $filename = $this->safeFilename((string) ($multipart['filename'] ?? 'upload.bin'));
        $mime = $this->safeMime((string) ($multipart['mime'] ?? 'application/octet-stream'));
        $fieldName = preg_replace('/[^A-Za-z0-9_-]/', '', (string) ($multipart['name'] ?? 'file')) ?: 'file';
        $postFields = [$fieldName => new \CURLFile($temp, $mime, $filename)];
      }
      curl_setopt_array($handle, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => $curlHeaders,
        CURLOPT_USERAGENT => 'NeedToMe-AI-Chat/' . $this->platform,
        CURLOPT_RETURNTRANSFER => FALSE,
        CURLOPT_FOLLOWLOCATION => FALSE,
        CURLOPT_MAXREDIRS => 0,
        CURLOPT_CONNECTTIMEOUT => $connectTimeout,
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_SSL_VERIFYPEER => TRUE,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_HEADERFUNCTION => function ($curl, $line) use (&$responseHeaders) {
                $length = strlen($line);
                $parts = explode(':', $line, 2);
          if (count($parts) === 2) {
                $responseHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
          }
                return $length;
        },
        CURLOPT_WRITEFUNCTION => function ($curl, $chunk) use (&$response) {
                $remaining = self::MAX_RESPONSE_BYTES - strlen($response);
          if ($remaining <= 0) {
                return 0;
          }
                $response .= substr($chunk, 0, $remaining);
                return min(strlen($chunk), $remaining);
        },
      ]);
      if ($postFields !== NULL && $method !== 'GET' && $method !== 'HEAD') {
        curl_setopt($handle, CURLOPT_POSTFIELDS, $postFields);
      }
      $executed = curl_exec($handle);
      // A successful status line does not make a partial transfer successful.
      // Truncated transfers must also fail.
      if ($executed === FALSE) {
        return new HttpResponse(0, '', []);
      }
      return new HttpResponse((int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE), $response, $responseHeaders);
    }
    finally {
      if ($temp !== NULL && is_file($temp)) {
        @unlink($temp);
      }
    }
  }

  /**
   * Performs the streamSend operation.
   */
  private function streamSend(
    string $method,
    string $url,
    array $options,
    array $headers,
    $body,
    int $timeout,
    int $connectTimeout,
  ): HttpResponse {
    // The stream fallback cannot verify compressed or chunked framing.
    // Request identity and retain transfer headers so incomplete chunked
    // responses fail closed.
    if (!isset($headers['accept-encoding'])) {
      $headers['accept-encoding'] = 'identity';
    }
    if (!isset($headers['connection'])) {
      $headers['connection'] = 'close';
    }
    $headerLines = ['User-Agent: NeedToMe-AI-Chat/' . $this->platform];
    foreach ($headers as $name => $value) {
      $headerLines[] = $this->headerTitle($name) . ': ' . $value;
    }
    if (isset($options['multipart']) && is_array($options['multipart'])) {
      $multipart = $options['multipart'];
      $boundary = '----aiwc' . bin2hex(random_bytes(12));
      $name = preg_replace('/[^A-Za-z0-9_-]/', '', (string) ($multipart['name'] ?? 'file')) ?: 'file';
      $filename = $this->safeFilename((string) ($multipart['filename'] ?? 'upload.bin'));
      $mime = $this->safeMime((string) ($multipart['mime'] ?? 'application/octet-stream'));
      $body = '--' . $boundary . "\r\n" . 'Content-Disposition: form-data; name="' . $name . '"; filename="' . $filename . '"' . "\r\n" . 'Content-Type: ' . $mime . "\r\n\r\n" . (string) ($multipart['bytes'] ?? '') . "\r\n--" . $boundary . "--\r\n";
      $headerLines[] = 'Content-Type: multipart/form-data; boundary=' . $boundary;
    }
    $context = stream_context_create(['http' => [
      'method' => $method,
      'header' => implode("\r\n", $headerLines),
      'content' => $body ?? '',
      'timeout' => $timeout,
      'ignore_errors' => TRUE,
      'follow_location' => 0,
      'max_redirects' => 0,
      'protocol_version' => 1.0,
      'auto_decode' => FALSE,
    ], 'ssl' => ['verify_peer' => TRUE, 'verify_peer_name' => TRUE]]);
    $warning = NULL;
    set_error_handler(function ($severity, $message) use (&$warning) {
      $warning = $message;
      return TRUE;
    });
    $previousSocketTimeout = ini_get('default_socket_timeout');
    ini_set('default_socket_timeout', (string) $connectTimeout);
    try {
      $stream = fopen($url, 'rb', FALSE, $context);
    }
    finally {
      ini_set('default_socket_timeout', (string) $previousSocketTimeout);
      restore_error_handler();
    }
    if ($stream === FALSE) {
      return new HttpResponse(0, '', []);
    }
    try {
      $response = $this->readStreamBody($stream);
      $metadata = stream_get_meta_data($stream);
    }
    finally {
      fclose($stream);
    }
    if ($response === NULL) {
      return new HttpResponse(0, '', []);
    }
    $lines = isset($metadata['wrapper_data']) && is_array($metadata['wrapper_data']) ? $metadata['wrapper_data'] : [];
    $status = 0;
    $responseHeaders = [];
    foreach ($lines as $line) {
      if (preg_match('#^HTTP/\S+\s+(\d{3})#i', $line, $match)) {
        $status = (int) $match[1];
      }
      else {
        $parts = explode(':', $line, 2);
        if (count($parts) === 2) {
          $responseHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
        }
      }
    }
    if (isset($responseHeaders['transfer-encoding'])) {
      if (strtolower(trim($responseHeaders['transfer-encoding'])) !== 'chunked') {
        return new HttpResponse(0, '', []);
      }
      $response = $this->decodeChunkedBody($response);
      if ($response === NULL) {
        return new HttpResponse(0, '', []);
      }
      unset($responseHeaders['transfer-encoding']);
    }
    if (!$this->streamBodyMatchesHeaders($method, $status, $response, $responseHeaders)) {
      return new HttpResponse(0, '', []);
    }
    return new HttpResponse($status, $response, $responseHeaders);
  }

  /**
   * Performs the streamBodyMatchesHeaders operation.
   */
  private function streamBodyMatchesHeaders(string $method, int $status, string $body, array $headers): bool {
    if (strtoupper($method) === 'HEAD' || ($status >= 100 && $status < 200) || in_array($status, [204, 304], TRUE)) {
      return $body === '';
    }
    if (isset($headers['transfer-encoding']) && trim((string) $headers['transfer-encoding']) !== '') {
      return FALSE;
    }
    $encoding = strtolower(trim((string) ($headers['content-encoding'] ?? 'identity')));
    if ($encoding !== '' && $encoding !== 'identity') {
      return FALSE;
    }
    if (!array_key_exists('content-length', $headers)) {
      return TRUE;
    }

    $length = trim((string) $headers['content-length']);
    return preg_match('/^(?:0|[1-9][0-9]*)$/D', $length) === 1
            && (int) $length === strlen($body);
  }

  /**
   * Decode only complete RFC 9112 chunk framing; reject truncation, malformed trailers and trailing bytes. */

  /**
   * Performs the decodeChunkedBody operation.
   */
  private function decodeChunkedBody(string $wire): ?string {
    $offset = 0;
    $decoded = '';
    $length = strlen($wire);
    while (TRUE) {
      $lineEnd = strpos($wire, "\r\n", $offset);
      if ($lineEnd === FALSE) {
        return NULL;
      }
      $line = substr($wire, $offset, $lineEnd - $offset);
      if (!preg_match('/^([0-9A-Fa-f]+)(?:;[!#$%&\'*+.^_`|~0-9A-Za-z=-]+(?:=[!#$%&\'*+.^_`|~0-9A-Za-z-]+|="[^"\r\n]*")?)*$/D', $line, $match)) {
        return NULL;
      }
      $sizeText = $match[1];
      if (strlen($sizeText) > 14) {
        return NULL;
      }
      $size = hexdec($sizeText);
      $offset = $lineEnd + 2;
      if ($size === 0) {
        while (TRUE) {
          $trailerEnd = strpos($wire, "\r\n", $offset);
          if ($trailerEnd === FALSE) {
            return NULL;
          }
          if ($trailerEnd === $offset) {
            return $offset + 2 === $length ? $decoded : NULL;
          }
          $trailer = substr($wire, $offset, $trailerEnd - $offset);
          if (!preg_match('/^[!#$%&\'*+.^_`|~0-9A-Za-z-]+:[\x20-\x7E\x80-\xFF]*$/D', $trailer)) {
            return NULL;
          }
          $offset = $trailerEnd + 2;
        }
      }
      if ($size > self::MAX_RESPONSE_BYTES - strlen($decoded) || $offset + $size + 2 > $length) {
        return NULL;
      }
      $decoded .= substr($wire, $offset, $size);
      $offset += $size;
      if (substr($wire, $offset, 2) !== "\r\n") {
        return NULL;
      }
      $offset += 2;
    }
  }

  /**
   * Read one extra byte to distinguish a complete response at the cap from truncation. */

  /**
   * Performs the readStreamBody operation.
   */
  private function readStreamBody($stream): ?string {
    $response = '';
    while (!feof($stream)) {
      $chunk = fread($stream, min(65536, self::MAX_RESPONSE_BYTES + 1 - strlen($response)));
      if (!is_string($chunk)) {
        return NULL;
      }
      $response .= $chunk;
      $metadata = stream_get_meta_data($stream);
      if (!empty($metadata['timed_out']) || strlen($response) > self::MAX_RESPONSE_BYTES || ($chunk === '' && !feof($stream))) {
        return NULL;
      }
    }
    return $response;
  }

  /**
   * Performs the safeHeaders operation.
   */
  private function safeHeaders(array $headers): array {
    $allowed = ['authorization', 'accept', 'content-type', 'x-aiw-platform'];
    $clean = [];
    foreach ($headers as $name => $value) {
      $key = strtolower((string) $name);
      if (in_array($key, $allowed, TRUE) && is_scalar($value)) {
        $clean[$key] = trim((string) preg_replace('/[\r\n]+/', '', (string) $value));
      }
    }
    return $clean;
  }

  /**
   * Performs the headerTitle operation.
   */
  private function headerTitle(string $name): string {
    $names = [
      'authorization' => 'Authorization',
      'accept' => 'Accept',
      'content-type' => 'Content-Type',
      'x-aiw-platform' => 'X-AIW-Platform',
    ];
    return $names[$name] ?? $name;
  }

  /**
   * Performs the safeFilename operation.
   */
  private function safeFilename(string $filename): string {
    $filename = basename(str_replace(["\0", "\r", "\n"], '', $filename));
    $filename = preg_replace('/[^A-Za-z0-9._-]/', '_', $filename);
    return is_string($filename) && $filename !== '' ? $filename : 'upload.bin';
  }

  /**
   * Performs the safeMime operation.
   */
  private function safeMime(string $mime): string {
    return preg_match('#^[A-Za-z0-9.+-]+/[A-Za-z0-9.+-]+$#', $mime) ? $mime : 'application/octet-stream';
  }

  /**
   * Performs the withQuery operation.
   */
  private function withQuery(
    string $url,
    array $query,
  ): string {
    if (!$query) {
      return $url;
    }
    $encoded = http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    return $url . (strpos($url, '?') === FALSE ? '?' : '&') . $encoded;
  }

}
