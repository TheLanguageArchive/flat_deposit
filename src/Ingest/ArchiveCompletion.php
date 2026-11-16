<?php

namespace Drupal\flat_deposit\Ingest;

use Drupal\Core\Cache\Cache;
use Drupal\flat_deposit\Entity\FlatBundleInterface;
use Drupal\flat_deposit\Helper\FlatUtils;

/** Keeps confirmed archive outcomes after their staging entities are deleted. */
final class ArchiveCompletion {

  private const RETENTION = 86400;

  public static function record(FlatBundleInterface $bundle, string $fid): void {
    $receipt = [
      'id' => (string) $bundle->id(),
      'label' => (string) $bundle->label(),
      'parent_id' => (string) $bundle->get('flat_parent')->target_id,
      'fid' => $fid,
      'completed' => time(),
      'ready' => FALSE,
    ];
    self::store((int) $bundle->getOwnerId())->setWithExpire($receipt['id'], $receipt, self::RETENTION);
    Cache::invalidateTags(['node_list', 'flat_browser_hierarchy']);
    // The new item appears in its parent's listing and in every ancestor's.
    if (function_exists('flat_browser_invalidate_json_cache')) flat_browser_invalidate_json_cache([$receipt['parent_id']]);
    if (\Drupal::hasService('flat_browser.push') && \Drupal::service('flat_browser.push')->enabled()) {
      \Drupal::queue('flat_deposit_archive_ready')->createItem([
        'uid' => (int) $bundle->getOwnerId(), 'id' => $receipt['id'],
      ]);
    }
  }

  /** Read only the current user's receipts, checking uncached Solr visibility. */
  public static function forCurrentUser(?string $id = NULL): array {
    $uid = (int) \Drupal::currentUser()->id();
    $store = self::store($uid);
    if ($id === NULL) {
      $receipts = $store->getAll();
    }
    else {
      $receipt = $store->get($id);
      $receipts = is_array($receipt) ? [$id => $receipt] : [];
    }
    $acknowledged = $receipts
      ? self::acknowledgements($uid)->getMultiple(array_keys($receipts))
      : [];
    foreach ($receipts as &$receipt) {
      if (!$receipt['ready'] && \Drupal::hasService('flat_browser.solr_connector')) {
        try {
          $nid = FlatUtils::getParentNidByFid($receipt['fid']);
          $connector = \Drupal::service('flat_browser.solr_connector');
          $connection = $connector->getConnectionInfo();
          if ($nid && $connection) {
            $nid_field = $connector->getNidFieldName($connection['mapping']);
            // Query by exact node ID, avoiding the child-tree row limit and
            // its permanent cache. Normal Solr permission filters still apply.
            $result = $connector->searchNodes('', 1, 0, [], [$nid_field . ':' . (int) $nid],
              [$nid_field], [], $receipt['parent_id'], 'browse');
            if (!empty($result['response']['numFound'])) {
              // A request made during indexing may have repopulated the cache
              // with the old listing. Invalidate again only after Solr is ready.
              Cache::invalidateTags(['node_list', 'flat_browser_hierarchy']);
              if (function_exists('flat_browser_invalidate_json_cache')) flat_browser_invalidate_json_cache([$nid, $receipt['parent_id']]);
              $receipt['ready'] = TRUE;
              $store->setWithExpire($receipt['id'], $receipt,
                max(1, self::RETENTION - (time() - $receipt['completed'])));
            }
          }
        }
        catch (\Throwable $e) {
          // Search outages must not break the bundle status endpoint. The
          // receipt stays pending and is checked again on the next poll.
        }
      }
      if ($receipt['ready'] && empty($receipt['push_queued'])
        && \Drupal::hasService('flat_browser.push') && \Drupal::service('flat_browser.push')->enabled()) {
        if (!isset($acknowledged[$receipt['id']])) self::push($uid, $receipt);
        $receipt['push_queued'] = TRUE;
        $store->setWithExpire($receipt['id'], $receipt,
          max(1, self::RETENTION - (time() - $receipt['completed'])));
      }
      unset($receipt['fid'], $receipt['push_queued']);
      $receipt['notified'] = isset($acknowledged[$receipt['id']]);
    }
    return array_values($receipts);
  }

  /** Marks a receipt as shown without losing its pending hierarchy refresh. */
  public static function acknowledgeForCurrentUser(string $id): bool {
    if (!ctype_digit($id)) {
      return FALSE;
    }
    $uid = (int) \Drupal::currentUser()->id();
    $receipt = self::store($uid)->get($id);
    if (!is_array($receipt)) {
      return FALSE;
    }
    self::acknowledgements($uid)->setWithExpire($id, TRUE,
      max(1, self::RETENTION - (time() - (int) $receipt['completed'])));
    return TRUE;
  }

  private static function push(int $uid, array $receipt): void {
    if (\Drupal::hasService('flat_browser.push')) {
      \Drupal::service('flat_browser.push')->publish($uid,
        'archive.ready',
        ['bundle_id' => $receipt['id'], 'label' => $receipt['label'], 'ready' => TRUE,
          'parent_nid' => (string) ($receipt['parent_id'] ?? '')],
        'archive:' . $receipt['id'] . ':ready');
    }
  }

  private static function store(int $uid) {
    return \Drupal::service('keyvalue.expirable')->get('flat_deposit.archive_completed.' . $uid);
  }

  private static function acknowledgements(int $uid) {
    return \Drupal::service('keyvalue.expirable')->get('flat_deposit.archive_notified.' . $uid);
  }

}
