<?php

use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\EntityTypeRepositoryInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\GeneratedLink;
use Drupal\Core\KeyValueStore\MemoryStorage;
use Drupal\Core\Lock\NullLockBackend;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\Core\Queue\QueueFactory;
use Drupal\Core\Url;
use Drupal\Core\Utility\LinkGeneratorInterface;
use Drupal\file\FileInterface;
use Drupal\flat_deposit\Entity\FlatBundle;
use Drupal\flat_deposit\Entity\FlatBundleInterface;
use Drupal\flat_deposit\Entity\FlatReport;
use Drupal\flat_deposit\Ingest\BundleIngestProcessor;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * H2/H3: retryable failures, tolerant status polling, server-side
 * reconciliation and the operator recovery path.
 */
final class BundleJobRecoveryTest extends TestCase {

  private MemoryStorage $store;
  private array $bundles = [];
  private array $responses = [];
  private array $reports = [];
  private bool $failReport = FALSE;
  private string $tmp;

  protected function setUp(): void {
    $module = dirname(__DIR__, 4);
    require_once $module . '/Helpers/IngestService/SIP.php';
    require_once $module . '/Helpers/IngestService/Doorkeeper.php';
    $this->store = new MemoryStorage('flat_deposit.ingest_jobs');
    $this->tmp = sys_get_temp_dir() . '/flat-recovery-' . bin2hex(random_bytes(4));
    mkdir($this->tmp . '/data', 0777, TRUE);
    file_put_contents($this->tmp . '/record.cmdi', '<CMD/>');

    $links = $this->createMock(LinkGeneratorInterface::class);
    $links->method('generate')->willReturn((new GeneratedLink())->setGeneratedLink('<a href="/b">here</a>'));
    $repository = $this->createMock(EntityTypeRepositoryInterface::class);
    $repository->method('getEntityTypeFromClass')->willReturn('flat_report');
    $container = new ContainerBuilder();
    $container->set('link_generator', $links);
    $container->set('entity_type.repository', $repository);
    $container->set('entity_type.manager', $this->entityTypeManager());
    $container->set('string_translation', new \Drupal\Core\StringTranslation\TranslationManager(new \Drupal\Core\Language\LanguageDefault(['id' => 'en'])));
    Drupal::setContainer($container);
  }

  protected function tearDown(): void {
    Drupal::unsetContainer();
    @unlink($this->tmp . '/record.cmdi');
    @rmdir($this->tmp . '/data');
    @rmdir($this->tmp);
  }

  public function testAnUnsubmittedPreconditionFailureIsAnOrdinaryRetryableFailure(): void {
    $this->addBundle(13, FlatBundle::STATUS_VALIDATING);
    $this->store->set('flat_deposit.doorkeeper_job.13', [
      'bundle_id' => 13, 'validate_only' => TRUE, 'requester_uid' => 99, 'job_id' => 'j1',
      'sip_id' => '', 'started' => time(), 'phase' => 'queued',
    ]);

    // User 99 no longer exists: nothing was prepared or moved.
    $this->processor()->processQueued(['bundle_id' => 13, 'job_id' => 'j1']);

    $job = $this->store->get('flat_deposit.doorkeeper_job.13');
    self::assertSame('complete', $job['phase']);
    self::assertSame('failed', $job['outcome']);
    self::assertFalse(BundleIngestProcessor::jobBlocksChanges($job), 'schedule() must accept a new validation');
    self::assertSame(FlatBundle::STATUS_FAILED, $this->bundles[13]->getStatus());
    self::assertCount(1, $this->reports);
    self::assertStringContainsString('no longer exists', $this->reports[0]['body']['value']);
  }

