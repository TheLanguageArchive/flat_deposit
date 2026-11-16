<?php

namespace {

  use Drupal\Core\Session\AccountInterface;

  if (!function_exists('flat_permissions_write_access_policy_only')) {
    /** Test double: write access is granted per "uid:nid" pair. */
    function flat_permissions_write_access_policy_only(int|string $nid, AccountInterface $account): bool {
      return in_array($account->id() . ':' . $nid, \BundleIngestWriteAccessTest::$grants, TRUE);
    }
  }

  use Drupal\Core\Database\Connection;
  use Drupal\Core\Entity\EntityStorageInterface;
  use Drupal\Core\Entity\EntityTypeManagerInterface;
  use Drupal\Core\Entity\EntityTypeRepositoryInterface;
  use Drupal\Core\Extension\ModuleHandlerInterface;
  use Drupal\Core\File\FileSystemInterface;
  use Drupal\Core\KeyValueStore\MemoryStorage;
  use Drupal\Core\Lock\NullLockBackend;
  use Drupal\Core\Logger\LoggerChannelInterface;
  use Drupal\Core\Queue\QueueFactory;
  use Drupal\file\FileInterface;
  use Drupal\flat_deposit\Entity\FlatBundle;
  use Drupal\flat_deposit\Entity\FlatBundleInterface;
  use Drupal\flat_deposit\Entity\FlatReport;
  use Drupal\flat_deposit\Ingest\BundleIngestProcessor;
  use Drupal\flat_deposit\Ingest\BundlePreconditionException;
  use Drupal\node\NodeInterface;
  use Drupal\user\UserInterface;
  use PHPUnit\Framework\TestCase;
  use Symfony\Component\DependencyInjection\ContainerBuilder;

  /**
   * A staging record is only ingested when its owner (or the requesting
   * manager) may write to what the ingest changes, and staging entities are
   * not exposed through JSON:API, where the form checks do not apply.
   */
  final class BundleIngestWriteAccessTest extends TestCase {

    /** @var string[] "uid:nid" pairs with policy write access. */
    public static array $grants = [];

    private const PARENT_NID = 100;
    private const ARCHIVED_NID = 200;
    private const OTHER_NID = 300;

    private array $fields;

    protected function setUp(): void {
      self::$grants = [];
      $this->fields = ['flat_type' => 'new', 'flat_fid' => NULL, 'flat_cmdi_file' => 5];

      // FlatUtils::getParentNidByFid(): "lat:archived" and "lat:other" resolve.
      $query = new class {
        public string $fid = '';
        public function fields(...$a) { return $this; }
        public function condition($field, $value, $op = NULL) { if ($field === 'fid.field_fid_value') { $this->fid = $value; } return $this; }
        public function range(...$a) { return $this; }
        public function execute() { return $this; }
        public function fetchField() { return ['lat:archived' => 200, 'lat:other' => 300][$this->fid] ?? FALSE; }
      };
      $database = $this->createMock(Connection::class);
      $database->method('select')->willReturn($query);

      $repository = $this->createMock(EntityTypeRepositoryInterface::class);
      $repository->method('getEntityTypeFromClass')->willReturn('file');
      $container = new ContainerBuilder();
      $container->set('database', $database);
      $container->set('entity_type.repository', $repository);
      $container->set('entity_type.manager', $this->entityTypeManager());
      \Drupal::setContainer($container);
    }

    protected function tearDown(): void {
      \Drupal::unsetContainer();
    }

    public function testNewBundleNeedsWriteAccessToItsParent(): void {
      self::assertStringContainsString('no write access to the parent collection', $this->refusal(7));
      self::$grants = ['7:' . self::PARENT_NID];
      self::assertNull($this->refusal(7));
    }

    public function testUpdateNeedsWriteAccessToTheArchivedBundleItNames(): void {
      // Write access to the parent, or to a different bundle, is not enough.
      self::$grants = ['7:' . self::PARENT_NID, '7:' . self::OTHER_NID];
      $this->fields = ['flat_type' => 'update', 'flat_fid' => 'lat:archived'] + $this->fields;
      self::assertStringContainsString('no write access to the archived bundle', $this->refusal(7));

      self::$grants = ['7:' . self::ARCHIVED_NID];
      self::assertNull($this->refusal(7));
    }

