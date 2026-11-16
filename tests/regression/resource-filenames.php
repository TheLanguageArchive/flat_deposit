<?php
/** Exercise CMDI filename resolution without a running Drupal installation. */
namespace Drupal\Core\Form { class FormBase {} }
namespace Drupal\node { interface NodeInterface {} }
namespace Drupal\file { interface FileInterface {} }
namespace Drupal\flat_deposit\Entity { interface FlatBundleInterface {} }
namespace Drupal\flat_deposit\Helper {
    class FlatUtils {
        public static int $archiveLookups = 0;
        public static string|false $xml = FALSE;
        public static function getParentNidByFid($fid) { return 7; }
        public static function getCmdiFile($nid) { self::$archiveLookups++; return self::$xml; }
    }
}
namespace Drupal\node\Entity {
    class Node {
        public static function load($id) { return \Drupal::$nodes[$id] ?? NULL; }
    }
}
namespace {
    require dirname(__DIR__, 2) . '/src/Form/BundleUpdateResourcesForm.php';
    class Drupal {
        public static array $nodes = [];
        public static array $records = [];
        public static int $lookups = 0;
        public static bool $hasMedia = TRUE;
        public static function database() { return new Database(); }
        public static function entityTypeManager() { return new class {
            public function hasDefinition($type) { return Drupal::$hasMedia; }
            public function getStorage($type) { return new MediaStorage(); }
        }; }
    }
    class Database {
        public function schema() { return $this; }
        public function tableExists($table) { return TRUE; }
        public function select($table, $alias) { return new Query($table); }
    }
    class Query {
        private array $values = [];
        public function __construct(private string $table) {}
        public function fields(...$args) { return $this; }
        public function condition($field, $value, $operator = NULL) {
            if (str_ends_with($field, '_value')) $this->values = $value;
            return $this;
        }
        public function range(...$args) { return $this; }
        public function execute() { Drupal::$lookups++; return $this; }
        public function fetchField() {
            foreach ($this->values as $value) {
                if (isset(Drupal::$records[$this->table][$value])) return Drupal::$records[$this->table][$value];
            }
            return FALSE;
        }
    }
    class RepositoryNode implements \Drupal\node\NodeInterface {
        public function id() { return 7; }
        public function label() { return 'A descriptive title'; }
        public function hasField($field) { return $field === 'field_fid'; }
        public function get($field) { return new class {
            public string $value = 'lat_file_7';
            public function isEmpty() { return FALSE; }
        }; }
    }
    class MediaStorage {
        public function getQuery() { return $this; }
        public function accessCheck($value) { return $this; }
        public function condition(...$args) { return $this; }
        public function execute() { return [1]; }
        public function loadMultiple($ids) { return [new class {
            public function hasField($field) { return TRUE; }
            public function getSource() { return new class {
                public function getConfiguration() { return ['source_field' => 'field_file']; }
            }; }
            public function get($field) {
                $entity = $field === 'field_media_use'
                    ? new class { public function label() { return 'Original File'; } }
                    : new class implements \Drupal\file\FileInterface { public function getFilename() { return 'recording.wav'; } };
                return (object) ['entity' => $entity];
            }
        }]; }
    }
    class ResourceForm extends \Drupal\flat_deposit\Form\BundleUpdateResourcesForm {
        public function filename($resource) { return $this->getResourceFilename($resource); }
        public function fid($resource) { return $this->getResourceFid($resource); }
        public function removedLabel($resource) { return $this->getDomResourceLabel(dom_import_simplexml($resource), 'r1'); }
        public function removed($bundle, $cmdi) { return $this->getPersistedRemovedResources($bundle, $cmdi); }
    }
    function resource(string $text, string $attributes = ''): \SimpleXMLElement {
        $xml = simplexml_load_string('<ResourceProxy xmlns="urn:cmd" xmlns:archive="urn:lat" id="r1"><ResourceRef ' . $attributes . '>' . htmlspecialchars($text, ENT_XML1) . '</ResourceRef></ResourceProxy>');
        $xml->registerXPathNamespace('cmd', 'urn:cmd');
        return $xml;
    }
    function check($actual, $expected, $message) {
        if ($actual !== $expected) throw new \RuntimeException($message . ': ' . var_export($actual, TRUE));
    }
    Drupal::$nodes[7] = new RepositoryNode();
    Drupal::$records = [
        'node__field_fid' => ['lat_file_7' => 7],
        'node__field_handle' => ['https://hdl.handle.net/12345/abc' => 7],
    ];
    foreach (['hdl:12345/abc', 'http://hdl.handle.net/12345/abc', 'https://hdl.handle.net/12345/abc', '12345/abc', 'lat_file_7', 'https://fedora.example/rest/lat_file_7'] as $identifier) {
        $form = new ResourceForm();
        $xml = resource($identifier);
        check($form->filename($xml), 'recording.wav', 'Original filename lookup failed');
        $queries = Drupal::$lookups;
        check($form->fid($xml), 'lat_file_7', 'Handle to Fedora lookup failed');
        check($form->removedLabel($xml), 'recording.wav', 'Removed file label differs');
        check(Drupal::$lookups, $queries, 'Repeated resource lookup was not cached');
    }
    $form = new ResourceForm();
    check($form->filename(resource('unresolved', 'archive:flatURI="lat_file_7"')), 'recording.wav', 'Alternate namespace prefix failed');
    check($form->filename(resource('unresolved', 'archive:localURI="folder/local.wav"')), 'local.wav', 'Local filename failed');
    check($form->filename(resource('hdl:12345/missing')), '', 'Unresolved identifier became a filename');
    check($form->removedLabel(resource('hdl:12345/missing')), 'hdl:12345/missing', 'Unresolved label fallback failed');
    Drupal::$records['node__field_pid'] = ['hdl:12345/legacy' => 7];
    check($form->filename(resource('https://hdl.handle.net/12345/legacy')), 'recording.wav', 'Legacy PID lookup failed');
    Drupal::$hasMedia = FALSE;
    check((new ResourceForm())->filename(resource('lat_file_7')), 'A descriptive title', 'Repository title fallback failed');
    Drupal::$hasMedia = TRUE;
    $bundle = new class implements \Drupal\flat_deposit\Entity\FlatBundleInterface {
        public string $deleted = 'd10001';
        public string $access = '';
        public function get($name) {
            return (object) ['value' => match ($name) {
                'flat_deleted_resources' => $this->deleted,
                'flat_previous_version_access' => $this->access,
                'flat_fid' => 'lat_bundle', default => NULL,
            }];
        }
    };
    $staging = simplexml_load_string('<CMD xmlns="urn:cmd" xmlns:a="urn:lat"><Resources><ResourceProxyList><ResourceProxy id="d10001"><ResourceRef a:localURI="folder/recording.wav">hdl:12345/abc</ResourceRef></ResourceProxy></ResourceProxyList></Resources></CMD>');
    check((new ResourceForm())->removed($bundle, $staging), ['d10001' => 'recording.wav'], 'Reopened deletion must retain staging filename');
    check(\Drupal\flat_deposit\Helper\FlatUtils::$archiveLookups, 0, 'Local labels must not require an archive fetch');
    $empty = simplexml_load_string('<CMD xmlns="urn:cmd"><Resources><ResourceProxyList/></Resources></CMD>');
    $bundle->access = json_encode(['lat_file_7' => ['resource_id' => 'd10001', 'filename' => 'original.wav']]);
    check((new ResourceForm())->removed($bundle, $empty), ['d10001' => 'original.wav'], 'Saved label must survive a stripped staging CMDI');
    check((new ResourceForm())->removed($bundle, $staging), ['d10001' => 'original.wav'], 'Saved removal filename must remain stable');
    $bundle->deleted = 'd10001,d10002';
    \Drupal\flat_deposit\Helper\FlatUtils::$xml = '<CMD xmlns="urn:cmd" xmlns:a="urn:lat"><Resources><ResourceProxyList><ResourceProxy id="d10002"><ResourceRef a:localURI="archive/legacy.wav"/></ResourceProxy></ResourceProxyList></Resources></CMD>';
    check((new ResourceForm())->removed($bundle, $empty), ['d10001' => 'original.wav', 'd10002' => 'legacy.wav'], 'Legacy archive fallback must preserve known saved labels');
    \Drupal\flat_deposit\Helper\FlatUtils::$xml = FALSE;
    check((new ResourceForm())->removed($bundle, $empty), ['d10001' => 'original.wav', 'd10002' => 'd10002'], 'Archive outage must not erase saved filenames');
    $bundle->deleted = '';
    check((new ResourceForm())->removed($bundle, $staging), [], 'Undo/reset must remove pending deletion rows');
    echo "PASS: filename resolution, saved/staging deletion labels across reloads, archive fallback/outage and undo/reset\n";
}
