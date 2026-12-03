<?php

namespace App\Api\View;

use App\Api\ApiDates;
use OpenApi\Attributes as OA;

#[OA\Schema(description: 'Worked time (Ist), target time (Soll) and balance of one user and year. Soll is capped to today, so future days do not create a deficit, and starts on the user\'s balance start date (no Soll before it; time worked before it still counts as Ist).')]
final readonly class TimeReportView
{
    /**
     * @param list<TimeReportMonthView> $months
     */
    public function __construct(
        public int $userId,
        public int $year,
        #[OA\Property(description: 'Net worked seconds of the year (after break deductions)')]
        public int $istSeconds,
        public int $sollSeconds,
        #[OA\Property(description: 'istSeconds - sollSeconds of this year alone')]
        public int $deltaSeconds,
        #[OA\Property(description: 'The overtime balance is carried over from year to year (setting); otherwise every year starts at 0')]
        public bool $carryOver,
        #[OA\Property(description: 'Day the running balance of this year starts: 1 January, or the user\'s balance start inside the year (see balanceStartIsUserStart); null if it only starts after this year', format: 'date', example: '2026-01-01')]
        public ?string $balanceStartDate,
        #[OA\Property(description: 'Balance at the start of balanceStartDate: 0 without carry-over, otherwise the balance carried over from the previous years or the user\'s opening balance; null if the balance only starts after this year')]
        public ?int $openingBalanceSeconds,
        #[OA\Property(description: 'true: balanceStartDate is the user\'s own balance start — their balance start date; with carry-over else their first time entry, at the latest today — and openingBalanceSeconds their opening balance (0 without carry-over); false: 1 January with 0 or with the balance carried over from the previous years')]
        public bool $balanceStartIsUserStart,
        #[OA\Property(description: 'Running balance at the end of the year (up to today): openingBalanceSeconds + Ist - Soll from balanceStartDate; equals deltaSeconds when it starts on 1 January without carry-over; null if the balance only starts after this year')]
        public ?int $balanceSeconds,
        public array $months,
    ) {}

    /**
     * @param array{months: list<array<string,mixed>>, total: array<string,mixed>} $report {@see \App\Service\UserYearReportBuilder::report()}
     */
    public static function from(int $userId, int $year, array $report): self
    {
        $total = $report['total'];

        return new self(
            userId: $userId,
            year: $year,
            istSeconds: $total['istSeconds'],
            sollSeconds: $total['sollSeconds'],
            deltaSeconds: $total['deltaSeconds'],
            carryOver: $total['carryOver'],
            balanceStartDate: ApiDates::date($total['balanceStart']),
            openingBalanceSeconds: $total['openingSeconds'],
            balanceStartIsUserStart: $total['userStart'],
            balanceSeconds: $total['balanceSeconds'],
            months: array_values(array_map(TimeReportMonthView::from(...), $report['months'])),
        );
    }
}
