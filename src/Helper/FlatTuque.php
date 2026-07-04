<?php

namespace Drupal\flat_deposit\Helper;

/**
 * Legacy Fedora repository lookups.
 *
 * In the Fedora 3 / Islandora 7 version of FLAT these methods queried the
 * repository through Tuque. Both are currently stubs awaiting the Fedora 6
 * integration; the Drupal-side replacement for label lookups is
 * FlatUtils::getChildrenTitles().
 */
class FlatTuque
{

    /**
     * Retrieves the labels of all children of a given collection.
     *
     * @param string $pid
     *   Fedora ID of the collection object.
     *
     * @return array|false
     *   Child labels, or FALSE when the lookup fails.
     *
     * @todo Implement against Fedora 6 (or replace callers with
     *   FlatUtils::getChildrenTitles()).
     */
    public static function getChildrenLabels($pid)
    {
        return [];
    }

    /**
     * Gets the collection a fedora object is part of.
     *
     * @param string $fid
     *   Fedora ID of the object.
     *
     * @return bool|string
     *   Value of the isMemberOfCollection property, or FALSE.
     *
     * @todo Implement against Fedora 6.
     */
    public static function getIsPartOfCollection($fid)
    {
        return false;
    }
}
