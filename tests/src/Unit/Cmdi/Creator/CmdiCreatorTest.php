<?php

declare(strict_types=1);

namespace Drupal\Tests\flat_deposit\Unit\Cmdi\Creator;

use DOMDocument;
use DOMElement;
use DOMXPath;
use Drupal\flat_deposit\Cmdi\Creator\CmdiComponent;
use Drupal\flat_deposit\Cmdi\Creator\CmdiCreator;
use Drupal\flat_deposit\Cmdi\Creator\CmdiCreatorException;
use Drupal\Tests\UnitTestCase;

/**
 * Tests schema-driven CMDI component generation.
 *
 * @group flat_deposit
 */
class CmdiCreatorTest extends UnitTestCase {

  /**
   * Ensures every bundled profile emits its required direct components.
   */
  public function testRequiredComponentsForAllProfiles(): void {
    $creator = new CmdiCreator();
    $profileFiles = glob(CmdiCreator::FORM_TEMPLATES_PATH . '*.xml');
    $this->assertNotFalse($profileFiles);
    $this->assertNotEmpty($profileFiles);

    foreach ($profileFiles as $profileFile) {
      $profile = pathinfo($profileFile, PATHINFO_FILENAME);
      $template = simplexml_load_file($profileFile);
      $this->assertNotFalse($template, "Unable to load $profile form template.");

      $components = $creator->buildComponents($profile);
      $actualNames = [];
      foreach ($components->children() as $component) {
        $actualNames[] = $component->getName();
      }

      [$orderedNames, $requiredNames] = $this->schemaComponents($profile);
      foreach ($template->items->item as $item) {
        if ((string) $item['emitEmpty'] === 'true') {
          $requiredNames[] = (string) $item['name'];
        }
      }
      $requiredNames = array_values(array_unique($requiredNames));

      $this->assertSame(
        [],
        array_values(array_diff($requiredNames, $actualNames)),
        "$profile omitted a required or emitEmpty component.",
      );
      $this->assertSame(
        count($actualNames),
        count(array_unique($actualNames)),
        "$profile emitted duplicate components.",
      );

      $positions = array_map(
        static fn(string $name): int|false => array_search($name, $orderedNames, TRUE),
        $actualNames,
      );
      $sortedPositions = $positions;
      sort($sortedPositions);
      $this->assertSame($sortedPositions, $positions, "$profile components are out of schema order.");
    }
  }

  /**
   * Ensures optional containers can explicitly request empty serialization.
   */
  public function testEmitEmptyComponent(): void {
    $components = (new CmdiCreator())->buildComponents('lat-session');
    $names = [];
    foreach ($components->children() as $component) {
      $names[] = $component->getName();
    }

    $this->assertContains('Actors', $names);
    $this->assertContains('Resources', $names);
    $this->assertLessThan(
      array_search('Resources', $names, TRUE),
      array_search('Actors', $names, TRUE),
    );
  }

  /**
   * Ensures invalid template component types fail explicitly.
   */
  public function testUnsupportedComponentType(): void {
    $this->expectException(CmdiCreatorException::class);
    CmdiComponent::create('Unsupported');
  }

  /**
   * Reads the direct component sequence from a profile XSD.
   *
   * @return array{0: string[], 1: string[]}
   *   Ordered component names and required component names.
   */
  private function schemaComponents(string $profile): array {
    $schema = new DOMDocument();
    $this->assertTrue($schema->load(CmdiCreator::FORM_TEMPLATES_PATH . "$profile.xsd"));

    $xpath = new DOMXPath($schema);
    $xpath->registerNamespace('xs', 'http://www.w3.org/2001/XMLSchema');
    $nodes = $xpath->query(
      '//xs:element[@name="Components"]/xs:complexType/xs:sequence/' .
      'xs:element[@name="' . $profile . '"]/xs:complexType/xs:sequence/xs:element',
    );
    $this->assertNotFalse($nodes);

    $ordered = [];
    $required = [];
    foreach ($nodes as $node) {
      if (!$node instanceof DOMElement) {
        continue;
      }
      $name = $node->getAttribute('name');
      $ordered[] = $name;
      $minOccurs = $node->hasAttribute('minOccurs') ? (int) $node->getAttribute('minOccurs') : 1;
      if ($minOccurs > 0) {
        $required[] = $name;
      }
    }

    return [$ordered, $required];
  }

}
