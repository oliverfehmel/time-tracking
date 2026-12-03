<?php

namespace App\Api;

use Symfony\Component\Validator\Constraints\Callback;
use Symfony\Component\Validator\ConstraintViolationInterface;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\Exception\ValidationFailedException;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Validates an input DTO of the REST API (src/Api/Dto), which the MCP tools fill, too.
 *
 * For a change of an existing record (the DTO filled with its current values, overlaid with the fields that were sent)
 * field rules are only enforced for the fields that were sent: existing data created through the UI or the console
 * (e.g. an absence type key with spaces) must not block changes of other fields. Cross-field rules (Callback
 * constraints, e.g. "end after start") always apply to the merged result.
 */
final readonly class InputValidator
{
    public function __construct(private ValidatorInterface $validator) {}

    /**
     * @param list<string>|null $sent the fields that were sent; null = all (a new record)
     *
     * @throws ValidationFailedException
     */
    public function validate(object $input, ?array $sent = null): void
    {
        $violations = new ConstraintViolationList();
        foreach ($this->validator->validate($input) as $violation) {
            if ($sent === null || $violation->getConstraint() instanceof Callback || in_array(self::rootProperty($violation), $sent, true)) {
                $violations->add($violation);
            }
        }

        if (count($violations) > 0) {
            throw new ValidationFailedException($input, $violations);
        }
    }

    private static function rootProperty(ConstraintViolationInterface $violation): string
    {
        return (string) preg_split('/[.\[]/', $violation->getPropertyPath())[0];
    }
}
