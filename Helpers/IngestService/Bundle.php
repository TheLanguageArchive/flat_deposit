<?php

//include_once drupal_get_path('module', 'flat_deposit') . '/Helpers/IngestService/SIP.php';
\Drupal::moduleHandler()->loadInclude('flat_deposit', 'php', 'Helpers/IngestService/SIP');

use Drupal\file\Entity\File;
use Drupal\flat_deposit\Entity\FlatBundle;
use Drupal\flat_deposit\Entity\FlatReport;
use Drupal\flat_deposit\Helper\FlatBundleHelper;

class Bundle extends SIP
{
    // the flat_bundle staging entity containing most of the important information
    protected $node;

    /**
     * Set up function for bundle ingest; also validates provided input.
     *
     * @param array $info  array of configuration parameters necessary for successful processing of a bundle
     *
     * The array requires following parameters:
     *
     * 'loggedin_user': the user ID of the user doing the ingest
     * 'nid' : the node id of the bundle to ingest
     *
     * @return bool
     *
     * @throws IngestServiceException
     */
    public function init($info)
    {
        $this->logging('Starting init');

        if (!$info['nid']) {
            throw new \IngestServiceException("Bundle id is not specified");
        }

        $this->node = \Drupal::entityTypeManager()->getStorage('flat_bundle')->load($info['nid']);
        if (!$this->node) {
            throw new \IngestServiceException("Bundle not found");
        }

        $info['cmdi_handling'] = $this->node->get('flat_cmdi_option')->value;
        $isUpdate = $this->node->get('flat_type')->value === 'update';

        $required = array(
            'loggedin_user',
            'nid',
            'cmdi_handling',
        );

        // Access is selected only for a new bundle. Updates must retain the
        // ACL already stored in Fedora, regardless of values left on an older
        // staging entity.
        if (!$isUpdate) {
            $info['policy'] = $this->node->get('flat_policies')->value;
            $info['visibility'] = $this->node->get('flat_metadata_visibility')->value;
            $required[] = 'policy';
            $required[] = 'visibility';
        }

        $diff = array_diff($required, array_keys($info));

        if ($diff) {
            throw new \IngestServiceException('Not all required variables are defined. Following variables are missing: ' . implode(', ', $diff));
        };

        $this->info = $info;
        // The Drupal staging entity label is the authoritative bundle name.
        // CMDI Name/Title fields describe metadata and may contain another
        // value (including an internal UUID).
        $this->info['bundle_name'] = (string) $this->node->label();

        // set status of bundle
        $status = $this->test ? FlatBundle::STATUS_VALIDATING : FlatBundle::STATUS_ARCHIVING;

        $this->node->set('flat_bundle_status', $status);
        $this->node->save();

        $this->logging('Finishing init');
        return TRUE;
    }

    /**
     * Bundle permissions are handled by drupal. In case of missing permissions the whole ingest form including
     * submission button is absent. Accordingly has permission been granted in case user click on submit.
     *
     * 
     * @TODO probably needs to be improved rather than passing on the user
     * 
     * @return bool
     *\
     * @throws IngestServiceException
     */
    public function authenticateUser()
    {
        $this->logging('Starting authentication');

        $uid_bundle = (int) $this->node->getOwnerId();

        // 'loggedin_user' holds the account name of the authenticated caller
        // (set by the ingest REST resource).
        $users = \Drupal::entityTypeManager()->getStorage('user')
            ->loadByProperties(['name' => $this->info['loggedin_user']]);
        $user = $users ? reset($users) : NULL;

        if (!$user) {
            throw new \IngestServiceException('User has not enough privileges to perform requested action');
        }

        // Only the bundle owner (with deposit permission) or an archive
        // manager/administrator may validate or ingest the bundle.
        $is_owner = (int) $user->id() === $uid_bundle && $user->hasPermission('use deposit module');
        $is_manager = $user->hasPermission('manage all flat deposit content') || $user->hasPermission('admin deposit module');

        if ($is_owner || $is_manager) {
            $this->logging('Finishing authentication');
            return TRUE;
        }

        throw new \IngestServiceException('User has not enough privileges to perform requested action');
    }