  public function testReportFailureDoesNotLockUnsubmittedJob(): void {
    $this->failReport = TRUE;
    $this->addBundle(13, FlatBundle::STATUS_VALIDATING);
    $key = 'flat_deposit.doorkeeper_job.13';
    $this->store->set($key, ['bundle_id' => 13, 'validate_only' => TRUE, 'requester_uid' => 99,
      'job_id' => 'j', 'sip_id' => '', 'phase' => 'queued']);
    $this->processor()->processQueued(['bundle_id' => 13, 'job_id' => 'j']);
    self::assertSame('complete', $this->store->get($key)['phase']);
    self::assertSame(FlatBundle::STATUS_FAILED, $this->bundles[13]->getStatus());
  }

  public function testOnlyCleanlyRolledBackFailuresAvoidOperatorReview(): void {
    $method = new \ReflectionMethod(BundleIngestProcessor::class, 'unsubmittedFailureProblem');
    $processor = $this->processor();

    // The data never left its source and the CMDI is in the metadata area.
    $this->addBundle(13, FlatBundle::STATUS_FAILED, $this->tmp . '/data');
    self::assertNull($method->invoke($processor, 13, TRUE, new \IngestServiceException('Unable to move bundle data to freeze')));

    // An exception that bypassed the SIP rollback.
    self::assertStringContainsString('not rolled back', $method->invoke($processor, 13, TRUE, new \TypeError('boom')));

    // Rolled back, but the staged data is gone.
    $this->addBundle(14, FlatBundle::STATUS_FAILED, $this->tmp . '/missing');
    self::assertStringContainsString('does not exist', $method->invoke($processor, 14, TRUE, new \IngestServiceException('x')));

    // A failed archive keeps its frozen data by design; a failed validation
    // must have released it.
    FlatRecoveryTestWrapper::$root = $this->tmp;
    stream_wrapper_register('freeze', FlatRecoveryTestWrapper::class);
    try {
      $this->addBundle(15, FlatBundle::STATUS_ARCHIVE_FAILED, 'freeze://data');
      self::assertNull($method->invoke($processor, 15, FALSE, new \IngestServiceException('Error making bag')));
      self::assertStringContainsString('still frozen', $method->invoke($processor, 15, TRUE, new \IngestServiceException('x')));
    }
    finally {
      stream_wrapper_unregister('freeze');
    }
  }

  public function testTransientStatusErrorsDoNotSendALongArchiveToReview(): void {
    $this->addBundle(13, FlatBundle::STATUS_ARCHIVING);
    $key = 'flat_deposit.doorkeeper_job.13';
    // Started two hours ago: the old code gave up on the first error.
    $this->store->set($key, ['bundle_id' => 13, 'validate_only' => FALSE, 'job_id' => 'j', 'sip_id' => 'Bundle_a', 'started' => time() - 7200, 'phase' => 'submitted']);
    $this->responses['Bundle_a'] = ['code' => 503, 'body' => ''];
    $processor = $this->processor();

    for ($i = 1; $i <= BundleIngestProcessor::STATUS_FAILURE_LIMIT; $i++) {
      $processor->refreshStatus($this->bundles[13]);
      self::assertSame('submitted', $this->store->get($key)['phase'], "after $i failures");
    }
    self::assertSame(FlatBundle::STATUS_ARCHIVING, $this->bundles[13]->getStatus());

    // DoorKeeper is back: the failure streak is forgotten.
    $this->responses['Bundle_a'] = ['code' => 202, 'body' => ''];
    $processor->refreshStatus($this->bundles[13]);
    self::assertArrayNotHasKey('status_failures', $this->store->get($key));

    // A persistent failure over the whole window does need review.
    $this->responses['Bundle_a'] = ['code' => 404, 'body' => ''];
    $job = $this->store->get($key);
    $job['status_failures'] = BundleIngestProcessor::STATUS_FAILURE_LIMIT;
    $job['status_failure_since'] = time() - BundleIngestProcessor::STATUS_FAILURE_WINDOW - 1;
    $this->store->set($key, $job);
    $processor->refreshStatus($this->bundles[13]);
    $job = $this->store->get($key);
    self::assertSame('needs_review', $job['phase']);
    self::assertSame('submitted', $job['review_phase']);
    self::assertSame(FlatBundle::STATUS_ARCHIVE_FAILED, $this->bundles[13]->getStatus());
  }

