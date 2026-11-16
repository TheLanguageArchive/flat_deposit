<?php
/** Regression check for archive receipts and delayed Solr indexing. */

namespace Drupal\Core\Cache {
  class Cache {
    public static array $invalidations = [];
    public static function invalidateTags(array $tags): void {
      self::$invalidations[] = $tags;
    }
  }
}

namespace Drupal\flat_deposit\Entity {
  interface FlatBundleInterface {
    public function id();
    public function label();
    public function get($name);
    public function getOwnerId();
  }
}

namespace Drupal\flat_deposit\Helper {
  class FlatUtils {
    public static function getParentNidByFid($fid): int|false {
      return $fid === 'bundle-fid' ? 42 : FALSE;
    }
  }
}

namespace {
  class ReceiptStore {
    public array $values = [];
    public function get($key) { return $this->values[$key] ?? NULL; }
    public function getMultiple(array $keys): array {
      return array_intersect_key($this->values, array_flip($keys));
    }
    public function setWithExpire($key, $value, $expire): void {
      if ($expire < 1) throw new \RuntimeException('Invalid receipt lifetime.');
      $this->values[$key] = $value;
    }
    public function getAll(): array { return $this->values; }
  }
  class ReceiptStores {
    public array $stores = [];
    public function get($name): ReceiptStore {
      return $this->stores[$name] ??= new ReceiptStore();
    }
  }
  class FakeConnector {
    public bool $indexed = FALSE;
    public int $queries = 0;
    public function getConnectionInfo(): array { return ['mapping' => ['nid' => 'its_nid']]; }
    public function getNidFieldName($mapping): string { return $mapping['nid']; }
    public function searchNodes($keywords, $rows, $start, $facets, $filters, $fields, $facet_fields, $parent, $tab): array {
      $this->queries++;
      if ($filters !== ['its_nid:42'] || $parent !== '7' || $tab !== 'browse') {
        throw new \RuntimeException('Archive readiness did not query the exact child.');
      }
      return ['response' => ['numFound' => (int) $this->indexed]];
    }
  }
  class FakePush {
    public bool $active = FALSE;
    public array $events = [];
    public function enabled(): bool { return $this->active; }
    public function publish($uid, $type, $payload, $id): void {
      if ($this->active) $this->events[] = compact('uid', 'type', 'payload', 'id');
    }
  }
  class FakeQueue {
    public array $items = [];
    public function createItem($data): void { $this->items[] = $data; }
  }
  class Drupal {
    public static int $uid = 5;
    public static FakePush $push;
    public static FakeQueue $queue;
    public static ReceiptStores $stores;
    public static FakeConnector $connector;
    public static function currentUser() {
      return new class { public function id() { return Drupal::$uid; } };
    }
    public static function hasService($name): bool { return in_array($name, ['flat_browser.solr_connector', 'flat_browser.push'], TRUE); }
    public static function queue($name): FakeQueue {
      if ($name !== 'flat_deposit_archive_ready') throw new \RuntimeException('Unexpected queue');
      return self::$queue;
    }
    public static function service($name) {
      return match ($name) {
        'keyvalue.expirable' => self::$stores,
        'flat_browser.solr_connector' => self::$connector,
        'flat_browser.push' => self::$push,
      };
    }
  }
  Drupal::$push = new FakePush();
  Drupal::$queue = new FakeQueue();
  Drupal::$stores = new ReceiptStores();
  Drupal::$connector = new FakeConnector();

  require dirname(__DIR__, 2) . '/src/Ingest/ArchiveCompletion.php';
  $bundle = new class implements \Drupal\flat_deposit\Entity\FlatBundleInterface {
    public int $bundleId = 13;
    public function id() { return $this->bundleId; }
    public function label() { return 'Example bundle'; }
    public function get($name) { return (object) ['target_id' => 7]; }
    public function getOwnerId() { return 5; }
  };
  $completion = \Drupal\flat_deposit\Ingest\ArchiveCompletion::class;
  $completion::record($bundle, 'bundle-fid');
  $first = $completion::forCurrentUser();
  if (count($first) !== 1 || $first[0]['ready'] || $first[0]['notified'] || isset($first[0]['fid'])) {
    throw new \RuntimeException('Completion was reported ready before indexing, or exposed its internal FID.');
  }
  Drupal::$uid = 6;
  if ($completion::forCurrentUser() !== [] || $completion::acknowledgeForCurrentUser('13')) {
    throw new \RuntimeException('Another user received the receipt.');
  }
  Drupal::$uid = 5;
  if (!$completion::acknowledgeForCurrentUser('13') || $completion::acknowledgeForCurrentUser('invalid')) {
    throw new \RuntimeException('The owner could not acknowledge the receipt safely.');
  }
  Drupal::$connector->indexed = TRUE;
  $second = $completion::forCurrentUser();
  $completion::forCurrentUser();
  if (!$second[0]['ready'] || !$second[0]['notified'] || count(\Drupal\Core\Cache\Cache::$invalidations) !== 2 || Drupal::$connector->queries !== 2) {
    throw new \RuntimeException('Indexed completion did not invalidate cache exactly once.');
  }
  Drupal::$push->active = TRUE;
  Drupal::$connector->indexed = FALSE;
  $bundle->bundleId = 14;
  $completion::record($bundle, 'bundle-fid');
  if (Drupal::$push->events !== [] || count(Drupal::$queue->items) !== 1) {
    throw new \RuntimeException('Completion must queue indexing work, without an early notification.');
  }
  $completion::forCurrentUser();
  if (Drupal::$push->events !== []) throw new \RuntimeException('A notice was sent before indexing.');
  Drupal::$connector->indexed = TRUE;
  $completion::forCurrentUser();
  $completion::forCurrentUser();
  if (count(Drupal::$push->events) !== 1 || Drupal::$push->events[0]['type'] !== 'archive.ready'
    || Drupal::$push->events[0]['uid'] !== 5) {
    throw new \RuntimeException('Indexing must enqueue exactly one private ready notification.');
  }
  echo "PASS: receipts are owner-scoped, acknowledge once, wait for Solr and invalidate cache when ready\n";
}
