<?php

use Drupal\Core\Cache\Context\CacheContextsManager;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\flat_deposit\Access\FlatDepositEntityAccessControlHandler;
use Drupal\flat_deposit\Entity\FlatBundle;
use Drupal\flat_deposit\Entity\FlatBundleInterface;
use Drupal\flat_deposit\Ingest\BundleIngestProcessor;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * B6: a bundle cannot be deleted or edited while its DoorKeeper job runs.
 */
final class BundleProcessingLockTest extends TestCase {

  protected function setUp(): void {
    $contexts = $this->createMock(CacheContextsManager::class);
    $contexts->method('assertValidTokens')->willReturn(TRUE);
    $container = new ContainerBuilder();
    $container->set('cache_contexts_manager', $contexts);
    Drupal::setContainer($container);
  }

  protected function tearDown(): void {
    Drupal::unsetContainer();
  }

  public function testOwnerCannotDeleteOrEditWhileProcessingButCanView(): void {
    $owner = $this->account(7, ['use deposit module']);
    $running = $this->bundle(7, locked: TRUE, unsettled: TRUE);
    self::assertTrue($this->access($running, 'delete', $owner)->isForbidden());
    self::assertTrue($this->access($running, 'update', $owner)->isForbidden());
    self::assertTrue($this->access($running, 'view', $owner)->isAllowed());

    // The status alone (e.g. just before the job record exists) also locks.
    $status_only = $this->bundle(7, locked: TRUE, unsettled: FALSE);
    self::assertTrue($this->access($status_only, 'delete', $owner)->isForbidden());

    $idle = $this->bundle(7, locked: FALSE, unsettled: FALSE);
    self::assertTrue($this->access($idle, 'delete', $owner)->isAllowed());
    self::assertTrue($this->access($idle, 'update', $owner)->isAllowed());
    // A job can start without the entity changing: never cache the answer.
    self::assertSame(0, $this->access($idle, 'delete', $owner)->getCacheMaxAge());
  }

  public function testManagersAreLockedOnlyByAnUnsettledJob(): void {
    $manager = $this->account(1, ['manage all flat deposit content']);
    self::assertTrue($this->access($this->bundle(7, locked: TRUE, unsettled: TRUE), 'delete', $manager)->isForbidden());
    // A stale legacy status without a job record can still be cleaned up.
    self::assertTrue($this->access($this->bundle(7, locked: TRUE, unsettled: FALSE), 'delete', $manager)->isAllowed());
  }

  public function testOnlyCompletedJobsSettleTheBundle(): void {
    self::assertFalse(BundleIngestProcessor::jobBlocksChanges(NULL));
    self::assertFalse(BundleIngestProcessor::jobBlocksChanges([]));
    self::assertFalse(BundleIngestProcessor::jobBlocksChanges(['phase' => 'complete']));
    foreach (['queued', 'preparing', 'submitted', 'resume_submitting', 'finalizing', 'needs_review', ''] as $phase) {
      self::assertTrue(BundleIngestProcessor::jobBlocksChanges(['phase' => $phase]), $phase);
    }
  }

  public function testPreDeleteRefusesBeforeTouchingAnyBundle(): void {
    $files = $this->createMock(FileSystemInterface::class);
    $files->expects(self::never())->method('deleteRecursive');
    Drupal::getContainer()->set('file_system', $files);
    $idle = $this->bundle(7, locked: FALSE, unsettled: FALSE);
    $idle->expects(self::never())->method('getLocation');
    $running = $this->bundle(8, locked: TRUE, unsettled: TRUE);

    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('cannot be deleted while its validation or archiving job is unsettled');
    FlatBundle::preDelete($this->createMock(EntityStorageInterface::class), [$idle, $running]);
  }

