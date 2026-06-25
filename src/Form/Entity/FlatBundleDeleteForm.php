<?php

namespace Drupal\flat_deposit\Form\Entity;

use Drupal\Core\Entity\ContentEntityDeleteForm;

/**
 * Delete confirmation form for FLAT bundle entities.
 *
 * Staging directory cleanup happens in FlatBundle::preDelete().
 */
class FlatBundleDeleteForm extends ContentEntityDeleteForm {

  /**
   * {@inheritdoc}
   */
  public function getDescription() {
    return $this->t('The bundle and its staged metadata will be removed. Data from an external location is moved back to its origin. This action cannot be undone.');
  }

}
