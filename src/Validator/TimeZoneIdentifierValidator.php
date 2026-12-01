<?php

namespace App\Validator;

use App\Service\UserTimeZone;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;

final class TimeZoneIdentifierValidator extends ConstraintValidator
{
    public function validate(mixed $value, Constraint $constraint): void
    {
        if (!$constraint instanceof TimeZoneIdentifier) {
            throw new UnexpectedTypeException($constraint, TimeZoneIdentifier::class);
        }

        if ($value === null || $value === '') {
            return;
        }

        if (!is_string($value) || !UserTimeZone::isIdentifier($value)) {
            $this->context->buildViolation($constraint->message)->addViolation();
        }
    }
}