  public function testArchivedBundlesAreDeletedByTheFinalizerDespiteItsJob(): void {
    $archived = $this->createMock(FlatBundleInterface::class);
    $archived->method('getStatus')->willReturn(FlatBundle::STATUS_ARCHIVED);
    $archived->method('hasUnsettledJob')->willReturn(TRUE);
    $archived->expects(self::never())->method('getLocation');
    FlatBundle::preDelete($this->createMock(EntityStorageInterface::class), [$archived]);
    $this->addToAssertionCount(1);
  }

  public function testActionsFormDisablesEveryChangingButtonWhileLocked(): void {
    require_once dirname(__DIR__, 4) . '/flat_deposit.module';
    $form = ['actions' => []];
    foreach (['delete_bundle', 'edit_bundle', 'enter_metadata', 'edit_metadata', 'validate_bundle', 'archive_bundle', 'reopen_bundle'] as $action) {
      $form['actions'][$action] = ['#type' => 'submit', '#disabled' => FALSE];
    }
    $bundle = $this->createMock(FlatBundle::class);
    $fields = [];
    foreach (['flat_bundle_status' => FlatBundle::STATUS_FAILED, 'flat_cmdi_option' => 'new', 'flat_type' => 'new'] as $name => $value) {
      $fields[$name] = (object) ['value' => $value, 'target_id' => NULL];
    }
    $fields['flat_cmdi_file'] = (object) ['value' => NULL, 'target_id' => 5];
    $bundle->method('get')->willReturnCallback(fn ($name) => $fields[$name]);
    // A needs_review job: status "failed", but the job is unsettled.
    $bundle->method('isLockedForChanges')->willReturn(TRUE);
    $bundle->method('isProcessing')->willReturn(FALSE);
    $form['#flat_bundle'] = $bundle;
    Drupal::getContainer()->set('string_translation', new \Drupal\Core\StringTranslation\TranslationManager(new \Drupal\Core\Language\LanguageDefault(['id' => 'en'])));

    flat_deposit_form_bundle_actions_block_form_alter($form, $this->createMock(\Drupal\Core\Form\FormStateInterface::class), 'bundle_actions_block_form');

    foreach (['delete_bundle', 'edit_bundle', 'enter_metadata', 'edit_metadata', 'validate_bundle', 'archive_bundle', 'reopen_bundle'] as $action) {
      self::assertTrue($form['actions'][$action]['#disabled'], $action);
    }
    self::assertStringContainsString('archive staff', (string) $form['actions']['bundle_status']['#markup']);
  }

  private function access(FlatBundleInterface $bundle, string $operation, AccountInterface $account) {
    $handler = new class($this->createMock(EntityTypeInterface::class)) extends FlatDepositEntityAccessControlHandler {
      public function check($entity, $operation, $account) {
        return $this->checkAccess($entity, $operation, $account);
      }
    };
    return $handler->check($bundle, $operation, $account);
  }

  private function account(int $uid, array $permissions): AccountInterface {
    $account = $this->createMock(AccountInterface::class);
    $account->method('id')->willReturn($uid);
    $account->method('hasPermission')->willReturnCallback(fn ($permission) => in_array($permission, $permissions, TRUE));
    return $account;
  }

  private function bundle(int $owner, bool $locked, bool $unsettled): FlatBundleInterface {
    $bundle = $this->createMock(FlatBundleInterface::class);
    $bundle->method('getOwnerId')->willReturn($owner);
    $bundle->method('id')->willReturn($owner * 10);
    $bundle->method('getStatus')->willReturn($locked ? FlatBundle::STATUS_VALIDATING : FlatBundle::STATUS_OPEN);
    $bundle->method('isLockedForChanges')->willReturn($locked);
    $bundle->method('hasUnsettledJob')->willReturn($unsettled);
    $bundle->method('getCacheContexts')->willReturn([]);
    $bundle->method('getCacheTags')->willReturn(['flat_bundle:' . ($owner * 10)]);
    $bundle->method('getCacheMaxAge')->willReturn(-1);
    return $bundle;
  }

}
