<?php

/**
 * @file
 * Contains \Drupal\flat_deposit\Form\CollectionAddForm.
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
use Drupal\flat_deposit\Cmdi\ParentCmdiDefaults;
use Drupal\flat_deposit\Helper\FlatUtils;
use Drupal\flat_deposit\Service\OverarchingCollectionCreator;
use Drupal\flat_deposit\Helper\StagingPath;
use Drupal\flat_deposit\Helper\UnsafeStagingPathException;
use Drupal\flat_deposit\Ingest\PendingIngest;
use Drupal\flat_deposit\Ingest\PendingIngestConflictException;

use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;

class CollectionAddForm extends FormBase
{

  /**
   * Constructs the collection metadata form.
   */
  public function __construct(protected CmdiCreator $cmdiCreator, protected OverarchingCollectionCreator $overarchingCreator)
  {
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static
  {
    return new static($container->get('flat_deposit.cmdi_creator'), $container->get('flat_deposit.overarching_collection_creator'));
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId()
  {
    return 'flat_collection_add_form';
  }

  public function buildForm(array $form, FormStateInterface $form_state, $fedoraObject = NULL)
  {
    $form['#attached']['library'][] = 'flat_deposit/bundle_status_refresh';

    $triggeringElement = $form_state->getTriggeringElement();

    // @FIXME
    // drupal_set_title() has been removed. There are now a few ways to set the title
    // dynamically, depending on the situation.
    //
    //
    // @see https://www.drupal.org/node/2067859
    // drupal_set_title(t('Add Collection'));


    $raw_input = $form_state->getUserInput() ?: [];
    $previous_profile = $form_state->get(['selected']);

    // Set selected profile as this is updated on every AJAX request
    if ($form_state->hasValue(['select_profile_name'])) {
      $form_state->set(['selected'], $form_state->getValue(['select_profile_name']));
    }
    elseif (!empty($raw_input['select_profile_name'])) {
      // On the submission request buildForm() runs before input is mapped to
      // values, and the form cache may be disabled (flat_browser embeds this
      // form with a fresh FormState). Fall back to the raw user input so the
      // template elements are part of the form and their submitted values
      // are processed.
      $form_state->set(['selected'], $raw_input['select_profile_name']);
    }

    // unset saved 'ajax_select' value if the ajax_select-button is unselected, the saved value of this button is empty and no button has been clicked
    if (!$form_state->hasValue(['select_profile_name']) && empty($raw_input['select_profile_name']) && !empty($form_state->get(['selected'])) && null === $triggeringElement) {
      $form_state->set(['selected'], '');
    }
    if ($previous_profile !== $form_state->get(['selected'])) {
      // Field IDs can be shared by different profiles. Repeat counts belong
      // to the profile that was active when the user added those fields.
      $form_state->set('pressedButtons', []);
    }

    // get all available form template files
    \Drupal::moduleHandler()->loadInclude('flat_deposit', 'inc', 'Helpers/CMDI/FormBuilder/class.FormBuilder');
    $available_profiles = \FormBuilder::getAvailableTemplates('flat_collection');

    // Add option to import a external file
    $available_profiles['Import'] = 'I want to upload a CMDI metadata file';

    // Archive managers may create an overarching collection (name and
    // description, no CMDI), but only below a parent that has no CMDI either.
    $allow_overarching = $fedoraObject instanceof \Drupal\node\NodeInterface
      && $this->canCreateOverarching($fedoraObject);
    if ($allow_overarching) {
      $available_profiles['None'] = 'No metadata file: an overarching collection with just a name and a description';
    }

    $form['#prefix'] = "<div id='flat_cmdi_form_wrapper'>";
    $form['#suffix'] = "</div>";

    $user = \Drupal::currentUser();

    $form['owner'] = [
      '#title' => t('Owner of the collection'),
      '#type' => 'textfield',
      '#required' => TRUE,
      '#default_value' => $user->getAccountName(),
    ];
    // Field for entering namespace value should only be shown to admin and manager users
    if (count(array_intersect([
      'manager',
      'administrator',
    ], $user->getRoles())) > 0) {
      $show_namespace_field = TRUE;
    } else {
      $show_namespace_field = FALSE;
    }
    $form['namespace_toggle'] = [
      '#title' => t('Enter namespace value'),
      '#type' => 'checkbox',
      '#required' => FALSE,
      '#access' => $show_namespace_field,
    ];

    $form['namespace'] = [
      '#title' => t('Namespace for the collection (leave blank to use parent namespace)'),
      '#type' => 'textfield',
      '#required' => FALSE,
      '#access' => $show_namespace_field,
      '#states' => [
        // Only show this field when the 'toggle_me' checkbox is enabled.
        'visible' => [
          ':input[name="namespace_toggle"]' => [
            'checked' => TRUE
          ]
        ]
      ],
    ];

    // Only archive managers may record a different owner (MdCreator and
    // staging area); everyone else keeps their own account name.
    if (!\Drupal::currentUser()->hasPermission('manage all flat deposit content')) {
      $form['owner']['#disabled'] = TRUE;
    }

    $form['trigger']['#weight'] = 30;
    $form['trigger']['select_profile_name'] = [
      '#title' => t('Which metadata profile do you want to use?'),
      '#type' => 'select',
      '#empty_option' => '-- Select --',
      '#required' => TRUE,
      '#options' => $available_profiles,
      '#ajax' => [
        'callback' => [$this, 'selectProfileNameAjaxCallback'],
        'wrapper' => 'template-form',
        'method' => 'replaceWith',
        'effect' => 'fade',
      ],
    ];
    if ($form_state->has(['selected'])) {
      $form['trigger']['select_profile_name']['#default_value'] = $form_state->get(['selected']);
    }

    $form['cmdi_file'] = [
      '#type' => 'file',
      '#title' => t('Choose a file'),
      '#weight' => 31,
      '#states' => [
        'visible' => [
          ':input[name="select_profile_name"]' => [
            'value' => 'Import'
          ]
        ],
        'required' => [
          ':input[name="select_profile_name"]' => [
            'value' => 'Import'
          ]
        ],
      ],
    ];

    if ($allow_overarching) {
      $only_none = [':input[name="select_profile_name"]' => ['value' => 'None']];
      $form['simple_title'] = [
        '#type' => 'textfield',
        '#title' => t('Name'),
        '#maxlength' => 255,
        '#weight' => 32,
        '#states' => ['visible' => $only_none, 'required' => $only_none],
      ];
      $form['simple_description'] = [
        '#type' => 'textarea',
        '#title' => t('Description'),
        '#weight' => 33,
        '#states' => ['visible' => $only_none],
      ];
    }

    $form['select_policy'] = [
      '#title' => t('Which access policy do you want to apply?'),
      '#type' => 'select',
      '#weight' => 20,
      '#description' => t('By default this collection inherits its parent collection policy. Select another option to store a direct read policy. "Public" materials can be accessed by anyone without having to log in. "Authenticated Users" means any user with a valid account for the archive. "Academic Users" are users that log in with an academic account or whose academic status has been verified. "Private" means that the materials are only accessible to the depositor.'),
      '#required' => TRUE,
      '#options' => [
        'inherited' => t('inherit from collection'),
        'public' => t('public'),
        'authenticated' => t('authenticated users'),
        'academic' => t('academic users'),
        'private' => t('private'),
      ],
      '#default_value' => 'inherited',
    ];

    $form['visibility'] = [
      '#title' => t('Visibility'),
      '#type' => 'select',
      '#weight' => 21,
      '#description' => t('Hidden collections are not visible to anyone but the depositor and the archive managers. This is to be used only in cases in which the name or other metadata fields reveal too much information about work in progresss. The visibility will be applied to this collection and will be the default value for any sub-collections or bundles within this collection. Only materials with a private access policy can be hidden.'),
      '#required' => TRUE,
      '#options' => [
        'show' => 'visible',
        'hide' => 'hidden',
      ],
      '#default_value' => 'show',
      '#states' => [
        'visible' => [
          ':input[name="select_policy"]' => [
            'value' => 'private'
          ]
        ]
      ],
    ];

    /*
    $form['inherit_from_collection'] = array(
        '#title' => t('Inherit from collection'),
        '#type' => 'checkbox',
        '#required' => FALSE,
        '#default_value' => TRUE,
        '#states' => array(
            'invisible' => array(
                array(
                    array(':input[name="select_profile_name"]' => array('value' => '')),
                    'or',
                    array(':input[name="select_profile_name"]' => array('value' => 'Import')),
                ),
            ),
        ),
        '#ajax' => array(
            'callback' => 'select_profile_name_ajax_callback',
            'wrapper' => 'template-form',
            'method' => 'replace',
            'effect' => 'fade',
        ),
    );

    */

    $form['template_container'] = [
      '#type' => 'container',
      '#tree' => TRUE,
      '#weight' => 40,
      '#attributes' => [
        'id' => [
          'template-form'
        ]
      ],
    ];

    // Hidden data about the parent collection: the islandora_object node the
    // add-collection route was invoked on (passed in by
    // CollectionController::addCollection()).
    $parent_fid = NULL;
    $parent_nid = NULL;
    if ($fedoraObject instanceof \Drupal\node\NodeInterface) {
      $parent_nid = $fedoraObject->id();
      if ($fedoraObject->hasField('field_fid') && !$fedoraObject->get('field_fid')->isEmpty()) {
        $parent_fid = $fedoraObject->get('field_fid')->value;
      }
      else {
        \Drupal::messenger()->addWarning(t('The parent collection %title has no Fedora identifier (field_fid); the DoorKeeper will not be able to attach the new collection to it.', ['%title' => $fedoraObject->label()]));
      }
    }

    // attach hidden data
    $form['data'] = [
      '#type' => 'value',
      '#value' => [
        'fid' => $parent_fid,
        'parent_nid' => $parent_nid,
      ],
    ];

    $form['Submit'] = [
      '#type' => 'submit',
      '#name' => 'submit',
      '#value' => t('Submit'),
      '#ajax' => [
        'callback' => [$this, 'submitAjaxHandler'],
        'wrapper' => 'flat_collection_add_form_wrapper',
        'effect' => 'fade',
      ],
    ];
    $cancel_node = $fedoraObject instanceof \Drupal\node\NodeInterface ? $fedoraObject : \Drupal::routeMatch()->getParameter('node');
    $cancel_url = $cancel_node instanceof \Drupal\node\NodeInterface
      ? FlatUtils::repositoryUrl($cancel_node)->toString()
      : \Drupal\Core\Url::fromRoute('flat_deposit.dashboard')->toString();
    $form['Submit']['#weight'] = 1000;
    $form['Submit']['#prefix'] = \Drupal\Core\Render\Markup::create('<div class="flat-deposit-actions-panel"><a href="' . htmlspecialchars($cancel_url, ENT_QUOTES, 'UTF-8') . '" class="flat-deposit-cancel-link">' . t('Cancel') . '</a>');
    $form['Submit']['#suffix'] = '</div>';

    //********************************************************************
    // Generate profile specific form render array and attach to container
    //********************************************************************

    // load preset if selected
    \CmdiPresetManager::load($form_state);

    // adding modal component to form
    $form['flat_modal'] = \CmdiPresetManager::modal();

    // adding save cmdi preset feature
    $saved = \CmdiPresetManager::save($form_state);

    // \Drupal::logger('flat_deposit')->notice('<pre><code>' . var_export($form_state->get(['selected']), true) . '</code></pre>');
    // var_dump($form_state->get(['selected']));
    if ($form_state->has(['selected']) && $form_state->get(['selected']) != 'Import' && $form_state->get(['selected']) != 'None' && $form_state->get(['selected']) != '') {

      $templateName = $form_state->get(['selected']);
      $parent = $fedoraObject instanceof \Drupal\node\NodeInterface ? $fedoraObject : NULL;
      $inheritedData = ParentCmdiDefaults::load($parent, $templateName);
      $formBuilder = new \FormBuilder(NULL);

      // count button presses per field
      $formBuilder->aggregatePressedButtons($form_state);

      // get the node in nested array from which we can start iterating all button presses per field
      if ($form_state->has(['pressedButtons', 'template_container', 'elements'])) {
        $pressedButtonsRoot = $form_state->get(['pressedButtons', 'template_container', 'elements']);
      } else {
        $pressedButtonsRoot = NULL;
      }

      // Generate the form elements
      $formBuilder->setForm($templateName, $inheritedData, $pressedButtonsRoot);

      // Attach form elements to base form
      $elements = $formBuilder->getForm();
      \CmdiPresetManager::applyLoadedPreset($elements, $form_state);

      $form['template_container']['elements'] = $elements;

      // check if everything worked as expected
      if (!is_array($form['template_container']['elements'])) {
        \Drupal::messenger()->addWarning(t('Unable to generate CMDI form based on selected profile'));
      }
    }

    return $form;
  }

  /**
   * Instead of using validateForm, which is called every time either ajax or form requests
   * are processed, we hook up this custom validation handler to the submit button so that this
   * handler will only be called if user presses the submit button.
   *
   * @param array $form
   * @param FormStateInterface $form_state
   *
   * @return array
   */
  public function validateForm(array &$form, FormStateInterface $form_state)
  {

    $triggeringElement = $form_state->getTriggeringElement();
    if (null === $triggeringElement || !isset($triggeringElement['#name']) || $triggeringElement['#name'] !== 'submit') {
      return $form;
    }

    // Set selected profile as this is updated on every AJAX request
    if ($form_state->hasValue(['select_profile_name'])) {
      $form_state->set(['selected'], $form_state->getValue(['select_profile_name']));
    }

    // unset saved 'ajax_select' value if the ajax_select-button is unselected, the saved value of this button is empty and no button has been clicked
    if (!$form_state->hasValue(['select_profile_name']) && !empty($form_state->get(['selected'])) && null === $triggeringElement) {
      $form_state->set(['selected'], '');
    }

    // Form Validation setup
    $owner = $form_state->getValue(['owner']);
    $namespace = $form_state->getValue(['namespace']);
    $profile = $form_state->getValue(['select_profile_name']);
    // @FIXME
    // Could not extract the default value because it is either indeterminate, or
    // not scalar. You'll need to provide a default value in
    // config/install/flat_deposit.settings.yml and config/schema/flat_deposit.schema.yml.
    $allowed_collection_profiles = \Drupal::config('flat_deposit.settings')->get('flat_deposit_cmdi_profiles')['collection_profile_ids'];
    $allowed_collection_profile_ids = explode(',', $allowed_collection_profiles);
    try {
      $export_dir = StagingPath::userMetadataArea((string) $owner, '.collection') . '/';
    }
    catch (UnsafeStagingPathException $exception) {
      $form_state->setErrorByName('owner', t('Specified owner is unknown'));
      return $form;
    }
    $cmdiFile = $export_dir . '/' . $profile . '_' . uniqid() . '.cmdi';
    $form_state->setValue(['cmdiFile'], $cmdiFile);

    // PID of the parent collection node, set in buildForm().
    $fid = $form_state->getValue(['data', 'fid']);
    // Drupal node id of that same parent (also set in buildForm) — used for
    // sibling-title uniqueness checks that were formerly Tuque queries.
    $parent_nid = $form_state->getValue(['data', 'parent_nid']);
    // stop validation if errors have previously occurred
    if ($form_state->getErrors()) {
      return $form;
    }

    //****************************//
    // Perform general validation //
    //****************************//

    // Validate that selected profile is not empty
    if ($form_state->getValue(['select_profile_name']) === '-- Select --') {
      $form_state->setErrorByName('select_profile_name', t('Please choose an option from the list'));
      return $form;
    }

    // Validate if owner exists.
    if (!\Drupal::entityTypeManager()->getStorage('user')->loadByProperties(['name' => $owner])) {

      $form_state->setErrorByName('owner', t('Specified owner is unknown'));
      return $form;
    };

    // Validate that output directory for new cmdi exists or can be created
    if (!file_exists($export_dir)) {
      \Drupal::service("file_system")->mkdir($export_dir, NULL, TRUE);
    }

    if (!file_exists($export_dir)) {
      $form_state->setError('error', t('Cannot create a directory to temporarily store CMDI files'));
      return $form;
    }

    //*******************************************//
    // Perform validation specific chosen option //
    //*******************************************//

    $selected = $form_state->getValue(['select_profile_name']);

    switch (true) {
      // An overarching collection: name and description, no CMDI. It is
      // written directly to Fedora and Drupal rather than through DoorKeeper.
      case $selected === 'None':
        $parent = $parent_nid ? \Drupal\node\Entity\Node::load($parent_nid) : NULL;
        if (!$parent || !$this->canCreateOverarching($parent)) {
          $form_state->setErrorByName('select_profile_name', t('An overarching collection can only be created by an archive manager, below a collection that has no CMDI.'));
          return $form;
        }
        $title = trim((string) $form_state->getValue('simple_title'));
        if ($title === '') {
          $form_state->setErrorByName('simple_title', t('Please enter a name for the collection'));
          return $form;
        }
        if (!StagingPath::isSafeSegment($title)) {
          $form_state->setErrorByName('simple_title', t('Collection names may not contain "/", "\\" or control characters, and may not be "." or "..".'));
          return $form;
        }
        $siblings = FlatUtils::getChildrenTitles($parent_nid);
        if ($siblings === false) {
          $form_state->setErrorByName('simple_title', t('Unable to validate that collection name is unique at this location'));
          return $form;
        }
        if (in_array(strtoupper($title), array_unique(array_map('strtoupper', $siblings)))) {
          $form_state->setErrorByName('simple_title', t('Another collection or bundle with same name exists at this location. Please use a different name'));
          return $form;
        }
        $owner_accounts = \Drupal::entityTypeManager()->getStorage('user')->loadByProperties(['name' => $owner]);
        try {
          $node = $this->overarchingCreator->create(
            $parent,
            $title,
            (string) $form_state->getValue('simple_description'),
            (int) reset($owner_accounts)->id(),
          );
        }
        catch (\RuntimeException $exception) {
          $form_state->setErrorByName('error', t('The collection could not be created: @message', ['@message' => $exception->getMessage()]));
          return $form;
        }
        $form_state->set('flat_deposit_ingest_pending', FALSE);
        $form_state->set('flat_deposit_collection_created_fid', (string) $node->id());
        $form_state->setValue(['data', 'label'], $title);
        $form_state->setValue(['data', 'owner'], $owner);
        return $form;

        // For all not imported cases
      case $selected != 'Import':
        //*******************//
        // Title Validations //
        //*******************//
        $title = $form_state->getValue(['template_container', 'elements', 'title_field', 0]);

        // 1. Validate that no sibling islandora_object under the same parent
        // already has this title.
        $values = $parent_nid ? FlatUtils::getChildrenTitles($parent_nid) : [];

        if ($values === false) {
          $form_state->setErrorByName('title', t('Unable to validate that collection name is unique at this location'));
          return $form;
        }

        if (in_array(strtoupper($title), array_unique(array_map('strtoupper', $values)))) {
          $form_state->setErrorByName('title', t('Another collection or bundle with same name exists at this location. Please use a different name'));
          return $form;
        }

        // 2. Validate that output directory for new cmdi exists or can be created
        if (!file_exists($export_dir)) {
          \Drupal::service("file_system")->mkdir($export_dir, NULL, TRUE);
        }

        if (!file_exists($export_dir)) {
          $form_state->setErrorByName('error', t('Cannot create directory to temporarily store cmdi files'));
          return $form;
        }


        //*******************//
        // Generate Cmdi file//
        //*******************//
        \Drupal::moduleHandler()->loadInclude('flat_deposit', 'inc', 'Helpers/CMDI/CmdiPreset/class.CmdiValueExtractor');

        $templateName = $form_state->get(['selected']);
        $owner = $form_state->getValue(['owner']);
        $form_data = \CmdiValueExtractor::extract($form_state);

        try {
          $this->cmdiCreator->setCmdi($templateName, $form_data, $owner);
          $cmdi = $this->cmdiCreator->getCmdi();
        } catch (CmdiCreatorException $e) {
          $form_state->setErrorByName('error', $e->getMessage());
          return $form;
        }

        $exported = $cmdi->asXML($cmdiFile);

        if (!$exported) {
          $form_state->setErrorByName('error', t('Unable to save CMDI file on the server'));
          return $form;
        }

        break;

      case 'Import':
        \Drupal::moduleHandler()->loadInclude('flat_deposit', 'inc', 'Helpers/CMDI/class.CmdiHandler');
        \Drupal::moduleHandler()->loadInclude('flat_deposit', 'inc', 'Helpers/CMDI/FormBuilder/class.FormBuilder');

        $file = CmdiUpload::save('cmdi_file');
        if (!$file) {
          // No file specified or has incorrect extension
          $form_state->setErrorByName('cmdi_file', t('No file was specified or it has an incorrect file extension (should be .cmdi)'));
          return $form;
        }
        $cmdi = \CmdiHandler::simplexml_load_cmdi_file(\Drupal::service("file_system")->realpath($file->getFileUri()));
        // Valid xml?
        if (!$cmdi) {
          $form_state->setErrorByName('cmdi_file', t('Your uploaded CMDI file is not a valid XML file'));
          return $form;
        }
        // Check whether CMDI file has allowed CMDI collection profile
        $type = $cmdi->getCmdiProfileType();
        if ($type !== 'collection') {
          $form_state->setErrorByName('cmdi_file', t('Your uploaded CMDI file has a profile that is not accepted as a Collection profile. See the deposit manual for more information about accepted CMDI profiles.'));
          return $form;
        }

        // Check that no other collection/bundle exists at this level with same or very similar name
        $profile_name = $cmdi->getNameById();
        $profile_filename = \FormBuilder::FORM_TEMPLATES_PATH . $profile_name . ".xml";
        $template_xml = simplexml_load_file($profile_filename);
        $template_name = (string)$template_xml->xpath('/profileToDrupal/header/template_name')[0];
        $title_field = (string)$template_xml->xpath('/profileToDrupal/items/item[@id="title_field"]/@name')[0];
        $values = $parent_nid ? FlatUtils::getChildrenTitles($parent_nid) : [];
        $title = (string)$cmdi->xpath("/cmd:CMD/cmd:Components/cmd:$template_name/cmd:$title_field")[0];
        if (!$title) {
          //let's try without namespace
          $title = (string)$cmdi->xpath("/CMD/Components/$template_name/$title_field")[0];
        }

        if (!$title) {
          $form_state->setErrorByName('cmdi_file', t('Unable to read the collection name from your uploaded CMDI file'));
          return $form;
        }

        if ($values === false) {
          $form_state->setErrorByName('cmdi_file', t('Unable to validate that collection name is unique at this location'));
          return $form;
        }

        if (in_array(strtoupper($title), array_unique(array_map('strtoupper', $values)))) {
          $form_state->setErrorByName('cmdi_file', t('Another collection or bundle with same name exists at this location. Please use a different name'));
          return $form;
        }

        // Remove MdSelfLink (new collections cannot have an existing MdSelfLink)
        $cmdi->removeMdSelfLink();

        // Remove Resources (new collections should not already link to resources)
        $cmdi->stripResourceProxyAndResources();

        $exported = $cmdi->asXML($cmdiFile);

        if (!$exported) {
          $form_state->setErrorByName('error', t('Unable to save CMDI file on the server'));
          return $form;
        }

        break;

      default:
        break;
    }

    //***************//
    // Validate cmdi //
    //***************//
    /*
    module_load_include('inc', 'flat_deposit', 'Helpers/CMDI/class.DOMValidator');
    $validator = new DomValidator;
    try{
        $validated = $validator->validateFeeds($cmdiFile, $templateName . '.xsd');
        echo "Feed successfully validated";

    } catch (Exception $e){

        $form_state->setErrorByName($validator->displayErrors());
        return $form;

    }
    */
    /*
    */
    //********************************//
    // Do ingest using the Doorkeeper //
    //********************************//
    $sipType = 'Collection';
    $fid = $form_state->getValue(['data', 'fid']);
    // false = run the DoorKeeper flow to completion (create the object and sync
    // it to Drupal). true would pass to='validate resources', stopping the flow
    // before persistence, which is why submitted collections never appeared.
    $test = false;

    \Drupal::moduleHandler()->loadInclude('flat_deposit', 'php', 'Helpers/IngestService/IngestClient');

    $options = [];
    $options['policy'] = $form_state->getValue(['select_policy']);
    $options['content_type'] = 'flat_collection';
    $options['visibility'] = $form_state->getValue(['visibility']);

    // Bundles below this collection use its name as a staging directory
    // name, so it must be usable as one (see StagingPath).
    if (!StagingPath::isSafeSegment((string) $title)) {
      $form_state->setErrorByName('title', t('Collection names may not contain "/", "\\" or control characters, and may not be "." or "..".'));
      return $form;
    }

    // Run the actual deposit (freeze the SIP bag and hand it to the DoorKeeper).
    // Any failure along the way throws an IngestServiceException; surface it as
    // a form error so validation fails and submitForm's success message is not
    // shown. The request waits a bounded time; a slow ingest is reconciled in
    // the background and reserves the name against duplicate retries.
    try {
      $ingest_client = new \IngestClient($sipType, $owner, $cmdiFile, $fid, $test, $namespace);
      $result = PendingIngest::run($ingest_client, $options, PendingIngest::newCollectionScope((string) $fid, (string) $title), [
        'uid' => (int) \Drupal::currentUser()->id(),
        'label' => (string) $title,
        'action' => 'Collection creation',
      ]);
    } catch (PendingIngestConflictException $exception) {
      $form_state->setErrorByName('error', t('The collection could not be created: @message', ['@message' => $exception->getMessage()]));
      return $form;
    } catch (\IngestServiceException $exception) {
      $form_state->setErrorByName('error', t('The collection could not be created: @message', ['@message' => $exception->getMessage()]));
      return $form;
    }
    $fid = $result['fid'];
    $form_state->set('flat_deposit_ingest_pending', $result['pending']);
    $form_state->set('flat_deposit_collection_created_fid', !$result['pending'] ? (string) $fid : '');

    $form_state->setValue(['data', 'fid'], (string) $fid);
    $form_state->setValue(['data', 'label'], $title);
    $form_state->setValue(['data', 'owner'], $owner);

    return $form;
  }

  public function submitForm(array &$form, FormStateInterface $form_state)
  {
    if ($form_state->get('flat_deposit_ingest_pending')) {
      \Drupal::messenger()->addWarning(t('The archive is still processing the new collection. It will appear when processing has finished, and the result will be reported on your deposit dashboard. Do not submit it again.'));
    }
    else {
      \Drupal::messenger()->addMessage(t('New collection item has been created'));
      $fid = $form_state->get('flat_deposit_collection_created_fid');
      if (is_string($fid) && $fid !== '') {
        $form_state->setRedirect('flat_browser.repository', ['node' => $fid]);
      }
    }

    $response = new AjaxResponse();
    $node = \Drupal::routeMatch()->getParameter('node');
    if ($node) {
      $response->addCommand(new RefreshHierarchyCommand($node->id()));
    }

    return $response;
  }

  /**
   * Whether the current user may create an overarching collection below $parent.
   *
   * Only archive managers may, only below a Collection, and only when the
   * parent has no CMDI itself.
   */
  protected function canCreateOverarching(\Drupal\node\NodeInterface $parent): bool
  {
    if (!\Drupal::currentUser()->hasPermission('manage all flat deposit content')) {
      return FALSE;
    }
    if ($parent->bundle() !== 'islandora_object' || $parent->get('field_model')->isEmpty()
      || $parent->get('field_model')->referencedEntities()[0]->getName() !== 'Collection') {
      return FALSE;
    }
    return $this->overarchingCreator->parentHasCmd($parent) === FALSE;
  }

  public function selectProfileNameAjaxCallback(array &$form, FormStateInterface $form_state, Request $request)
  {
    return $form['template_container'];
  }

  public function submitAjaxHandler(array &$form, FormStateInterface $form_state, Request $request)
  {

    \Drupal::moduleHandler()->loadInclude('flat_deposit', 'inc', 'Helpers/CMDI/CmdiPreset/class.CmdiValueSyncer');
    \CmdiValueSyncer::sync($form, $form_state);

    $triggeringElement = $form_state->getTriggeringElement();
    if (($triggeringElement['#name'] ?? NULL) === 'submit' && !$form_state->hasAnyErrors()) {
      $response = new AjaxResponse();
      $fid = $form_state->get('flat_deposit_collection_created_fid');
      if (is_string($fid) && $fid !== '') {
        $response->addCommand(new RedirectCommand(Url::fromRoute('flat_browser.repository', ['node' => $fid])->toString()));
        return $response;
      }
      $node = \Drupal::routeMatch()->getParameter('node');
      if ($node) {
        $response->addCommand(new RefreshHierarchyCommand(
          $node->id(),
        ));
      }
      return $response;
    }

    return $form;
  }
}
