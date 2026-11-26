<?php
/** Regression coverage for update-name validation and freeze location saves. */
namespace Drupal\Core\File { interface FileSystemInterface { const EXISTS_REPLACE = 1; } }
namespace Drupal\file\Entity {
    class File {
        public static function load($id) {
            return new class {
                public function getFileUri() { return \FreezeWrapper::$root . '/missing.cmdi'; }
            };
        }
    }
}
namespace {
    class Drupal {
        public static array $children = [];
        public static bool $lookupFails = FALSE;
        public static array $conditions = [];
        public static function entityTypeManager() { return new class {
            public function getStorage($type) { return new class {
                public function getQuery() { return $this; }
                public function accessCheck($value) { check($value, FALSE, 'Naming must include inaccessible siblings'); return $this; }
                public function condition($field, $value) { Drupal::$conditions[$field] = $value; return $this; }
                public function execute() {
                    if (Drupal::$lookupFails) throw new \RuntimeException('Lookup failed');
                    return array_keys(Drupal::$children);
                }
                public function loadMultiple($ids) { return Drupal::$children; }
            }; }
        }; }
        public static function logger($channel) { return new class { public function error(...$args) {} }; }
        public static function moduleHandler() { return new class {
            public function loadInclude(...$args) { require_once dirname(__DIR__, 2) . '/Helpers/IngestService/SIP.php'; }
            public function invokeAll(...$args) {}
        }; }
        public static function service($id) {
            if ($id !== 'file_system') throw new \RuntimeException('Unexpected service: ' . $id);
            return new class {
                public function mkdir($path, $mode, $recursive) { return mkdir(FreezeWrapper::path($path), 0775, $recursive); }
                public function move($source, $target, $flags) {
                    return rename(FreezeWrapper::path($source), FreezeWrapper::path($target)) ? $target : FALSE;
                }
            };
        }
    }
    class FreezeWrapper {
        public static string $root;
        public $context;
        public static function path($uri) { return str_replace('freeze://', self::$root . '/', $uri); }
        public function url_stat($uri, $flags) { return @stat(self::path($uri)); }
    }
    class ArchivedNode {
        public function __construct(private string $title, private ?string $fid) {}
        public function label() { return $this->title; }
        public function hasField($name) { return $name === 'field_fid' && $this->fid !== NULL; }
        public function get($name) { return (object) ['value' => $this->fid]; }
    }
    class StagedBundle {
        public int $saves = 0;
        public array $fields;
        public function __construct(string $type = 'update', ?string $fid = 'lat_12345_3b3d563e') {
            $this->fields = [
                'flat_parent' => (object) ['entity' => new class { public function id() { return 987819; } }],
                'flat_type' => (object) ['value' => $type],
                'flat_fid' => (object) ['value' => $fid],
                'flat_source' => (object) ['value' => 'cloud'],
                'flat_location' => (object) ['value' => FreezeWrapper::$root . '/nextcloud/test_update'],
                'flat_original_path' => (object) ['value' => FreezeWrapper::$root . '/nextcloud/test_update'],
                'flat_cmdi_file' => (object) ['value' => NULL, 'target_id' => NULL],
                'flat_deleted_resources' => (object) ['value' => 'd10001'],
            ];
        }
        public function getTitle() { return 'Test bundle 1'; }
        public function get($name) { return $this->fields[$name]; }
        public function getEntityTypeId() { return 'flat_bundle'; }
        public function id() { return 13; }
        public function set($name, $value) { $this->fields[$name]->value = $value; return $this; }
        public function save() { $this->saves++; }
    }
    function check($actual, $expected, $message) {
        if ($actual !== $expected) throw new \RuntimeException($message . ': ' . var_export($actual, TRUE));
    }
    function rejects(callable $callback, string $message) {
        try { $callback(); }
        catch (\Exception $exception) { check($exception->getMessage(), $message, 'Wrong failure reason'); return; }
        throw new \RuntimeException('Expected failure: ' . $message);
    }
    require dirname(__DIR__, 2) . '/src/Helper/FlatBundleException.php';
    require dirname(__DIR__, 2) . '/src/Helper/FlatUtils.php';
    require dirname(__DIR__, 2) . '/src/Helper/FlatBundleHelper.php';
    require dirname(__DIR__, 2) . '/Helpers/IngestService/Bundle.php';
    class TestBundlePipeline extends Bundle {
        public function __construct($node, bool $validate = TRUE) { $this->node = $node; $this->test = $validate; }
        public function logging($message) {}
    }

