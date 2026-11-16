<?php

namespace Drupal\flat_deposit\Ingest;

/** Captures the human requester before metadata ingestion's service callbacks. */
final class MetadataReady {
  public static function queue(int|string $nid, ?string $label): void {
    if ($label === NULL || $label === '' || !ctype_digit((string) $nid) || !\Drupal::currentUser()->isAuthenticated()
      || !\Drupal::hasService('flat_browser.push') || !\Drupal::service('flat_browser.push')->enabled()) return;
    $attributes = \Drupal::request()->attributes;
    $key = 'flat_metadata_ready:' . $nid . ':' . $label;
    if ($attributes->has($key)) return;
    $node = \Drupal::entityTypeManager()->getStorage('node')->loadUnchanged((int) $nid);
    if (!$node) return;
    $changed = (int) $node->getChangedTime();
    $attributes->set($key, TRUE);
    \Drupal::queue('flat_deposit_metadata_ready')->createItem([
      'nid' => (int) $nid, 'label' => $label, 'changed' => $changed, 'uid' => (int) \Drupal::currentUser()->id(),
      'id' => bin2hex(random_bytes(16)), 'expires' => time() + 86400,
    ]);
  }
}
