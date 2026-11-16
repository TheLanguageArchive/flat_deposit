<?php

/**
 * @file
 * Contains \Drupal\flat_deposit\Form\CollectionUpdateForm.
 */

namespace Drupal\flat_deposit\Form;

use Drupal\Core\Ajax\AjaxResponse;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Ajax\RedirectCommand;
use Drupal\Core\Url;
use Drupal\flat_deposit\Ajax\RefreshHierarchyCommand;
use Drupal\flat_deposit\Cmdi\Creator\CmdiCreator;
use Drupal\flat_deposit\Cmdi\Creator\CmdiCreatorException;
use Drupal\flat_deposit\Helper\FlatUtils;
use Drupal\flat_deposit\Helper\StagingPath;
use Drupal\flat_deposit\Helper\UnsafeStagingPathException;
use Drupal\flat_deposit\Ingest\PendingIngest;
use Drupal\flat_deposit\Ingest\PendingIngestConflictException;

use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;

class CollectionUpdateForm extends FormBase
{
    /**
     * Constructs the collection metadata update form.
     */
    public function __construct(protected CmdiCreator $cmdiCreator)
    {
    }

    /**
     * {@inheritdoc}
     */
    public static function create(ContainerInterface $container): static
    {
        return new static($container->get('flat_deposit.cmdi_creator'));
    }

    /**
     * {@inheritdoc}
     */
    public function getFormId()
    {
        return 'flat_collection_update_form';
    }

