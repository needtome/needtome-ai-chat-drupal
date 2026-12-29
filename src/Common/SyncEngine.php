<?php

namespace Drupal\needtome_ai_chat\Common;

/**
 * Provides the SyncEngine shared functionality.
 */
class SyncEngine {
  /**
   * Stores the host value.
   *
   * @var mixed
   */
  private $host;
  /**
   * Stores the kra value.
   *
   * @var mixed
   */
  private $kra;
  /**
   * Stores the batcher value.
   *
   * @var mixed
   */
  private $batcher;

  /**
   * Constructs the SyncEngine instance.
   */
  public function __construct(Host $host, KraClient $kra, Batcher $batcher) {
    $this->host = $host;
    $this->kra = $kra;
    $this->batcher = $batcher;
  }

  /**
   * Runs sync for every registered chat on platform cron or CLI.
   *
   * A scoped instance runs one chat. Errors and backoff in a chat do not
   * prevent the next chat from running.
   */
  public function run(bool $pages = TRUE, bool $products = FALSE, bool $dryRun = FALSE, bool $force = FALSE, string $passKind = 'daily'): array {
    if ($this->host instanceof ScopedHost) {
      if (!$this->host->registered()) {
        return ['ok' => FALSE, 'skipped' => TRUE, 'reason' => 'unknown_chat'];
      }
      return $this->runOne($pages, $products, $dryRun, $force, $passKind);
    }
    $registry = new ChatRegistry($this->host);
    $ids = $registry->ids();
    $results = [];
    foreach ($ids as $id) {
      $scoped = $registry->scoped($id);
      if (!$scoped) {
        continue;
      }
      try {
        $results[$id] = $this->forHost($scoped)->runOne($pages, $products, $dryRun, $force, $passKind);
      }
      catch (\Throwable $exception) {
        $results[$id] = ['ok' => FALSE, 'error' => 'sync_failed'];
      }
    }
    if (count($results) === 1) {
      return reset($results);
    }
    $ok = TRUE;
    foreach ($results as $result) {
      if (empty($result['ok']) && empty($result['skipped'])) {
        $ok = FALSE;
      }
    }
    return ['ok' => $ok, 'chats' => $results];
  }

  /**
   * Consume one queued admin request from the adapter's native scheduler, otherwise run its ordinary sync. */

  /**
   * Performs the runScheduled operation.
   */
  public function runScheduled(bool $pages = TRUE, bool $products = FALSE, string $passKind = 'daily'): array {
    if ($this->host instanceof ScopedHost) {
      if (!$this->host->registered()) {
        return ['ok' => FALSE, 'skipped' => TRUE, 'reason' => 'unknown_chat'];
      }
      return $this->runScheduledOne($pages, $products, 100, $passKind);
    }
    $results = [];
    foreach ((new ChatRegistry($this->host))->ids() as $id) {
      $scoped = (new ChatRegistry($this->host))->scoped($id);
      if (!$scoped) {
        continue;
      }
      try {
        $results[$id] = $this->forHost($scoped)->runScheduledOne($pages, $products, 100, $passKind);
      }
      catch (\Throwable $exception) {
        $results[$id] = ['ok' => FALSE, 'error' => 'sync_failed'];
      }
    }
    if (count($results) === 1) {
      return reset($results);
    }
    $ok = TRUE;
    foreach ($results as $result) {
      if (empty($result['ok']) && empty($result['skipped'])) {
        $ok = FALSE;
      }
    }
    return ['ok' => $ok, 'chats' => $results];
  }

  /**
   * Run exactly one checkpointed API step for a due admin job, suitable for an authenticated status poll. */

  /**
   * Performs the runManualSlice operation.
   */
  public function runManualSlice(int $timeLimit = 20): array {
    if (!$this->host instanceof ScopedHost || !$this->host->registered()) {
      return ['ok' => FALSE, 'skipped' => TRUE, 'reason' => 'unknown_chat'];
    }
    return $this->runScheduledOne(TRUE, TRUE, min(20, max(1, $timeLimit)), 'manual', TRUE);
  }

  /**
   * Performs the runScheduledOne operation.
   */
  private function runScheduledOne(bool $pages, bool $products, int $timeLimit, string $passKind, bool $singleSlice = FALSE): array {
    $state = $this->host->settingGet('sync_state', []);
    $state = is_array($state) ? $state : [];
    $previousProgress = $state['manual_job_progress'] ?? NULL;
    $request = $state['manual_request'] ?? NULL;
    if (!is_array($request)) {
      return $this->runOne($pages, $products, FALSE, FALSE, $passKind);
    }
    if (($state['manual_job_status'] ?? '') === 'uncertain') {
      return [
        'ok' => FALSE,
        'skipped' => TRUE,
        'reason' => 'uncertain_delivery',
        'job_id' => $state['manual_job_id'] ?? NULL,
      ];
    }
    $nextAttempt = isset($request['next_attempt_at']) ? strtotime((string) $request['next_attempt_at']) : FALSE;
    if ($nextAttempt !== FALSE && $nextAttempt > time()) {
      return [
        'ok' => FALSE,
        'skipped' => TRUE,
        'reason' => 'scheduled_retry',
        'next_attempt_at' => $request['next_attempt_at'],
      ];
    }

    $jobLock = 'manual-sync-job:' . sha1($this->host->siteHome());
    if (!$this->host->lockAcquire($jobLock, max(30, $timeLimit + 10))) {
      return ['ok' => FALSE, 'skipped' => TRUE, 'reason' => 'running', 'job_id' => $state['manual_job_id'] ?? NULL];
    }

    try {
      $jobId = (string) ($request['id'] ?? $state['manual_job_id'] ?? '');
      $state['running'] = TRUE;
      $state['manual_job_id'] = $jobId;
      $state['manual_job_status'] = 'running';
      $state['manual_job_next_run'] = NULL;
      $this->host->settingPut('sync_state', $state);

      $sliceRequest = $request;
      $result = $this->runOne((bool) ($request['pages'] ?? $pages), (bool) ($request['products'] ?? $products), FALSE,
            (bool) ($request['force'] ?? TRUE), 'manual', $sliceRequest, $singleSlice);
      if ($singleSlice) {
        $request = $sliceRequest;
      }
      $state = $this->host->settingGet('sync_state', []);
      $state = is_array($state) ? $state : [];
      $state['manual_job_progress'] = $previousProgress;
      $state['manual_job_id'] = $jobId;
      $state['running'] = FALSE;
      $state['manual_job_next_run'] = $result['next_attempt_at'] ?? NULL;
      $state['manual_job_error'] = $result['error'] ?? ($result['warning'] ?? NULL);
      if (!empty($result['slice_pending'])) {
        $state['manual_request'] = $request;
        $state['manual_job_status'] = 'queued';
        $state['manual_job_progress'] = $result['progress'] ?? NULL;
        $state['manual_job_summary'] = array_intersect_key(
          $result,
          array_flip(['pages', 'products', 'page_batches', 'product_batches']),
        );
      }
      elseif (!empty($result['skipped']) && ($result['reason'] ?? '') === 'running') {
        $state['manual_request'] = $request;
        $state['manual_job_status'] = 'queued';
      }
      elseif (($result['error'] ?? '') === 'rate_limited' && !empty($result['next_attempt_at'])) {
        $request['next_attempt_at'] = $result['next_attempt_at'];
        $state['manual_request'] = $request;
        $state['manual_job_status'] = 'retry_scheduled';
      }
      elseif (in_array(
        (string) ($request['slice_current_kind'] ?? ''),
        ['page_batch', 'product_batch', 'page_reconcile', 'product_reconcile'],
        TRUE,
      ) && ((int) ($result['status'] ?? -1) === 0 || (int) ($result['status'] ?? -1) >= 500)) {
        // These POSTs may have reached the receiver before the connection
        // failed. Keep the cursor and surface uncertainty instead of sending a
        // possibly duplicated action automatically.
        $state['manual_request'] = $request;
        $state['manual_job_status'] = 'uncertain';
        $state['manual_job_error'] = 'uncertain_delivery';
        $state['manual_job_finished_at'] = gmdate('c');
        $state['manual_job_summary'] = [
          'ok' => FALSE,
          'error' => 'uncertain_delivery',
          'status' => $result['status'] ?? 0,
        ];
      }
      elseif (!empty($result['next_attempt_at'])) {
        $request['next_attempt_at'] = $result['next_attempt_at'];
        $state['manual_request'] = $request;
        $state['manual_job_status'] = 'retry_scheduled';
      }
      else {
        unset($state['manual_request']);
        if (!empty($result['ok'])) {
          $state['manual_job_progress'] = NULL;
        }
        $state['manual_job_summary'] = array_intersect_key(
          $result,
          array_flip(['pages', 'products', 'page_batches', 'product_batches', 'warning', 'export', 'error', 'ok']),
        );
        $state['manual_job_status'] = !empty($result['ok'])
                    ? (!empty($result['warning']) ? 'completed_with_warnings' : 'completed') : 'failed';
        $state['manual_job_finished_at'] = gmdate('c');
        if (!empty($result['ok']) && empty($result['warning']) && empty($result['export'])) {
          $state['last_success'] = gmdate('c');
        }
      }
      $this->host->settingPut('sync_state', $state);
      return $result;
    }
    finally {
      $this->host->lockRelease($jobLock);
    }
  }

