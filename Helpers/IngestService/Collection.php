<?php

//include_once drupal_get_path('module', 'flat_deposit') . '/Helpers/IngestService/SIP.php';
\Drupal::moduleHandler()->loadInclude('flat_deposit', 'php', 'Helpers/IngestService/SIP');

/**
 * Collection is responsible to ingest new/updated MPI_collections and updated MPI_BUndles into the fedora commons repository.
 *
 */
class Collection extends SIP
{

    // the node containing most of the important information
    protected $node;

    // the drupal entity_metadata_wrapper of this node
    protected $wrapper;

    /**
     * Set up function for collection ingest; also validates provided input.
     *
     * @param array $info  array of configuration parameters necessary for successful processing of a collection
     *
     * The array requires following parameters:
     *
     * 'content_type': as this variant is also used for updating bundle metadata, we need to know the content type.
     *
     * 'policy': optional policy (ACL) to generate. When omitted during an
     * update, the existing Fedora policy is retained.
     *
     * 'fid': whether the ingest fid is already known
     *
     * @return bool
     *
     * @throws IngestServiceException
     */
    public function init($info)
    {

        $this->logging('Starting init');

        $required = array(
            'content_type',
            'fid',
        );

        if (!isset($info['fid'])) {
            $info['fid'] = '';
        }

        $diff = array_diff($required, array_keys($info));

        if ($diff) {
            throw new \IngestServiceException('Not all required variables are defined. Following variables are missing: ' . implode(', ', $diff));
        };

        $this->info = $info;

        $this->logging('Finishing init');
        return TRUE;
    }

    /**
     * Collection permissions are handled by Fedora. In case of missing permissions the whole ingest form including
     * submission button is absent. Accordingly has permission been granted in case user click on submit.
     *
     * @return bool
     */
    public function authenticateUser()
    {
        return TRUE;
    }

    /**
     * Do nothing
     *
     * @return mixed
     */
    function prepareSipData()
    {
        return TRUE;
    }

    /**
     * Do nothing
     *
     * @return true
     */
    function validateResources()
    {
        return TRUE;
    }

    /**
     *
     * @return mixed
     */
    function addResourcesToCmdi()
    {
        /*
        $this->logging('Starting addResourcesToCmdi');

        module_load_include('inc', 'flat_deposit', 'Helpers/CMDI/class.CmdiHandler');

        $file_name = $this->cmdiTarget;

        $cmdi = \CmdiHandler::simplexml_load_cmdi_file($file_name);


        if (!$cmdi || !$cmdi->canBeValidated()) {
            throw new \IngestServiceException('Unable to load record.cmdi file');
        }

        try {

            $md_type = $this->node->hasField('flat_cmdi_option') ? $this->node->get('flat_cmdi_option')->value : NULL;

            switch ($md_type) {
                case 'new':
                    $cmdi->cleanMdSelfLink();
                    break;
                case 'import':
                case 'template':
                    $cmdi->removeMdSelfLink();
                    break;
            }
        } catch (\CmdiHandlerException $exception) {
            throw new \IngestServiceException($exception->getMessage());
        }

        //
        $file_name = $this->cmdiTarget;
        module_load_include('inc', 'flat_deposit', 'Helpers/CMDI/class.CmdiHandler');
        $cmdi = simplexml_load_file($file_name, 'CmdiHandler');


        if ($this->info['fid'] AND $this->info['content_type'] == 'flat_bundle') {

            try{
                $fid = $this->info['fid'];

                $cmdi->addResources(null, $fid);

            } catch (CmdiHandlerException $exception){

                throw new IngestServiceException($exception->getMessage());

            }
        }

        $check = $cmdi->asXML($file_name);
        if ($check !== TRUE){
            throw new IngestServiceException($check);
        }
        #$check = $xml->asXML('/lat/test.xml');


        $this->logging('Finishing addResourcesToCmdi');

        */
        return TRUE;
    }

    /**
     * Generates an ACL only when the caller explicitly supplies one.
     *
     * Collection metadata updates deliberately omit policy and visibility so
     * the SIP contains no policy.n3 and DoorKeeper leaves the existing Fedora
     * ACL untouched. DoorKeeper still needs an owner profile to create the
     * update FOXML, so write its supported owner override alongside the CMDI.
     * New collections supply a policy and retain normal policy generation.
     */
    function generatePolicy()
    {
        if (!array_key_exists('policy', $this->info)) {
            $ownerFile = dirname($this->cmdiTarget) . '/owner.properties';
            $owner = str_replace(
                ["\\", "\r", "\n"],
                ["\\\\", "\\r", "\\n"],
                (string) $this->owner
            );
            if (file_put_contents($ownerFile, 'owner.user.name=' . $owner . PHP_EOL) === false) {
                throw new \IngestServiceException('Unable to write the owner override for the collection update');
            }
            $this->logging('No policy supplied; retaining the existing Fedora ACL');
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
        /*


                */
        $this->logging('Stop finish');
        return TRUE;
    }

    function customRollback($message)
    {
    }
}
