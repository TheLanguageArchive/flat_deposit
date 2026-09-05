<?php

namespace Drupal\flat_deposit\Ajax;

use Drupal\Core\Ajax\CommandInterface;

/**
 * Opens the FLAT dashboard in the current collection-browser pane.
 */
final class OpenDashboardCommand implements CommandInterface {

  public function __construct(
    private readonly int $parentId,
    private readonly string $dashboardUrl,
    private readonly string $depositQueued = '',
    private readonly string $depositNotice = '',
    private readonly string $depositNoticeLabel = '',
  ) {}

  /**
   * {@inheritdoc}
   */
  public function render(): array {
    return [
      'command' => 'flatDepositOpenDashboard',
      'parentId' => $this->parentId,
      'dashboardUrl' => $this->dashboardUrl,
      'depositQueued' => $this->depositQueued,
      'depositNotice' => $this->depositNotice,
      'depositNoticeLabel' => $this->depositNoticeLabel,
    ];
  }

}