  /**
   * Performs the forHost operation.
   */
  public function forHost(Host $host): self {
    return new self($host, $this->kra, $this->batcher);
  }

  /**
   * Return a chat-scoped engine for a native queue item without fanning out to other chats. */

  /**
   * Performs the forChat operation.
   */
  public function forChat(string $id): ?self {
    $base = $this->host instanceof ScopedHost ? $this->host->baseHost() : $this->host;
    $scoped = (new ChatRegistry($base))->scoped($id);
    return $scoped ? $this->forHost($scoped) : NULL;
  }

  /**
   * Performs the runOne operation.
   */
  private function runOne(bool $pages = TRUE, bool $products = FALSE, bool $dryRun = FALSE, bool $force = FALSE, string $passKind = 'daily', ?array &$manualRequest = NULL, bool $singleSlice = FALSE): array {
    $lockName = 'sync-run:' . sha1($this->host->siteHome());
    if (!$this->host->lockAcquire($lockName, 300)) {
      return ['ok' => FALSE, 'skipped' => TRUE, 'reason' => 'running'];
    }
    try {
      if ($this->host instanceof ScopedHost && !$this->host->registered()) {
        return ['ok' => FALSE, 'skipped' => TRUE, 'reason' => 'unknown_chat'];
      }
      $backoff = $this->host->settingGet('sync_backoff', []);
      if (!$dryRun && !$force && is_array($backoff) && !empty($backoff['next_attempt_at'])) {
        $next = strtotime((string) $backoff['next_attempt_at']);
        if ($next !== FALSE && $next > time()) {
          return [
            'ok' => FALSE,
            'skipped' => TRUE,
            'reason' => 'backoff',
            'next_attempt_at' => $backoff['next_attempt_at'],
          ];
        }
      }
      $options = $this->host->settingGet('sync_options', []);
      $options = is_array($options) ? $options : [];
      $pagesEnabled = !isset($options['pages']['enabled']) || (bool) $options['pages']['enabled'];
      $productEnabled = !empty($options['products']['enabled']) && $this->host->productsAvailable();
      $pages = $pages && $pagesEnabled;
      $products = $products && $productEnabled;
      $key = $this->host->settingGet('widget_key');
      $chatId = (int) $this->host->settingGet('chat_id', 0);
      if (!$dryRun && (!is_string($key) || !preg_match('/^wk_[A-Za-z0-9]{24}$/', $key))) {
        return ['ok' => FALSE, 'error' => 'not_linked'];
      }
      if (!$dryRun) {
        $state = $this->host->settingGet('sync_state', []);
        $state = is_array($state) ? $state : [];
        $this->host->settingPut('sync_state', array_replace($state, [
          'last_run' => gmdate('c'),
          'next_run' => NULL,
          'running' => TRUE,
          'error' => NULL,
        ]));
      }

      $fingerprint = $this->exportFingerprint($options);
      $fingerprints = $this->host->settingGet('sync_fingerprints', []);
      $fingerprints = is_array($fingerprints) ? $fingerprints : [];
      $pageFingerprintChanged = isset($fingerprints['pages']) && !hash_equals((string) $fingerprints['pages'], $fingerprint);
      $productFingerprintChanged = isset($fingerprints['products']) && !hash_equals((string) $fingerprints['products'], $fingerprint);
      $pageResend = $force || $pageFingerprintChanged;
      $productResend = $force || $productFingerprintChanged;
      $schedule = $this->host->settingGet('sync_reconcile_at', []);
      $schedule = is_array($schedule) ? $schedule : [];
      $pageWeekly = $pages && ($passKind === 'weekly' || $this->reconcileDue($schedule, 'doc_reconcile_at'));
      $productWeekly = $products && ($passKind === 'weekly' || $this->reconcileDue($schedule, 'product_reconcile_at'));
      $pageRebuild = $pageResend || $pageWeekly;
      $productRebuild = $productResend || $productWeekly;
      $sliceSnapshotIdentity = hash('sha256', serialize([$fingerprint, $pages, $products, $pageResend, $productResend,
        $pageWeekly, $productWeekly, $passKind, $chatId, $key]));

      $pageWalk = $this->emptyWalk();
      $productWalk = $this->emptyWalk();
      $pageDocs = [];
      $productRows = [];
      $pageMarkers = [];
      $productMarkers = [];
      $storedOmissions = $this->storedOmissions();
      $omittedPages = $storedOmissions['pages'];
      $omittedProducts = $storedOmissions['products'];
      $pageIds = [];
      $productRootIds = [];
      $productIds = [];
      $pageSkipped = [];
      $productSkipped = [];
      $pageBuilt = [];
      $productBuilt = [];
      $pageIndexed = FALSE;
      $productIndexed = FALSE;
      $pageIndexObserved = NULL;
      $productIndexObserved = NULL;

      $sliceSnapshot = $singleSlice && is_array($manualRequest) &&
                ($manualRequest['slice_snapshot_identity'] ?? NULL) === $sliceSnapshotIdentity &&
                is_array($manualRequest['slice_snapshot'] ?? NULL) ? $manualRequest['slice_snapshot'] : NULL;
      if ($sliceSnapshot !== NULL) {
        foreach (['pageWalk', 'productWalk', 'pageDocs', 'productRows', 'pageMarkers', 'productMarkers', 'omittedPages', 'omittedProducts',
          'pageIds', 'productRootIds', 'productIds', 'pageSkipped', 'productSkipped', 'pageBuilt', 'productBuilt', 'pageIndexed', 'productIndexed',
          'pageIndexObserved', 'productIndexObserved'] as $name) {
          if (array_key_exists($name, $sliceSnapshot)) {
            $$name = $sliceSnapshot[$name];
          }
        }
      }
      else {

        if ($pages && method_exists($this->host, 'pageIndex')) {
          try {
            $index = $this->host->pageIndex();
          }
          catch (\Throwable $exception) {
            $index = NULL;
            $pageWalk = $this->walkWithFailure($pageWalk, 'pages', 'index_failed');
          }
          if (is_iterable($index)) {
            $pageIndexed = TRUE;
            $indexed = $this->collectIndex($index, 'pages', PHP_INT_MAX);
            $pageWalk = $indexed['walk'];
            $pageIndexObserved = $indexed['observed'];
            foreach ($indexed['rows'] as $row) {
              $id = $row['id'];
              $pageIds[$id] = TRUE;
              $pageMarkers[$id] = $row['marker'];
            }
            $storedHashes = $this->storedHashes();
            $storedMarkers = $this->storedMarkers();
            $buildIds = [];
            foreach ($pageIds as $id => $unused) {
              if (!$pageRebuild && !isset($omittedPages[$id]) && $pageMarkers[$id] !== NULL && isset($storedHashes[$id], $storedMarkers[$id]) && hash_equals((string) $storedMarkers[$id], (string) $pageMarkers[$id])) {
                $pageSkipped[] = $id;
              }
              else {
                $buildIds[] = $id;
              }
            }
            $pageBuilt = $buildIds;
            $pageDocs = $this->buildPagesByIds($buildIds, $pageIds, $pageMarkers, $pageWalk, $omittedPages);
          }
        }
        if ($pages && !$pageIndexed) {
          $pageDocs = $this->collectPages($pageWalk);
          foreach ($pageDocs as $doc) {
            $id = (string) ($doc['id'] ?? '');
            if ($id !== '') {
              $pageIds[$id] = TRUE;
              $pageMarkers[$id] = NULL;
              $pageBuilt[] = $id;
            }
          }
        }

        if ($products && method_exists($this->host, 'productIndex')) {
          try {
            $index = $this->host->productIndex();
          }
          catch (\Throwable $exception) {
            $index = NULL;
            $productWalk = $this->walkWithFailure($productWalk, 'products', 'index_failed');
          }
          if (is_iterable($index)) {
            $productIndexed = TRUE;
            $indexed = $this->collectIndex($index, 'products', PHP_INT_MAX);
            $productWalk = $indexed['walk'];
            $productIndexObserved = $indexed['observed'];
            foreach ($indexed['rows'] as $row) {
              $id = $row['id'];
              $productRootIds[$id] = TRUE;
              $productMarkers[$id] = $row['marker'];
              $variationIds = isset($row['variation_ids']) && is_array($row['variation_ids']) ? $row['variation_ids'] : [];
              $productIds[] = $id;
              foreach ($variationIds as $variationId) {
                if ((string) $variationId !== '') {
                  $productIds[] = $id . '#' . (string) $variationId;
                }
              }
            }
            $storedHashes = $this->storedHashes();
            $storedMarkers = $this->storedMarkers();
            $buildIds = [];
            foreach ($productRootIds as $id => $unused) {
              $productHashKey = 'product:' . $id;
              if (!$productRebuild && !isset($omittedProducts[$id]) && $productMarkers[$id] !== NULL && isset($storedHashes[$productHashKey], $storedMarkers[$productHashKey]) && hash_equals((string) $storedMarkers[$productHashKey], (string) $productMarkers[$id])) {
                $productSkipped[] = $id;
              }
              else {
                $buildIds[] = $id;
              }
            }
            $productBuilt = $buildIds;
            $productRows = $this->buildProductsByIds($buildIds, $productRootIds, $productMarkers, $productWalk, $omittedProducts);
            foreach ($productRows as $product) {
              $id = (string) ($product['id'] ?? '');
              foreach ((array) ($product['variation_ids'] ?? array_column((array) ($product['variations'] ?? []), 'id')) as $variationId) {
                if ((string) $variationId !== '') {
                  $productIds[] = $id . '#' . (string) $variationId;
                }
              }
            }
          }
        }
        if ($products && !$productIndexed) {
          $productRows = $this->collectProducts($this->productCap(), $productWalk);
          foreach ($productRows as $product) {
            $id = (string) ($product['id'] ?? '');
            if ($id !== '') {
              $productRootIds[$id] = TRUE;
              $productMarkers[$id] = NULL;
              $productBuilt[] = $id;
            }
          }
          $productIds = $this->productIds($productRows);
        }
        if ($productIndexed) {
          $productIds = array_values(array_filter($productIds, function ($id) use ($productRootIds) {
              return isset($productRootIds[explode('#', (string) $id, 2)[0]]);
          }));
        }
      }

      if ($singleSlice && $sliceSnapshot === NULL && is_array($manualRequest)) {
        $manualRequest['slice_snapshot_identity'] = $sliceSnapshotIdentity;
        $manualRequest['slice_snapshot'] = compact('pageWalk', 'productWalk', 'pageDocs', 'productRows', 'pageMarkers', 'productMarkers',
          'omittedPages', 'omittedProducts', 'pageIds', 'productRootIds', 'productIds', 'pageSkipped', 'productSkipped', 'pageBuilt',
          'productBuilt', 'pageIndexed', 'productIndexed', 'pageIndexObserved', 'productIndexObserved');
      }

      $changedPages = $this->changedPages($pageDocs, $pageResend, $pageMarkers);
      $changedProducts = $this->changedProducts($productRows, $productResend, $productMarkers);
      $envelope = ['site' => rtrim($this->host->siteHome(), '/'), 'platform' => $this->host->platform()];
      $pageBatches = $this->batcher->documentBatches($changedPages['payload'], $envelope);
      $productBatches = $this->batcher->productBatches($changedProducts['payload']);
      $plan = [
        'pages' => count($pageIds),
        'products' => count($productRootIds),
        'page_batches' => count($pageBatches),
        'product_batches' => count($productBatches),
        'would_send' => array_merge(array_values(array_unique(array_column($changedPages['payload'], 'id'))), $this->productPayloadIds($changedProducts['payload'])),
        'would_build' => array_merge($pageBuilt, $productBuilt),
        'would_skip' => array_merge($pageSkipped, $this->productPayloadIdsFromIds($productSkipped)),
      ];
      $incompletePages = $pages && !$pageWalk['complete'];
      $incompleteProducts = $products && !$productWalk['complete'];
      if ($incompletePages) {
        $plan['export']['pages'] = $pageWalk;
      }
      if ($incompleteProducts) {
        $plan['export']['products'] = $productWalk;
      }
      if ($dryRun) {
        $idsByBatch = [];
        foreach ($pageBatches as $batch) {
          $idsByBatch[] = array_values(array_unique(array_column($batch, 'id')));
        }
        foreach ($productBatches as $batch) {
          $idsByBatch[] = $this->productPayloadIds($batch);
        }
        return array_merge(['ok' => TRUE, 'dry_run' => TRUE, 'batches' => $idsByBatch], $plan);
      }
      if (!preg_match('/^wk_[A-Za-z0-9]{24}$/', $key)) {
        return array_merge(['ok' => FALSE, 'error' => 'not_linked'], $plan);
      }
      $chatContext = $chatId > 0 ? ['chat_id' => $chatId] : [];

      // Never reconcile after an empty or incomplete export. Cron and poll
      // slices use the same check.
      $skipPageReconcile = $pages && count($pageIds) === 0 && ($pageIndexObserved === NULL || $pageIndexObserved === 0) && $this->hadSentIds(FALSE);
      $skipProductReconcile = $products && count($productRootIds) === 0 && ($productIndexObserved === NULL || $productIndexObserved === 0) && $this->hadSentIds(TRUE);
      if ($skipPageReconcile || $skipProductReconcile) {
        $plan['reconcile_skipped'] = 'empty_export';
      }
      if ($incompletePages || $incompleteProducts) {
        $plan['reconcile_skipped'] = 'incomplete_export';
      }
      $reconcilePages = $pages && !$skipPageReconcile && !$incompletePages && ($force || $pageWeekly || $this->storedIdsDiffer(FALSE, $pageIds));
      $reconcileProducts = $products && !$skipProductReconcile && !$incompleteProducts && ($force || $productWeekly || $this->storedIdsDiffer(TRUE, $productRootIds));

      $operations = [];
      foreach ($pageBatches as $index => $batch) {
        $operations[] = ['kind' => 'page_batch', 'index' => $index, 'payload' => $batch];
      }
      foreach ($productBatches as $index => $batch) {
        $operations[] = ['kind' => 'product_batch', 'index' => $index, 'payload' => $batch];
      }
      if ($reconcilePages) {
        $operations[] = ['kind' => 'page_reconcile', 'ids' => array_keys($pageIds)];
      }
      if ($reconcileProducts) {
        $operations[] = ['kind' => 'product_reconcile', 'ids' => array_values(array_unique($productIds))];
      }
      if ($products && !$incompleteProducts && !$skipProductReconcile) {
        $operations[] = ['kind' => 'product_status'];
      }
      $operations[] = ['kind' => 'status'];

      $sliceSignature = hash('sha256', serialize($operations));
      $sliceCursor = 0;
      if ($singleSlice) {
        if (!is_array($manualRequest)) {
          $manualRequest = [];
        }
        if (!isset($manualRequest['slice_signature']) || !hash_equals((string) $manualRequest['slice_signature'], $sliceSignature)) {
          $manualRequest['slice_signature'] = $sliceSignature;
          $manualRequest['slice_cursor'] = 0;
          $manualRequest['slice_initialized'] = FALSE;
          $manualRequest['pages_processed'] = 0;
          $manualRequest['products_processed'] = 0;
        }
        $manualRequest['pages_processed'] = max(0, (int) ($manualRequest['pages_processed'] ?? 0));
        $manualRequest['products_processed'] = max(0, (int) ($manualRequest['products_processed'] ?? 0));
        $sliceCursor = max(0, (int) ($manualRequest['slice_cursor'] ?? 0));
        if (empty($manualRequest['slice_initialized'])) {
          $this->saveOmissions($omittedPages, $omittedProducts);
          $this->dropBeforeSend(FALSE, $changedPages['sent_ids'], $pageResend);
          $this->dropBeforeSend(TRUE, $changedProducts['sent_ids'], $productResend);
          if ($pages && !$pageBatches) {
            $this->markAccepted(FALSE, $changedPages['hashes'], $changedPages['markers'], $changedPages['record_counts']);
          }
          if ($products && !$productBatches) {
            $this->markAccepted(TRUE, $changedProducts['hashes'], $changedProducts['markers'], $changedProducts['record_counts']);
          }
          $manualRequest['slice_initialized'] = TRUE;
        }
        if ($sliceCursor < count($operations)) {
          $operation = $operations[$sliceCursor];
          $manualRequest['slice_current_kind'] = (string) $operation['kind'];
          // A slice executes one API operation. Export time must not reduce its
          // network timeout.
          $requestTimeout = 20;
          $kind = $operation['kind'];
          if ($kind === 'page_batch') {
            $batch = $operation['payload'];
            $result = $this->sendWithRetry(function () use ($key, $chatContext, $batch, $envelope, $requestTimeout) {
                return $this->kra->siteKnowledge($key, 'documents', 'POST', [], array_merge($envelope, $chatContext, ['docs' => $batch]), $requestTimeout);
            });
            if ($this->knowledgeLimitReached($result['body'] ?? [])) {
              return array_merge(['ok' => TRUE, 'warning' => 'knowledge_limit_reached'], $plan);
            }
            if (!$this->successful($result) || $this->hasRejected($result['body'] ?? [])) {
              return array_merge($this->failure('documents_failed', $result), $plan);
            }
            $manualRequest['pages_processed'] += count($batch);
            if ((int) $operation['index'] === count($pageBatches) - 1 && $pages) {
              $this->markAccepted(FALSE, $changedPages['hashes'], $changedPages['markers'], $changedPages['record_counts']);
            }
          }
          elseif ($kind === 'product_batch') {
            $batch = $operation['payload'];
            $result = $this->sendWithRetry(function () use ($key, $chatContext, $batch, $envelope, $requestTimeout) {
                return $this->kra->siteKnowledge($key, 'products', 'POST', [], array_merge($envelope, $chatContext, ['products' => $batch]), $requestTimeout);
            });
            if ($this->knowledgeLimitReached($result['body'] ?? [])) {
              return array_merge(['ok' => TRUE, 'warning' => 'knowledge_limit_reached'], $plan);
            }
            if (!$this->successful($result) || $this->hasRejected($result['body'] ?? [])) {
              return array_merge($this->failure('products_failed', $result), $plan);
            }
            $manualRequest['products_processed'] += count($batch);
            if ((int) $operation['index'] === count($productBatches) - 1 && $products) {
              $this->markAccepted(TRUE, $changedProducts['hashes'], $changedProducts['markers'], $changedProducts['record_counts']);
            }
          }
          elseif ($kind === 'page_reconcile') {
            $result = $this->sendWithRetry(function () use ($key, $chatContext, $envelope, $pageIds, $requestTimeout) {
                return $this->kra->siteKnowledge($key, 'documents/reconcile', 'POST', [], array_merge($envelope, $chatContext, ['ids' => array_keys($pageIds)]), $requestTimeout);
            });
            if (!$this->successful($result)) {
              return array_merge($this->failure('reconcile_failed', $result), $plan);
            }
            $this->keepKindData(FALSE, $pageIds);
            $omittedPages = array_intersect_key($omittedPages, $pageIds);
            if ($force || $pageWeekly) {
              $this->rememberReconcile('doc_reconcile_at');
            }
          }
          elseif ($kind === 'product_reconcile') {
            $result = $this->sendWithRetry(function () use ($key, $chatContext, $envelope, $productIds, $requestTimeout) {
                return $this->kra->siteKnowledge($key, 'products/reconcile', 'POST', [], array_merge($envelope, $chatContext, ['ids' => array_values(array_unique($productIds))]), $requestTimeout);
            });
            if (!$this->successful($result)) {
              return array_merge($this->failure('products_reconcile_failed', $result), $plan);
            }
            $this->keepKindData(TRUE, $productRootIds);
            $omittedProducts = array_intersect_key($omittedProducts, $productRootIds);
            if ($force || $productWeekly) {
              $this->rememberReconcile('product_reconcile_at');
            }
          }
          elseif ($kind === 'status') {
            $status = $this->sendWithRetry(function () use ($key, $chatContext, $envelope, $requestTimeout) {
                return $this->kra->siteKnowledge($key, 'status', 'GET', array_merge(['site' => $envelope['site']], $chatContext), NULL, $requestTimeout);
            });
            if (!$this->successful($status)) {
              return array_merge($this->failure('status_failed', $status), $plan);
            }
            if ($this->knowledgeLimitReached($status['body'] ?? [])) {
              return array_merge(['ok' => TRUE, 'warning' => 'knowledge_limit_reached'], $plan);
            }
          }
          else {
            $productStatus = $this->sendWithRetry(function () use ($key, $chatContext, $envelope, $requestTimeout) {
                return $this->kra->siteKnowledge($key, 'products/status', 'GET', array_merge(['site' => $envelope['site']], $chatContext), NULL, $requestTimeout);
            });
            if ($this->successful($productStatus)) {
              $expected = $this->storedRecordCount(TRUE, $productRootIds);
              $productHashCount = $this->storedKindCount(TRUE);
              if ($this->remoteBehind($productStatus['body'] ?? [], 'items', $expected) || (($productStatus['body']['items'] ?? NULL) === 0 && $productHashCount > 0)) {
                $this->keepKindData(TRUE, []);
                $plan['resync'] = 'remote_behind';
              }
            }
          }
          $manualRequest['slice_cursor'] = ++$sliceCursor;
          unset($manualRequest['slice_current_kind']);
          if ($sliceCursor < count($operations)) {
            $pageDone = min($sliceCursor, count($pageBatches));
            $productDone = max(0, min(count($productBatches), $sliceCursor - count($pageBatches)));
            $progress = ['step' => $sliceCursor, 'total' => count($operations), 'pages_sent' => $pageDone,
              'pages_total' => count($pageBatches), 'products_sent' => $productDone, 'products_total' => count($productBatches),
              'pages_target' => count($pageIds), 'products_target' => count($productRootIds),
              'pages_processed' => $manualRequest['pages_processed'], 'products_processed' => $manualRequest['products_processed']];
            $state = $this->host->settingGet('sync_state', []);
            $state = is_array($state) ? $state : [];
            $state['manual_request'] = $manualRequest;
            $state['running'] = FALSE;
            $this->host->settingPut('sync_state', $state);
            return array_merge(['ok' => FALSE, 'slice_pending' => TRUE, 'progress' => $progress], $plan);
          }
        }
      }
      else {
        $this->saveOmissions($omittedPages, $omittedProducts);
        $this->dropBeforeSend(FALSE, $changedPages['sent_ids'], $pageResend);
        $this->dropBeforeSend(TRUE, $changedProducts['sent_ids'], $productResend);
        foreach ($pageBatches as $batch) {
          $result = $this->sendWithRetry(function () use ($key, $chatContext, $batch, $envelope) {
              return $this->kra->siteKnowledge($key, 'documents', 'POST', [], array_merge($envelope, $chatContext, ['docs' => $batch]));
          });
          if ($this->knowledgeLimitReached($result['body'] ?? [])) {
            return array_merge(['ok' => TRUE, 'warning' => 'knowledge_limit_reached'], $plan);
          }
          if (!$this->successful($result) || $this->hasRejected($result['body'] ?? [])) {
            return array_merge($this->failure('documents_failed', $result), $plan);
          }
        }
        if ($pages) {
          $this->markAccepted(FALSE, $changedPages['hashes'], $changedPages['markers'], $changedPages['record_counts']);
        }
        foreach ($productBatches as $batch) {
          $result = $this->sendWithRetry(function () use ($key, $chatContext, $batch, $envelope) {
              return $this->kra->siteKnowledge($key, 'products', 'POST', [], array_merge($envelope, $chatContext, ['products' => $batch]));
          });
          if ($this->knowledgeLimitReached($result['body'] ?? [])) {
            return array_merge(['ok' => TRUE, 'warning' => 'knowledge_limit_reached'], $plan);
          }
          if (!$this->successful($result) || $this->hasRejected($result['body'] ?? [])) {
            return array_merge($this->failure('products_failed', $result), $plan);
          }
        }
        if ($products) {
          $this->markAccepted(TRUE, $changedProducts['hashes'], $changedProducts['markers'], $changedProducts['record_counts']);
        }
      }
      // An empty export after earlier successful ones is more often caused by a
      // broken page source than by content removal. Reconciling with an empty
      // list would wipe the chat's knowledge. Keep previous documents until the
      // export is non-empty again.
      // Compute reconciliation before either execution path so scheduler runs
      // and checkpointed admin polls use the same complete-export guard.
      if ($reconcilePages && !$singleSlice) {
        $result = $this->sendWithRetry(function () use ($key, $chatContext, $envelope, $pageIds) {
            return $this->kra->siteKnowledge($key, 'documents/reconcile', 'POST', [], array_merge($envelope, $chatContext, ['ids' => array_keys($pageIds)]));
        });
        if (!$this->successful($result)) {
          return array_merge($this->failure('reconcile_failed', $result), $plan);
        }
        $this->keepKindData(FALSE, $pageIds);
        $omittedPages = array_intersect_key($omittedPages, $pageIds);
        if ($force || $pageWeekly) {
          $this->rememberReconcile('doc_reconcile_at');
        }
      }
      if ($reconcileProducts && !$singleSlice) {
        $result = $this->sendWithRetry(function () use ($key, $chatContext, $envelope, $productIds) {
            return $this->kra->siteKnowledge($key, 'products/reconcile', 'POST', [], array_merge($envelope, $chatContext, ['ids' => array_values(array_unique($productIds))]));
        });
        if (!$this->successful($result)) {
          return array_merge($this->failure('products_reconcile_failed', $result), $plan);
        }
        $this->keepKindData(TRUE, $productRootIds);
        $omittedProducts = array_intersect_key($omittedProducts, $productRootIds);
        if ($force || $productWeekly) {
          $this->rememberReconcile('product_reconcile_at');
        }
      }
      $status = [];
      if (!$singleSlice) {
        $status = $this->sendWithRetry(function () use ($key, $chatContext, $envelope) {
            return $this->kra->siteKnowledge($key, 'status', 'GET', array_merge(['site' => $envelope['site']], $chatContext), NULL);
        });
      }
      if (!$singleSlice && !$this->successful($status)) {
        return array_merge($this->failure('status_failed', $status), $plan);
      }
      if (!$singleSlice && $this->knowledgeLimitReached($status['body'] ?? [])) {
        $plan['warning'] = 'knowledge_limit_reached';
      }
      if (!$singleSlice && $pages && !$incompletePages && !$skipPageReconcile) {
        $expected = $this->storedRecordCount(FALSE, $pageIds);
        $pageHashCount = $this->storedKindCount(FALSE);
        if ($this->remoteBehind($status['body'] ?? [], 'docs', $expected) || (($status['body']['docs'] ?? NULL) === 0 && $pageHashCount > 0)) {
          $this->keepKindData(FALSE, []);
          $plan['resync'] = 'remote_behind';
        }
      }
      if ($products && !$incompleteProducts && !$skipProductReconcile && !$singleSlice) {
        $productStatus = $this->sendWithRetry(function () use ($key, $chatContext, $envelope) {
            return $this->kra->siteKnowledge($key, 'products/status', 'GET', array_merge(['site' => $envelope['site']], $chatContext), NULL);
        });
        $expected = $this->storedRecordCount(TRUE, $productRootIds);
        $productHashCount = $this->storedKindCount(TRUE);
        if ($this->successful($productStatus) && ($this->remoteBehind($productStatus['body'] ?? [], 'items', $expected) || (($productStatus['body']['items'] ?? NULL) === 0 && $productHashCount > 0))) {
          $this->keepKindData(TRUE, []);
          $plan['resync'] = 'remote_behind';
        }
      }
      $fingerprints = is_array($this->host->settingGet('sync_fingerprints', [])) ? $this->host->settingGet('sync_fingerprints', []) : [];
      if ($pages && !$incompletePages && !$skipPageReconcile) {
        $fingerprints['pages'] = $fingerprint;
      }
      if ($products && !$incompleteProducts && !$skipProductReconcile) {
        $fingerprints['products'] = $fingerprint;
      }
      $this->host->settingPut('sync_fingerprints', $fingerprints);
      $this->saveOmissions($omittedPages, $omittedProducts);
      $this->host->settingForget('sync_backoff');
      $state = $this->host->settingGet('sync_state', []);
      $state = is_array($state) ? $state : [];
      $state = array_replace($state, [
        'last_run' => gmdate('c'),
        'next_run' => NULL,
        'running' => FALSE,
        'error' => NULL,
      ]);
      if ($singleSlice) {
        $state['manual_request'] = $manualRequest;
        $state['manual_request']['slice_signature'] = NULL;
        $state['manual_request']['slice_cursor'] = NULL;
        $state['manual_request']['slice_initialized'] = FALSE;
      }
      if (isset($plan['export'])) {
        $state['warning'] = 'incomplete_export';
        $state['export'] = $plan['export'];
      }
      else {
        unset($state['warning'], $state['export']);
        if (!$singleSlice) {
          $state['last_success'] = gmdate('c');
        }
      }
      $this->host->settingPut('sync_state', $state);
      return array_merge(['ok' => TRUE], $plan);
    }
    catch (\LengthException $exception) {
      return ['ok' => FALSE, 'error' => 'page_too_large'];
    }
    finally {
      $this->host->lockRelease($lockName);
      $state = $this->host->settingGet('sync_state', []);
      if (is_array($state) && !empty($state['running'])) {
        $state['running'] = FALSE;
        $this->host->settingPut('sync_state', $state);
      }
    }
  }

