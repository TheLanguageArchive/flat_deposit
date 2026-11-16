<?php

/**
 * @file
 * Contains \Drupal\flat_deposit\Form\BundleUpdateCmdiForm.
 *
 * Form to update the metadata of a bundle (islandora_object with model =
 * "Compound Object") that has already been archived. Modelled after
 * CollectionUpdateForm; the two share the same fetch → merge → DoorKeeper
 * shape, differing only in the CMDI profile category (flat_bundle) and the
 * SIP type sent to the DoorKeeper.
 */

namespace Drupal\flat_deposit\Form;

use Drupal\Core\Ajax\AjaxResponse;
use Drupal\Core\Ajax\RedirectCommand;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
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

class BundleUpdateCmdiForm extends FormBase
{
    /**
     * Constructs the bundle metadata update form.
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
        return 'flat_bundle_update_cmdi_form';
    }

    public function buildForm(array $form, FormStateInterface $form_state, $fedoraObject = NULL)
    {
        \Drupal::moduleHandler()->loadInclude('flat_deposit', 'inc', '/Helpers/CMDI/class.CmdiHandler');
        $form['#attached']['library'][] = 'flat_deposit/bundle_status_refresh';

        $bundleNode = \Drupal::routeMatch()->getParameter('node');
        if (!$bundleNode) {
            \Drupal::messenger()->addMessage(t('No bundle node in the current route.'), 'error');
            return $form;
        }
        $nid = $bundleNode->id();
        $submitUrl = Url::fromRoute('flat_deposit.update_metadata_submit', ['node' => $nid]);
        $ajaxSubmitUrl = Url::fromRoute('flat_deposit.update_metadata_submit', ['node' => $nid]);
        $form['#action'] = $submitUrl->toString();

        $cmdi_xml = FlatUtils::getCmdiFile($nid);
        if (!$cmdi_xml) {
            \Drupal::messenger()->addMessage(t('No CMDI file found for this bundle'), 'error');
            return $form;
        }

        $inheritedData = \CmdiHandler::simplexml_load_cmdi_string($cmdi_xml);
        $profile = $inheritedData ? $inheritedData->getNameById() : NULL;

        $form['#prefix'] = "<div id='flat_cmdi_form_wrapper'>";
        $form['#suffix'] = "</div>";

        $user = \Drupal::currentUser();

        $form['owner'] = [
            '#title' => t('Owner of the bundle'),
            '#type' => 'textfield',
            '#required' => TRUE,
            '#default_value' => $user->getAccountName(),
            '#disabled' => TRUE,
        ];
        if ($user->hasPermission('admin deposit module')) {
            $form['owner']['#disabled'] = FALSE;
        }

        $form['select_profile_name'] = [
            '#type' => 'hidden',
            '#value' => $profile,
        ];

        $form['template_container'] = [
            '#type' => 'container',
            '#tree' => TRUE,
            '#attributes' => [
                'id' => ['template-form'],
            ],
        ];

        // Hidden data — the bundle's own FID (from field_fid) so the submit
        // can round-trip it, plus its current handle when available.
        $ownFid = $bundleNode->hasField('field_fid') && !$bundleNode->get('field_fid')->isEmpty()
            ? (string) $bundleNode->get('field_fid')->value
            : '';
        $form['data'] = [
            '#type' => 'value',
            '#value' => [
                'fid' => $ownFid,
            ],
        ];
        if ($inheritedData) {
            $form['data']['#value']['handle'] = (string) $inheritedData->Header->MdSelfLink;
        }

        $form['Submit'] = [
            '#type' => 'submit',
            '#name' => 'submit',
            '#value' => t('Submit'),
            '#ajax' => [
                'callback' => [$this, 'submitAjaxHandler'],
                'url' => $ajaxSubmitUrl,
                'options' => ['query' => ['ajax_form' => 1]],
                'wrapper' => 'flat_cmdi_form_wrapper',
                'effect' => 'fade',
            ],
        ];

        //********************************************************************
        // Generate profile specific form render array and attach to container
        //********************************************************************
        include_once DRUPAL_ROOT . '/' . \Drupal::service('extension.path.resolver')->getPath('module', 'flat_deposit') . '/Helpers/CMDI/FormBuilder/class.FormBuilder.inc';
        include_once DRUPAL_ROOT . '/' . \Drupal::service('extension.path.resolver')->getPath('module', 'flat_deposit') . '/Helpers/CMDI/CmdiPreset/class.CmdiPresetManager.inc';

        \CmdiPresetManager::load($form_state);
        $form['flat_modal'] = \CmdiPresetManager::modal();
        \CmdiPresetManager::save($form_state);

        $availableFormTemplates = \FormBuilder::getAvailableTemplates('flat_bundle');

        if (array_key_exists($profile, $availableFormTemplates)) {
            $formBuilder = new \FormBuilder($bundleNode);
            $formBuilder->aggregatePressedButtons($form_state);
            $pressedButtonsRoot = $form_state->has(['pressedButtons', 'template_container', 'elements'])
                ? $form_state->get(['pressedButtons', 'template_container', 'elements'])
                : NULL;
            $formBuilder->setForm($profile, $inheritedData, $pressedButtonsRoot, $inheritAll = TRUE);
            $elements = $formBuilder->getForm();
            \CmdiPresetManager::applyLoadedPreset($elements, $form_state);
            $form['template_container']['elements'] = $elements;
            CmdiFormAjax::pinUrls($form['template_container']['elements'],
                Url::fromRoute('flat_deposit.update_metadata', ['node' => $nid]),
                ['query' => ['ajax_form' => 1]]);

            if (!is_array($form['template_container']['elements'])) {
                \Drupal::messenger()->addWarning('Unable to generate cmdi form based on profile');
            }
        }
        else {
            \Drupal::messenger()->addMessage('Online editing of the metadata of this bundle is not supported');
            $form['Submit']['#disabled'] = TRUE;
        }

        return $form;
    }

    public function submitAjaxHandler(array &$form, FormStateInterface $form_state, Request $request)
    {
        \Drupal::moduleHandler()->loadInclude('flat_deposit', 'inc', 'Helpers/CMDI/CmdiPreset/class.CmdiValueSyncer');
        \CmdiValueSyncer::sync($form, $form_state);

        // AJAX callbacks determine the response sent to the browser. Returning
        // the form here used to discard the command produced by submitForm().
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
        if ($form_state->getErrors()) {
            return $form;
        }

        if ($form_state->getValue('select_profile_name') === '-- Select --') {
            $form_state->setErrorByName('select_profile_name', 'Please choose correct option');
            return $form;
        }

        $owner = $form_state->getValue('owner');
        if (!\Drupal::entityTypeManager()->getStorage('user')->loadByProperties(['name' => $owner])) {
            $form_state->setErrorByName('owner', t('Specified owner is unknown'));
            return $form;
        }

        \Drupal::moduleHandler()->loadInclude('flat_deposit', 'inc', 'Helpers/CMDI/class.CmdiHandler');

        $ownFid = $form_state->getValue(['data', 'fid']);
        $namespace = $ownFid !== '' ? explode('_', $ownFid, 2)[0] : NULL;
        // Bundle SIPs need the parent collection's FID so the DoorKeeper's
        // IsPartOf resolution finds the container.
        $nid = \Drupal::routeMatch()->getParameter('node')->id();
        $parentNid = FlatUtils::getParentNid($nid);
        $fidParent = FlatUtils::getParentFid($nid);
        if (!$fidParent) {
            $form_state->setErrorByName('error', t('This bundle has no parent collection to update against.'));
            return $form;
        }

        //*******************//
        // Title Validations //
        //*******************//
        $new_title = $form_state->getValue(['template_container', 'elements', 'title_field', 0]);
        $old_title = $form['template_container']['elements']['title_field'][0]['#default_value'];
        if ($old_title !== $new_title) {
            $values = $parentNid ? FlatUtils::getChildrenTitles($parentNid) : [];
            if (in_array(strtoupper($new_title), array_unique(array_map('strtoupper', $values)))) {
                $form_state->setErrorByName('title', t('Another collection or bundle with same name exists at this location. Please use a different name'));
                return $form;
            }
        }

