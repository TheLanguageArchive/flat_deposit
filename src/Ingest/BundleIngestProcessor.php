<?php

namespace Drupal\flat_deposit\Ingest;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\file\Entity\File;

/**
 * Runs the existing bundle ingest pipeline outside an HTTP request.
 */
final class BundleIngestProcessor {

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly ModuleHandlerInterface $moduleHandler,
  ) {}

  /**
   * Validates or archives one bundle on behalf of the requesting user.
   */
  public function process(int $bundle_id, bool $validate_only, int $requester_uid): void {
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
    $parent_pid = $parent && $parent->hasField('field_pid')
      && !$parent->get('field_pid')->isEmpty()
        ? $parent->get('field_pid')->value
        : NULL;
    if (!$parent_pid) {
      throw new \RuntimeException('The parent collection has no PID.');
    }

    $this->moduleHandler->loadInclude('flat_deposit', 'php', 'Helpers/IngestService/IngestClient');
    $client = new \IngestClient(
      'Bundle',
      $owner->getAccountName(),
      $cmdi_file->getFileUri(),
      $parent_pid,
      $validate_only,
    );
    $client->requestSipIngest([
      'loggedin_user' => $requester->getAccountName(),
      'nid' => $bundle_id,
    ]);
  }

}
