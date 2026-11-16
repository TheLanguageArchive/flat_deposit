<?php

namespace Drupal\flat_deposit\Form;

use Drupal\Core\Form\FormStateInterface;

/**
 * Validates CMDI form fields against schema-derived patterns.
 */
final class CmdiPatternValidator
{
    /**
     * Validates a form-template field against its XML Schema regular expression.
     */
    public static function validatePattern(array &$element, FormStateInterface $form_state, array &$complete_form): void
    {
        $value = trim((string) $element['#value']);
        if ($value === '') {
            return;
        }

        $pattern = $element['#flat_cmdi_pattern'];
        $regex = '~^(?:' . str_replace('~', '\\~', $pattern) . ')$~D';

        if (preg_match($regex, $value) !== 1) {
            $form_state->setError($element, $element['#flat_cmdi_validation_message']);
        }
    }
}
