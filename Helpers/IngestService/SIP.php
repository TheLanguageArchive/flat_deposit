<?php

class IngestServiceException extends Exception
{
}

/**
 * Interface SIP
 */
abstract class SIP
{
    // owner of the SIP
    protected $owner;

    // name or id for a ingest SIP
    protected $sipId;

    // Temp directory where SIP is being stored
    protected $sipDir;


    // full filename of the original cmdi record file
    protected $cmdiRecord;

    // FID of the parent fedora Object
    protected $parentFid;

    // Fedora namespace for the object
    protected $namespace;

    // boolean indicating whether ingest should be completed or only simulated
    protected $test;


    // frozen data directory to be bagged and ingested
    protected $frozenSipDir;

    // fedora id assigned to a ingested SIP
    protected $fid;

    // full file name of copied cmdi file
    protected $cmdiTarget;

    // configuration parameters necessary for successful processing of a bundle
    protected $info;

    protected $logProcess;
    protected $logFile;


    // Custom ingest set up of a SIP child (Collection, bundle)
    abstract function init($info);

    abstract function authenticateUser();

    abstract function prepareSipData();

    abstract function validateResources();

    abstract function addResourcesToCmdi();

    abstract function finish();

    abstract function customRollback($message);

    public function __construct($owner, $cmdiFileName, $parentFid, $test, $namespace)
    {
        $uuid = uniqid();

        $this->owner = $owner;

        $this->namespace = $namespace;

        $this->sipId = get_class($this) . '_' . $uuid;

        // @FIXME
        // Could not extract the default value because it is either indeterminate, or
        // not scalar. You'll need to provide a default value in
        // config/install/flat_deposit.settings.yml and config/schema/flat_deposit.schema.yml.
        $this->logProcess = \Drupal::config('flat_deposit.settings')->get('flat_deposit_ingest_service')['log_errors'];

        // @FIXME
        // Could not extract the default value because it is either indeterminate, or
        // not scalar. You'll need to provide a default value in
        // config/install/flat_deposit.settings.yml and config/schema/flat_deposit.schema.yml.
        $base_name = \Drupal::config('flat_deposit.settings')->get('flat_deposit_ingest_service')['error_log_file'];

        // put feedback on screen if logging is set and error_log dir is not accessible
        if ((!file_exists($base_name) || !is_writable($base_name)) && $this->logProcess) {
            \Drupal::messenger()->addWarning('Unable to write log file to log directory');
        };

        $this->logFile = $base_name . "/" . $this->sipId . '_' . $owner . '_' . date("Y-m-d\TH-i-s") . '.log';

        $this->logging(t("Starting SIP constructor with following parameters: \nowner: :owner\ncmdi file: :cmdiFileName\nparent Fid: :parentFid\ntest: :test\n", [
            ':owner' => $owner,
            ':cmdiFileName' => $cmdiFileName,
            ':parentFid' => $parentFid,
            ':test' => ($test ? 'TRUE' : 'FALSE'),
        ]));

        $this->cmdiRecord = $cmdiFileName;

        $this->parentFid = $parentFid;

        $this->test = $test;

        // The SIP bag is written into the shared "bags" area (a sibling of the
        // freeze root) as bags/<sipId>, without an owner subdirectory. This is
        // exactly where the DoorKeeper servlet reads each SIP from by its bare
        // sipId (the flow config resolves the bag as {base}/bags/{sip}), and it
        // matches prod, where a shared doorkeeper-bags volume is mounted at both
        // this Drupal path and the DoorKeeper's /app/flat/deposit/bags. The SIP
        // resources stay in the freeze area and are referenced in place by their
        // absolute freeze:// paths, so they are unaffected by this location.
        $freezeRoot = \Drupal::service("file_system")->realpath('freeze://');
        $this->frozenSipDir = dirname($freezeRoot) . '/bags/' . $this->sipId . '/';

        $this->cmdiTarget = $this->frozenSipDir .  'metadata/record.cmdi';

        $this->logging('Finishing SIP constructor');
    }

    /**
     * @return mixed
     */
    public function getFid()
    {
        return $this->fid;
    }

    /**
     * @return mixed
     */
    public function getSipId()
    {
        return (string)$this->sipId;
    }


