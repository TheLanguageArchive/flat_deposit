<?php

/**
 * @file
 * Contains \Drupal\flat_deposit\Form\BundleEditCmdiForm.
 * 
 * Form to enter metadata from scratch for a new bundle
 */

namespace Drupal\flat_deposit\Form;

use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormBuilderInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\file\Entity\File;
use Drupal\flat_deposit\Cmdi\Creator\CmdiCreator;
use Drupal\flat_deposit\Cmdi\Creator\CmdiCreatorException;
use Drupal\flat_deposit\Cmdi\ParentCmdiDefaults;
use Drupal\flat_deposit\Helper\FlatUtils;
use Drupal\flat_deposit\Helper\StagingPath;
use Drupal\flat_deposit\Helper\UnsafeStagingPathException;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;

class BundleEnterCmdiForm extends FormBase
{

  /**
   * Constructs the bundle metadata entry form.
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
    return 'flat_deposit_bundle_enter_cmdi_form';
  }

  public function buildForm(array $form, FormStateInterface $form_state, $flat_bundle = NULL)
  {

    $is_embedded_call = $flat_bundle instanceof \Drupal\flat_deposit\Entity\FlatBundleInterface;
    $node = $is_embedded_call
      ? $flat_bundle
      : \Drupal::routeMatch()->getParameter('flat_bundle');
    // The profile-select/add/remove/submit AJAX requests post back to this
    // form's own route (see the #ajax 'url' below) via
    // BundleController::enterMetadata(), each starting a brand new getForm()
    // call. This form never calls $form_state->setCached(), so nothing set
    // via $form_state->set() survives between those requests — carry the
    // embedded flag as a query flag on the pinned #ajax urls instead (see
    // $ajax_options below), which every subsequent request resends.
    $embedded = $is_embedded_call || \Drupal::request()->query->get('embedded') == '1';
    // This form's own route, used to pin every #ajax element's target below.
    // Without it, Drupal derives the target from the current request's route,
    // which is wrong whenever this form is embedded via another form's AJAX
    // callback (see BundleActionsBlockForm::openMetadataFormAjax).
    $ajax_url = ($node instanceof \Drupal\flat_deposit\Entity\FlatBundleInterface)
      ? Url::fromRoute('flat_deposit.enter_metadata', ['flat_bundle' => $node->id()])
      : NULL;
    // preRenderAjaxForm() only appends the 'ajax_form' flag itself when no
    // explicit url is given; without it FormBuilder::buildForm() never throws
    // the FormAjaxException that runs our #ajax callbacks.
    $ajax_options = ['query' => [FormBuilderInterface::AJAX_FORM_REQUEST => TRUE]];
    if ($embedded) {
      $ajax_options['query']['embedded'] = 1;
    }
    if ($node instanceof \Drupal\flat_deposit\Entity\FlatBundleInterface) {
      $form['#flat_bundle'] = $node;
      $form['#embedded_in_flat_browser'] = $embedded;
    }

    $triggeringElement = $form_state->getTriggeringElement();

    // @FIXME
    // drupal_set_title() has been removed. There are now a few ways to set the title
    // dynamically, depending on the situation.
    //
    //
    // @see https://www.drupal.org/node/2067859
    // drupal_set_title(t('Add Collection'));


    // Set selected profile as this is updated on every AJAX request

    if ($form_state->hasValue(['select_profile_name'])) {
      $form_state->set(['selected'], $form_state->getValue(['select_profile_name']));
    }

    // unset saved 'ajax_select' value if the ajax_select-button is unselected, the saved value of this button is empty and no button has been clicked
    if (!$form_state->hasValue(['select_profile_name']) && !empty($form_state->get(['selected'])) && null === $triggeringElement) {
      $form_state->set(['selected'], '');
    }

    // get all available form template files
    \Drupal::moduleHandler()->loadInclude('flat_deposit', 'inc', 'Helpers/CMDI/FormBuilder/class.FormBuilder');
    $available_profiles = \FormBuilder::getAvailableTemplates('flat_bundle');

    // Add option to import a external file
    $available_profiles['Import'] = 'I want to upload a CMDI metadata file';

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
    if ($ajax_url) {
      $form['trigger']['select_profile_name']['#ajax']['url'] = $ajax_url;
      $form['trigger']['select_profile_name']['#ajax']['options'] = $ajax_options;
    }
    if ($form_state->has(['selected'])) {
      $form['trigger']['select_profile_name']['#default_value'] = $form_state->get(['selected']);
    }

    $form['cmdi_file'] = [
      '#type' => 'file',
      '#title' => t('Choose a file'),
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

    $form['template_container'] = [
      '#type' => 'container',
      '#tree' => TRUE,
      '#attributes' => [
        'id' => [
          'template-form'
        ]
      ],
    ];

    // attach hidden data
    $form['data'] = [
      '#type' => 'value',
      '#value' => [
        'fid' => 'entity:node/10:en', //$fedoraObject->id
      ],
    ];

    $form['Submit'] = [
      '#type' => 'submit',
      '#name' => 'submit',
      '#value' => t('Submit'),
    ];
    if ($embedded && $ajax_url) {
      $form['Submit']['#ajax'] = [
        'callback' => [$this, 'submitMetadataAjax'],
        'wrapper' => 'flat-browser-bundle-pane',
        'effect' => 'fade',
        'url' => $ajax_url,
        'options' => $ajax_options,
      ];
    }

    //********************************************************************
    // Generate profile specific form render array and attach to container
    //********************************************************************

    // load template if selected
    \CmdiPresetManager::load($form_state);

    // adding modal component to form
    $form['flat_modal'] = \CmdiPresetManager::modal();

    // adding save cmdi template feature
    $saved = \CmdiPresetManager::save($form_state);

    // \Drupal::logger('flat_deposit')->notice('<pre><code>' . var_export($form_state->get(['selected']), true) . '</code></pre>');
    // var_dump($form_state->get(['selected']));
    if ($form_state->has(['selected']) && $form_state->get(['selected']) != 'Import' && $form_state->get(['selected']) != '') {

      $templateName = $form_state->get(['selected']);
      $parent = $node instanceof \Drupal\flat_deposit\Entity\FlatBundleInterface ? $node->getParentNode() : NULL;
      $inheritedData = ParentCmdiDefaults::load($parent, $templateName);
      $formBuilder = new \FormBuilder($node);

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

      // The add/remove-value and load/save-preset buttons FormBuilder
      // generates inside these elements have the same missing-url problem as
      // select_profile_name above: they're built without any knowledge of
      // this form's route, so pin them here too.
      if ($ajax_url) {
        static::pinNestedAjaxUrls($form['template_container']['elements'], $ajax_url, $ajax_options);
      }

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
    $node = $form['#flat_bundle'] ?? \Drupal::routeMatch()->getParameter('flat_bundle');
    $title = $node->get('title')->value;
    $collection = $node->get('flat_parent_title')->value;
    // A running DoorKeeper job reads the frozen bundle; its metadata must not
    // change until the job has settled.
    if ($node->isLockedForChanges()) {
      $form_state->setErrorByName('error', t('The bundle is being validated or archived, or awaits review by the archive staff. Its metadata cannot be changed now.'));
      return $form;
    }
    // The staging directory always belongs to the bundle owner (not the
    // free-text owner field, which only goes into the CMDI record).
    try {
      $export_dir = StagingPath::bundleMetadataDirectory($node);
    }
    catch (UnsafeStagingPathException $exception) {
      $form_state->setErrorByName('error', $exception->getMessage());
      return $form;
    }
    $cmdiFile = $export_dir . '/' . $profile . '_' . uniqid() . '.cmdi';
    $form_state->setValue(['cmdiFile'], $cmdiFile);

    $fid = $form_state->getValue(['data', 'fid']);
    // The Drupal node id of the parent collection, for sibling-title lookups
    // (formerly a Tuque query keyed by Fedora PID).
    $parent_nid = $node->hasField('flat_parent') && !$node->get('flat_parent')->isEmpty()
      ? (int) $node->get('flat_parent')->target_id
      : NULL;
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
        // For all not imported cases
      case $selected != 'Import':
        //*******************//
        // Title Validations //
        //*******************//
        $title = $form_state->getValue(['template_container', 'elements', 'title_field', 0]);