  /**
   * Performs the collectPages operation.
   */
  private function collectPages(array &$walk): array {
    $docs = [];
    foreach ($this->host->pageDocuments() as $doc) {
      if (!is_array($doc)) {
        continue;
      }
      $public = $this->publicDocument($doc);
      if ($public === TRUE) {
        $docs[] = $doc;
      }
      elseif (is_string($public)) {
        $walk = $this->walkWithFailure($walk, 'pages', (string) ($doc['id'] ?? 'unknown'), $public);
      }
    }
    $walk = $this->mergeWalk($walk, $this->host->exportReport('pages'));
    return $docs;
  }

  /**
   * Performs the collectProducts operation.
   */
  private function collectProducts(int $cap, array &$walk): array {
    if ($cap < 1 || !$this->host->productsAvailable()) {
      $walk = $this->walkAtLimit($walk, TRUE, '');
      return [];
    }
    $products = [];
    foreach ($this->host->productRows($cap) as $product) {
      if (is_array($product) && isset($product['id'], $product['title'])) {
        $products[] = $product;
        if (count($products) >= $cap) {
          break;
        }
      }
    }
    $walk = $this->walkAtLimit($this->host->exportReport('products'), count($products) >= $cap, (string) (end($products)['id'] ?? ''));
    return $products;
  }

