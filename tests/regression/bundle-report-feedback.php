<?php
/** Exercise both report generators with actual validation failures. */
namespace Drupal\flat_deposit\Entity {
  interface FlatBundleInterface {}
  class FlatReport {
    public static string $body;
    public static function workflowTitle(...$args) { return 'Validation failed'; }
    public static function createForBundle($owner, $title, $summary, $body) { self::$body = $body; }
  }
}
namespace Drupal\Core {
  class Url {
    public static function fromRoute(...$args) { return new self(); }
    public function toString() { return '/bundle/1'; }
  }
  class Link {
    public static function fromTextAndUrl(...$args) { return new self(); }
    public function toString() { return '<a href="/bundle/1">here</a>'; }
  }
}
namespace {
  function t($text) { return $text; }
  class Drupal {
    public static function moduleHandler() { return new class {
      public function loadInclude(...$args) { require_once dirname(__DIR__, 2) . '/Helpers/IngestService/SIP.php'; }
    }; }
  }
  require dirname(__DIR__, 2) . '/src/Ingest/BundleIngestProcessor.php';
  require dirname(__DIR__, 2) . '/Helpers/IngestService/Bundle.php';
  $bundle = new class implements \Drupal\flat_deposit\Entity\FlatBundleInterface {
    public function label() { return 'Test bundle'; }
    public function getTitle() { return $this->label(); }
    public function getOwnerId() { return 1; }
    public function id() { return 1; }
    public function get($name) { return (object) ['value' => 'Collection']; }
    public function toUrl(...$args) { return new \Drupal\Core\Url(); }
  };
  class LegacyReport extends \Bundle {
    public function __construct($node) { $this->node = $node; $this->test = TRUE; $this->sipId = 'Bundle_test_1'; }
    public function logging($message) {}
    public function report($message) { $this->createReport(FALSE, $message); }
  }
  function checkReport() {
    $body = \Drupal\flat_deposit\Entity\FlatReport::$body;
    if (!str_contains($body, 'Bundle Identifier: Bundle_test_1') || str_contains($body, 'SIP directory:')
      || !str_contains($body, 'Review the reported issue(s) and try to validate the bundle again. If the issue(s) persist, please contact the archive staff and mention the Bundle Identifier shown above.')
      || !str_contains($body, 'Metadata: Invalid role') || !str_contains($body, 'File: Missing recording.wav')) {
      throw new \RuntimeException('Report lost its identifier, actionable errors or requested guidance: ' . $body);
    }
  }
  $reflection = new \ReflectionClass(\Drupal\flat_deposit\Ingest\BundleIngestProcessor::class);
  $processor = $reflection->newInstanceWithoutConstructor();
  $method = $reflection->getMethod('createReport');
  $method->invoke($processor, $bundle, TRUE, FALSE, ['Metadata: Invalid role', 'File: Missing recording.wav'], '', 'Bundle_test_1');
  checkReport();
  (new LegacyReport($bundle))->report("Metadata: Invalid role\nFile: Missing recording.wav");
  checkReport();
  echo "PASS: queued and legacy validation reports retain errors, Bundle Identifier and requested staff-contact guidance\n";
}
