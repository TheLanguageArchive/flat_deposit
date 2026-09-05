<?php

/**
 * @file
 * Contains \Drupal\flat_nextcloud\Form\AdminForm.
 */

namespace Drupal\flat_nextcloud\Form;

use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\FormStateInterface;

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


        $form['admin_name'] = array(
            '#type' => 'textfield',
            '#title' => 'Nextcloud admin name',
            '#description' => t('Nextcloud admin user name'),
            '#default_value' => $config->get('admin_name'),
            '#required' => TRUE,
        );

        $form['admin_pass'] = array(
            '#type' => 'password',
            '#title' => 'Nextcloud admin password',
            '#description' => t('Nextcloud admin user password'),
            '#default_value' => $config->get('admin_pass'),
            '#required' => FALSE,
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

        $form['occ_ssh_command'] = array(
            '#type' => 'textfield',
            '#title' => t('SSH command for Nextcloud'),
            '#description' => t('The command up to and including the remote user and host. The default connects to the Nextcloud container supplied by the FLAT Docker stack.'),
            '#default_value' => $config->get('occ_ssh_command') ?: '/usr/bin/ssh -i /etc/flat/ssh/id_nextcloud -o BatchMode=yes -o StrictHostKeyChecking=no -o ConnectTimeout=10 www-data@nextcloud',
            '#required' => TRUE,
        );

        $form['occ_path'] = array(
            '#type' => 'textfield',
            '#title' => t('occ path inside Nextcloud'),
            '#description' => t('Path to the occ script in the Nextcloud container.'),
            '#default_value' => $config->get('occ_path') ?: '/var/www/html/occ',
            '#required' => TRUE,
        );

        $form['data_dir'] = array(
            '#type' => 'textfield',
            '#title' => 'Nextcloud data directory',
            '#description' => t('Directory where Nextcloud stores uploaded user data'),
            '#default_value' => $config->get('data_dir'),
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
    public function submitForm(array &$form, FormStateInterface $form_state)
    {

        // Keep the stored password if no new one has been entered.
        $admin_pass = $form_state->getValue('admin_pass');
        if ($admin_pass === NULL || $admin_pass === '') {
            $admin_pass = $this->config(static::SETTINGS)->get('admin_pass');
        }

        $this->config(static::SETTINGS)
            ->set('activated', $form_state->getValue('activated'))
            ->set('admin_name', $form_state->getValue('admin_name'))
            ->set('admin_pass', $admin_pass)
            ->set('schema', $form_state->getValue('schema'))
            ->set('host', $form_state->getValue('host'))
            ->set('data_dir', $form_state->getValue('data_dir'))
            ->set('occ_ssh_command', $form_state->getValue('occ_ssh_command'))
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