  /**
   * Performs the emptyWalk operation.
   */
  private function emptyWalk(): array {
    return ['complete' => TRUE, 'errors' => 0, 'failed' => [], 'omitted' => [], 'cursor' => NULL];
  }

  /**
   * Performs the collectIndex operation.
   */
  private function collectIndex(iterable $index, string $kind, int $limit): array {
    $rows = [];
    $observed = [];
    $atLimit = FALSE;
    $cursor = '';
    $indexFailed = FALSE;
    try {
      foreach ($index as $row) {
        if (!is_array($row) || !isset($row['id']) || (string) $row['id'] === '') {
          continue;
        }
        $id = (string) $row['id'];
        if (isset($observed[$id])) {
          continue;
        }
        $observed[$id] = TRUE;
        if (array_key_exists('public', $row) && !$row['public']) {
          continue;
        }
        if (count($rows) >= $limit) {
          $atLimit = TRUE;
          break;
        }
        $rows[$id] = [
          'id' => $id,
          'marker' => isset($row['marker']) && is_scalar($row['marker']) ? (string) $row['marker'] : NULL,
          'variation_ids' => isset($row['variation_ids']) && is_array($row['variation_ids']) ? array_values(array_map('strval', $row['variation_ids'])) : [],
          'url' => isset($row['url']) ? (string) $row['url'] : NULL,
        ];
        $cursor = $id;
      }
    }
    catch (\Throwable $exception) {
      $indexFailed = TRUE;
    }
    $walk = $this->host->exportReport($kind);
    if (!is_array($walk)) {
      $walk = $this->emptyWalk();
    }
    if ($indexFailed) {
      $walk = $this->walkWithFailure($walk, $kind, 'index_failed');
    }
    if ($atLimit || count($rows) >= $limit) {
      $walk = $this->walkAtLimit($walk, TRUE, $cursor);
    }
    return ['rows' => $rows, 'walk' => $walk, 'observed' => count($observed)];
  }

