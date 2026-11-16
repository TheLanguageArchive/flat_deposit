<?php

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * H3: every DoorKeeper request has connect and total timeouts, and the
 * synchronous status wait is bounded by wall-clock time.
 */
final class DoorkeeperTimeoutTest extends TestCase {

  private string $secret;

  protected function setUp(): void {
    $module = dirname(__DIR__, 4);
    require_once $module . '/Helpers/IngestService/SIP.php';
    require_once $module . '/Helpers/IngestService/Doorkeeper.php';
    $this->secret = tempnam(sys_get_temp_dir(), 'dk');
    file_put_contents($this->secret, "test-secret\n");
    putenv('DOORKEEPER_API_PASSWORD_FILE=' . $this->secret);
    $config = $this->createMock(ImmutableConfig::class);
    // Nothing listens on port 1: requests fail fast without the network.
    $config->method('get')->willReturnCallback(fn ($key) => $key === 'flat_deposit_doorkeeper'
      ? ['url' => 'http://127.0.0.1:1/flat/doorkeeper/', 'port' => 1]
      : ['namespace' => 'lat']);
    $configs = $this->createMock(ConfigFactoryInterface::class);
    $configs->method('get')->willReturn($config);
    $loggers = $this->createMock(LoggerChannelFactoryInterface::class);
    $loggers->method('get')->willReturn($this->createMock(LoggerChannelInterface::class));
    $container = new ContainerBuilder();
    $container->set('config.factory', $configs);
    $container->set('logger.factory', $loggers);
    $container->set('request_stack', new \Symfony\Component\HttpFoundation\RequestStack());
    Drupal::setContainer($container);
  }

  protected function tearDown(): void {
    Drupal::unsetContainer();
    putenv('DOORKEEPER_API_PASSWORD_FILE');
    @unlink($this->secret);
  }

  public function testTimeoutsAreAlwaysBounded(): void {
    self::assertSame([10, 30], \Doorkeeper::requestTimeouts());
    self::assertSame([5, 5], \Doorkeeper::requestTimeouts(5));
    self::assertSame([10, 30], \Doorkeeper::requestTimeouts(3600));
    self::assertSame([1, 1], \Doorkeeper::requestTimeouts(0));
  }

  public function testEveryRequestPathAppliesTimeouts(): void {
    $doorkeeper = new class extends \Doorkeeper {
      public array $applied = [];
      protected function applyTimeouts($ch, ?int $timeout = NULL): void {
        $this->applied[] = $timeout;
        parent::applyTimeouts($ch, $timeout);
      }
    };
    self::assertSame(0, $doorkeeper->getStatusResponse('Bundle_x')['code']);
    $doorkeeper->doGetRequest('Bundle_x', TRUE, 7);
    try {
      $doorkeeper->triggerServlet('Bundle_x', NULL, 'lat');
      self::fail('An unreachable DoorKeeper accepted the SIP.');
    }
    catch (\IngestServiceException) {
    }
    self::assertSame([NULL, 7, NULL], $doorkeeper->applied);
  }

  public function testStatusWaitEndsAtTheDeadlineAndIsReportedAsPending(): void {
    $doorkeeper = new class extends \Doorkeeper {
      public array $budgets = [];
      public function doGetRequest($sipId, $code_only = FALSE, ?int $timeout = NULL) {
        $this->budgets[] = $timeout;
        return 202;
      }
    };
    $started = microtime(TRUE);
    try {
      $doorkeeper->checkStatus('Collection_x', 2);
      self::fail('A running SIP was reported as finished.');
    }
    catch (\IngestPendingException $e) {
      // Still a subclass of the exception existing callers handle.
      self::assertInstanceOf(\IngestServiceException::class, $e);
    }
    self::assertLessThan(4.5, microtime(TRUE) - $started);
    foreach ($doorkeeper->budgets as $budget) {
      self::assertLessThanOrEqual(2, $budget, 'no request may outlast the remaining wait');
    }
  }

}
