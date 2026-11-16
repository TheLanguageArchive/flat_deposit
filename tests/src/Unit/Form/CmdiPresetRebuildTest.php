<?php

namespace Drupal\Tests\flat_deposit\Unit\Form;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Form\FormBuilder as DrupalFormBuilder;
use Drupal\Core\Form\FormState;
use Drupal\Core\Language\LanguageDefault;
use Drupal\Core\StringTranslation\TranslationManager;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 4) . '/Helpers/CMDI/CmdiPreset/class.CmdiPresetLoader.inc';

/** Preset values must remain editable after the generated form is cached. */
final class CmdiPresetRebuildTest extends TestCase {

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

  public function testPresetValuesRemainEditableWhenAddingAnotherInstance(): void {
    $state = new FormState();
    $state->setProcessInput(TRUE);
    $state->setUserInput(['template_container' => ['elements' => ['research' => ['Old value']]]]);
    $state->setValues($state->getUserInput());
    $state->setTriggeringElement([
      '#ajax' => ['callback' => 'flat_cmdi_presets_ajax_load_callback'],
      '#value' => 1,
      '#cmdi_tree' => ['research'],
    ]);
    CmdiPresetRebuildLoader::load($state);

    $elements = $this->buildElements($state);
    CmdiPresetRebuildLoader::applyLoadedPreset($elements, $state);

    // Drupal caches the unprocessed definition before mapping input to #value.
    $cached_elements = $elements;
    $cached_state = $state->getCacheableArray();
    $this->processInput($elements['research'][0], $state, 0);
    $this->processInput($elements['research'][1], $state, 1);
    self::assertSame('Linguistics', $elements['research'][0]['#value']);
    self::assertSame('Anthropology', $elements['research'][1]['#value']);

    // Simulate the next request restoring the cached definition and storage.
    $next = new FormState();
    $next->setFormState($cached_state);
    $next->setUserInput(['template_container' => ['elements' => ['research' => ['Edited discipline', 'Anthropology']]]]);
    $this->processInput($cached_elements['research'][0], $next, 0);
    $this->processInput($cached_elements['research'][1], $next, 1);
    self::assertSame('Edited discipline', $next->getValue(['template_container', 'elements', 'research', 0]));

    $button = $cached_elements['research']['add'];
    $button['#parents'] = ['template_container', 'elements', 'research', 'add'];
    $next->setTriggeringElement($button);
    (new \FormBuilder(NULL))->aggregatePressedButtons($next);
    $rebuilt = $this->buildElements($next);
    CmdiPresetRebuildLoader::applyLoadedPreset($rebuilt, $next);
    $next->setRebuild();
    $next->setValues([]);
    foreach ([0, 1, 2] as $index) {
      $this->processInput($rebuilt['research'][$index], $next, $index);
    }

    self::assertSame('Edited discipline', $rebuilt['research'][0]['#value']);
    self::assertSame('Anthropology', $rebuilt['research'][1]['#value']);
    self::assertSame('', $rebuilt['research'][2]['#value']);
    self::assertNull($next->get(['flat_cmdi_presets', 'loaded']));
  }

  private function buildElements(FormState $state): array {
    $template = simplexml_load_string('<item id="research" name="ResearchField" type="Leaf" multival="true" minOccurrence="1"><title>Research Discipline</title></item>');
    $component = new \FormLeaf(1);
    $component->setFormComponent($template, NULL, $state->get(['pressedButtons', 'template_container', 'elements']));
    return ['research' => $component->getFormComponent()];
  }

  private function processInput(array &$element, FormState &$state, int $index): void {
    $element['#parents'] = ['template_container', 'elements', 'research', $index];
    $builder = (new \ReflectionClass(DrupalFormBuilder::class))->newInstanceWithoutConstructor();
    $method = new \ReflectionMethod($builder, 'handleInputElement');
    $method->invokeArgs($builder, ['cmdi_preset_test', &$element, &$state]);
  }

}

/** Avoids a database while exercising the real preset load and rebuild code. */
final class CmdiPresetRebuildLoader extends \CmdiPresetLoader {

  public static function getLoadedBlock($id) {
    return [
      'state' => ['Linguistics', 'Anthropology'],
      'pressed' => ['base' => 1],
    ];
  }

}