  /**
   * Performs the buildPagesByIds operation.
   */
  private function buildPagesByIds(array $ids, array &$current, array &$markers, array &$walk, array &$omitted): array {
    if (!$ids) {
      return [];
    }
    $documents = [];
    $found = [];
    try {
      foreach ($this->host->pageDocumentsByIds($ids) as $doc) {
        if (!is_array($doc) || !isset($doc['id'])) {
          continue;
        }
        $id = (string) $doc['id'];
        if (!isset($current[$id])) {
          continue;
        }
        $found[$id] = TRUE;
        $public = $this->publicDocument($doc);
        if ($public === FALSE) {
          unset($current[$id], $markers[$id]);
          $omitted[$id] = TRUE;
          continue;
        }
        if (is_string($public)) {
          $walk = $this->walkWithFailure($walk, 'pages', $id, $public);
          continue;
        }
        $documents[] = $doc;
        unset($omitted[$id]);
      }
    }
    catch (\Throwable $exception) {
      $walk = $this->walkWithFailure($walk, 'pages', 'build_failed');
    }
    $report = $this->host->exportReport('pages');
    $omittedIds = array_fill_keys(array_map('strval', (array) ($report['omitted'] ?? [])), TRUE);
    $reportedFailures = [];
    foreach ((array) ($report['failed'] ?? []) as $failure) {
      if (is_array($failure) && isset($failure['id'])) {
        $reportedFailures[(string) $failure['id']] = TRUE;
      }
    }
    foreach ($ids as $id) {
      if (isset($found[$id])) {
        continue;
      }
      if (isset($omittedIds[(string) $id])) {
        unset($current[$id], $markers[$id]);
        $omitted[$id] = TRUE;
      }
      elseif (!isset($reportedFailures[(string) $id])) {
        $walk = $this->walkWithFailure($walk, 'pages', (string) $id);
      }
    }
    if (is_array($report) && empty($report['complete'])) {
      $walk = $this->mergeWalk($walk, $report);
    }
    return $documents;
  }

