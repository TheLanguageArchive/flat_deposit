<?php

use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\EntityTypeRepositoryInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\KeyValueStore\MemoryStorage;
use Drupal\Core\Lock\NullLockBackend;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\flat_deposit\Ingest\PendingIngest;
use Drupal\flat_deposit\Ingest\PendingIngestConflictException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * H3: interactive collection/metadata ingests wait a bounded time, and a slow
 * one is reconciled later instead of being submitted twice.
 */
final class PendingIngestTest extends TestCase {

  private MemoryStorage $store;
  private array $reports = [];
  private array $status = ['code' => 202, 'body' => ''];

  protected function setUp(): void {
    $module = dirname(__DIR__, 4);
    require_once $module . '/Helpers/IngestService/SIP.php';
    require_once $module . '/Helpers/IngestService/Doorkeeper.php';
    $this->store = new MemoryStorage('flat_deposit.ingest_jobs');
    $loggers = $this->createMock(LoggerChannelFactoryInterface::class);
    $loggers->method('get')->willReturn($this->createMock(LoggerChannelInterface::class));
    $reports = $this->createMock(EntityStorageInterface::class);
    $reports->method('create')->willReturnCallback(function (array $values) {
      $this->reports[] = $values;
      return $this->createMock(EntityInterface::class);
    });
    $types = $this->createMock(EntityTypeManagerInterface::class);
    $types->method('getStorage')->with('flat_report')->willReturn($reports);
    $repository = $this->createMock(EntityTypeRepositoryInterface::class);
    $repository->method('getEntityTypeFromClass')->willReturn('flat_report');
    $container = new ContainerBuilder();
    $container->set('flat_deposit.ingest_job_store', $this->store);
    $container->set('lock', new NullLockBackend());
    $container->set('logger.factory', $loggers);
    $container->set('module_handler', $this->createMock(ModuleHandlerInterface::class));
    $container->set('entity_type.manager', $types);
    $container->set('entity_type.repository', $repository);
    Drupal::setContainer($container);
    PendingIngest::setDoorkeeperFactory(fn () => new class($this) {
      public function __construct(private PendingIngestTest $test) {}
      public function getStatusResponse($sip): array { return $this->test->doorkeeperStatus(); }
    });
  }

  protected function tearDown(): void {
    PendingIngest::setDoorkeeperFactory(NULL);
    Drupal::unsetContainer();
  }

  public function doorkeeperStatus(): array {
    return $this->status;
  }

  public function testSlowIngestIsKeptPendingAndBlocksADuplicateRetry(): void {
    $scope = PendingIngest::newCollectionScope('lat_1_parent', 'New corpus');
    $slow = $this->client(function (array $options) {
      self::assertSame(PendingIngest::WAIT_SECONDS, $options['max_wait'], 'the in-request wait is bounded');
      self::assertLessThan(60, $options['max_wait'], 'well below the proxy/PHP-FPM timeouts');
      $options['before_dispatch']('Collection_abc');
      throw new \IngestPendingException('System: The archive service is taking longer than expected.');
    });
    $result = PendingIngest::run($slow, ['policy' => 'public'], $scope, ['uid' => 42, 'label' => 'New corpus', 'action' => 'Collection creation']);
    self::assertTrue($result['pending']);
    $record = $this->store->get(PendingIngest::key($scope));
    self::assertSame('submitted', $record['phase']);
    self::assertSame('Collection_abc', $record['sip_id']);

    // The same name below the same parent (case-insensitive) is refused
    // while DoorKeeper still works on the first SIP; nothing is submitted.
    $retry = $this->client(fn () => self::fail('A duplicate SIP was submitted.'));
    try {
      PendingIngest::run($retry, [], PendingIngest::newCollectionScope('lat_1_parent', ' new CORPUS '), ['uid' => 42]);
      self::fail('Duplicate accepted');
    }
    catch (PendingIngestConflictException $e) {
      self::assertStringContainsString('still being processed', $e->getMessage());
    }

    // Host cron finishes it and reports to the requester.
    $this->status = ['code' => 200, 'body' => '<result status="succeeded" fid="lat_1_new"/>'];
    self::assertSame(['pending' => 0, 'succeeded' => 1, 'failed' => 0, 'abandoned' => 0, 'unknown' => 0], PendingIngest::reconcileAll());
    self::assertNull($this->store->get(PendingIngest::key($scope)));
    self::assertSame(42, $this->reports[0]['uid']);
    self::assertSame('Collection creation succeeded: New corpus', $this->reports[0]['title']);
  }

  public function testFinishedAndFailedIngestsLeaveNoReservation(): void {
    $scope = PendingIngest::updateScope('collection', 7);
    $done = $this->client(function (array $options) {
      $options['before_dispatch']('Collection_ok');
      return 'lat_1_x';
    });
    self::assertSame(['pending' => FALSE, 'fid' => 'lat_1_x'], PendingIngest::run($done, [], $scope, ['uid' => 1]));
    self::assertNull($this->store->get(PendingIngest::key($scope)));

    $failing = $this->client(fn () => throw new \IngestServiceException('Metadata: Invalid role'));
    try {
      PendingIngest::run($failing, [], $scope, ['uid' => 1]);
      self::fail('Failure swallowed');
    }
    catch (\IngestServiceException $e) {
      self::assertSame('Metadata: Invalid role', $e->getMessage());
    }
    self::assertNull($this->store->get(PendingIngest::key($scope)), 'a definite failure can be corrected and resubmitted');
  }

  public function testReconcileToleratesTransientErrorsAndDropsUnsubmittedRecords(): void {
    $key = PendingIngest::key('bundle-update:9');
    $this->store->set($key, ['phase' => 'submitted', 'sip_id' => 'Collection_x', 'uid' => 3, 'label' => 'B', 'action' => 'Bundle metadata update', 'started' => time() - 7200]);
    $this->status = ['code' => 0, 'body' => ''];
    self::assertSame('pending', PendingIngest::reconcileRecord($key, $this->store->get($key)));
    self::assertSame(1, $this->store->get($key)['status_failures']);

    $record = $this->store->get($key);
    $record['status_failures'] = PendingIngest::STATUS_FAILURE_LIMIT;
    $record['status_failure_since'] = time() - PendingIngest::STATUS_FAILURE_WINDOW - 1;
    $this->store->set($key, $record);
    self::assertSame('unknown', PendingIngest::reconcileRecord($key, $record));
    self::assertSame('Collection_x', $this->store->get($key)['sip_id']);
    self::assertSame('unknown', PendingIngest::reconcileRecord($key, $this->store->get($key)));
    self::assertCount(1, $this->reports);
    self::assertStringContainsString('could not report the result', $this->reports[0]['body']['value']);

    // A request that died before submitting anything only blocks briefly.
    $stale = PendingIngest::key('collection-update:4');
    $this->store->set($stale, ['phase' => 'preparing', 'sip_id' => '', 'started' => time() - PendingIngest::PREPARING_TTL - 1]);
    self::assertSame('abandoned', PendingIngest::reconcileRecord($stale, $this->store->get($stale)));
    self::assertNull($this->store->get($stale));
  }

  private function client(\Closure $ingest): object {
    return new class($ingest) {
      public function __construct(private \Closure $ingest) {}
      public function requestSipIngest(array $options) { return ($this->ingest)($options); }
    };
  }

}
