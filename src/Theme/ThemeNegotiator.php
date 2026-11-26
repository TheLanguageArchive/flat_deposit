<?php

namespace Drupal\flat_deposit\Theme;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\Core\Theme\ThemeNegotiatorInterface;

/**
 * Shows the site's own theme on the node edit and bundle forms.
 *
 * These forms would otherwise get the administration theme. The theme is the
 * site's default one, read from the configuration with its overrides applied,
 * so each site of a multisite installation gets its own: a secondary site sets
 * $config['system.theme']['default'] in its settings.php.
 */
class ThemeNegotiator implements ThemeNegotiatorInterface {

  /**
   * Constructs a new ThemeNegotiator object.
   *
   * @param \Drupal\Core\Config\ConfigFactoryInterface $configFactory
   *   The config factory.
   */
  public function __construct(protected ConfigFactoryInterface $configFactory) {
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
    return $this->configFactory->get('system.theme')->get('default');
  }

}
