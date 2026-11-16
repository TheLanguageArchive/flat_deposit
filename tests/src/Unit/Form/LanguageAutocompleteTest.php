<?php

namespace Drupal\Tests\flat_deposit\Unit\Form;

use Drupal\flat_deposit\Controller\LanguageAutocompleteController;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

/** Covers the ISO lookup and its wiring on generated language fields. */
final class LanguageAutocompleteTest extends TestCase {

  public function testSuggestionsCarryBothValuesAndUseTheCorrectInputValue(): void {
    $controller = new LanguageAutocompleteController();
    $name = $this->suggest($controller, 'name', 'dUtCh')[0];
    self::assertSame('Dutch', $name['value']);
    self::assertSame('Dutch (nld)', $name['label']);
    self::assertSame('ISO639-3:nld', $name['code']);

    $code = $this->suggest($controller, 'code', 'iso639-3:ASE')[0];
    self::assertSame('ISO639-3:ase', $code['value']);
    self::assertSame('American Sign Language', $code['name']);
    self::assertSame('ISO639-3:eng', $this->suggest($controller, 'code', 'en')[0]['code']);
    self::assertCount(15, $this->suggest($controller, 'name', 'la'));
    self::assertSame([], $this->suggest($controller, 'name', ''));
    self::assertSame([], $this->suggest($controller, 'name', ['Dutch']));
  }

  public function testAllCmdiProfilesWireTheirLanguagePairs(): void {
    $helpers = dirname(__DIR__, 4) . '/Helpers/CMDI/';
    require_once $helpers . 'FormBuilder/class.FormField.inc';
    foreach (glob($helpers . 'FormTemplates/*.xml') as $file) {
      $template = simplexml_load_file($file);
      $rows = $template->xpath('//item[item[@name="Id"]/validation[contains(@pattern,"ISO639-3")] and item[@name="Name"]]');
      self::assertNotEmpty($rows, basename($file));
      foreach ($rows as $row) {
        foreach (['Name' => 'name', 'Id' => 'code'] as $xmlName => $mode) {
          $field = new \FormField($row->xpath('./item[@name="' . $xmlName . '"]')[0]);
          $field->setFormField();
          $element = $field->getFormField();
          self::assertSame('flat_deposit.language_autocomplete', $element['#autocomplete_route_name']);
          self::assertSame(['field' => $mode], $element['#autocomplete_route_parameters']);
          self::assertContains('flat_deposit/language_autocomplete', $element['#attached']['library']);
        }
      }
    }
  }

  public function testGeneratedLookupIncludesActiveCodesAndAlternateNames(): void {
    if (!is_readable(dirname(__DIR__, 4) . '/data/language-lookup.php')) {
      self::markTestSkipped('Build the local language lookup to test its contents.');
    }

    $controller = new LanguageAutocompleteController();
    self::assertSame('Bhutanese Sign Language', $this->suggest($controller, 'code', 'ISO639-3:dyl')[0]['name']);
    self::assertSame('ISO639-3:nld', $this->suggest($controller, 'name', 'Nederlands')[0]['code']);
    self::assertSame('ISO639-3:dse', $this->suggest($controller, 'name', 'NGT')[0]['code']);
    self::assertSame('ISO639-3:ngt', $this->suggest($controller, 'code', 'ISO639-3:ngt')[0]['code']);
    self::assertSame('ISO639-3:zho', $this->suggest($controller, 'name', 'Chinese')[0]['code']);
    self::assertSame([], $this->suggest($controller, 'code', 'ISO639-3:asw'));
  }

  private function suggest(LanguageAutocompleteController $controller, string $field, string|array $query): array {
    $request = new Request(['q' => $query]);
    return json_decode($controller->suggest($request, $field)->getContent(), TRUE, 512, JSON_THROW_ON_ERROR);
  }

}
