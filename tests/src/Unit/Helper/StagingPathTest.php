<?php

use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\Core\File\FileSystemInterface;
use Drupal\flat_deposit\Entity\FlatBundle;
use Drupal\flat_deposit\Entity\FlatBundleInterface;
use Drupal\flat_deposit\Helper\StagingPath;
use Drupal\flat_deposit\Helper\UnsafeStagingPathException;
use Drupal\flat_deposit\Plugin\Validation\Constraint\SafeStagingNameConstraint;
use Drupal\flat_deposit\Plugin\Validation\Constraint\SafeStagingNameConstraintValidator;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * B5: bundle, collection and user names are single staging directory names.
 */
final class StagingPathTest extends TestCase {

  protected function tearDown(): void {
    Drupal::unsetContainer();
    if (in_array('metadata', stream_get_wrappers(), TRUE)) {
      stream_wrapper_unregister('metadata');
    }
  }

  public static function unsafeNames(): array {
    return [
      'traversal into another user' => ['../../alice_at_mpi.nl'],
      'current directory' => ['.'],
      'parent directory' => ['..'],
      'slash' => ['a/b'],
      'backslash' => ['a\\b'],
      'newline' => ["a\nb"],
      'NUL' => ["a\0b"],
      'DEL' => ["a\x7Fb"],
      'C1 control' => ["a\u{0085}b"],
      'invalid UTF-8' => ["a\xC3b"],
      'empty' => [''],
      'blank' => ['   '],
    ];
  }

  #[DataProvider('unsafeNames')]
  public function testUnsafeNamesAreRefused(string $name): void {
    self::assertFalse(StagingPath::isSafeSegment($name));
    $this->expectException(UnsafeStagingPathException::class);
    StagingPath::segment($name, 'bundle name');
  }

  public function testOrdinaryNamesAreUnchanged(): void {
    foreach (['Bundle 1', "O'Brien recordings", 'Café – Ålesund', '...', '.hidden', 'a..b'] as $name) {
      self::assertTrue(StagingPath::isSafeSegment($name), $name);
      self::assertSame($name, StagingPath::segment($name, 'bundle name'));
    }
  }

  public function testUserSegmentMapsShibbolethNamesAndRefusesTraversal(): void {
    self::assertSame('alice_at_mpi.nl', StagingPath::userSegment('alice@mpi.nl'));
    $this->expectException(UnsafeStagingPathException::class);
    StagingPath::userSegment('..');
  }

  public function testBundleDirectoryUsesTheOwnerAndAllThreeSegmentsAreChecked(): void {
    $bundle = $this->bundle('alice@mpi.nl', 'Corpus', 'Session 1');
    self::assertSame('metadata://alice_at_mpi.nl/Corpus/Session 1', StagingPath::bundleMetadataDirectory($bundle));

    foreach ([['alice@mpi.nl', '../x', 'ok'], ['alice@mpi.nl', 'Corpus', '..']] as [$owner, $collection, $title]) {
      try {
        StagingPath::bundleMetadataDirectory($this->bundle($owner, $collection, $title));
        self::fail('Unsafe segment accepted: ' . $collection . '/' . $title);
      }
      catch (UnsafeStagingPathException) {
      }
    }
  }

  public function testEntityConstraintFlagsUnsafeNamesOnly(): void {
    $constraint = new SafeStagingNameConstraint();
    foreach (['..' => 1, 'a/b' => 1, 'Fine name' => 0, '' => 0] as $value => $violations) {
      $context = $this->createMock(ExecutionContextInterface::class);
      $context->expects(self::exactly($violations))->method('addViolation');
      $validator = new SafeStagingNameConstraintValidator();
      $validator->initialize($context);
      $validator->validate((string) $value, $constraint);
    }
  }

  public function testPreDeleteCleansTheOwnersShibbolethDirectoryAndSkipsUnsafeNames(): void {
    $root = sys_get_temp_dir() . '/flat-staging-' . bin2hex(random_bytes(4));
    mkdir($root . '/alice_at_mpi.nl/Corpus/Session 1', 0777, TRUE);
    StagingPathTestWrapper::$root = $root;
    stream_wrapper_register('metadata', StagingPathTestWrapper::class);

    $deleted = [];
    $files = $this->createMock(FileSystemInterface::class);
    $files->method('deleteRecursive')->willReturnCallback(function ($path) use (&$deleted) {
      $deleted[] = $path;
      return TRUE;
    });
    $logger = $this->createMock(LoggerChannelInterface::class);
    $logger->expects(self::once())->method('warning');
    $loggers = $this->createMock(LoggerChannelFactoryInterface::class);
    $loggers->method('get')->willReturn($logger);
    $container = new ContainerBuilder();
    $container->set('file_system', $files);
    $container->set('logger.factory', $loggers);
    Drupal::setContainer($container);

    $storage = $this->createMock(\Drupal\Core\Entity\EntityStorageInterface::class);
    // Before the fix, cleanup used the raw "alice@mpi.nl" and never ran.
    FlatBundle::preDelete($storage, [$this->bundle('alice@mpi.nl', 'Corpus', 'Session 1')]);
    // A legacy "../.." title must never reach deleteRecursive().
    FlatBundle::preDelete($storage, [$this->bundle('bob', 'Corpus', '..')]);

    self::assertSame(['metadata://alice_at_mpi.nl/Corpus/Session 1'], $deleted);
    rmdir($root . '/alice_at_mpi.nl/Corpus/Session 1');
    rmdir($root . '/alice_at_mpi.nl/Corpus');
    rmdir($root . '/alice_at_mpi.nl');
    rmdir($root);
  }

  private function bundle(string $owner, string $collection, string $title): FlatBundleInterface {
    $user = $this->createMock(UserInterface::class);
    $user->method('getAccountName')->willReturn($owner);
    $parent_title = $this->createMock(FieldItemListInterface::class);
    $parent_title->method('__get')->with('value')->willReturn($collection);
    $bundle = $this->createMock(FlatBundleInterface::class);
    $bundle->method('getOwner')->willReturn($user);
    $bundle->method('get')->with('flat_parent_title')->willReturn($parent_title);
    $bundle->method('label')->willReturn($title);
    $bundle->method('getStatus')->willReturn(FlatBundle::STATUS_OPEN);
    $bundle->method('getLocation')->willReturn(NULL);
    $bundle->method('hasUnsettledJob')->willReturn(FALSE);
    return $bundle;
  }

}

/**
 * Minimal metadata:// wrapper for is_dir() in the preDelete test.
 */
final class StagingPathTestWrapper {
  public static string $root;
  public $context;

  public function url_stat(string $path, int $flags) {
    return @stat(self::$root . '/' . substr($path, strlen('metadata://')));
  }

}
