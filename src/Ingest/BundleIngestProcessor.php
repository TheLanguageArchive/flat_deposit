<?php

namespace Drupal\flat_deposit\Ingest;

use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\Cache\Cache;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Link;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\Core\KeyValueStore\KeyValueStoreInterface;
use Drupal\Core\Url;
use Drupal\file\Entity\File;
use Drupal\flat_deposit\Entity\FlatBundle;
use Drupal\flat_deposit\Entity\FlatBundleInterface;
use Drupal\flat_deposit\Entity\FlatReport;
use Drupal\flat_deposit\Helper\FlatBundleHelper;

/**
 * Runs the existing bundle ingest pipeline outside an HTTP request.
 */
final class BundleIngestProcessor {

  /**
   * Prefix of the per-bundle job records in flat_deposit.ingest_job_store.
   */
  public const JOB_KEY_PREFIX = 'flat_deposit.doorkeeper_job.';

  /**
   * Consecutive failed DoorKeeper status checks tolerated before review.
   */
  public const STATUS_FAILURE_LIMIT = 5;

  /**
   * Seconds a run of failed status checks may last before review.
   *
   * A DoorKeeper restart or a short network problem during a long archive
   * must not send a running job to operator recovery.
   */
  public const STATUS_FAILURE_WINDOW = 1800;