    public function buildForm(array $form, FormStateInterface $form_state, $fedoraObject = NULL)
    {
        $form['#attached']['library'][] = 'flat_deposit/bundle_status_refresh';


        // @FIXME
        // drupal_set_title() has been removed. There are now a few ways to set the title
        // dynamically, depending on the situation.
        //
        //
        // @see https://www.drupal.org/node/2067859
        // drupal_set_title(t('Update Collection Metadata'));

        \Drupal::moduleHandler()->loadInclude('flat_deposit', 'inc', '/Helpers/CMDI/class.CmdiHandler');

        //$ds = islandora_datastream_load("CMD", $fedora_object->id);

        $collectionNode = \Drupal::routeMatch()->getParameter('node');
        $nid = $collectionNode->id();
        $submitUrl = Url::fromRoute('flat_deposit.update_collection_submit', ['node' => $nid]);
        $ajaxSubmitUrl = Url::fromRoute('flat_deposit.update_collection_submit', ['node' => $nid]);
        $form['#action'] = $submitUrl->toString();

        $cmdi_xml = FlatUtils::getCmdiFile($nid);

        if (!$cmdi_xml) {
            \Drupal::messenger()->addMessage(t('No CMDI file found for this collection'), 'error');
            return $form;
        }

        $inheritedData = \CmdiHandler::simplexml_load_cmdi_string($cmdi_xml);

        if ($inheritedData) {
            $profile = $inheritedData->getNameById();
        } else {
            $profile = null;
        }

        $form['#prefix'] = "<div id='flat_cmdi_form_wrapper'>";
        $form['#suffix'] = "</div>";

        $user = \Drupal::currentUser();

        $form['owner'] = array(
            '#title' => t('Owner of the collection'),
            '#type' => 'textfield',
            '#required' => true,
            '#default_value' => $collectionNode instanceof \Drupal\node\NodeInterface && $collectionNode->getOwner()
                ? $collectionNode->getOwner()->getAccountName()
                : $user->getAccountName(),
            '#access' => false,
        );

        $form['select_profile_name'] = array(
            '#type' => 'hidden',
            '#value' => $profile,
        );

        $form['select_policy'] = array(
            '#title' => t('Which access policy do you want to apply?'),
            '#type' => 'select',
            '#description' => t('Select which access policy should be applied as the default for bundles within this collection. "Public" materials can be accessed by anyone without having to log in. "Authenticated Users" means any user with a valid account for the archive. "Academic Users" are users that logs in with an academic account or whose academic status has been verified. "Private" means that the materials are only accessible to the depositor. Access policies can be refined later.'),
            '#required' => true,
            '#options' => array('public' => t('public'), 'authenticated' => t('authenticated users'), 'academic' => t('academic users'), 'private' => t('private')),
            '#empty_option' => t('-- Select a policy --'),
            '#access' => false,
        );

        $form['visibility'] = array(
            '#title' => t('Visibility'),
            '#type' => 'select',
            '#description' => t('Hidden collections are not visible to anyone but the depositor and the archive managers. This is to be used only in rare cases in which the name or other metadata fields reveal too much information about work in progresss. The visibility will be applied to this collection and will be the default value for any sub-collections or bundles within this collection. Only materials with a private access policy can be hidden.'),
            '#required' => true,
            '#options' => array(
                'show' => 'visible',
                'hide' => 'hidden',
            ),
            '#default_value' => 'visible',
            '#states' => array(
                'visible' => array(
                    ':input[name="select_policy"]' => array('value' => 'private'),
                ),
            ),
            '#access' => false,
        );

        $form['template_container'] = array(
            '#type' => 'container',
            '#tree' => true,
            '#attributes' => array(
                'id' => array('template-form'),
            ),
        );

        // @TODO get actual fedora ID once we have this
        $fid = 'lat:123456789';

        // attach hidden data
        $form['data'] = array(
            '#type' => 'value',
            '#value' => array(
                'fid' => $fid,
            ),
        );

        if ($inheritedData) {
            $form['data']['#value']['handle'] = (string) $inheritedData->Header->MdSelfLink;
        }

        $form['Submit'] = array(
            '#type' => 'submit',
            '#name' => 'submit',
            '#value' => t('Submit'),
            '#ajax' => array(
                'callback' => [$this, 'submitAjaxHandler'],
                'url' => $ajaxSubmitUrl,
                'options' => ['query' => ['ajax_form' => 1]],
                'wrapper' => 'flat_cmdi_form_wrapper',
                'effect' => 'fade',
            ),
        );
        $cancel_url = $collectionNode instanceof \Drupal\node\NodeInterface
            ? FlatUtils::repositoryUrl($collectionNode)->toString()
            : Url::fromRoute('flat_deposit.dashboard')->toString();
        $form['Submit']['#weight'] = 1000;
        $form['Submit']['#prefix'] = \Drupal\Core\Render\Markup::create('<div class="flat-deposit-actions-panel"><a href="' . htmlspecialchars($cancel_url, ENT_QUOTES, 'UTF-8') . '" class="flat-deposit-cancel-link">' . t('Cancel') . '</a>');
        $form['Submit']['#suffix'] = '</div>';

        //********************************************************************
        // Generate profile specific form render array and attach to container
        //********************************************************************
        include_once DRUPAL_ROOT . '/' . \Drupal::service('extension.path.resolver')->getPath('module', 'flat_deposit') . '/Helpers/CMDI/FormBuilder/class.FormBuilder.inc';
        //module_load_include('inc', 'flat_deposit', 'Helpers/CMDI/FormBuilder/class.CmdiTemplateManager');
        include_once DRUPAL_ROOT . '/' . \Drupal::service('extension.path.resolver')->getPath('module', 'flat_deposit') . '/Helpers/CMDI/CmdiPreset/class.CmdiPresetManager.inc';

        // load template if selected
        \CmdiPresetManager::load($form_state);

        // adding modal component to form
        $form['flat_modal'] = \CmdiPresetManager::modal();

        // adding save cmdi template feature
        $saved = \CmdiPresetManager::save($form_state);

        $availableFormTemplates = \FormBuilder::getAvailableTemplates('flat_collection');

        if (array_key_exists($profile, $availableFormTemplates)) {
            // Load form builder app. Pass the collection node so its title
            // prefills the title field (this is the entity being edited).
            $formBuilder = new \FormBuilder($collectionNode);

            // count button presses per field
            $formBuilder->aggregatePressedButtons($form_state);

            // get the node in nested array from which we can start iterating all button presses per field
            if ($form_state->has(['pressedButtons', 'template_container', 'elements'])) {
                $pressedButtonsRoot = $form_state->get(['pressedButtons', 'template_container', 'elements']);
            } else {
                $pressedButtonsRoot = NULL;
            }

            // Generate the form elements
            $formBuilder->setForm($profile, $inheritedData, $pressedButtonsRoot, $inheritAll = true);

            // Attach form elements to base form
            $elements = $formBuilder->getForm();
            \CmdiPresetManager::applyLoadedPreset($elements, $form_state);
            $form['template_container']['elements'] = $elements;
            CmdiFormAjax::pinUrls($form['template_container']['elements'],
                Url::fromRoute('flat_deposit.update_collection', ['node' => $nid]),
                ['query' => ['ajax_form' => 1]]);

            // check if everything worked as expected
            if (!is_array($form['template_container']['elements'])) {
                \Drupal::messenger()->addWarning('Unable to generate cmdi form based on profile');
            }
        } else {
            \Drupal::messenger()->addMessage('Online editing of the metadata of this collection is not supported');
            $form['Submit']['#disabled'] = true;
        }

        return $form;
    }

