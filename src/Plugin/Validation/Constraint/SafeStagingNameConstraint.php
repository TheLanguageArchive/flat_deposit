<?php

declare(strict_types=1);

namespace Drupal\flat_deposit\Plugin\Validation\Constraint;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Validation\Attribute\Constraint;
use Symfony\Component\Validator\Constraint as SymfonyConstraint;

/**
 * Requires a name that can be used as one staging directory name.
 */
#[Constraint(
  id: 'FlatDepositSafeStagingName',
  label: new TranslatableMarkup('Safe deposit staging name', [], ['context' => 'Validation']),
  type: 'string'
)]
class SafeStagingNameConstraint extends SymfonyConstraint {

  /**
   * The error message.
   *
   * @var string
   */
  public string $message = '%name cannot be used: names may not contain "/", "\", or control characters, and may not be "." or "..".';

}
