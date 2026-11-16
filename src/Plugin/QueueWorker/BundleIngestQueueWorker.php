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
    $this->processor->processQueued((array) $data);
  }

}
