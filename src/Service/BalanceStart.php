<?php

namespace App\Service;

use DateTimeImmutable;

/**
 * Where a running overtime balance starts: at the beginning of $day with $seconds — the user's opening balance when
 * $isUserStart (their own balance start), else 0 or the balance carried over from the previous years.
 */
final readonly class BalanceStart
{
    public function __construct(
        public DateTimeImmutable $day,
        public int $seconds,
        public bool $isUserStart = false,
    ) {}
}
