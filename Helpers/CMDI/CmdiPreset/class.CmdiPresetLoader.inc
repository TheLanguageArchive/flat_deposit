<?php

use Drupal\Core\Form\FormStateInterface;
use Drupal\Component\Utility\NestedArray;

class CmdiPresetLoader
{
    public static function getLoadedBlock($id)
    {
        $user = \Drupal::currentUser();
        $row = \CmdiPresetDb::fetch($id, $user->id());

        if (false === $row) {

            // preset not found
            return false;
        }

        $block = json_decode($row['block'], true);

        if (null === $block) {

            // json could not be decoded
            return false;
        }

        return $block;
    }

    public static function load(FormStateInterface $form_state)
    {
        $triggeringElement = $form_state->getTriggeringElement();

        $isSubmitted = null !== $triggeringElement && $triggeringElement['#ajax']['callback'] && $triggeringElement['#ajax']['callback'] === 'flat_cmdi_presets_ajax_load_callback';

        if (false === $isSubmitted) {
            return false;
        }

        $id = (int)$triggeringElement['#value'];
        $target_tree = $triggeringElement['#cmdi_tree'];
        $block = static::getLoadedBlock($id);
        if (false !== $block) {

            // The submitted form values have already been populated by the time
            // this AJAX rebuild reaches the form builder. Updating only the raw
            // user input therefore leaves the old values in place when Drupal
            // renders the rebuilt fields. Keep both representations in sync.
            $input = $form_state->getUserInput() ?? [];
            NestedArray::setValue($input['template_container']['elements'], $target_tree, $block['state']);
            $form_state->setUserInput($input);

            $values = $form_state->getValues();
            NestedArray::setValue($values['template_container']['elements'], $target_tree, $block['state']);
            $form_state->setValues($values);

            // FormBuilder constructs a fresh render array after this method has
            // run. Remember the saved state so it can be applied to that array
            // once it exists (see applyLoadedPreset()).
            $form_state->set(['flat_cmdi_presets', 'loaded'], [
                'tree' => $target_tree,
                'state' => $block['state'],
            ]);
            if (null !== $block['pressed']) {

                // create pressedButtons form state if it doesn't exist
                if (!$form_state->has(['pressedButtons', 'template_container', 'elements'])) {
                    $form_state->set(['pressedButtons', 'template_container', 'elements'], []);
                }

                $pressedButtons = $form_state->get(['pressedButtons', 'template_container', 'elements']);

                // create pressedButtons tree in form state pressedButtons for saved block
                NestedArray::setValue($pressedButtons, $target_tree, $block['pressed']);
                $form_state->set(['pressedButtons', 'template_container', 'elements'], $pressedButtons);
            }
        }
    }

    /**
     * Applies a loaded preset to the newly generated CMDI render array.
     */
    public static function applyLoadedPreset(array &$elements, FormStateInterface $form_state)
    {
        $loaded = $form_state->get(['flat_cmdi_presets', 'loaded']);
        if (!is_array($loaded) || empty($loaded['tree']) || !array_key_exists('state', $loaded)) {
            return;
        }
        // The preset belongs to this rebuild only. Keeping it in cached form
        // state would replay it over edits made on later AJAX requests.
        $form_state->set(['flat_cmdi_presets', 'loaded'], null);

        $exists = false;
        $target = &NestedArray::getValue($elements, $loaded['tree'], $exists);
        if (!$exists) {
            return;
        }

        static::applyValues($target, $loaded['state']);
    }

    /**
     * Supplies preset defaults without locking fields in the cached form.
     */
    private static function applyValues(array &$element, $state)
    {
        // Structural elements have a #type too, but their children carry the
        // actual values. Applying #value to a fieldset prevents Drupal from
        // rendering those children during an AJAX replacement.
        $container_types = ['fieldset', 'container', 'details'];
        if (isset($element['#type']) && !in_array($element['#type'], $container_types, true)) {
            // load() also updates raw input, which Drupal processes after this
            // rebuild. A #value here would be cached and override later edits.
            $element['#default_value'] = $state;
            return;
        }

        if (!is_array($state)) {
            return;
        }

        foreach ($state as $key => $value) {
            if (isset($element[$key]) && is_array($element[$key])) {
                static::applyValues($element[$key], $value);
            }
        }
    }
}
