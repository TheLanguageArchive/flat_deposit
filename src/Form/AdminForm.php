<?php

/**
 * @file
 * Contains \Drupal\flat_deposit\Form\AdminForm.
 */

namespace Drupal\flat_deposit\Form;

use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\FormStateInterface;

class AdminForm extends ConfigFormBase
{

  /** 
   * Config settings.
   *
   * @var string
   */
  const SETTINGS = 'flat_deposit.settings';

  /**  
   * {@inheritdoc}  
   */
  protected function getEditableConfigNames()
  {
    return [
      static::SETTINGS,
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId()
  {
    return 'flat_deposit_admin_form';
  }

  public function buildForm(array $form, FormStateInterface $form_state)
  {

    $config = $this->config(static::SETTINGS);

    $form = [];

    $form['overview'] = [
      '#markup' => t('Settings for the FLAT Deposit module'),
      '#prefix' => '<p>',
      '#suffix' => '</p>',
    ];

    // GENERAL
    $form['general'] = [
      '#type' => 'fieldset',
      '#title' => t('General settings'),
      '#collapsible' => TRUE,
      '#collapsed' => TRUE,
      '#tree' => TRUE,
    ];

    $general = $config->get('flat_deposit_general');

    $form['general']['namespace'] = [
      '#type' => 'textfield',
      '#title' => t('Fedora namespace'),
      '#description' => t('Fedora namespace to be used for ingests'),
      '#default_value' => $general['namespace'],
      '#required' => TRUE,
    ];

    $form['general']['external_uploads_enabled'] = [
      '#type' => 'checkbox',
      '#title' => t('Enable external uploads as a bundle data source'),
      '#description' => t('When disabled, External uploads are hidden from every user, including administrators.'),
      '#default_value' => $general['external_uploads_enabled'] ?? TRUE,
    ];

    // CMDI profiles
    $form['cmdi_profiles'] = [
      '#type' => 'fieldset',
      '#title' => t('CMDI profile settings'),
      '#collapsible' => TRUE,
      '#collapsed' => TRUE,
      '#tree' => TRUE,
    ];

    $profiles = $config->get('flat_deposit_cmdi_profiles');

    $form['cmdi_profiles']['collection_profile_ids'] = [
      '#type' => 'textfield',
      '#title' => t('Collection CMDI profile IDs'),
      '#description' => t('CMDI profiles that should be treated as collections'),
      '#default_value' => $profiles['collection_profile_ids'],
      '#required' => TRUE,
    ];

    $form['cmdi_profiles']['bundle_profile_ids'] = [
      '#type' => 'textfield',
      '#title' => t('Bundle CMDI profile IDs'),
      '#description' => t('CMDI profiles that should be treated as bundles'),
      '#default_value' => $profiles['bundle_profile_ids'],
      '#required' => TRUE,
    ];

    // INGEST SERVICE
    $form['ingest_service'] = [
      '#type' => 'fieldset',
      '#title' => t('Ingest service'),
      '#collapsible' => TRUE,
      '#collapsed' => TRUE,
      '#tree' => TRUE,
    ];

    $service = $config->get('flat_deposit_ingest_service');

    $form['ingest_service']['bag_exe'] = [
      '#type' => 'textfield',
      '#title' => t('Bagit executable'),
      '#description' => t('Specific path to bagit executable'),
      '#default_value' => $service['bag_exe'],
      '#required' => TRUE,
    ];

    $form['ingest_service']['log_errors'] = [
      '#type' => 'checkbox',
      '#title' => t('Log backend service errors'),
      '#description' => t('Should errors during backend ingest be written to disk?'),
      '#default_value' => $service['log_errors'],
      '#required' => FALSE,
    ];

    $form['ingest_service']['max_ingest_files'] = [
      '#type' => 'textfield',
      '#title' => t('Maximal number of files per bundle'),
      '#description' => t('Validation parameter for bundles before ingest'),
      '#default_value' => $service['max_ingest_files'],
      '#required' => TRUE,
    ];
    $form['ingest_service']['max_file_size'] = [
      '#type' => 'textfield',
      '#title' => t('Maximum size per ingested file (GB)'),
      '#description' => t('Validation parameter for bundles before ingest'),
      '#default_value' => $service['max_file_size'],
      '#required' => TRUE,
    ];

    $form['ingest_service']['allowed_extensions'] = [
      '#type' => 'textarea',
      '#title' => t('Allowed file extensions (comma separated list)'),
      '#description' => t('Validation parameter for bundles before ingest'),
      '#default_value' => $service['allowed_extensions'],
      '#required' => TRUE,
    ];

    // DOORKEEPER
    $form['doorkeeper'] = [
      '#type' => 'fieldset',
      '#title' => t('DoorKeeper configuration'),
      '#description' => t('Authentication is managed by the deployment and cannot be edited here.'),
      '#collapsible' => TRUE,
      '#collapsed' => TRUE,
      '#tree' => TRUE,
    ];

    $doorkeeper = $config->get('flat_deposit_doorkeeper');

    $form['doorkeeper']['url'] = [
      '#type' => 'textfield',
      '#title' => t('URL of the doorkeeper servlet'),
      '#default_value' => $doorkeeper['url'],
      '#required' => TRUE,
    ];

    $form['doorkeeper']['port'] = [
      '#type' => 'textfield',
      '#title' => t('Port used by DoorKeeper servlet'),
      '#default_value' => $doorkeeper['port'],
      '#required' => TRUE,
    ];

    return parent::buildForm($form, $form_state);
  }

  public function submitForm(array &$form, FormStateInterface $form_state)
  {
    $this->config(static::SETTINGS)

      ->set('flat_deposit_general', $form_state->getValue('general'))
      ->set('flat_deposit_cmdi_profiles', $form_state->getValue('cmdi_profiles'))
      ->set('flat_deposit_ingest_service', $form_state->getValue('ingest_service'))
      ->set('flat_deposit_doorkeeper', array_intersect_key(
        (array) $form_state->getValue('doorkeeper'),
        array_flip(['url', 'port']),
      ))
      ->save();

    parent::submitForm($form, $form_state);
  }
}
