<?php

namespace Drupal\flat_deposit\Helper;

use Drupal\file\Entity\File;
use Drupal\flat_deposit\Entity\FlatBundle;

/**
 * Pre-flight checks and ingest dispatch for the bundle actions form.
 *
 * Replaces the former procedural functions from
 * inc/flat_bundle_action_helpers.inc; method names are kept identical to the
 * old function names.
 */
class BundleActionHelper
{

    public static function parent_is_known($nid)
    {
        $node = \Drupal::entityTypeManager()->getStorage('flat_bundle')->load($nid);

        if ($node !== false and $node->getEntityTypeId() == 'flat_bundle') {

            $parent_nid = (int) $node->get('flat_parent')->target_id > 0 ? true : false;
        } else {

            $parent_nid = false;
        }

        return $parent_nid;
    }

    public static function has_cmdi($nid)
    {
        $node = \Drupal::entityTypeManager()->getStorage('flat_bundle')->load($nid);

        $has_cmdi = !$node->get('flat_cmdi_file') ? FALSE : TRUE;

        return $has_cmdi;
    }

    public static function is_valid_xml($nid, $has_cmdi)
    {
        if ($has_cmdi) {
            $node = \Drupal::entityTypeManager()->getStorage('flat_bundle')->load($nid);

            if ($node->hasField('flat_cmdi_file') && !$node->get('flat_cmdi_file')->isEmpty()) {
                $fid = $node->get('flat_cmdi_file')->target_id;
                $file = File::load($fid);
                $uri = $file?->getFileUri();
                // libxml URL-encodes spaces before opening stream-wrapper URIs,
                // so metadata:// paths containing collection or bundle names
                // with spaces are handed to the wrapper as non-existent %20
                // paths. Resolve the Drupal URI to a local path first.
                $path = $uri ? \Drupal::service('file_system')->realpath($uri) : FALSE;
                $xml = $path && is_file($path) ? @simplexml_load_file($path) : FALSE;

                $is_valid = !$xml ? false : true;
            } else {
                $is_valid = false;
            }
        } else {

            $is_valid = false;
        }

        return $is_valid;
    }

    public static function bundle_file_exists($nid)
    {
        $node = \Drupal::entityTypeManager()->getStorage('flat_bundle')->load($nid);
        if (FlatBundleHelper::isFolderlessUpdate($node)) {
            return TRUE;
        }
        $location = $node->hasField('flat_location') ? $node->get('flat_location')->value : NULL;

        $exists = FALSE;

        if ($location) {
            $exists = file_exists($location);
        }

        return $exists;
    }

    public static function bundle_new_files($nid)
    {
        $node = \Drupal::entityTypeManager()->getStorage('flat_bundle')->load($nid);

        $location = $node->hasField('flat_location') ? $node->get('flat_location')->value : NULL;

        $files = [];

        if ($location) {
            if (is_dir($location)) {
                $files = \Drupal::service('file_system')->scanDirectory($location, '/.*/', array('min_depth' => 0));
            }
        }

        return count($files) > 0;
    }

    public static function bundle_deleted_files($nid)
    {
        $node = \Drupal::entityTypeManager()->getStorage('flat_bundle')->load($nid);

        $deletedFiles = $node->hasField('flat_deleted_resources') ? $node->get('flat_deleted_resources')->value : NULL;

        return isset($deletedFiles) && $deletedFiles != '';
    }

    public static function bundle_max_files_exceeded($nid)
    {
        $node = \Drupal::entityTypeManager()->getStorage('flat_bundle')->load($nid);

        $location = $node->hasField('flat_location') ? $node->get('flat_location')->value : NULL;

        $new_files = [];

        if ($location) {
            if (file_exists($location)) {

                $new_files = array_diff(preg_grep('/^([^.])/', scandir($location)), array('..', '.'));
            }
        }

        $new_files_count = count($new_files);

        $existing_files = [];

        /*
        @TODO: count the files already in the archive once we know how to
        fetch the CMDI file from Fedora 6 (see git history of
        inc/flat_bundle_action_helpers.inc for the Fedora 3 implementation).
        */

        $existing_files_count = count($existing_files);

        $replaced_files = array_intersect($new_files, $existing_files);
        $replaced_files_count = count($replaced_files);

        $totalFiles = $new_files_count + $existing_files_count - $replaced_files_count;

        $max = \Drupal::config('flat_deposit.settings')->get('flat_deposit_ingest_service')['max_ingest_files'];

        return $totalFiles > $max;
    }

