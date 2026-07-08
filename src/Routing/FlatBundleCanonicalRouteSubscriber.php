<?php

namespace Drupal\flat_deposit\Routing;

use Drupal\Core\Routing\RouteSubscriberBase;
use Symfony\Component\Routing\RouteCollection;

/**
 * Sends legacy flat-bundle canonical URLs through the parent-aware redirect.
 */
final class FlatBundleCanonicalRouteSubscriber extends RouteSubscriberBase {

  protected function alterRoutes(RouteCollection $collection): void {
    if ($route = $collection->get('entity.flat_bundle.canonical')) {
      $route->setDefault('_controller', '\\Drupal\\flat_deposit\\Controller\\BundleController::canonical');
      $route->setDefault('_entity_view', NULL);
    }
  }

}
