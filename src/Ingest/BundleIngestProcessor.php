<?php

namespace Drupal\flat_deposit\Ingest;

use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Link;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\Core\State\StateInterface;
use Drupal\Core\Url;
use Drupal\file\Entity\File;
use Drupal\flat_deposit\Entity\FlatBundle;
use Drupal\flat_deposit\Entity\FlatBundleInterface;
use Drupal\flat_deposit\Entity\FlatReport;
use Drupal\flat_deposit\Helper\FlatBundleHelper;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Runs the existing bundle ingest pipeline outside an HTTP request.
 */
final class BundleIngestProcessor implements EventSubscriberInterface {

  /** @var array<int, array{validate_only: bool, requester_uid: int}> */
  private array $pendingDispatches = [];

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly ModuleHandlerInterface $moduleHandler,
    private readonly StateInterface $state,
    private readonly LockBackendInterface $lock,
    private readonly FileSystemInterface $fileSystem,
    private readonly LoggerChannelInterface $logger,
  ) {}

  private function jobKey(int $bundle_id): string {
    return 'flat_deposit.doorkeeper_job.' . $bundle_id;
  }

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    return [KernelEvents::TERMINATE => 'onTerminate'];
  }

  /**
   * Marks a bundle pending and defers SIP preparation until after the response.
   */
  public function schedule(int $bundle_id, bool $validate_only, int $requester_uid): void {
    $bundle = $this->entityTypeManager->getStorage('flat_bundle')->load($bundle_id);
    if (!$bundle instanceof FlatBundleInterface) {
      throw new \RuntimeException(sprintf('Bundle %d no longer exists.', $bundle_id));
    }

    // Run the inexpensive authorization and metadata checks before accepting
    // the request. The returned client is intentionally discarded: the real
    // work starts after the browser has received the dashboard response.
    $this->buildClient($bundle_id, $validate_only, $requester_uid);

    $bundle->setStatus($validate_only
      ? FlatBundle::STATUS_VALIDATING
      : FlatBundle::STATUS_ARCHIVING)->save();
    $this->state->set($this->jobKey($bundle_id), [
      'sip_id' => '',
      'validate_only' => $validate_only,
      'started' => time(),
      'phase' => 'preparing',
    ]);
    $this->pendingDispatches[$bundle_id] = [
      'validate_only' => $validate_only,
      'requester_uid' => $requester_uid,
    ];
  }

  /**
   * Prepares and hands pending SIPs to DoorKeeper after the response was sent.
   */
  public function onTerminate(TerminateEvent $event): void {
    foreach ($this->pendingDispatches as $bundle_id => $job) {
      try {
        $this->dispatch($bundle_id, $job['validate_only'], $job['requester_uid']);
      }
      catch (\Throwable $exception) {
        // The legacy SIP rollback records a report and restores the correct
        // failure status when preparation has already begun.
        $this->state->delete($this->jobKey($bundle_id));
        $storage = $this->entityTypeManager->getStorage('flat_bundle');
        $storage->resetCache([$bundle_id]);
        $bundle = $storage->load($bundle_id);
        if ($bundle instanceof FlatBundleInterface && in_array($bundle->getStatus(), [
          FlatBundle::STATUS_VALIDATING,
          FlatBundle::STATUS_ARCHIVING,
          FlatBundle::STATUS_PROCESSING,
        ], TRUE)) {
          $this->completeFailure($bundle, $job['validate_only'], [
            'System: The bundle could not be submitted to the archive service.',
            $exception->getMessage(),
          ]);
        }
        $this->logger->error('Unable to submit bundle @id to DoorKeeper after the HTTP response: @message', [
          '@id' => $bundle_id,
          '@message' => $exception->getMessage(),
        ]);
      }
      unset($this->pendingDispatches[$bundle_id]);
    }
  }

  /**
   * Validates or archives one bundle on behalf of the requesting user.
   */
  public function process(int $bundle_id, bool $validate_only, int $requester_uid): void {
    [$client, $requester_name] = $this->buildClient($bundle_id, $validate_only, $requester_uid);
    $client->requestSipIngest([
      'loggedin_user' => $requester_name,
      'nid' => $bundle_id,
    ]);
  }

  /**
   * Prepares and immediately hands a bundle to DoorKeeper.
   */
  public function dispatch(int $bundle_id, bool $validate_only, int $requester_uid): string {
    [$client, $requester_name] = $this->buildClient($bundle_id, $validate_only, $requester_uid);
    $sip_id = (string) $client->requestSipDispatch([
      'loggedin_user' => $requester_name,
      'nid' => $bundle_id,
    ]);
    $this->state->set($this->jobKey($bundle_id), [
      'sip_id' => $sip_id,
      'validate_only' => $validate_only,
      'started' => time(),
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
    if (!is_array($job) || empty($job['sip_id'])) {
      return TRUE;
    }

    $lock_name = $key . '.finalize';
    if (!$this->lock->acquire($lock_name, 5.0)) {
      return TRUE;
    }

    try {
      $this->moduleHandler->loadInclude('flat_deposit', 'php', 'Helpers/IngestService/Doorkeeper');
      $response = (new \Doorkeeper())->getStatusResponse((string) $job['sip_id']);
      if ((int) $response['code'] === 202) {
        return TRUE;
      }
      if ((int) $response['code'] !== 200) {
        if (time() - (int) ($job['started'] ?? time()) < 1800) {
          $this->logger->warning('DoorKeeper status for SIP @sip returned HTTP @status; polling will retry.', [
            '@sip' => $job['sip_id'],
            '@status' => $response['code'],
          ]);
          return TRUE;
        }
        $this->completeFailure($bundle, (bool) $job['validate_only'], [
          'System: The archive service did not return a final status in time.',
        ]);
        $this->state->delete($key);
        return TRUE;
      }

      $xml = simplexml_load_string((string) $response['body']);
      if (!$xml) {
        $this->completeFailure($bundle, (bool) $job['validate_only'], [
          'System: The archive service returned an unreadable response.',
        ]);
      }
      elseif ((string) $xml['status'] === 'succeeded') {
        $bundle_exists = $this->completeSuccess($bundle, (bool) $job['validate_only'], (string) $xml['fid']);
      }
      else {
        $this->completeFailure($bundle, (bool) $job['validate_only'], \Doorkeeper::userMessagesFromXml($xml));
      }
      $this->state->delete($key);
      return $bundle_exists ?? TRUE;
    }
    finally {
      $this->lock->release($lock_name);
    }
  }

  /**
   * Builds the legacy client after performing request authorization checks.
   *
   * @return array{0: \IngestClient, 1: string}
   */
  private function buildClient(int $bundle_id, bool $validate_only, int $requester_uid): array {
    $bundle = $this->entityTypeManager->getStorage('flat_bundle')->load($bundle_id);
    if (!$bundle) {
      throw new \RuntimeException(sprintf('Bundle %d no longer exists.', $bundle_id));
    }

    $requester = $this->entityTypeManager->getStorage('user')->load($requester_uid);
    if (!$requester) {
      throw new \RuntimeException('The user who requested bundle processing no longer exists.');
    }

    $is_owner = (int) $bundle->getOwnerId() === $requester_uid
      && $requester->hasPermission('use deposit module');
    $is_manager = $requester->hasPermission('manage all flat deposit content')
      || $requester->hasPermission('admin deposit module');
    if (!$is_owner && !$is_manager) {
      throw new \RuntimeException('The requesting user is not allowed to process this bundle.');
    }

    $owner = $this->entityTypeManager->getStorage('user')->load($bundle->getOwnerId());
    if (!$owner) {
      throw new \RuntimeException('The bundle owner no longer exists.');
    }

    $file_id = $bundle->get('flat_cmdi_file')->target_id;
    $cmdi_file = $file_id ? File::load($file_id) : NULL;
    if (!$cmdi_file) {
      throw new \RuntimeException('The bundle has no CMDI metadata file.');
    }

    $parent = $bundle->get('flat_parent')->entity;
    $parent_fid = $parent && $parent->hasField('field_fid')
      && !$parent->get('field_fid')->isEmpty()
        ? $parent->get('field_fid')->value
        : NULL;
    if (!$parent_fid) {
      throw new \RuntimeException('The parent collection has no Fedora identifier.');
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

  private function completeSuccess(FlatBundleInterface $bundle, bool $validate_only, string $fid): bool {
    $this->createReport($bundle, $validate_only, TRUE, [], $fid);
    if ($validate_only) {
      $bundle->setStatus(FlatBundle::STATUS_VALID)->save();
      return TRUE;
    }

    $directory = $this->fileSystem->realpath($bundle->getLocation());
    if ($directory && is_dir($directory) && count(scandir($directory)) === 2) {
      $this->fileSystem->rmdir($directory);
    }
    $bundle->setStatus(FlatBundle::STATUS_ARCHIVED)->save();
    $bundle->delete();
    return FALSE;
  }

  private function completeFailure(FlatBundleInterface $bundle, bool $validate_only, array $messages): void {
    if ($validate_only) {
      $location = FlatBundleHelper::moveBundleData($bundle, 'data', 'unfreeze');
      FlatBundleHelper::moveBundleData($bundle, 'metadata', 'unfreeze');
      if ($location) {
        $bundle->set('flat_location', $location);
      }
    }
    $this->createReport($bundle, $validate_only, FALSE, $messages);
    $bundle->setStatus($validate_only ? FlatBundle::STATUS_FAILED : FlatBundle::STATUS_ARCHIVE_FAILED)->save();
  }

  private function createReport(FlatBundleInterface $bundle, bool $validate_only, bool $succeeded, array $messages, string $fid = ''): void {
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
    if ($messages) {
      $body .= '<h3>What went wrong</h3><ul>';
      foreach (array_slice(array_unique(array_filter(array_map('trim', $messages))), 0, 10) as $message) {
        $body .= '<li>' . htmlspecialchars($message, ENT_QUOTES) . '</li>';
      }
      $body .= '</ul>';
      $body .= $validate_only
        ? '<p>Review the indicated metadata fields or files, save your changes, and validate the bundle again.</p>'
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