    FreezeWrapper::$root = sys_get_temp_dir() . '/flat-update-freeze-' . bin2hex(random_bytes(8));
    mkdir(FreezeWrapper::$root . '/nextcloud/test_update', 0775, TRUE);
    mkdir(FreezeWrapper::$root . '/data', 0775, TRUE);
    file_put_contents(FreezeWrapper::$root . '/nextcloud/test_update/elan-viewer-timeline.png', 'staged file');
    stream_wrapper_register('freeze', FreezeWrapper::class);
    $warnings = [];
    set_error_handler(function ($level, $message) use (&$warnings) {
        if ($level !== E_USER_WARNING) return FALSE;
        $warnings[] = $message;
        return TRUE;
    });
    try {
        $folderless = new StagedBundle();
        $folderless->set('flat_location', NULL)->set('flat_original_path', NULL);
        $pipeline = new TestBundlePipeline($folderless);
        check($pipeline->prepareSipData(), TRUE, 'Deletion-only preparation must skip the data move');
        check($folderless->saves, 0, 'No frozen data location should be invented');
        check($pipeline->validateResources(), TRUE, 'Pending deletions must validate without a folder');
        check(\Drupal\flat_deposit\Helper\FlatBundleHelper::moveBundleData($folderless, 'data', 'unfreeze'), NULL, 'Deletion-only rollback has no data to restore');
        $folderless->set('flat_deleted_resources', '');
        rejects(fn() => $pipeline->validateResources(), 'There are no (accessible) files in the chosen folder.');
        $collision = 'A collection or bundle with the same or very similar name already exists at this location in the archive. Please use a different name.';
        $self = new ArchivedNode('TEST BUNDLE 1', 'lat_12345_3b3d563e');
        Drupal::$children = [$self];
        $bundle = new StagedBundle();
        \Drupal\flat_deposit\Helper\FlatBundleHelper::validate_naming($bundle);
        check(Drupal::$conditions['field_member_of'], 987819, 'Lookup must use the Drupal parent ID');
        check(\Drupal\flat_deposit\Helper\FlatUtils::getChildrenTitles(987819), ['TEST BUNDLE 1'], 'Other callers must retain all titles');
        foreach ([new StagedBundle('new'), new StagedBundle('update', ''), new StagedBundle('update', NULL)] as $invalid) {
            rejects(fn() => \Drupal\flat_deposit\Helper\FlatBundleHelper::validate_naming($invalid), $collision);
        }
        foreach (['lat_12345_3b3d563e_other', 'LAT_12345_3B3D563E', NULL, ''] as $other_fid) {
            Drupal::$children = [$self, new ArchivedNode('test bundle 1', $other_fid)];
            rejects(fn() => \Drupal\flat_deposit\Helper\FlatBundleHelper::validate_naming($bundle), $collision);
        }
        Drupal::$children = [$self, new ArchivedNode('Another bundle', 'other')];
        \Drupal\flat_deposit\Helper\FlatBundleHelper::validate_naming($bundle);
        Drupal::$lookupFails = TRUE;
        rejects(fn() => \Drupal\flat_deposit\Helper\FlatBundleHelper::validate_naming($bundle), 'Unable to validate bundle-name uniqueness at this location.');
        Drupal::$lookupFails = FALSE;

        // Reproduce the reported failure with real source files and actual helper.
        Drupal::$children = [$self, new ArchivedNode('test bundle 1', 'other')];
        $source = $bundle->get('flat_location')->value;
        rejects(fn() => (new TestBundlePipeline($bundle))->prepareSipData(), 'Unable to move bundle data to freeze');
        check($bundle->get('flat_location')->value, $source, 'Failed freeze erased the staging path');
        check($bundle->saves, 0, 'Failed freeze saved the entity');
        check(is_file($source . '/elan-viewer-timeline.png'), TRUE, 'Failed validation moved source files');
        check(file_exists('freeze://data/13'), FALSE, 'Failed validation created frozen data');
        check(end($warnings), $collision, 'Failure was not the naming check');

        // Successful data movement survives a subsequent metadata failure.
        Drupal::$children = [$self];
        $bundle->fields['flat_cmdi_file'] = (object) ['value' => NULL, 'target_id' => 1];
        rejects(fn() => (new TestBundlePipeline($bundle))->prepareSipData(), 'Unable to move bundle metadata to freeze');
        check($bundle->get('flat_location')->value, 'freeze://data/13', 'Metadata failure lost the actual frozen data location');
        check($bundle->saves, 1, 'Successful data freeze must save once');
        check(file_get_contents(FreezeWrapper::$root . '/data/13/elan-viewer-timeline.png'), 'staged file', 'Data was not moved');
        check(is_dir($source), FALSE, 'Source directory was not moved');
        check($bundle->get('flat_deleted_resources')->value, 'd10001', 'Removed-resource selection changed');
        check((new TestBundlePipeline($bundle, FALSE))->prepareSipData(), TRUE, 'Archive submission must reuse frozen data');
        check($bundle->saves, 1, 'Archive submission moved or saved data again');

        mkdir($source);
        rejects(fn() => \Drupal\flat_deposit\Helper\FlatBundleHelper::restoreValidationInputs($bundle),
            'Could not restore frozen bundle resources to their original directory.');
        check($bundle->get('flat_location')->value, 'freeze://data/13', 'Restore collision lost frozen location');
        check(is_file(FreezeWrapper::$root . '/data/13/elan-viewer-timeline.png'), TRUE, 'Restore collision lost payload');
        rmdir($source);
        rename(FreezeWrapper::$root . '/data/13', $source);
        clearstatcache();
        $success = new StagedBundle();
        check((new TestBundlePipeline($success))->prepareSipData(), TRUE, 'Data-only freeze failed');
        check($success->get('flat_location')->value, 'freeze://data/13', 'Successful freeze did not update location');
        check($success->saves, 1, 'Successful freeze must save once');
        echo "PASS: exact update identity, sibling collisions, lookup failure, failed/successful freeze, metadata failure and removed-resource preservation\n";
    }
    finally {
        restore_error_handler();
        stream_wrapper_unregister('freeze');
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(FreezeWrapper::$root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($files as $file) { $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname()); }
        rmdir(FreezeWrapper::$root);
    }
}
