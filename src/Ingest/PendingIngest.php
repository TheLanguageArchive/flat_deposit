<?php

namespace Drupal\flat_deposit\Ingest;

use Drupal\flat_deposit\Entity\FlatReport;

/**
 * Runs interactive collection and metadata ingests with a bounded wait.
 *
 * Creating or updating a collection, and updating archived bundle metadata,
 * still happen inside the form request so the result is normally visible
 * at once. The request waits for DoorKeeper for at most WAIT_SECONDS, well
 * below the proxy and PHP-FPM timeouts. If DoorKeeper is still working then,
 * the submission is recorded as pending and the form reports that it is
 * still being processed. "drush flat-deposit:reconcile" (host cron) later
 * polls the SIP and writes a report for the requester.
 *
 * A pending record also reserves its target (the parent collection and new
 * name, or the updated object): a retry is refused instead of submitting a
 * second, duplicate SIP while the first may still succeed.
 */
final class PendingIngest {

  /**
   * Prefix of pending-SIP records in flat_deposit.ingest_job_store.
   */
  public const KEY_PREFIX = 'flat_deposit.pending_sip.';

  /**
   * Seconds a form request waits for DoorKeeper before it reports pending.
   */
  public const WAIT_SECONDS = 30;

  /**
   * A record still "preparing" after this many seconds was never submitted.
   */
  public const PREPARING_TTL = 900;

  /**
   * Consecutive failed status checks before an unknown result is reported.
   */
  public const STATUS_FAILURE_LIMIT = 5;

  /**
   * Seconds a run of failed status checks may last before reporting an unknown result.
   */
  public const STATUS_FAILURE_WINDOW = 1800;

  /**
   * Optional DoorKeeper client factory, for tests.
   */
  private static ?\Closure $doorkeeperFactory = NULL;

  /**
   * Replaces the DoorKeeper client (NULL restores the default).
   *
   * @internal
   *   For tests only.
   */
  public static function setDoorkeeperFactory(?\Closure $factory): void {
    self::$doorkeeperFactory = $factory;
  }

  /**
   * Scope that reserves a new collection name below a parent.
   */
  public static function newCollectionScope(string $parent_fid, string $title): string {
    return 'collection-create:' . $parent_fid . ':' . mb_strtoupper(trim($title));
  }

  /**
   * Scope that reserves an existing object for a metadata update.
   */
  public static function updateScope(string $kind, int|string $nid): string {
    return $kind . '-update:' . $nid;
  }

  public static function key(string $scope): string {
    return self::KEY_PREFIX . hash('sha256', $scope);
  }

  /**
   * Submits a SIP and waits a bounded time for DoorKeeper.
   *
   * @param object $client
   *   The \IngestClient for the SIP.
   * @param array $options
   *   Options passed to requestSipIngest().
   * @param string $scope
   *   Reservation scope (see newCollectionScope() and updateScope()).
   * @param array $context
   *   'uid' (report recipient), 'label' (shown in messages and reports) and
   *   'action' ("Collection creation", "Metadata update", ...).
   *
   * @return array{pending: bool, fid: string}
   *   'pending' is TRUE when DoorKeeper is still working on the SIP.
   *
   * @throws \Drupal\flat_deposit\Ingest\PendingIngestConflictException
   *   An earlier submission for the same target is unsettled or just ended.
   * @throws \IngestServiceException
   *   The ingest failed.
   */
  public static function run(object $client, array $options, string $scope, array $context): array {
    $store = self::store();
    $key = self::key($scope);
    $lock = \Drupal::lock();
    if (!$lock->acquire($key, self::PREPARING_TTL + self::WAIT_SECONDS + 60)) {
      throw new PendingIngestConflictException('This request is already being submitted.');
    }
    try {
      $existing = $store->get($key);
      if (is_array($existing) && $existing) {
        $outcome = self::reconcileRecord($key, $existing);
        // An abandoned record never reached DoorKeeper: nothing to duplicate.
        if ($outcome !== 'abandoned') {
          throw new PendingIngestConflictException(in_array($outcome, ['pending', 'unknown'], TRUE)
            ? 'An earlier submission of this request is still being processed by the archive. Wait for its report on your dashboard before trying again.'
            : 'An earlier submission of this request has just finished. Check the report on your dashboard before trying again.');
        }
      }
      $record = [
        'scope' => $scope,
        'uid' => (int) ($context['uid'] ?? 0),
        'label' => (string) ($context['label'] ?? ''),
        'action' => (string) ($context['action'] ?? 'Archive update'),
        'sip_id' => '',
        'phase' => 'preparing',
        'started' => time(),
      ];
      $store->set($key, $record);
      return self::submitReserved($client, $options, $store, $key, $record);
    }
    finally {
      $lock->release($key);
    }
  }

