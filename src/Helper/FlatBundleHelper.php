<?php

namespace Drupal\flat_deposit\Helper;

use Drupal\Core\File\FileSystemInterface;
use Drupal\flat_deposit\Entity\FlatBundle;
use Drupal\flat_deposit\Entity\FlatBundleInterface;
use Drupal\file\Entity\File;

/**
 * Naming validation and staging-data moves for flat_bundle entities.
 *
 * Replaces the former global \FlatBundle class from inc/class.FlatBundle.inc.
 */
class FlatBundleHelper
{

    /**
     * Loads the latest active update staging entity for an archived bundle.
     */
    public static function getActiveUpdateForFid(string $fid): ?FlatBundleInterface
    {
        if ($fid === '') {
            return NULL;
        }

        $ids = \Drupal::entityQuery('flat_bundle')
            ->accessCheck(FALSE)
            ->condition('flat_type', 'update')
            ->condition('flat_fid', $fid)
            ->condition('flat_bundle_status', FlatBundle::STATUS_ARCHIVED, '<>')
            ->sort('changed', 'DESC')
            ->range(0, 1)
            ->execute();

        $id = reset($ids);
        $bundle = $id ? \Drupal::entityTypeManager()->getStorage('flat_bundle')->load($id) : NULL;
        return $bundle instanceof FlatBundleInterface ? $bundle : NULL;
    }

    /**
     * Checks whether an archived bundle already has an update staging entity.
     */
    public static function hasActiveUpdateForFid(string $fid): bool
    {
        return self::getActiveUpdateForFid($fid) !== NULL;
    }

    /**
     * Checks that a bundle name is unique among staging bundles for a parent.
     *
     * @param int|string $parent_nid
     *   Drupal node ID of the parent collection.
     * @param string $bundle_name
     *   Proposed bundle title.
     * @param int|string|null $entity_id
     *   Current staging entity ID to exclude when editing.
     *
     * @return bool
     *   TRUE when no other staging bundle under this parent has that title.
     */
    public static function checkUniquenessNaming($parent_nid, string $bundle_name, $entity_id = NULL): bool
    {
        if (!$parent_nid) {
            return TRUE;
        }

        $storage = \Drupal::entityTypeManager()->getStorage('flat_bundle');
        $ids = $storage->getQuery()
            ->accessCheck(FALSE)
            ->condition('flat_parent', $parent_nid)
            ->execute();

        foreach ($storage->loadMultiple($ids) as $bundle) {
            if ($entity_id !== NULL && (string) $bundle->id() === (string) $entity_id) {
                continue;
            }
            if (strcasecmp((string) $bundle->label(), $bundle_name) === 0) {
                return FALSE;
            }
        }
        return TRUE;
    }

    /** Deletion-only updates have no data source to freeze or restore. */
    public static function isFolderlessUpdate($node): bool
    {
        return $node->get('flat_type')->value === 'update'
            && !$node->get('flat_location')->value
            && !$node->get('flat_original_path')->value;
    }

    /** Restores frozen validation inputs, preserving the location after each move. */
    public static function restoreValidationInputs($bundle): void
    {
        if (str_starts_with((string) $bundle->get('flat_location')->value, 'freeze://')) {
            $location = self::moveBundleData($bundle, 'data', 'unfreeze');
            if (!$location) {
                throw new FlatBundleException('Could not restore frozen bundle resources to their original directory.');
            }
            $bundle->set('flat_location', $location)->save();
        }

        $file_id = $bundle->get('flat_cmdi_file')->target_id;
        if ($file_id) {
            $file = File::load($file_id);
            if (!$file) {
                throw new FlatBundleException('The staged CMDI file record is missing.');
            }
            if (str_starts_with($file->getFileUri(), 'freeze://')
                && !self::moveBundleData($bundle, 'metadata', 'unfreeze')) {
                throw new FlatBundleException('Could not restore frozen bundle metadata to its original directory.');
            }
        }
    }

