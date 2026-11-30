<?php

declare(strict_types=1);

namespace Drupal\trash\Plugin\Validation\Constraint;

use Drupal\trash\AutoPurgePeriod;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;

/**
 * Validates that a given string can be used as an auto-purge period.
 *
 * @see \Drupal\trash\AutoPurgePeriod::fromString()
 */
class ValidAutoPurgePeriodConstraintValidator extends ConstraintValidator {

  /**
   * {@inheritdoc}
   */
  public function validate(mixed $value, Constraint $constraint): void {
    // The PrimitiveType constraint of the 'string' schema type reports arrays
    // and other values that can't be cast to a string.
    if (empty($value) || (!is_scalar($value) && !$value instanceof \Stringable)) {
      return;
    }

    assert($constraint instanceof ValidAutoPurgePeriodConstraint);
    if (AutoPurgePeriod::fromString((string) $value) === NULL) {
      $this->context->addViolation($constraint->message, ['@value' => $value]);
    }
  }

}