    public function submitAjaxHandler(array &$form, FormStateInterface $form_state, Request $request)
    {
        \Drupal::moduleHandler()->loadInclude('flat_deposit', 'inc', 'Helpers/CMDI/CmdiPreset/class.CmdiValueSyncer');
        \CmdiValueSyncer::sync($form, $form_state);

        // The AJAX callback response takes precedence over submitForm()'s
        // return value, so send the browser refresh command from here.
        if ($form_state->get('flat_deposit_ingest_succeeded') === TRUE && !$form_state->hasAnyErrors()) {
            $node = \Drupal::routeMatch()->getParameter('node');
            $response = new AjaxResponse();
            if ($node) {
                \Drupal\flat_deposit\Ingest\MetadataReady::queue($node->id(), (string) $form_state->getValue(['data', 'label']));
                $response->addCommand(new RedirectCommand(Url::fromRoute(
                    'flat_browser.repository',
                    ['node' => (string) $node->get('field_fid')->value],
                    ['query' => [
                        'flat_deposit_poll_node' => $node->id(),
                        'flat_deposit_poll_parent' => FlatUtils::getParentNid($node->id()) ?: 'root',
                        'flat_deposit_poll_label' => (string) $form_state->getValue(['data', 'label']),
                    ]],
                )->toString()));
            }
            return $response;
        }

        return $form;
    }