    /**
     * Moves bundle data and meta data to new location. This can be a different collection or the freeze location
     *
     * @param \Drupal\flat_deposit\Entity\FlatBundleInterface $node the flat_bundle staging entity.
     *
     * @param string $data_type type of data to be moved: 'metadata' or 'data'.
     *
     * @param string $move_direction Direction in which data will be moved. Allowed values are: 'freeze' and 'unfreeze'
     *
     * @return bool|string|null new location, false on failure, or NULL for a folderless update
     */
    public static function moveBundleData($node, $data_type, $move_direction)
    {
        try {
            self::validate_node($node);
            if ($data_type === 'data' && self::isFolderlessUpdate($node)) {
                return NULL;
            }
            $source_location = self::set_original_location($node, $data_type);
            self::validate_source($node, $source_location, $data_type);
            $target_location = self::set_target_location($node, $data_type, $move_direction);
            self::validate_target($node, $data_type, $source_location, $target_location);
            if ($move_direction === 'freeze') {
                self::validate_naming($node);
            }
            $new_location = self::move_data($node, $data_type, $source_location, $target_location);
        } catch (FlatBundleException $exception) {
            trigger_error($exception->getMessage(), E_USER_WARNING);
            return FALSE;
        }
        return $new_location;
    }

    /**
     * Validates if bundle or collection with the same name already exists for the parent
     *
     * @param $node
     */
    public static function validate_naming($node)
    {
        $title = $node->getTitle();

        $parent_node = $node->get('flat_parent')->entity;
        if (!$parent_node) {
            return;
        }
        // getChildrenTitles() follows Drupal's field_member_of entity
        // reference, so it requires the parent node ID rather than the
        // unrelated Fedora identifier stored in field_fid/flat_fid.
        // An update retains the archived bundle's name. Exclude only that
        // bundle by its exact Fedora ID; other siblings still reserve theirs.
        $exclude_fid = $node->get('flat_type')->value === 'update'
            ? (string) $node->get('flat_fid')->value
            : NULL;
        $values = FlatUtils::getChildrenTitles($parent_node->id(), $exclude_fid);
        if ($values === FALSE) {
            throw new FlatBundleException('Unable to validate bundle-name uniqueness at this location.');
        }

        if (in_array(strtoupper($title), array_unique(array_map('strtoupper', $values)))) {
            throw new FlatBundleException("A collection or bundle with the same or very similar name already exists at this location in the archive. Please use a different name.");
        }
    }

    public static function validate_node($node)
    {
        if ($node->getEntityTypeId() != 'flat_bundle') {
            throw new FlatBundleException("Wrong entity type for data move");
        }
    }

    public static function set_original_location($node, $data_type)
    {
        if ($data_type == 'metadata') {
            $cmdi = $node->get('flat_cmdi_file')->target_id;
            if ($cmdi) {
                $cmdi_file = File::load($cmdi);
                $original_location = $cmdi_file->getFileUri();
            }
        } else {
            $original_location = $node->get('flat_location')->value;
        }
        return $original_location;
    }

    // generate new target path
    public static function set_target_location($node, $data_type, $move_direction)
    {
        if ($data_type == 'metadata') {
            if ($move_direction == 'freeze') {
                $new_location = 'freeze://metadata/' . $node->id() . '/record.cmdi';
            }
            else {
                // Return CMDI metadata to the directory it occupied before
                // validation. This preserves the owner/collection/bundle
                // staging layout and avoids creating orphaned ID directories.
                $owner = $node->getOwner();
                $collection = $node->get('flat_parent_title')->value;
                if (!$owner || !$collection) {
                    throw new FlatBundleException('Unable to determine the original metadata location');
                }
                // Throws (a FlatBundleException) for names that would leave
                // the bundle's own directory.
                $new_location = StagingPath::bundleMetadataDirectory($node) . '/record.cmdi';
            }

            // data handling
        } else {
            if ($move_direction == 'freeze') {

                // freeze location is standard the same for all
                $base = 'freeze://data';
                $new_location = $base . '/' . $node->id();
            } else {

                // Put staged resources back where they came from, regardless
                // of whether that source is local, cloud, or external. The
                // previous special case for "external" incorrectly moved data
                // into external://{bundle_id} and orphaned the configured
                // original directory.
                $original_location = $node->get('flat_original_path')->value;
                if ($original_location) {
                    $new_location = $original_location;
                }
                else {
                    $base = 'external://';
                    $new_location = $base . '/' . $node->id();
                }
            }
        }

        return $new_location;
    }

