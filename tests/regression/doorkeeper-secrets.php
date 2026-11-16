<?php
/** Standalone regression checks; minimal Drupal doubles, no database required. */
namespace Drupal\Core\Form {
  interface FormStateInterface { public function getValue($key); }
  class ConfigFormBase {
    protected function config($name) { return \Drupal::$config; }
    public function submitForm(array &$form, FormStateInterface $state) {}
  }
}
namespace {
  final class TestConfig {
    public function __construct(public array $data) {}
    public function set($key, $value) { $this->data[$key] = $value; return $this; }
    public function clear($key) {
      [$parent, $child] = explode('.', $key, 2);
      unset($this->data[$parent][$child]); return $this;
    }
    public function save() { return $this; }
    public function getEditable($name) { return $this; }
  }
  final class Drupal {
    public static TestConfig $config;
    public static function configFactory() { return self::$config; }
  }
  function t($message) { return $message; }
  function check($ok, $message) { if (!$ok) throw new \RuntimeException($message); }
  $root = dirname(__DIR__, 2);
  require_once $root . '/Helpers/IngestService/Doorkeeper.php';
  require_once $root . '/src/Form/AdminForm.php';
  require_once $root . '/flat_deposit.install';
  $client = new class extends \Doorkeeper {
    public function credentials() { return $this->getUserPwd(); }
  };
  $path = tempnam(sys_get_temp_dir(), 'dk-secret-');
  $previous = getenv('DOORKEEPER_API_PASSWORD_FILE');
  putenv('DOORKEEPER_API_PASSWORD_FILE=' . $path);
  try {
    file_put_contents($path, "secret-value\r\n");
    Drupal::$config = new TestConfig(['flat_deposit_doorkeeper' => [
      'url' => 'http://doorkeeper:8080/flat/doorkeeper/', 'port' => 8080,
      'user' => 'legacy-user', 'password' => 'legacy-password', 'password_file' => '/legacy/path',
    ]]);
    check($client->credentials() === 'flat:secret-value', 'Mounted secret must override all legacy settings');
    flat_deposit_update_10005();
    check(Drupal::$config->data['flat_deposit_doorkeeper'] === [
      'url' => 'http://doorkeeper:8080/flat/doorkeeper/', 'port' => 8080,
    ], 'Update must remove credentials and preserve endpoint');
    flat_deposit_update_10005();
    $state = new class implements \Drupal\Core\Form\FormStateInterface {
      public function getValue($key) { return $key === 'doorkeeper' ? [
        'url' => 'http://doorkeeper:8080/new/', 'port' => 8080,
        'user' => 'injected', 'password' => 'injected', 'password_file' => '/injected',
      ] : []; }
    };
    $form = [];
    (new \Drupal\flat_deposit\Form\AdminForm())->submitForm($form, $state);
    check(Drupal::$config->data['flat_deposit_doorkeeper'] === [
      'url' => 'http://doorkeeper:8080/new/', 'port' => 8080,
    ], 'Settings save must whitelist endpoint fields');
    check($client->credentials() === 'flat:secret-value', 'Settings save must not affect authentication');
    foreach (['', "\r\n"] as $empty) {
      file_put_contents($path, $empty);
      try { $client->credentials(); throw new \LogicException('Empty secret accepted'); }
      catch (\RuntimeException $expected) {}
    }
    unlink($path);
    try { $client->credentials(); throw new \LogicException('Missing secret accepted'); }
    catch (\RuntimeException $expected) {}
    // A directory must not be accepted as a credential file either.
    putenv('DOORKEEPER_API_PASSWORD_FILE=' . sys_get_temp_dir());
    try { $client->credentials(); throw new \LogicException('Non-file secret accepted'); }
    catch (\RuntimeException $expected) {}
    echo "PASS: secret-only credentials, config cleanup, settings save, and failure cases\n";
  } finally {
    if (is_file($path)) unlink($path);
    putenv($previous === FALSE ? 'DOORKEEPER_API_PASSWORD_FILE' : 'DOORKEEPER_API_PASSWORD_FILE=' . $previous);
  }
}