  /**
   * Performs the buildProductsByIds operation.
   */
  private function buildProductsByIds(array $ids, array &$current, array &$markers, array &$walk, array &$omitted): array {
    if (!$ids) {
      return [];
    }
    $products = [];
    $found = [];
    try {
      foreach ($this->host->productDocumentsByIds($ids) as $product) {
        if (!is_array($product) || !isset($product['id'])) {
          continue;
        }
        $id = (string) $product['id'];
        if (!isset($current[$id])) {
          continue;
        }
        $found[$id] = TRUE;
        $products[] = $product;
        unset($omitted[$id]);
      }
    }
    catch (\Throwable $exception) {
      $walk = $this->walkWithFailure($walk, 'products', 'build_failed');
    }
    $report = $this->host->exportReport('products');
    $omittedIds = array_fill_keys(array_map('strval', (array) ($report['omitted'] ?? [])), TRUE);
    $reportedFailures = [];
    foreach ((array) ($report['failed'] ?? []) as $failure) {
      if (is_array($failure) && isset($failure['id'])) {
        $reportedFailures[(string) $failure['id']] = TRUE;
      }
    }
    foreach ($ids as $id) {
      if (isset($found[$id])) {
        continue;
      }
      if (isset($omittedIds[(string) $id])) {
        unset($current[$id], $markers[$id]);
        $omitted[$id] = TRUE;
      }
      elseif (!isset($reportedFailures[(string) $id])) {
        $walk = $this->walkWithFailure($walk, 'products', (string) $id);
      }
    }
    if (is_array($report) && empty($report['complete'])) {
      $walk = $this->mergeWalk($walk, $report);
    }
    return $products;
  }

  /**
   * Performs the walkWithFailure operation.
   */
  private function walkWithFailure(array $walk, string $kind, string $id, string $reason = 'build_failed'): array {
    $walk['complete'] = FALSE;
    $walk['errors'] = (int) ($walk['errors'] ?? 0) + 1;
    if (count((array) ($walk['failed'] ?? [])) < 20) {
      $walk['failed'][] = ['id' => $id, 'reason' => $reason];
    }
    return $walk;
  }

  /**
   * Performs the mergeWalk operation.
   */
  private function mergeWalk(array $walk, array $report): array {
    $walk['complete'] = !empty($walk['complete']) && !empty($report['complete']);
    $walk['errors'] = max((int) ($walk['errors'] ?? 0), (int) ($report['errors'] ?? 0));
    $walk['failed'] = array_slice(array_merge((array) ($walk['failed'] ?? []), (array) ($report['failed'] ?? [])), 0, 20);
    $walk['omitted'] = array_values(array_unique(array_merge((array) ($walk['omitted'] ?? []), (array) ($report['omitted'] ?? []))));
    $walk['cursor'] = $walk['cursor'] ?? ($report['cursor'] ?? NULL);
    return $walk;
  }

  /**
   * A walk that filled its limit may have left documents behind, so it counts as incomplete. */

  /**
   * Performs the walkAtLimit operation.
   */
  private function walkAtLimit(array $walk, bool $atLimit, string $cursor): array {
    if ($atLimit) {
      $walk['complete'] = FALSE;
      $walk['cursor'] = $walk['cursor'] ?? $cursor;
    }
    return $walk;
  }

