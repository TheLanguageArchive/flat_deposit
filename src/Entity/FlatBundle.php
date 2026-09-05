<?php

namespace Drupal\flat_deposit\Entity;

use Drupal\Core\Entity\ContentEntityBase;
use Drupal\Core\Entity\EntityChangedTrait;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Field\BaseFieldDefinition;
use Drupal\Core\Url;
use Drupal\flat_deposit\Helper\FlatBundleHelper;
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
   * Skipped for archived bundles: Bundle::finish() deletes the entity after a
   * successful ingest, when the data has already been moved into the archive
   * and must not be touched.
   */
  public static function preDelete(EntityStorageInterface $storage, array $entities) {
    parent::preDelete($storage, $entities);

    foreach ($entities as $entity) {
      if ($entity->getStatus() === self::STATUS_ARCHIVED) {
        continue;
      }

      // Unfreeze data so externally sourced data returns to its origin.
      if ($entity->getLocation()) {
        FlatBundleHelper::moveBundleData($entity, 'data', 'unfreeze');
      }

      // Remove the metadata directory of this bundle. Use the owner (not the
      // current user): a manager deleting someone else's bundle must clean
      // the depositor's directory.
      $owner = $entity->getOwner();
      $parent_title = $entity->get('flat_parent_title')->value;
      if ($owner && $parent_title) {
        $metadata_dir = 'metadata://' . $owner->getAccountName() . '/' . $parent_title . '/' . $entity->label();
        $file_system = \Drupal::service('file_system');
        if (is_dir($metadata_dir)) {
          $file_system->deleteRecursive($metadata_dir);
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
      ->setSetting('max_length', 255);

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
        'public' => 'Public',
        'authenticated' => 'Authenticated Users',
        'academic' => 'Academic Users',
        'private' => 'Private',
      ])
      ->setDisplayOptions('form', ['type' => 'options_select', 'weight' => 2]);

    $fields['flat_metadata_visibility'] = BaseFieldDefinition::create('list_string')
      ->setLabel(t('Metadata visibility'))
      ->setSetting('allowed_values', ['show' => 'Visible', 'hide' => 'Hidden'])
      ->setDefaultValue('show')
      ->setDisplayOptions('form', ['type' => 'options_select', 'weight' => 3]);

    $fields['flat_bundle_exception'] = BaseFieldDefinition::create('string_long')
      ->setLabel(t('Exception'));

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
