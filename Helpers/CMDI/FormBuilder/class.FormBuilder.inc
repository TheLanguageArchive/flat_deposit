<?php
spl_autoload_register('autoload_formbuilder');

function autoload_formbuilder($class)
{
    $classes = [
        'FormComponent',
        'FormComposite',
        'FormLeaf',
        'FormField',
        'CmdiModalBuilder',
        'CmdiPresetActionsBuilder',
        'CmdiPresetBuilder',
        'CmdiPresetRebuilder',
        'CmdiPresetSaveLoaded',
        'CmdiPresetLoader',
        'CmdiPresetSaver',
        'CmdiPresetDb',
        'CmdiPresetData',
        'CmdiPresetManager',
        'CmdiValueExtractor',
        'CmdiValueSyncer',
    ];
    if (!in_array(ltrim($class, '\\'), $classes, TRUE)) {
        return;
    }

    \Drupal::moduleHandler()->loadInclude('flat_deposit', 'inc', 'Helpers/CMDI/FormBuilder/class.FormComponent');
    \Drupal::moduleHandler()->loadInclude('flat_deposit', 'inc', 'Helpers/CMDI/FormBuilder/class.FormComposite');
    \Drupal::moduleHandler()->loadInclude('flat_deposit', 'inc', 'Helpers/CMDI/FormBuilder/class.FormLeaf');
    \Drupal::moduleHandler()->loadInclude('flat_deposit', 'inc', 'Helpers/CMDI/FormBuilder/class.FormField');
    \Drupal::moduleHandler()->loadInclude('flat_deposit', 'inc', 'Helpers/CMDI/CmdiPreset/class.CmdiModalBuilder');
    \Drupal::moduleHandler()->loadInclude('flat_deposit', 'inc', 'Helpers/CMDI/CmdiPreset/class.CmdiPresetActionsBuilder');
    \Drupal::moduleHandler()->loadInclude('flat_deposit', 'inc', 'Helpers/CMDI/CmdiPreset/class.CmdiPresetBuilder');
    \Drupal::moduleHandler()->loadInclude('flat_deposit', 'inc', 'Helpers/CMDI/CmdiPreset/class.CmdiPresetRebuilder');
    \Drupal::moduleHandler()->loadInclude('flat_deposit', 'inc', 'Helpers/CMDI/CmdiPreset/class.CmdiPresetSaveLoaded');
    \Drupal::moduleHandler()->loadInclude('flat_deposit', 'inc', 'Helpers/CMDI/CmdiPreset/class.CmdiPresetLoader');
    \Drupal::moduleHandler()->loadInclude('flat_deposit', 'inc', 'Helpers/CMDI/CmdiPreset/class.CmdiPresetSaver');
    \Drupal::moduleHandler()->loadInclude('flat_deposit', 'inc', 'Helpers/CMDI/CmdiPreset/class.CmdiPresetDb');
    \Drupal::moduleHandler()->loadInclude('flat_deposit', 'inc', 'Helpers/CMDI/CmdiPreset/class.CmdiPresetData');
    \Drupal::moduleHandler()->loadInclude('flat_deposit', 'inc', 'Helpers/CMDI/CmdiPreset/class.CmdiPresetManager');
    \Drupal::moduleHandler()->loadInclude('flat_deposit', 'inc', 'Helpers/CMDI/CmdiPreset/class.CmdiValueExtractor');
    \Drupal::moduleHandler()->loadInclude('flat_deposit', 'inc', 'Helpers/CMDI/CmdiPreset/class.CmdiValueSyncer');
}

use Drupal\Core\Form\FormStateInterface;
use Drupal\flat_deposit\Cmdi\ParentCmdiDefaults;

/**
 * Translates an xml form template into a drupal form
 */
class FormBuilder
{
    // Path containing xml form templates files for drupal form generation
    const FORM_TEMPLATES_PATH = __DIR__  . '/../FormTemplates/';


    /**
     * @var array A drupal form render array to be exported.
     */
    private $form = array();

    /**
     * @var array Nested array containing all template components as render arrays
     */
    private $formComponents = array();

    /**
     * @var array Nested array containing a render array with #type data
     */
    private $data = array();

    /**
     * @var either drupal MPI_Bundle node or IslandoraObject
     */

    private $node = null;

    /**
     * @var this contains selected cmdi profile template name
     */
    private $templateName = null;