  /** Keeps the reservation locked through submission and its synchronous result. */
  private static function submitReserved(object $client, array $options, object $store, string $key, array $record): array {
    $options['max_wait'] = self::WAIT_SECONDS;
    $options['before_dispatch'] = static function (string $sip_id) use ($store, $key, $record): void {
      $record['sip_id'] = $sip_id;
      $record['phase'] = 'submitted';
      $record['submitted'] = time();
      $store->set($key, $record);
    };

    try {
      $fid = $client->requestSipIngest($options);
    }
    catch (\IngestPendingException $e) {
      // Keep the record: DoorKeeper may still create the object.
      \Drupal::logger('flat_deposit')->notice('@action of @label has an unconfirmed result and will be reconciled in the background: @reason', [
        '@action' => $record['action'],
        '@label' => $record['label'],
        '@reason' => $e->getMessage(),
      ]);
      return ['pending' => TRUE, 'fid' => ''];
    }
    catch (\Throwable $e) {
      // A definite failure (before or at submission, or reported by
      // DoorKeeper): nothing remains to reconcile.
      $store->delete($key);
      throw $e;
    }
    $store->delete($key);
    return ['pending' => FALSE, 'fid' => (string) $fid];
  }

  /**
   * Polls every pending SIP once; reports and removes settled ones.
   *
   * @return array<string, int>
   *   Counts by outcome: pending, succeeded, failed, abandoned, unknown.
   */
  public static function reconcileAll(int $time_limit = 0): array {
    $started = time();
    $stats = ['pending' => 0, 'succeeded' => 0, 'failed' => 0, 'abandoned' => 0, 'unknown' => 0];
    foreach (self::store()->getAll() as $key => $record) {
      if ($time_limit > 0 && time() - $started >= $time_limit) {
        break;
      }
      if (!str_starts_with((string) $key, self::KEY_PREFIX) || !is_array($record)) {
        continue;
      }
      $lock = \Drupal::lock();
      // A form request is submitting this record right now.
      if (!$lock->acquire($key, 60.0)) {
        $stats['pending']++;
        continue;
      }
      try {
        $current = self::store()->get($key);
        if (is_array($current) && $current) {
          $stats[self::reconcileRecord($key, $current)]++;
        }
      }
      finally {
        $lock->release($key);
      }
    }
    return $stats;
  }

  /**
   * Returns all pending records keyed by store key.
   */
  public static function records(): array {
    $records = [];
    foreach (self::store()->getAll() as $key => $record) {
      if (str_starts_with((string) $key, self::KEY_PREFIX) && is_array($record)) {
        $records[$key] = $record;
      }
    }
    return $records;
  }

