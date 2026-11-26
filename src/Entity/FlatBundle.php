<?php

namespace Drupal\flat_deposit\Entity;

use Drupal\Core\Entity\ContentEntityBase;
use Drupal\Core\Entity\EntityChangedTrait;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Field\BaseFieldDefinition;
use Drupal\Core\Url;
use Drupal\flat_deposit\Helper\FlatBundleHelper;
use Drupal\flat_deposit\Helper\StagingPath;
use Drupal\flat_deposit\Helper\UnsafeStagingPathException;
use Drupal\flat_deposit\Ingest\BundleIngestProcessor;
use Drupal\user\EntityOwnerTrait;

/**
 * The FLAT bundle staging entity.
 *
 * Replaces the former 'flat_bundle' node type. A flat_bundle entity is the
 * staging record for a deposit: it tracks the data location, the CMDI
 * metadata file and the ingest status until the bundle is archived (after
 * which the entity is deleted by the ingest pipeline).
 *
 * @ContentEntityType(
 *   id = "flat_bundle",
 *   label = @Translation("FLAT Bundle"),
 *   label_collection = @Translation("FLAT Bundles"),
 *   base_table = "flat_bundle",
 *   admin_permission = "admin deposit module",
 *   internal = TRUE,
 *   entity_keys = {
 *     "id" = "id",
 *     "uuid" = "uuid",
 *     "label" = "title",
 *     "owner" = "uid",
 *     "uid" = "uid",
 *   },
 *   handlers = {
 *     "view_builder" = "Drupal\Core\Entity\EntityViewBuilder",
 *     "list_builder" = "Drupal\flat_deposit\FlatBundleListBuilder",
 *     "views_data" = "Drupal\views\EntityViewsData",
 *     "access" = "Drupal\flat_deposit\Access\FlatDepositEntityAccessControlHandler",
 *     "form" = {
 *       "default" = "Drupal\flat_deposit\Form\Entity\FlatBundleForm",
 *       "add" = "Drupal\flat_deposit\Form\Entity\FlatBundleForm",
 *       "edit" = "Drupal\flat_deposit\Form\Entity\FlatBundleForm",
 *       "delete" = "Drupal\flat_deposit\Form\Entity\FlatBundleDeleteForm",
 *     },
 *     "route_provider" = {
 *       "html" = "Drupal\Core\Entity\Routing\DefaultHtmlRouteProvider",
 *     },
 *   },
 *   links = {
 *     "canonical" = "/deposit/bundle/{flat_bundle}",
 *     "add-form" = "/deposit/bundle/add",
 *     "edit-form" = "/deposit/bundle/{flat_bundle}/edit",
 *     "delete-form" = "/deposit/bundle/{flat_bundle}/delete",
 *     "collection" = "/admin/content/deposit-bundles",
 *   },
 * )
 */
class FlatBundle extends ContentEntityBase implements FlatBundleInterface {

  use EntityChangedTrait;
  use EntityOwnerTrait;

  const STATUS_OPEN = 'open';
  const STATUS_FAILED = 'failed';
  const STATUS_ARCHIVE_FAILED = 'archive_failed';
  const STATUS_VALIDATING = 'validating';
  const STATUS_VALID = 'valid';
  const STATUS_ARCHIVING = 'archiving';
  /**
   * Legacy machine value retained for bundles queued before STATUS_ARCHIVING.
   */
  const STATUS_PROCESSING = 'processing';
  const STATUS_ARCHIVED = 'archived';

  /**
   * Statuses in which a DoorKeeper job may be reading the staged data.
   */
  const PROCESSING_STATUSES = [
    self::STATUS_VALIDATING,
    self::STATUS_ARCHIVING,
    self::STATUS_PROCESSING,
  ];

  /**
   * {@inheritdoc}
   */
  public function getStatus() {
    return $this->get('flat_bundle_status')->value;
  }

  /**
   * {@inheritdoc}
   */
  public function setStatus($status) {
    $this->set('flat_bundle_status', $status);
    if ($status === self::STATUS_OPEN) {
      $this->set('flat_validated_sip_id', NULL);
      $this->set('flat_validation_fingerprint', NULL);
    }
    return $this;
  }

