<?php

namespace Drupal\flat_deposit\Plugin\QueueWorker;

use Drupal\Core\Cache\Cache;
use Drupal\Core\Queue\Attribute\QueueWorker;
use Drupal\Core\Queue\DelayedRequeueException;
use Drupal\Core\Queue\QueueWorkerBase;
use Drupal\Core\StringTranslation\TranslatableMarkup;

#[QueueWorker(id: 'flat_deposit_metadata_ready', title: new TranslatableMarkup('FLAT metadata indexing readiness'), cron: ['time' => 10])]
final class MetadataReadyQueueWorker extends QueueWorkerBase {
  public function processItem($data): void {
    if (($data['expires'] ?? 0) < time()) return;
    \Drupal::entityTypeManager()->getStorage('user')->resetCache([(int) $data['uid']]);
    $account = \Drupal::entityTypeManager()->getStorage('user')->load((int) $data['uid']);
    \Drupal::entityTypeManager()->getStorage('node')->resetCache([(int) $data['nid']]);
    $node = \Drupal::entityTypeManager()->getStorage('node')->load((int) $data['nid']);
    if (!$account || !$account->isActive() || !$node || !$node->access('view', $account)) return;
    $switcher = \Drupal::service('account_switcher');
    $switcher->switchTo($account);
    try {
      $connector = \Drupal::service('flat_browser.solr_connector');
      $connection = $connector->getConnectionInfo();
      if (!$connection) throw new DelayedRequeueException(10, 'Search is not available.');
      $title = $connection['mapping']['title'] ?? 'ss_title';
      $changed = $connection['mapping']['changed'] ?? NULL;
      if (!$changed) throw new DelayedRequeueException(10, 'The index must expose its changed timestamp.');
      $result = $connector->getNodesByNids([(int) $data['nid']], [$title, $changed]);
      foreach ($result['response']['docs'] ?? [] as $doc) {
        $indexedChanged = (array) ($doc[$changed] ?? []);
        $indexedChanged = $indexedChanged ? reset($indexedChanged) : 0;
        $indexedChanged = is_numeric($indexedChanged) ? (int) $indexedChanged : (int) strtotime((string) $indexedChanged);
        if ($indexedChanged >= (int) $data['changed'] && in_array($data['label'], (array) ($doc[$title] ?? []), TRUE)) {
          Cache::invalidateTags(['node_list', 'flat_browser_hierarchy']);
          if (function_exists('flat_browser_invalidate_json_cache')) flat_browser_invalidate_json_cache([(int) $data['nid']]);
          \Drupal::service('flat_browser.push')->publish((int) $data['uid'], 'metadata.ready',
            ['nid' => $data['nid'], 'label' => $data['label']], 'metadata:' . $data['id']);
          return;
        }
      }
      throw new DelayedRequeueException(10, 'Metadata is not indexed yet.');
    }
    finally { $switcher->switchBack(); }
  }
}
