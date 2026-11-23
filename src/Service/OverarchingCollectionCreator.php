<?php

namespace Drupal\flat_deposit\Service;

use Drupal\Component\Uuid\UuidInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountSwitcherInterface;
use Drupal\Core\Site\Settings;
use Drupal\jwt\Authentication\Provider\JwtAuth;
use Drupal\node\NodeInterface;
use GuzzleHttp\HandlerStack;
use Islandora\Chullo\FedoraApi;
use Islandora\Chullo\IFedoraApi;
use Drupal\islandora\Flysystem\Fedora as IslandoraFedora;
use Psr\Log\LoggerInterface;

/**
 * Creates an overarching collection: a name and a description, no CMDI.
 *
 * The collection is written straight to Fedora (properties and a DC
 * datastream, deliberately without a CMD datastream, like the repository
 * root) and mirrored as a Drupal repository item below its parent. The
 * DoorKeeper never locks or rewrites a parent without CMD, so deposits below
 * it work as they do below the root.
 *
 * The Fedora identifier and handle are minted here from the parent's
 * namespace and handle prefix. The handle is not registered with EPIC.
 */
final class OverarchingCollectionCreator {

  public function __construct(
    private readonly JwtAuth $jwt,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly AccountSwitcherInterface $accountSwitcher,
    private readonly ConfigFactoryInterface $configFactory,
    private readonly UuidInterface $uuid,
    private readonly LoggerInterface $logger,
  ) {}

  /**
   * Whether the parent has a CMD datastream in Fedora.
   *
   * An overarching collection may only be created below a parent that has
   * none either (the root or another overarching collection).
   *
   * @return bool|null
   *   NULL when that cannot be determined.
   */
  public function parentHasCmd(NodeInterface $parent): ?bool {
    $fid = $parent->hasField('field_fid') ? trim((string) $parent->get('field_fid')->value) : '';
    if ($fid === '') {
      return NULL;
    }
    try {
      $status = $this->runAsWriter(fn() => $this->fedoraApi()->getResourceHeaders($fid . '/CMD')->getStatusCode());
    }
    catch (\Throwable $e) {
      $this->logger->warning('Cannot check the CMD datastream of @fid: @m', ['@fid' => $fid, '@m' => $e->getMessage()]);
      return NULL;
    }
    return match (TRUE) {
      $status === 200 => TRUE,
      $status === 404 => FALSE,
      default => NULL,
    };
  }

  /**
   * Creates the collection and returns its Drupal node.
   *
   * @throws \RuntimeException
   *   When the parent is unsuitable or Fedora or Drupal refuses the write.
   */
  public function create(NodeInterface $parent, string $title, string $description, int $owner_uid): NodeInterface {
    $title = trim($title);
    $description = trim($description);
    if ($title === '') {
      throw new \RuntimeException('A collection needs a name.');
    }
    $parent_fid = $parent->hasField('field_fid') ? trim((string) $parent->get('field_fid')->value) : '';
    if ($parent_fid === '') {
      throw new \RuntimeException('The parent collection has no Fedora identifier.');
    }
    if ($this->parentHasCmd($parent) !== FALSE) {
      throw new \RuntimeException('Overarching collections can only be created below a parent without CMDI.');
    }

    [$namespace, $prefix] = $this->namespaceAndPrefix($parent_fid);
    $uuid = $this->uuid->generate();
    $fid = $namespace . '_' . $prefix . '_' . str_replace('-', '_', $uuid);
    $handle = $prefix . '/' . $uuid;

    $this->createFedoraObject($fid, $parent_fid, $handle, $title, $description);
    try {
      return $this->createNode($parent, $fid, $handle, $title, $description, $owner_uid);
    }
    catch (\Throwable $e) {
      // Do not leave a Fedora object without a Drupal item behind.
      $this->logger->error('Creating the Drupal node for @fid failed: @m; removing the Fedora object.', ['@fid' => $fid, '@m' => $e->getMessage()]);
      try {
        $this->runAsWriter(function () use ($fid): void {
          $api = $this->fedoraApi();
          $api->deleteResource($fid);
          $api->deleteResource($fid . '/fcr:tombstone');
        });
      }
      catch (\Throwable $cleanup) {
        $this->logger->error('Removing @fid failed: @m', ['@fid' => $fid, '@m' => $cleanup->getMessage()]);
      }
      throw new \RuntimeException('The Drupal item could not be created: ' . $e->getMessage(), 0, $e);
    }
  }

  /**
   * The namespace and handle prefix new identifiers use.
   *
   * Settings win ($settings['flat_deposit_namespace'] and
   * $settings['flat_deposit_handle_prefix']); otherwise they are read from a
   * parent identifier of the form <namespace>_<prefix>_<uuid>, which is how
   * this stack mints them.
   *
   * @return array{0: string, 1: string}
   */
  private function namespaceAndPrefix(string $parent_fid): array {
    $namespace = Settings::get('flat_deposit_namespace');
    $prefix = Settings::get('flat_deposit_handle_prefix');
    if (is_string($namespace) && is_string($prefix) && $namespace !== '' && $prefix !== '') {
      return [$namespace, $prefix];
    }
    if (preg_match('/^([a-z]+)_(\d+)_[0-9a-f]{8}(?:_[0-9a-f]{4}){3}_[0-9a-f]{12}$/', $parent_fid, $m)) {
      return [$m[1], $m[2]];
    }
    throw new \RuntimeException("Cannot derive the namespace and handle prefix from the parent identifier '$parent_fid'. Set \$settings['flat_deposit_namespace'] and \$settings['flat_deposit_handle_prefix'].");
  }

