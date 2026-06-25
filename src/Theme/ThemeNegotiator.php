<?php

namespace Drupal\flat_deposit\Theme;

use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\Core\Theme\ThemeNegotiatorInterface;

/**
 * MyModule theme negotiator for node editing.
 */
class ThemeNegotiator implements ThemeNegotiatorInterface {

  /**
   * Constructs a new ThemeNegotiator object.
   *
   */
  public function __construct() {
  }

  /**
   * {@inheritdoc}
   */
  public function applies(RouteMatchInterface $route_match) {
    // Apply on flat_bundle add/edit forms (and node editing for any
    // remaining node-based forms).
    $route_name = $route_match->getRouteName();
    return in_array($route_name, [
      'entity.node.edit_form',
      'entity.flat_bundle.add_form',
      'entity.flat_bundle.edit_form',
    ], TRUE);
  }

  /**
   * {@inheritdoc}
   */
  public function determineActiveTheme(RouteMatchInterface $route_match) {
    return 'tla_bootstrap_sass';
  }
}