        // 2. Validate that output directory for new cmdi exists or can be created.
        try {
            $export_dir = StagingPath::userMetadataArea((string) $owner, '.bundle') . '/';
        }
        catch (UnsafeStagingPathException $exception) {
            $form_state->setErrorByName('owner', t('Specified owner is unknown'));
            return $form;
        }
        if (!file_exists($export_dir)) {
            \Drupal::service('file_system')->mkdir($export_dir, NULL, TRUE);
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
        }
        catch (CmdiCreatorException $e) {
            $form_state->setErrorByName('error', $e->getMessage());
            return $form;
        }

        // Load the bundle's current CMDI from Fedora and merge the edited
        // components into it — preserving MdSelfLink, ResourceProxyList and
        // any other sections the form does not manage.
        $cmdi_xml = FlatUtils::getCmdiFile($nid);
        $originalCmdi = $cmdi_xml ? \CmdiHandler::simplexml_load_cmdi_string($cmdi_xml) : NULL;
        if (!$originalCmdi) {
            $form_state->setErrorByName('error', t('Unable to load the existing CMDI metadata of this bundle'));
            return $form;
        }
        $newlyGeneratedCmdi = \CmdiHandler::simplexml_load_cmdi_string($generatedCmdi->asXML());
        $newlyGeneratedCmdi->addResourceSectionToComponents($originalCmdi);

