<?php

namespace Drupal\flat_deposit\Ingest;

use Drupal\flat_deposit\Entity\FlatBundleInterface;

/** Carries the user's saved removed-file access choices with the submitted SIP. */
final class RemovalAccessManifest {

  public static function document(string $parent_fid, array $deleted, array $choices): array {
    $resources = [];
    foreach ($deleted as $resource_id) {
      $matches = [];
      foreach ($choices as $fid => $entry) {
        if (is_array($entry) && ($entry['resource_id'] ?? NULL) === $resource_id) {
          $matches[$fid] = $entry;
        }
      }
      if (count($matches) !== 1) {
        throw new \RuntimeException('The access choice for removed resource ' . $resource_id . ' is missing or ambiguous. Save its access choice before submitting.');
      }
      $fid = (string) array_key_first($matches);
      $entry = $matches[$fid];
      if (!preg_match('/^[A-Za-z0-9_:-]+$/D', $fid) || strlen($fid) > 1024
        || !in_array($entry['mode'] ?? NULL, ['keep', 'restrict'], TRUE)
        || !is_string($entry['memento_timestamp'] ?? NULL)
        || !preg_match('/^\d{14}$/D', $entry['memento_timestamp'])) {
        throw new \RuntimeException('Invalid removed-file identity, access mode or archived version.');
      }
      $resources[$fid] = ['mode' => $entry['mode'], 'memento_timestamp' => $entry['memento_timestamp']];
      if ($entry['mode'] === 'restrict') {
        if (!is_array($entry['policy'] ?? NULL) || !is_array($entry['policy']['all'] ?? NULL)) {
          throw new \RuntimeException('The restricted policy for a removed file is missing. Save its access choice before submitting.');
        }
        $resources[$fid]['read_policy'] = $entry['policy'];
      }
    }
    return ['parent_fid' => $parent_fid, 'resources' => (object) $resources];
  }

  public static function write(FlatBundleInterface $bundle, string $metadata_directory): void {
    $choices = json_decode((string) ($bundle->get('flat_previous_version_access')->value ?: '{}'), TRUE, 512, JSON_THROW_ON_ERROR) ?: [];
    $deleted = array_values(array_filter(explode(',', (string) $bundle->get('flat_deleted_resources')->value)));
    $document = self::document((string) $bundle->get('flat_fid')->value, $deleted, $choices);
    $json = json_encode($document, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    if (file_put_contents($metadata_directory . '/removal-access.json', $json, LOCK_EX) === FALSE) {
      throw new \RuntimeException('Unable to write the removed-file access choices into the SIP.');
    }
  }

  /** Also activates choices in the asynchronous completion path, idempotently. */
  public static function activateVersionChoices(FlatBundleInterface $bundle): void {
    $choices = json_decode((string) ($bundle->get('flat_previous_version_access')->value ?: '{}'), TRUE, 512, JSON_THROW_ON_ERROR) ?: [];
    $repository = \Drupal::service('flat_permissions.version_policy_repository');
    foreach ($choices as $fid => $entry) {
      if (($entry['mode'] ?? 'keep') !== 'restrict') {
        continue;
      }
      if (empty($entry['memento_timestamp']) || empty($entry['policy'])) {
        throw new \RuntimeException('The selected restricted version policy is incomplete.');
      }
      $current = $repository->load((string) $fid, (string) $entry['memento_timestamp']);
      if ($current && ($current['mode'] ?? '') === 'restricted'
        && json_decode($current['policy'], TRUE) === $entry['policy']) {
        continue;
      }
      $repository->save((string) $fid, (string) $entry['memento_timestamp'], $entry['policy'], 'restricted',
        isset($entry['source_nid']) ? (int) $entry['source_nid'] : NULL, (int) $bundle->getOwnerId());
    }
  }

}
