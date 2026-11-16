<?php
// Run directly with PHP; cover both historical uses of update 10008.
namespace Drupal\Core\Field {
  final class BaseFieldDefinition {
    public array $settings = [];
    public static function create(string $type): self { return new self(); }
    public function setLabel($label): self { return $this; }
    public function setSetting($key, $value): self { $this->settings[$key] = $value; return $this; }
  }
}
namespace {
  function t($text) { return $text; }
  final class Definitions {
    public array $installed = [];
    public array $installs = [];
    public int $policyUpdates = 0;
    public function getFieldStorageDefinition($name, $entity) { return $this->installed[$name] ?? NULL; }
    public function installFieldStorageDefinition($name, $entity, $provider, $definition): void {
      if (isset($this->installed[$name])) throw new \RuntimeException('Duplicate field installation');
      $this->installed[$name] = $definition;
      $this->installs[] = $name;
    }
    public function updateFieldStorageDefinition($definition): void {
      if ($definition !== 'current-policy-definition') throw new \RuntimeException('Wrong policy definition');
      $this->policyUpdates++;
    }
  }
  final class Drupal {
    public static Definitions $definitions;
    public static function entityDefinitionUpdateManager(): Definitions { return self::$definitions; }
    public static function service($name): object {
      return new class {
        public function clearCachedDefinitions(): void {}
        public function clearCachedFieldDefinitions(): void {}
        public function getFieldStorageDefinitions($entity): array { return ['flat_policies' => 'current-policy-definition']; }
      };
    }
  }
  require dirname(__DIR__, 2) . '/flat_deposit.install';
  foreach (['before-either-update', 'validation-update-installed', 'inheritance-update-installed', 'partial-validation-update'] as $state) {
    Drupal::$definitions = new Definitions();
    if ($state === 'validation-update-installed') {
      Drupal::$definitions->installed = ['flat_validated_sip_id' => 'existing', 'flat_validation_fingerprint' => 'existing'];
    }
    if ($state === 'partial-validation-update') Drupal::$definitions->installed['flat_validated_sip_id'] = 'existing';
    if ($state === 'before-either-update') flat_deposit_update_10008();
    $policy_updates_before = Drupal::$definitions->policyUpdates;
    flat_deposit_update_10009();
    $after = Drupal::$definitions->installs;
    flat_deposit_update_10009();
    if ($after !== Drupal::$definitions->installs || count(Drupal::$definitions->installed) !== 2
      || Drupal::$definitions->policyUpdates !== $policy_updates_before + 2) throw new \RuntimeException('Unsafe update path: ' . $state);
  }
  echo "PASS: both update-10008 histories, fresh/partial storage and safe repeated update-10009\n";
}
