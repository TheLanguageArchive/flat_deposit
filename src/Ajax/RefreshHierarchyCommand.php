<?php

namespace Drupal\flat_deposit\Ajax;

use Drupal\Core\Ajax\CommandInterface;

/**
 * Tells the FLAT Browser sidebar to refresh its hierarchy.
 */
final class RefreshHierarchyCommand implements CommandInterface {

  public function __construct(
    private readonly int|string $nodeId,
    private readonly ?string $expectedLabel = NULL,
    private readonly ?string $redirectUrl = NULL,
    private readonly int|string|null $parentId = NULL,
    private readonly bool $refreshBrowser = FALSE,
    private readonly ?string $openUrl = NULL,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function render(): array {
    \Drupal\flat_deposit\Ingest\MetadataReady::queue($this->nodeId, $this->expectedLabel);
    return [
      'command' => 'flatDepositRefreshHierarchy',
      'nodeId' => $this->nodeId,
      'expectedLabel' => $this->expectedLabel,
      'redirectUrl' => $this->redirectUrl,
      'parentId' => $this->parentId,
      'refreshBrowser' => $this->refreshBrowser,
      'openUrl' => $this->openUrl,
    ];
  }

}
