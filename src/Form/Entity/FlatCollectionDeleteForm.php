<?php

namespace Drupal\flat_deposit\Form\Entity;

use Drupal\Core\Entity\ContentEntityDeleteForm;
use Drupal\Core\Form\FormStateInterface;

/**
 * Delete confirmation form for FLAT collection entities.
 *
 * A collection with active bundles cannot be deleted; port of the former
 * node-delete-confirm guard in flat_deposit_form_alter().
 */
class FlatCollectionDeleteForm extends ContentEntityDeleteForm {

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state) {
    $form = parent::buildForm($form, $form_state);

    $bundle_ids = $this->entityTypeManager->getStorage('flat_bundle')->getQuery()
      ->accessCheck(FALSE)
      ->condition('flat_parent', $this->entity->id())
      ->range(0, 1)
      ->execute();

    if (!empty($bundle_ids)) {
      $form['#title'] = $this->t('Cannot delete collection %title.', ['%title' => $this->entity->label()]);
      $this->messenger()->addError($this->t('This collection cannot be removed from your active collections because it has active bundles associated with it'));
      unset($form['actions']['submit']);
      unset($form['description']);
      if (isset($form['actions']['cancel'])) {
        $form['actions']['cancel']['#title'] = $this->t('Back to previous page');
      }
    }

    return $form;
  }

}
