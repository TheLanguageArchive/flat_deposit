<?php

/**
 * Created by PhpStorm.
 * User: danrhe
 * Date: 28/02/17
 * Time: 15:06
 */
class Doorkeeper
{

    /**
     * Build the "user:password" string for HTTP Basic auth against the servlet.
     *
     * The DoorKeeper servlet authenticates callers with the password in the
     * DOORKEEPER_API_PASSWORD docker secret (user "flat"). Read it from the
     * configured password_file when that secret is mounted (production, and the
     * doorkeeper container); otherwise fall back to a plain 'password' config
     * value (used in dev, where the secret is not mounted into the web
     * container).
     *
     * @param array $config the flat_deposit_doorkeeper config
     *
     * @return string
     */
    protected function getUserPwd($config)
    {
        $user = !empty($config['user']) ? $config['user'] : 'flat';
        $password = '';
        if (!empty($config['password_file']) && is_readable($config['password_file'])) {
            $password = rtrim(file_get_contents($config['password_file']), "\r\n");
        } elseif (isset($config['password'])) {
            $password = $config['password'];
        }
        return $user . ':' . $password;
    }

    /**
     * This methods triggest the doorkeeper servlet to create FOXML files for the CMDI and all resources and ingest them.
     *
     * triggering is achieved by executing a curl 'put' response to the service IP
     *
     * @param string $sipId The SIP id
     *
     * @param bool $to Modifier for the ingest procedure. Defines until which action the doorkeeper will run
     *
     * @throws IngestServiceException
     */
    public function triggerServlet($sipId, $to=NULL, $namespace = NULL, $parentFid = NULL) {

        // @FIXME
// Could not extract the default value because it is either indeterminate, or
// not scalar. You'll need to provide a default value in
// config/install/flat_deposit.settings.yml and config/schema/flat_deposit.schema.yml.
$config = \Drupal::config('flat_deposit.settings')->get('flat_deposit_doorkeeper');
        // @FIXME
// Could not extract the default value because it is either indeterminate, or
// not scalar. You'll need to provide a default value in
// config/install/flat_deposit.settings.yml and config/schema/flat_deposit.schema.yml.
$config_general = \Drupal::config('flat_deposit.settings')->get('flat_deposit_general');
        if (is_null($namespace) && is_null($parentFid)) {
        // Use default namespace from config, should not really be happening as there should always be a parent
        	$namespace = $config_general['namespace'];
        }
        elseif (is_null($namespace)) {
        // If no namespace is explicitly passed, derive it from the parent object.
        // The namespace is the leading segment before the first delimiter. Parents
        // may be identified either by a PID ("lat:12345_...") or by a Fedora FID
        // ("lat_12345_..."), so split on the first ':' OR '_' — splitting only on
        // ':' would pass the whole FID (e.g. "lat_12345_comic_green_hornet") as
        // the namespace, which the DoorKeeper then rejects.
        	$arr = preg_split('/[:_]/', $parentFid, 2);
        	$namespace = $arr[0];
        }

        /*
        if($to){
            $query = '?to=' . $to ;
        } else {
            $query = '';
        }
        */

        $query_params = [];
        $query_params['to'] = $to;
        $query_params['ns'] = $namespace;
        $query = http_build_query($query_params);
        if ($query) {
            $query = '?' . $query;
        }
        else {
            $query = '';
        }

        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $config['url'] . $sipId . $query);
        curl_setopt($ch, CURLOPT_PORT, $config['port']);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_HTTPAUTH, CURLAUTH_BASIC);
	curl_setopt($ch, CURLOPT_USERPWD, $this->getUserPwd($config));
        curl_setopt($ch, CURLOPT_PUT, 1);

        $val = curl_exec($ch);

        $httpcode = curl_getinfo($ch, CURLINFO_HTTP_CODE);

        curl_close($ch);

        if ($httpcode != 200 && $httpcode != 202 ) {
            \Drupal::logger('flat_deposit')->error('DoorKeeper rejected SIP @sip with HTTP @status: @response', [
                '@sip' => $sipId,
                '@status' => $httpcode,
                '@response' => mb_substr((string) $val, 0, 2000),
            ]);
            throw new IngestServiceException('System: The archive service could not start processing this bundle. Please try again.');
        } else {
            return TRUE;
        }
    }


    /**
     * HTTP GET Request for doorkeeper REST api
     *
     * @param string $sipId The SIP id
     *
     * @param bool $code_only if true method returns only HTTP response code
     *
     * @return mixed
     */
    public function doGetRequest($sipId, $code_only=FALSE)
    {

        // @FIXME
// Could not extract the default value because it is either indeterminate, or
// not scalar. You'll need to provide a default value in
// config/install/flat_deposit.settings.yml and config/schema/flat_deposit.schema.yml.
$config = \Drupal::config('flat_deposit.settings')->get('flat_deposit_doorkeeper');

        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $config['url'] . $sipId);
        curl_setopt($ch, CURLOPT_PORT, $config['port']);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_HTTPAUTH, CURLAUTH_BASIC);
	curl_setopt($ch, CURLOPT_USERPWD, $this->getUserPwd($config));

        $val = curl_exec($ch);
        $httpcode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        $return = $code_only ? $httpcode : $val;
        return $return;
    }

    /**
     * Performs one non-blocking DoorKeeper status request.
     *
     * @return array{code: int, body: string}
     */
    public function getStatusResponse($sipId): array
    {
        $config = \Drupal::config('flat_deposit.settings')->get('flat_deposit_doorkeeper');
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $config['url'] . $sipId);
        curl_setopt($ch, CURLOPT_PORT, $config['port']);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_HTTPAUTH, CURLAUTH_BASIC);
        curl_setopt($ch, CURLOPT_USERPWD, $this->getUserPwd($config));
        $body = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        return ['code' => $code, 'body' => $body === false ? '' : (string) $body];
    }


    /**
     * Method requesting every 10 seconds doorkeeper status
     *
     *
     * @param string $sipId the SIP id
     *
     * @param int $maxWait number of seconds the client should wait for doorkeeper to finish request
     *
     * todo check return value of doorkeeper
     */
    public function checkStatus(String $sipId, int $maxWait = 1800){

        #initial check request
        $httpcode = $this->doGetRequest($sipId, TRUE);
        $time = 0;

        // loop and wait until doorkeeper signals end of request
        while ($httpcode != 200 && $time <= $maxWait) {
            sleep(5);
            $time = $time + 5;
            $httpcode = $this->doGetRequest($sipId, TRUE);
        };

        // Check time criterion
        if ($time >= $maxWait){
            $message = 'System: The archive service is taking longer than expected. Please try again later or contact support.';
            throw new IngestServiceException ($message);
        }

        // check outcome doorkeeper
        $val = $this->doGetRequest($sipId);
        $xml = simplexml_load_string($val);

        if (!$xml) {
            \Drupal::logger('flat_deposit')->error('DoorKeeper returned invalid status XML for SIP @sip.', [
                '@sip' => $sipId,
            ]);
            throw new IngestServiceException('System: The archive service returned an unreadable response. Please try again.');
        }


        if ((string) $xml['status'] !== 'succeeded') {
            $messages = self::userMessagesFromXml($xml);
            \Drupal::logger('flat_deposit')->error('DoorKeeper processing failed for SIP @sip: @messages', [
                '@sip' => $sipId,
                '@messages' => implode(' | ', $messages),
            ]);
            throw new IngestServiceException(implode("\n", $messages));
        } else {
            $fid = $xml['fid'];

            return $fid;
        }

    }

    /**
     * Extracts curated depositor messages from a DoorKeeper status response.
     *
     * The technical log and stack traces remain in DoorKeeper's devel.log.
     * Only ERROR events emitted through nl.mpi.tla.flat.deposit.user.* are
     * suitable for display in a Drupal report.
     *
     * @return string[]
     *   Deduplicated, categorized messages.
     */
    public static function userMessagesFromXml(\SimpleXMLElement $xml): array
    {
        $messages = [];
        $events = $xml->xpath(
            '//*[local-name()="event" and @level="ERROR" and starts-with(@logger, "nl.mpi.tla.flat.deposit.user.")]'
        ) ?: [];

        foreach ($events as $event) {
            $messageNodes = $event->xpath('./*[local-name()="message"]') ?: [];
            if (!$messageNodes) {
                continue;
            }
            $logger = (string) $event['logger'];
            $category = substr($logger, strrpos($logger, '.') + 1);
            $text = trim(preg_replace('/\s+/', ' ', (string) $messageNodes[0]));
            if ($text === '') {
                continue;
            }
            $messages[] = ucfirst($category) . ': ' . $text;
        }

        $messages = array_values(array_unique($messages));
        if (!$messages) {
            $messages[] = 'System: The bundle could not be processed. Please try again. If the problem continues, contact support.';
        }
        return array_slice($messages, 0, 10);
    }

}
