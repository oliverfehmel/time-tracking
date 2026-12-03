<?php

namespace App\Service;

use App\Api\Dto\AbsenceTypeInput;
use App\Api\Dto\QuotaInput;
use App\Entity\AbsenceQuota;
use App\Entity\AbsenceType;
use App\Entity\User;
use App\Repository\AbsenceQuotaRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Validator\Exception\ValidationFailedException;

/**
 * Absence types and the individual quotas of users, shared by the REST API and the MCP server (the admin forms apply
 * the same rules through their constraints): unique name and key, quotas of 0 to 366 days, half days only while they
 * are enabled — a stored half value stays valid.
 *
 * The input is the REST API's DTOs, already validated by the caller.
 */
final readonly class AbsenceTypeAdminService
{
    public function __construct(
        private EntityManagerInterface $em,
        private AbsenceQuotaRepository $quotaRepo,
        private QuotaDaysValidator $quotaValidator,
        private UniqueEntityGuard $unique,
    ) {}

    /**
     * Creates (new entity) or updates an absence type.
     *
     * @throws ValidationFailedException for an invalid default quota
     * @throws DomainRuleViolation       "duplicate" for a name or key in use
     */
    public function save(AbsenceType $type, AbsenceTypeInput $input): void
    {
        $this->quotaValidator->validate($input->defaultYearlyQuotaDays, $type->getDefaultYearlyQuotaDays(), 'defaultYearlyQuotaDays');

        $type->setName(trim($input->name));
        $type->setKeyName($input->key);
        $type->setIsActive($input->active);
        $type->setRequiresApproval($input->requiresApproval);
        $type->setRequiresQuota($input->requiresQuota);
        $type->setDefaultYearlyQuotaDays($input->defaultYearlyQuotaDays);
        $type->setAllowOverLimit($input->allowOverLimit);
        $this->unique->assertUnique($type, ['keyName' => 'key']);

        $this->em->persist($type);
        $this->em->flush();
    }

    /**
     * Sets the individual quota of a user for a type and year, overriding the type default.
     *
     * @throws ValidationFailedException for invalid quota days
     */
    public function setQuota(User $user, AbsenceType $type, int $year, QuotaInput $input): AbsenceQuota
    {
        $quota = $this->quotaRepo->findOneFor($user, $type, $year);
        $this->quotaValidator->validate($input->quotaDays, $quota?->getQuotaDays(), 'quotaDays');

        if ($quota === null) {
            $quota = new AbsenceQuota();
            $quota->setUser($user);
            $quota->setType($type);
            $quota->setYear($year);
            $this->em->persist($quota);
        }

        $quota->setQuotaDays($input->quotaDays);
        $quota->setAllowOverLimit($input->allowOverLimit);
        $this->em->flush();

        return $quota;
    }

    /**
     * Removes the individual quota, so the type default applies again.
     *
     * @return bool false if there was none
     */
    public function removeQuota(User $user, AbsenceType $type, int $year): bool
    {
        $quota = $this->quotaRepo->findOneFor($user, $type, $year);
        if (!$quota instanceof AbsenceQuota) {
            return false;
        }

        $this->em->remove($quota);
        $this->em->flush();

        return true;
    }
}
