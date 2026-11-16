<?php

namespace Drupal\flat_deposit\Plugin\QueueWorker;

use Drupal\Core\Queue\Attribute\QueueWorker;
use Drupal\Core\Queue\DelayedRequeueException;
use Drupal\Core\Queue\QueueWorkerBase;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\flat_deposit\Ingest\ArchiveCompletion;

/** Only checks queued receipts, not every user's repository or all bundles. */
#[QueueWorker(id: 'flat_deposit_archive_ready', title: new TranslatableMarkup('FLAT archive indexing completion'), cron: ['time' => 10])]
final class ArchiveReadyQueueWorker extends QueueWorkerBase {

  public function processItem($data): void {
    \Drupal::entityTypeManager()->getStorage('user')->resetCache([(int) $data['uid']]);
    $account = \Drupal::entityTypeManager()->getStorage('user')->load((int) $data['uid']);
    if (!$account || !$account->isActive()) {
      return;
    }
    $switcher = \Drupal::service('account_switcher');
    $switcher->switchTo($account);
    try {
      foreach (ArchiveCompletion::forCurrentUser((string) $data['id']) as $receipt) {
        if ($receipt['id'] === (string) $data['id'] && !$receipt['ready']) {
          throw new DelayedRequeueException(10, 'Archive indexing is not yet visible.');
        }
      }
    }
    finally {
      $switcher->switchBack();
    }
  }

}
