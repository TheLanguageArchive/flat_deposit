<?php
/**
 * Opening the update-bundle form writes nothing; submitting it stores the
 * archived CMDI once (production-readiness Low item: GET side effects).
 */
namespace Drupal\Core\Controller { abstract class ControllerBase {} }
namespace Drupal\Core\Session { interface AccountInterface {} }
namespace Drupal\Core\Form {
  interface FormStateInterface {}
  class FormBuilderInterface { const AJAX_FORM_REQUEST = 'ajax_form'; }
}
namespace Drupal\Core\Entity {
  class ContentEntityForm {
    public $entity;
    public int $parentSaves = 0;
    public array $messages = [];
    public function buildEntity(array $form, \Drupal\Core\Form\FormStateInterface $state) { return $this->entity; }
    public function validateForm(array &$form, \Drupal\Core\Form\FormStateInterface $state) { return $this->buildEntity($form, $state); }
    public function save(array $form, \Drupal\Core\Form\FormStateInterface $state) { $this->parentSaves++; return 1; }
    public function t($text, array $args = []) { return strtr($text, $args); }
    public function currentUser() { return \Drupal::currentUser(); }
    public function messenger() {
      $form = $this;
      return new class($form) {
        public function __construct(private $form) {}
        public function addError($message) { $this->form->messages[] = 'error: ' . $message; }
        public function addStatus($message) { $this->form->messages[] = 'status: ' . $message; }
      };
    }
  }
}
namespace Drupal\node\Entity {
  class Node {
    public function __construct(public ?string $fid = 'lat_1839_00000000-0000-0000-0000-000000000001') {}
    public function id() { return 42; }
    public function getTitle() { return 'Archived bundle'; }
    public function hasField($name) { return $name === 'field_fid'; }
    public function get($name) {
      $fid = $this->fid;
      return new class($fid) {
        public function __construct(public ?string $value) {}
        public function isEmpty() { return $this->value === NULL; }
      };
    }
  }
}
namespace Drupal\file\Entity {
  class File {
    public static array $created = [];
    public bool $permanent = FALSE;
    public int $saves = 0;
    public function __construct(public array $values, public int $fid) {}
    public static function create(array $values) { return self::$created[] = new self($values, count(self::$created) + 1); }
    public static function load($fid) { return self::$created[$fid - 1] ?? NULL; }
    public function setPermanent() { $this->permanent = TRUE; }
    public function save() { $this->saves++; }
    public function id() { return $this->fid; }
    public function getFileUri() { return $this->values['uri']; }
  }
}
namespace Drupal\flat_deposit\Access { trait DepositWriteAccessTrait {} }
namespace Drupal\flat_deposit\Entity {
  interface FlatBundleInterface {}
  class FlatBundle { const STATUS_OPEN = 'open'; }
}
namespace Drupal\flat_deposit\Helper {
  class FlatUtils {
    public static string|false $cmdi = '<CMD>archived</CMD>';
    public static int $fetches = 0;
    public static function getParentNid($nid) { return 7; }
    public static function getParentNidByFid($fid) { return $fid === 'lat_1839_00000000-0000-0000-0000-000000000001' ? 42 : FALSE; }
    public static function getCmdiFile($nid) { self::$fetches++; return $nid === 42 ? self::$cmdi : FALSE; }
    public static function getChildrenTitles($nid) { return []; }
    public static function repositoryUrl($node) { return new class { public function toString() { return '/repository/42'; } }; }
  }
  class FlatBundleHelper {
    public static function checkUniquenessNaming(...$args) { return TRUE; }
  }
}
namespace Symfony\Component\HttpFoundation {
  class RedirectResponse { public function __construct(public string $url) {} }
}
namespace {
  function t($text, array $args = []) { return strtr($text, $args); }
  function check($value, string $message) { if (!$value) throw new \RuntimeException($message); }

  /** metadata:// mapped to a scratch directory, recording every write. */
  class MetadataWrapper {
    public static string $root;
    public static array $writes = [];
    public $context;
    private $handle;
    public static function path($uri) { return self::$root . '/' . substr($uri, strlen('metadata://')); }
    public function stream_open($uri, $mode) { self::$writes[] = $uri; $this->handle = fopen(self::path($uri), $mode); return (bool) $this->handle; }
    public function stream_write($data) { return fwrite($this->handle, $data); }
    public function stream_close() { fclose($this->handle); }
    public function url_stat($uri, $flags) { return @stat(self::path($uri)); }
    public function mkdir($uri, $mode, $options) { self::$writes[] = $uri; return mkdir(self::path($uri), 0775, TRUE); }
  }
  stream_wrapper_register('metadata', MetadataWrapper::class);
  MetadataWrapper::$root = sys_get_temp_dir() . '/flat-update-cmdi-' . bin2hex(random_bytes(4));
  mkdir(MetadataWrapper::$root);

