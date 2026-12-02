<?php

namespace App\Validator;

use Attribute;
use Symfony\Component\PasswordHasher\PasswordHasherInterface;
use Symfony\Component\Validator\Constraints\Compound;
use Symfony\Component\Validator\Constraints\Length;

/**
 * The longest password the password hasher accepts. The hasher counts bytes, so a plain Length(max: 4096), which
 * counts characters, lets multi-byte passwords through and hashPassword() then throws.
 * Combine it with the minimum length of the respective form.
 */
#[Attribute(Attribute::TARGET_PROPERTY | Attribute::TARGET_METHOD | Attribute::IS_REPEATABLE)]
final class HashablePassword extends Compound
{
    protected function getConstraints(array $options): array
    {
        return [
            new Length(
                max: PasswordHasherInterface::MAX_PASSWORD_LENGTH,
                countUnit: Length::COUNT_BYTES,
                maxMessage: 'user.password_too_long',
            ),
        ];
    }
}
