<?php

namespace Drupal\flat_deposit\Entity;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityChangedInterface;
use Drupal\user\EntityOwnerInterface;

/**
 * Interface for the FLAT bundle staging entity.
 */
interface FlatBundleInterface extends ContentEntityInterface, EntityOwnerInterface, EntityChangedInterface {

  /**
   * Gets the bundle status (one of the FlatBundle::STATUS_* constants).
   *
   * @return string|null
   */
  public function getStatus();

  /**
   * Sets the bundle status.
   *
   * @param string $status
   *   One of the FlatBundle::STATUS_* constants.
   *
   * @return $this
   */
  public function setStatus($status);

  /**
   * Gets the parent collection node (islandora_object).
   *
   * @return \Drupal\node\NodeInterface|null
   */
  public function getParentNode();

  /**
   * Gets the current data location path/URI.
   *
   * @return string|null
   */
  public function getLocation();

  /**
   * Gets the bundle title.
   *
   * BC alias for label(), used by code ported from nodes.
   *
   * @return string|null
   */
  public function getTitle();

}
