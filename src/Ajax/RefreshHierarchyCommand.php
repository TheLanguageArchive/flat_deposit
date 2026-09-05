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
  ) {}

  /**
   * {@inheritdoc}
   */
  public function render(): array {
    return [
      'command' => 'flatDepositRefreshHierarchy',
      'nodeId' => $this->nodeId,
      'expectedLabel' => $this->expectedLabel,
      'redirectUrl' => $this->redirectUrl,
    ];
  }

}