  /**
   * {@inheritdoc}
   */
  public function getParentNode() {
    return $this->get('flat_parent')->entity;
  }

  /**
   * {@inheritdoc}
   */
  public function getLocation() {
    return $this->get('flat_location')->value;
  }

  /**
   * {@inheritdoc}
   */
  public function getTitle() {
    return $this->label();
  }

  /**
   * {@inheritdoc}
   */
  public function isProcessing(): bool {
    return in_array($this->getStatus(), self::PROCESSING_STATUSES, TRUE);
  }

  /**
   * {@inheritdoc}
   */
  public function hasUnsettledJob(): bool {
    if ($this->isNew() || !\Drupal::hasService('flat_deposit.ingest_job_store')) {
      return FALSE;
    }
    $job = \Drupal::service('flat_deposit.ingest_job_store')
      ->get(BundleIngestProcessor::JOB_KEY_PREFIX . $this->id());
    return BundleIngestProcessor::jobBlocksChanges(is_array($job) ? $job : NULL);
  }

  /**
   * {@inheritdoc}
   */
  public function isLockedForChanges(): bool {
    return $this->isProcessing() || $this->hasUnsettledJob();
  }

  /**
   * {@inheritdoc}
   *
   * Backstop for creation paths that do not run entity validation: a new or
   * renamed bundle must never get a name that escapes its staging directory.
   * Unchanged legacy names are left alone so status updates keep working.
   */
  public function preSave(EntityStorageInterface $storage) {
    parent::preSave($storage);

    $original = NULL;
    if (!$this->isNew()) {
      $original = method_exists($this, 'getOriginal') ? $this->getOriginal() : ($this->original ?? NULL);
    }
    foreach (['title' => 'bundle name', 'flat_parent_title' => 'collection name'] as $field => $what) {
      $value = $this->get($field)->value;
      if ($value === NULL || $value === '') {
        continue;
      }
      if ($original && $original->get($field)->value === $value) {
        continue;
      }
      try {
        StagingPath::segment((string) $value, $what);
      }
      catch (UnsafeStagingPathException $exception) {
        throw new \InvalidArgumentException($exception->getMessage(), 0, $exception);
      }
    }
  }

  /**
   * {@inheritdoc}
   *
   * Staging bundles open in the collection browser with their parent node as
   * the tree context. The legacy entity route remains as a redirect fallback.
   */
  public function toUrl($rel = 'canonical', array $options = []) {
    if ($rel === 'canonical'
      && !$this->isNew()
      && \Drupal::moduleHandler()->moduleExists('flat_browser')
      && !$this->get('flat_parent')->isEmpty()) {
      $parent = $this->getParentNode();
      if (!$parent || !$parent->hasField('field_fid') || $parent->get('field_fid')->isEmpty()) {
        throw new \UnexpectedValueException(sprintf(
          'Parent node %s of bundle %s has no field_fid value.',
          $this->get('flat_parent')->target_id,
          $this->id(),
        ));
      }

      return Url::fromRoute('flat_browser.bundle', [
        'node' => (string) $parent->get('field_fid')->value,
        'flat_bundle' => $this->id(),
      ], $options);
    }

    return parent::toUrl($rel, $options);
  }

