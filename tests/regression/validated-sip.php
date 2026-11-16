<?php
// Run directly with PHP to exercise resume fingerprints without Drupal boot.
namespace Drupal\flat_deposit\Entity {
  interface FlatBundleInterface {
    public function get(string $name): object;
    public function getLocation(): string;
    public function getOwnerId(): int;
    public function getParentNode(): object;
  }
}
namespace Drupal\flat_deposit\Helper {
  final class IngestPath {
    public static string $root;
    public static function directory(string $name): string { return self::$root . '/' . $name; }
  }
}
namespace Drupal\file\Entity {
  final class File {
    public static string $uri;
    public static function load($id): self { return new self(); }
    public function getFileUri(): string { return self::$uri; }
  }
}
namespace {
  final class Drupal {
    public static function service(string $name): object {
      return new class {
        public function realpath(string $path): string|false { return realpath($path); }
      };
    }
  }
  require dirname(__DIR__, 2) . '/src/Ingest/ValidatedSip.php';
  require dirname(__DIR__, 2) . '/src/Helper/FlatBundleHelper.php';

  $root = sys_get_temp_dir() . '/flat-validated-sip-' . bin2hex(random_bytes(6));
  \Drupal\flat_deposit\Helper\IngestPath::$root = $root;
  $metadata = $root . '/bags/Bundle_test/data/metadata';
  $resources = $root . '/freeze/data/1';
  mkdir($metadata, 0700, TRUE);
  mkdir($resources, 0700, TRUE);
  file_put_contents($metadata . '/record.cmdi', '<CMD>validated</CMD>');
  file_put_contents($resources . '/example.png', 'file');
  file_put_contents($root . '/source.cmdi', '<CMD>source</CMD>');
  \Drupal\file\Entity\File::$uri = $root . '/source.cmdi';

  $bundle = new class($resources) implements \Drupal\flat_deposit\Entity\FlatBundleInterface {
    public string $deleted = '';
    public string $type = 'new';
    public string $original = '';
    public function __construct(public string $location) {}
    public function getLocation(): string { return $this->location; }
    public function getOwnerId(): int { return 1; }
    public function getParentNode(): object {
      return new class { public function get(string $name): object { return (object) ['value' => 'lat_parent']; } };
    }
    public function get(string $name): object {
      if (in_array($name, ['flat_type', 'flat_location', 'flat_original_path'], TRUE)) {
        return (object) ['value' => match ($name) {
          'flat_type' => $this->type, 'flat_location' => $this->location, 'flat_original_path' => $this->original,
        }];
      }
      return (object) ['value' => $name === 'title' ? 'Test' : ($name === 'flat_deleted_resources' ? $this->deleted : NULL),
        'target_id' => $name === 'flat_cmdi_file' ? 1 : NULL];
    }
  };

  try {
    $first = \Drupal\flat_deposit\Ingest\ValidatedSip::fingerprint($bundle, 'Bundle_test');
    if (!$first || $first !== \Drupal\flat_deposit\Ingest\ValidatedSip::fingerprint($bundle, 'Bundle_test')) {
      throw new \RuntimeException('Unchanged SIP should have a stable fingerprint.');
    }
    $bundle->deleted = 'd10001';
    if (\Drupal\flat_deposit\Ingest\ValidatedSip::fingerprint($bundle, 'Bundle_test') !== NULL) {
      throw new \RuntimeException('A legacy validated deletion SIP without its access manifest must not resume.');
    }
    file_put_contents($metadata . '/removal-access.json', '{"resources":{"file":{"mode":"keep"}}}');
    $with_access = \Drupal\flat_deposit\Ingest\ValidatedSip::fingerprint($bundle, 'Bundle_test');
    file_put_contents($metadata . '/removal-access.json', '{"resources":{"file":{"mode":"restrict"}}}');
    if (!$with_access || $with_access === \Drupal\flat_deposit\Ingest\ValidatedSip::fingerprint($bundle, 'Bundle_test')) {
      throw new \RuntimeException('Changed removed-file access must invalidate the validated SIP.');
    }
    $bundle->deleted = '';
    unlink($metadata . '/removal-access.json');
    file_put_contents($resources . '/example.png', 'changed-size');
    if ($first === \Drupal\flat_deposit\Ingest\ValidatedSip::fingerprint($bundle, 'Bundle_test')) {
      throw new \RuntimeException('Changed resource should invalidate the SIP.');
    }
    $bundle->type = 'update';
    $bundle->location = '';
    $bundle->deleted = 'd10001';
    if (\Drupal\flat_deposit\Ingest\ValidatedSip::fingerprint($bundle, 'Bundle_test') !== NULL) {
      throw new \RuntimeException('Folderless deletion still requires an access manifest.');
    }
    file_put_contents($metadata . '/removal-access.json', '{"resources":{"file":{"mode":"keep"}}}');
    $folderless = \Drupal\flat_deposit\Ingest\ValidatedSip::fingerprint($bundle, 'Bundle_test');
    if (!$folderless || $folderless !== \Drupal\flat_deposit\Ingest\ValidatedSip::fingerprint($bundle, 'Bundle_test')) {
      throw new \RuntimeException('Deletion-only SIP must resume without a data folder.');
    }
    $bundle->deleted = 'd10002';
    if ($folderless === \Drupal\flat_deposit\Ingest\ValidatedSip::fingerprint($bundle, 'Bundle_test')) {
      throw new \RuntimeException('Changed deletion intent must invalidate a folderless SIP.');
    }
    $bundle->original = '/missing/original';
    if (\Drupal\flat_deposit\Ingest\ValidatedSip::fingerprint($bundle, 'Bundle_test') !== NULL) {
      throw new \RuntimeException('A missing selected folder must not become a deletion-only update.');
    }
    $bundle->original = '';
    $bundle->type = 'new';
    if (\Drupal\flat_deposit\Ingest\ValidatedSip::fingerprint($bundle, 'Bundle_test') !== NULL) {
      throw new \RuntimeException('New bundles still require a folder.');
    }
    unlink($metadata . '/removal-access.json');
    if (\Drupal\flat_deposit\Ingest\ValidatedSip::fingerprint($bundle, '../other') !== NULL) {
      throw new \RuntimeException('Unsafe SIP ID should be rejected.');
    }
    file_put_contents($root . '/bags/Bundle_test/deposit.properties', "state.label=ARCHIVED\n");
    if (!\Drupal\flat_deposit\Ingest\ValidatedSip::markPending('Bundle_test')
      || !str_contains(file_get_contents($root . '/bags/Bundle_test/deposit.properties'), 'state.label=SUBMITTED')) {
      throw new \RuntimeException('Resume must clear the previous successful status.');
    }
    echo "PASS: stable snapshot, changed resource, unsafe SIP ID, and pending status\n";
  }
  finally {
    unlink($metadata . '/record.cmdi');
    unlink($resources . '/example.png');
    unlink($root . '/source.cmdi');
    if (is_file($root . '/bags/Bundle_test/deposit.properties')) {
      unlink($root . '/bags/Bundle_test/deposit.properties');
    }
    rmdir($metadata);
    rmdir(dirname($metadata));
    rmdir(dirname(dirname($metadata)));
    rmdir(dirname(dirname(dirname($metadata))));
    rmdir($resources);
    rmdir(dirname($resources));
    rmdir(dirname(dirname($resources)));
    rmdir($root);
  }
}
