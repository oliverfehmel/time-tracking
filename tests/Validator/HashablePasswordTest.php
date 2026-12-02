<?php

namespace App\Tests\Validator;

use App\Validator\HashablePassword;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\PasswordHasher\Hasher\NativePasswordHasher;
use Symfony\Component\Validator\Validation;

final class HashablePasswordTest extends TestCase
{
    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function passwords(): iterable
    {
        yield 'normal'                     => ['correct horse battery staple', true];
        yield '4096 bytes'                 => [str_repeat('x', 4096), true];
        yield '4097 bytes'                 => [str_repeat('x', 4097), false];
        yield '2000 characters, 6000 bytes' => [str_repeat('€', 2000), false];
    }

    #[DataProvider('passwords')]
    public function testAcceptsExactlyWhatTheHasherAccepts(string $password, bool $valid): void
    {
        $violations = Validation::createValidator()->validate($password, new HashablePassword());

        self::assertSame($valid, count($violations) === 0);
        // The hasher must agree: whatever passes can be hashed
        if ($valid) {
            self::assertNotSame('', new NativePasswordHasher(cost: 4)->hash($password));
        }
    }
}