  /**
   * {@inheritdoc}
   *
   * Cleans up the bundle's staging directories when a user deletes a bundle.
   *
   * Skipped for archived bundles: the ingest pipeline deletes the entity after
   * a successful ingest, when the data has already been moved into the archive
   * and must not be touched.
   *
   * Refuses to delete a bundle whose DoorKeeper job is unsettled (queued,
   * running, finalizing or awaiting operator review). Unfreezing its data
   * while DoorKeeper reads it can leave a partial ingest with no job record.
   * Access control already forbids this; this is the backstop for races and
   * programmatic deletes.
   */
  public static function preDelete(EntityStorageInterface $storage, array $entities) {
    parent::preDelete($storage, $entities);

    // Check every entity before cleaning up any of them.
    foreach ($entities as $entity) {
      if ($entity->getStatus() !== self::STATUS_ARCHIVED && $entity->hasUnsettledJob()) {
        throw new \RuntimeException(sprintf(
          'Bundle %s cannot be deleted while its validation or archiving job is unsettled.',
          $entity->id(),
        ));
      }
    }

    foreach ($entities as $entity) {
      if ($entity->getStatus() === self::STATUS_ARCHIVED) {
        continue;
      }

      // Unfreeze data so externally sourced data returns to its origin.
      if (str_starts_with((string) $entity->getLocation(), 'freeze://')
        && !FlatBundleHelper::moveBundleData($entity, 'data', 'unfreeze')) {
        throw new \RuntimeException(sprintf('Bundle %s cannot be deleted because its frozen resources could not be restored.', $entity->id()));
      }

      // Remove the metadata directory of this bundle. It belongs to the owner
      // (not the current user): a manager deleting someone else's bundle must
      // clean the depositor's directory. StagingPath refuses names that would
      // address anything but this bundle's own directory.
      if ($entity->getOwner() && $entity->get('flat_parent_title')->value) {
        try {
          $metadata_dir = StagingPath::bundleMetadataDirectory($entity);
        }
        catch (UnsafeStagingPathException $exception) {
          \Drupal::logger('flat_deposit')->warning('Skipped metadata cleanup for bundle @id: @message', [
            '@id' => $entity->id(),
            '@message' => $exception->getMessage(),
          ]);
          continue;
        }
        if (is_dir($metadata_dir)) {
          \Drupal::service('file_system')->deleteRecursive($metadata_dir);
        }
      }
    }
  }

