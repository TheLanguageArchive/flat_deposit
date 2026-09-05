<?php

namespace Drupal\flat_deposit\Form\Entity;

use Drupal\Core\Ajax\AjaxResponse;
use Drupal\Core\Entity\ContentEntityDeleteForm;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\flat_deposit\Ajax\OpenDashboardCommand;

/**
 * Delete confirmation form for FLAT bundle entities.
 *
 * Staging directory cleanup happens in FlatBundle::preDelete().
 */
class FlatBundleDeleteForm extends ContentEntityDeleteForm {

  /**
   * {@inheritdoc}
   */
  public function form(array $form, FormStateInterface $form_state): array {
    $form = parent::form($form, $form_state);
    if ($this->isPaneEmbedded()) {
      $form['#attributes']['class'][] = 'flat-deposit-pane-form';
      $form['#action'] = $this->entity->toUrl('delete-form', [
        'query' => ['embedded' => 1],
      ])->toString();
      // The AJAX submit returns OpenDashboardCommand, whose client handler
      // must remain available after the actions form is replaced.
      $form['#attached']['library'][] = 'flat_deposit/bundle_status_refresh';
    }
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  protected function actions(array $form, FormStateInterface $form_state): array {
    $actions = parent::actions($form, $form_state);
    if ($this->isPaneEmbedded() && isset($actions['submit'])) {
      $actions['submit']['#id'] = 'flat-bundle-delete-submit';
      $actions['submit']['#ajax'] = [
        'callback' => [$this, 'deleteAjax'],
        'wrapper' => 'flat-browser-bundle-pane',
        'progress' => ['type' => 'throbber'],
      ];
    }
    return $actions;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $form_state->set('flat_deposit_parent_id', (int) $this->entity->get('flat_parent')->target_id);
    parent::submitForm($form, $form_state);
    if ($this->isPaneEmbedded()) {
      $form_state->disableRedirect();
    }
  }

  /**
   * Opens the dashboard in the pane after deletion.
   */
  public function deleteAjax(array &$form, FormStateInterface $form_state) {
    if ($form_state->hasAnyErrors()) {
      return [
        '#type' => 'container',
        '#attributes' => [
          'id' => 'flat-browser-bundle-pane',
          'class' => ['flat-browser-bundle-pane'],
        ],
        'entity_form' => $form,
      ];
    }

    $response = new AjaxResponse();
    // The dashboard is loaded in a second AJAX request immediately after this
    // response. Remove the normal deferred message and carry the notice in
    // the command so it is available to that request without a session race.
    \Drupal::messenger()->deleteByType('status');
    $response->addCommand(new OpenDashboardCommand(
      (int) $form_state->get('flat_deposit_parent_id'),
      Url::fromRoute('flat_deposit.dashboard')->toString(),
      '',
      'deleted',
      $this->entity->label(),
    ));
    return $response;
  }

  /**
   * Whether this form is being rendered or submitted in flat_browser.
   */
  protected function isPaneEmbedded(): bool {
    $request = \Drupal::request();
    return (bool) $request->query->get('embedded')
      || (bool) $request->query->get('ajax_collection_browser')
      || $request->query->get('_wrapper_format') === 'drupal_ajax';
  }

  /**
   * {@inheritdoc}
   */
  public function getDescription() {
    return $this->t('The bundle and its staged metadata will be removed. Data from an external location is moved back to its origin. This action cannot be undone.');
  }

}
