<?php

namespace Drupal\flat_deposit\Helper;

use Drupal\Core\Session\AccountInterface;
use Drupal\flat_deposit\Entity\FlatBundleInterface;

/**
 * Builds deposit staging paths from user, collection and bundle names.
 *
 * Staging directories are named after labels that users control
 * (metadata://<user>/<collection>/<bundle>). Every segment must therefore be
 * one directory name: a separator, "." or ".." would let a bundle title reach
 * into another user's staging area, and deleting the bundle would recursively
 * delete that directory.
 */
final class StagingPath {

  /**
   * Returns why a value cannot be one path segment, or NULL when it can.
   */
  public static function unsafeReason(?string $segment): ?string {
    if ($segment === NULL || trim($segment) === '') {
      return 'it is empty';
    }
    if ($segment === '.' || $segment === '..') {
      return 'it is "." or ".."';
    }
    if (str_contains($segment, '/') || str_contains($segment, '\\')) {
      return 'it contains "/" or "\\"';
    }
    // C0/C1 control characters (including NUL and newlines). Invalid UTF-8
    // makes preg_match() fail, which is rejected as well.
    if (preg_match('/[\x{0000}-\x{001F}\x{007F}-\x{009F}]/u', $segment) !== 0) {
      return 'it contains control characters or invalid UTF-8';
    }
    return NULL;
  }

  /**
   * Whether a value can be used as exactly one directory name.
   */
  public static function isSafeSegment(?string $segment): bool {
    return self::unsafeReason($segment) === NULL;
  }

  /**
   * Returns the value unchanged, or refuses an unsafe segment.
   *
   * @throws \Drupal\flat_deposit\Helper\UnsafeStagingPathException
   */
  public static function segment(?string $segment, string $what): string {
    $reason = self::unsafeReason($segment);
    if ($reason !== NULL) {
      throw new UnsafeStagingPathException(sprintf('The %s cannot be used as a staging directory name because %s.', $what, $reason));
    }
    return $segment;
  }

  /**
   * Returns the staging directory name for an account.
   *
   * The only transformation is the historic "@" to "_at_" mapping used for
   * Shibboleth-style account names; all callers must use this method so
   * that writes and cleanup address the same directory.
   *
   * @throws \Drupal\flat_deposit\Helper\UnsafeStagingPathException
   */
  public static function userSegment(AccountInterface|string $account): string {
    $name = $account instanceof AccountInterface ? (string) $account->getAccountName() : $account;
    return self::segment(str_replace('@', '_at_', $name), 'account name');
  }

  /**
   * Returns metadata://<user>/<collection>/<bundle> for explicit names.
   *
   * @throws \Drupal\flat_deposit\Helper\UnsafeStagingPathException
   */
  public static function metadataDirectory(AccountInterface|string $owner, ?string $collection, ?string $bundle): string {
    return 'metadata://' . self::userSegment($owner)
      . '/' . self::segment($collection, 'collection name')
      . '/' . self::segment($bundle, 'bundle name');
  }

  /**
   * Returns the metadata staging directory of a bundle.
   *
   * The directory always belongs to the bundle owner, also when a manager
   * acts on someone else's bundle.
   *
   * @throws \Drupal\flat_deposit\Helper\UnsafeStagingPathException
   */
  public static function bundleMetadataDirectory(FlatBundleInterface $bundle): string {
    $owner = $bundle->getOwner();
    if (!$owner) {
      throw new UnsafeStagingPathException('The bundle has no owner, so its staging directory is unknown.');
    }
    return self::metadataDirectory($owner, (string) $bundle->get('flat_parent_title')->value, (string) $bundle->label());
  }

  /**
   * Returns metadata://<user>/<area> for per-user scratch areas.
   *
   * @throws \Drupal\flat_deposit\Helper\UnsafeStagingPathException
   */
  public static function userMetadataArea(AccountInterface|string $owner, string $area): string {
    return 'metadata://' . self::userSegment($owner) . '/' . self::segment($area, 'staging area');
  }

}
