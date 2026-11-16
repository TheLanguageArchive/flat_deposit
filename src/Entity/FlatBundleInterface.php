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

  /**
   * Whether the status says DoorKeeper is validating or archiving the bundle.
   */
  public function isProcessing(): bool;

  /**
   * Whether the bundle's DoorKeeper job record is not yet settled.
   *
   * Queued, running and finalizing jobs, and jobs awaiting operator review,
   * are unsettled. Only a completed job record is settled.
   */
  public function hasUnsettledJob(): bool;

  /**
   * Whether deleting or editing the bundle must be refused right now.
   */
  public function isLockedForChanges(): bool;

}
