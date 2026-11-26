<?php

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\flat_deposit\Theme\ThemeNegotiator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The deposit forms are shown in the theme of the site they are opened on.
 */
final class ThemeNegotiatorTest extends TestCase {

  #[DataProvider('sites')]
  public function testUsesTheDefaultThemeOfTheSite(string $default): void {
    $config = $this->createMock(ImmutableConfig::class);
    $config->method('get')->with('default')->willReturn($default);
    $factory = $this->createMock(ConfigFactoryInterface::class);
    // get() is the call that applies a site's settings.php overrides.
    $factory->expects(self::once())->method('get')->with('system.theme')->willReturn($config);

    $negotiator = new ThemeNegotiator($factory);

    self::assertSame($default, $negotiator->determineActiveTheme($this->route('entity.node.edit_form')));
  }

  public static function sites(): array {
    return [
      'TLA site' => ['tla_bootstrap_sass'],
      'MPI site' => ['mpi_bootstrap_sass'],
    ];
  }

  #[DataProvider('routes')]
  public function testAppliesOnlyToTheEditAndBundleForms(string $route, bool $applies): void {
    $negotiator = new ThemeNegotiator($this->createMock(ConfigFactoryInterface::class));

    self::assertSame($applies, $negotiator->applies($this->route($route)));
  }

  public static function routes(): array {
    return [
      'node edit form' => ['entity.node.edit_form', TRUE],
      'bundle add form' => ['entity.flat_bundle.add_form', TRUE],
      'bundle edit form' => ['entity.flat_bundle.edit_form', TRUE],
      'node view' => ['entity.node.canonical', FALSE],
      'front page' => ['<front>', FALSE],
    ];
  }

  private function route(string $name): RouteMatchInterface {
    $route = $this->createMock(RouteMatchInterface::class);
    $route->method('getRouteName')->willReturn($name);
    return $route;
  }

}