  class Account implements \Drupal\Core\Session\AccountInterface {
    public function id() { return 5; }
    public function getAccountName() { return 'depositor@example.org'; }
  }
  class Field {
    public function __construct(public $value = NULL, public $target_id = NULL, public $entity = NULL) {}
    public function isEmpty() { return $this->value === NULL && $this->target_id === NULL; }
  }
  class StagedBundle implements \Drupal\flat_deposit\Entity\FlatBundleInterface {
    public array $fields = [];
    public function __construct(public array $values) {
      foreach ($values as $name => $value) {
        $this->fields[$name] = is_array($value) ? new Field(NULL, $value['target_id']) : new Field($value);
      }
      $this->fields['flat_parent'] = new Field($values['flat_parent'], $values['flat_parent'],
        new class { public function label() { return 'Parent collection'; } });
    }
    public function get($name) { return $this->fields[$name] ??= new Field(); }
    public function set($name, $value) {
      $this->fields[$name] = is_array($value) ? new Field(NULL, $value['target_id']) : new Field($value);
      return $this;
    }
    public function hasField($name) { return TRUE; }
    public function label() { return $this->get('title')->value; }
    public function isNew() { return TRUE; }
    public function id() { return 3; }
    public function getOwner() { return new Account(); }
  }
  class State implements \Drupal\Core\Form\FormStateInterface {
    public array $errors = [];
    public array $storage = [];
    public bool $rebuild = FALSE;
    public $redirect = NULL;
    public function __construct(public array $trigger = []) {}
    public function getTriggeringElement() { return $this->trigger; }
    public function getValue($name) { return NULL; }
    public function getUserInput() { return []; }
    public function setErrorByName($name, $message) { $this->errors[$name] = $message; }
    public function getErrors() { return $this->errors; }
    public function set($key, $value) { $this->storage[$key] = $value; return $this; }
    public function get($key) { return $this->storage[$key] ?? NULL; }
    public function setRebuild($rebuild = TRUE) { $this->rebuild = $rebuild; return $this; }
    public function setRedirect(...$args) { $this->redirect = $args; }
  }
  class Drupal {
    public static array $mkdirs = [];
    public static array $moves = [];
    public static array $errors = [];
    public static function currentUser() { return new Account(); }
    public static function messenger() {
      return new class { public function addError($message) { Drupal::$errors[] = $message; } };
    }
    public static function entityTypeManager() {
      return new class {
        public function getStorage($type) {
          return new class($type) {
            public function __construct(private string $type) {}
            public function load($id) { return new class { public function getTitle() { return 'Parent collection'; } }; }
            public function create(array $values) { return new StagedBundle($values); }
          };
        }
      };
    }
    public static function service($id) {
      if ($id === 'file_system') {
        return new class {
          public function mkdir($uri, $mode, $recursive) { Drupal::$mkdirs[] = $uri; return mkdir($uri, 0775, $recursive); }
        };
      }
      if ($id === 'file.repository') {
        return new class {
          public function move($file, $destination) { Drupal::$moves[] = [$file->getFileUri(), $destination]; return $file; }
        };
      }
      throw new \RuntimeException('Unexpected service ' . $id);
    }
    public static function request() {
      return new class {
        public $query;
        public $headers;
        public function __construct() {
          $this->query = new class { public function get($name) { return NULL; } };
          $this->headers = new class { public function get($name) { return NULL; } };
        }
      };
    }
  }

  $module = dirname(__DIR__, 2);
  require $module . '/src/Helper/FlatBundleException.php';
  require $module . '/src/Helper/UnsafeStagingPathException.php';
  require $module . '/src/Helper/StagingPath.php';
  require $module . '/src/Controller/BundleController.php';
  require $module . '/src/Form/Entity/FlatBundleForm.php';
  class Form extends \Drupal\flat_deposit\Form\Entity\FlatBundleForm {}
  $controller = \Drupal\flat_deposit\Controller\BundleController::class;
  $nothing_written = static fn () => !\Drupal\file\Entity\File::$created && !Drupal::$mkdirs && !MetadataWrapper::$writes;