    /**
     * Either freeze data (validate) or do nothing (ingest)
     *
     * @return bool
     *
     * @throws IngestServiceException
     */
    function prepareSipData()
    {
        $this->logging('Starting prepareSipData');

        // Validated bundles do not need to be prepared
        if (!$this->test) {

            $this->logging('Finishing prepareSipData');
            return TRUE;
        }

        if (!FlatBundleHelper::isFolderlessUpdate($this->node)) {
            $move = FlatBundleHelper::moveBundleData($this->node, 'data', 'freeze');

            if (!$move) {
                throw new \IngestServiceException('Unable to move bundle data to freeze');
            }

            // Persist the frozen location only after a successful data move.
            // A later metadata failure must still retain the actual data location.
            $this->node->set('flat_location', $move);
            $this->node->save();
        }

        if (!is_null($this->node->get('flat_cmdi_file')->value)) {

            $move = FlatBundleHelper::moveBundleData($this->node, 'metadata', 'freeze');

            if (!$move) {
                throw new \IngestServiceException('Unable to move bundle metadata to freeze');
            }

            // update local variables
            $this->node = \Drupal::entityTypeManager()->getStorage('flat_bundle')->load($this->node->id());

            $cmdi_file_uri = NULL;
            $cmdi = $this->node->get('flat_cmdi_file')->target_id;
            if ($cmdi) {
                $cmdi_file = File::load($cmdi);
                $cmdi_file_uri = $cmdi_file->getFileUri();
            }

            $this->cmdiRecord = $cmdi_file_uri ? $cmdi_file_uri : NULL;
        };

        $this->logging('Finishing prepareSipData; Data has been moved');
        return TRUE;
    }

    function validateResources()
    {

        $this->logging('Starting validateResources');
        $location = $this->node->get('flat_location')->value;

        $files = [];

        if ($location && is_dir($location)) {
            $files = \Drupal::service('file_system')->scanDirectory($location, '/.*/', array('min_depth' => 0));
        }

        $deletedFiles = $this->node->get('flat_deleted_resources') ? $this->node->get('flat_deleted_resources')->value : NULL;

        if (!isset($deletedFiles) || ($deletedFiles == '')) {

            if (empty($files)) {
                throw new \IngestServiceException('There are no (accessible) files in the chosen folder.');
            }
        }

        $pattern = '/^[\da-zA-Z][\da-zA-Z\._\-]+\.[\da-zA-Z]{1,9}$/';
        $violators = [];

        foreach ($files as $uri => $file_array) {

            $fileName = $file_array->filename;

            if (preg_match($pattern, $fileName) == false) {
                $violators[] = $fileName;
            }
        }

        if (!empty($violators)) {

            $message = 'Bundle contains files with names violating our file naming policy. ' .
                'Allowed are names starting with an alphanumeric characters (a-z,A-Z,0-9) followed by more alphanumeric characters ' .
                'or these special characters (.-_). The name of the file needs to have an extension marked by a dot (".") ' .
                'followed by 1 to 9 characters. ';

            $message .= 'Following file(s) have triggered this message: ';
            $message .= implode(', ', $violators);

            throw new \IngestServiceException($message);
        }

        $this->logging('Finishing validateResources');
        return TRUE;
    }

