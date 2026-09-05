<?php

/**
 * Ingest service
 */

namespace Drupal\flat_deposit\Plugin\rest\resource;

use Drupal\rest\Plugin\ResourceBase;
use Drupal\rest\ResourceResponse;
use Drupal\file\Entity\File;
use Drupal\flat_deposit\Access\DepositWriteAccessTrait;

/**
 * Provides a Ingest Service resource.
 *
 * @RestResource(
 * id = "ingest_service",
 * label = @Translation("Ingest Service"),
 *   uri_paths = {
 *     "canonical" = "/api/deposit/ingest",
 *     "create" = "/api/deposit/ingest",
 *   }
 * )
 */
class IngestService extends ResourceBase
{
    use DepositWriteAccessTrait;

    /**
     * Responds to entity GET requests.
     * @return \Drupal\rest\ResourceResponse
     */
    public function get()
    {
        $response = ['message' => 'Hello, this is a rest service'];
        return new ResourceResponse($response);
    }

    /**
     * 
     * @Post
     * @Permission("use deposit module");
     * @return \Drupal\rest\ResourceResponse
     */
    public function post($data)
    {

        // Access and validate data from the request body
        if (!isset($data['nid'])) {
            return new \Drupal\rest\ResourceResponse(['error' => 'Missing required parameter nid'], 400);
        }

        // Info from Post request. The key is still named 'nid' for backward
        // compatibility with existing callers (see
        // Helper\BundleActionHelper::send_request()); it now holds a
        // flat_bundle entity ID. Collection ingests do not pass through this
        // endpoint: they are sent to the Doorkeeper directly by the
        // collection forms.
        $nid = $data['nid'];
        $test = $data['test'];

        // transform parameter test
        $test = ($test == 'Validate bundle') ? TRUE : FALSE;

        $node = \Drupal::entityTypeManager()->getStorage('flat_bundle')->load($nid);
        $sipType = 'Bundle';

        if (!$node) {
            return new \Drupal\rest\ResourceResponse(['error' => 'Staging entity not found'], 404);
        }

        // SECURITY: authorise the *authenticated* caller against this entity.
        // The flat_bundle staging entities are owned by their depositor, so
        // require ownership (which passes administrators and the superuser).
        // Never trust an identity supplied in the request body.
        $current_user = \Drupal::currentUser();
        if (!$this->accountOwnsEntity($node, $current_user)) {
            throw new \Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException('You do not have permission to ingest this bundle.');
        }

        // The user that triggered the ingest is the authenticated caller, not a
        // value taken from the (spoofable) request body.
        $loggedin_user = $current_user->getAccountName();

        // get owner name from entity
        $sipOwner = \Drupal::entityTypeManager()->getStorage('user')->load($node->getOwnerId());
        $sipOwnerName = $sipOwner->getAccountName();

        // get full record cmdi file path from the entity's file field
        $cmdi = $node->get('flat_cmdi_file')->target_id;
        if ($cmdi) {
            $cmdi_file = File::load($cmdi);
            $cmdi_url = $cmdi_file->getFileUri();
        } else {
            $cmdi_url = '';
        }

        // get FLAT PID of the parent collection (islandora_object node), used
        // by the SIP as the IsPartOf target so the DoorKeeper attaches the
        // bundle under the right collection.
        $collection_node = $node->get('flat_parent')->entity;
        $collection_fid = '';
        if ($collection_node && $collection_node->hasField('field_fid') && !$collection_node->get('field_fid')->isEmpty()) {
            $collection_fid = $collection_node->get('field_fid')->value;
        }
        if (!$collection_fid) {
            return new \Drupal\rest\ResourceResponse(['error' => 'Parent collection has no Fedora identifier (field_fid); cannot determine IsPartOf target'], 400);
        }

        // instantiate client
        \Drupal::moduleHandler()->loadInclude('flat_deposit', 'php', 'Helpers/IngestService/IngestClient');

        try {
            $ingest_client = new \IngestClient($sipType, $sipOwnerName, $cmdi_url, $collection_fid, $test);
        } catch (\IngestServiceException $exception) {
            $response = new \Drupal\rest\ResourceResponse(['error' => 'Ingest client operation failed'], 400); // Bad Request
            return $response;
        }

        // set ingest parameters
        $info['loggedin_user'] = $loggedin_user;
        $info['nid'] = $nid;

        // A failure anywhere in the deposit flow throws an
        // IngestServiceException; report it rather than returning 201 Created.
        try {
            $ingest_client->requestSipIngest($info);
        } catch (\IngestServiceException $exception) {
            return new \Drupal\rest\ResourceResponse(['error' => 'Ingest failed: ' . $exception->getMessage()], 500);
        }

        $response = new ResourceResponse();
        $response->setStatusCode(201); // Created (resource created successfully)
        return $response;
    }
}