    public static function validate_source($node, $dir, $data_type)
    {
        $source = $node->get('flat_source')->value;

        if ($source == 'local' && $data_type == 'data') {

            // todo implement validation via flat_workspaces

        } else {

            // Validate that the files' original location is correct
            if (!file_exists($dir)) {
                throw new FlatBundleException("Source directory does not exist");
            }
        }
    }

    public static function validate_target($node, $data_type, $source_location, $target_location)
    {
        $source_path_elements = array_filter(explode('/', $source_location));
        $target_path_elements = array_filter(explode('/', $target_location));

        if (empty(array_diff($source_path_elements, $target_path_elements))) {

            // do nothing if data stays at same location (e.g. MPI_workspace data when collection is changed)

        } else {

            // check that target path/file is not existing
            if (file_exists($target_location)) {
                throw new FlatBundleException("Target location already exists");
            }

            // check that target path/file can be placed within parent directory
            $collection_dir = dirname($target_location);

            if (!file_exists($collection_dir)) {

                $check = \Drupal::service("file_system")->mkdir($collection_dir, NULL, TRUE);

                if (!$check) {
                    throw new FlatBundleException("Unable to create folder at target original_location");
                }
            }

            if ($node->get('flat_source')->value != 'local') {

                if (!is_writable($collection_dir)) {
                    throw new FlatBundleException("Unable to write at target location");
                }
            }
        }
    }

    public static function move_data($node, $data_type, $source_location, $target_location)
    {
        //bypass move if source and target are identical
        $source_path_elements = array_filter(explode('/', $source_location));
        $target_path_elements = array_filter(explode('/', $target_location));

        // do nothing if data stays at same location (e.g. MPI_workspace data when collection is changed)
        if (empty(array_diff($source_path_elements, $target_path_elements))) {
            return $target_location;
        }

        if ($data_type == 'metadata') {

            $cmdi = $node->get('flat_cmdi_file')->target_id;
            if ($cmdi) {
                $cmdi_file = File::load($cmdi);
                $original_metadata_uri = $cmdi_file->getFileUri();
            }

            $new_file = \Drupal::service('file_system')->move($original_metadata_uri, $target_location, FileSystemInterface::EXISTS_REPLACE);

            if (!$new_file) {
                throw new FlatBundleException("Unable to move metadata to new target original_location");
            }

            $cmdi_file->setFileuri($target_location);
            $cmdi_file->save();

            if (self::is_dir_empty($original_metadata_uri)) {
                \Drupal::service('file_system')->rmdir($original_metadata_uri);
            }
        } else {

            \Drupal::service('file_system')
                ->move($source_location, $target_location, FileSystemInterface::EXISTS_REPLACE);

            // hook for additional actions after move
            \Drupal::moduleHandler()->invokeAll('data_move_actions', [$source_location, $target_location]);

            if (!file_exists($target_location)) {
                throw new FlatBundleException("Unable to move data to freeze original_location");
            }
        }

        return $target_location;
    }

    public static function is_dir_empty($dir)
    {
        if (!is_readable($dir)) {
            return NULL;
        }
        if (!is_dir($dir)) {
            return NULL;
        }
        return (count(scandir($dir)) == 2);
    }
}