  private function createFedoraObject(string $fid, string $parent_fid, string $handle, string $title, string $description): void {
    $turtle = "@prefix dc: <http://purl.org/dc/elements/1.1/> .\n"
      . "@prefix fmodel: <info:fedora/fedora-system:def/model#> .\n"
      . "@prefix rel: <info:fedora/fedora-system:def/relations-external#> .\n"
      . "<>\n"
      . '  dc:title ' . self::literal($title) . " ;\n"
      . ($description !== '' ? '  dc:description ' . self::literal($description) . " ;\n" : '')
      . '  dc:identifier ' . self::literal('https://hdl.handle.net/' . $handle) . " ;\n"
      . '  fmodel:label ' . self::literal('hdl:' . $handle) . " ;\n"
      . "  fmodel:hasModel \"info:fedora/islandora:collectionCModel\" ;\n"
      . '  rel:isMemberOfCollection <' . $parent_fid . "> .\n";

    $dc = '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
      . '<oai_dc:dc xmlns:oai_dc="http://www.openarchives.org/OAI/2.0/oai_dc/" xmlns:dc="http://purl.org/dc/elements/1.1/">'
      . '<dc:title>' . htmlspecialchars($title, ENT_XML1 | ENT_QUOTES, 'UTF-8') . '</dc:title>'
      . ($description !== '' ? '<dc:description>' . htmlspecialchars($description, ENT_XML1 | ENT_QUOTES, 'UTF-8') . '</dc:description>' : '')
      . '</oai_dc:dc>';

    $this->runAsWriter(function () use ($fid, $turtle, $dc): void {
      $api = $this->fedoraApi();
      $this->expect($api->saveResource($fid, $turtle, ['Content-Type' => 'text/turtle']), "creating $fid");
      try {
        $this->expect($api->saveResource($fid . '/DC', $dc, ['Content-Type' => 'application/xml']), "creating $fid/DC");
      }
      catch (\Throwable $e) {
        $api->deleteResource($fid);
        $api->deleteResource($fid . '/fcr:tombstone');
        throw $e;
      }
    });
  }

  private function createNode(NodeInterface $parent, string $fid, string $handle, string $title, string $description, int $owner_uid): NodeInterface {
    $terms = $this->entityTypeManager->getStorage('taxonomy_term')
      ->loadByProperties(['vid' => 'islandora_models', 'name' => 'Collection']);
    if (!$terms) {
      throw new \RuntimeException('The islandora_models term "Collection" does not exist.');
    }
    $node = $this->entityTypeManager->getStorage('node')->create([
      'type' => 'islandora_object',
      'title' => $title,
      'uid' => $owner_uid,
      'status' => 1,
      'field_fid' => $fid,
      'field_handle' => 'https://hdl.handle.net/' . $handle,
      'field_model' => reset($terms)->id(),
      'field_member_of' => $parent->id(),
      'field_description' => $description,
    ]);
    $node->save();
    return $node;
  }

  /** A Turtle string literal. */
  private static function literal(string $value): string {
    return '"' . strtr($value, ['\\' => '\\\\', '"' => '\\"', "\n" => '\\n', "\r" => '\\r', "\t" => '\\t']) . '"';
  }

  private function expect($response, string $what): void {
    if (!in_array($response->getStatusCode(), [200, 201, 204], TRUE)) {
      throw new \RuntimeException("Fedora returned HTTP {$response->getStatusCode()} while $what.");
    }
  }

  private function fedoraApi(): IFedoraApi {
    $settings = Settings::get('flysystem', []);
    $root = $settings['fedora']['config']['root'] ?? NULL;
    if (!is_string($root) || trim($root) === '') {
      throw new \RuntimeException('Islandora Fedora Flysystem is not configured.');
    }
    $stack = HandlerStack::create();
    $stack->push(IslandoraFedora::addJwt($this->jwt));
    return FedoraApi::createWithHandler($root, $stack);
  }

  /** Runs as the account flat_permissions uses for Fedora writes. */
  private function runAsWriter(callable $callback): mixed {
    $username = trim((string) $this->configFactory->get('flat_permissions.settings')->get('fedora_write_user'));
    $account = NULL;
    if ($username !== '') {
      $accounts = $this->entityTypeManager->getStorage('user')->loadByProperties(['name' => $username]);
      $account = reset($accounts) ?: NULL;
    }
    $account ??= $this->entityTypeManager->getStorage('user')->load(1);
    if ($account === NULL) {
      throw new \RuntimeException('No Drupal account is available for Fedora writes.');
    }
    $this->accountSwitcher->switchTo($account);
    try {
      return $callback();
    }
    finally {
      $this->accountSwitcher->switchBack();
    }
  }

}
