<?php

namespace Drupal\flat_deposit\Helper;

use Drupal\node\Entity\Node;
use Drupal\node\NodeInterface;
use Drupal\Core\Site\Settings;
use Drupal\Core\Url;

/**
 * Drupal-side lookups replacing the former Fedora/Tuque queries.
 *
 * Repository hierarchy lookups use Drupal entities as the source of truth so
 * deposit forms do not depend on Search API/Solr availability or freshness.
 */
class FlatUtils
{

    /**
     * Returns the public Fedora-addressed URL for a repository node.
     */
    public static function repositoryUrl(NodeInterface $node, array $options = []): Url
    {
        if (\Drupal::hasService('flat_browser.repository_url')) {
            return \Drupal::service('flat_browser.repository_url')->node($node, $options);
        }
        return $node->toUrl('canonical', $options);
    }

    /**
     * Retrieves the titles of all children of a given collection node.
     *
     * @param int|string $nid
     *   Node ID of the collection (islandora_object) node.
     * @param string|null $exclude_fid
     *   Exact Fedora identifier of the archived bundle being updated, if any.
     *
     * @return array|false
     *   The titles of all member nodes, or FALSE when the lookup fails.
     */
    public static function getChildrenTitles($nid, ?string $exclude_fid = NULL)
    {
        try {
            $storage = \Drupal::entityTypeManager()->getStorage('node');
            $ids = $storage->getQuery()
                ->accessCheck(FALSE)
                ->condition('field_member_of', $nid)
                ->execute();

            $titles = [];
            foreach ($storage->loadMultiple($ids) as $node) {
                if ($exclude_fid !== NULL && $exclude_fid !== ''
                    && $node->hasField('field_fid')
                    && (string) $node->get('field_fid')->value === $exclude_fid) {
                    continue;
                }
                $titles[] = (string) $node->label();
            }
            return $titles;
        }
        catch (\Throwable $exception) {
            \Drupal::logger('flat_deposit')->error('Unable to load child titles for parent node @nid: @message', [
                '@nid' => $nid,
                '@message' => $exception->getMessage(),
            ]);
            return FALSE;
        }
    }

    /**
     * Returns the parent islandora_object node id for a child node.
     *
     * Follows field_member_of; if the node has multiple parents the first is
     * returned. Returns FALSE when the node has no parent (top-level).
     *
     * @param int|string $nid
     *   Node ID of the child islandora_object node.
     *
     * @return int|false
     */
    public static function getParentNid($nid)
    {
        $node = Node::load($nid);
        if (!$node || !$node->hasField('field_member_of') || $node->get('field_member_of')->isEmpty()) {
            return false;
        }
        $target = $node->get('field_member_of')->target_id;
        return $target !== NULL ? (int) $target : false;
    }

    /**
     * Returns the Fedora identifier (field_fid) of the child node's parent.
     *
     * @param int|string $nid
     *   Node ID of the child islandora_object node.
     *
     * @return string|false
     *   The parent's field_fid value, or FALSE when the node has no parent or
     *   the parent carries no FID.
     */
    public static function getParentFid($nid)
    {
        $parent_nid = self::getParentNid($nid);
        if ($parent_nid === false) {
            return false;
        }
        $parent = Node::load($parent_nid);
        if (!$parent || !$parent->hasField('field_fid') || $parent->get('field_fid')->isEmpty()) {
            return false;
        }
        return (string) $parent->get('field_fid')->value;
    }

    /**
     * Returns the node's current handle (persistent identifier), read from the
     * MdSelfLink of the node's CMDI datastream in Fedora.
     *
     * Do NOT derive handles from field_fid: the DoorKeeper's EPIC integration
     * mints a fresh UUID (with dashes) per ingest and stores it as the CMDI's
     * MdSelfLink, unrelated to the field_fid string. Reading MdSelfLink is the
     * only reliable way to reference the current handle in IsPartOf.
     *
     * @param int|string $nid
     *   Node ID of the islandora_object node.
     *
     * @return string|false
     *   The handle URL (e.g. "https://hdl.handle.net/12345/<uuid>"), or FALSE
     *   when the node has no CMDI or MdSelfLink is empty.
     */
    public static function getHandle($nid)
    {
        $xml = self::getCmdiFile($nid);
        if (!is_string($xml) || $xml === '') {
            return false;
        }
        // Handle simple namespace-prefixed or default-namespace CMDIs; the
        // MdSelfLink is unique enough that a plain regex suffices here and
        // avoids a full DOM parse just to read one element.
        if (preg_match('#<(?:cmd:)?MdSelfLink[^>]*>([^<]+)</(?:cmd:)?MdSelfLink>#', $xml, $m)) {
            $handle = trim($m[1]);
            return $handle !== '' ? $handle : false;
        }
        return false;
    }

    /**
     * Returns the parent's current handle. Convenience wrapper for callers
     * building an IsPartOf reference on a child SIP.
     *
     * @return string|false
     */
    public static function getParentHandle($nid)
    {
        $parent_nid = self::getParentNid($nid);
        if ($parent_nid === false) {
            return false;
        }
        return self::getHandle($parent_nid);
    }

