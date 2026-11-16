<?php

namespace Drupal\flat_deposit\Ingest;

use Drupal\file\Entity\File;
use Drupal\flat_deposit\Entity\FlatBundleInterface;
use Drupal\flat_deposit\Helper\IngestPath;
use Drupal\flat_deposit\Helper\FlatBundleHelper;

/** Identifies the staged content that a successful validation actually checked. */
final class ValidatedSip {

  public static function fingerprint(FlatBundleInterface $bundle, string $sip_id): ?string {
    if (!preg_match('/^Bundle_[A-Za-z0-9_-]+$/D', $sip_id)) {
      return NULL;
    }

    $bag = IngestPath::directory('bags') . '/' . $sip_id;
    $work = is_file($bag . '/data/metadata/record.cmdi') ? $bag . '/data' : $bag;
    $record = $work . '/metadata/record.cmdi';
    $policy = $work . '/metadata/policy.n3';
    $folderless = FlatBundleHelper::isFolderlessUpdate($bundle);
    $location = $bundle->getLocation() ? \Drupal::service('file_system')->realpath($bundle->getLocation()) : FALSE;
    if (!is_file($record) || !is_readable($record) || (!$folderless && (!$location || !is_dir($location)))) {
      return NULL;
    }

    $record_hash = hash_file('sha256', $record);
    if ($record_hash === FALSE) {
      return NULL;
    }
    $policy_hash = is_file($policy) ? hash_file('sha256', $policy) : NULL;
    if ($policy_hash === FALSE) {
      return NULL;
    }

    $removal_access = $work . '/metadata/removal-access.json';
    if ((string) $bundle->get('flat_deleted_resources')->value !== '' && !is_file($removal_access)) {
      return NULL;
    }
    $removal_hash = is_file($removal_access) ? hash_file('sha256', $removal_access) : NULL;
    if ($removal_hash === FALSE) {
      return NULL;
    }

    $source_id = $bundle->get('flat_cmdi_file')->target_id;
    $source = $source_id ? File::load($source_id) : NULL;
    $source_hash = $source ? @hash_file('sha256', $source->getFileUri()) : FALSE;
    if ($source_hash === FALSE) {
      return NULL;
    }

    try {
      $files = [];
      $iterator = $folderless ? [] : new \RecursiveIteratorIterator(
        new \RecursiveDirectoryIterator($location, \FilesystemIterator::SKIP_DOTS),
        \RecursiveIteratorIterator::SELF_FIRST,
      );
      foreach ($iterator as $entry) {
        $relative = substr($entry->getPathname(), strlen($location) + 1);
        $files[$relative] = [
          $entry->isDir() ? 'dir' : ($entry->isLink() ? 'link' : 'file'),
          $entry->getSize(),
          $entry->getMTime(),
          $entry->getCTime(),
          $entry->getInode(),
        ];
      }
      ksort($files);

      $fields = [];
      foreach (['title', 'flat_parent', 'flat_policies', 'flat_metadata_visibility',
        'flat_type', 'flat_source', 'flat_original_path', 'flat_deleted_resources',
        'flat_previous_version_access', 'flat_location'] as $name) {
        $fields[$name] = $bundle->get($name)->value ?? $bundle->get($name)->target_id ?? NULL;
      }
      $fields['owner'] = $bundle->getOwnerId();
      $parent = $bundle->getParentNode();
      $fields['parent_fid'] = $parent ? $parent->get('field_fid')->value : NULL;

      return hash('sha256', json_encode([
        'record' => $record_hash,
        'policy' => $policy_hash,
        'removal_access' => $removal_hash,
        'source' => $source_hash,
        'fields' => $fields,
        'files' => $files,
      ], JSON_THROW_ON_ERROR));
    }
    catch (\Throwable) {
      // An incomplete or unreadable snapshot must never authorize a resume.
      return NULL;
    }
  }

  /** Prevent a previous successful GET result being mistaken for this resume. */
  public static function markPending(string $sip_id): bool {
    if (!preg_match('/^Bundle_[A-Za-z0-9_-]+$/D', $sip_id)) {
      return FALSE;
    }
    $properties = IngestPath::directory('bags') . '/' . $sip_id . '/deposit.properties';
    if (!is_file($properties)) {
      return TRUE;
    }
    $contents = @file_get_contents($properties);
    if ($contents === FALSE) {
      return FALSE;
    }
    $updated = preg_replace('/^state\.label=.*$/m', 'state.label=SUBMITTED', $contents, -1, $count);
    if ($updated === NULL) {
      return FALSE;
    }
    if (!$count) {
      $updated .= "\nstate.label=SUBMITTED\n";
    }
    return @file_put_contents($properties, $updated, LOCK_EX) !== FALSE;
  }

}