    public function validateForm(array &$form, FormStateInterface $form_state)
    {
        // Only run the full validation and ingest when the Submit button was
        // pressed, not for the AJAX add/remove buttons of the template form.
        $triggeringElement = $form_state->getTriggeringElement();
        $isSubmitButton = isset($triggeringElement['#name']) && $triggeringElement['#name'] === 'submit';
        if (!$isSubmitButton) {
            return $form;
        }
        $form_state->set('flat_deposit_ingest_succeeded', FALSE);

        // stop validation if errors have previously occurred
        if ($form_state->getErrors()) {
            return $form;
        }

        // Validate that selected profile is not empty
        if ($form_state->getValue('select_profile_name') === '-- Select --') {
            $form_state->setErrorByName('select_profile_name', 'Please choose correct option');
            return $form;
        }

        // Validate if owner exists.
        $owner = $form_state->getValue('owner');
        if (!$owner && $collectionNode instanceof \Drupal\node\NodeInterface && $collectionNode->getOwner()) {
            $owner = $collectionNode->getOwner()->getAccountName();
        }
        if (!\Drupal::entityTypeManager()->getStorage('user')->loadByProperties(['name' => $owner])) {
            $form_state->setErrorByName('owner', t('Specified owner is unknown'));
            return $form;
        };

        // preparation
        \Drupal::moduleHandler()->loadInclude('flat_deposit', 'inc', 'Helpers/CMDI/class.CmdiHandler');

        $fid = $form_state->getValue(['data', 'fid']);
        $namespace = explode(':', $fid)[0];
        // Resolve the parent via Drupal's field_member_of relation (mirror of
        // the CMDI IsPartOf/isMemberOfCollection Fedora predicate).
        $nid = \Drupal::routeMatch()->getParameter('node')->id();
        $parentNid = FlatUtils::getParentNid($nid);
        $fidParent = FlatUtils::getParentFid($nid);

        //*******************//
        // Title Validations //
        //*******************//
        $new_title = $form_state->getValue(['template_container', 'elements', 'title_field', 0]);

        // 1. Title uniqueness validation among siblings under the same parent
        // (islandora_object nodes with field_member_of pointing to $parentNid).
        // Only run when the title has actually changed.

        $old_title = $form['template_container']['elements']['title_field'][0]['#default_value'];

        if ($old_title !== $new_title) {
            // Bundles below the collection use its name as a staging
            // directory name (see StagingPath).
            if (!StagingPath::isSafeSegment((string) $new_title)) {
                $form_state->setErrorByName('title', t('Collection names may not contain "/", "\\" or control characters, and may not be "." or "..".'));
                return $form;
            }
            if ($parentNid === false) {
                // Top-level collection has no siblings to compare against, so
                // the uniqueness check does not apply.
                $values = [];
            } else {
                $values = FlatUtils::getChildrenTitles($parentNid);
            }

            if (in_array(strtoupper($new_title), array_unique(array_map('strtoupper', $values)))) {
                $form_state->setErrorByName('title', t('Another collection or bundle with same name exists at this location. Please use a different name'));
                return $form;
            }
        }

        // 2. Validate that output directory for new cmdi exists or can be created
        try {
            $export_dir = StagingPath::userMetadataArea((string) $owner, '.collection') . '/';
        }
        catch (UnsafeStagingPathException $exception) {
            $form_state->setErrorByName('owner', t('Specified owner is unknown'));
            return $form;
        }
        if (!file_exists($export_dir)) {
            \Drupal::service("file_system")->mkdir($export_dir, null, true);
        }

        if (!file_exists($export_dir)) {
            $form_state->setErrorByName('error', t('Cannot create directory to temporarily store cmdi files'));
            return $form;
        }

        //*******************//
        // Generate Cmdi file//
        //*******************//

        $profile = $form_state->getValue('select_profile_name');
        $cmdiFile = $export_dir . '/' . $profile . '_' . uniqid() . '.cmdi';
        $form_state->setValue('cmdiFile', $cmdiFile);

        \Drupal::moduleHandler()->loadInclude('flat_deposit', 'inc', 'Helpers/CMDI/CmdiPreset/class.CmdiValueExtractor');

        $templateName = $profile;
        $form_data = \CmdiValueExtractor::extract($form_state);

        try {
            $this->cmdiCreator->setCmdi($templateName, $form_data, $owner);
            $generatedCmdi = $this->cmdiCreator->getCmdi();
        } catch (CmdiCreatorException $e) {
            $form_state->setErrorByName('error', $e->getMessage());
            return $form;
        }

        // Load the original CMDI of this collection from its media file (the
        // former CMD datastream), so that the MdSelfLink and the Resources
        // section are preserved in the updated metadata.
        $nid = \Drupal::routeMatch()->getParameter('node')->id();
        $cmdi_xml = FlatUtils::getCmdiFile($nid);
        $originalCmdi = $cmdi_xml ? \CmdiHandler::simplexml_load_cmdi_string($cmdi_xml) : null;
        if (!$originalCmdi) {
            $form_state->setErrorByName('error', t('Unable to load the existing CMDI metadata of this collection'));
            return $form;
        }
        // add resource Section to updated components
        $newlyGeneratedCmdi = \CmdiHandler::simplexml_load_cmdi_string($generatedCmdi->asXML());
        $newlyGeneratedCmdi->addResourceSectionToComponents($originalCmdi);

        // merge original cmdi and and edited components section
        $path = '//cmd:Components';

        $targetComponentNode = $originalCmdi->xpath($path)[0];
        $sourceNode = $newlyGeneratedCmdi->xpath($path)[0];

        unset($targetComponentNode->children('cmd', true)->{$profile});

        $domTarget = dom_import_simplexml($targetComponentNode);

        $domSource = dom_import_simplexml($sourceNode->children('cmd', true)->{$profile});

        $domSource = $domTarget->ownerDocument->importNode($domSource, true);

        $domTarget->appendChild($domSource);

        //save result

        $exported = $originalCmdi->asXML($cmdiFile);

        if (!$exported) {
            $form_state->setErrorByName('error', 'Unable to save cmdi file');
            return $form;
        }

        //********************************//
        // Do ingest using the Doorkeeper //
        //********************************//
        $sipType = 'Collection';
        $test = false;

        \Drupal::moduleHandler()->loadInclude('flat_deposit', 'php', 'Helpers/IngestService/IngestClient');

        $options = [];
        $options['content_type'] = 'flat_collection';
        // Update only metadata content; omitting policy and visibility keeps
        // the collection's existing access settings unchanged.

        // Any failure in the deposit flow throws an IngestServiceException;
        // surface it as a form error so the update is reported as failed rather
        // than silently succeeding.
        // The request waits a bounded time; a slow update is reconciled in
        // the background and blocks a duplicate resubmission meanwhile.
        try {
            $ingest_client = new \IngestClient($sipType, $owner, $cmdiFile, $fidParent, $test, $namespace);
            $result = PendingIngest::run($ingest_client, $options, PendingIngest::updateScope('collection', $nid), [
                'uid' => (int) \Drupal::currentUser()->id(),
                'label' => (string) $new_title,
                'action' => 'Collection metadata update',
            ]);
            $fid = $result['fid'];
        } catch (PendingIngestConflictException $exception) {
            $form_state->setErrorByName('error', t('The collection could not be updated: @message', ['@message' => $exception->getMessage()]));
            return $form;
        } catch (\IngestServiceException $exception) {
            $form_state->setErrorByName('error', t('The collection could not be updated: @message', ['@message' => $exception->getMessage()]));
            return $form;
        }
        catch (\Throwable $exception) {
            \Drupal::logger('flat_deposit')->error('Unexpected DoorKeeper collection update failure for node @node: @message', [
                '@node' => $nid,
                '@message' => $exception->getMessage(),
            ]);
            $form_state->setErrorByName('error', t('The collection could not be updated because the archive service returned an unexpected error.'));
            return $form;
        }

        if (!empty($result['pending'])) {
            $form_state->set('flat_deposit_ingest_pending', TRUE);
            return $form;
        }

        if (trim((string) $fid) === '') {
            $form_state->setErrorByName('error', t('The collection could not be updated because the archive service returned no object identifier.'));
            return $form;
        }

        $form_state->setValue(['data', 'fid'], (string) $fid);
        $form_state->setValue(['data', 'label'], $new_title);
        $form_state->setValue(['data', 'owner'], $owner);
        $form_state->set('flat_deposit_ingest_succeeded', TRUE);

        return $form;
    }

    /**
     * Confirms the collection update and redirects to the parent node.
     */
    public function submitForm(array &$form, FormStateInterface $form_state)
    {
        if (\Drupal::request()->query->has('ajax_form') || \Drupal::request()->request->has('ajax_form')) {
            $form_state->disableRedirect();
        }
        //$target = 'islandora/object/' . $form_state->getValue(['data', 'fid']);

        if ($form_state->get('flat_deposit_ingest_pending')) {
            \Drupal::messenger()->addWarning(t('The archive is still processing the collection update. The result will be reported on your deposit dashboard. Do not submit it again.'));
        }
        else {
            \Drupal::messenger()->addMessage(t('Collection has been updated'));
        }

        $response = new AjaxResponse();
        $node = \Drupal::routeMatch()->getParameter('node');
        if ($node) {
            if ($form_state->get('flat_deposit_ingest_succeeded') === TRUE) {
                \Drupal\flat_deposit\Ingest\MetadataReady::queue($node->id(), (string) $form_state->getValue(['data', 'label']));
            }
            $response->addCommand(new RefreshHierarchyCommand($node->id()));
        }
        //$response->addCommand(new RedirectCommand($target));

        return $response;
    }
}