  /**
   * {@inheritdoc}
   */
  public static function baseFieldDefinitions(EntityTypeInterface $entity_type) {
    $fields = parent::baseFieldDefinitions($entity_type);
    $fields += static::ownerBaseFieldDefinitions($entity_type);

    $fields['title'] = BaseFieldDefinition::create('string')
      ->setLabel(t('Name'))
      ->setRequired(TRUE)
      ->setSetting('max_length', 255)
      // The name is a staging directory name (see StagingPath).
      ->addPropertyConstraints('value', ['FlatDepositSafeStagingName' => []])
      ->setDisplayOptions('form', ['type' => 'string_textfield', 'weight' => 0])
      ->setDisplayOptions('view', ['label' => 'hidden', 'type' => 'string', 'weight' => 0]);

    $fields['created'] = BaseFieldDefinition::create('created')
      ->setLabel(t('Created'));

    $fields['changed'] = BaseFieldDefinition::create('changed')
      ->setLabel(t('Changed'));

    $fields['flat_bundle_status'] = BaseFieldDefinition::create('list_string')
      ->setLabel(t('Bundle status'))
      ->setSetting('allowed_values', [
        self::STATUS_OPEN => 'open',
        self::STATUS_FAILED => 'failed',
        self::STATUS_ARCHIVE_FAILED => 'archiving failed',
        self::STATUS_VALIDATING => 'validating',
        self::STATUS_VALID => 'valid',
        self::STATUS_ARCHIVING => 'archiving',
        self::STATUS_PROCESSING => 'processing',
        self::STATUS_ARCHIVED => 'archived',
      ])
      ->setDefaultValue(self::STATUS_OPEN)
      ->setDisplayOptions('view', ['label' => 'inline', 'type' => 'list_default', 'weight' => 5]);

    $fields['flat_parent'] = BaseFieldDefinition::create('entity_reference')
      ->setLabel(t('Collection'))
      ->setDescription(t('The collection this bundle belongs to.'))
      ->setSetting('target_type', 'node')
      ->setSetting('handler', 'default:node')
      ->setSetting('handler_settings', ['target_bundles' => ['islandora_object' => 'islandora_object']])
      ->setDisplayOptions('form', ['type' => 'options_select', 'weight' => 1]);

    $fields['flat_parent_title'] = BaseFieldDefinition::create('string')
      ->setLabel(t('Collection name'))
      ->setDescription(t('Denormalized label of the parent collection, used for staging directory paths.'))
      ->setSetting('max_length', 255)
      ->addPropertyConstraints('value', ['FlatDepositSafeStagingName' => []]);

    $fields['flat_cmdi_file'] = BaseFieldDefinition::create('file')
      ->setLabel(t('Attached metadata file'))
      ->setDescription(t('The metadata file describing the upload bundle'))
      ->setSetting('file_extensions', 'cmd cmdi xml')
      ->setSetting('uri_scheme', 'metadata')
      ->setSetting('max_filesize', '1 MB')
      ->setDisplayOptions('form', ['type' => 'file_generic', 'weight' => 5]);

    $fields['flat_cmdi_option'] = BaseFieldDefinition::create('list_string')
      ->setLabel(t('Metadata option'))
      ->setSetting('allowed_values', [
        'new' => 'Create new metadata',
        'import' => 'Import existing metadata file',
        'template' => 'Use a template',
      ])
      ->setDisplayOptions('form', ['type' => 'options_select', 'weight' => 4]);

    $fields['flat_source'] = BaseFieldDefinition::create('list_string')
      ->setLabel(t('Data source'))
      ->setSetting('allowed_values', [
        'local' => 'Local workspace',
        'cloud' => 'Nextcloud',
        'external' => 'External location',
      ])
      ->setDefaultValue('local')
      ->setDisplayOptions('form', ['type' => 'options_select', 'weight' => 6]);

    $fields['flat_type'] = BaseFieldDefinition::create('list_string')
      ->setLabel(t('Bundle type'))
      ->setSetting('allowed_values', ['new' => 'new', 'update' => 'update'])
      ->setDefaultValue('new');

    $fields['flat_policies'] = BaseFieldDefinition::create('list_string')
      ->setLabel(t('Access policy'))
      ->setSetting('allowed_values', [
        'inherited' => 'Inherit from collection',
        'public' => 'Public',
        'authenticated' => 'Authenticated Users',
        'academic' => 'Academic Users',
        'private' => 'Private',
      ])
      ->setDefaultValue('inherited')
      ->setDisplayOptions('form', ['type' => 'options_select', 'weight' => 2]);

    $fields['flat_metadata_visibility'] = BaseFieldDefinition::create('list_string')
      ->setLabel(t('Metadata visibility'))
      ->setSetting('allowed_values', ['show' => 'Visible', 'hide' => 'Hidden'])
      ->setDefaultValue('show')
      ->setDisplayOptions('form', ['type' => 'options_select', 'weight' => 3]);

    $fields['flat_bundle_exception'] = BaseFieldDefinition::create('string_long')
      ->setLabel(t('Exception'));

    $fields['flat_validated_sip_id'] = BaseFieldDefinition::create('string')
      ->setLabel(t('Validated DoorKeeper SIP ID'))
      ->setSetting('max_length', 255);

    $fields['flat_validation_fingerprint'] = BaseFieldDefinition::create('string')
      ->setLabel(t('Validated SIP content fingerprint'))
      ->setSetting('max_length', 64);

    $fields['flat_deleted_resources'] = BaseFieldDefinition::create('string_long')
      ->setLabel(t('Deleted files'));

    $fields['flat_encrypted_resources'] = BaseFieldDefinition::create('string_long')
      ->setLabel(t('Encrypted files'));

    $fields['flat_previous_version_access'] = BaseFieldDefinition::create('string_long')
      ->setLabel(t('Access choices for replaced file versions'));

    $fields['flat_fid_super'] = BaseFieldDefinition::create('string')
      ->setLabel(t('Super collection Fedora ID'))
      ->setSetting('max_length', 255);

    $fields['flat_fid'] = BaseFieldDefinition::create('string')
      ->setLabel(t('Fedora ID'))
      ->setSetting('max_length', 255);

    $fields['flat_original_path'] = BaseFieldDefinition::create('string')
      ->setLabel(t('Original path'))
      ->setSetting('max_length', 5000);

    $fields['flat_location'] = BaseFieldDefinition::create('string')
      ->setLabel(t('Location'))
      ->setSetting('max_length', 5000)
      ->setDisplayOptions('form', ['type' => 'string_textfield', 'weight' => 7]);

    $fields['flat_external'] = BaseFieldDefinition::create('boolean')
      ->setLabel(t('External'))
      ->setDefaultValue(FALSE);

    return $fields;
  }

}
