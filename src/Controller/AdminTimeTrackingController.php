<?php

namespace App\Controller;

use App\Entity\User;
use App\Repository\SettingsRepository;
use App\Repository\UserRepository;
use App\Service\AdminBalanceOverview;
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
    public function users(UserRepository $userRepository, SettingsRepository $settingsRepo, AdminBalanceOverview $overview): Response
    {
        $users    = $userRepository->findBy([], ['name' => 'ASC', 'email' => 'ASC']);
        $settings = $settingsRepo->getOrCreate();

        return $this->render('admin/time_tracking/users.html.twig', [
            'users'             => $users,
            'balances'          => $overview->currentBalances($users, $settings),
            'overtimeCarryOver' => $settings->isOvertimeCarryOver(),
            // In the admin's zone (and from the clock, not Twig's "now")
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
