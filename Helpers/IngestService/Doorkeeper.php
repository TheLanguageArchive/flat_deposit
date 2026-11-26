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
     * Seconds to wait for a TCP connection to DoorKeeper.
     */
    const CONNECT_TIMEOUT = 10;

    /**
     * Seconds one DoorKeeper request may take in total.
     *
     * PUT only starts the flow (DoorKeeper answers 202 and works in the
     * background) and GET only reads its status, so both return quickly
     * unless DoorKeeper or the network is unhealthy.
     */
    const REQUEST_TIMEOUT = 30;

    /**
     * Returns [connect, total] timeouts in seconds for one request.
     *
     * @param int|null $timeout
     *   A shorter total budget (for example the rest of a bounded wait).
     */
    public static function requestTimeouts(?int $timeout = NULL): array
    {
        $total = max(1, min(self::REQUEST_TIMEOUT, $timeout ?? self::REQUEST_TIMEOUT));
        return [min(self::CONNECT_TIMEOUT, $total), $total];
    }

    /**
     * Applies connect and total timeouts so no caller can hang on DoorKeeper.
     */
    protected function applyTimeouts($ch, ?int $timeout = NULL): void
    {
        [$connect, $total] = self::requestTimeouts($timeout);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, $connect);
        curl_setopt($ch, CURLOPT_TIMEOUT, $total);
    }

    /**
     * Read servlet credentials from the deployment secret, never Drupal config.
     *
     * The servlet uses the fixed service username "flat". Deployments may
     * override the secret file location through DOORKEEPER_API_PASSWORD_FILE;
     * both Compose profiles mount the same default secret into Drupal.
     */
    protected function getUserPwd(): string
    {
        $path = getenv('DOORKEEPER_API_PASSWORD_FILE');
        $path = is_string($path) && $path !== ''
            ? $path
            : '/run/secrets/DOORKEEPER_API_PASSWORD';

        // PHP-FPM workers are long lived. Do not let a cached negative stat
        // result survive a secret being mounted or replaced at runtime.
        clearstatcache(TRUE, $path);
        $password = @file_get_contents($path);
        if ($password !== FALSE) {
            $password = rtrim($password, "\r\n");
            if ($password !== '') {
                return 'flat:' . $password;
            }
        }

        throw new \RuntimeException(
            'DoorKeeper authentication secret is missing, empty, or unreadable. ' .
            sprintf(
                'Path: %s (file=%s, readable=%s, read=%s, bytes=%d). ',
                $path,
                is_file($path) ? 'yes' : 'no',
                is_readable($path) ? 'yes' : 'no',
                $password === FALSE ? 'failed' : 'success',
                $password === FALSE ? 0 : strlen($password)
            ) .
            'Contact the deployment administrator.'
        );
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
    public function triggerServlet($sipId, $to=NULL, $namespace = NULL, $parentFid = NULL, $bundleName = NULL, $from = NULL) {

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
        if ($from !== NULL) {
            $query_params['from'] = $from;
        }
        $query_params['to'] = $to;
        $query_params['ns'] = $namespace;
        if (!is_null($bundleName) && trim((string) $bundleName) !== '') {
            $query_params['bundleName'] = (string) $bundleName;
        }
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
	curl_setopt($ch, CURLOPT_USERPWD, $this->getUserPwd());
        curl_setopt($ch, CURLOPT_PUT, 1);
        $this->applyTimeouts($ch);

        $val = curl_exec($ch);

        $httpcode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curl_errno = curl_errno($ch);
        $curl_error = $val === false ? curl_error($ch) : '';

        curl_close($ch);

        if ($httpcode != 200 && $httpcode != 202 ) {
            \Drupal::logger('flat_deposit')->error('DoorKeeper rejected SIP @sip with HTTP @status: @response', [
                '@sip' => $sipId,
                '@status' => $httpcode,
                '@response' => $curl_error !== '' ? 'transport error: ' . $curl_error : mb_substr((string) $val, 0, 2000),
            ]);
            $could_not_connect = in_array($curl_errno, [CURLE_COULDNT_RESOLVE_HOST, CURLE_COULDNT_RESOLVE_PROXY, CURLE_COULDNT_CONNECT], TRUE);
            if (($val === FALSE && !$could_not_connect) || $httpcode === 408 || $httpcode === 409 || $httpcode >= 500) {
                throw new IngestPendingException('System: The archive service has not confirmed whether it received the submission.');
            }
            throw new IngestServiceException('System: The archive service could not start processing this submission. Please try again.');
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
    public function doGetRequest($sipId, $code_only=FALSE, ?int $timeout=NULL)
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
	curl_setopt($ch, CURLOPT_USERPWD, $this->getUserPwd());
        $this->applyTimeouts($ch, $timeout);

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
        curl_setopt($ch, CURLOPT_USERPWD, $this->getUserPwd());
        $this->applyTimeouts($ch);
        $body = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        return ['code' => $code, 'body' => $body === false ? '' : (string) $body];
    }


    /**
     * Poll DoorKeeper status once per second.
     *
     *
     * @param string $sipId the SIP id
     *
     * @param int $maxWait number of seconds (wall-clock) the client should wait for doorkeeper to finish request
     *
     * @throws IngestPendingException when DoorKeeper has not finished within $maxWait
     */
    public function checkStatus(String $sipId, int $maxWait = 1800){

        // Bound the wait by wall-clock time, including slow status requests.
        $deadline = time() + max(1, $maxWait);

        #initial check request
        $httpcode = $this->doGetRequest($sipId, TRUE, max(1, $deadline - time()));

        // loop and wait until doorkeeper signals end of request
        while ($httpcode != 200 && time() < $deadline) {
            sleep(1);
            if (time() >= $deadline) {
                break;
            }
            $httpcode = $this->doGetRequest($sipId, TRUE, max(1, $deadline - time()));
        };

        // Check time criterion. DoorKeeper may still be working on the SIP:
        // callers must not resubmit it (see PendingIngest).
        if ($httpcode != 200){
            $message = 'System: The archive service is taking longer than expected. Please try again later or contact support.';
            throw new IngestPendingException ($message);
        }

        // check outcome doorkeeper
        $val = $this->doGetRequest($sipId);
        $xml = @simplexml_load_string((string) $val);

        if (!$xml || !in_array((string) $xml['status'], ['succeeded', 'failed'], TRUE)) {
            \Drupal::logger('flat_deposit')->error('DoorKeeper returned invalid status XML for SIP @sip.', [
                '@sip' => $sipId,
            ]);
            throw new IngestPendingException('System: The archive service has not confirmed the final result.');
        }


        if ((string) $xml['status'] !== 'succeeded') {
            $messages = self::userMessagesFromXml($xml, $sipId);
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
    public static function userMessagesFromXml(\SimpleXMLElement $xml, ?string $sipId = NULL): array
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
            // DoorKeeper's per-run log reference is not the SIP directory ID.
            // Reports must point operators to the reusable staged bag instead.
            if ($sipId !== NULL && $sipId !== '') {
                $text = preg_replace('/\breference\s+SIP_[a-f0-9-]+\b/i', 'reference ' . $sipId, $text);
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
