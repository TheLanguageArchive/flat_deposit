<?php

/**
 *
 */

class FlatCollectiomException extends Exception
{
}

class FlatCollection
{

    /**
     * Query flat_collection staging entities of a specific user.
     *
     * @param integer $user_id user id for which entities are queried.
     * @param String $fid (optional) filters for collections with a certain flat_fid field value.
     *
     * @return array results of the query
     */
    public static function getUserCollectionNodes($user_id, $fid = null)
    {
        $query = \Drupal::entityQuery('flat_collection')
            ->accessCheck(FALSE)
            ->condition('uid', $user_id);

        if ($fid) {
            $query = $query->condition('flat_fid', $fid, '=');
        }

        return $query->execute();
    }
}
