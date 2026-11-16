<?php

namespace Drupal\Tests\flat_deposit\Unit\Form;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Language\LanguageDefault;
use Drupal\Core\Routing\UrlGeneratorInterface;
use Drupal\Core\StringTranslation\TranslationManager;
use Drupal\flat_deposit\Cmdi\ParentCmdiDefaults;
use Drupal\node\NodeInterface;
use PHPUnit\Framework\TestCase;

/** Tests inheritance through the actual MPI form templates. */
final class ParentCmdiDefaultsTest extends TestCase {

  protected function setUp(): void {
    parent::setUp();
    $module_root = dirname(__DIR__, 4);
    $module_handler = $this->createStub(ModuleHandlerInterface::class);
    $module_handler->method('loadInclude')->willReturnCallback(static function ($module, $type, $name) use ($module_root) {
      $file = $module_root . '/' . $name . '.' . $type;
      if ($module !== 'flat_deposit' || !is_file($file)) {
        return FALSE;
      }
      require_once $file;
      return $file;
    });
    $url_generator = $this->createStub(UrlGeneratorInterface::class);
    $url_generator->method('generateFromRoute')->willReturn('/cmdi/preset');
    $container = new ContainerBuilder();
    $container->set('module_handler', $module_handler);
    $container->set('url_generator', $url_generator);
    $container->set('string_translation', new TranslationManager(new LanguageDefault(['id' => 'en'])));
    \Drupal::setContainer($container);

    $module_handler->loadInclude('flat_deposit', 'inc', 'Helpers/CMDI/FormBuilder/class.FormBuilder');
    $module_handler->loadInclude('flat_deposit', 'inc', 'Helpers/CMDI/CmdiPreset/class.CmdiPresetData');
    // There are no user presets in this fixture.
    (new \ReflectionProperty(\CmdiPresetData::class, 'data'))->setValue(NULL, []);
  }

  protected function tearDown(): void {
    \CmdiPresetData::clear();
    \Drupal::unsetContainer();
    parent::tearDown();
  }

  public function testBothMpiProfilesInheritOnlyMarkedParentFields(): void {
    $cmdi = simplexml_load_string(<<<'XML'
<cmd:CMD xmlns:cmd="http://www.clarin.eu/cmd/1" xmlns:p="http://www.clarin.eu/cmd/1/profiles/clarin.eu:cr1:p_1475136016239">
  <cmd:Header><cmd:MdProfile>clarin.eu:cr1:p_1475136016239</cmd:MdProfile></cmd:Header>
  <cmd:Components><p:MPI_Collection>
    <p:Title>Parent title</p:Title>
    <p:ResearchField>Cognitive Science</p:ResearchField>
    <p:ResearchField>Anthropology</p:ResearchField>
    <p:Description><p:Description>Parent description</p:Description></p:Description>
    <p:Contributor><p:Name>A &amp; B</p:Name><p:Role>author</p:Role><p:Role>editor</p:Role></p:Contributor>
    <p:Contributor><p:Name>C</p:Name><p:Role>researcher</p:Role></p:Contributor>
    <p:Project>
      <p:ProjectName>Project X</p:ProjectName>
      <p:Funder><p:fundingAgency>Parent funder</p:fundingAgency></p:Funder>
    </p:Project>
  </p:MPI_Collection></cmd:Components>
</cmd:CMD>
XML);

    foreach (['MPI_Collection', 'MPI_Bundle'] as $profile) {
      $bundle = NULL;
      if ($profile === 'MPI_Bundle') {
        $bundle = $this->createStub(\Drupal\flat_deposit\Entity\FlatBundleInterface::class);
        $bundle->method('hasField')->with('title')->willReturn(TRUE);
        $title = $this->createStub(\Drupal\Core\Field\FieldItemListInterface::class);
        $title->method('__get')->with('value')->willReturn('Bundle title');
        $bundle->method('get')->with('title')->willReturn($title);
      }
      $builder = new \FormBuilder($bundle);
      self::assertTrue($builder->setForm($profile, $cmdi));
      $elements = $builder->getForm();
      self::assertSame($bundle ? 'Bundle title' : NULL, $elements['title_field'][0]['#default_value'] ?? NULL);
      self::assertSame('Cognitive Science', $elements['field_03'][0]['#default_value']);
      self::assertSame('Anthropology', $elements['field_03'][1]['#default_value']);
      self::assertArrayNotHasKey('#default_value', $elements['Descriptions']['fieldset_01'][0]['field_05'][0]);
      $contributors = $elements['Contributors']['fieldset_02'];
      self::assertSame('A & B', $contributors[0]['field_06'][0]['#default_value']);
      self::assertSame('editor', $contributors[0]['field_07'][1]['#default_value']);
      self::assertSame('C', $contributors[1]['field_06'][0]['#default_value']);
      $project = $elements['Projects']['fieldset_04'][0];
      self::assertSame('Project X', $project['field_13'][0]['#default_value']);
      self::assertArrayNotHasKey(0, $project['Funders']['fieldset_05']);
    }

    $template = simplexml_load_file(\FormBuilder::FORM_TEMPLATES_PATH . 'lat-corpus.xml');
    self::assertNull(ParentCmdiDefaults::project($cmdi, $template));
    $template = simplexml_load_file(\FormBuilder::FORM_TEMPLATES_PATH . 'MPI_Collection.xml');
    $other = simplexml_load_string('<CMD><Header><MdProfile>clarin.eu:cr1:p_1407745712064</MdProfile></Header><Components><lat-corpus/></Components></CMD>');
    self::assertNull(ParentCmdiDefaults::project($other, $template));
  }

  public function testUnsupportedOrUnreadableParentIsNotFetched(): void {
    $parent = $this->createMock(NodeInterface::class);
    $parent->expects(self::once())->method('access')->with('view')->willReturn(FALSE);
    $parent->expects(self::never())->method('id');
    self::assertNull(ParentCmdiDefaults::load($parent, 'lat-corpus'));
    self::assertNull(ParentCmdiDefaults::load($parent, 'MPI_Collection'));
    self::assertNull(ParentCmdiDefaults::load(NULL, 'MPI_Bundle'));
  }

}
