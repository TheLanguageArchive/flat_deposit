<?php

/**
 * @file
 * Contains \Drupal\flat_deposit\Form\BlockFormController
 */

namespace Drupal\flat_deposit\Form;

use Drupal\Core\Ajax\AjaxResponse;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Render\Markup;
use Drupal\Core\Url;
use Drupal\flat_deposit\Ajax\OpenDashboardCommand;
use Drupal\flat_deposit\Helper\BundleActionHelper;

/**
 * Bundle Actions block form
 */
class BundleActionsBlockForm extends FormBase
{
    /** 
     * {@inheritdoc}
     */
    public function getFormId()
    {
        return 'bundle_actions_block_form';
    }

    /**
     * {@inheritdoc}
     * Bundle Actions block.
     */
    public function buildForm(array $form, FormStateInterface $form_state, $flat_bundle = NULL)
    {
        $embedded = $flat_bundle instanceof \Drupal\flat_deposit\Entity\FlatBundleInterface;
        $node = $flat_bundle instanceof \Drupal\flat_deposit\Entity\FlatBundleInterface
            ? $flat_bundle
            : \Drupal::routeMatch()->getParameter('flat_bundle');
        if ($node instanceof \Drupal\flat_deposit\Entity\FlatBundleInterface) {
            {
                $form['#flat_bundle'] = $node;

                $form['actions']['container'] = array(
                    '#type' => 'container',
                    '#attributes' => array('class' => array('container-inline')),
                );

                $form['actions']['enter_metadata'] = array(
                    '#type' => 'submit',
                    '#value' => t('Fill in metadata for bundle'),
                    '#description' => t('Enter metadata for this bundle (required)'),
                    //'#validate' => array('flat_bundle_action_form_enter_metadata_validate'),
                    '#access' => FALSE,
                );

                $form['actions']['edit_metadata'] = array(
                    '#type' => 'submit',
                    '#value' => t('Edit metadata for bundle'),
                    '#description' => t('Edit the metadata for this bundle'),
                    '#access' => TRUE,
                );

                if ($embedded) {
                    foreach (['enter_metadata', 'edit_metadata'] as $metadata_action) {
                        $form['actions'][$metadata_action]['#ajax'] = [
                            'callback' => [$this, 'openMetadataFormAjax'],
                            'wrapper' => 'flat-browser-bundle-pane',
                            'effect' => 'fade',
                        ];
                        $form['actions'][$metadata_action]['#executes_submit_callback'] = FALSE;
                        $form['actions'][$metadata_action]['#limit_validation_errors'] = [];
                    }
                }

                $form['actions']['markup_1'] = array(
                    '#markup' => '<br>'
                );

                $form['actions']['validate_bundle'] = array(
                    '#type' => 'submit',
                    '#value' => t('Validate bundle'),
                    '#validate' => [[$this, 'flat_bundle_action_form_validate_validate']],
                    '#description' => t('Validate the bundle. Valid bundles cannot be altered, unless they are re-opened again.'),
                    '#disabled' => TRUE,
                );

                $form['actions']['reopen_bundle'] = array(
                    '#type' => 'submit',
                    '#value' => t('Re-open bundle'),
                    //'#validate' => array('flat_bundle_action_form_reopen_validate'),
                    '#description' => t('Re-open the bundle to allow modifications of its metadata or included files'),
                    '#disabled' => TRUE,
                );

                $form['actions']['archive_bundle'] = array(
                    '#type' => 'submit',
                    '#value' => t('Archive bundle'),
                    '#description' => t('Submit the bundle to be stored in the archive.'),
                    '#disabled' => TRUE,
                );

                if ($embedded) {
                    foreach (['validate_bundle', 'archive_bundle'] as $processing_action) {
                        $form['actions'][$processing_action]['#ajax'] = [
                            'callback' => [$this, 'processingAjax'],
                            'wrapper' => 'flat-browser-bundle-pane',
                            'progress' => ['type' => 'throbber'],
                        ];
                    }
                }

                $form['actions']['edit_bundle'] = array(
                    '#type' => 'submit',
                    '#value' => t('Edit bundle properties'),
                    '#prefix' => '<br/>',
                );

                $form['actions']['delete_bundle'] = array(
                    '#type' => 'submit',
                    '#value' => t('Delete bundle'),
                    '#suffix' => '<br/>',
                );

                if ($embedded) {
                    $form['actions']['edit_bundle']['#ajax'] = [
                        'callback' => [$this, 'openBundleEditFormAjax'],
                        'wrapper' => 'flat-browser-bundle-pane',
                        'effect' => 'fade',
                    ];
                    $form['actions']['edit_bundle']['#executes_submit_callback'] = FALSE;
                    $form['actions']['edit_bundle']['#limit_validation_errors'] = [];

                    $form['actions']['delete_bundle']['#ajax'] = [
                        'callback' => [$this, 'openBundleDeleteFormAjax'],
                        'wrapper' => 'flat-browser-bundle-pane',
                        'effect' => 'fade',
                    ];
                    $form['actions']['delete_bundle']['#executes_submit_callback'] = FALSE;
                    $form['actions']['delete_bundle']['#limit_validation_errors'] = [];

                    $form['actions']['reopen_bundle']['#ajax'] = [
                        'callback' => [$this, 'refreshBundlePaneAjax'],
                        'wrapper' => 'flat-browser-bundle-pane',
                        'effect' => 'fade',
                    ];
                }

                $form['actions']['note'] = array(
                    '#prefix' => '<div id="form-actions-note">',
                    '#markup' => t('Note: Deleting a bundle will only delete it from your active bundles. In case you are modifying an existing bundle in the archive, clicking "Delete bundle" will leave the original in the archive untouched.'),
                    '#suffix' => '</div><div><br/></div>',
                );

                $nid = $node->id();

                $form['values']['node'] = array(
                    '#type' => 'value',
                    '#value' => $node
                );

                $form['values']['origin_url'] = array(
                    '#type' => 'value',
                    '#value' => 'flat-bundle/' . $nid
                );

                return $form;
            }
        }
    }