  try {
    // Opening the form repeatedly (reloads, prefetch, cross-site embeds).
    for ($i = 0; $i < 3; $i++) {
      $bundle = $controller::prepareUpdateStagingEntity(new \Drupal\node\Entity\Node());
    }
    check($bundle instanceof StagedBundle, 'The update form must still get an unsaved bundle');
    check($bundle->get('flat_type')->value === 'update' && $bundle->get('flat_fid')->value === 'lat_1839_00000000-0000-0000-0000-000000000001', 'The bundle must identify the archived bundle');
    check($bundle->get('flat_cmdi_file')->isEmpty(), 'Opening the form must not attach a CMDI file');
    check($nothing_written(), 'Opening the form must not write files, directories or file entities');

    // Preparation failures keep the RedirectResponse contract.
    \Drupal\flat_deposit\Helper\FlatUtils::$cmdi = FALSE;
    $redirect = $controller::prepareUpdateStagingEntity(new \Drupal\node\Entity\Node());
    check($redirect instanceof \Symfony\Component\HttpFoundation\RedirectResponse && $redirect->url === '/repository/42', 'An unreadable CMDI must redirect back');
    check(Drupal::$errors !== [], 'An unreadable CMDI must explain the failure');
    $redirect = $controller::prepareUpdateStagingEntity(new \Drupal\node\Entity\Node(NULL));
    check($redirect instanceof \Symfony\Component\HttpFoundation\RedirectResponse, 'A node without FID must redirect back');
    check($nothing_written(), 'Failed preparation must not write anything');

    // Submitting while the archive is unavailable fails validation.
    $delete_only = ['#flat_delete_only' => TRUE];
    $form = new Form();
    $form->entity = $bundle;
    $state = new State($delete_only);
    $empty = [];
    $form->validateForm($empty, $state);
    check(isset($state->errors['']) && $state->get(Form::ARCHIVED_CMDI) === NULL, 'Submitting without a readable CMDI must fail validation');
    // Without a validated CMDI, save() stores nothing and saves no bundle.
    $form->save([], $state);
    check($state->rebuild && $form->parentSaves === 0 && !\Drupal\file\Entity\File::$created, 'save() must not proceed without the archived CMDI');

    // A valid submission stores the CMDI exactly once, as record.cmdi.
    \Drupal\flat_deposit\Helper\FlatUtils::$cmdi = '<CMD>archived</CMD>';
    $form = new Form();
    $form->entity = $bundle;
    $state = new State($delete_only);
    $form->validateForm($empty, $state);
    check(!$state->errors && $state->get(Form::ARCHIVED_CMDI) === '<CMD>archived</CMD>', 'A valid submission must read the archived CMDI');
    check(!\Drupal\file\Entity\File::$created, 'Validation must not write the CMDI');
    $form->save([], $state);
    check(count(\Drupal\file\Entity\File::$created) === 1 && $form->parentSaves === 1, 'Saving must store one CMDI file and the bundle');
    $file = \Drupal\file\Entity\File::$created[0];
    check($file->permanent && $file->values['uid'] === 5 && $file->values['filemime'] === 'application/x-cmdi+xml', 'The stored CMDI must be a permanent file of the depositor');
    check(file_get_contents(MetadataWrapper::path($file->values['uri'])) === '<CMD>archived</CMD>', 'The archived CMDI must be written to the staging area');
    check(str_starts_with($file->values['uri'], 'metadata://depositor_at_example.org/.bundle/update_'), 'The CMDI must be written to the owner\'s metadata area');
    check($bundle->get('flat_cmdi_file')->target_id === 1, 'The bundle must reference the stored CMDI');
    check(Drupal::$moves === [[$file->values['uri'], 'metadata://depositor_at_example.org/Parent collection/Archived bundle/record.cmdi']], 'The CMDI must be moved to record.cmdi in the bundle directory');
    check($state->get(Form::ARCHIVED_CMDI) === NULL, 'The fetched CMDI must not stay in the form state');
    echo "PASS: no writes when opening the update form, redirect contract, submit-time CMDI fetch, single stored record.cmdi\n";
  }
  finally {
    exec('rm -rf ' . escapeshellarg(MetadataWrapper::$root));
  }
}
