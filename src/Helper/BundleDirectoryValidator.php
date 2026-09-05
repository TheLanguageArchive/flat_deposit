<?php

namespace Drupal\flat_deposit\Helper;

use Drupal\Core\Form\FormStateInterface;
use Drupal\flat_deposit\Entity\FlatBundleInterface;

/**
 * Runs pre-flight checks on a directory chosen as a bundle's data source.
 *
 * Shared by FlatBundleForm and the source-specific submodules
 * (flat_workspaces, flat_nextcloud) so all bundle-creation paths use one set
 * of rules: no duplicate directory across bundles, no subfolders, filename
 * regex, allowed extensions, max file count, max per-file size.
 */
class BundleDirectoryValidator {

  /**
   * Validates a chosen directory URI and sets form errors on failure.
   *
   * @param string $directory_uri
   *   Stream-wrapper URI selected in the form (external://..., local://...,
   *   nextcloud://...).
   * @param \Drupal\flat_deposit\Entity\FlatBundleInterface $entity
   *   The bundle being created or edited — used to exclude itself when
   *   checking whether the directory is already in use.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   Errors are set on the widget name given by $error_element.
   * @param string $error_element
   *   Form-state name to attach validation errors to.
   */
  public static function validate(
    string $directory_uri,
    FlatBundleInterface $entity,
    FormStateInterface $form_state,
    string $error_element,
  ): void {
    // Reject a directory that is already the source of another bundle.
    $storage = \Drupal::entityTypeManager()->getStorage('flat_bundle');
    $query = $storage->getQuery()
      ->condition('flat_original_path', $directory_uri)
      ->accessCheck(FALSE);
    if (!$entity->isNew()) {
      $query->condition('id', $entity->id(), '<>');
    }
    if ((int) $query->count()->execute() > 0) {
      $form_state->setErrorByName($error_element, t('This directory is already used by another bundle. Please choose a different folder.'));
      return;
    }

    $file_system = \Drupal::service('file_system');
    $realpath = $file_system->realpath($directory_uri);
    if (!$realpath || !is_dir($realpath)) {
      $form_state->setErrorByName($error_element, t('The selected directory could not be read.'));
      return;
    }

    // Reject any nested subfolder — the ingest workflow only handles a flat
    // list of files under the bundle directory.
    foreach (new \DirectoryIterator($realpath) as $item) {
      if ($item->isDot() || $item->isLink()) {
        continue;
      }
      if ($item->isDir()) {
        $form_state->setErrorByName($error_element, t('The selected folder contains subfolders. Only files at the top level are allowed.'));
        return;
      }
    }

    $ingest = \Drupal::config('flat_deposit.settings')->get('flat_deposit_ingest_service') ?? [];
    $max_files = (int) ($ingest['max_ingest_files'] ?? 0);
    $max_size_gb = (float) ($ingest['max_file_size'] ?? 0);
    $max_size_bytes = (int) ($max_size_gb * 1073741824);
    $allowed_extensions = array_map('trim', explode(',', (string) ($ingest['allowed_extensions'] ?? '')));
    $filename_pattern = '/^[\da-zA-Z][\da-zA-Z\._\-]+$/';

    $files = $file_system->scanDirectory($realpath, '/.*/', ['recurse' => FALSE]);
    $file_count = count($files);

    if ($max_files > 0 && $file_count > $max_files) {
      $form_state->setErrorByName($error_element, t('The selected folder contains too many files (@count). The maximum is @max.', [
        '@count' => $file_count,
        '@max' => $max_files,
      ]));
    }

    $invalid_names = [];
    $invalid_extensions = [];
    $too_large = [];
    foreach ($files as $file) {
      $name = basename($file->uri);
      $extension = pathinfo($file->uri, PATHINFO_EXTENSION);
      if (!preg_match($filename_pattern, $name)) {
        $invalid_names[] = $name;
      }
      if ($allowed_extensions && !in_array($extension, $allowed_extensions, TRUE)) {
        $invalid_extensions[] = $name;
      }
      if ($max_size_bytes > 0) {
        $size = @filesize($file->uri);
        if ($size !== FALSE && $size > $max_size_bytes) {
          $too_large[] = $name;
        }
      }
    }

    if ($invalid_names) {
      $form_state->setErrorByName($error_element, t('These files have disallowed characters in their name: @list.', [
        '@list' => implode(', ', $invalid_names),
      ]));
    }
    if ($invalid_extensions) {
      $form_state->setErrorByName($error_element, t('These files have a disallowed extension: @list.', [
        '@list' => implode(', ', $invalid_extensions),
      ]));
    }
    if ($too_large) {
      $form_state->setErrorByName($error_element, t('These files exceed the maximum size of @max GB: @list.', [
        '@max' => $max_size_gb,
        '@list' => implode(', ', $too_large),
      ]));
    }
  }

}