    function addResourcesToCmdi()
    {

        $this->logging('Starting addResourcesToCmdi');

        \Drupal::moduleHandler()->loadInclude('flat_deposit', 'inc', '/Helpers/CMDI/class.CmdiHandler');

        $file_name = $this->cmdiTarget;

        $cmdi = \CmdiHandler::simplexml_load_cmdi_file($file_name);

        if (!$cmdi || !$cmdi->canBeValidated()) {
            throw new \IngestServiceException('Unable to load record.cmdi file');
        }

        $directory = FlatBundleHelper::isFolderlessUpdate($this->node)
            ? NULL
            : $this->node->get('flat_location')->value;

        try {

            $fid = $this->node->hasField('flat_fid') ? $this->node->get('flat_fid')->value : NULL;
            $flat_type = $this->node->hasField('flat_type') ? $this->node->get('flat_type')->value : NULL;
            $md_type = $this->node->hasField('flat_cmdi_option') ? $this->node->get('flat_cmdi_option')->value : NULL;

            if ($flat_type == 'update') {
                $md_type = 'existing';
            }

            switch ($md_type) {
                case 'new':
                    $cmdi->cleanMdSelfLink();
                    break;
                case 'import':
                case 'template':
                case 'existing':
                    if ($flat_type !== 'update') {
                        $cmdi->removeMdSelfLink();
                    } else {
                        $cmdi->cleanMdSelfLink();
                    }
                    break;
            }

            // Deletion remains editable intent on the staging bundle. Apply it
            // only to this temporary SIP copy, immediately before DoorKeeper
            // is given the completed update CMDI.
            if ($flat_type === 'update') {
                $deleted = array_values(array_filter(explode(',', (string) $this->node->get('flat_deleted_resources')->value)));
                if ($deleted) {
                    $cmdi->stripResources($deleted);
                }
            }

            $cmdi->addResources($md_type, $directory, $fid);
        } catch (\CmdiHandlerException $exception) {
            throw new \IngestServiceException($exception->getMessage());
        }

        $check = $cmdi->asXML($file_name);

        if ($check !== TRUE) {
            throw new \IngestServiceException($check);
        }

        $this->logging('Finishing addResourcesToCmdi');
        return TRUE;
    }

    /**
     * Preserve the existing Fedora ACL for file-only bundle updates.
     *
     * DoorKeeper still needs an owner profile while producing the update
     * FOXML. Its Owner action can generate that profile from this properties
     * file without requiring policy.n3 or creating replacement ACL streams.
     */
    function generatePolicy()
    {
        if ($this->node->get('flat_type')->value === 'update') {
            try {
                \Drupal\flat_deposit\Ingest\RemovalAccessManifest::write($this->node, dirname($this->cmdiTarget));
            } catch (\Throwable $exception) {
                throw new \IngestServiceException($exception->getMessage());
            }
            $this->writeOwnerOverride();
            $this->logging('Bundle update supplied no policy; retaining the existing Fedora ACL');
            return TRUE;
        }

        return parent::generatePolicy();
    }

    function finish()
    {
        $this->logging('Starting finish');
        # Bag directory and zip retained for debugging.
        #$this->removeFrozenZipDir();
        #$this->removeSipZip();
        #$this->removeSwordBag();

        // The status change comes first: the bundle is already archived (or
        // validated) at this point, and the callers treat a finished run as
        // a success and drop any pending record. A failing report must
        // therefore never leave the bundle in its in-progress status.
        if ($this->test) {
            $this->node->set('flat_bundle_status', 'valid');
            $this->node->save();
            $this->createReportSafely();
        } else {

            \Drupal\flat_deposit\Ingest\RemovalAccessManifest::activateVersionChoices($this->node);

            $file_system = \Drupal::service("file_system");
            $location = $this->node->get('flat_location')->value;
            $dir = $location ? $file_system->realpath($location) : FALSE;

            if ($dir && is_readable($dir) && count(scandir($dir)) == 2) {
                $file_system->rmdir($dir);
            };

            // Mark the bundle archived before deleting it: the archived
            // status tells FlatBundle::preDelete() to skip the staging
            // directory cleanup (the data now lives in the archive).
            $this->node->set('flat_bundle_status', FlatBundle::STATUS_ARCHIVED);
            $this->node->save();
            \Drupal\flat_deposit\Ingest\ArchiveCompletion::record($this->node, (string) $this->fid);
            $this->createReportSafely();
            $this->node->delete();
        }


        $this->logging('Stop finish');
        return TRUE;
    }

