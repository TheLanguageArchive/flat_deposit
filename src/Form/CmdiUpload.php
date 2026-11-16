<?php

namespace Drupal\flat_deposit\Form;

use Drupal\file\FileInterface;

/**
 * Saves a CMDI file uploaded through a plain 'file' form element.
 */
final class CmdiUpload {

  /**
   * Validators for an uploaded CMDI file.
   *
   * Drupal 11 validators are constraint plugins. The procedural
   * 'file_validate_extensions' callback was removed and makes
   * file_save_upload() throw (HTTP 500).
   */
  public const VALIDATORS = ['FileExtension' => ['extensions' => 'cmdi']];

  /**
   * Returns the saved (temporary) file, or NULL if none or invalid.
   *
   * Validation errors are reported through the messenger by core.
   */
  public static function save(string $field_name): ?FileInterface {
    // Delta 0 returns the single file entity (or FALSE/NULL) instead of the
    // array of all uploads for this element.
    $file = file_save_upload($field_name, self::VALIDATORS, FALSE, 0);
    return $file instanceof FileInterface ? $file : NULL;
  }

}
