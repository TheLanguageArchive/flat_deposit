<?php

namespace Drupal\flat_deposit\Entity;

use Drupal\Core\Entity\ContentEntityBase;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Field\BaseFieldDefinition;
use Drupal\Core\Url;
use Drupal\user\EntityOwnerInterface;
use Drupal\user\EntityOwnerTrait;

/**
 * The FLAT report (notification) entity.
 *
 * Replaces the former use of 'blog' nodes as ingest reports. Reports are
 * created programmatically by the ingest pipeline to inform a depositor of
 * the outcome of a validation or archiving run; there are no add/edit forms.
 *
 * @ContentEntityType(
 *   id = "flat_report",
 *   label = @Translation("FLAT Report"),
 *   label_collection = @Translation("FLAT Reports"),
 *   base_table = "flat_report",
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
 *       "delete" = "Drupal\Core\Entity\ContentEntityDeleteForm",
 *     },
 *     "route_provider" = {
 *       "html" = "Drupal\Core\Entity\Routing\DefaultHtmlRouteProvider",
 *     },
 *   },
 *   links = {
 *     "canonical" = "/flat-report/{flat_report}",
 *     "delete-form" = "/flat-report/{flat_report}/delete",
 *     "collection" = "/admin/content/flat-report",
 *   },
 * )
 */
class FlatReport extends ContentEntityBase implements ContentEntityInterface, EntityOwnerInterface {

  use EntityOwnerTrait;

  /**
   * Builds a concise title for a validation or archiving outcome report.
   */
  public static function workflowTitle(string $bundle, string $action, bool $succeeded): string {
    return sprintf(
      '%s %s: %s',
      $action,
      $succeeded ? 'succeeded' : 'failed',
      $bundle,
    );
  }

  /**
   * Opens report canonical links in the FLAT Browser pane when available.
   */
  public function toUrl($rel = 'canonical', array $options = []) {
    if ($rel === 'canonical'
      && !$this->isNew()
      && \Drupal::moduleHandler()->moduleExists('flat_browser')) {
      $root_id = \Drupal::config('flat_browser.settings')->get('root_node') ?: 1;
      return Url::fromRoute('flat_browser.report', [
        'node' => $root_id,
        'flat_report' => $this->id(),
      ], $options);
    }

    return parent::toUrl($rel, $options);
  }

  /**
   * Creates (and saves) a report for a bundle ingest outcome.
   *
   * @param int $owner_id
   *   The user ID of the depositor who should receive the report.
   * @param string $title
   *   The report title.
   * @param string $summary
   *   Short HTML summary.
   * @param string $body_html
   *   Full HTML report body.
   *
   * @return static
   *   The saved report entity.
   */
  public static function createForBundle($owner_id, $title, $summary, $body_html) {
    $report = static::create([
      'uid' => $owner_id,
      'title' => $title,
      'body' => [
        'value' => $body_html,
        'summary' => $summary,
        'format' => 'full_html',
      ],
    ]);
    $report->save();
    return $report;
  }

  /**
   * {@inheritdoc}
   */
  public static function baseFieldDefinitions(EntityTypeInterface $entity_type) {
    $fields = parent::baseFieldDefinitions($entity_type);
    $fields += static::ownerBaseFieldDefinitions($entity_type);

    $fields['title'] = BaseFieldDefinition::create('string')
      ->setLabel(t('Title'))
      ->setRequired(TRUE)
      ->setSetting('max_length', 255)
      ->setDisplayOptions('view', ['label' => 'hidden', 'type' => 'string', 'weight' => 0]);

    $fields['created'] = BaseFieldDefinition::create('created')
      ->setLabel(t('Created'));

    $fields['body'] = BaseFieldDefinition::create('text_long')
      ->setLabel(t('Report'))
      ->setDisplayOptions('view', ['label' => 'hidden', 'type' => 'text_default', 'weight' => 1]);

    return $fields;
  }

}
