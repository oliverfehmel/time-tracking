<?php

namespace App\Tests\Form;

use App\Entity\User;
use App\Form\UserCreateType;
use App\Form\UserEditType;
use App\Tests\Support\AppTimeZone;
use App\Tests\Support\DatabaseTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;

/**
 * The user administration forms: daily work time in hours (stored as minutes), roles as checkboxes, a password that
 * is required on create and optional on edit.
 */
final class UserTypeTest extends DatabaseTestCase
{
    use AppTimeZone;

    public function testCreateMapsHoursToMinutesAndRoles(): void
    {
        $user = new User();
        $form = $this->form(UserCreateType::class, $user);

        $form->submit($this->valid(['dailyWorkMinutes' => '7.75', 'roles' => ['ROLE_ADMIN'], 'timeZone' => 'Europe/Vienna']));

        self::assertTrue($form->isValid(), (string) $form->getErrors(true));
        self::assertSame(465, $user->getDailyWorkMinutes());
        self::assertSame(['ROLE_ADMIN', 'ROLE_USER'], $user->getRoles());
        self::assertSame('Europe/Vienna', $user->getTimeZone());
        self::assertSame('a-secure-password', $form->get('plainPassword')->getData(), 'not mapped: the controller hashes it');
        self::assertNull($user->getPassword());
    }

    public function testEditShowsMinutesAsHours(): void
    {
        $user = $this->factory->user(dailyWorkMinutes: 450);

        $form = $this->form(UserEditType::class, $user);

        self::assertSame('7.50', $form->createView()['dailyWorkMinutes']->vars['value']);
    }

    public function testEmptyDailyTimeMeansZero(): void
    {
        $user = new User();
        $form = $this->form(UserCreateType::class, $user);

        $form->submit($this->valid(['dailyWorkMinutes' => '']));

        self::assertTrue($form->isValid(), (string) $form->getErrors(true));
        self::assertSame(0, $user->getDailyWorkMinutes());
    }

    /**
     * @return iterable<string, array{array<string,mixed>, string}>
     */
    public static function invalidCreateProvider(): iterable
    {
        yield 'no password'      => [['plainPassword' => ''], 'plainPassword'];
        yield 'short password'   => [['plainPassword' => 'short'], 'plainPassword'];
        yield 'no name'          => [['name' => ''], 'name'];
        yield 'invalid e-mail'   => [['email' => 'not-an-email'], 'email'];
        yield 'no e-mail'        => [['email' => ''], 'email'];
        yield 'unknown role'     => [['roles' => ['ROLE_SUPER_ADMIN']], 'roles'];
        yield 'over 24 hours'    => [['dailyWorkMinutes' => '24.5'], 'dailyWorkMinutes'];
        yield 'unknown zone'     => [['timeZone' => 'Mars/Olympus'], 'timeZone'];
    }

    /**
     * @param array<string,mixed> $override
     */
    #[DataProvider('invalidCreateProvider')]
    public function testCreateRejectsInvalidInput(array $override, string $field): void
    {
        $form = $this->form(UserCreateType::class, new User());

        $form->submit($this->valid($override));

        self::assertFalse($form->isValid());
        self::assertNotCount(0, $form->get($field)->getErrors(), $field);
    }

    public function testEmailMustBeUnused(): void
    {
        $this->factory->user('taken@example.test');
        $form = $this->form(UserCreateType::class, new User());

        $form->submit($this->valid(['email' => 'taken@example.test']));

        self::assertFalse($form->isValid());
        self::assertSame('user.email_taken', $form->get('email')->getErrors()[0]->getMessageTemplate());
    }

    public function testEditKeepsThePasswordOptional(): void
    {
        $user = $this->factory->user();
        $form = $this->form(UserEditType::class, $user);

        $form->submit($this->valid(['email' => $user->getEmail(), 'plainPassword' => '']));

        self::assertTrue($form->isValid(), (string) $form->getErrors(true));
        self::assertNull($form->get('plainPassword')->getData());
    }

    public function testEditStillChecksAGivenPassword(): void
    {
        $user = $this->factory->user();
        $form = $this->form(UserEditType::class, $user);

        $form->submit($this->valid(['email' => $user->getEmail(), 'plainPassword' => 'short']));

        self::assertFalse($form->get('plainPassword')->isValid());
    }

    public function testEditKeepsAStoredLegacyZoneSelectable(): void
    {
        $alias = self::legacyZoneAlias();
        $user  = $this->factory->user();
        $user->setTimeZone($alias);
        $form = $this->form(UserEditType::class, $user);

        self::assertContains($alias, array_map(static fn($c) => $c->value, $form->createView()['timeZone']->vars['choices']));

        $form->submit($this->valid(['email' => $user->getEmail(), 'timeZone' => $alias, 'plainPassword' => '']));
        self::assertTrue($form->isValid(), (string) $form->getErrors(true));
        self::assertSame($alias, $user->getTimeZone());
    }

    /**
     * @param class-string $type
     */
    private function form(string $type, User $user): FormInterface
    {
        return $this->service(FormFactoryInterface::class)->create($type, $user, ['csrf_protection' => false]);
    }

    /**
     * @param array<string,mixed> $override
     * @return array<string,mixed>
     */
    private function valid(array $override = []): array
    {
        return $override + [
            'email'            => 'new.user@example.test',
            'name'             => 'New User',
            'timeZone'         => '',
            'dailyWorkMinutes' => '8',
            'roles'            => ['ROLE_USER'],
            'plainPassword'    => 'a-secure-password',
        ];
    }
}