    /**
     * Replaces the embedded bundle pane with its enter/edit metadata form.
     */
    public function openMetadataFormAjax(array &$form, FormStateInterface $form_state)
    {
        $bundle = $form['#flat_bundle'] ?? NULL;
        if (!$bundle instanceof \Drupal\flat_deposit\Entity\FlatBundleInterface) {
            return $form;
        }

        $trigger = $form_state->getTriggeringElement();
        $is_edit = (string) ($trigger['#value'] ?? '') === 'Edit metadata for bundle';
        $form_class = $is_edit
            ? 'Drupal\\flat_deposit\\Form\\BundleEditCmdiForm'
            : 'Drupal\\flat_deposit\\Form\\BundleEnterCmdiForm';
        $metadata_form = \Drupal::formBuilder()->getForm($form_class, $bundle);
        $metadata_form['#action'] = \Drupal\Core\Url::fromRoute(
            $is_edit ? 'flat_deposit.edit_metadata' : 'flat_deposit.enter_metadata',
            ['flat_bundle' => $bundle->id()]
        )->toString();

        return [
            '#type' => 'container',
            '#attributes' => ['id' => 'flat-browser-bundle-pane'],
            'metadata_form' => $metadata_form,
        ];
    }

    /**
     * Replaces the embedded bundle pane with the bundle properties form.
     */
    public function openBundleEditFormAjax(array &$form, FormStateInterface $form_state)
    {
        return $this->openBundleEntityForm($form, 'edit');
    }

    /**
     * Replaces the embedded bundle pane with the bundle delete form.
     */
    public function openBundleDeleteFormAjax(array &$form, FormStateInterface $form_state)
    {
        return $this->openBundleEntityForm($form, 'delete');
    }

    /**
     * Builds an entity operation form inside the existing browser pane.
     */
    protected function openBundleEntityForm(array $form, string $operation): array
    {
        $bundle = $form['#flat_bundle'] ?? NULL;
        if (!$bundle instanceof \Drupal\flat_deposit\Entity\FlatBundleInterface) {
            return $form;
        }

        $entity_form = \Drupal::service('entity.form_builder')->getForm($bundle, $operation);
        $entity_form['#action'] = $bundle->toUrl($operation . '-form', [
            'query' => ['embedded' => 1],
        ])->toString();

        return [
            '#type' => 'container',
            '#attributes' => [
                'id' => 'flat-browser-bundle-pane',
                'class' => ['flat-browser-bundle-pane'],
            ],
            'entity_form' => $entity_form,
        ];
    }

