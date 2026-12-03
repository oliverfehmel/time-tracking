<?php

namespace App\Mcp\Tool;

use App\Mcp\McpContext;
use App\Repository\SettingsRepository;
use App\Service\UserYearReportBuilder;
use Mcp\Capability\Attribute\McpTool;
use Mcp\Capability\Attribute\Schema;
use Mcp\Exception\ToolCallException;
use Mcp\Schema\ToolAnnotations;

/**
 * Worked time, target time and balance — the same numbers as the year view of the app.
 */
final readonly class ReportTools
{
    public function __construct(
        private McpContext $context,
        private UserYearReportBuilder $builder,
        private SettingsRepository $settingsRepo,
    ) {}

    /**
     * @return array<string,mixed>
     */
    #[McpTool(
        name: 'get_time_report',
        title: 'Time report',
        description: 'Net worked time (after break deductions), target time and balance ("Überstunden") per month of a year; '
            . 'with month also per day, including holidays, absences and work location. Target time only counts up to today '
            . 'and from the user\'s balance start date on (time worked before it still counts as worked time). '
            . 'runningBalance is the overtime balance so far (total: at the end of the year, months: at the end of the month): '
            . 'it starts on balanceStart with openingBalance — 0 on 1 January or on the user\'s balance start inside the year '
            . '(balanceStartIsUserStart), with carryOver the balance of the previous years or the user\'s own opening balance — '
            . 'and is null before that.',
        annotations: new ToolAnnotations(readOnlyHint: true),
    )]
    public function report(
        #[Schema(description: 'Year; default current year', minimum: 1970, maximum: 2999)]
        ?int $year = null,
        #[Schema(description: '1–12: include the days of this month', minimum: 1, maximum: 12)]
        ?int $month = null,
        #[Schema(description: 'Admins only: another user\'s id')]
        ?int $userId = null,
    ): array {
        $user = $this->context->targetUser($userId);
        $year ??= (int) $this->context->now()->format('Y');
        if ($month !== null && ($month < 1 || $month > 12)) {
            throw new ToolCallException($this->context->trans('mcp.error.invalid_month'));
        }

        $report = $this->builder->report($user, $year, $this->settingsRepo->getOrCreate());
        $months = $report['months'];
        $total  = $report['total'];

        $result = [
            'userId'   => $user->getId(),
            'timeZone' => McpContext::timeZoneName(),
            'year'     => $year,
            'total'    => $this->totals($total['istSeconds'], $total['sollSeconds']) + [
                'carryOver'      => $total['carryOver'],
                'balanceStart'   => $total['balanceStart']?->format('Y-m-d'),
                'openingBalance' => $this->signedOrNull($total['openingSeconds']),
                'balanceStartIsUserStart' => $total['userStart'],
                'runningBalance' => $this->signedOrNull($total['balanceSeconds']),
            ],
            'months'   => array_map(fn(array $m) => ['month' => $m['key']]
                + $this->totals($m['istSeconds'], $m['sollSeconds'])
                + ['runningBalance' => $this->signedOrNull($m['balanceSeconds'])], $months),
        ];

        if ($month !== null) {
            $key = sprintf('%04d-%02d', $year, $month);
            foreach ($months as $m) {
                if ($m['key'] === $key) {
                    $result['days'] = array_map($this->day(...), $m['days']);
                }
            }
        }

        return $result;
    }

    /**
     * @return array<string,string>
     */
    private function totals(int $ist, int $soll): array
    {
        return ['worked' => $this->context->duration($ist), 'target' => $this->context->duration($soll), 'balance' => $this->context->signedDuration($ist - $soll)];
    }

    private function signedOrNull(?int $seconds): ?string
    {
        return $seconds === null ? null : $this->context->signedDuration($seconds);
    }

    /**
     * @param array<string,mixed> $day
     * @return array<string,mixed>
     */
    private function day(array $day): array
    {
        return array_filter([
            'date'         => $day['date']->format('Y-m-d'),
            'weekday'      => $day['date']->format('D'),
            'workday'      => $day['isWorkday'],
            'firstStart'   => $day['start']?->format('H:i'),
            'lastEnd'      => $day['end']?->format('H:i'),
            'worked'       => $this->context->duration($day['netSeconds']),
            'target'       => $this->context->duration($day['sollSeconds']),
            'balance'      => $this->context->signedDuration($day['deltaSeconds']),
            'holiday'      => (float) $day['holidayFraction'] > 0 ? (float) $day['holidayFraction'] : null,
            'absence'      => $day['absenceTypeName'] !== null ? ['type' => $day['absenceTypeName'], 'days' => (float) $day['absenceDays']] : null,
            'workLocation' => $day['workLocationName'],
        ], static fn(mixed $value) => $value !== null);
    }
}
