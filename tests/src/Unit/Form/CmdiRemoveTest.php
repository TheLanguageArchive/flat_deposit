<?php

namespace Drupal\Tests\flat_deposit\Unit\Form;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Form\FormState;
use Drupal\Core\Language\LanguageDefault;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\Core\Url;
use Drupal\flat_deposit\Cmdi\Creator\CmdiCreator;
use Drupal\flat_deposit\Form\BundleUpdateCmdiForm;
use Drupal\flat_deposit\Form\CmdiFormAjax;
use Drupal\flat_deposit\Form\CollectionUpdateForm;
use Drupal\Core\StringTranslation\TranslationManager;
use PHPUnit\Framework\TestCase;

/** Regression coverage for removing generated metadata fields. */
final class CmdiRemoveTest extends TestCase {

  protected function setUp(): void {
    parent::setUp();
    $container = new ContainerBuilder();
    $container->set('string_translation', new TranslationManager(new LanguageDefault(['id' => 'en'])));
    \Drupal::setContainer($container);
    $helpers = dirname(__DIR__, 4) . '/Helpers/CMDI/FormBuilder/';
    foreach (['FormBuilder', 'FormComponent', 'FormLeaf', 'FormComposite', 'FormField'] as $class) {
      require_once $helpers . 'class.' . $class . '.inc';
    }
  }

  public function testRemoveOptionalFieldAndAddAgain(): void {
    $template = simplexml_load_string('<item id="url" name="Url" type="Leaf" minOccurrence="0"><title>URL</title></item>');
    $existing = simplexml_load_string('<root><Url>https://example.org</Url></root>');
    $state = new FormState();
    $builder = new \FormBuilder(NULL);
    $component = new \FormLeaf(0);
    $component->setFormComponent($template, $existing);
    $buttons = $component->getFormComponent();
    self::assertTrue($buttons['remove']['#access']);
    foreach (['remove' => 0, 'add' => 1] as $action => $count) {
      $button = $buttons[$action];
      $button['#parents'] = ['template_container', 'elements', 'url', $action];
      $state->setTriggeringElement($button);
      $builder->aggregatePressedButtons($state);
      $component = new \FormLeaf(0);
      $component->setFormComponent($template, $existing, $state->get(['pressedButtons', 'template_container', 'elements']));
      self::assertSame($count, $component->getNumberElements());
      $buttons = $component->getFormComponent();
      self::assertSame($count > 0, isset($buttons[0]));
    }
  }

  public function testRemoveNestedRepeatedFieldPreservesSiblingCounts(): void {
    $template = simplexml_load_string('<item id="language" name="Language" type="Leaf" multival="true" minOccurrence="1"><title>Add language</title></item>');
    $existing = simplexml_load_string('<root><Language>English</Language><Language>Dutch</Language></root>');
    $state = new FormState();
    $state->set(['pressedButtons', 'template_container', 'elements', 'people', 1, 'language', 'base'], 2);
    $component = new \FormLeaf(1);
    $component->setFormComponent($template, $existing);
    $button = $component->getFormComponent()['remove'];
    $button['#parents'] = ['template_container', 'elements', 'people', 0, 'language', 'remove'];
    $state->setTriggeringElement($button);
    (new \FormBuilder(NULL))->aggregatePressedButtons($state);
    $root = $state->get(['pressedButtons', 'template_container', 'elements']);
    $component = new \FormLeaf(1);
    $component->setFormComponent($template, $existing, $root['people'][0]);
    self::assertSame(1, $component->getNumberElements());
    self::assertFalse($component->getFormComponent()['remove']['#access']);
    self::assertSame(2, $root['people'][1]['language']['base']);
  }

  public function testRemoveActionDoesNotDependOnTranslatedLabel(): void {
    $state = new FormState();
    $state->setTriggeringElement([
      '#type' => 'button', '#componentid' => 'url', '#flat_cmdi_action' => 'add',
      '#value' => 'Toevoegen URL', '#parents' => ['template_container', 'elements', 'url', 'add'],
    ]);
    (new \FormBuilder(NULL))->aggregatePressedButtons($state);
    self::assertSame(1, $state->get(['pressedButtons', 'template_container', 'elements', 'url', 'base']));
  }