    /**
     * Refreshes the bundle controls after a pane-local action.
     */
    public function refreshBundlePaneAjax(array &$form, FormStateInterface $form_state)
    {
        $bundle = $form['#flat_bundle'] ?? NULL;
        return $bundle instanceof \Drupal\flat_deposit\Entity\FlatBundleInterface
            ? BundleMetadataAjaxHelper::buildBundlePane($bundle, $form)
            : $form;
    }

    /**
     * Opens My bundles after validation or archiving has been queued.
     */
    public function processingAjax(array &$form, FormStateInterface $form_state)
    {
        $bundle = $form['#flat_bundle'] ?? NULL;
        if (!$bundle instanceof \Drupal\flat_deposit\Entity\FlatBundleInterface) {
            return $form;
        }

        if ($form_state->hasAnyErrors() || !$form_state->get('flat_deposit_processing_queued')) {
            return BundleMetadataAjaxHelper::buildBundlePane($bundle, $form);
        }

        $form_state->disableRedirect();
        $response = new AjaxResponse();
        $response->addCommand(new OpenDashboardCommand(
            (int) $bundle->get('flat_parent')->target_id,
            Url::fromRoute('flat_deposit.dashboard')->toString(),
        ));
        return $response;
    }

    /**
     * {@inheritdoc}
     */
    public function validateForm(array &$form, FormStateInterface $form_state)
    {
    }

    public function flat_bundle_action_form_validate_validate(array &$form, FormStateInterface &$form_state)
    {

        $node = \Drupal::routeMatch()->getParameter('flat_bundle');
        $nid = $node->id();
        $path = $node->get('flat_location')->value;
        $parent_is_known = BundleActionHelper::parent_is_known($nid);
        $has_cmdi = BundleActionHelper::has_cmdi($nid);
        $valid_xml = BundleActionHelper::is_valid_xml($nid, $has_cmdi);
        $file_exists = BundleActionHelper::bundle_file_exists($nid);
        $user_has_permissions = BundleActionHelper::user_has_permissions($nid);
        $max_files_exceeded = BundleActionHelper::bundle_max_files_exceeded($nid);
        $max_file_size_exceeded = BundleActionHelper::bundle_max_file_size_exceeded($nid);
        $invalid_file_names = BundleActionHelper::bundle_invalid_file_names($nid);
        $invalid_file_extensions = BundleActionHelper::bundle_invalid_file_extensions($nid);
        $has_new_or_deleted_files = (BundleActionHelper::bundle_new_files($nid) or BundleActionHelper::bundle_deleted_files($nid));
        $has_subfolders = BundleActionHelper::bundle_has_subfolders($nid);

        $max_number_files = \Drupal::config('flat_deposit.settings')->get('flat_deposit_ingest_service')['max_ingest_files'];
        $max_size = \Drupal::config('flat_deposit.settings')->get('flat_deposit_ingest_service')['max_file_size'];

        // validate that a collection has been selected
        if ($parent_is_known === false) {
            $form_state->setErrorByName('error', "The bundle has not been assigned to a collection");
            return $form;
        }

        // In case no cmdi file exists
        if ($has_cmdi === false) {
            $form_state->setErrorByName('error', "No metadata file has been specified");
            return $form;
        }

        // Quick and dirty Check cmdi valid xml
        if ($valid_xml === false) {
            $form_state->setErrorByName('validate_bundle', t("The CMDI metadata file is not a valid xml file"));
            return $form;
        }

        /* In case of wrong naming
        if ($good_name === false){
            $form_state->setErrorByName('validate_bundle', t("Metadata file has wrong file name (record.cmdi expected)"));
            return $form;
        }
        */

        // Check existence external location
        if ($file_exists === false) {

            $form_state->setErrorByName('validate_bundle', t('The selected folder no longer exist (:path) ', array(':path' => $path)));
            return $form;
        }

        // Check user permissions
        if ($user_has_permissions === false) {
            $form_state->setErrorByName('validate_bundle', t('You do not have the permission to perform this action. Please contact the archive manager.'));
            return $form;
        }

        // for imported (uploaded) CMDI file, check that the resourceproxy resourcerefs match with the provided files
        $md_type = isset($node->flat_cmdi_option) ? $node->flat_cmdi_option->value : NULL;
        $flat_type = isset($node->flat_type) ? $node->flat_type->value : NULL;
        if ($flat_type == 'update') {
            $md_type = 'existing';
        }
        if ($md_type == 'import') {
            $has_flat_uri = BundleActionHelper::has_flat_uri($nid);
            if (!$has_flat_uri) {
                $files_mismatch = BundleActionHelper::bundle_files_mismatch($nid);
            } else {
                $files_mismatch = FALSE;
            }
        }

        $errors = [];

        if (!$has_new_or_deleted_files) {
            $errors[] = t('No new files added and/or no exising files selected for removal.');
        }

        if ($max_files_exceeded) {
            $errors[] = t('The bundle contains too many files, the maximum is @limit.', array('@limit' => $max_number_files));
        }

        if ($max_file_size_exceeded) {
            $max_file_size_exceeded_list = implode(", ", $max_file_size_exceeded);
            $errors[] = t('The selected folder contains files that are larger than the maximum allowed file size of @max_size GB: @max_file_size_exceeded_list.', ['@max_size' => $max_size, '@max_file_size_exceeded_list' => $max_file_size_exceeded_list]);
        }

        if ($invalid_file_names) {
            $invalid_filenames_list = implode(", ", $invalid_file_names);
            $errors[] = t('The selected folder contains files that have disallowed characters in their name: @invalid_filenames_list.', ['@invalid_filenames_list' => $invalid_filenames_list]);
        }

        if ($invalid_file_extensions) {
            $invalid_file_extensions_list = implode(", ", $invalid_file_extensions);
            $errors[] = t('The selected folder contains files that have a disallowed file extension: @invalid_file_extensions_list. See the deposit manual for allowed file types and extensions.', ['@invalid_file_extensions_list' => $invalid_file_extensions_list]);
        }

        if (isset($has_flat_uri) && $has_flat_uri) {
            $errors[] = t('Your uploaded CMDI file contains references to files that are already in the archive. To use this CMDI file for a different set of files, use the "upload CMDI file as template" option, see deposit manual.');
        }

        if (isset($files_mismatch) && $files_mismatch) {
            $files_mismatch_list = implode(", ", $files_mismatch);
            $errors[] = t('There is a mismatch between the files listed in your uploaded CMDI file and the files you provided in the selected folder. Missing file(s): !files_mismatch_list. In case you wish to use this CMDI file for a different set of files, use the "upload CMDI file as template" option, see deposit manual.', ['!files_mismatch_list' => $files_mismatch_list]);
        }

        if ($has_subfolders) {
            $errors[] = t('The selected folder contains subfolders.');
        }

        if (!empty($errors)) {
            if (count($errors) > 1) {
                $errors = [
                    '#theme' => 'item_list',
                    '#type' => 'ul',
                    '#attributes' => ['class' => 'mylist'],
                    '#items' => $errors,
                ];
            } else {
                $errors = $errors[0];
            }
            $form_state->setErrorByName('validate_bundle', $errors);
            return $form;
        }
    }

