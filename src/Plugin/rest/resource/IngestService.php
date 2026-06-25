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
 *     "canonical" = "/api/flat_deposit/ingest",
 *     "create" = "/api/flat_deposit/ingest",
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
        // compatibility with existing callers (see send_request() in
        // inc/flat_bundle_action_helpers.inc); it now holds a flat_bundle or
        // flat_collection entity ID.
        $nid = $data['nid'];
        $test = $data['test'];

        // transform parameter test
        $test = ($test == 'Validate bundle') ? TRUE : FALSE;

        // Load the staging entity: bundles first, collections as fallback.
        $node = \Drupal::entityTypeManager()->getStorage('flat_bundle')->load($nid);
        if ($node) {
            $sipType = 'Bundle';
        } else {
            $node = \Drupal::entityTypeManager()->getStorage('flat_collection')->load($nid);
            $sipType = 'Collection';
        }

        if (!$node) {
            return new \Drupal\rest\ResourceResponse(['error' => 'Staging entity not found'], 404);
        }

        // SECURITY: authorise the *authenticated* caller against this entity.
        // The deposit/ingest staging entities (flat_bundle/flat_collection)
        // are owned by their depositor, so require ownership (which passes
        // administrators and the superuser). Never trust an identity supplied
        // in the request body.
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

        // get fedora ID of the parent collection (islandora_object node)
        $collection_node = $node->get('flat_parent')->entity;
        // @TODO get actual flat_fid once it is added as a property of the collection node
        //$collection_fid = $collection_node->get('flat_fid')->value;
        $collection_fid = "lat:12345";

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

        $try = $ingest_client->requestSipIngest($info);

        $response = new ResourceResponse();
        $response->setStatusCode(201); // Created (resource created successfully)
        return $response;
    }
}
