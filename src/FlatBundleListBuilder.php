<?php

namespace Drupal\flat_deposit;

use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityListBuilder;

/**
 * Admin list builder for FLAT bundle entities.
 */
class FlatBundleListBuilder extends EntityListBuilder {

  /**
   * {@inheritdoc}
   */
  public function buildHeader() {
    $header['title'] = $this->t('Name');
    $header['collection'] = $this->t('Collection');
    $header['status'] = $this->t('Status');
    $header['owner'] = $this->t('Depositor');
    return $header + parent::buildHeader();
  }

  /**
   * {@inheritdoc}
   */
  public function buildRow(EntityInterface $entity) {
    $row['title'] = $entity->toLink();
    $row['collection'] = $entity->get('flat_parent_title')->value ?? '';
    $row['status'] = $entity->getStatus();
    $row['owner'] = $entity->getOwner() ? $entity->getOwner()->getAccountName() : '';
    return $row + parent::buildRow($entity);
  }

}
