<?php

class IngestServiceException extends Exception
{
}

/**
 * DoorKeeper accepted a SIP but did not finish it within the caller's wait.
 *
 * The SIP may still be ingested; it must be polled, never resubmitted.
 */
class IngestPendingException extends IngestServiceException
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
        $base_name = \Drupal\flat_deposit\Helper\IngestPath::directory('ingest_logs');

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

        // DoorKeeper looks up the SIP by its bare ID below its configured bags
        // directory. Do not infer that directory from the freeze stream wrapper:
        // deployments may configure those locations independently.
        $bagsRoot = \Drupal\flat_deposit\Helper\IngestPath::directory('bags');
        $this->frozenSipDir = $bagsRoot . '/' . $this->sipId . '/';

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

        $this->writeOwnerOverride();

        if ($policy == "inherited") {
            $this->logging('No direct access policy selected; inheriting from the collection');
        } else {

            $this->writeAccessPolicyJson($policy, $visibility);
        }

        $this->logging('Finishing generatePolicy');
        return TRUE;
    }

    /** Write the flat_permissions read policy transported with this SIP. */
    protected function writeAccessPolicyJson($policy, $visibility)
    {
        $roles = ['public' => ['anonymous', 'authenticated'], 'authenticated' => ['authenticated'], 'academic' => ['academic'], 'private' => ['none']];
        if (!isset($roles[$policy])) {
            throw new \IngestServiceException('Unknown access policy: ' . $policy);
        }
        $rule = ['roles' => $roles[$policy], 'visibility' => $policy === 'private' && $visibility === 'hide' ? 'invisible' : 'visible'];
        if (in_array($policy, ['academic', 'private'], TRUE)) {
            $accounts = \Drupal::entityTypeManager()->getStorage('user')->loadByProperties(['name' => $this->owner]);
            $account = $accounts ? reset($accounts) : NULL;
            $rule['users'] = $account && \Drupal::hasService('flat_permissions.principal_manager')
                ? [\Drupal::service('flat_permissions.principal_manager')->principalForAccount($account)]
                : [(string) $this->owner];
        }
        $document = ['version' => 1, 'source' => ['system' => 'flat_deposit', 'owner' => (string) $this->owner], 'read' => ['all' => $rule], 'write' => NULL];
        try {
            $json = json_encode($document, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
        } catch (\JsonException $exception) {
            throw new \IngestServiceException('Unable to encode the access policy: ' . $exception->getMessage());
        }
        $target = dirname($this->cmdiTarget) . '/access-policy.json';
        if (file_put_contents($target, $json) === FALSE) {
            throw new \IngestServiceException('Unable to write access policy to target location (' . dirname($this->cmdiTarget) . ')');
        }
    }

    /** Write the Owner-action override used when no legacy policy.n3 exists. */
    protected function writeOwnerOverride()
    {
        $owner = str_replace(["\\", "\r", "\n"], ["\\\\", "\\r", "\\n"], (string) $this->owner);
        if (file_put_contents(dirname($this->cmdiTarget) . '/owner.properties', 'owner.user.name=' . $owner . PHP_EOL) === FALSE) {
            throw new \IngestServiceException('Unable to write the owner override');
        }
    }


    /**
     * A function to create a bag for the SIP, using Python bagit implementation https://pypi.org/project/bagit.py
     *
     * @throws IngestServiceException Error making bag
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

        $command = $env_path . $bagit_executable . ' --md5 --quiet ' . escapeshellarg($this->frozenSipDir) . ' 2>&1';

        exec($command, $output, $return);

        if ($return) {

            $this->logging("createBag: '$command' failed (exit $return): " . implode("\n", $output));
            $message = 'Error making bag';
            throw new \IngestServiceException($message);
        }

        // DoorKeeper reads the shared bag directory; no ZIP is needed.
        $this->logging('Finishing createBag');
        return TRUE;
    }

    /** Build the upload archive only for the legacy SWORD transport. */
    protected function createSipZip()
    {
        $env_path = 'PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin ';
        $script = \Drupal::service('extension.list.module')->getPath('flat_deposit') . '/Helpers/scripts/zip_sip.sh';
        $command = $env_path . escapeshellarg($script) . ' ' . escapeshellarg($this->frozenSipDir)
            . ' ' . escapeshellarg($this->sipId) . ' 2>&1';
        exec($command, $output_prep, $return);

        if ($return) {
            $this->logging("createSipZip: '$command' failed (exit $return): " . implode("\n", $output_prep));
            $message = 'Error creating zip file;';
            throw new \IngestServiceException($message);
        }

        return TRUE;
    }

    function doSword()
    {
        $this->logging('Starting doSword');
        $this->createSipZip();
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
        // Interactive callers bound the wait (see PendingIngest); others keep
        // the historic 30 minutes.
        $maxWait = isset($this->info['max_wait']) ? (int) $this->info['max_wait'] : 1800;
        $fid = $dk->checkStatus($this->sipId, $maxWait);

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

        $bundleName = isset($this->info['bundle_name'])
            ? (string) $this->info['bundle_name']
            : NULL;

        \Drupal::moduleHandler()->loadInclude('flat_deposit', 'php', '/Helpers/IngestService/Doorkeeper');
        $dk = new \Doorkeeper();
        $dk->triggerServlet($this->sipId, $query, $namespace, $parentFid, $bundleName);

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
        $basePath = \Drupal\flat_deposit\Helper\IngestPath::directory('bags');
        $bagDir = $basePath . '/' . $this->sipId;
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
