<?php

use Drupal\Component\Serialization\Yaml;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\flat_deposit\Entity\FlatBundleInterface;
use Drupal\flat_deposit\Helper\BundleActionHelper;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Validating someone else's bundle is allowed by permission machine name.
 */
final class BundleActionPermissionTest extends TestCase {

  protected function tearDown(): void {
    Drupal::unsetContainer();
  }

  public function testOwnerManagersAndAdministratorsMayValidate(): void {
    self::assertTrue($this->allowed(7, []), 'owner');
    self::assertTrue($this->allowed(1, ['manage all flat deposit content']), 'archive manager');
    self::assertTrue($this->allowed(1, ['admin deposit module']), 'administrator');
  }

  public function testOtherUsersAndPermissionLabelsAreRefused(): void {
    self::assertFalse($this->allowed(1, ['use deposit module']));
    // The former check passed the permission's title to hasPermission().
    self::assertFalse($this->allowed(1, ['Administer FLAT Deposit']));
  }

  public function testMissingBundleIsRefused(): void {
    self::assertFalse($this->allowed(7, ['admin deposit module'], bundle: FALSE));
  }

  public function testModuleChecksOnlyDefinedPermissionMachineNames(): void {
    $module = dirname(__DIR__, 4);
    $defined = [];
    foreach (array_merge(glob($module . '/*.permissions.yml'), glob($module . '/*/*.permissions.yml')) as $file) {
      $defined += Yaml::decode(file_get_contents($file));
    }
    $titles = array_map(fn ($definition) => $definition['title'], $defined);
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($module, FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $file) {
      if (!preg_match('/\.(php|inc|module|install)$/', $file->getFilename()) || str_contains($file->getPathname(), '/tests/')) {
        continue;
      }
      preg_match_all('/hasPermission\(\s*[\'"]([^\'"]+)[\'"]/', file_get_contents($file->getPathname()), $matches);
      foreach ($matches[1] as $permission) {
        self::assertNotContains($permission, $titles, $file->getPathname() . ' checks a permission title');
      }
    }
  }

  /**
   * An undefined permission cannot be granted, so only admin roles pass it.
   *
   * The owner fields once checked 'admin collection', which no module defines.
   */
  public function testModuleChecksOnlyPermissionsThatExist(): void {
    $module = dirname(__DIR__, 4);
    $defined = [];
    foreach (array_merge(glob($module . '/*.permissions.yml'), glob($module . '/*/*.permissions.yml')) as $file) {
      $defined += Yaml::decode(file_get_contents($file));
    }
    // Permissions this module checks that other modules define.
    $external = ['administer users'];
    $known = array_merge(array_keys($defined), $external);

    $checked = [];
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($module, FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $file) {
      $path = $file->getPathname();
      if (str_contains($path, '/tests/')) {
        continue;
      }
      if (preg_match('/\.(php|inc|module|install)$/', $file->getFilename())) {
        preg_match_all('/hasPermission\(\s*[\'"]([^\'"]+)[\'"]/', file_get_contents($path), $matches);
        foreach ($matches[1] as $permission) {
          $checked[] = [$permission, $path];
        }
      }
      elseif (str_ends_with($file->getFilename(), '.routing.yml')) {
        foreach (Yaml::decode(file_get_contents($path)) ?? [] as $route) {
          foreach (preg_split('/[+,]/', (string) ($route['requirements']['_permission'] ?? '')) as $permission) {
            if (trim($permission) !== '') {
              $checked[] = [trim($permission), $path];
            }
          }
        }
      }
    }
    self::assertNotEmpty($checked);
    foreach ($checked as [$permission, $path]) {
      self::assertContains($permission, $known, "$path checks the undefined permission '$permission'");
    }
  }

  private function allowed(int $uid, array $permissions, bool $bundle = TRUE): bool {
    $account = $this->createMock(AccountInterface::class);
    $account->method('id')->willReturn($uid);
    $account->method('hasPermission')->willReturnCallback(fn ($permission) => in_array($permission, $permissions, TRUE));
    $entity = $this->createMock(FlatBundleInterface::class);
    $entity->method('getOwnerId')->willReturn(7);
    $storage = $this->createMock(EntityStorageInterface::class);
    $storage->method('load')->with(3)->willReturn($bundle ? $entity : NULL);
    $manager = $this->createMock(EntityTypeManagerInterface::class);
    $manager->method('getStorage')->with('flat_bundle')->willReturn($storage);
    $container = new ContainerBuilder();
    $container->set('current_user', $account);
    $container->set('entity_type.manager', $manager);
    Drupal::setContainer($container);
    return BundleActionHelper::user_has_permissions(3);
  }

}
