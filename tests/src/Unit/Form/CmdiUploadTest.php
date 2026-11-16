<?php

namespace Drupal\flat_deposit\Form {
  /**
   * Captures CmdiUpload's call to core's file_save_upload().
   */
  function file_save_upload($form_field_name, $validators = [], $destination = FALSE, $delta = NULL) {
    \CmdiUploadTest::$calls[] = func_get_args();
    return \CmdiUploadTest::$result;
  }
}

namespace {

  use Drupal\file\FileInterface;
  use Drupal\file\Plugin\Validation\Constraint\FileExtensionConstraint;
  use Drupal\Core\Validation\Attribute\Constraint;
  use Drupal\flat_deposit\Form\CmdiUpload;
  use PHPUnit\Framework\TestCase;

  /**
   * H4: "Import CMDI" uses Drupal 11 upload validators and a file entity.
   */
  final class CmdiUploadTest extends TestCase {

    public static array $calls = [];
    public static mixed $result = NULL;

    protected function setUp(): void {
      self::$calls = [];
    }

    public function testUploadsUseAnExistingConstraintPluginAndReturnOneEntity(): void {
      $file = $this->createMock(FileInterface::class);
      self::$result = $file;
      self::assertSame($file, CmdiUpload::save('cmdi_file'));
      self::assertSame([['cmdi_file', ['FileExtension' => ['extensions' => 'cmdi']], FALSE, 0]], self::$calls);

      // The validator key must name a constraint plugin (core's, which
      // flat_deposit_validation_constraint_alter() swaps for its own).
      $attribute = (new \ReflectionClass(FileExtensionConstraint::class))->getAttributes(Constraint::class)[0]->newInstance();
      self::assertSame('FileExtension', $attribute->id);
      $property = new \ReflectionProperty(\Drupal\flat_deposit\Plugin\Validation\Constraint\FileExtensionConstraint::class, 'extensions');
      self::assertSame('string', (string) $property->getType());
    }

    public function testRejectedOrMissingUploadsReturnNull(): void {
      foreach ([FALSE, NULL, []] as $result) {
        self::$result = $result;
        self::assertNull(CmdiUpload::save('cmdi_file'));
      }
    }

    public function testFormsNoLongerUseTheRemovedValidatorOrArrayResult(): void {
      $forms = dirname(__DIR__, 4) . '/src/Form/';
      foreach (['BundleEnterCmdiForm', 'BundleEditCmdiForm', 'CollectionAddForm'] as $form) {
        $source = file_get_contents($forms . $form . '.php');
        self::assertStringNotContainsString('file_validate_extensions', $source, $form);
        self::assertStringNotContainsString('$file->uri', $source, $form);
        self::assertStringContainsString("CmdiUpload::save('cmdi_file')", $source, $form);
      }
      // Bundle forms import bundle profiles, not collection profiles.
      foreach (['BundleEnterCmdiForm', 'BundleEditCmdiForm'] as $form) {
        $source = file_get_contents($forms . $form . '.php');
        self::assertStringContainsString("\$type !== 'bundle'", $source, $form);
      }
    }

  }

}