    /**
     * {@inheritdoc}
     *
     */
    public function submitForm(array &$form, FormStateInterface $form_state)
    {
        $node = \Drupal::routeMatch()->getParameter('flat_bundle');
        if ($node instanceof \Drupal\flat_deposit\Entity\FlatBundleInterface) {
            $nid = $node->id();
        }

        $action_element = $form_state->getTriggeringElement();
        $action = $action_element['#value'];

        switch ($action) {
            case 'Fill in metadata for bundle':
                $form_state->setRedirect('flat_deposit.enter_metadata', ['flat_bundle' => $nid]);
                break;

            case 'Edit metadata for bundle':
                $form_state->setRedirect('flat_deposit.edit_metadata', ['flat_bundle' => $nid]);
                break;


            case 'Validate bundle':
            case 'Archive bundle':

                if (!BundleActionHelper::send_request($nid, $action)) {
                    $form_state->setRebuild();
                    break;
                }

                $form_state->set('flat_deposit_processing_queued', TRUE);
                $operation = (string) $action === 'Validate bundle' ? 'validation' : 'archiving';
                $form_state->setRedirect('flat_deposit.dashboard');
                \Drupal::messenger()->addMessage("Bundle $operation has been queued.");
                break;


            case 'Edit bundle properties':
                $form_state->setRedirect('entity.flat_bundle.edit_form', ['flat_bundle' => $nid]);
                break;


            case 'Delete bundle':
                $form_state->setRedirect('entity.flat_bundle.delete_form', ['flat_bundle' => $nid]);
                break;

            case 'Re-open bundle':
                $node->set('flat_bundle_status', 'open');
                $node->save();
                \Drupal::messenger()->addMessage('Bundle is open and can be modified again');

                break;
        }
    }
}