  /**
   * Checks one record once and settles it when DoorKeeper has finished.
   *
   * @return string
   *   pending, succeeded, failed, abandoned or unknown.
   */
  public static function reconcileRecord(string $key, array $record): string {
    $store = self::store();
    $now = time();
    if (($record['phase'] ?? '') !== 'submitted' || empty($record['sip_id'])) {
      // The request ended (or died) before DoorKeeper received the SIP.
      if ($now - (int) ($record['started'] ?? 0) < self::PREPARING_TTL) {
        return 'pending';
      }
      $store->delete($key);
      \Drupal::logger('flat_deposit')->warning('Discarded @action of @label: it was never submitted to the archive.', [
        '@action' => $record['action'] ?? '',
        '@label' => $record['label'] ?? '',
      ]);
      return 'abandoned';
    }

    $sip_id = (string) $record['sip_id'];
    try {
      \Drupal::moduleHandler()->loadInclude('flat_deposit', 'php', 'Helpers/IngestService/Doorkeeper');
      $client = self::$doorkeeperFactory ? (self::$doorkeeperFactory)() : new \Doorkeeper();
      $response = $client->getStatusResponse($sip_id);
    }
    catch (\Throwable $e) {
      $response = ['code' => 0, 'body' => ''];
    }
    $code = (int) ($response['code'] ?? 0);
    if ($code === 202) {
      if (isset($record['status_failures'])) {
        unset($record['status_failures'], $record['status_failure_since']);
        $store->set($key, $record);
      }
      return 'pending';
    }
    $xml = $code === 200 ? @simplexml_load_string((string) ($response['body'] ?? '')) : FALSE;
    $status = $xml !== FALSE ? (string) $xml['status'] : '';
    if (!in_array($status, ['succeeded', 'failed'], TRUE)) {
      $record['status_failures'] = (int) ($record['status_failures'] ?? 0) + 1;
      $record['status_failure_since'] ??= $now;
      $overdue = $record['status_failures'] >= self::STATUS_FAILURE_LIMIT
        && $now - $record['status_failure_since'] >= self::STATUS_FAILURE_WINDOW;
      if ($overdue && empty($record['unknown_reported'])) {
        self::report($record, NULL, ['System: The archive service could not report the result. Contact the archive staff.']);
        $record['unknown_reported'] = TRUE;
      }
      // An outage, including a proxy 404, cannot prove the SIP was rejected.
      $store->set($key, $record);
      return $overdue ? 'unknown' : 'pending';
    }

    $store->delete($key);
    $succeeded = $status === 'succeeded';
    self::report($record, $succeeded, $succeeded ? [] : \Doorkeeper::userMessagesFromXml($xml, $sip_id));
    return $status;
  }

  /**
   * Writes a dashboard report for the requester.
   *
   * @param bool|null $succeeded
   *   NULL when the outcome could not be determined.
   */
  private static function report(array $record, ?bool $succeeded, array $messages): void {
    $uid = (int) ($record['uid'] ?? 0);
    if ($uid <= 0) {
      return;
    }
    $action = (string) ($record['action'] ?? 'Archive update');
    $label = (string) ($record['label'] ?? '');
    $outcome = $succeeded === NULL ? 'has an unknown result' : ($succeeded ? 'succeeded' : 'failed');
    $summary = sprintf('<p>%s of %s %s</p>', htmlspecialchars($action, ENT_QUOTES), htmlspecialchars($label, ENT_QUOTES), $outcome);
    $body = $summary;
    if (!empty($record['sip_id'])) {
      $body .= '<p>Bundle Identifier: ' . htmlspecialchars((string) $record['sip_id'], ENT_QUOTES) . '</p>';
    }
    if ($messages) {
      $body .= '<h3>What went wrong</h3><ul>';
      foreach (array_slice(array_unique($messages), 0, 10) as $message) {
        $body .= '<li>' . htmlspecialchars((string) $message, ENT_QUOTES) . '</li>';
      }
      $body .= '</ul>';
    }
    try {
      FlatReport::createForBundle($uid, FlatReport::workflowTitle($label, $action, $succeeded === TRUE), $summary, $body);
    }
    catch (\Throwable $e) {
      \Drupal::logger('flat_deposit')->error('Could not write the report for @action of @label: @error', [
        '@action' => $action,
        '@label' => $label,
        '@error' => $e->getMessage(),
      ]);
    }
  }

  private static function store(): object {
    return \Drupal::service('flat_deposit.ingest_job_store');
  }

}