  public function testReconcileCompletesJobsWithoutTheDashboard(): void {
    $this->addBundle(13, FlatBundle::STATUS_ARCHIVING);
    $this->addBundle(15, FlatBundle::STATUS_VALIDATING);
    $this->store->set('flat_deposit.doorkeeper_job.13', ['bundle_id' => 13, 'validate_only' => FALSE, 'job_id' => 'a', 'sip_id' => 'Bundle_done', 'started' => time(), 'phase' => 'submitted']);
    $this->store->set('flat_deposit.doorkeeper_job.14', ['bundle_id' => 14, 'validate_only' => FALSE, 'job_id' => 'b', 'sip_id' => 'Bundle_orphan', 'started' => time(), 'phase' => 'submitted']);
    $this->store->set('flat_deposit.doorkeeper_job.15', ['bundle_id' => 15, 'validate_only' => TRUE, 'job_id' => 'c', 'sip_id' => '', 'started' => time(), 'phase' => 'queued']);
    $this->store->set('flat_deposit.doorkeeper_job.16', ['bundle_id' => 16, 'validate_only' => TRUE, 'job_id' => 'd', 'sip_id' => 'Bundle_busy', 'started' => time(), 'phase' => 'submitted']);
    $this->addBundle(16, FlatBundle::STATUS_VALIDATING);
    $this->responses['Bundle_done'] = ['code' => 200, 'body' => '<result status="failed"><event level="ERROR" logger="nl.mpi.tla.flat.deposit.user.metadata"><message>Invalid role</message></event></result>'];
    $this->responses['Bundle_busy'] = ['code' => 202, 'body' => ''];

    $stats = $this->processor()->reconcile();

    self::assertSame(['checked' => 2, 'settled' => 1, 'pending' => 1, 'missing' => 1, 'errors' => 0], $stats);
    self::assertSame('complete', $this->store->get('flat_deposit.doorkeeper_job.13')['phase']);
    self::assertSame(FlatBundle::STATUS_ARCHIVE_FAILED, $this->bundles[13]->getStatus());
    self::assertStringContainsString('Metadata: Invalid role', $this->reports[0]['body']['value']);
    self::assertSame('queued', $this->store->get('flat_deposit.doorkeeper_job.15')['phase'], 'queue work is left to the worker');
  }

  public function testFailedValidationAndDeletePreserveFrozenDataOnRestoreCollision(): void {
    FlatRecoveryTestWrapper::$root = $this->tmp;
    stream_wrapper_register('freeze', FlatRecoveryTestWrapper::class);
    try {
      $this->addBundle(13, FlatBundle::STATUS_VALIDATING, 'freeze://data');
      $bundle = $this->bundles[13];
      $bundle->method('getEntityTypeId')->willReturn('flat_bundle');
      $bundle->set('flat_original_path', $this->tmp . '/data');
      $key = 'flat_deposit.doorkeeper_job.13';
      $this->store->set($key, ['bundle_id' => 13, 'validate_only' => TRUE,
        'sip_id' => 'Bundle_failed', 'phase' => 'submitted']);
      $this->responses['Bundle_failed'] = ['code' => 200, 'body' => '<result status="failed"/>'];
      // The file helper reports the occupied target as an E_USER_WARNING.
      @$this->processor()->refreshStatus($bundle);
      self::assertSame('needs_review', $this->store->get($key)['phase']);
      self::assertStringContainsString('restore frozen bundle resources', $this->store->get($key)['recovery_reason']);
      self::assertSame('freeze://data', $bundle->getLocation());
      // Even after an operator clears the job, deletion must check the move.
      $this->expectException(\RuntimeException::class);
      $this->expectExceptionMessage('frozen resources could not be restored');
      @FlatBundle::preDelete($this->createMock(EntityStorageInterface::class), [$bundle]);
    }
    finally {
      stream_wrapper_unregister('freeze');
    }
  }