        $path = '//cmd:Components';
        $targetComponentNode = $originalCmdi->xpath($path)[0];
        $sourceNode = $newlyGeneratedCmdi->xpath($path)[0];
        unset($targetComponentNode->children('cmd', TRUE)->{$profile});
        $domTarget = dom_import_simplexml($targetComponentNode);
        $domSource = dom_import_simplexml($sourceNode->children('cmd', TRUE)->{$profile});
        $domSource = $domTarget->ownerDocument->importNode($domSource, TRUE);
        $domTarget->appendChild($domSource);

        $exported = $originalCmdi->asXML($cmdiFile);
        if (!$exported) {
            $form_state->setErrorByName('error', 'Unable to save cmdi file');
            return $form;
        }

        //********************************//
        // Do ingest using the Doorkeeper //
        //********************************//
        // Bundle metadata updates go through the Collection SIP (which
        // handles both new collections and bundle-metadata updates); the
        // Bundle SIP is only for initial deposits of flat_bundle staging
        // entities and requires an $info['nid'] that does not exist here.
        $sipType = 'Collection';
        $test = FALSE;

        \Drupal::moduleHandler()->loadInclude('flat_deposit', 'php', 'Helpers/IngestService/IngestClient');

        // This is a metadata-only update. Omitting policy and visibility makes
        // the Collection SIP create only owner.properties, so DoorKeeper can
        // build the update FOXML without generating or replacing the bundle's
        // existing Fedora ACL.
        $options = [
            'content_type' => 'flat_bundle',
            'fid' => $ownFid,
        ];

        // The request waits a bounded time; a slow update is reconciled in
        // the background and blocks a duplicate resubmission meanwhile.
        try {
            $ingest_client = new \IngestClient($sipType, $owner, $cmdiFile, $fidParent, $test, $namespace);
            $result = PendingIngest::run($ingest_client, $options, PendingIngest::updateScope('bundle', $nid), [
                'uid' => (int) \Drupal::currentUser()->id(),
                'label' => (string) $new_title,
                'action' => 'Bundle metadata update',
            ]);
            $newFid = $result['fid'];
        }
        catch (PendingIngestConflictException $exception) {
            $form_state->setErrorByName('error', t('The bundle could not be updated: @message', ['@message' => $exception->getMessage()]));
            return $form;
        }
        catch (\IngestServiceException $exception) {
            $form_state->setErrorByName('error', t('The bundle could not be updated: @message', ['@message' => $exception->getMessage()]));
            return $form;
        }
        catch (\Throwable $exception) {
            \Drupal::logger('flat_deposit')->error('Unexpected DoorKeeper update failure for node @node: @message', [
                '@node' => $nid,
                '@message' => $exception->getMessage(),
            ]);
            $form_state->setErrorByName('error', t('The bundle could not be updated because the archive service returned an unexpected error.'));
            return $form;
        }

        if (!empty($result['pending'])) {
            $form_state->set('flat_deposit_ingest_pending', TRUE);
            return $form;
        }

        if (trim((string) $newFid) === '') {
            $form_state->setErrorByName('error', t('The bundle could not be updated because the archive service returned no object identifier.'));
            return $form;
        }

        $form_state->setValue(['data', 'fid'], (string) $newFid);
        $form_state->setValue(['data', 'label'], $new_title);
        $form_state->setValue(['data', 'owner'], $owner);
        $form_state->set('flat_deposit_ingest_succeeded', TRUE);

        return $form;
    }

    /**
     * Confirms the bundle-metadata update.
     */
    public function submitForm(array &$form, FormStateInterface $form_state)
    {
        if (\Drupal::request()->query->has('ajax_form') || \Drupal::request()->request->has('ajax_form')) {
            $form_state->disableRedirect();
        }
        if ($form_state->get('flat_deposit_ingest_pending')) {
            \Drupal::messenger()->addWarning(t('The archive is still processing the metadata update. The result will be reported on your deposit dashboard. Do not submit it again.'));
        }
        else {
            \Drupal::messenger()->addMessage(t('Bundle metadata has been updated'));
        }
        $response = new AjaxResponse();
        $node = \Drupal::routeMatch()->getParameter('node');
        if ($node) {
            if ($form_state->get('flat_deposit_ingest_succeeded') === TRUE) {
                \Drupal\flat_deposit\Ingest\MetadataReady::queue($node->id(), (string) $form_state->getValue(['data', 'label']));
            }
            $response->addCommand(new RefreshHierarchyCommand($node->id()));
        }
        return $response;
    }
}
