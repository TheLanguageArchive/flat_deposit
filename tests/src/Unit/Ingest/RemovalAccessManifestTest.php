<?php

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\flat_deposit\Entity\FlatBundleInterface;
use Drupal\flat_deposit\Ingest\RemovalAccessManifest;
use PHPUnit\Framework\TestCase;

final class RemovalAccessManifestTest extends TestCase {

  protected function tearDown(): void { Drupal::unsetContainer(); }

  private function choices(): array {
    return [
      'lat_removed' => ['resource_id' => 'd10001', 'mode' => 'restrict',
        'memento_timestamp' => '20261005000000', 'policy' => ['all' => ['roles' => ['none']]]],
      'lat_replaced' => ['mode' => 'keep', 'memento_timestamp' => '20261004000000'],
    ];
  }

  public function testRestrictedChoiceUsesStableFidAndExcludesReplacement(): void {
    $document = RemovalAccessManifest::document('lat_bundle', ['d10001'], $this->choices());
    self::assertSame(['lat_removed' => ['mode' => 'restrict', 'memento_timestamp' => '20261005000000',
      'read_policy' => ['all' => ['roles' => ['none']]]]], (array) $document['resources']);
  }

  public function testKeepDoesNotCarryARestrictedSnapshot(): void {
    $choices = $this->choices();
    $choices['lat_removed']['mode'] = 'keep';
    $document = RemovalAccessManifest::document('lat_bundle', ['d10001'], $choices);
    self::assertSame(['lat_removed' => ['mode' => 'keep', 'memento_timestamp' => '20261005000000']], (array) $document['resources']);
    self::assertSame('{}', json_encode(RemovalAccessManifest::document('lat_bundle', [], [])['resources']));
  }

  public function testMissingOrAmbiguousChoiceFailsClosed(): void {
    foreach ([[], ['other' => $this->choices()['lat_removed']] + $this->choices()] as $choices) {
      try { RemovalAccessManifest::document('lat_bundle', ['d10001'], $choices); self::fail('Missing or ambiguous choice was accepted.'); }
      catch (RuntimeException $exception) { self::assertStringContainsString('missing or ambiguous', $exception->getMessage()); }
    }
  }

  public function testCompletionAppliesRestrictedVersionPolicyOnceAndSkipsKeep(): void {
    $repository = new class {
      public array $records = [];
      public array $calls = [];
      public function load($fid, $timestamp) { return $this->records[$fid . $timestamp] ?? NULL; }
      public function save($fid, $timestamp, $policy, $mode, $source, $actor) {
        $this->calls[] = [$fid, $timestamp, $mode, $actor];
        $this->records[$fid . $timestamp] = ['mode' => $mode, 'policy' => json_encode($policy)];
      }
    };
    $container = new ContainerBuilder();
    $container->set('flat_permissions.version_policy_repository', $repository);
    Drupal::setContainer($container);
    $field = $this->createMock(FieldItemListInterface::class);
    $field->method('__get')->with('value')->willReturn(json_encode($this->choices()));
    $bundle = $this->createMock(FlatBundleInterface::class);
    $bundle->method('get')->with('flat_previous_version_access')->willReturn($field);
    $bundle->method('getOwnerId')->willReturn('8');
    RemovalAccessManifest::activateVersionChoices($bundle);
    RemovalAccessManifest::activateVersionChoices($bundle);
    self::assertSame([['lat_removed', '20261005000000', 'restricted', 8]], $repository->calls);
  }

}
