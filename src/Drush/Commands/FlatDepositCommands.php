<?php

declare(strict_types=1);

namespace Drupal\flat_deposit\Drush\Commands;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\flat_deposit\Ingest\BundleIngestProcessor;
use Drupal\flat_deposit\Ingest\PendingIngest;
use Drush\Attributes as CLI;
use Drush\Commands\DrushCommands;
use Psr\Container\ContainerInterface;

/**
 * Operator commands for DoorKeeper ingest jobs.
 */
final class FlatDepositCommands extends DrushCommands {

  public function __construct(
    private readonly BundleIngestProcessor $processor,
    private readonly EntityTypeManagerInterface $entityTypeManager,
  ) {
    parent::__construct();
  }

  /**
   * Creates the command handler from the Drupal service container.
   */
  public static function create(ContainerInterface $container): self {
    return new self(
      $container->get('flat_deposit.bundle_ingest_processor'),
      $container->get('entity_type.manager'),
    );
  }

  /**
   * Polls DoorKeeper for every submitted ingest and applies final results.
   *
   * Completes validations and archives whose depositor never returns to the
   * dashboard, and settles collection/metadata submissions that outlasted
   * their form request. Intended for host cron.
   */
  #[CLI\Command(name: 'flat-deposit:reconcile', aliases: ['fd-reconcile'])]
  #[CLI\Option(name: 'time-limit', description: 'Stop starting new checks after this many seconds (0: no limit).')]
  #[CLI\Usage(name: 'drush flat-deposit:reconcile --time-limit=240', description: 'Reconcile in-flight jobs for at most four minutes.')]
  public function reconcile(array $options = ['time-limit' => 240]): int {
    $limit = max(0, (int) $options['time-limit']);
    $started = time();
    $bundles = $this->processor->reconcile($limit);
    $remaining = $limit > 0 ? max(1, $limit - (time() - $started)) : 0;
    $pending = PendingIngest::reconcileAll($remaining);
    $this->logger()->notice(sprintf(
      'Bundle jobs: %d checked, %d settled, %d still running, %d without bundle, %d errors. Collection/metadata submissions: %d still running, %d succeeded, %d failed, %d abandoned, %d unknown.',
      $bundles['checked'], $bundles['settled'], $bundles['pending'], $bundles['missing'], $bundles['errors'],
      $pending['pending'], $pending['succeeded'], $pending['failed'], $pending['abandoned'], $pending['unknown'],
    ));
    return $bundles['errors'] ? self::EXIT_FAILURE : self::EXIT_SUCCESS;
  }

  /**
   * Lists DoorKeeper ingest jobs that are not complete.
   */
  #[CLI\Command(name: 'flat-deposit:jobs', aliases: ['fd-jobs'])]
  #[CLI\Option(name: 'all', description: 'Include completed bundle jobs.')]
  #[CLI\Usage(name: 'drush flat-deposit:jobs', description: 'Show unsettled jobs, including those awaiting review.')]
  public function jobs(array $options = ['all' => FALSE]): int {
    $storage = $this->entityTypeManager->getStorage('flat_bundle');
    $rows = [];
    foreach ($this->processor->jobs() as $id => $job) {
      if (!$options['all'] && ($job['phase'] ?? '') === 'complete') {
        continue;
      }
      $bundle = $storage->load($id);
      $rows[] = [
        (string) $id,
        $bundle ? (string) $bundle->getStatus() : '(deleted)',
        !empty($job['validate_only']) ? 'validate' : 'archive',
        (string) ($job['phase'] ?? ''),
        (string) ($job['sip_id'] ?? ''),
        isset($job['started']) ? date('Y-m-d H:i', (int) $job['started']) : '',
        (string) ($job['recovery_reason'] ?? $job['failure_reason'] ?? ''),
      ];
    }
    $this->io()->table(['Bundle', 'Status', 'Job', 'Phase', 'SIP', 'Started', 'Reason'], $rows);
    $pending = [];
    foreach (PendingIngest::records() as $record) {
      $pending[] = [
        (string) ($record['action'] ?? ''),
        (string) ($record['label'] ?? ''),
        (string) ($record['phase'] ?? ''),
        (string) ($record['sip_id'] ?? ''),
        isset($record['started']) ? date('Y-m-d H:i', (int) $record['started']) : '',
      ];
    }
    if ($pending) {
      $this->io()->table(['Submission', 'Name', 'Phase', 'SIP', 'Started'], $pending);
    }
    return self::EXIT_SUCCESS;
  }

  /**
   * Clears a bundle job that awaits operator review, after safety checks.
   *
   * Without --resume the job record is removed and the bundle set to its
   * failed status, so the depositor can re-open or retry it. With --resume a
   * submitted SIP is polled again and finalized normally. The command
   * refuses when DoorKeeper is still running the SIP, when an archive may
   * have succeeded, or when the staged files cannot be found; --force
   * overrides only the last two, after you have checked DoorKeeper, Fedora
   * and the staging area yourself.
   */
  #[CLI\Command(name: 'flat-deposit:clear-review', aliases: ['fd-clear-review'])]
  #[CLI\Argument(name: 'bundle_id', description: 'The flat_bundle entity ID.')]
  #[CLI\Option(name: 'resume', description: 'Resume polling the submitted SIP instead of clearing the job.')]
  #[CLI\Option(name: 'force', description: 'Clear although the archive outcome is unknown or staged files are missing.')]
  #[CLI\Usage(name: 'drush flat-deposit:clear-review 13', description: 'Check bundle 13 and, after confirmation, let its depositor retry it.')]
  #[CLI\Usage(name: 'drush flat-deposit:clear-review 13 --resume', description: 'Resume polling the SIP of bundle 13.')]
  public function clearReview(int $bundle_id, array $options = ['resume' => FALSE, 'force' => FALSE]): int {
    $resume = (bool) $options['resume'];
    $force = (bool) $options['force'];
    try {
      $plan = $this->processor->clearReview($bundle_id, $resume, $force, FALSE);
    }
    catch (\RuntimeException $e) {
      $this->logger()->error($e->getMessage());
      return self::EXIT_FAILURE;
    }
    $this->io()->listing($plan);
    if (!$this->io()->confirm('Apply this action?', FALSE)) {
      $this->logger()->notice('Nothing was changed.');
      return self::EXIT_SUCCESS;
    }
    try {
      $this->processor->clearReview($bundle_id, $resume, $force, TRUE);
    }
    catch (\RuntimeException $e) {
      $this->logger()->error($e->getMessage());
      return self::EXIT_FAILURE;
    }
    $this->logger()->success($resume
      ? sprintf('Bundle %d will be finalized by the next status check.', $bundle_id)
      : sprintf('Bundle %d can be re-opened or retried by its depositor.', $bundle_id));
    return self::EXIT_SUCCESS;
  }

}
