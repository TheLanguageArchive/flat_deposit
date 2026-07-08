<?php

namespace Drupal\flat_deposit\Plugin\QueueWorker;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Queue\Attribute\QueueWorker;
use Drupal\Core\Queue\QueueWorkerBase;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\flat_deposit\Entity\FlatBundle;
use Drupal\flat_deposit\Entity\FlatReport;
use Drupal\flat_deposit\Ingest\BundleIngestProcessor;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Processes queued bundle validation and archiving operations.
 */
#[QueueWorker(
  id: 'flat_deposit_bundle_ingest',
  title: new TranslatableMarkup('FLAT bundle ingest'),
  cron: ['time' => 60],
)]
final class BundleIngestQueueWorker extends QueueWorkerBase implements ContainerFactoryPluginInterface {

  public function __construct(
    array $configuration,
    string $plugin_id,
    mixed $plugin_definition,
    private readonly BundleIngestProcessor $processor,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly LoggerChannelInterface $logger,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    return new static(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $container->get('flat_deposit.bundle_ingest_processor'),
      $container->get('entity_type.manager'),
      $container->get('logger.channel.flat_deposit'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function processItem($data): void {
    $bundle_id = (int) ($data['bundle_id'] ?? 0);
    $bundle = $this->entityTypeManager->getStorage('flat_bundle')->load($bundle_id);
    if (!$bundle) {
      return;
    }

    try {
      $this->processor->process(
        $bundle_id,
        (bool) ($data['validate_only'] ?? FALSE),
        (int) ($data['requester_uid'] ?? 0),
      );
    }
    catch (\Throwable $exception) {
      $this->logger->error('Background processing of bundle @id failed: @message', [
        '@id' => $bundle_id,
        '@message' => $exception->getMessage(),
      ]);

      // IngestServiceException is rolled back and reported by the legacy
      // pipeline. Cover failures that occur before that pipeline starts.
      $bundle = $this->entityTypeManager->getStorage('flat_bundle')->load($bundle_id);
      $failure_status = !empty($data['validate_only'])
        ? FlatBundle::STATUS_FAILED
        : FlatBundle::STATUS_ARCHIVE_FAILED;
      if ($bundle && !in_array($bundle->getStatus(), [FlatBundle::STATUS_FAILED, FlatBundle::STATUS_ARCHIVE_FAILED], TRUE)) {
        $bundle->setStatus($failure_status);
        $bundle->save();
        $action = !empty($data['validate_only']) ? 'Validation' : 'Archiving';
        $title = $bundle->getTitle();
        $message = htmlspecialchars($exception->getMessage(), ENT_QUOTES);
        FlatReport::createForBundle(
          $bundle->getOwnerId(),
          FlatReport::workflowTitle($title, $action, FALSE),
          sprintf('<p>%s of %s failed</p>', $action, htmlspecialchars($title, ENT_QUOTES)),
          sprintf('<p>%s of %s failed.</p><p>Exception message:</p><p>%s</p>', $action, htmlspecialchars($title, ENT_QUOTES), $message),
        );
      }
    }
  }

}
