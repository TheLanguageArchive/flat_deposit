<?php

namespace Drupal\flat_deposit\Entity;

use Drupal\Core\Entity\ContentEntityBase;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityChangedInterface;
use Drupal\Core\Entity\EntityChangedTrait;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Field\BaseFieldDefinition;
use Drupal\user\EntityOwnerInterface;
use Drupal\user\EntityOwnerTrait;

/**
 * The FLAT collection staging entity.
 *
 * Replaces the former 'flat_collection' node type. Tracks a collection that
 * is being created or updated in the archive.
 *
 * @ContentEntityType(
 *   id = "flat_collection",
 *   label = @Translation("FLAT Collection"),
 *   label_collection = @Translation("FLAT Collections"),
 *   base_table = "flat_collection",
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
 *     "views_data" = "Drupal\views\EntityViewsData",
 *     "access" = "Drupal\flat_deposit\Access\FlatDepositEntityAccessControlHandler",
 *     "form" = {
 *       "default" = "Drupal\Core\Entity\ContentEntityForm",
 *       "add" = "Drupal\Core\Entity\ContentEntityForm",
 *       "edit" = "Drupal\Core\Entity\ContentEntityForm",
 *       "delete" = "Drupal\flat_deposit\Form\Entity\FlatCollectionDeleteForm",
 *     },
 *     "route_provider" = {
 *       "html" = "Drupal\Core\Entity\Routing\DefaultHtmlRouteProvider",
 *     },
 *   },
 *   links = {
 *     "canonical" = "/flat-collection/{flat_collection}",
 *     "add-form" = "/flat-collection/add",
 *     "edit-form" = "/flat-collection/{flat_collection}/edit",
 *     "delete-form" = "/flat-collection/{flat_collection}/delete",
 *     "collection" = "/admin/content/flat-collection",
 *   },
 * )
 */
class FlatCollection extends ContentEntityBase implements ContentEntityInterface, EntityOwnerInterface, EntityChangedInterface {

  use EntityChangedTrait;
  use EntityOwnerTrait;

  /**
   * BC alias for label(), used by code ported from nodes.
   */
  public function getTitle() {
    return $this->label();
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

    $fields['flat_collection_status'] = BaseFieldDefinition::create('list_string')
      ->setLabel(t('Collection status'))
      ->setSetting('allowed_values', [
        'active' => 'active',
        'inactive' => 'inactive',
        'locked' => 'locked',
        'error' => 'error',
      ])
      ->setDisplayOptions('view', ['label' => 'inline', 'type' => 'list_default', 'weight' => 5]);

    $fields['flat_parent'] = BaseFieldDefinition::create('entity_reference')
      ->setLabel(t('Parent collection'))
      ->setSetting('target_type', 'node')
      ->setSetting('handler', 'default:node')
      ->setSetting('handler_settings', ['target_bundles' => ['islandora_object' => 'islandora_object']])
      ->setDisplayOptions('form', ['type' => 'options_select', 'weight' => 1]);

    $fields['flat_fid'] = BaseFieldDefinition::create('string')
      ->setLabel(t('Fedora ID'))
      ->setDescription(t('Fedora commons ID assigned during ingest.'))
      ->setSetting('max_length', 255);

    $fields['flat_collection_exception'] = BaseFieldDefinition::create('string_long')
      ->setLabel(t('Exception'));

    return $fields;
  }

}
