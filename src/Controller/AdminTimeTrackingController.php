<?php

namespace App\Controller;

use App\Entity\User;
use App\Repository\SettingsRepository;
use App\Repository\UserRepository;
use App\Service\OvertimeBalanceCalculator;
use App\Service\TimeTrackingCalculator;
use App\Service\UserTimeZone;
use App\Service\UserYearReportBuilder;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_ADMIN')]
#[Route('/admin/time-tracking', name: '_admin_time_')]
final class AdminTimeTrackingController extends AbstractController
{
    public function __construct(
        private readonly UserYearReportBuilder $reportBuilder,
        private readonly UserTimeZone $userTimeZone,
        private readonly ClockInterface $clock,
    ) {}

    #[Route('', name: 'users', methods: ['GET'])]
    public function users(
        UserRepository $userRepository,
        SettingsRepository $settingsRepo,
        OvertimeBalanceCalculator $balanceCalc,
        TimeTrackingCalculator $calc,
    ): Response {
        $users    = $userRepository->findBy([], ['name' => 'ASC', 'email' => 'ASC']);
        $settings = $settingsRepo->getOrCreate();
        $balances = [];

        foreach ($users as $user) {
            // Each balance over the user's own local days, up to their today
            $this->userTimeZone->apply($user);
            $seconds                  = $balanceCalc->currentBalance($user, $settings);
            $balances[$user->getId()] = $seconds === null ? null : ['seconds' => $seconds, 'formatted' => $calc->formatSignedSeconds($seconds)];
        }
        $admin = $this->getUser();
        $this->userTimeZone->apply($admin instanceof User ? $admin : null);

        return $this->render('admin/time_tracking/users.html.twig', [
            'users'             => $users,
            'balances'          => $balances,
            'overtimeCarryOver' => $settings->isOvertimeCarryOver(),
            // In the admin's zone again (and from the clock, not Twig's "now")
            'currentYear'       => (int) $this->clock->now()->format('Y'),
        ]);
    }

    #[Route('/{id<\d+>}/{year<\d{4}>}', name: 'user_year', methods: ['GET'])]
    public function userYear(User $user, int $year, SettingsRepository $settingsRepo): Response
    {
        // The user's days are their local days, and the page shows their local times
        $this->userTimeZone->apply($user);
        $currentYear = (int) $this->clock->now()->format('Y');
        $report      = $this->reportBuilder->report($user, $year, $settingsRepo->getOrCreate());

        return $this->render('admin/time_tracking/user_year.html.twig', [
            'userEntity' => $user,
            'year'       => $year,
            'years'      => range($currentYear - 2, $currentYear + 1),
            'months'     => $report['months'],
            'total'      => $report['total'],
            'timeZone'   => $this->userTimeZone->zoneOf($user),
        ]);
    }

}