    /**
     * Copies the specified record.cmdi to a temporary SIP directory
     *
     * @return bool
     *
     * @throws IngestServiceException
     */
    public function copyMetadata()
    {
        $this->logging('Starting copyMetadata');

        $cmdi_source = $this->cmdiRecord;

        $fileSystem = \Drupal::service("file_system");
        // create (if necessary) backend directory

        if (!file_exists(dirname($this->cmdiTarget))) {
            $fileSystem->mkdir(dirname($this->cmdiTarget), NULL, TRUE);
        }

        $fileSystem->copy($cmdi_source, $this->cmdiTarget);

        if (!file_exists($this->cmdiTarget)) {
            throw new \IngestServiceException('Could not copy cmdi file to target location');
        }

        $resourceDir = dirname($this->cmdiTarget) . "/../resources";
        $fileSystem->mkdir($resourceDir, NULL, TRUE);

        if (!file_exists($resourceDir)) {
            throw new \IngestServiceException('Could not create a directory for files at the target location');
        }

        $this->logging('Finishing copyMetadata');
        return TRUE;
    }


    function addIsPartOfProperty()
    {
        $this->logging('Starting addIsPartOfProperty');
        $parentFid = $this->parentFid;
        $file_name = $this->cmdiTarget;

        \Drupal::moduleHandler()->loadInclude('flat_deposit', 'inc', '/Helpers/CMDI/class.CmdiHandler');

        $fileSystem = \Drupal::service("file_system");
        $cmdi = \CmdiHandler::simplexml_load_cmdi_file($fileSystem->realpath($file_name));

        if (!$cmdi) {
            throw new \IngestServiceException($cmdi);
        }

        // Look up the parent's current handle (MdSelfLink) so the IsPartOf
        // element carries a string Fedora actually knows. Deriving from the
        // FID is unsafe: EPIC mints fresh handles per ingest.
        $parent_handle = NULL;
        $parent_nid = \Drupal\flat_deposit\Helper\FlatUtils::getParentNidByFid($parentFid);
        if ($parent_nid !== false) {
            $handle = \Drupal\flat_deposit\Helper\FlatUtils::getHandle($parent_nid);
            if ($handle !== false) {
                $parent_handle = $handle;
            }
        }
        $cmdi->addIsPartOfProperty($parentFid, $parent_handle);
        $check = $cmdi->asXML($file_name);

        if ($check !== TRUE) {
            throw new \IngestServiceException($check);
        }

        $this->logging('Finishing addIsPartOfProperty');
        return TRUE;
    }


    function generatePolicy()
    {
        $this->logging('Starting generatePolicy');
        $policy = $this->info['policy'];
        $visibility = $this->info['visibility'];

        if ($policy != "inherited") {

            //$fname = drupal_get_path('module', 'flat_deposit') . '/Helpers/IngestService/Policies/' . $policy . '.n3';
            $fname = \Drupal::service('extension.list.module')->getPath('flat_deposit') . '/Helpers/IngestService/Policies/' . $policy . '.n3';

            $string = file_get_contents($fname);
            $new_string = preg_replace('/ACCOUNT_NAME/', $this->owner, $string);

            if (($visibility == 'hide') && ($policy == 'private')) {

                $new_string .= "\n";
                $new_string .= "# hide the whole SIP\n";
                $new_string .= "[acl:accessTo <sip>; acl:mode lat:Hide; acl:agentClass foaf:Agent].\n";
            }

            $cmdi_dir = dirname($this->cmdiTarget);
            $write = file_put_contents($cmdi_dir . '/policy.n3', $new_string);

            if (!$write) {
                throw new \IngestServiceException('Unable to write policy to target location (' . $cmdi_dir . ')');
            }
        }

        $this->logging('Finishing generatePolicy');
        return TRUE;
    }


    /**
     * A function to create a bag for the SIP, using Python bagit implementation https://pypi.org/project/bagit.py
     *
     * @throws IngestServiceException Error making bag
     * @throws IngestServiceException Error creating zip file
     * @return boolean
     */
    function createBag()
    {
        $this->logging('Starting createBag');

        $bagit_executable = \Drupal::config('flat_deposit.settings')->get('flat_deposit_ingest_service')['bag_exe'];

        // php-fpm runs with a cleared environment (clear_env = yes), so
        // exec() children get no PATH; set one explicitly so interpreter
        // shebangs (#!/usr/bin/env ...) and the tools used by the scripts
        // resolve.
        $env_path = 'PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin ';

        $command = $env_path . $bagit_executable . ' --md5 --quiet ' . '"' . $this->frozenSipDir .  '" 2>&1';

        exec($command, $output, $return);

        if ($return) {

            $this->logging("createBag: '$command' failed (exit $return): " . implode("\n", $output));
            $message = 'Error making bag';
            throw new \IngestServiceException($message);
        }

        // create zip file from the bag directory
        $command = $env_path . \Drupal::service('extension.list.module')->getPath('flat_deposit') . '/Helpers/scripts/zip_sip.sh "' . $this->frozenSipDir . '" "' . $this->sipId . '" 2>&1';

        exec($command, $output_prep, $return);

        if ($return) {
            $this->logging("createBag: '$command' failed (exit $return): " . implode("\n", $output_prep));
            $message = 'Error creating zip file;';
            throw new \IngestServiceException($message);
        }

        $this->logging('Finishing createBag');
        return TRUE;
    }

