<?php
// Run directly with PHP; a fake bagger isolates transport selection from BagIt itself.
namespace {
    if (($argv[1] ?? '') === '--fake-bagger') {
        if ($argv[2] !== '--md5' || $argv[3] !== '--quiet') exit(2);
        if (!is_dir($argv[4])) exit(3);
        file_put_contents($argv[4] . '/bagger-ran', 'ok');
        exit(0);
    }
    require dirname(__DIR__, 2) . '/Helpers/IngestService/SIP.php';
    final class Drupal {
        public static function config($name) {
            return new class {
                public function get($key) {
                    return ['bag_exe' => escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' --fake-bagger'];
                }
            };
        }
        public static function service($name) {
            throw new \RuntimeException('DoorKeeper bag creation unexpectedly requested the ZIP script');
        }
        public static function moduleHandler() {
            return new class { public function loadInclude(...$args) {} };
        }
    }
    class TestSip extends \SIP {
        public bool $zipRequested = false;
        public function __construct($path) { $this->frozenSipDir = $path; $this->sipId = 'test'; }
        public function init($info) {}
        public function authenticateUser() {}
        public function prepareSipData() {}
        public function validateResources() {}
        public function addResourcesToCmdi() {}
        public function finish() {}
        public function customRollback($message) {}
        public function logging($message) {}
        protected function createSipZip() { $this->zipRequested = true; }
    }
    class Sword {
        public function postSip(...$args) {
            if (!$GLOBALS['sip']->zipRequested) throw new \RuntimeException('SWORD archive was not prepared');
            return true;
        }
        public function checkStatus($id) { return true; }
    }
    function check($condition, $message) { if (!$condition) throw new \RuntimeException($message); }
    $path = sys_get_temp_dir() . "/flat-bag 'quoted' " . bin2hex(random_bytes(6));
    mkdir($path);
    try {
        $sip = new TestSip($path);
        check($sip->createBag() === true, 'Bag preparation failed');
        check(is_file($path . '/bagger-ran'), 'Bagger must run with the intact directory argument');
        check(!$sip->zipRequested, 'DoorKeeper should not build an archive');
        check($sip->doSword() === true && $sip->zipRequested, 'SWORD must still prepare its archive');
        unlink($path . '/bagger-ran');
        rmdir($path);
        try {
            $sip->createBag();
            throw new \LogicException('Bagger failure was ignored');
        } catch (\IngestServiceException $expected) {}
        echo "PASS: bagger execution, quoted paths, DoorKeeper without ZIP, SWORD archive, and failure handling\n";
    } finally {
        if (is_file($path . '/bagger-ran')) unlink($path . '/bagger-ran');
        if (is_dir($path)) rmdir($path);
    }
}

