<?php
/** Exercise collection creation AJAX responses without a Drupal installation. */
namespace Drupal\Core\Form { interface FormStateInterface {} class FormBase {} }
namespace Drupal\Core { class Url { public static function fromRoute($route, $params) { return new class($route, $params) { public function __construct(private $route, private $params) {} public function toString() { return $this->route . '/' . $this->params['node']; } }; } } }
namespace Drupal\Core\Ajax {
  class AjaxResponse { public array $commands = []; public function addCommand($command) { $this->commands[] = $command; } }
  class RedirectCommand { public function __construct(public string $url) {} }
}
namespace Drupal\flat_deposit\Ajax { class RefreshHierarchyCommand { public function __construct(public $id) {} } }
namespace Symfony\Component\HttpFoundation { class Request {} }
namespace {
  class CmdiValueSyncer { public static function sync(&$form, $state) {} }
  class Drupal {
    public static function moduleHandler() { return new class { public function loadInclude(...$args) {} }; }
    public static function routeMatch() { return new class { public function getParameter($name) { return new class { public function id() { return 42; } }; } }; }
  }
  class State implements \Drupal\Core\Form\FormStateInterface {
    public function __construct(public $fid, public $errors = FALSE) {}
    public function getTriggeringElement() { return ['#name' => 'submit']; }
    public function hasAnyErrors() { return $this->errors; }
    public function get($key) { return $key === 'flat_deposit_collection_created_fid' ? $this->fid : NULL; }
  }
  require dirname(__DIR__, 2) . '/src/Form/CollectionAddForm.php';
  $handler = (new ReflectionClass(\Drupal\flat_deposit\Form\CollectionAddForm::class))->newInstanceWithoutConstructor();
  $form = [];
  $request = new \Symfony\Component\HttpFoundation\Request();
  $result = $handler->submitAjaxHandler($form, new State('lat:123'), $request);
  if (count($result->commands) !== 1 || !($result->commands[0] instanceof \Drupal\Core\Ajax\RedirectCommand) || $result->commands[0]->url !== 'flat_browser.repository/lat:123') throw new RuntimeException('Completed creation did not redirect to the new collection.');
  $result = $handler->submitAjaxHandler($form, new State(''), $request);
  if (!($result->commands[0] instanceof \Drupal\flat_deposit\Ajax\RefreshHierarchyCommand) || $result->commands[0]->id !== 42) throw new RuntimeException('Pending creation should retain parent refresh.');
  if ($handler->submitAjaxHandler($form, new State('lat:123', TRUE), $request) !== []) throw new RuntimeException('Invalid form must not redirect.');
  echo "Collection creation redirect checks passed.\n";
}