  public function testRemoveOptionalCompositeAndItsChildren(): void {
    $template = simplexml_load_string('<item id="person" name="Person" type="Composite" minOccurrence="0" multival="true"><title>Person</title><container>People</container><item id="name" name="Name" type="Leaf" minOccurrence="1"><title>Name</title></item></item>');
    $existing = simplexml_load_string('<root><Person><Name>Example</Name></Person></root>');
    $component = new \FormComposite(0);
    $component->setFormComponent($template, $existing);
    $button = $component->getFormComponent()['person']['remove'];
    $button['#parents'] = ['template_container', 'elements', 'People', 'person', 'remove'];
    $state = new FormState();
    $state->setTriggeringElement($button);
    (new \FormBuilder(NULL))->aggregatePressedButtons($state);
    $component = new \FormComposite(0);
    $component->setFormComponent($template, $existing, $state->get(['pressedButtons', 'template_container', 'elements']));
    $fields = $component->getFormComponent()['person'];
    self::assertArrayNotHasKey(0, $fields);
    self::assertFalse($fields['remove']['#access']);
    self::assertTrue($fields['add']['#access']);
  }

  public function testDrupalRecognizesRemoveIndependentlyOfAdd(): void {
    $template = simplexml_load_string('<item id="url" name="Url" type="Leaf" minOccurrence="0"><title>URL</title></item>');
    $component = new \FormLeaf(0);
    $component->setFormComponent($template, simplexml_load_string('<root><Url>https://example.org</Url></root>'));
    $fields = $component->getFormComponent();
    $state = new FormState();
    $state->setUserInput(['_triggering_element_name' => $fields['remove']['#name']]);
    $builder = (new \ReflectionClass(\Drupal\Core\Form\FormBuilder::class))->newInstanceWithoutConstructor();
    $detect = new \ReflectionMethod($builder, 'elementTriggeredScriptedSubmission');
    self::assertFalse($detect->invokeArgs($builder, [$fields['add'], &$state]));
    self::assertTrue($detect->invokeArgs($builder, [$fields['remove'], &$state]));
    self::assertSame('click', $fields['remove']['#ajax']['event']);
    self::assertIsCallable($fields['remove']['#ajax']['callback']);
  }

  public function testRemoveCannotRunFinalUpdateValidationOnSubmitRoute(): void {
    foreach ([BundleUpdateCmdiForm::class => 'flat_deposit.update_metadata_submit', CollectionUpdateForm::class => 'flat_deposit.update_collection_submit'] as $class => $routeName) {
      $route = $this->createMock(RouteMatchInterface::class);
      $route->method('getRouteName')->willReturn($routeName);
      \Drupal::getContainer()->set('current_route_match', $route);
      $state = new FormState();
      $state->set('flat_deposit_ingest_succeeded', 'unchanged');
      $state->setTriggeringElement(['#type' => 'button', '#name' => 'remove_url']);
      $form = [];
      (new $class(new CmdiCreator()))->validateForm($form, $state);
      self::assertSame('unchanged', $state->get('flat_deposit_ingest_succeeded'));
    }
  }

  public function testNestedAjaxControlsUseTheEditingRoute(): void {
    $url = Url::fromRoute('flat_deposit.update_metadata', ['node' => 1]);
    $options = ['query' => ['ajax_form' => 1]];
    $form = ['person' => [0 => ['remove' => ['#ajax' => ['callback' => [CmdiFormAjax::class, 'updateTemplate']]]]]];
    CmdiFormAjax::pinUrls($form, $url, $options);
    self::assertSame($url, $form['person'][0]['remove']['#ajax']['url']);
    self::assertSame($options, $form['person'][0]['remove']['#ajax']['options']);
    $state = new FormState();
    $complete = ['template_container' => $form];
    self::assertSame($form, CmdiFormAjax::updateTemplate($complete, $state));
  }
}