  /**
   * Performs the publicDocument operation.
   */
  private function publicDocument(array $doc) {
    if (!isset($doc['url']) || !is_string($doc['url'])) {
      return 'invalid_document_url';
    }
    $url = parse_url($doc['url']);
    $home = parse_url($this->host->siteHome());
    if (!is_array($url) || !is_array($home) || !isset($url['host']) ||
          !in_array(strtolower((string) ($url['scheme'] ?? '')), ['http', 'https'], TRUE) || isset($url['user']) || isset($url['pass'])) {
      return 'invalid_document_url';
    }
    if (strtolower((string) $url['host']) !== strtolower((string) ($home['host'] ?? $this->host->siteHost()))) {
      return 'site_host_mismatch';
    }
    $path = strtolower(rawurldecode((string) ($url['path'] ?? '/')));
    return preg_match('#(?:^|/)(?:admin|administrator|login|user/login|account|my-account|cart|checkout|basket|order|wp-admin)(?:/|$)#', $path) !== 1 ? TRUE : FALSE;
  }

  /**
   * Performs the changedPages operation.
   */
  private function changedPages(array $docs, bool $force, array $markers = []): array {
    $payload = [];
    $hashes = [];
    $acceptedMarkers = [];
    $recordCounts = [];
    $sentIds = [];
    $stored = $this->storedHashes();
    foreach ($docs as $doc) {
      $id = (string) ($doc['id'] ?? '');
      if ($id === '') {
        continue;
      }
      $hash = $this->batcher->docHash($doc);
      $hashes[$id] = $hash;
      $acceptedMarkers[$id] = $markers[$id] ?? NULL;
      $parts = $this->batcher->parts($doc);
      $recordCounts[$id] = count($parts);
      if ($force || !isset($stored[$id]) || !hash_equals((string) $stored[$id], $hash)) {
        $sentIds[$id] = TRUE;
        foreach ($parts as $part) {
          $payload[] = $part;
        }
      }
    }
    return [
      'payload' => $payload,
      'hashes' => $hashes,
      'markers' => $acceptedMarkers,
      'record_counts' => $recordCounts,
      'sent_ids' => array_keys($sentIds),
    ];
  }

  /**
   * Performs the changedProducts operation.
   */
  private function changedProducts(array $products, bool $force, array $markers = []): array {
    $payload = [];
    $hashes = [];
    $acceptedMarkers = [];
    $recordCounts = [];
    $sentIds = [];
    $stored = $this->storedHashes();
    foreach ($products as $product) {
      $id = (string) ($product['id'] ?? '');
      if ($id === '') {
        continue;
      }
      $key = 'product:' . $id;
      $hash = $this->batcher->productHash($product);
      $hashes[$key] = $hash;
      $acceptedMarkers[$key] = $markers[$id] ?? NULL;
      $variationIds = isset($product['variation_ids']) && is_array($product['variation_ids']) ? $product['variation_ids'] : array_column((array) ($product['variations'] ?? []), 'id');
      $recordCounts[$key] = 1 + count(array_unique(array_map('strval', $variationIds)));
      if ($force || !isset($stored[$key]) || !hash_equals((string) $stored[$key], $hash)) {
        $payload[] = $product;
        $sentIds[$key] = TRUE;
      }
    }
    return [
      'payload' => $payload,
      'hashes' => $hashes,
      'markers' => $acceptedMarkers,
      'record_counts' => $recordCounts,
      'sent_ids' => array_keys($sentIds),
    ];
  }

  /**
   * Performs the sendWithRetry operation.
   */
  private function sendWithRetry(callable $call): array {
    try {
      return $call();
    }
    catch (\Throwable $exception) {
      return ['status' => 0, 'body' => ['error' => 'connection_error'], 'retry_after' => 0];
    }
  }

  /**
   * Performs the failure operation.
   */
  private function failure(string $error, array $result): array {
    $status = (int) ($result['status'] ?? 0);
    $bodyCode = $result['body']['code'] ?? NULL;
    $clientError = is_string($bodyCode) && preg_match('/^[a-z0-9_]+$/i', $bodyCode) ? $bodyCode : NULL;
    if ($status === 429) {
      $delay = max(
        30,
        (int) ($result['retry_after'] ?? ($result['body']['retry_after'] ?? 30)),
      );
      $this->rememberBackoff($delay, 'rate_limited');
      return [
        'ok' => FALSE,
        'error' => 'rate_limited',
        'status' => $status,
        'next_attempt_at' => gmdate('c', time() + $delay),
      ];
    }
    if ($status === 401) {
      $reported = $clientError ?: 'reconnect';
      $this->storeSyncError($reported, NULL);
      return ['ok' => FALSE, 'error' => $reported, 'status' => 401];
    }
    if ($status === 0 || $status >= 500) {
      $state = $this->host->settingGet('sync_backoff', []);
      $attempt = min(10, (int) (is_array($state) ? ($state['attempt'] ?? 0) : 0) + 1);
      $delay = min(1800, 30 * (2 ** ($attempt - 1)));
      $this->rememberBackoff($delay, 'server_or_connection_error', $attempt);
      return ['ok' => FALSE, 'error' => $error, 'status' => $status, 'next_attempt_at' => gmdate('c', time() + $delay)];
    }
    $reported = in_array($status, [403, 422], TRUE) && $clientError ? $clientError : $error;
    $this->storeSyncError($reported, NULL);
    return ['ok' => FALSE, 'error' => $reported, 'status' => $status];
  }

  /**
   * Performs the rememberBackoff operation.
   */
  private function rememberBackoff(int $seconds, string $error, int $attempt = 0): void {
    $next = gmdate('c', time() + max(1, $seconds));
    $this->host->settingPut('sync_backoff', ['attempt' => $attempt, 'next_attempt_at' => $next, 'error' => $error]);
    $this->storeSyncError($error, $next);
  }

  /**
   * Performs the storeSyncError operation.
   */
  private function storeSyncError(string $error, ?string $next): void {
    $state = $this->host->settingGet('sync_state', []);
    $state = is_array($state) ? $state : [];
    $this->host->settingPut('sync_state', array_replace($state, [
      'last_run' => gmdate('c'),
      'next_run' => $next,
      'running' => FALSE,
      'error' => $error,
    ]));
  }

  /**
   * Performs the successful operation.
   */
  private function successful(array $result): bool {
    return (int) ($result['status'] ?? 0) >= 200 && (int) ($result['status'] ?? 0) < 300;
  }