  /**
   * @param \Closure|null $doorkeeperFactory
   *   Optional factory for the DoorKeeper client (used by tests).
   */
  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly ModuleHandlerInterface $moduleHandler,
    private readonly KeyValueStoreInterface $state,
    private readonly LockBackendInterface $lock,
    private readonly FileSystemInterface $fileSystem,
    private readonly LoggerChannelInterface $logger,
    private readonly \Drupal\Core\Queue\QueueFactory $queueFactory,
    private readonly \Drupal\Core\Database\Connection $database,
    private readonly ?\Closure $doorkeeperFactory = NULL,
  ) {}

  private function jobKey(int $bundle_id): string {
    return self::JOB_KEY_PREFIX . $bundle_id;
  }

  /**
   * Whether a job record forbids deleting or editing its bundle.
   *
   * Every phase except "complete" means DoorKeeper may still read the staged
   * data, or an operator still has to decide what happened.
   */
  public static function jobBlocksChanges(?array $job): bool {
    return !empty($job) && ($job['phase'] ?? '') !== 'complete';
  }

  /**
   * Returns the DoorKeeper client.
   */
  private function doorkeeper(): object {
    if ($this->doorkeeperFactory) {
      return ($this->doorkeeperFactory)();
    }
    $this->moduleHandler->loadInclude('flat_deposit', 'php', 'Helpers/IngestService/Doorkeeper');
    return new \Doorkeeper();
  }

  /**
   * Performs one status request; transport errors are reported as HTTP 0.
   *
   * @return array{code: int, body: string}
   */
  private function statusResponse(string $sip_id): array {
    try {
      $response = $this->doorkeeper()->getStatusResponse($sip_id);
      return ['code' => (int) ($response['code'] ?? 0), 'body' => (string) ($response['body'] ?? '')];
    }
    catch (\Throwable $e) {
      $this->logger->warning('DoorKeeper status request for SIP @sip failed: @error', ['@sip' => $sip_id, '@error' => $e->getMessage()]);
      return ['code' => 0, 'body' => ''];
    }
  }

  /** Persists acceptance and the runnable job in one database transaction. */
  public function schedule(int $bundle_id, bool $validate_only, int $requester_uid): void {
    $key = $this->jobKey($bundle_id);
    if (!$this->lock->acquire($key . '.dispatch', 3600.0)) {
      throw new \RuntimeException('This bundle already has an active job.');
    }
    try {
      $previous = $this->state->get($key, []);
      if ($previous && ($previous['phase'] ?? '') !== 'complete') {
        throw new \RuntimeException('This bundle has a pending job or needs operator recovery.');
      }
      $this->buildClient($bundle_id, $validate_only, $requester_uid);
      $bundle = $this->entityTypeManager->getStorage('flat_bundle')->load($bundle_id);
      $job = [
        'bundle_id' => $bundle_id, 'validate_only' => $validate_only,
        'requester_uid' => $requester_uid, 'job_id' => bin2hex(random_bytes(16)),
        'sip_id' => '', 'started' => time(), 'phase' => 'queued',
      ];
      $transaction = $this->database->startTransaction();
      try {
        // Explicit database queue: shares the transaction with status/state.
        $queue = $this->queueFactory->get('flat_deposit_bundle_ingest', TRUE);
        if (!$queue instanceof \Drupal\Core\Queue\DatabaseQueue) throw new \RuntimeException('Bundle ingest requires the database queue backend.');
        if (!$queue->createItem($job)) throw new \RuntimeException('Unable to queue ingest.');
        $this->state->set($key, $job);
        $bundle->setStatus($validate_only ? FlatBundle::STATUS_VALIDATING : FlatBundle::STATUS_ARCHIVING)->save();
      }
      catch (\Throwable $e) {
        $transaction->rollBack();
        throw $e;
      }
      unset($transaction);
    }
    finally { $this->lock->release($key . '.dispatch'); }
  }

  /** Processes a durable request once; never blindly repeats uncertain work. */
  public function processQueued(array $queued): void {
    $id = (int) ($queued['bundle_id'] ?? 0);
    $key = $this->jobKey($id);
    if (!$this->lock->acquire($key . '.dispatch', 3600.0)) {
      throw new \Drupal\Core\Queue\RequeueException('Bundle job is still running.');
    }
    try {
      $job = $this->state->get($key, []);
      if (empty($queued['job_id']) || ($job['job_id'] ?? '') !== $queued['job_id']
        || in_array($job['phase'] ?? '', ['complete', 'needs_review'], TRUE)) return;
      if (($job['phase'] ?? '') === 'resume_submitting') {
        $this->needsReview($id, $job, 'Worker stopped during resume submission. Reconcile the existing SIP before retrying.');
        return;
      }
      // A SIP ID is persisted before the HTTP submission. Poll that SIP;
      // retransmitting could create a second ingest after a lost response.
      if (!empty($job['sip_id'])) return;
      if (($job['phase'] ?? '') !== 'queued') {
        $this->needsReview($id, $job, 'Worker stopped during SIP preparation. Inspect staged files before retrying.');
        return;
      }
      $job['phase'] = 'preparing';
      $this->state->set($key, $job);
      try {
        $this->dispatch($id, (bool) $job['validate_only'], (int) $job['requester_uid']);
      }
      catch (\Throwable $e) {
        $job = $this->state->get($key, $job);
        if (($job['phase'] ?? '') === 'resume_submitting') {
          // The old SIP still has a successful validation result. Until PUT
          // is acknowledged, polling it could mistake that for archive success.
          $this->needsReview($id, $job, 'Resume submission was uncertain. Reconcile the validated SIP before retrying. ' . $e->getMessage());
        }
        elseif (empty($job['sip_id'])) {
          // Nothing reached DoorKeeper. Ordinary failures (CMDI or file
          // problems, a refused freeze move, a missing parent) have been
          // rolled back by the ingest pipeline and leave an ordinary failed
          // bundle that can be re-opened and validated again. Anything that
          // was not cleanly rolled back still needs an operator.
          $problem = $this->unsubmittedFailureProblem($id, !empty($job['validate_only']), $e);
          if ($problem === NULL) {
            $this->completeUnsubmittedFailure($id, $job, $e);
          }
          else {
            $job['review_detail'] = $problem;
            $this->needsReview($id, $job, $e->getMessage());
          }
        }
        else {
          $this->logger->warning('Submission response for SIP @sip was uncertain; status polling will reconcile it: @error', ['@sip' => $job['sip_id'], '@error' => $e->getMessage()]);
        }
      }
    }
    finally { $this->lock->release($key . '.dispatch'); }
  }

  private function needsReview(int $id, array $job, string $reason): void {
    // Recorded so the recovery command knows whether polling may resume.
    $job['review_phase'] = (string) ($job['phase'] ?? '');
    $job['phase'] = 'needs_review';
    $job['recovery_reason'] = $reason;
    $job['review_since'] = time();
    $this->state->set($this->jobKey($id), $job);
    $storage = $this->entityTypeManager->getStorage('flat_bundle');
    $storage->resetCache([$id]);
    $bundle = $storage->load($id);
    if ($bundle) $bundle->setStatus(!empty($job['validate_only']) ? FlatBundle::STATUS_FAILED : FlatBundle::STATUS_ARCHIVE_FAILED)->save();
    $this->logger->error('Bundle @id needs operator recovery: @reason', ['@id' => $id, '@reason' => $reason]);
  }

  /**
   * Returns why an unsubmitted failure needs an operator, or NULL if clean.
   */
  private function unsubmittedFailureProblem(int $id, bool $validate_only, \Throwable $e): ?string {
    // Raised before the SIP touched any staged file.
    if ($e instanceof BundlePreconditionException) {
      return NULL;
    }
    // IngestFactory rolls a failed SIP back before rethrowing this type. Any
    // other exception (including one thrown by the rollback itself) leaves
    // the staging state unknown.
    if (!$e instanceof \IngestServiceException) {
      return 'The failure was not rolled back by the ingest pipeline.';
    }
    $storage = $this->entityTypeManager->getStorage('flat_bundle');
    $storage->resetCache([$id]);
    $bundle = $storage->load($id);
    if (!$bundle instanceof FlatBundleInterface) {
      return NULL;
    }
    $problems = $this->stagingProblems($bundle);
    // A failed validation returns data and metadata to their editable place;
    // if they are still frozen, the rollback did not complete.
    if ($validate_only) {
      $problems = array_merge($problems, $this->frozenStaging($bundle));
    }
    return $problems ? implode(' ', $problems) : NULL;
  }

  /**
   * Lists staged data or metadata that cannot be found.
   *
   * @return string[]
   */
  private function stagingProblems(FlatBundleInterface $bundle): array {
    $problems = [];
    if (!FlatBundleHelper::isFolderlessUpdate($bundle)) {
      $location = (string) $bundle->getLocation();
      if ($location === '') {
        $problems[] = 'The bundle has no data location.';
      }
      elseif (!file_exists($location)) {
        $problems[] = sprintf('The bundle data location %s does not exist.', $location);
      }
    }
    $cmdi = $this->cmdiUri($bundle);
    if ($cmdi === NULL) {
      $problems[] = 'The bundle has no CMDI file.';
    }
    elseif (!file_exists($cmdi)) {
      $problems[] = sprintf('The bundle CMDI file %s does not exist.', $cmdi);
    }
    return $problems;
  }

  /**
   * Lists staged data or metadata that is still in the freeze area.
   *
   * @return string[]
   */
  private function frozenStaging(FlatBundleInterface $bundle): array {
    $frozen = [];
    $location = (string) $bundle->getLocation();
    if (str_starts_with($location, 'freeze://')) {
      $frozen[] = sprintf('The bundle data is still frozen at %s.', $location);
    }
    $cmdi = (string) $this->cmdiUri($bundle);
    if (str_starts_with($cmdi, 'freeze://')) {
      $frozen[] = sprintf('The bundle CMDI file is still frozen at %s.', $cmdi);
    }
    return $frozen;
  }

  private function cmdiUri(FlatBundleInterface $bundle): ?string {
    $file_id = $bundle->get('flat_cmdi_file')->target_id;
    if (!$file_id) {
      return NULL;
    }
    $file = $this->entityTypeManager->getStorage('file')->load($file_id);
    return $file ? (string) $file->getFileUri() : NULL;
  }

  /**
   * Settles a cleanly failed, unsubmitted job as an ordinary failure.
   *
   * The bundle becomes "failed" (validation) or "archive_failed" (archiving)
   * and the job record "complete", so the depositor can re-open, correct
   * and retry the bundle through the normal actions.
   */
  private function completeUnsubmittedFailure(int $id, array $job, \Throwable $e): void {
    $validate_only = !empty($job['validate_only']);
    $storage = $this->entityTypeManager->getStorage('flat_bundle');
    $storage->resetCache([$id]);
    $bundle = $storage->load($id);
    if ($bundle instanceof FlatBundleInterface) {
      $failed = $validate_only ? FlatBundle::STATUS_FAILED : FlatBundle::STATUS_ARCHIVE_FAILED;
      if ($bundle->getStatus() !== $failed) {
        $bundle->setStatus($failed)->save();
      }
    }
    $job['phase'] = 'complete';
    $job['outcome'] = 'failed';
    $job['failure_reason'] = $e->getMessage();
    $job['completed'] = time();
    $this->state->set($this->jobKey($id), $job);
    // The SIP rollback already reported IngestServiceExceptions.
    if ($bundle instanceof FlatBundleInterface && !$e instanceof \IngestServiceException) {
      $this->createReportSafely($bundle, $validate_only, FALSE, [$e->getMessage()]);
    }
    $this->logger->notice('Bundle @id was not submitted and failed cleanly; it can be retried: @reason', [
      '@id' => $id,
      '@reason' => $e->getMessage(),
    ]);
  }

  /**
   * Prepares and immediately hands a bundle to DoorKeeper.
   */
  public function dispatch(int $bundle_id, bool $validate_only, int $requester_uid): string {
    [$client, $requester_name] = $this->buildClient($bundle_id, $validate_only, $requester_uid);
    $bundle = $this->entityTypeManager->getStorage('flat_bundle')->load($bundle_id);
    if (!$validate_only && $bundle) {
      $validated_sip = (string) $bundle->get('flat_validated_sip_id')->value;
      $saved_fingerprint = (string) $bundle->get('flat_validation_fingerprint')->value;
      if ($validated_sip !== '' && $saved_fingerprint !== '') {
        $current_fingerprint = ValidatedSip::fingerprint($bundle, $validated_sip);
        if ($current_fingerprint !== NULL && hash_equals($saved_fingerprint, $current_fingerprint)
          && ValidatedSip::markPending($validated_sip)) {
          // Persist the SIP before PUT, just like the fresh-dispatch path. If
          // its response is lost, status polling reconciles this exact SIP.
          $job = $this->state->get($this->jobKey($bundle_id), []);
          $job['sip_id'] = $validated_sip;
          $job['phase'] = 'resume_submitting';
          $job['started'] = time();
          $this->state->set($this->jobKey($bundle_id), $job);

          $this->moduleHandler->loadInclude('flat_deposit', 'php', 'Helpers/IngestService/Doorkeeper');
          $parent_fid = (string) $bundle->getParentNode()->get('field_fid')->value;
          (new \Doorkeeper())->triggerServlet(
            $validated_sip, NULL, NULL, $parent_fid, (string) $bundle->label(), 'startTransaction',
          );
          $job['phase'] = 'submitted';
          $this->state->set($this->jobKey($bundle_id), $job);
          $this->logger->info('Resumed validated SIP @sip at startTransaction for bundle @id.', [
            '@sip' => $validated_sip, '@id' => $bundle_id,
          ]);
          return $validated_sip;
        }

        // Staging changed or disappeared; a new SIP must be fully validated.
        $bundle->set('flat_validated_sip_id', NULL);
        $bundle->set('flat_validation_fingerprint', NULL);
        $bundle->save();
        $this->logger->warning('Validated SIP for bundle @id is unavailable or changed; running full ingest.', [
          '@id' => $bundle_id,
        ]);
      }
    }
    $sip_id = (string) $client->requestSipDispatch([
      'loggedin_user' => $requester_name,
      'nid' => $bundle_id,
      'before_dispatch' => function (string $sip_id) use ($bundle_id): void {
        $job = $this->state->get($this->jobKey($bundle_id), []);
        $job['sip_id'] = $sip_id;
        $job['phase'] = 'submitted';
        $job['started'] = time();
        $this->state->set($this->jobKey($bundle_id), $job);
      },
    ]);
    return $sip_id;
  }

  /**
   * Applies a completed DoorKeeper result without blocking the status request.
   */
  public function refreshStatus(FlatBundleInterface $bundle): bool {
    $bundle_id = (int) $bundle->id();
    $key = $this->jobKey($bundle_id);
    $job = $this->state->get($key);
    if (!is_array($job) || in_array($job['phase'] ?? '', ['complete', 'needs_review', 'resume_submitting'], TRUE) || empty($job['sip_id'])) {
      return TRUE;
    }

    $lock_name = $key . '.finalize';
    if (!$this->lock->acquire($lock_name, 3600.0)) {
      return TRUE;
    }

    try {
      $job = $this->state->get($key, []);
      if (in_array($job['phase'] ?? '', ['complete', 'needs_review', 'resume_submitting'], TRUE) || empty($job['sip_id'])) return TRUE;
      if (($job['phase'] ?? '') === 'finalizing') {
        $this->needsReview($bundle_id, $job, 'Worker stopped during finalization. Reconcile the SIP result before retrying.');
        return TRUE;
      }
      $response = $this->statusResponse((string) $job['sip_id']);
      if ((int) $response['code'] === 202) {
        if (isset($job['status_failures'])) {
          unset($job['status_failures'], $job['status_failure_since'], $job['last_status_code']);
          $this->state->set($key, $job);
        }
        return TRUE;
      }
      if ((int) $response['code'] !== 200) {
        // Tolerate transient errors (a DoorKeeper restart, a proxy or network
        // problem): give up only after several consecutive failed checks that
        // span a long window.
        $now = time();
        $job['status_failures'] = (int) ($job['status_failures'] ?? 0) + 1;
        $job['status_failure_since'] = (int) ($job['status_failure_since'] ?? $now);
        $job['last_status_code'] = (int) $response['code'];
        $this->state->set($key, $job);
        $streak = $now - $job['status_failure_since'];
        if ($job['status_failures'] < self::STATUS_FAILURE_LIMIT || $streak < self::STATUS_FAILURE_WINDOW) {
          $this->logger->warning('DoorKeeper status for SIP @sip returned HTTP @status (@count consecutive failures); polling will retry.', [
            '@sip' => $job['sip_id'],
            '@status' => $response['code'],
            '@count' => $job['status_failures'],
          ]);
          return TRUE;
        }
        $this->needsReview($bundle_id, $job, sprintf(
          'Archive service did not return a final status in %d consecutive checks over %d minutes (last HTTP %d). Reconcile the existing SIP before retrying.',
          $job['status_failures'],
          intdiv($streak, 60),
          (int) $response['code'],
        ));
        return TRUE;
      }

      $xml = simplexml_load_string((string) $response['body']);
      if (!$xml) {
        // Nothing has been applied yet, so polling may later be resumed.
        $this->needsReview($bundle_id, $job, 'Archive service returned an unreadable response. Reconcile the existing SIP.');
        return TRUE;
      }
      $job['phase'] = 'finalizing';
      $this->state->set($key, $job);
      if ((string) $xml['status'] === 'succeeded') {
        $bundle_exists = $this->completeSuccess($bundle, (bool) $job['validate_only'], (string) $xml['fid'], (string) $job['sip_id']);
      }
      else {
        try {
          $this->completeFailure($bundle, (bool) $job['validate_only'], \Doorkeeper::userMessagesFromXml($xml, (string) $job['sip_id']), (string) $job['sip_id']);
        }
        catch (\Throwable $e) {
          $this->needsReview($bundle_id, $job, 'Failed to finalize the failed SIP: ' . $e->getMessage());
          return TRUE;
        }
      }
      $this->state->set($key, array_replace($job, ['phase' => 'complete']));
      return $bundle_exists ?? TRUE;
    }
    finally {
      $this->lock->release($lock_name);
    }
  }

  /**
   * Returns all bundle job records keyed by bundle ID.
   *
   * @return array<int, array>
   */
  public function jobs(): array {
    $jobs = [];
    foreach ($this->state->getAll() as $key => $job) {
      if (str_starts_with((string) $key, self::JOB_KEY_PREFIX) && is_array($job)) {
        $jobs[(int) substr((string) $key, strlen(self::JOB_KEY_PREFIX))] = $job;
      }
    }
    ksort($jobs);
    return $jobs;
  }

  /**
   * Polls DoorKeeper for every submitted job and applies final results.
   *
   * This is the server-side counterpart of the dashboard status poll, so a
   * bundle completes (frozen data released, report written) even if its
   * depositor never returns. Safe to run concurrently with the dashboard:
   * refreshStatus() serializes finalization per bundle.
   *
   * @param int $time_limit
   *   Stop starting new checks after this many seconds (0: no limit).
   *
   * @return array<string, int>
   *   Counts: checked, settled, pending, missing, errors.
   */
  public function reconcile(int $time_limit = 0): array {
    $started = time();
    $stats = ['checked' => 0, 'settled' => 0, 'pending' => 0, 'missing' => 0, 'errors' => 0];
    $storage = $this->entityTypeManager->getStorage('flat_bundle');
    foreach ($this->jobs() as $id => $job) {
      if ($time_limit > 0 && time() - $started >= $time_limit) {
        break;
      }
      if (!in_array($job['phase'] ?? '', ['submitted', 'finalizing'], TRUE) || empty($job['sip_id'])) {
        continue;
      }
      $storage->resetCache([$id]);
      $bundle = $storage->load($id);
      if (!$bundle instanceof FlatBundleInterface) {
        $stats['missing']++;
        $this->logger->warning('Job for missing bundle @id (SIP @sip) cannot be reconciled.', ['@id' => $id, '@sip' => $job['sip_id']]);
        continue;
      }
      $stats['checked']++;
      try {
        $this->refreshStatus($bundle);
      }
      catch (\Throwable $e) {
        $stats['errors']++;
        $this->logger->error('Reconciling bundle @id failed: @error', ['@id' => $id, '@error' => $e->getMessage()]);
        continue;
      }
      $after = $this->state->get($this->jobKey($id), []);
      in_array($after['phase'] ?? '', ['complete', 'needs_review'], TRUE) ? $stats['settled']++ : $stats['pending']++;
    }
    return $stats;
  }

  /**
   * Checks and, with $apply, clears a job that awaits operator review.
   *
   * Without $resume the job record is removed, so the depositor can retry
   * through the normal actions. With $resume a submitted SIP is polled again
   * and finalized by the next status check. Refuses whenever that could
   * submit a second ingest or hide a running one, unless $force records that
   * the operator has verified DoorKeeper and Fedora by hand.
   *
   * @return string[]
   *   Findings and (planned or applied) actions.
   *
   * @throws \RuntimeException
   *   When the job cannot be cleared safely.
   */
  public function clearReview(int $bundle_id, bool $resume = FALSE, bool $force = FALSE, bool $apply = FALSE): array {
    $key = $this->jobKey($bundle_id);
    if (!$this->lock->acquire($key . '.dispatch', 600.0)) {
      throw new \RuntimeException('A worker is processing this job right now. Try again later.');
    }
    try {
      if (!$this->lock->acquire($key . '.finalize', 600.0)) {
        throw new \RuntimeException('A status check is finalizing this job right now. Try again later.');
      }
      try {
        return $this->doClearReview($bundle_id, $resume, $force, $apply);
      }
      finally {
        $this->lock->release($key . '.finalize');
      }
    }
    finally {
      $this->lock->release($key . '.dispatch');
    }
  }

  private function doClearReview(int $bundle_id, bool $resume, bool $force, bool $apply): array {
    $key = $this->jobKey($bundle_id);
    $job = $this->state->get($key);
    if (!is_array($job) || !$job) {
      throw new \RuntimeException(sprintf('Bundle %d has no job record.', $bundle_id));
    }
    if (($job['phase'] ?? '') !== 'needs_review') {
      throw new \RuntimeException(sprintf('The job of bundle %d is in phase "%s", not needs_review; nothing to clear.', $bundle_id, $job['phase'] ?? ''));
    }
    $validate_only = !empty($job['validate_only']);
    $sip_id = (string) ($job['sip_id'] ?? '');
    $storage = $this->entityTypeManager->getStorage('flat_bundle');
    $storage->resetCache([$bundle_id]);
    $bundle = $storage->load($bundle_id);
    $bundle = $bundle instanceof FlatBundleInterface ? $bundle : NULL;

    $report = [sprintf('%s job, review reason: %s', $validate_only ? 'Validation' : 'Archiving', $job['recovery_reason'] ?? '(none)')];
    if (!empty($job['review_detail'])) {
      $report[] = 'Detail: ' . $job['review_detail'];
    }

    $code = NULL;
    $outcome = '';
    if ($sip_id !== '') {
      $response = $this->statusResponse($sip_id);
      $code = (int) $response['code'];
      if ($code === 200) {
        $xml = @simplexml_load_string($response['body']);
        $outcome = $xml ? (string) $xml['status'] : 'unreadable';
      }
      $report[] = sprintf('DoorKeeper reports HTTP %d for SIP %s%s.', $code, $sip_id, $outcome !== '' ? ' (' . $outcome . ')' : '');
    }
    else {
      $report[] = 'No SIP was submitted to DoorKeeper.';
    }

    if ($resume) {
      if ($sip_id === '') {
        throw new \RuntimeException('Nothing to resume: no SIP was submitted. Clear the job without --resume instead.');
      }
      if (($job['review_phase'] ?? '') !== 'submitted') {
        throw new \RuntimeException(sprintf('Only a job that stopped while waiting for DoorKeeper can resume polling; this one stopped in phase "%s".', $job['review_phase'] ?? 'unknown'));
      }
      if (!$bundle) {
        throw new \RuntimeException('The bundle no longer exists; clear the job without --resume.');
      }
      if (!in_array($code, [200, 202], TRUE)) {
        throw new \RuntimeException('DoorKeeper still cannot report this SIP. Resolve that first.');
      }
      $report[] = sprintf('Action: resume polling SIP %s and set the bundle status to %s.', $sip_id, $validate_only ? 'validating' : 'archiving');
      if ($apply) {
        $transaction = $this->database->startTransaction();
        try {
          $job['phase'] = 'submitted';
          $job['started'] = time();
          unset($job['status_failures'], $job['status_failure_since'], $job['last_status_code'], $job['review_phase'], $job['review_since']);
          $this->state->set($key, $job);
          $bundle->setStatus($validate_only ? FlatBundle::STATUS_VALIDATING : FlatBundle::STATUS_ARCHIVING)->save();
        }
        catch (\Throwable $e) {
          $transaction->rollBack();
          throw $e;
        }
        unset($transaction);
        $this->logger->notice('Operator resumed polling for bundle @id (SIP @sip).', ['@id' => $bundle_id, '@sip' => $sip_id]);
      }
      return $report;
    }

    if ($bundle && $sip_id !== '') {
      if ($code === 202) {
        throw new \RuntimeException('DoorKeeper is still processing this SIP. Wait until it finishes, then use --resume.');
      }
      // Validation stops before Fedora is written; archiving does not.
      if (!$validate_only && !$force) {
        if ($code === 200 && $outcome === 'succeeded') {
          throw new \RuntimeException('DoorKeeper reports that archiving succeeded. Clearing would allow a second archive. Use --resume to finalize it, or --force after confirming the archived object in Fedora.');
        }
        if ($code !== 200 || $outcome !== 'failed') {
          throw new \RuntimeException('The outcome of the archive submission is unknown. Confirm in DoorKeeper and Fedora that no object was created for this SIP, then repeat with --force.');
        }
      }
    }

    if ($bundle) {
      $problems = $this->stagingProblems($bundle);
      foreach ($this->frozenStaging($bundle) as $frozen) {
        $report[] = 'Note: ' . $frozen . ' Re-validating or deleting the bundle works from the freeze area.';
      }
      if ($problems && !$force) {
        throw new \RuntimeException('Staging check failed: ' . implode(' ', $problems) . ' Restore the staged files first, or repeat with --force.');
      }
      foreach ($problems as $problem) {
        $report[] = 'Forced despite: ' . $problem;
      }
    }
    else {
      $report[] = 'The bundle no longer exists; only the job record remains.';
    }

    $failed = $validate_only ? FlatBundle::STATUS_FAILED : FlatBundle::STATUS_ARCHIVE_FAILED;
    $report[] = 'Action: delete the job record' . ($bundle && $bundle->getStatus() !== $failed ? sprintf(' and set the bundle status to %s', $failed) : '') . '. The depositor can then re-open or retry the bundle.';
    if ($apply) {
      $transaction = $this->database->startTransaction();
      try {
        if ($bundle && $bundle->getStatus() !== $failed) {
          $bundle->setStatus($failed)->save();
        }
        $this->state->delete($key);
      }
      catch (\Throwable $e) {
        $transaction->rollBack();
        throw $e;
      }
      unset($transaction);
      $this->logger->notice('Operator cleared the review state of bundle @id@force.', [
        '@id' => $bundle_id,
        '@force' => $force ? ' (forced)' : '',
      ]);
    }
    return $report;
  }

  /**
   * Builds the legacy client after performing request authorization checks.
   *
   * @return array{0: \IngestClient, 1: string}
   */
  private function buildClient(int $bundle_id, bool $validate_only, int $requester_uid): array {
    $bundle = $this->entityTypeManager->getStorage('flat_bundle')->load($bundle_id);
    if (!$bundle) {
      throw new BundlePreconditionException(sprintf('Bundle %d no longer exists.', $bundle_id));
    }

    $requester = $this->entityTypeManager->getStorage('user')->load($requester_uid);
    if (!$requester || !$requester->isActive()) {
      throw new BundlePreconditionException('The user who requested bundle processing no longer exists.');
    }

    $is_owner = (int) $bundle->getOwnerId() === $requester_uid
      && $requester->hasPermission('use deposit module');
    $is_manager = $requester->hasPermission('manage all flat deposit content')
      || $requester->hasPermission('admin deposit module');
    if (!$is_owner && !$is_manager) {
      throw new BundlePreconditionException('The requesting user is not allowed to process this bundle.');
    }

    $owner = $this->entityTypeManager->getStorage('user')->load($bundle->getOwnerId());
    if (!$owner) {
      throw new BundlePreconditionException('The bundle owner no longer exists.');
    }

    $file_id = $bundle->get('flat_cmdi_file')->target_id;
    $cmdi_file = $file_id ? File::load($file_id) : NULL;
    if (!$cmdi_file) {
      throw new BundlePreconditionException('The bundle has no CMDI metadata file.');
    }

    $parent = $bundle->get('flat_parent')->entity;
    $parent_fid = $parent && $parent->hasField('field_fid')
      && !$parent->get('field_fid')->isEmpty()
        ? $parent->get('field_fid')->value
        : NULL;
    if (!$parent_fid) {
      throw new BundlePreconditionException('The parent collection has no Fedora identifier.');
    }

    // Backstop for the form and route checks: the bundle's owner (or the
    // requesting manager) must hold policy write access on what the ingest
    // changes. That is the archived bundle for an update and the parent
    // collection for a new bundle, so a staging record that names another
    // target, however it was written, is never ingested.
    $target = $parent;
    $what = 'the parent collection';
    if ($bundle->get('flat_type')->value === 'update') {
      $archived_fid = (string) $bundle->get('flat_fid')->value;
      $archived_nid = $archived_fid === '' ? FALSE : \Drupal\flat_deposit\Helper\FlatUtils::getParentNidByFid($archived_fid);
      $target = $archived_nid ? $this->entityTypeManager->getStorage('node')->load($archived_nid) : NULL;
      $what = 'the archived bundle';
      if (!$target) {
        throw new BundlePreconditionException('The archived bundle this update replaces no longer exists.');
      }
    }
    if (!$this->mayWrite((int) $target->id(), $owner) && !($requester_uid !== (int) $owner->id() && $this->mayWrite((int) $target->id(), $requester))) {
      throw new BundlePreconditionException(sprintf('The bundle owner has no write access to %s.', $what));
    }

    $this->moduleHandler->loadInclude('flat_deposit', 'php', 'Helpers/IngestService/IngestClient');
    $client = new \IngestClient(
      'Bundle',
      $owner->getAccountName(),
      $cmdi_file->getFileUri(),
      $parent_fid,
      $validate_only,
    );
    return [$client, $requester->getAccountName()];
  }

  /** Policy write access on a node; fails closed without flat_permissions. */
  private function mayWrite(int $nid, \Drupal\Core\Session\AccountInterface $account): bool {
    return function_exists('flat_permissions_write_access_policy_only')
      && flat_permissions_write_access_policy_only($nid, $account);
  }

  private function completeSuccess(FlatBundleInterface $bundle, bool $validate_only, string $fid, string $sip_id): bool {
    // DoorKeeper has finished, so the bundle's state is saved before the
    // report: a failing report must not leave a completed run in the
    // "finalizing" phase, which only an operator can clear.
    if ($validate_only) {
      $fingerprint = ValidatedSip::fingerprint($bundle, $sip_id);
      $bundle->set('flat_validated_sip_id', $fingerprint === NULL ? NULL : $sip_id);
      $bundle->set('flat_validation_fingerprint', $fingerprint);
      if ($fingerprint === NULL) {
        $this->logger->warning('Could not snapshot validated SIP @sip; archiving will run full validation.', [
          '@sip' => $sip_id,
        ]);
      }
      $bundle->setStatus(FlatBundle::STATUS_VALID)->save();
      $this->createReportSafely($bundle, $validate_only, TRUE, [], $fid);
      return TRUE;
    }

    RemovalAccessManifest::activateVersionChoices($bundle);
    $location = $bundle->getLocation();
    $directory = $location ? $this->fileSystem->realpath($location) : FALSE;
    if ($directory && is_dir($directory) && count(scandir($directory)) === 2) {
      $this->fileSystem->rmdir($directory);
    }
    $parent = $bundle->getParentNode();
    $bundle->setStatus(FlatBundle::STATUS_ARCHIVED)->save();
    ArchiveCompletion::record($bundle, $fid);
    // The report reads the staging entity, so write it before the delete.
    $this->createReportSafely($bundle, $validate_only, TRUE, [], $fid);
    $bundle->delete();
    if ($parent instanceof \Drupal\node\NodeInterface) {
      $this->queueAncestorReindex($parent);
    }
    return FALSE;
  }

  /** Queues the ingested bundle's parent and all ancestors for access rollups. */
  private function queueAncestorReindex(\Drupal\node\NodeInterface $parent): void {
    if (!$this->moduleHandler->moduleExists('search_api')) {
      return;
    }

    try {
      $nodes = [];
      $seen = [];
      $storage = $this->entityTypeManager->getStorage('node');
      $pending = [$parent];
      while ($pending) {
        $current = array_shift($pending);
        if (!$current instanceof \Drupal\node\NodeInterface || isset($seen[$current->id()])) {
          continue;
        }
        $seen[$current->id()] = TRUE;
        $nodes[] = $current;
        if ($current->hasField('field_member_of')) {
          foreach ($current->get('field_member_of') as $reference) {
            if ($reference->target_id && !isset($seen[$reference->target_id])) {
              $pending[] = $storage->load($reference->target_id);
            }
          }
        }
      }

      $indexes = $this->entityTypeManager->getStorage('search_api_index')->loadMultiple();
      foreach ($indexes as $index) {
        if (!$index->status() || !$index->isValidDatasource('entity:node')) {
          continue;
        }
        $item_ids = array_map(static fn ($node) => $node->id() . ':' . $node->language()->getId(), $nodes);
        $index->trackItemsUpdated('entity:node', $item_ids);
      }
      Cache::invalidateTags(array_merge(['node_list', 'flat_browser_hierarchy'], array_map(
        static fn ($node) => 'node:' . $node->id(), $nodes,
      )));
      if (function_exists('flat_browser_invalidate_json_cache')) flat_browser_invalidate_json_cache(array_map(static fn ($node) => $node->id(), $nodes));
    }
    catch (\Throwable $e) {
      // Fedora and Drupal already contain the archive. Do not report the
      // completed ingest as failed because a follow-up index queue failed.
      $this->logger->error('Could not queue ancestor reindex after archive: @error', ['@error' => $e->getMessage()]);
    }
  }

  private function completeFailure(FlatBundleInterface $bundle, bool $validate_only, array $messages, string $sip_id): void {
    $bundle->set('flat_validated_sip_id', NULL);
    $bundle->set('flat_validation_fingerprint', NULL);
    if ($validate_only) {
      FlatBundleHelper::restoreValidationInputs($bundle);
    }
    $bundle->setStatus($validate_only ? FlatBundle::STATUS_FAILED : FlatBundle::STATUS_ARCHIVE_FAILED)->save();
    $this->createReportSafely($bundle, $validate_only, FALSE, $messages, '', $sip_id);
  }

  /**
   * Writes the depositor's report; a failure is logged, not thrown.
   *
   * Called once the outcome is saved, so the report is the only thing lost.
   */
  private function createReportSafely(FlatBundleInterface $bundle, bool $validate_only, bool $succeeded, array $messages, string $fid = '', string $sip_id = ''): void {
    try {
      $this->createReport($bundle, $validate_only, $succeeded, $messages, $fid, $sip_id);
    }
    catch (\Throwable $e) {
      $this->logger->error('Could not write the @action report for bundle @id: @error', [
        '@action' => $validate_only ? 'validation' : 'archiving',
        '@id' => $bundle->id(),
        '@error' => $e->getMessage(),
      ]);
    }
  }

  private function createReport(FlatBundleInterface $bundle, bool $validate_only, bool $succeeded, array $messages, string $fid = '', string $sip_id = ''): void {
    $action = $validate_only ? 'Validation' : 'Archiving';
    $title = htmlspecialchars($bundle->label(), ENT_QUOTES);
    $collection = htmlspecialchars((string) $bundle->get('flat_parent_title')->value, ENT_QUOTES);
    $url = !$validate_only && $succeeded
      ? Url::fromUserInput('/islandora/object/' . $fid, ['absolute' => TRUE])
      : $bundle->toUrl('canonical', ['absolute' => TRUE]);
    $link = Link::fromTextAndUrl(t('here'), $url)->toString();
    $outcome = $succeeded ? 'succeeded' : 'failed';
    $summary = sprintf('<p>%s of %s %s</p>', $action, $title, $outcome);
    $body = sprintf('<p>%s of %s belonging to %s %s. Check bundle %s.</p>', $action, $title, $collection, $outcome, $link);
    if (!$succeeded && $sip_id !== '') {
      $body .= '<p>Bundle Identifier: ' . htmlspecialchars($sip_id, ENT_QUOTES) . '</p>';
    }
    if ($messages) {
      $body .= '<h3>What went wrong</h3><ul>';
      foreach (array_slice(array_unique(array_filter(array_map('trim', $messages))), 0, 10) as $message) {
        $body .= '<li>' . htmlspecialchars($message, ENT_QUOTES) . '</li>';
      }
      $body .= '</ul>';
      $body .= $validate_only
        ? '<p>Review the reported issue(s) and try to validate the bundle again. If the issue(s) persist, please contact the archive staff and mention the Bundle Identifier shown above.</p>'
        : '<p>You can retry archiving the bundle. If a system error continues, contact support.</p>';
    }
    FlatReport::createForBundle(
      $bundle->getOwnerId(),
      FlatReport::workflowTitle($bundle->label(), $action, $succeeded),
      $summary,
      $body,
    );
  }

}