    public static function bundle_max_file_size_exceeded($nid)
    {
        $node = \Drupal::entityTypeManager()->getStorage('flat_bundle')->load($nid);

        $location = $node->hasField('flat_location') ? $node->get('flat_location')->value : NULL;

        $max_size = \Drupal::config('flat_deposit.settings')->get('flat_deposit_ingest_service')['max_file_size'];
        $max_size_bytes = ($max_size * 1073741824);

        $files = [];

        if ($location) {

            if (is_dir($location)) {
                $files = \Drupal::service('file_system')->scanDirectory($location, '/.*/', array('min_depth' => 0));
            }
        }

        $max_file_size_exceeded = [];
        foreach ($files as $file) {
            $path = $file->uri;
            $name = basename($path);
            $size = filesize($path);
            if ($size > $max_size_bytes) {
                $max_file_size_exceeded[] = $name;
            }
        }

        return !empty($max_file_size_exceeded) ? $max_file_size_exceeded : FALSE;
    }

    public static function bundle_invalid_file_names($nid)
    {
        $node = \Drupal::entityTypeManager()->getStorage('flat_bundle')->load($nid);

        $location = $node->hasField('flat_location') ? $node->get('flat_location')->value : NULL;

        $filename_pattern = '/^[\da-zA-Z][\da-zA-Z\._\-]+$/';

        $files = [];

        if ($location) {

            if (is_dir($location)) {
                $files = \Drupal::service('file_system')->scanDirectory($location, '/.*/', array('min_depth' => 0));
            }
        }

        $invalid_file_names = array();
        foreach ($files as $file) {
            $path = $file->uri;
            $name = basename($path);
            if (preg_match($filename_pattern, $name) == FALSE) {
                $invalid_file_names[] = $name;
            }
        }

        return !empty($invalid_file_names) ? $invalid_file_names : FALSE;
    }

    public static function bundle_invalid_file_extensions($nid)
    {
        $node = \Drupal::entityTypeManager()->getStorage('flat_bundle')->load($nid);

        $location = $node->hasField('flat_location') ? $node->get('flat_location')->value : NULL;

        $allowed_extensions = explode(', ', \Drupal::config('flat_deposit.settings')->get('flat_deposit_ingest_service')['allowed_extensions']);

        $files = [];

        if ($location) {

            if (is_dir($location)) {
                $files = \Drupal::service('file_system')->scanDirectory($location, '/.*/', array('min_depth' => 0));
            }
        }

        $invalid_file_extensions = [];
        foreach ($files as $file) {
            $path = $file->uri;
            $name = basename($path);
            $extension = pathinfo($path, PATHINFO_EXTENSION);
            if (!in_array($extension, $allowed_extensions)) {
                $invalid_file_extensions[] = $name;
            }
        }

        return !empty($invalid_file_extensions) ? $invalid_file_extensions : FALSE;
    }

    public static function bundle_has_subfolders($nid)
    {
        $node = \Drupal::entityTypeManager()->getStorage('flat_bundle')->load($nid);

        $location = $node->hasField('flat_location') ? $node->get('flat_location')->value : NULL;

        if ($location) {

            if (is_dir($location)) {
                $content = \Drupal::service('file_system')->scanDirectory($location, '/.*/', ['recurse' => FALSE]);
                if (!empty($content)) {
                    foreach ($content as $item) {
                        if (is_dir($item->uri)) {
                            return TRUE;
                        }
                    }
                }
            }
        }
    }

    /**
     * Checks whether any resourceproxy has a flatURI attribute, which means it
     * is referring to a file that is already archived.
     */
    public static function has_flat_uri($nid)
    {
        \Drupal::moduleHandler()->loadInclude('flat_deposit', 'inc', 'Helpers/CMDI/class.CmdiHandler');
        $node = \Drupal::entityTypeManager()->getStorage('flat_bundle')->load($nid);

        $cmdi = $node->hasField('flat_cmdi_file') ? $node->get('flat_cmdi_file')->target_id : NULL;
        if ($cmdi) {
            $cmdi_file = File::load($cmdi);
            $cmdi_file_uri = $cmdi_file->getFileUri();

            if (file_exists(\Drupal::service("file_system")->realpath($cmdi_file_uri))) {
                $cmd = @\CmdiHandler::simplexml_load_cmdi_file(\Drupal::service("file_system")->realpath($cmdi_file_uri));
            } else {
                return FALSE;
            }

            if ($cmd) {

                foreach ($cmd->children('cmd', true)->Resources->ResourceProxyList->ResourceProxy as $resource) {
                    $resourceref_attributes = $resource->children('cmd', true)->ResourceRef->attributes('lat', TRUE);
                    $fid = $resourceref_attributes['flatURI'];
                    if ($fid) {
                        return TRUE;
                    }
                }
            }
        }

        return FALSE;
    }

