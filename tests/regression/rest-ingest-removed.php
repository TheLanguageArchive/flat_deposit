<?php
// Run directly with PHP: the unused REST ingest resource is gone and its
// active configuration is removed without loading the missing plugin.
namespace {
  function t($text) { return $text; }
  function check($ok, $message) { if (!$ok) throw new RuntimeException($message); }

  final class FakeConfig {
    public bool $deleted = FALSE;
    public function __construct(private bool $new) {}
    public function isNew(): bool { return $this->new; }
    public function delete(): void { $this->deleted = TRUE; }
  }
  final class FakeConfigFactory {
    public array $requested = [];
    public function __construct(public FakeConfig $config) {}
    public function getEditable(string $name): FakeConfig { $this->requested[] = $name; return $this->config; }
  }
  final class FakeRouterBuilder {
    public int $rebuilds = 0;
    public function setRebuildNeeded(): void { $this->rebuilds++; }
  }
  final class Drupal {
    public static FakeConfigFactory $configFactory;
    public static FakeRouterBuilder $router;
    public static function configFactory(): FakeConfigFactory { return self::$configFactory; }
    public static function service(string $id): object {
      check($id === 'router.builder', "Unexpected service $id");
      return self::$router;
    }
  }

  $module = dirname(__DIR__, 2);
  require_once $module . '/flat_deposit.install';

  check(!file_exists($module . '/src/Plugin/rest/resource/IngestService.php'), 'REST ingest plugin still present');
  check(!file_exists($module . '/config/install/rest.resource.ingest_service.yml'), 'REST ingest resource still installed by default');

  // Existing site: the raw configuration is deleted and routes are rebuilt.
  Drupal::$configFactory = new FakeConfigFactory(new FakeConfig(FALSE));
  Drupal::$router = new FakeRouterBuilder();
  flat_deposit_update_10010();
  check(Drupal::$configFactory->requested === ['rest.resource.ingest_service'], 'Wrong configuration targeted');
  check(Drupal::$configFactory->config->deleted, 'REST ingest configuration not deleted');
  check(Drupal::$router->rebuilds === 1, 'Router rebuild not requested');

  // Sites without the resource are left alone.
  Drupal::$configFactory = new FakeConfigFactory(new FakeConfig(TRUE));
  Drupal::$router = new FakeRouterBuilder();
  flat_deposit_update_10010();
  check(!Drupal::$configFactory->config->deleted && Drupal::$router->rebuilds === 0, 'Absent resource was touched');

  echo "PASS: REST ingest resource removed and its configuration cleaned up\n";
}
