<?php

/**
 * @file
 * Contains \Drupal\flat_nextcloud\Form\AdminForm.
 */

namespace Drupal\flat_nextcloud\Form;

use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\flat_nextcloud\OccCommand;

class AdminForm extends ConfigFormBase
{

    /**
     * Config settings.
     *
     * @var string
     */
    const SETTINGS = 'flat_nextcloud.settings';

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
        return 'flat_nextcloud_admin_form';
    }

    public function buildForm(array $form, FormStateInterface $form_state)
    {

        $config = $this->config(static::SETTINGS);

        $form = [];

        $form['overview'] = array(
            '#markup' => t('Configure the Nextcloud container used for user data upload. After files are moved, FLAT connects to this container over SSH to run occ and synchronize the Nextcloud database.'),
            '#prefix' => '<p>',
            '#suffix' => '</p>',
        );

        $form['activated'] = array(
            '#title' => t('Use Nextcloud'),
            '#description' => t('Use Nextcloud for data upload '),
            '#type' => 'checkbox',
            '#default_value' => $config->get('activated'),
            '#required' => FALSE
        );

        $form['schema'] = array(
            '#type' => 'textfield',
            '#title' => 'Host schema',
            '#description' => t('HTTP or HTTPS'),
            '#default_value' => $config->get('schema'),
            '#required' => TRUE,
        );

        $form['host'] = array(
            '#type' => 'textfield',
            '#title' => 'Host name',
            '#description' => t('IP address or hostname'),
            '#default_value' => $config->get('host'),
            '#required' => TRUE,
        );

        $form['occ_path'] = array(
            '#type' => 'textfield',
            '#title' => t('occ path inside Nextcloud'),
            '#description' => t('Absolute path to the occ file inside Nextcloud, for example /var/www/html/occ.'),
            '#default_value' => $config->get('occ_path') ?: '/var/www/html/occ',
            '#required' => TRUE,
        );

        // BUTTONS
        $form['buttons']['restore'] = [
            '#type' => 'submit',
            '#value' => t('Reset to defaults'),
            '#submit' => [
                '::setDefault'
            ],
            '#limit_validation_errors' => [],
        ];

        return parent::buildForm($form, $form_state);
    }


    /**
     * {@inheritdoc}
     */
    public function validateForm(array &$form, FormStateInterface $form_state)
    {
        parent::validateForm($form, $form_state);
        if (!OccCommand::isValidPath((string) $form_state->getValue('occ_path'))) {
            $form_state->setErrorByName('occ_path', t('Enter an absolute path to the occ file without traversal or control characters.'));
        }
    }

    public function submitForm(array &$form, FormStateInterface $form_state)
    {

        // FLAT reaches Nextcloud over SSH with its own key, so no Nextcloud
        // admin credentials are stored. Clear any left by earlier versions.
        $this->config(static::SETTINGS)
            ->set('activated', $form_state->getValue('activated'))
            ->clear('admin_name')
            ->clear('admin_pass')
            ->set('schema', $form_state->getValue('schema'))
            ->set('host', $form_state->getValue('host'))
            ->clear('data_dir')
            ->clear('occ_ssh_command')
            ->set('occ_path', $form_state->getValue('occ_path'))
            ->save();

        parent::submitForm($form, $form_state);
    }

    /**
     * {@inheritdoc}
     */
    public function setDefault()
    {

        $config_name = static::SETTINGS;

        //if ($form_state->getTriggeringElement()['#name'] == 'reset') {
        $config = \Drupal::configFactory()->getEditable($config_name);

         // Get the extension path.
        $module_handler = \Drupal::service('module_handler');
        $module_path = $module_handler->getModule('flat_nextcloud')->getPath();
        $config_install_path = $module_path . '/config/install/';

        // setup file storage
        $file_storage = new \Drupal\Core\Config\FileStorage($config_install_path);

        if ($file_storage->exists($config_name)) {
            // Get the default values
            $default_values = $file_storage->read($config_name);

            // Set the configuration to the default values and save.
            $config->setData($default_values)->save();

            \Drupal::messenger()->addMessage(t('Settings have been reset to defaults.'));
        }
    }
}