  /**
   * Performs the hasRejected operation.
   */
  private function hasRejected($body): bool {
    if (!is_array($body)) {
      return FALSE;
    }
    foreach ((array) ($body['results'] ?? []) as $result) {
      if (is_array($result) && ($result['status'] ?? '') === 'rejected') {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Performs the knowledgeLimitReached operation.
   */
  private function knowledgeLimitReached($body): bool {
    if (!is_array($body)) {
      return FALSE;
    }
    if (isset($body['indexing']['dropped']) && (int) $body['indexing']['dropped'] > 0) {
      return TRUE;
    }
    $codes = ['knowledge_limit_reached', 'kb_limit_reached', 'limit_chunks', 'limit_docs', 'limit_chars'];
    $code = (string) ($body['code'] ?? $body['error'] ?? '');
    if (in_array($code, $codes, TRUE)) {
      return TRUE;
    }
    foreach ((array) ($body['results'] ?? []) as $result) {
      if (is_array($result) && in_array((string) ($result['reason'] ?? ''), $codes, TRUE)) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Performs the storedHashes operation.
   */
  private function storedHashes(): array {
    $hashes = $this->host->settingGet('sync_hashes', []);
    return is_array($hashes) ? $hashes : [];
  }

  /**
   * Performs the storedMarkers operation.
   */
  private function storedMarkers(): array {
    $markers = $this->host->settingGet('sync_markers', []);
    return is_array($markers) ? $markers : [];
  }

  /**
   * Performs the storedOmissions operation.
   */
  private function storedOmissions(): array {
    $omitted = $this->host->settingGet('sync_omitted', []);
    $omitted = is_array($omitted) ? $omitted : [];
    return [
      'pages' => array_fill_keys(array_map('strval', (array) ($omitted['pages'] ?? [])), TRUE),
      'products' => array_fill_keys(array_map('strval', (array) ($omitted['products'] ?? [])), TRUE),
    ];
  }

  /**
   * Performs the saveOmissions operation.
   */
  private function saveOmissions(array $pages, array $products): void {
    $this->host->settingPut('sync_omitted', [
      'pages' => array_map('strval', array_keys($pages)),
      'products' => array_map('strval', array_keys($products)),
    ]);
  }

  /**
   * Performs the hadSentIds operation.
   */
  private function hadSentIds(bool $products): bool {
    $hashes = $this->host->settingGet('sync_hashes', []);
    if (!is_array($hashes)) {
      return FALSE;
    }
    foreach (array_keys($hashes) as $id) {
      if ((strpos((string) $id, 'product:') === 0) === $products) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Performs the dropBeforeSend operation.
   */
  private function dropBeforeSend(bool $products, array $ids, bool $dropHash): void {
    if (!$ids) {
      return;
    }
    $hashes = $this->storedHashes();
    $markers = $this->storedMarkers();
    $counts = $this->storedRecordCounts();
    foreach ($ids as $id) {
      $key = $products ? (string) $id : (string) $id;
      unset($markers[$key]);
      if ($dropHash) {
        unset($hashes[$key], $counts[$key]);
      }
    }
    $this->host->settingPut('sync_markers', $markers);
    if ($dropHash) {
      $this->host->settingPut('sync_hashes', $hashes);
      $this->host->settingPut('sync_record_counts', $counts);
    }
  }

  /**
   * Performs the markAccepted operation.
   */
  private function markAccepted(bool $products, array $hashes, array $markers, array $counts): void {
    $storedHashes = $this->storedHashes();
    $storedMarkers = $this->storedMarkers();
    $storedCounts = $this->storedRecordCounts();
    foreach ($hashes as $id => $hash) {
      $storedHashes[$id] = $hash;
      $storedCounts[$id] = (int) ($counts[$id] ?? 1);
      if (isset($markers[$id])) {
        $storedMarkers[$id] = (string) $markers[$id];
      }
      else {
        unset($storedMarkers[$id]);
      }
    }
    $this->host->settingPut('sync_hashes', $storedHashes);
    $this->host->settingPut('sync_markers', $storedMarkers);
    $this->host->settingPut('sync_record_counts', $storedCounts);
  }

  /**
   * Performs the keepKindData operation.
   */
  private function keepKindData(bool $products, array $keep): void {
    $hashes = $this->storedHashes();
    $markers = $this->storedMarkers();
    $counts = $this->storedRecordCounts();
    foreach ([$hashes, $markers, $counts] as $index => $unused) {
      $map = $index === 0 ? $hashes : ($index === 1 ? $markers : $counts);
      foreach (array_keys($map) as $id) {
        $isProduct = strpos((string) $id, 'product:') === 0;
        if ($isProduct !== $products) {
          continue;
        }
        $root = $isProduct ? substr((string) $id, 8) : (string) $id;
        if (!isset($keep[$root])) {
          unset($map[$id]);
        }
      }
      if ($index === 0) {
        $hashes = $map;
      }
      elseif ($index === 1) {
        $markers = $map;
      }
      else {
        $counts = $map;
      }
    }
    $this->host->settingPut('sync_hashes', $hashes);
    $this->host->settingPut('sync_markers', $markers);
    $this->host->settingPut('sync_record_counts', $counts);
  }

  /**
   * Performs the storedIdsDiffer operation.
   */
  private function storedIdsDiffer(bool $products, array $current): bool {
    $stored = [];
    foreach (array_keys($this->storedHashes()) as $id) {
      $isProduct = strpos((string) $id, 'product:') === 0;
      if ($isProduct !== $products) {
        continue;
      }
      $root = $isProduct ? substr((string) $id, 8) : (string) $id;
      $stored[$root] = TRUE;
    }
    if (count($stored) !== count($current)) {
      return TRUE;
    }
    foreach ($current as $id => $present) {
      if (!isset($stored[(string) $id])) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Performs the storedRecordCounts operation.
   */
  private function storedRecordCounts(): array {
    $counts = $this->host->settingGet('sync_record_counts', []);
    return is_array($counts) ? $counts : [];
  }

  /**
   * Performs the storedKindCount operation.
   */
  private function storedKindCount(bool $products): int {
    $count = 0;
    foreach (array_keys($this->storedHashes()) as $id) {
      if ((strpos((string) $id, 'product:') === 0) === $products) {
        $count++;
      }
    }
    return $count;
  }

  /**
   * Performs the storedRecordCount operation.
   */
  private function storedRecordCount(bool $products, array $current): int {
    $hashes = $this->storedHashes();
    $counts = $this->storedRecordCounts();
    $expected = 0;
    foreach ($current as $id => $present) {
      $key = $products ? 'product:' . (string) $id : (string) $id;
      if (isset($hashes[$key])) {
        $expected += max(1, (int) ($counts[$key] ?? 1));
      }
    }
    return $expected;
  }

  /**
   * Performs the exportFingerprint operation.
   */
  private function exportFingerprint(array $options): string {
    $value = ['pages' => $options['pages'] ?? [], 'products' => $options['products'] ?? []];
    $this->sortFingerprint($value);
    $json = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    return hash('sha256', is_string($json) ? $json : '{}');
  }

  /**
   * Performs the sortFingerprint operation.
   */
  private function sortFingerprint(array &$value): void {
    foreach ($value as &$item) {
      if (is_array($item)) {
        $this->sortFingerprint($item);
      }
    }
    unset($item);
    if (array_keys($value) !== range(0, count($value) - 1)) {
      ksort($value);
    }
  }

  /**
   * Performs the reconcileDue operation.
   */
  private function reconcileDue(array $schedule, string $key): bool {
    if (empty($schedule[$key])) {
      return TRUE;
    }
    $last = strtotime((string) $schedule[$key]);
    return $last === FALSE || $last <= time() - 7 * 86400;
  }

  /**
   * Performs the rememberReconcile operation.
   */
  private function rememberReconcile(string $key): void {
    $schedule = $this->host->settingGet('sync_reconcile_at', []);
    $schedule = is_array($schedule) ? $schedule : [];
    $schedule[$key] = gmdate('c');
    $this->host->settingPut('sync_reconcile_at', $schedule);
  }

  /**
   * Performs the productPayloadIdsFromIds operation.
   */
  private function productPayloadIdsFromIds(array $ids): array {
    return array_map(function ($id) {
      return 'product:' . (string) $id;
    }, $ids);
  }

  /**
   * Checks whether the remote server has fewer records than the local export.
   *
   * Fewer records mean documents were lost or a different chat was linked. The
   * next run sends all records again.
   */
  private function remoteBehind($body, string $field, int $expected): bool {
    return is_array($body) && isset($body[$field]) && is_numeric($body[$field]) && (int) $body[$field] < $expected;
  }

  /**
   * Performs the productCap operation.
   */
  private function productCap(): int {
    return PHP_INT_MAX;
  }

  /**
   * Performs the productIds operation.
   */
  private function productIds(array $products): array {
    $ids = [];
    foreach ($products as $product) {
      $id = (string) ($product['id'] ?? '');
      if ($id === '') {
        continue;
      }
      $ids[] = $id;
      $variationIds = $product['variation_ids'] ?? array_column((array) ($product['variations'] ?? []), 'id');
      foreach ((array) $variationIds as $variation) {
        if ((string) $variation !== '') {
          $ids[] = $id . '#' . (string) $variation;
        }
      }
    }
    return array_values(array_unique($ids));
  }

  /**
   * Performs the productPayloadIds operation.
   */
  private function productPayloadIds(array $products): array {
    $ids = [];
    foreach ($products as $product) {
      if (isset($product['id'])) {
        $ids[] = 'product:' . (string) $product['id'];
      }
    }
    return array_values(array_unique($ids));
  }

}