  public function testClearReviewChecksBeforeLettingTheDepositorRetry(): void {
    $this->addBundle(13, FlatBundle::STATUS_FAILED, $this->tmp . '/data');
    $key = 'flat_deposit.doorkeeper_job.13';
    $job = ['bundle_id' => 13, 'validate_only' => TRUE, 'job_id' => 'j', 'sip_id' => '', 'phase' => 'needs_review', 'review_phase' => 'preparing', 'recovery_reason' => 'Worker stopped during SIP preparation.'];
    $this->store->set($key, $job);
    $processor = $this->processor();

    $plan = $processor->clearReview(13);
    self::assertStringContainsString('delete the job record', implode("\n", $plan));
    self::assertSame($job, $this->store->get($key), 'a dry run changes nothing');

    $processor->clearReview(13, FALSE, FALSE, TRUE);
    self::assertNull($this->store->get($key));
    self::assertSame(FlatBundle::STATUS_FAILED, $this->bundles[13]->getStatus());

    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('has no job record');
    $processor->clearReview(13, FALSE, FALSE, TRUE);
  }

  public function testClearReviewNeverEnablesASecondArchive(): void {
    $this->addBundle(13, FlatBundle::STATUS_ARCHIVE_FAILED, $this->tmp . '/data');
    $key = 'flat_deposit.doorkeeper_job.13';
    $this->store->set($key, ['bundle_id' => 13, 'validate_only' => FALSE, 'job_id' => 'j', 'sip_id' => 'Bundle_a', 'phase' => 'needs_review', 'review_phase' => 'submitted', 'recovery_reason' => 'x']);
    $processor = $this->processor();

    foreach ([
      [202, '', 'still processing'],
      [200, '<result status="succeeded" fid="lat_1"/>', 'archiving succeeded'],
      [404, '', 'outcome of the archive submission is unknown'],
    ] as [$code, $body, $message]) {
      $this->responses['Bundle_a'] = ['code' => $code, 'body' => $body];
      try {
        $processor->clearReview(13, FALSE, FALSE, TRUE);
        self::fail("Cleared although DoorKeeper returned $code");
      }
      catch (\RuntimeException $e) {
        self::assertStringContainsString($message, $e->getMessage());
      }
      self::assertSame('needs_review', $this->store->get($key)['phase']);
    }

    // A succeeded archive is finalized by resuming the poll instead.
    $this->responses['Bundle_a'] = ['code' => 200, 'body' => '<result status="succeeded" fid="lat_1"/>'];
    $processor->clearReview(13, TRUE, FALSE, TRUE);
    self::assertSame('submitted', $this->store->get($key)['phase']);
    self::assertSame(FlatBundle::STATUS_ARCHIVING, $this->bundles[13]->getStatus());
  }

  public function testResumeIsRefusedForJobsThatDidNotStopWhileWaiting(): void {
    $this->addBundle(13, FlatBundle::STATUS_ARCHIVE_FAILED, $this->tmp . '/data');
    $this->store->set('flat_deposit.doorkeeper_job.13', ['bundle_id' => 13, 'validate_only' => FALSE, 'job_id' => 'j', 'sip_id' => 'Bundle_a', 'phase' => 'needs_review', 'review_phase' => 'finalizing']);
    $this->responses['Bundle_a'] = ['code' => 200, 'body' => '<result status="succeeded"/>'];
    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('stopped in phase "finalizing"');
    $this->processor()->clearReview(13, TRUE, FALSE, TRUE);
  }

