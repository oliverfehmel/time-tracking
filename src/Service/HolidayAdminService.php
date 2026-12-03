<?php

namespace App\Service;

use App\Api\ApiDates;
use App\Api\Dto\HolidayInput;
use App\Entity\Holiday;
use App\Repository\SettingsRepository;
use App\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Holidays and the users they are assigned to, shared by the REST API and the MCP server (the admin form applies the
 * same rules): one holiday per name and date, half days can only be switched on while the feature is enabled — an
 * existing half-day holiday keeps its flag.
 *
 * The input is the REST API's {@see HolidayInput}, already validated by the caller.
 */
final readonly class HolidayAdminService
{
    public function __construct(
        private EntityManagerInterface $em,
        private UserRepository $userRepo,
        private SettingsRepository $settingsRepo,
        private UniqueEntityGuard $unique,
    ) {}

    /**
     * Creates (new entity) or updates a holiday; the user ids replace the assignment.
     *
     * @throws DomainRuleViolation "half_days_disabled", "unknown_user", "duplicate"
     */
    public function save(Holiday $holiday, HolidayInput $input): void
    {
        if ($input->halfDay && !$holiday->isHalfDay() && !$this->settingsRepo->getOrCreate()->isHalfDaysEnabled()) {
            throw new DomainRuleViolation('half_days_disabled', 'absence.request.half_days_disabled', propertyPath: 'halfDay');
        }

        $userIds = array_values(array_unique($input->userIds));
        $users   = $userIds === [] ? [] : $this->userRepo->findBy(['id' => $userIds]);
        if (count($users) !== count($userIds)) {
            throw new DomainRuleViolation('unknown_user', 'api.problem.unknown_user', propertyPath: 'userIds');
        }

        $holiday->setName(trim($input->name));
        $holiday->setDate(ApiDates::parseDate($input->date));
        $holiday->setHalfDay($input->halfDay);

        foreach ($holiday->getUsers()->toArray() as $user) {
            if (!in_array($user, $users, true)) {
                $holiday->removeUser($user);
            }
        }
        foreach ($users as $user) {
            $holiday->addUser($user);
        }
        $this->unique->assertUnique($holiday);

        $this->em->persist($holiday);
        $this->em->flush();
    }

    public function delete(Holiday $holiday): void
    {
        $this->em->remove($holiday);
        $this->em->flush();
    }
}
