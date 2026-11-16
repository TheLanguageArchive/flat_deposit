<?php

\Drupal::moduleHandler()->loadInclude('flat_deposit', 'php', 'Helpers/IngestService/SIP');

class IngestFactory
{

    /**
     * @var SIP a SIP class with basic ingest functionality
     */
    protected $factorySIP;

    /**
     * @var array booleans tracking success on each processing step
     */
    protected $processLog;

    /**
     * @param SIP $SIP an instantiation of the SIP class
     *
     * @param array $info
     *
     * @return mixed|string
     *
     */
    protected function DoSipIngest($SIP, $info)
    {

        try {
            $this->factorySIP = $SIP;
            $this->processLog = [];
            $this->processLog['ingestInitiated'] = $this->factorySIP->init($info);
            $this->processLog['authenticateUser'] = $this->factorySIP->authenticateUser();
            $this->processLog['prepareSipData'] = $this->factorySIP->prepareSipData();
            $this->processLog['validateResources'] = $this->factorySIP->validateResources();
            $this->processLog['copyMetadata'] = $this->factorySIP->copyMetadata();
            $this->processLog['addIsPartOfProperty'] = $this->factorySIP->addIsPartOfProperty();
            $this->processLog['addResourcesToCmdi'] = $this->factorySIP->addResourcesToCmdi();
            //throw new IngestServiceException('Debug');
            $this->processLog['generatePolicy'] = $this->factorySIP->generatePolicy();
            $this->processLog['createBag'] = $this->factorySIP->createBag();
            // Lets the caller persist the SIP identity before submission, so
            // a request that ends while DoorKeeper works can be reconciled.
            if (isset($info['before_dispatch'])) {
                $info['before_dispatch']((string) $this->factorySIP->getSipId());
            }
            // Hand the frozen SIP bag to the DoorKeeper servlet (PUT + poll for
            // completion) so the object is actually created in Fedora and synced
            // to Drupal. SWORD is not used in this stack. finish() cleans up the
            // frozen bag/zip once the ingest has succeeded.
            $this->processLog['doDoorkeeper'] = $this->factorySIP->doDoorkeeper();
            // The ingest has succeeded at this point (getFid() below is valid).
            // finish() only cleans up the frozen bag/zip, so a failure there
            // (e.g. a filesystem permission on files the DoorKeeper wrote) must
            // not turn a successful deposit into a reported failure.
            try {
                $this->processLog['finish'] = $this->factorySIP->finish();
            } catch (\Throwable $cleanup) {
                $this->factorySIP->logging('Post-ingest cleanup (finish) failed, ignoring: ' . $cleanup->getMessage());
            }

            return $this->factorySIP->getFid();
        } catch (IngestServiceException $exception) {
            $this->factorySIP->logging('IngestServiceException for SIP ' . $SIP->getSipId() . ' : ' . $exception->getMessage());
            //$this->factorySIP->checkSwordRejected();
            $this->factorySIP->rollback($exception->getMessage());

            // Re-throw so the caller can surface the failure. Previously this
            // returned an error string, but every caller treated the return
            // value as a success FID — so a deposit that actually failed (a bag
            // that couldn't be built, a DoorKeeper error, …) still reported
            // "created". Any error anywhere in the flow above must reach the
            // user as an error.
            throw $exception;
        }
    }

    /**
     * Prepares a SIP and submits it to DoorKeeper without blocking for status.
     */
    protected function DoSipDispatch($SIP, $info)
    {
        $dispatch_started = FALSE;
        try {
            $this->factorySIP = $SIP;
            $this->processLog = [];
            $this->processLog['ingestInitiated'] = $this->factorySIP->init($info);
            $this->processLog['authenticateUser'] = $this->factorySIP->authenticateUser();
            $this->processLog['prepareSipData'] = $this->factorySIP->prepareSipData();
            $this->processLog['validateResources'] = $this->factorySIP->validateResources();
            $this->processLog['copyMetadata'] = $this->factorySIP->copyMetadata();
            $this->processLog['addIsPartOfProperty'] = $this->factorySIP->addIsPartOfProperty();
            $this->processLog['addResourcesToCmdi'] = $this->factorySIP->addResourcesToCmdi();
            $this->processLog['generatePolicy'] = $this->factorySIP->generatePolicy();
            $this->processLog['createBag'] = $this->factorySIP->createBag();
            if (isset($info['before_dispatch'])) $info['before_dispatch']((string) $this->factorySIP->getSipId());
            $dispatch_started = TRUE;
            $this->processLog['dispatchDoorkeeper'] = $this->factorySIP->dispatchDoorkeeper();

            return $this->factorySIP->getSipId();
        } catch (IngestServiceException $exception) {
            $this->factorySIP->logging('IngestServiceException for SIP ' . $SIP->getSipId() . ' : ' . $exception->getMessage());
            if (!$dispatch_started) $this->factorySIP->rollback($exception->getMessage());
            throw $exception;
        }
    }

    /**
     * public request for factory to ingest a sip
     *
     * @param $SIP
     *
     * @param mixed $session_id (optional) session id of user
     *
     * @return mixed|string
     */
    public function RequestSipIngest($SIP, $info = [])
    {
        return $this->DoSipIngest($SIP, $info);
    }

    public function RequestSipDispatch($SIP, $info = [])
    {
        return $this->DoSipDispatch($SIP, $info);
    }
}
