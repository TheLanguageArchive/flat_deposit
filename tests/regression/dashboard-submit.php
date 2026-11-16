<?php
/** Exercise the real dashboard route, form action and AJAX message rendering. */
namespace Drupal\Core\Datetime { interface DateFormatterInterface {} }
namespace Drupal\Core\Entity { interface EntityTypeManagerInterface {} }
namespace Drupal\Core\Render { interface RendererInterface {} }
namespace Drupal\Core\Form {
  interface FormStateInterface {}
  class FormBase {
    public function currentUser() { return new class { public function id() { return 1; } }; }
    public function t($text) { return $text; }
  }
}
namespace Drupal\Core\Controller {
  class ControllerBase extends \Drupal\Core\Form\FormBase {
    public function formBuilder() { return new class { public function getForm($class) { return []; } }; }
    public function messenger() { return \Drupal::$messenger; }
  }
}
namespace Drupal\Core {
  class Url {
    public static function fromRoute($route, $parameters = [], $options = []) {
      return new class($route, $options) {
        public function __construct(private $route, private $options) {}
        public function toString() {
          $path = $this->route === 'flat_deposit.dashboard' ? '/dashboard' : '/deposit/status';
          return $path . (empty($this->options['query']) ? '' : '?' . http_build_query($this->options['query']));
        }
      };
    }
  }
}
namespace Drupal\flat_deposit\Entity {
  class FlatBundle {
    const STATUS_VALIDATING = 'validating', STATUS_ARCHIVING = 'archiving', STATUS_PROCESSING = 'processing';
  }
}
namespace Drupal\flat_deposit\Ingest { class BundleIngestProcessor {} }
namespace Symfony\Component\HttpFoundation { class JsonResponse {} }
namespace {
  class Manager implements \Drupal\Core\Entity\EntityTypeManagerInterface {
    public function getStorage($type) { return $this; }
    public function load($id) { return new \stdClass(); }
    public function getQuery() { return new class {
      private bool $counting = FALSE;
      public function condition(...$args) { return $this; }
      public function sort(...$args) { return $this; }
      public function accessCheck(...$args) { return $this; }
      public function pager(...$args) { return $this; }
      public function count() { $this->counting = TRUE; return $this; }
      public function execute() { return $this->counting ? 0 : []; }
    }; }
    public function loadMultiple($ids) { return []; }
  }
  class Request {
    public bool $xhr = FALSE;
    public $query;
    public function __construct() { $this->query = new class {
      public array $values = [];
      public function get($name) { return $this->values[$name] ?? NULL; }
      public function set($name, $value) { $this->values[$name] = $value; }
    }; }
    public function isXmlHttpRequest() { return $this->xhr; }
  }
  class Drupal {
    public static bool $browserEnabled = TRUE;
    public static $browserResult;
    public static Request $request;
    public static $messenger;
    public static function moduleHandler() { return new class { public function moduleExists($module) { return Drupal::$browserEnabled; } }; }
    public static function request() { return self::$request; }
    public static function config($name) { return new class { public function get($name) { return 1; } }; }
    public static function service($name) { return new class {
      public function getInstanceFromDefinition($name) { return $this; }
      public function page($root) { return Drupal::$browserResult; }
    }; }
  }
  require dirname(__DIR__, 2) . '/src/Controller/DashboardController.php';
  require dirname(__DIR__, 2) . '/src/Form/BundlesBatchActionsForm.php';
  class Dashboard extends \Drupal\flat_deposit\Controller\DashboardController {
    protected function buildReports(?int $selected_report_id = NULL): array { return []; }
  }
  function check($value, $message) { if (!$value) throw new \RuntimeException($message); }
  $manager = new Manager();
  $formatter = new class implements \Drupal\Core\Datetime\DateFormatterInterface {};
  $renderer = new class implements \Drupal\Core\Render\RendererInterface {};
  $dashboard = new Dashboard($manager, $formatter, $renderer, new \Drupal\flat_deposit\Ingest\BundleIngestProcessor());
  Drupal::$request = new Request();
  Drupal::$messenger = new class {
    public array $messages = [];
    public function deleteAll() { $result = $this->messages; $this->messages = []; return $result; }
  };
  Drupal::$browserResult = ['#markup' => 'Dashboard shell'];
  check($dashboard->dashboardPage() === Drupal::$browserResult, 'Full dashboard must return the browser shell');
  Drupal::$request->xhr = TRUE;
  Drupal::$browserResult = new \Symfony\Component\HttpFoundation\JsonResponse();
  check($dashboard->dashboardPage() === Drupal::$browserResult, 'Dashboard POST must pass through the JSON response');
  $form = new \Drupal\flat_deposit\Form\BundlesBatchActionsForm($manager, $formatter);
  $built = $form->buildForm([], new class implements \Drupal\Core\Form\FormStateInterface {});
  check($built['#action'] === '/dashboard', 'Batch action must POST to an actual route, not a placeholder');
  Drupal::$request->query->set('page', '1,0');
  $built = $form->buildForm([], new class implements \Drupal\Core\Form\FormStateInterface {});
  check($built['#action'] === '/dashboard?page=1%2C0', 'Batch submissions must preserve the current pager');
  Drupal::$messenger->messages = ['status' => ['Validation started.'], 'warning' => ['Select at least one bundle.']];
  // AJAX query flag has already been stripped by BrowserController.
  $built = $dashboard->dashboard();
  check($built['messages']['#theme'] === 'status_messages', 'AJAX messages must render synchronously');
  check($built['messages']['#message_list']['warning'] === ['Select at least one bundle.'], 'Submission feedback must survive JSON rendering');
  check(!Drupal::$messenger->messages, 'Rendered feedback must not appear again later');
  Drupal::$request->xhr = FALSE;
  Drupal::$browserEnabled = FALSE;
  Drupal::$messenger->messages = ['status' => ['Native POST feedback']];
  check(is_array($dashboard->dashboardPage()), 'Dashboard must still work without flat_browser');
  check(Drupal::$messenger->messages !== [], 'Native page feedback belongs to the theme message block');
  echo "PASS: real submit route, full-page/JSON responses, AJAX feedback and standalone dashboard\n";
}
