<?php

use Drupal\Core\Cache\CacheTagsInvalidatorInterface;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Queue\DelayedRequeueException;
use Drupal\Core\Session\AccountSwitcherInterface;
use Drupal\flat_browser\SolrConnector;
use Drupal\flat_deposit\Plugin\QueueWorker\MetadataReadyQueueWorker;
use Drupal\node\NodeInterface;
use Drupal\user\UserInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;

final class MetadataReadyTest extends TestCase {
  protected function tearDown(): void { Drupal::unsetContainer(); }

  public function testAjaxAndSubmitCallbacksQueueOnlyOneWatchForTheHumanRequester(): void {
    $node = $this->createMock(NodeInterface::class);
    $node->method('getChangedTime')->willReturn(123);
    $storage = $this->createMock(EntityStorageInterface::class);
    $storage->expects(self::once())->method('loadUnchanged')->with(7)->willReturn($node);
    $types = $this->createMock(EntityTypeManagerInterface::class);
    $types->method('getStorage')->with('node')->willReturn($storage);
    $queue = $this->createMock(Drupal\Core\Queue\QueueInterface::class);
    $queue->expects(self::once())->method('createItem')->willReturnCallback(function ($data) {
      self::assertSame(42, $data['uid']);
      self::assertSame(7, $data['nid']);
      self::assertSame(123, $data['changed']);
      self::assertSame('Updated', $data['label']);
      return 1;
    });
    $queues = $this->createMock(Drupal\Core\Queue\QueueFactory::class);
    $queues->method('get')->with('flat_deposit_metadata_ready')->willReturn($queue);
    $requests = new Symfony\Component\HttpFoundation\RequestStack();
    $requests->push(Symfony\Component\HttpFoundation\Request::create('/metadata'));
    $container = new ContainerBuilder();
    $container->set('request_stack', $requests);
    $container->set('entity_type.manager', $types);
    $container->set('queue', $queues);
    $container->set('current_user', new Drupal\Core\Session\UserSession(['uid' => 42]));
    $container->set('flat_browser.push', new class { public function enabled(): bool { return TRUE; } });
    Drupal::setContainer($container);
    Drupal\flat_deposit\Ingest\MetadataReady::queue(7, 'Updated');
    Drupal\flat_deposit\Ingest\MetadataReady::queue(7, 'Updated');
  }

  public function testItWaitsForTheExactIndexedTitleAndNotifiesOnlyTheRequester(): void {
    $owner = $this->createMock(UserInterface::class);
    $owner->method('isActive')->willReturn(TRUE);
    $node = $this->createMock(NodeInterface::class);
    $node->method('access')->with('view', $owner)->willReturn(TRUE);
    $users = $this->createMock(EntityStorageInterface::class);
    $users->method('load')->with(42)->willReturn($owner);
    $nodes = $this->createMock(EntityStorageInterface::class);
    $nodes->method('load')->with(7)->willReturn($node);
    $types = $this->createMock(EntityTypeManagerInterface::class);
    $types->method('getStorage')->willReturnCallback(fn($type) => $type === 'user' ? $users : $nodes);
    $switcher = $this->createMock(AccountSwitcherInterface::class);
    $switcher->expects(self::exactly(3))->method('switchTo')->with($owner);
    $switcher->expects(self::exactly(3))->method('switchBack');
    $connector = $this->createMock(SolrConnector::class);
    $connector->method('getConnectionInfo')->willReturn(['mapping' => ['title' => 'ss_title', 'changed' => 'ds_changed']]);
    $connector->method('getNodesByNids')->with([7], ['ss_title', 'ds_changed'])->willReturnOnConsecutiveCalls(
      ['response' => ['docs' => [['ss_title' => 'Old title', 'ds_changed' => '2026-10-28T10:00:00Z']]]],
      ['response' => ['docs' => [['ss_title' => 'Updated title', 'ds_changed' => '2026-10-27T10:00:00Z']]]],
      ['response' => ['docs' => [['ss_title' => 'Updated title', 'ds_changed' => '2026-10-28T10:00:00Z']]]],
    );
    $push = new class {
      public array $events = [];
      public function publish(...$args): void { $this->events[] = $args; }
    };
    $container = new ContainerBuilder();
    $container->set('entity_type.manager', $types);
    $container->set('account_switcher', $switcher);
    $container->set('flat_browser.solr_connector', $connector);
    $container->set('flat_browser.push', $push);
    $tags = $this->createMock(CacheTagsInvalidatorInterface::class);
    $tags->expects(self::once())->method('invalidateTags')->with(['node_list', 'flat_browser_hierarchy']);
    $container->set('cache_tags.invalidator', $tags);
    Drupal::setContainer($container);
    $worker = new MetadataReadyQueueWorker([], 'flat_deposit_metadata_ready', []);
    $item = ['nid' => 7, 'uid' => 42, 'label' => 'Updated title', 'changed' => strtotime('2026-10-28T10:00:00Z'), 'id' => 'job', 'expires' => time() + 60];
    try { $worker->processItem($item); self::fail('An old indexed title must stay pending.'); }
    catch (DelayedRequeueException $e) { self::assertSame(10, $e->getDelay()); }
    self::assertSame([], $push->events);
    try { $worker->processItem($item); self::fail('An old indexed timestamp must stay pending.'); }
    catch (DelayedRequeueException $e) { self::assertSame(10, $e->getDelay()); }
    self::assertSame([], $push->events);
    $worker->processItem($item);
    self::assertCount(1, $push->events);
    self::assertSame(42, $push->events[0][0]);
    self::assertSame('metadata.ready', $push->events[0][1]);
  }
}
