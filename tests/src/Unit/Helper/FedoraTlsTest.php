<?php

use Drupal\Core\Site\Settings;
use Drupal\flat_deposit\Helper\FlatUtils;
use PHPUnit\Framework\TestCase;

/**
 * Requests carrying a user JWT to Fedora always verify TLS.
 */
final class FedoraTlsTest extends TestCase {

  protected function tearDown(): void {
    new Settings(['hash_salt' => 'module-review-test']);
  }

  public function testPeerAndHostAreVerifiedWithTheSystemTrustStore(): void {
    new Settings(['hash_salt' => 'module-review-test']);
    self::assertSame([CURLOPT_SSL_VERIFYPEER => TRUE, CURLOPT_SSL_VERIFYHOST => 2], FlatUtils::fedoraTlsOptions());
  }

  public function testDevelopmentCaBundleIsAddedNotVerificationRemoved(): void {
    new Settings(['hash_salt' => 'module-review-test', 'flat_deposit_fedora_ca_bundle' => '/usr/local/share/ca-certificates/rootCA.pem']);
    self::assertSame([
      CURLOPT_SSL_VERIFYPEER => TRUE,
      CURLOPT_SSL_VERIFYHOST => 2,
      CURLOPT_CAINFO => '/usr/local/share/ca-certificates/rootCA.pem',
    ], FlatUtils::fedoraTlsOptions());
  }

  public function testModuleNeverDisablesTlsVerification(): void {
    $module = dirname(__DIR__, 4);
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($module, FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $file) {
      if (!preg_match('/\.(php|inc|module|install)$/', $file->getFilename()) || str_contains($file->getPathname(), '/tests/')) {
        continue;
      }
      $source = file_get_contents($file->getPathname());
      self::assertDoesNotMatchRegularExpression('/CURLOPT_SSL_VERIFY(PEER|HOST)\s*(=>|,)\s*(false|0)\b/i', $source, $file->getPathname());
      self::assertDoesNotMatchRegularExpression('/[\'"]verify(_peer|_peer_name)?[\'"]\s*=>\s*false\b/i', $source, $file->getPathname());
    }
  }

}
