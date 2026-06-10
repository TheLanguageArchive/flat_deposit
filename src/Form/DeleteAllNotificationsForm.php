<?php

namespace Drupal\flat_deposit\Form;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\ConfirmFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Url;
use Drupal\user\UserInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Provides a confirmation form for deleting all user notifications (reports).
 *
 * Notifications are stored as nodes of type 'blog' owned by the user.
 */
class DeleteAllNotificationsForm extends ConfirmFormBase {

  /**
   * The user whose notifications are being deleted.
   *
   * @var \Drupal\user\UserInterface
   */
  protected $user;

  /**
   * The entity type manager.
   *
   * @var \Drupal\Core\Entity\EntityTypeManagerInterface
   */
  protected $entityTypeManager;

  public function __construct(EntityTypeManagerInterface $entity_type_manager) {
    $this->entityTypeManager = $entity_type_manager;
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    return new static(
      $container->get('entity_type.manager')
    );
  }

  /**
   * Access callback for the route.
   *
   * Users may delete their own notifications; deposit administrators may
   * delete anyone's.
   */
  public static function access(AccountInterface $account, UserInterface $user) {
    return AccessResult::allowedIf(
      $account->hasPermission('admin deposit module')
      || ($account->hasPermission('use deposit module') && $account->id() == $user->id())
    )->cachePerPermissions()->cachePerUser();
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId() {
    return 'flat_deposit_delete_all_notifications_form';
  }

  /**
   * {@inheritdoc}
   */
  public function getQuestion() {
    return $this->t('Are you sure you want to delete all reports?');
  }

  /**
   * {@inheritdoc}
   */
  public function getCancelUrl() {
    $uid = $this->user ? $this->user->id() : $this->currentUser()->id();
    return Url::fromUri('internal:/dashboard/' . $uid . '/notifications');
  }

  /**
   * {@inheritdoc}
   */
  public function getDescription() {
    return $this->t('This action cannot be undone.');
  }

  /**
   * {@inheritdoc}
   */
  public function getConfirmText() {
    return $this->t('Delete');
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state, ?UserInterface $user = NULL) {
    $this->user = $user;
    return parent::buildForm($form, $form_state);
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state) {
    $storage = $this->entityTypeManager->getStorage('node');
    $nids = $storage->getQuery()
      ->condition('type', 'blog')
      ->condition('uid', $this->user->id())
      ->accessCheck(FALSE)
      ->execute();

    foreach (array_chunk($nids, 50) as $chunk) {
      $storage->delete($storage->loadMultiple($chunk));
    }

    $this->messenger()->addStatus($this->t('Deleted @count notifications for %user.', [
      '@count' => count($nids),
      '%user' => $this->user->getAccountName(),
    ]));

    $form_state->setRedirectUrl($this->getCancelUrl());
  }

}