    /**
     * Reverse lookup: given a Fedora identifier string (as stored in
     * field_fid), return the owning Drupal node id.
     *
     * Used by the ingest pipeline where the parent is passed by FID rather
     * than nid (SIP.php only carries the parentFid string).
     *
     * @param string $fid
     * @return int|false
     */
    public static function getParentNidByFid($fid)
    {
        if ($fid === NULL || $fid === '') {
            return false;
        }
        // Drupal's PostgreSQL entity query translates string equality into
        // ILIKE. For this exact identifier lookup that prevents PostgreSQL
        // from using the existing field_fid_value B-tree index and can result
        // in a full scan of node__field_fid. Query the field table directly so
        // the indexed equality operator is retained.
        $nid = \Drupal::database()
            ->select('node__field_fid', 'fid')
            ->fields('fid', ['entity_id'])
            ->condition('fid.bundle', 'islandora_object')
            ->condition('fid.deleted', 0)
            ->condition('fid.field_fid_value', (string) $fid, '=')
            ->range(0, 1)
            ->execute()
            ->fetchField();

        return $nid === FALSE ? FALSE : (int) $nid;
    }

    /**
     * Fetches the node's CMDI XML from Fedora.
     *
     * The CMDI record is stored in Fedora as the "CMD" binary child of the
     * node's own Fedora resource, deposited by the DoorKeeper. flat_deposit
     * fetches it directly from the configured Fedora REST endpoint using a
     * JWT minted for the Fedora reader account — the chullo / flysystem-fedora
     * stack is intentionally not on the read path here.
     *
     * @param int|string $nid
     *   Node ID of the islandora_object node.
     *
     * @return string|false
     *   The CMDI XML as a string, or FALSE if the node has no FID or the
     *   fetch fails.
     */
    public static function getCmdiFile($nid)
    {
        $node = Node::load($nid);
        if (!$node || !$node->hasField('field_fid') || $node->get('field_fid')->isEmpty()) {
            return false;
        }
        $fid = $node->get('field_fid')->value;

        $fcrepo_env = '/run/s6/container_environment/DRUPAL_DEFAULT_FCREPO_URL';
        if (!is_file($fcrepo_env)) {
            \Drupal::logger('flat_deposit')->error('Cannot fetch CMD: Fedora URL not configured.');
            return false;
        }
        $base = rtrim(trim((string) file_get_contents($fcrepo_env)), '/');
        // Fedora only trusts tokens carrying the fedoraadmin role, which most
        // Drupal users (even administrators) lack. Callers have already
        // checked the real user's access to this node, so mint the token as
        // the trusted Fedora reader account, like the viewers and ZIP download.
        $mint = static fn() => \Drupal::service('jwt.authentication.jwt')->generateToken();
        try {
            $jwt = \Drupal::hasService('flat_permissions.fedora_reader')
                ? \Drupal::service('flat_permissions.fedora_reader')->runAs($mint)
                : $mint();
        }
        catch (\RuntimeException $e) {
            \Drupal::logger('flat_deposit')->error('Cannot fetch CMD: @m', ['@m' => $e->getMessage()]);
            return false;
        }

        $ch = curl_init("$base/$fid/CMD");
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => TRUE,
            CURLOPT_HTTPHEADER => [
                "Authorization: Bearer $jwt",
                // The DoorKeeper stores CMD as application/x-cmdi+xml; ask for
                // any XML so Fedora's content negotiation doesn't return 406.
                'Accept: application/x-cmdi+xml, application/xml;q=0.5, */*;q=0.1',
            ],
        ] + self::fedoraTlsOptions());
        $body = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        curl_close($ch);

        if ($code !== 200 || $body === FALSE) {
            \Drupal::logger('flat_deposit')->warning('CMD fetch for node @nid (fid @fid) returned HTTP @code @error', [
                '@nid' => $nid,
                '@fid' => $fid,
                '@code' => $code,
                '@error' => $error,
            ]);
            return false;
        }

        return $body;
    }

    /**
     * cURL TLS options for requests to Fedora, which carry a user JWT.
     *
     * Peer and host verification are always on. A Fedora certificate signed
     * by a CA outside the system trust store (a local development CA) is
     * trusted by naming a PEM bundle in settings.php, for example:
     * @code
     * $settings['flat_deposit_fedora_ca_bundle'] = '/usr/local/share/ca-certificates/rootCA.pem';
     * @endcode
     */
    public static function fedoraTlsOptions(): array
    {
        $options = [
            CURLOPT_SSL_VERIFYPEER => TRUE,
            CURLOPT_SSL_VERIFYHOST => 2,
        ];
        $bundle = Settings::get('flat_deposit_fedora_ca_bundle');
        if (is_string($bundle) && $bundle !== '') {
            $options[CURLOPT_CAINFO] = $bundle;
        }
        return $options;
    }
}
