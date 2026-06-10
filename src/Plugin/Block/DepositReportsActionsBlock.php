<?php

namespace Drupal\flat_deposit\Plugin\Block;

use Drupal\Core\Block\BlockBase;
use Drupal\flat_deposit\Form\ReportsActionsForm;

/**
 * Provides a 'Deposit Reports Actions' block.
 *
 * @Block(
 *   id = "flat_deposit_reports_actions",
 *   admin_label = @Translation("FLAT deposit reports actions"),
 *   category = @Translation("FLAT")
 * )
 */
class DepositReportsActionsBlock extends BlockBase {

  /**
   * {@inheritdoc}
   */
  public function build() {
    return \Drupal::formBuilder()->getForm(ReportsActionsForm::class);
  }

}
