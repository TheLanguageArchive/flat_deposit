<?php
/** Exercise real entity-form handlers without a Drupal installation. */
namespace Drupal\Core\Form {
  interface FormStateInterface {}
  class FormBuilderInterface { const AJAX_FORM_REQUEST = 'ajax_form'; }
}
namespace Drupal\Core\Entity {
  class ContentEntityForm {
    public $entity;
    public function form(array $form, \Drupal\Core\Form\FormStateInterface $state) { return $form; }
    public function buildEntity(array $form, \Drupal\Core\Form\FormStateInterface $state) { return $this->entity; }
    public function validateForm(array &$form, \Drupal\Core\Form\FormStateInterface $state) { return $this->buildEntity($form, $state); }
    protected function actions(array $form, \Drupal\Core\Form\FormStateInterface $state): array {
      return ['submit' => ['#type' => 'submit', '#submit' => ['::submitForm', '::save']]];
    }
    protected function getFormDisplay($state) {
      return new class { public function removeComponent($name) {} };
    }
    public function t($text, array $args = []) { return strtr($text, $args); }
    public function currentUser() {
      return new class { public function hasPermission($name) { return FALSE; } };
    }
  }
}
namespace {
  class State implements \Drupal\Core\Form\FormStateInterface {
    public array $errors = [];
    public function __construct(public array $trigger = [], public array $values = [], public array $input = []) {}
    public function getTriggeringElement() { return $this->trigger; }
    public function getValue($name) { return $this->values[$name] ?? NULL; }
    public function getUserInput() { return $this->input; }
    public function setErrorByName($name, $message) { $this->errors[$name] = $message; }
    public function getErrors() { return $this->errors; }
    public array $storage = [];
    public function set($key, $value) { $this->storage[$key] = $value; return $this; }
    public function get($key) { return $this->storage[$key] ?? NULL; }
  }
  class Field {
    public function __construct(public $value = NULL, public $entity = NULL, public $target_id = NULL) {}
    public function isEmpty() { return $this->value === NULL || $this->value === ''; }
  }
  class StagedBundle {
    public array $fields = [];
    public function __construct(string $type = 'update', ?string $uri = NULL) {
      foreach (['flat_type' => $type, 'flat_location' => $uri, 'flat_original_path' => $uri,
        'flat_source' => $uri ? 'cloud' : NULL, 'flat_cmdi_option' => 'new',
        'flat_ws_path' => 'stale-workspace', 'flat_nc_path' => 'stale-cloud'] as $name => $value) {
        $this->fields[$name] = new Field($value);
      }
    }
    public function get($name) { return $this->fields[$name] ??= new Field(); }
    public function set($name, $value) { $this->get($name)->value = $value; return $this; }
    public function hasField($name) { return TRUE; }
    public function label() { return 'Bundle'; }
    public function isNew() { return FALSE; }
    public function id() { return 1; }
    public function toUrl(...$args) { return new class { public function toString() { return '/bundle/1/edit'; } }; }
  }
  class Drupal {
    public static StagedBundle $bundle;
    public static function request() {
      return new class {
        public $query;
        public function __construct() {
          $this->query = new class { public function get($name) { return $name === 'embedded'; } };
        }
        public function isXmlHttpRequest() { return FALSE; }
      };
    }
    public static function moduleHandler() {
      return new class { public function moduleExists($name) { return FALSE; } };
    }
    public static function config($name) { return new class { public function get($name) { return FALSE; } }; }
    public static function entityTypeManager() {
      return new class {
        public function getStorage($name) { return $this; }
        public function load($id) { return Drupal::$bundle; }
      };
    }
  }
  require dirname(__DIR__, 2) . '/src/Form/Entity/FlatBundleForm.php';
  require dirname(__DIR__, 2) . '/src/Helper/FlatBundleException.php';
  require dirname(__DIR__, 2) . '/src/Helper/UnsafeStagingPathException.php';
  require dirname(__DIR__, 2) . '/src/Helper/StagingPath.php';
  require dirname(__DIR__, 2) . '/src/Helper/FlatBundleHelper.php';
  require dirname(__DIR__, 2) . '/src/Helper/BundleActionHelper.php';
  class Form extends \Drupal\flat_deposit\Form\Entity\FlatBundleForm {
    public function buttons($state) { return $this->actions([], $state); }
    protected function fetchArchivedCmdi($bundle): ?string { return '<CMD/>'; }
  }
  function check($value, $message) { if (!$value) throw new \RuntimeException($message); }
  $form = new Form();
  $form->entity = Drupal::$bundle = new StagedBundle();
  $buttons = $form->buttons(new State());
  $delete = $buttons['only_delete_files'];
  check($delete['#value'] === 'only delete files', 'Requested button label missing');
  check($delete['#submit'] === $buttons['submit']['#submit'], 'Deletion must run normal save handlers');
  check($delete['#ajax'] === $buttons['submit']['#ajax'], 'Deletion must retain pane AJAX callbacks');
  $built = $form->form([], new State());
  check(isset($built['bundle_source_browser']['empty']), 'Deletion must be available without directory providers');
  $built = $form->form([], new State($delete, [], ['only_delete_files' => 'only delete files']));
  check($built['bundle_source_browser']['#access'] === FALSE, 'Deletion must ignore stale source widgets');
  $empty = [];
  $state = new State();
  $form->validateForm($empty, $state);
  check(isset($state->errors['bundle_source_browser']), 'Continue must still require a data folder');
  // Choosing deletion must also discard a previously selected folder.
  $form->entity = Drupal::$bundle = new StagedBundle('update', 'nextcloud://user/stale');
  $state = new State($delete, ['flat_deposit_source_id' => 'cloud', 'flat_deposit_picker' => ['cloud' => 'nextcloud://user/stale']]);
  $entity = $form->validateForm($empty, $state);
  check(!$state->errors, 'Deletion-only submit must pass without a folder');
  check($state->get(Form::ARCHIVED_CMDI) === '<CMD/>', 'Deletion-only submit must retain the archived CMDI');
  foreach (['flat_source', 'flat_location', 'flat_original_path', 'flat_ws_path', 'flat_nc_path'] as $name) {
    check($entity->get($name)->value === NULL, 'Deletion-only submit retained ' . $name);
  }
  check(\Drupal\flat_deposit\Helper\BundleActionHelper::bundle_file_exists(1), 'Deletion-only preflight must accept an absent folder');
  check(!\Drupal\flat_deposit\Helper\BundleActionHelper::bundle_new_files(1), 'Deletion-only update must not add files');
  $entity->set('flat_original_path', '/missing/selected-folder');
  check(!\Drupal\flat_deposit\Helper\BundleActionHelper::bundle_file_exists(1), 'Missing selected folders must still fail');
  $form->entity = Drupal::$bundle = new StagedBundle('new');
  check(!isset($form->buttons(new State())['only_delete_files']), 'New bundles must not expose deletion-only action');
  $state = new State($delete);
  $form->validateForm($empty, $state);
  check(isset($state->errors['bundle_source_browser']), 'Forged deletion-only action must not bypass new-bundle validation');
  echo "PASS: deletion button, AJAX handlers, no providers, stale folder clearing, preflight and new-bundle guards\n";
}