    /**
     * Scans the cmdi2Drupal form path for profiles and returns profile names of a certain content type
     *
     * @param $content_type String drupal content type of the profile (e.g. flat_collection or flat_bundle)
     *
     * @return array associative array with file names
     */
    public static function getAvailableTemplates($content_type)
    {
        $templates = [];
        foreach (glob(self::FORM_TEMPLATES_PATH . "*.xml") as $filename) {
            $xml = simplexml_load_file($filename);
            $fileContentType = (string)$xml->header->content_type;

            if ($fileContentType === $content_type) {
                $template_names[] = (string)$xml->header->template_name;
                $template_descriptions[] = (string)$xml->header->template_description;
            }
        }
        return array_combine($template_names, $template_descriptions);
    }

    public static function checkTemplateItems($templateName)
    {

        $filename = self::FORM_TEMPLATES_PATH . $templateName . ".xml";

        $xml = simplexml_load_file($filename);
        $res = $xml->xpath('/profileToDrupal/items/item');
        if (empty($res)) {
            return "Chosen profile has no complete form template";
        }

        return TRUE;
    }

    /**
     * Template2FormParser constructor.
     */
    public function __construct($node)
    {
        $this->node = $node;
    }

    public static function getDataForTemplate($templateName)
    {
        $fName = self::FORM_TEMPLATES_PATH . $templateName . '.xml';
        $template = simplexml_load_file($fName);

        if (!$template) {
            return false;
        }

        $data = [];

        // loop through array to get core attributes of each element
        foreach ($template->data->children() as $key => $value) {
            $data[$key] = (string)$value;
        }

        return $data;
    }


    /**
     * Builds the form based on a template file.
     *
     * @param $templateName String Name of the template used to create the drupal form.
     *
     * @param $cmdi SimpleXMLElement An existing cmdi file with data to fill form fields with "default" values.
     *
     * @param $pressedButtons array associative array with aggregated button presses
     *
     * @param $inheritAll boolean Set to true will overwrite template attribute "inherited" and populate all form fields with data from data source
     *
     * @return boolean Success of operation.
     *
     */
    public function setForm($templateName, $cmdi = null, $pressedButtons = null, $inheritAll = false)
    {
        $fName = self::FORM_TEMPLATES_PATH . $templateName . '.xml';
        $template = simplexml_load_file($fName);

        if (!$template) {
            return false;
        }

        $dataNode = $inheritAll
            ? $this->getHeadNode($cmdi)
            : ParentCmdiDefaults::project($cmdi, $template);

        // TODO figure out how to do this from Drupal nodes rather than Fedora objects
        /*
        if ($this->node) {
            if ((get_class($this->node)) !== 'IslandoraFedoraObject') {
                $this->clearInheritedTitle($dataNode);
            }
        } */

        // adding this so profile can be referenced in CmdiPresetManager
        // for the CMDI Preset functionality
        $this->templateName = $templateName;

        $setComponets = $this->setFormComponents($template, $dataNode, $pressedButtons, $index = 0, $inheritAll);
        if (!$setComponets) {
            return false;
        }

        $this->setData($template);

        foreach ($this->formComponents as $key => $component) {
            $this->form[$key] = $component;
        }

        $this->form['data'] = $this->data;

        // Prefill the title field from the entity being edited, when there is
        // one. This must be the *self* node (the collection/bundle whose metadata
        // is being edited), passed explicitly by the caller to the constructor.
        //
        // Do NOT derive this from the global route match: on the add-collection
        // route the 'node' parameter is the PARENT collection, so prefilling from
        // it seeds a new child's title with the parent's title. Add forms pass
        // NULL here (no self yet) and correctly leave the title blank.
        if ($this->node instanceof \Drupal\Core\Entity\EntityInterface && $this->node->hasField('title')) {
            $this->form['title_field'][0]['#default_value'] = $this->node->get('title')->value;
        }

        return true;
    }

    /**
     * Puts form component and data together and exports
     *
     */
    public function getForm()
    {

        return $this->form;
    }


    private function clearInheritedTitle(&$dataNode)
    {
        if ($this->node == null) {
            return;
        }
        if (!empty($dataNode)) {
            if (!empty($dataNode->children('cmd', TRUE)->Name)) {
                $title = $dataNode->children('cmd', TRUE)->Name;
            } else {
                $title = $dataNode->children('cmd', TRUE)->Title;
            }

            if (isset($title[0])) {
                $title[0] = '';
            }
        }
    }


