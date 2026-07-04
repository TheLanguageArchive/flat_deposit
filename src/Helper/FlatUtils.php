<?php

namespace Drupal\flat_deposit\Helper;

use Drupal\file\Entity\File;
use Drupal\search_api\Entity\Index;

/**
 * Drupal-side lookups replacing the former Fedora/Tuque queries.
 *
 * Needs the field_member_of and title_aggregated fields to be indexed in the
 * default_solr_index.
 */
class FlatUtils
{

    /**
     * Retrieves the titles of all children of a given collection node.
     *
     * @param int|string $nid
     *   Node ID of the collection (islandora_object) node.
     *
     * @return array
     *   The titles of all member nodes.
     */
    public static function getChildrenTitles($nid)
    {
        $index = Index::load('default_solr_index');

        $query = $index->query();
        $query->addCondition('field_member_of', $nid);

        $results = $query->execute();

        $titles = [];
        foreach ($results->getResultItems() as $item) {
            $title_field = $item->getField('title_aggregated');
            $titles[] = $title_field ? $title_field->getValues()[0] : '';
        }

        return $titles;
    }

    /**
     * Returns the URI of the CMDI metadata file attached to a node.
     *
     * @param int|string $nid
     *   Node ID of the islandora_object node.
     *
     * @return string|false
     *   The file URI of the CMDI media file, or FALSE if none exists.
     */
    public static function getCmdiFile($nid)
    {
        // @TODO modify mime once we can use the custom cmdi mime type
        $cmdi_mime = 'application/xml';

        $query = \Drupal::entityQuery('media')
            ->accessCheck(TRUE)
            ->condition('field_media_of', $nid);

        $media_ids = $query->execute();

        if (empty($media_ids)) {
            return false;
        }

        $media_entities = \Drupal::entityTypeManager()->getStorage('media')->loadMultiple($media_ids);

        foreach ($media_entities as $media_entity) {
            if ($media_entity->field_mime_type->value == $cmdi_mime) {
                $file_id = $media_entity->field_media_file->target_id;
                $file = File::load($file_id);
                return $file->getFileUri();
            }
        }

        return false;
    }
}