        // 1. Validate that no other collection at same collection with very similar name exists
        // TODO rewrite this to check directly form Drupal rather than flat tuque
        $values = $parent_nid ? FlatUtils::getChildrenTitles($parent_nid) : [];

        if ($values === false) {
          $form_state->setErrorByName('title', t('Unable to validate that bundle name is unique at this location'));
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
        // Check whether CMDI file has an allowed CMDI bundle profile
        $type = $cmdi->getCmdiProfileType();
        if ($type !== 'bundle') {
          $form_state->setErrorByName('cmdi_file', t('Your uploaded CMDI file has a profile that is not accepted as a Bundle profile. See the deposit manual for more information about accepted CMDI profiles.'));
          return $form;
        }

        // Check that no other collection/bundle exists at this level with same or very similar name
        // TODO rewrite this to check directly form Drupal rather than flat tuque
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
          $form_state->setErrorByName('cmdi_file', t('Unable to read the bundle name from your uploaded CMDI file'));
          return $form;
        }

        if ($values === false) {
          $form_state->setErrorByName('cmdi_file', t('Unable to validate that bundle name is unique at this location'));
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
  }

  public function selectProfileNameAjaxCallback(array &$form, FormStateInterface $form_state, Request $request)
  {
    return $form['template_container'];
  }

