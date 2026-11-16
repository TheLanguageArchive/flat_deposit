<?php

use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\file\FileInterface;
use Drupal\flat_deposit\Helper\ServerFileMime;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Mime\MimeTypeGuesserInterface;

/**
 * Files created through JSON:API get a server-derived MIME type only.
 */
final class ServerFileMimeTest extends TestCase {

  protected function setUp(): void {
    require_once dirname(__DIR__, 4) . '/flat_deposit.module';
  }

  protected function tearDown(): void {
    Drupal::unsetContainer();
  }

  public function testGuessUsesFileNameThenUri(): void {
    $guesser = $this->guesser();
    self::assertSame('audio/x-wav', ServerFileMime::guess($this->file('session.wav', 'fedora://lat_1/OBJ'), $guesser));
    self::assertSame('application/pdf', ServerFileMime::guess($this->file('OBJ', 'public://notes.pdf'), $guesser));
    self::assertSame(ServerFileMime::UNKNOWN, ServerFileMime::guess($this->file('OBJ', 'fedora://lat_1/OBJ'), $guesser));
  }

  public function testJsonApiFilesIgnoreClientMimeStatusAndBody(): void {
    // A body asking for a different MIME type; the hook must not read it.
    $request = Request::create('/jsonapi/file/file', 'POST', [], [], [], [], '{"data":{"attributes":{"filemime":"text/html"}}}');
    $file = $this->file('page.pdf', 'fedora://lat_1/OBJ');
    $file->expects(self::once())->method('setMimeType')->with('application/pdf');
    $file->expects(self::never())->method('set');
    $file->expects(self::never())->method('setPermanent');
    $this->container('jsonapi.file--file.collection.post', $request);
    flat_deposit_entity_presave($file);
  }

  public function testOtherRoutesAndExistingFilesAreUntouched(): void {
    $this->container('rest.entity.file.POST', Request::create('/entity/file'));
    $file = $this->file('page.pdf', 'fedora://lat_1/OBJ');
    $file->expects(self::never())->method('setMimeType');
    flat_deposit_entity_presave($file);

    $this->container('jsonapi.file--file.individual.patch', Request::create('/jsonapi/file/file/x'));
    $existing = $this->file('page.pdf', 'fedora://lat_1/OBJ', isNew: FALSE);
    $existing->expects(self::never())->method('setMimeType');
    flat_deposit_entity_presave($existing);
  }

  public function testModuleNeverLogsRequestBodies(): void {
    $source = file_get_contents(dirname(__DIR__, 4) . '/flat_deposit.module');
    self::assertStringNotContainsString('getContent()', $source);
  }

  private function container(string $route, Request $request): void {
    $route_match = $this->createMock(RouteMatchInterface::class);
    $route_match->method('getRouteName')->willReturn($route);
    $stack = new RequestStack();
    $stack->push($request);
    $container = new ContainerBuilder();
    $container->set('current_route_match', $route_match);
    $container->set('request_stack', $stack);
    $container->set('file.mime_type.guesser', $this->guesser());
    Drupal::setContainer($container);
  }

  private function guesser(): MimeTypeGuesserInterface {
    $guesser = $this->createMock(MimeTypeGuesserInterface::class);
    $guesser->method('guessMimeType')->willReturnCallback(fn ($path) => match (strtolower(pathinfo($path, PATHINFO_EXTENSION))) {
      'wav' => 'audio/x-wav',
      'pdf' => 'application/pdf',
      default => 'application/octet-stream',
    });
    return $guesser;
  }

  private function file(string $name, string $uri, bool $isNew = TRUE): FileInterface {
    $file = $this->createMock(FileInterface::class);
    $file->method('getEntityTypeId')->willReturn('file');
    $file->method('isNew')->willReturn($isNew);
    $file->method('getFilename')->willReturn($name);
    $file->method('getFileUri')->willReturn($uri);
    return $file;
  }

}
