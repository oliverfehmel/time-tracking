<?php

namespace App\Service;

use App\Api\ApiDates;
use App\Api\Dto\UserInput;
use App\Entity\User;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Exception\ValidationFailedException;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * User administration shared by the admin UI, the REST API and the MCP server: unique e-mail addresses, admins
 * cannot remove their own admin rights or delete themselves, users with recorded data cannot be deleted.
 *
 * The input is the REST API's {@see UserInput}, already validated by the caller.
 */
final readonly class UserAdminService
{
    public function __construct(
        private EntityManagerInterface $em,
        private UserPasswordHasherInterface $hasher,
        private ValidatorInterface $validator,
        private UniqueEntityGuard $unique,
    ) {}

    /**
     * @throws ValidationFailedException without a password
     * @throws DomainRuleViolation       "duplicate" for an e-mail address in use
     */
    public function create(UserInput $input): User
    {
        $missing = $this->validator->startContext($input)->atPath('password')->validate($input->password, new NotBlank(normalizer: 'trim'))->getViolations();
        if (count($missing) > 0) {
            throw new ValidationFailedException($input, $missing);
        }

        $user = new User();
        $this->apply($user, $input);
        $this->unique->assertUnique($user);

        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }

    /**
     * @throws DomainRuleViolation "cannot_demote_self" when $actor would remove their own admin rights, "duplicate"
     *                             for an e-mail address in use
     */
    public function update(User $user, UserInput $input, User $actor): void
    {
        if ($user->getId() === $actor->getId() && !$input->admin) {
            throw new DomainRuleViolation('cannot_demote_self', 'user.cannot_demote_self', status: DomainRuleViolation::CONFLICT, propertyPath: 'admin', domain: 'validators');
        }

        $this->apply($user, $input);
        $this->unique->assertUnique($user);

        $this->em->flush();
    }

    /**
     * @throws DomainRuleViolation "cannot_delete_self", or "still_referenced" while time entries, absences, quotas or
     *                             work locations belong to the user or they decided absence requests of others
     */
    public function delete(User $user, User $actor): void
    {
        if ($user->getId() === $actor->getId()) {
            throw new DomainRuleViolation('cannot_delete_self', 'user.cannot_delete_self', status: DomainRuleViolation::CONFLICT);
        }

        try {
            // Pending password resets, API tokens and connected apps go with the user (ON DELETE CASCADE)
            $this->em->remove($user);
            $this->em->flush();
        } catch (ForeignKeyConstraintViolationException) {
            throw new DomainRuleViolation('still_referenced', 'user.delete_has_data', status: DomainRuleViolation::CONFLICT);
        }
    }

    private function apply(User $user, UserInput $input): void
    {
        $user->setEmail(trim($input->email));
        $user->setName(trim($input->name));
        $user->setDailyWorkMinutes($input->dailyWorkMinutes);
        $user->setRoles($input->admin ? ['ROLE_ADMIN'] : []);
        $user->setTimeZone($input->timeZone);
        $user->setBalanceStartDate($input->balanceStartDate === null ? null : ApiDates::parseDate($input->balanceStartDate));
        $user->setOpeningBalanceMinutes($input->openingBalanceMinutes);

        if ($input->password !== null && $input->password !== '') {
            $user->setPassword($this->hasher->hashPassword($user, $input->password));
        }
    }
}