  /**
   * Pins the #ajax url on every nested element that has one, recursively.
   *
   * FormBuilder/FormComponent generate the CMDI template's add/remove-value
   * and load/save-preset buttons without any knowledge of the enclosing
   * form's route, so they rely on Drupal's default of deriving the AJAX
   * target from the current request's route. That default is wrong whenever
   * this form is embedded via another form's AJAX callback (see
   * BundleActionsBlockForm::openMetadataFormAjax), so pin it explicitly here
   * instead of threading routing context down through those helper classes.
   */
  private static function pinNestedAjaxUrls(array &$elements, Url $url, array $options)
  {
    foreach ($elements as &$element) {
      if (!is_array($element)) {
        continue;
      }
      if (isset($element['#ajax']) && is_array($element['#ajax']) && !isset($element['#ajax']['url'])) {
        $element['#ajax']['url'] = $url;
        $element['#ajax']['options'] = $options;
      }
      static::pinNestedAjaxUrls($element, $url, $options);
    }
  }

  public function submitMetadataAjax(array &$form, FormStateInterface $form_state)
  {
    if ($form_state->hasAnyErrors()) {
      return [
        '#type' => 'container',
        '#attributes' => ['id' => 'flat-browser-bundle-pane'],
        'metadata_form' => $form,
      ];
    }

    return BundleMetadataAjaxHelper::buildBundlePane($form['#flat_bundle']);
  }

  public function submitForm(array &$form, FormStateInterface $form_state)
  {

    $node = $form['#flat_bundle'] ?? \Drupal::routeMatch()->getParameter('flat_bundle');
    $nid = $node->id();
    $title = $node->get('title')->value;

    $new_file = File::create([
      'filename' => 'record.cmdi',
      'uri' => $form_state->getValue('cmdiFile'),
      'status' => 1,
      'filemime' => 'application/x-cmdi+xml',
      'display' => '1',
      'description' => '',
    ]);

    $new_file->setPermanent();
    $new_file->save();
    $new_file_id = $new_file->id();

    // for some unknown reason flat_location and flat_original_path are messed up by attaching the newly created cmdi file, so we need to restore it
    // TODO check if still needed
    //$flat_location_original = $node->flat_location->value();
    //$flat_original_path_original = $node->flat_original_path->value();

    $node->set('flat_cmdi_file', ['target_id' => $new_file_id]);
    $node->save();

    \Drupal::messenger()->addMessage(t('Metadata for bundle %title has been saved', [
      '%title' => $title
    ]));

    if (!empty($form['#embedded_in_flat_browser'])
      && \Drupal::request()->query->get('_wrapper_format') === 'drupal_ajax') {
      $form_state->setRebuild();
    }
    else {
      $form_state->setRedirect('entity.flat_bundle.canonical', ['flat_bundle' => $nid]);
    }
  }
}