    function doSword()
    {
        $this->logging('Starting doSword');
        $zipName = $this->sipId . '.zip';
        $path = dirname($this->frozenSipDir);

        $sipId = $this->sipId;

        \Drupal::moduleHandler()->loadInclude('flat_deposit', 'php', '/Helpers/IngestService/Sword');

        $sword = new \Sword();
        $upload = $sword->postSip($path, $zipName, $sipId);
        $check = $sword->checkStatus($sipId);

        if (!$upload or !$check) {
            $message = 'Error Doing sword';
            throw new \IngestServiceException($message);
        } else {
            $this->logging('Finishing doSword');
            return TRUE;
        }
    }

    function checkSwordRejected()
    {
        $this->logging('Waiting until Sword status is REJECTED');

        $sipId = $this->sipId;

        \Drupal::moduleHandler()->loadInclude('flat_deposit', 'php', '/Helpers/IngestService/Sword');

        $sword = new \Sword();
        $check = $sword->swordRejected($sipId);

        if (!$check) {
            $message = 'Error Checking Sword REJECTED status, max time exceeded';
            throw new \IngestServiceException($message);
        } else {
            $this->logging('Sword status is REJECTED');
            return true;
        }
    }

    function doDoorkeeper()
    {
        $this->logging('Starting doDoorkeeper');

        $this->dispatchDoorkeeper();

        \Drupal::moduleHandler()->loadInclude('flat_deposit', 'php', '/Helpers/IngestService/Doorkeeper');
        $dk = new \Doorkeeper();
        $fid = $dk->checkStatus($this->sipId, 1800);

        $this->fid = $fid;

        $this->logging('Finishing doDoorkeeper');

        return TRUE;
    }

    /**
     * Hands the prepared SIP to DoorKeeper without waiting for completion.
     *
     * @return string
     *   The SIP identifier used to poll DoorKeeper.
     */
    public function dispatchDoorkeeper()
    {
        $this->logging('Starting dispatchDoorkeeper');

        $query = $this->test ? 'validate resources' : NULL;

        $namespace = $this->namespace ? $this->namespace : NULL;

        $parentFid = $this->parentFid ? $this->parentFid : NULL;

        \Drupal::moduleHandler()->loadInclude('flat_deposit', 'php', '/Helpers/IngestService/Doorkeeper');
        $dk = new \Doorkeeper();
        $dk->triggerServlet($this->sipId, $query, $namespace, $parentFid);

        $this->logging('Finishing dispatchDoorkeeper');

        return (string) $this->sipId;
    }


    /**
     * @param array $message
     *
     * @return bool
     */
    function rollback($message)
    {
        $this->logging('Starting rollback');

        if (file_exists($this->frozenSipDir)) {
            #   $this->removeFrozenZipDir();
        }

        if (file_exists(dirname($this->frozenSipDir) . '/' . $this->sipId . '.zip')) {
            #    $this->removeFrozenZipDir();
        }
        /*if ($processes['doSword']){
            $this->removeSwordBag();
        }
        */

        if ($this->fid) {
            #$this->removeIngestedObject();
        }

        $this->customRollback($message);

        $this->logging('Finishing rollback');

        return TRUE;
    }


    protected function removeFrozenZipDir()
    {
        // remove directory with SIP data
        $sip_dir = $this->frozenSipDir;

        if (file_exists($sip_dir)) {

            \Drupal\flat_deposit\Helper\FlatBundleHelper::recursiveRmDir($sip_dir);
            \Drupal::service("file_system")->rmdir($sip_dir);
        }
    }

    protected function removeSipZip()
    {
        // remove zipped SIP directory
        \Drupal::service("file_system")->unlink(dirname($this->frozenSipDir) . '/' . $this->sipId . '.zip');
    }


    protected function removeSwordBag()
    {
        // @FIXME
        // Could not extract the default value because it is either indeterminate, or
        // not scalar. You'll need to provide a default value in
        // config/install/flat_deposit.settings.yml and config/schema/flat_deposit.schema.yml.
        $basePath = \Drupal::config('flat_deposit.settings')->get('flat_deposit_ingest_service')['bag_dir'];
        $bagDir = $basePath . $this->sipId;
        \Drupal\flat_deposit\Helper\FlatBundleHelper::recursiveRmDir($bagDir);
        \Drupal::service("file_system")->rmdir($bagDir);
    }


    public function logging($message)
    {
        if ($this->logProcess) {
            error_log(date(DATE_ATOM) . "\t" . $message . "\n", $message_type = 3, $this->logFile);
        }
    }
}
