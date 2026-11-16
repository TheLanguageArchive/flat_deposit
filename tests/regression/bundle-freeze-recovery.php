<?php
/** Verify the one-off recovery refuses changed/submitted jobs and frozen data. */
namespace Drupal\flat_deposit\Helper {
    class FlatUtils { public static function getChildrenTitles($id, ?string $fid = NULL) {} }
    class FlatBundleHelper {
        public static bool $conflict = FALSE;
        public static function validate_naming($bundle) {
            if (self::$conflict) throw new \RuntimeException('Another sibling reserves this name.');
        }
    }
}
namespace {
    class Drupal {
        public static array $job;
        public static object $bundle;
        public static bool $busy = FALSE;
        public static bool $saveFails = FALSE;
        public static int $saves = 0;
        public static int $deletes = 0;
        public static int $releases = 0;
        public static int $rollbacks = 0;
        public static function lock() { return new class {
            public function acquire($key, $seconds) { return !Drupal::$busy; }
            public function release($key) { Drupal::$releases++; }
        }; }
        public static function service($id) { return new class {
            public function get($key, $default) { return Drupal::$job; }
            public function delete($key) { Drupal::$deletes++; Drupal::$job = []; }
        }; }
        public static function entityTypeManager() { return new class {
            public function getStorage($type) { return new class {
                public function resetCache($ids) {}
                public function load($id) { return Drupal::$bundle; }
            }; }
        }; }
        public static function database() { return new class {
            public function startTransaction() { return new class {
                public function rollBack() { Drupal::$rollbacks++; }
            }; }
        }; }
    }
    class RecoveryWrapper {
        public static string $root;
        public $context;
        public function url_stat($path, $flags) {
            return @stat(preg_replace('@^(nextcloud|freeze)://@', self::$root . '/$1/', $path));
        }
    }
    function fixture() {
        Drupal::$job = ['job_id' => '10d30173956dba83832d85a8cb488544', 'bundle_id' => 13,
            'phase' => 'needs_review', 'validate_only' => TRUE, 'sip_id' => '',
            'recovery_reason' => 'Unable to move bundle data to freeze'];
        Drupal::$busy = Drupal::$saveFails = FALSE;
        Drupal::$saves = Drupal::$deletes = Drupal::$releases = Drupal::$rollbacks = 0;
        \Drupal\flat_deposit\Helper\FlatBundleHelper::$conflict = FALSE;
        Drupal::$bundle = new class {
            public array $fields;
            public function __construct() {
                $this->fields = [
                    'flat_type' => (object) ['value' => 'update'],
                    'flat_bundle_status' => (object) ['value' => 'failed'],
                    'flat_fid' => (object) ['value' => 'lat_12345_3b3d563e_87bd_4f7a_be87_5185394766f4'],
                    'flat_parent' => (object) ['target_id' => 987819, 'entity' => new \stdClass()],
                    'flat_original_path' => (object) ['value' => 'nextcloud://admin/files/test_update'],
                    'flat_location' => new class {
                        public $value = NULL;
                        public function isEmpty() { return $this->value === NULL; }
                    },
                    'flat_deleted_resources' => (object) ['value' => 'd10001'],
                ];
            }
            public function get($name) { return $this->fields[$name]; }
            public function set($name, $value) { $this->fields[$name]->value = $value; return $this; }
            public function save() {
                if (Drupal::$saveFails) throw new \RuntimeException('Database failure');
                Drupal::$saves++;
            }
        };
    }
    function check($actual, $expected, $message) {
        if ($actual !== $expected) throw new \RuntimeException($message);
    }
    function runRecovery(): string {
        ob_start();
        try { include dirname(__DIR__, 2) . '/scripts/recover-bundle-13-freeze.php'; return ob_get_contents(); }
        finally { ob_end_clean(); }
    }
    RecoveryWrapper::$root = sys_get_temp_dir() . '/flat-freeze-recovery-' . bin2hex(random_bytes(8));
    $source = RecoveryWrapper::$root . '/nextcloud/admin/files/test_update';
    mkdir($source, 0775, TRUE);
    mkdir(RecoveryWrapper::$root . '/freeze/data', 0775, TRUE);
    stream_wrapper_register('nextcloud', RecoveryWrapper::class);
    stream_wrapper_register('freeze', RecoveryWrapper::class);
    $previous = getenv('FLAT_RECOVERY_APPLY');
    try {
        putenv('FLAT_RECOVERY_APPLY');
        fixture();
        check(str_starts_with(runRecovery(), 'DRY RUN:'), TRUE, 'Default must be dry run');
        check(Drupal::$saves + Drupal::$deletes, 0, 'Dry run changed bundle/job');
        check(Drupal::$releases, 1, 'Dry run leaked the worker lock');
        putenv('FLAT_RECOVERY_APPLY=1');
        foreach ([
            fn() => Drupal::$job['job_id'] = 'different-job',
            fn() => Drupal::$job['sip_id'] = 'Bundle_already_submitted',
            fn() => Drupal::$job['phase'] = 'queued',
            fn() => Drupal::$job['validate_only'] = FALSE,
            fn() => Drupal::$bundle->fields['flat_fid']->value = 'another-bundle',
            fn() => Drupal::$bundle->fields['flat_parent']->target_id = 1,
            fn() => Drupal::$bundle->fields['flat_location']->value = 'freeze://data/13',
            fn() => \Drupal\flat_deposit\Helper\FlatBundleHelper::$conflict = TRUE,
        ] as $change) {
            fixture(); $change();
            try { runRecovery(); throw new \LogicException('Expected recovery refusal'); }
            catch (\RuntimeException $exception) {}
            check(Drupal::$saves + Drupal::$deletes, 0, 'Refused recovery changed bundle/job');
            check(Drupal::$releases, 1, 'Refused recovery leaked the lock');
        }
        fixture();
        mkdir(RecoveryWrapper::$root . '/freeze/data/13'); clearstatcache();
        try { runRecovery(); throw new \LogicException('Expected frozen-data refusal'); }
        catch (\RuntimeException $exception) {}
        check(Drupal::$saves + Drupal::$deletes, 0, 'Existing frozen data was ignored');
        rmdir(RecoveryWrapper::$root . '/freeze/data/13'); clearstatcache();
        fixture(); Drupal::$saveFails = TRUE;
        try { runRecovery(); throw new \LogicException('Expected save failure'); }
        catch (\RuntimeException $exception) {}
        check(Drupal::$deletes, 0, 'Failed save cleared the recovery job');
        check(Drupal::$rollbacks, 1, 'Failed save did not roll back');
        fixture();
        check(str_starts_with(runRecovery(), 'Recovered bundle 13.'), TRUE, 'Valid recovery failed');
        check(Drupal::$saves, 1, 'Recovery must save once');
        check(Drupal::$deletes, 1, 'Recovery must clear only the failed job');
        check(Drupal::$bundle->get('flat_location')->value, 'nextcloud://admin/files/test_update', 'Wrong restored path');
        check(Drupal::$bundle->get('flat_deleted_resources')->value, 'd10001', 'Removed-resource selection changed');
        check(Drupal::$bundle->get('flat_bundle_status')->value, 'failed', 'Recovery changed status');
        echo "PASS: dry run, changed/submitted-job refusal, frozen-data refusal, transaction rollback and guarded recovery\n";
    }
    finally {
        $previous === FALSE ? putenv('FLAT_RECOVERY_APPLY') : putenv('FLAT_RECOVERY_APPLY=' . $previous);
        stream_wrapper_unregister('nextcloud'); stream_wrapper_unregister('freeze');
        $dirs = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(RecoveryWrapper::$root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($dirs as $dir) rmdir($dir->getPathname());
        rmdir(RecoveryWrapper::$root);
    }
}
