<?php
use PHPUnit\Framework\TestCase;
final class DepositTitleSecurityTest extends TestCase {
 public function testBundleTitlesEscapeActiveHtml(): void {
  require_once dirname(__DIR__, 2) . '/flat_deposit.module';
  foreach (['new', 'update'] as $bundleType) {
  $bundle = $this->createMock(\Drupal\flat_deposit\Entity\FlatBundleInterface::class);
  $bundle->method('getTitle')->willReturn('<img src=x onerror=alert(1)>');
  $empty = $this->createMock(\Drupal\Core\Field\FieldItemListInterface::class);
  $empty->method('__get')->with('value')->willReturn('');
  $type = $this->createMock(\Drupal\Core\Field\FieldItemListInterface::class);
  $type->method('__get')->with('value')->willReturn($bundleType);
  $bundle->method('get')->willReturnMap([['flat_parent_title',$empty],['flat_type',$type]]);
  $route = $this->createMock(\Drupal\Core\Routing\RouteMatchInterface::class);
  $route->method('getRouteName')->willReturn('entity.flat_bundle.edit_form');
  $route->method('getParameter')->with('flat_bundle')->willReturn($bundle);
  $container = new \Symfony\Component\DependencyInjection\ContainerBuilder();
  $container->set('string_translation', new \Drupal\Core\StringTranslation\TranslationManager(new \Drupal\Core\Language\LanguageDefault(["id" => "en"])));
  $container->set('current_route_match',$route); \Drupal::setContainer($container);
  $variables=['plugin_id'=>'page_title_block','content'=>[]];
  flat_deposit_preprocess_block($variables);
  self::assertInstanceOf(\Drupal\Component\Render\MarkupInterface::class,$variables['content']['#title']);
  self::assertStringNotContainsString('<img',(string)$variables['content']['#title']);
  self::assertStringContainsString('&lt;img src=x onerror=alert(1)&gt;',(string)$variables['content']['#title']);
  }
  \Drupal::unsetContainer();
 }
}
