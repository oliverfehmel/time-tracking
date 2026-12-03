<?php

namespace App\Controller;

use App\Service\AbsenceOverviewBuilder;
use App\Service\LocalDay;
use DateTimeImmutable;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_USER')]
final class AbsenceOverviewController extends AbstractController
{
    public function __construct(
        private readonly AbsenceOverviewBuilder $overviewBuilder,
        private readonly ClockInterface $clock,
    ) {}

    #[Route('/absences/overview', name: '_absences_overview', methods: ['GET'])]
    public function overview(Request $request): Response
    {
        $monthStart = $this->parseMonthParam((string) $request->query->get('month', ''));

        return $this->render(
            'absence/overview_month.html.twig',
            $this->overviewBuilder->build($monthStart),
        );
    }

    private function parseMonthParam(string $param): DateTimeImmutable
    {
        // Months 01-12 only: "2030-13" would throw, "2030-00" would silently mean December of the year before
        if (preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $param)) {
            return new DateTimeImmutable($param . '-01');
        }

        return LocalDay::shift($this->clock->now(), 'first day of this month');
    }
}