    /**
     * Creates nested form render arrays from form template.
     *
     *  Runs along xml tree of a xml template file to generate visible form fields.
     *
     * @param $template SimpleXMLElement A Drupal form template describing the layout of the form.
     *
     * @param $dataNode SimpleXMLElement Node of an existing Cmdi file with data to fill form fields with "default" values.
     *
     * @param $pressedButtons array Counts of button presses per component.
     *
     * @param int $index Indicates in which branch of the pressedButton array will be searched for counts.
     *
     * @param $inheritAll boolean Set to true will overwrite template attribute "inherited" and populate all form fields with data from data source
     *
     */
    private function setFormComponents($template, $dataNode = null, $pressedButtons = null, $index = 0, $inheritAll = false)
    {

        if (!isset($template->items)) {
            return false;
        }

        foreach ($template->items->item as $component) {
            $className = "Form" . (string)$component['type'];

            $numberElements = isset($component['minOccurrence']) ? (int)$component['minOccurrence'] : 0;
            $formComponent = new $className($numberElements);

            $nodeName = $formComponent->getFormKeyName($component);
            $formComponent->setCmdiProfile($this->templateName);
            $formComponent->setCmdiTree([$nodeName]);
            $formComponent->setFormComponent($component, $dataNode, $pressedButtons, $index, $inheritAll);
            $this->formComponents[$nodeName] = $formComponent->getFormComponent();
        }

        return true;
    }



    /**
     * Determines the position in cmdi to look for existing data
     * @param $cmdi CmdiHandler
     * @return head node of the cmdi components section
     */
    private function getHeadNode($cmdi)
    {

        if ($cmdi) {
            $name = $cmdi->getNameById();
            return $cmdi->children('cmd', true)->Components->{$name};
        }

        return null;
    }

    /**
     * Reads in 'data'-child of template to create an invisible form element in drupal with necessary data to process the form
     *
     * @param $template SimpleXMLElement Template file with 'data' child
     */
    private function setData($template)
    {
        $data = [];

        // loop through array to get core attributes of each element
        foreach ($template->data->children() as $key => $value) {
            $data[$key] = (string)$value;
        }

        $renderArray = array(
            '#type' => 'value',
            '#value' => $data,
        );

        $this->data = $renderArray;
    }

    /**
     * Transforms form_state 'clicked_button' value in aggregated data (i.e. associative array with '#name' property
     * as ID and #value-property as switch which action (i.e. add or substract)) to perform. Ass array is saved in form_state
     *
     * @param $form_state
     *
     */
    public function aggregatePressedButtons(FormStateInterface $form_state)
    {
        $triggeringElement = $form_state->getTriggeringElement();

        if (null === $triggeringElement || $triggeringElement['#type'] !== 'button') {
            return false;
        }

        // return if button has ignore flag set to true
        if (isset($triggeringElement['#flat_ignore_button']) && $triggeringElement['#flat_ignore_button'] === true) {
            return false;
        }

        if (!isset($triggeringElement['#componentid'])) {
            return false;
        }

        $componentId = $triggeringElement['#componentid'];
        // Labels are translated and may themselves contain "Add". Use the
        // structural action, with the parent key supporting cached old forms.
        $parents = $triggeringElement['#parents'];
        $action = $triggeringElement['#flat_cmdi_action'] ?? end($parents);
        if (!in_array($action, ['add', 'remove'], true)) {
            return false;
        }
        $isAddButton = $action === 'add';

        $pressedButtons = $form_state->get(['pressedButtons']);
        $pointer = &$pressedButtons;

        foreach ($parents as $key => $parent) {
            if ($parent === $componentId) {
                $pointer[$componentId]['base'] = isset($pointer[$componentId]['base']) ? $pointer[$componentId]['base'] :  0;
                $pointer = &$pointer[$componentId]['base'];
                break;
            }

            if (!isset($pointer[$parent])) {
                $pointer[$parent] = array();
            }

            $pointer = &$pointer[$parent];
        }

        // Get saved value or set to 0;

        if ($isAddButton) {
            $pointer = $pointer + 1;
        } else {
            $pointer = $pointer - 1;
        }

        $form_state->set(['pressedButtons'], $pressedButtons);
    }
}


/**
 * Ajax callback for the selected option fields.
 */
function select_profile_name_ajax_callback($form, &$form_state)
{
    return $form['template_container'];
}

/**
 * Ajax callback for click an add button
 */
function add_multival_to_cmdi_form_ajax($form, $form_state)
{
    return $form['template_container'];
}

/**
 * Ajax callback for click an remove button
 */
function remove_multival_from_cmdi_form_ajax($form, $form_state)
{
    return $form['template_container'];
}
