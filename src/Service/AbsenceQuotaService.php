<?php

namespace App\Service;

use App\Entity\AbsenceRequest;
use App\Entity\AbsenceQuota;
use App\Entity\AbsenceType;
use App\Entity\CrossYearQuota;
use App\Entity\User;
use App\Repository\AbsenceQuotaRepository;
use App\Repository\AbsenceRequestRepository;
use App\Repository\AbsenceTypeRepository;
use App\Repository\SettingsRepository;
use DateTimeImmutable;

/**
 * Yearly absence quotas: what is used and left per type, and whether a new request still fits.
 * An absence spanning New Year is charged as the setting "crossYearQuota" says (per day, to its start or its end year).
 */
final class AbsenceQuotaService
{
    public function __construct(
        private readonly AbsenceTypeRepository $typeRepo,
        private readonly AbsenceQuotaRepository $quotaRepo,
        private readonly AbsenceRequestRepository $requestRepo,
        private readonly AbsenceDayCalculator $dayCalc,
        private readonly SettingsRepository $settingsRepo,
    ) {}

    /**
     * Liefert pro Typ: quota (float|null), usedApproved, usedPending, remaining (float|null) – jeweils in Tagen,
     * halbe Tage als 0.5.
     */
    public function getQuotaOverview(User $user, int $year, ?string $holidayRegion = null): array
    {
        $types   = $this->typeRepo->findActive();
        $charge  = $this->crossYearQuota();

        $usedApproved = [];
        $usedPending = [];

        foreach ($this->requestRepo->findForUserInYear($user, $year) as $r) {
            $typeId = $r->getType()->getId();
            if (!$typeId) {
                continue;
            }

            $days = $this->chargedDays($charge, $r->getStartDate(), $r->getEndDate(), $year, $holidayRegion, $user, $r->getDayFraction());

            if ($r->getStatus() === AbsenceRequest::STATUS_APPROVED) {
                $usedApproved[$typeId] = ($usedApproved[$typeId] ?? 0) + $days;
            } elseif ($r->getStatus() === AbsenceRequest::STATUS_PENDING) {
                $usedPending[$typeId] = ($usedPending[$typeId] ?? 0) + $days;
            }
        }

        $result = [];
        foreach ($types as $type) {
            $quota = null;
            $quotaDays = null;

            if ($type->requiresQuota()) {
                $quota = $this->quotaRepo->findOneFor($user, $type, $year);
                $quotaDays = $quota?->getQuotaDays() ?? $type->getDefaultYearlyQuotaDays();
            }

            $typeId = $type->getId();
            $approved = $typeId ? ($usedApproved[$typeId] ?? 0.0) : 0.0;
            $pending = $typeId ? ($usedPending[$typeId] ?? 0.0) : 0.0;

            $remaining = null;
            if ($quotaDays !== null) {
                $remaining = max(0.0, $quotaDays - $approved);
            }

            $result[] = [
                'type' => $type,
                'quotaDays' => $quotaDays,
                'allowOverLimit' => $this->resolveAllowOverLimit($type, $quota),
                'allowOverLimitOverride' => $quota?->isAllowOverLimit(),
                'usedApprovedDays' => $approved,
                'usedPendingDays' => $pending,
                'remainingDays' => $remaining,
            ];
        }

        return $result;
    }

    /**
     * Checks whether a new request still fits into the user's quota for the type — in every year it is charged to
     * (spanning New Year: both years with their days, or only its start or end year, see "crossYearQuota").
     * Returns the shortfall of the first year it does not fit into, null if it fits (or no blocking quota applies).
     */
    public function checkRequestWithinQuota(
        User $user,
        AbsenceType $type,
        DateTimeImmutable $start,
        DateTimeImmutable $end,
        ?string $holidayRegion = null,
        bool $halfDay = false,
    ): ?QuotaShortfall {
        if (!$type->requiresQuota()) {
            return null;
        }

        $charge = $this->crossYearQuota();
        foreach ($charge->years($start, $end) as $year) {
            $shortfall = $this->checkYear($charge, $user, $type, $year, $start, $end, $holidayRegion, $halfDay);
            if ($shortfall !== null) {
                return $shortfall;
            }
        }

        return null;
    }

    private function checkYear(
        CrossYearQuota $charge,
        User $user,
        AbsenceType $type,
        int $year,
        DateTimeImmutable $start,
        DateTimeImmutable $end,
        ?string $holidayRegion,
        bool $halfDay,
    ): ?QuotaShortfall {
        $requestedDays = $this->chargedDays(
            $charge,
            $start,
            $end,
            $year,
            $holidayRegion,
            $user,
            $halfDay ? DayPortion::HALF : DayPortion::FULL,
        );
        // A year the request adds nothing to (e.g. only a weekend or holidays of it fall into it) cannot be exceeded by it
        if ($requestedDays <= 0.0) {
            return null;
        }

        $quota = $this->quotaRepo->findOneFor($user, $type, $year);
        if ($this->resolveAllowOverLimit($type, $quota)) {
            return null;
        }

        $quotaDays = $quota?->getQuotaDays() ?? $type->getDefaultYearlyQuotaDays();
        if ($quotaDays === null) {
            return null;
        }

        $alreadyRequested = 0.0;
        foreach ($this->requestRepo->findForUserInYear($user, $year) as $request) {
            if ($request->getType()->getId() !== $type->getId()) {
                continue;
            }

            if (!in_array($request->getStatus(), [AbsenceRequest::STATUS_APPROVED, AbsenceRequest::STATUS_PENDING], true)) {
                continue;
            }

            $alreadyRequested += $this->chargedDays(
                $charge,
                $request->getStartDate(),
                $request->getEndDate(),
                $year,
                $holidayRegion,
                $user,
                $request->getDayFraction(),
            );
        }

        if ($alreadyRequested + $requestedDays <= $quotaDays + 1e-9) {
            return null;
        }

        return new QuotaShortfall($alreadyRequested, $quotaDays, $requestedDays, $year);
    }

    /**
     * Chargeable days of [start, end] that count against the quota of $year.
     */
    private function chargedDays(
        CrossYearQuota $charge,
        DateTimeImmutable $start,
        DateTimeImmutable $end,
        int $year,
        ?string $holidayRegion,
        User $user,
        float $dayFraction,
    ): float {
        $range = $charge->rangeInYear($start, $end, $year);

        return $range === null ? 0.0 : $this->dayCalc->countChargeableDays($range[0], $range[1], $holidayRegion, $user, $dayFraction);
    }

    private function crossYearQuota(): CrossYearQuota
    {
        return $this->settingsRepo->getOrCreate()->getCrossYearQuota();
    }

    private function resolveAllowOverLimit(AbsenceType $type, ?AbsenceQuota $quota): bool
    {
        $quotaSetting = $quota?->isAllowOverLimit();

        return $quotaSetting ?? $type->isAllowOverLimit();
    }
}
