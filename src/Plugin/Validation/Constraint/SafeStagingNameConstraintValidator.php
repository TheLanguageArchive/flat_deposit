<?php

declare(strict_types=1);

namespace Drupal\flat_deposit\Plugin\Validation\Constraint;

use Drupal\flat_deposit\Helper\StagingPath;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;

/**
 * Validates FlatDepositSafeStagingName.
 *
 * Empty values are left to the field's "required" handling.
 */
class SafeStagingNameConstraintValidator extends ConstraintValidator {

  /**
   * {@inheritdoc}
   */
  public function validate(mixed $value, Constraint $constraint): void {
    if (!$constraint instanceof SafeStagingNameConstraint) {
      throw new UnexpectedTypeException($constraint, SafeStagingNameConstraint::class);
    }
    if ($value === NULL || $value === '') {
      return;
    }
    if (!StagingPath::isSafeSegment((string) $value)) {
      $this->context->addViolation($constraint->message, ['%name' => (string) $value]);
    }
  }

}