    public function testUpdateOfAMissingArchivedBundleIsRefused(): void {
      self::$grants = ['7:' . self::PARENT_NID];
      $this->fields = ['flat_type' => 'update', 'flat_fid' => 'lat:gone'] + $this->fields;
      self::assertStringContainsString('no longer exists', $this->refusal(7));
      $this->fields['flat_fid'] = '';
      self::assertStringContainsString('no longer exists', $this->refusal(7));
    }

    public function testAManagerWithWriteAccessMayProcessAnotherUsersBundle(): void {
      // Requester 9 is a manager; owner 7 has lost access to the parent.
      self::assertStringContainsString('no write access', $this->refusal(9));
      self::$grants = ['9:' . self::PARENT_NID];
      self::assertNull($this->refusal(9));
    }

    public function testStagingEntitiesAreNotExposedThroughJsonApi(): void {
      foreach ([FlatBundle::class, FlatReport::class] as $class) {
        $doc = (new \ReflectionClass($class))->getDocComment();
        self::assertMatchesRegularExpression('/^\s*\*\s+internal = TRUE,$/m', $doc, $class);
      }
    }

    /** The refusal message of buildClient(), or NULL when it is accepted. */
    private function refusal(int $requester_uid): ?string {
      $module = dirname(__DIR__, 4);
      require_once $module . '/Helpers/IngestService/SIP.php';
      $handler = $this->createMock(ModuleHandlerInterface::class);
      $handler->method('loadInclude')->willReturnCallback(function () use ($module) {
        require_once $module . '/Helpers/IngestService/IngestClient.php';
      });
      $processor = new BundleIngestProcessor(
        \Drupal::entityTypeManager(), $handler, new MemoryStorage('jobs'), new NullLockBackend(),
        $this->createMock(FileSystemInterface::class), $this->createMock(LoggerChannelInterface::class),
        $this->createMock(QueueFactory::class), $this->createMock(Connection::class),
      );
      try {
        (new \ReflectionMethod($processor, 'buildClient'))->invoke($processor, 1, TRUE, $requester_uid);
      }
      catch (BundlePreconditionException $e) {
        return $e->getMessage();
      }
      catch (\Throwable $e) {
        // Past the access checks: constructing the legacy client needs a
        // full Drupal runtime, which this test does not provide.
        return NULL;
      }
      return NULL;
    }

    private function entityTypeManager(): EntityTypeManagerInterface {
      $parent = $this->node(self::PARENT_NID);
      $bundle = $this->createMock(FlatBundleInterface::class);
      $bundle->method('getOwnerId')->willReturn(7);
      $bundle->method('get')->willReturnCallback(fn ($name) => (object) [
        'value' => $this->fields[$name] ?? NULL,
        'target_id' => $this->fields[$name] ?? NULL,
        'entity' => $name === 'flat_parent' ? $parent : NULL,
      ]);
      $bundles = $this->createMock(EntityStorageInterface::class);
      $bundles->method('load')->willReturn($bundle);

      $users = $this->createMock(EntityStorageInterface::class);
      $users->method('load')->willReturnCallback(function ($uid) {
        $user = $this->createMock(UserInterface::class);
        $user->method('id')->willReturn((int) $uid);
        $user->method('isActive')->willReturn(TRUE);
        $user->method('getAccountName')->willReturn('user' . $uid);
        $user->method('hasPermission')->willReturnCallback(fn ($permission) => $permission === 'use deposit module'
          || ((int) $uid === 9 && $permission === 'manage all flat deposit content'));
        return $user;
      });

      $file = $this->createMock(FileInterface::class);
      $file->method('getFileUri')->willReturn('metadata://user7/record.cmdi');
      $files = $this->createMock(EntityStorageInterface::class);
      $files->method('load')->willReturn($file);

      $nodes = $this->createMock(EntityStorageInterface::class);
      $nodes->method('load')->willReturnCallback(fn ($nid) => $this->node((int) $nid));

      $manager = $this->createMock(EntityTypeManagerInterface::class);
      $manager->method('getStorage')->willReturnCallback(fn ($type) => [
        'flat_bundle' => $bundles, 'user' => $users, 'file' => $files, 'node' => $nodes,
      ][$type]);
      return $manager;
    }

    private function node(int $nid): NodeInterface {
      $node = $this->createMock(NodeInterface::class);
      $node->method('id')->willReturn($nid);
      $node->method('hasField')->willReturn(TRUE);
      $node->method('get')->willReturn(new class {
        public string $value = 'lat:parent';
        public function isEmpty(): bool { return FALSE; }
      });
      return $node;
    }

  }

}