  private function processor(): BundleIngestProcessor {
    $database = $this->createMock(Connection::class);
    // Core's Transaction commits from its destructor; a stand-in suffices.
    $database->method('startTransaction')->willReturnCallback(fn () => new class {
      public function rollBack(): void {}
    });
    $doorkeeper = new class($this) {
      public function __construct(private BundleJobRecoveryTest $test) {}
      public function getStatusResponse($sip): array { return $this->test->response($sip); }
    };
    return new BundleIngestProcessor(
      Drupal::entityTypeManager(),
      $this->createMock(ModuleHandlerInterface::class),
      $this->store,
      new NullLockBackend(),
      $this->createMock(FileSystemInterface::class),
      $this->createMock(LoggerChannelInterface::class),
      $this->createMock(QueueFactory::class),
      $database,
      fn () => $doorkeeper,
    );
  }

  public function response(string $sip): array {
    return $this->responses[$sip] ?? ['code' => 404, 'body' => ''];
  }

  private function entityTypeManager(): EntityTypeManagerInterface {
    $bundles = $this->createMock(EntityStorageInterface::class);
    $bundles->method('load')->willReturnCallback(fn ($id) => $this->bundles[(int) $id] ?? NULL);
    $users = $this->createMock(EntityStorageInterface::class);
    $users->method('load')->willReturn(NULL);
    $file = $this->createMock(FileInterface::class);
    $file->method('getFileUri')->willReturnCallback(fn () => $this->tmp . '/record.cmdi');
    $files = $this->createMock(EntityStorageInterface::class);
    $files->method('load')->willReturn($file);
    $reports = $this->createMock(EntityStorageInterface::class);
    $reports->method('create')->willReturnCallback(function (array $values) {
      if ($this->failReport) {
        throw new \RuntimeException('Report storage unavailable.');
      }
      $this->reports[] = $values;
      return $this->createMock(EntityInterface::class);
    });
    $types = $this->createMock(EntityTypeManagerInterface::class);
    $types->method('getStorage')->willReturnCallback(fn ($type) => match ($type) {
      'flat_bundle' => $bundles,
      'user' => $users,
      'file' => $files,
      'flat_report' => $reports,
    });
    return $types;
  }

  private function addBundle(int $id, string $status, ?string $location = NULL): void {
    $state = (object) [
      'status' => $status,
      'fields' => [
        'flat_location' => $location ?? $this->tmp . '/data',
        'flat_cmdi_file' => 5,
        'flat_parent_title' => 'Corpus',
        'flat_type' => 'new',
        'flat_original_path' => $location ?? $this->tmp . '/data',
      ],
    ];
    $bundle = $this->createMock(FlatBundleInterface::class);
    $bundle->method('id')->willReturn($id);
    $bundle->method('label')->willReturn('Session ' . $id);
    $bundle->method('getOwnerId')->willReturn(7);
    $bundle->method('getStatus')->willReturnCallback(fn () => $state->status);
    $bundle->method('setStatus')->willReturnCallback(function ($status) use ($state, &$bundle) {
      $state->status = $status;
      return $bundle;
    });
    $bundle->method('getLocation')->willReturnCallback(fn () => $state->fields['flat_location']);
    $bundle->method('get')->willReturnCallback(fn ($name) => (object) [
      'value' => $state->fields[$name] ?? NULL,
      'target_id' => $state->fields[$name] ?? NULL,
    ]);
    $bundle->method('set')->willReturnCallback(function ($name, $value) use ($state, &$bundle) {
      $state->fields[$name] = $value;
      return $bundle;
    });
    $bundle->method('toUrl')->willReturn($this->createMock(Url::class));
    $this->bundles[$id] = $bundle;
  }

}

/**
 * Minimal freeze:// wrapper for file_exists() checks.
 */
final class FlatRecoveryTestWrapper {
  public static string $root;
  public $context;

  public function url_stat(string $path, int $flags) {
    return @stat(self::$root . '/' . substr($path, strlen('freeze://')));
  }

}