    /**
     * Checks whether there is a matching file in the selected bundle directory
     * for each of the resourceproxies in the CMDI.
     *
     * Only called for bundles without flatURI references (see has_flat_uri()).
     */
    public static function bundle_files_mismatch($nid)
    {
        \Drupal::moduleHandler()->loadInclude('flat_deposit', 'inc', 'Helpers/CMDI/class.CmdiHandler');
        $node = \Drupal::entityTypeManager()->getStorage('flat_bundle')->load($nid);

        $location = $node->hasField('flat_location') ? $node->get('flat_location')->value : NULL;

        $cmd = FALSE;
        $cmdi = $node->get('flat_cmdi_file')->target_id;
        if ($cmdi) {
            $cmdi_file = File::load($cmdi);
            $cmdi_file_uri = $cmdi_file->getFileUri();

            if (file_exists(\Drupal::service("file_system")->realpath($cmdi_file_uri))) {
                $cmd = @\CmdiHandler::simplexml_load_cmdi_file(\Drupal::service("file_system")->realpath($cmdi_file_uri));
            }
        }

        $new_files = [];

        if (file_exists($location)) {

            $new_files = array_diff(preg_grep('/^([^.])/', scandir($location)), array('..', '.'));
        }

        $existing_files = [];

        if ($cmd) {

            foreach ($cmd->children('cmd', true)->Resources->ResourceProxyList->ResourceProxy as $resource) {

                $resource_type = (string) $resource->children('cmd', true)->ResourceType;
                if ($resource_type == 'LandingPage' || $resource_type == 'searchpage') {
                    continue;
                }

                $resourceref_attributes = $resource->children('cmd', true)->ResourceRef->attributes('lat', TRUE);
                $localURI = $resourceref_attributes['localURI'];
                if ($localURI) {
                    $existing_files[] = basename($localURI);
                }
                // @TODO resolve archived resources (flatURI) via Fedora 6 once
                // available; the Fedora 3 lookup was removed (see git history).
            }
        }

        $files_mismatch = array_diff($existing_files, $new_files);

        return !empty($files_mismatch) ? $files_mismatch : FALSE;
    }

    /**
     * Whether the current user may validate or archive the bundle.
     *
     * The owner may; so may archive managers and administrators, matching
     * the check BundleIngestProcessor applies to the requesting user.
     * Permissions are checked by machine name (see flat_deposit.permissions.yml).
     */
    public static function user_has_permissions($nid)
    {
        $account = \Drupal::currentUser();
        $node = \Drupal::entityTypeManager()->getStorage('flat_bundle')->load($nid);
        if (!$node) {
            return FALSE;
        }

        return (int) $account->id() === (int) $node->getOwnerId()
            || $account->hasPermission('manage all flat deposit content')
            || $account->hasPermission('admin deposit module');
    }

    /**
     * Prepares a bundle and submits it to DoorKeeper immediately.
     */
    public static function send_request($nid, $action, $debug = FALSE)
    {
        $bundle = \Drupal::entityTypeManager()->getStorage('flat_bundle')->load($nid);
        if (!$bundle) {
            \Drupal::messenger()->addError(t('Unable to start bundle processing: the bundle no longer exists.'));
            return FALSE;
        }

        if (in_array($bundle->getStatus(), [
            FlatBundle::STATUS_VALIDATING,
            FlatBundle::STATUS_ARCHIVING,
            FlatBundle::STATUS_PROCESSING,
        ], TRUE)) {
            \Drupal::messenger()->addWarning(t('This bundle is already being processed.'));
            return FALSE;
        }

        $validate_only = (string) $action === 'Validate bundle';
        try {
            \Drupal::service('flat_deposit.bundle_ingest_processor')->schedule(
                (int) $nid,
                $validate_only,
                (int) \Drupal::currentUser()->id(),
            );
        }
        catch (\Throwable $exception) {
            \Drupal::logger('flat_deposit')->error('Unable to submit bundle @id to DoorKeeper: @message', [
                '@id' => $nid,
                '@message' => $exception->getMessage(),
            ]);
            \Drupal::messenger()->addError(t('Unable to start bundle processing: @message', [
                '@message' => $exception->getMessage(),
            ]));
            return FALSE;
        }

        return TRUE;
    }
}
