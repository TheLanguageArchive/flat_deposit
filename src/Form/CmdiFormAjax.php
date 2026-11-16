<?php

namespace Drupal\flat_deposit\Form;

use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;

/** AJAX callbacks shared by generated CMDI metadata controls. */
final class CmdiFormAjax {

  /** Returns the rebuilt metadata fields after an Add or Remove action. */
  public static function updateTemplate(array &$form, FormStateInterface $form_state): array {
    return $form['template_container'];
  }

  /** Keeps nested controls on the editing route, including in embedded forms. */
  public static function pinUrls(array &$element, Url $url, array $options): void {
    if (isset($element['#ajax']) && !isset($element['#ajax']['url'])) {
      $element['#ajax']['url'] = $url;
      $element['#ajax']['options'] = $options;
    }
    foreach ($element as $key => &$child) {
      if (is_array($child) && !str_starts_with((string) $key, '#')) {
        static::pinUrls($child, $url, $options);
      }
    }
  }
}
