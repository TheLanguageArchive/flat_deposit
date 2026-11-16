<?php

namespace Drupal\flat_deposit\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\flat_deposit\Form\Entity\FlatBundleForm;
use Drupal\flat_nextcloud\Nextcloud;
use Drupal\flat_workspaces\Workspaces;
use Symfony\Component\HttpFoundation\JsonResponse;

/**
 * Lists directories only for the source the depositor is browsing.
 */
class DirectoryOptionsController extends ControllerBase {

  public function list(string $source): JsonResponse {
    $account = $this->currentUser();
    $providers = FlatBundleForm::directoryProviders($account);
    if (!isset($providers[$source])) {
      return new JsonResponse(['error' => 'Source unavailable'], 403);
    }

    if (in_array($source, ['cloud', 'local'], TRUE)) {
      $parent = (string) \Drupal::request()->query->get('parent', '');
      $children = $source === 'cloud'
        ? Nextcloud::listDirectoryChildren($account, $parent)
        : Workspaces::listDirectoryChildren($account, $parent);
      if ($children === NULL) {
        return new JsonResponse(['error' => 'Invalid directory'], 403);
      }
      return new JsonResponse(['children' => $children]);
    }

    $options = FlatBundleForm::externalDirectoryOptions($account);
    return new JsonResponse(['options' => $options]);
  }

}