    /**
     * Creates the success report without letting a failure undo the outcome.
     */
    protected function createReportSafely()
    {
        try {
            $this->createReport(TRUE);
        } catch (\Throwable $e) {
            $this->logging('createReport failed after a successful run: ' . $e->getMessage());
        }
    }

    /**
     * Creates a flat_report entity informing the depositor of the outcome.
     *
     * @param bool $succeeded outcome of the processing procedure.
     *
     * @param null|string $additional_message possible error messages generated during processing
     */
    protected function createReport($succeeded, $additional_message = NULL)
    {
        $this->logging('Starting createReport');

        $outcome = $succeeded ? 'succeeded' : 'failed';
        $action = $this->test ? 'Validation' : 'Archiving';

        $bundle = $this->node->getTitle();
        $collection = $this->node->get('flat_parent_title')->value;

        // After a successful archive run the staging entity is deleted, so
        // only link to the bundle while it still exists.
        if (!$this->test && $succeeded) {
            $url = \Drupal\Core\Url::fromUserInput('/islandora/object/' . $this->fid, ['absolute' => TRUE]);
        } else {
            $url = \Drupal\Core\Url::fromRoute('entity.flat_bundle.canonical', ['flat_bundle' => $this->node->id()], ['absolute' => TRUE]);
        }
        $link = \Drupal\Core\Link::fromTextAndUrl(t('here'), $url)->toString();

        $summary = sprintf("<p>%s of %s %s</p>", $action, $bundle, $outcome);
        $body = sprintf(
            '<p>%s of %s belonging to %s %s. Check bundle %s.</p>',
            $action,
            htmlspecialchars($bundle ?? '', ENT_QUOTES),
            htmlspecialchars($collection ?? '', ENT_QUOTES),
            $outcome,
            $link
        );

        if (!$succeeded && !empty($this->sipId)) {
            $body .= '<p>Bundle Identifier: ' . htmlspecialchars((string) $this->sipId, ENT_QUOTES) . '</p>';
        }

        if ($additional_message) {
            $messages = array_values(array_filter(array_map(
                'trim',
                preg_split('/\R+/', $additional_message) ?: [],
            )));
            $body .= '<h3>What went wrong</h3><ul>';
            foreach (array_slice(array_unique($messages), 0, 10) as $message) {
                $body .= '<li>' . htmlspecialchars($message, ENT_QUOTES) . '</li>';
            }
            $body .= '</ul>';
            $body .= $this->test
                ? '<p>Review the reported issue(s) and try to validate the bundle again. If the issue(s) persist, please contact the archive staff and mention the Bundle Identifier shown above.</p>'
                : '<p>You can retry archiving the bundle. If a system error continues, contact support.</p>';
        }

        FlatReport::createForBundle(
            $this->node->getOwnerId(),
            FlatReport::workflowTitle($bundle, $action, $succeeded),
            $summary,
            $body
        );

        $this->logging('Finishing createReport; report created');
    }

    function customRollback($message)
    {

        $this->logging('Starting customRollback');

        // A failed validation returns an editable bundle to its original
        // source. A failed archive, however, started from an already valid,
        // frozen bundle; keep that frozen staging data intact so Archive can
        // be retried without running validation again. DoorKeeper rolls any
        // resource it moved back into the frozen directory before returning.
        if ($this->test) {
            $data_location = FlatBundleHelper::moveBundleData($this->node, 'data', 'unfreeze');
            FlatBundleHelper::moveBundleData($this->node, 'metadata', 'unfreeze');
            if ($data_location) {
                $this->node->set('flat_location', $data_location);
            }
        }

        // inform the depositor of the failure
        $this->createReport(FALSE, $message);

        // Preserve which workflow step failed. A bundle whose validation
        // succeeded remains eligible for a direct archive retry when a later
        // DoorKeeper/Fedora step fails.
        $failure_status = $this->test
            ? FlatBundle::STATUS_FAILED
            : FlatBundle::STATUS_ARCHIVE_FAILED;
        $this->node->set('flat_bundle_status', $failure_status);
        $this->node->save();

        $this->logging('Finishing customRollback');
        return;
    }
}
