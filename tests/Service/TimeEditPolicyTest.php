<?php

namespace App\Tests\Service;

use App\Entity\Settings;
use App\Repository\SettingsRepository;
use App\Service\DomainRuleViolation;
use App\Service\TimeEditPolicy;
use App\Service\TimeTrackingCalculator;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

/**
 * Edit locks for regular users: the setting, and only the current and the previous month.
 */
final class TimeEditPolicyTest extends TestCase
{
    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function days(): iterable
    {
        // "now" is 2030-03-10
        yield 'today'                      => ['2030-03-10', true];
        yield 'first day of this month'    => ['2030-03-01', true];
        yield 'last day of previous month' => ['2030-02-28', true];
        yield 'first day of previous month' => ['2030-02-01', true];
        yield 'two months ago'             => ['2030-01-31', false];
        yield 'same month last year'       => ['2029-03-10', false];
        yield 'next month'                 => ['2030-04-01', false];
    }

    #[DataProvider('days')]
    public function testOnlyCurrentAndPreviousMonthAreEditable(string $day, bool $editable): void
    {
        $policy = $this->policy(editingAllowed: true, now: '2030-03-10 12:00');

        self::assertSame($editable, $policy->isMonthEditable(new DateTimeImmutable($day)));
    }

    public function testPreviousMonthAcrossTheTurnOfTheYear(): void
    {
        $policy = $this->policy(editingAllowed: true, now: '2030-01-05 08:00');

        self::assertTrue($policy->isMonthEditable(new DateTimeImmutable('2029-12-31')));
        self::assertFalse($policy->isMonthEditable(new DateTimeImmutable('2029-11-30')));
    }

    public function testPreviousMonthAtTheEndOfALongMonth(): void
    {
        // "31 March - 1 month" would be 3 March; February must still count as the previous month
        $policy = $this->policy(editingAllowed: true, now: '2030-03-31 12:00');

        self::assertTrue($policy->isMonthEditable(new DateTimeImmutable('2030-02-15')));
        self::assertFalse($policy->isMonthEditable(new DateTimeImmutable('2030-01-31')));
    }

    public function testAssertCanEditChecksTheSettingFirst(): void
    {
        $policy = $this->policy(editingAllowed: false, now: '2030-03-10 12:00');

        self::assertFalse($policy->isEditingAllowed());
        // A day in a locked month: the setting is still the reason
        $violation = $this->violation(fn() => $policy->assertCanEdit(new DateTimeImmutable('2030-01-31')));
        self::assertSame('time_editing_disabled', $violation->rule);
        self::assertSame(DomainRuleViolation::FORBIDDEN, $violation->status);
    }

    public function testAssertCanEditChecksEveryDay(): void
    {
        $policy = $this->policy(editingAllowed: true, now: '2030-03-10 12:00');

        $policy->assertCanEdit(new DateTimeImmutable('2030-03-10'), new DateTimeImmutable('2030-02-01'));

        // Moving an entry into a locked month is as forbidden as moving it out of one (callers pass old, new)
        $into = $this->violation(fn() => $policy->assertCanEdit(new DateTimeImmutable('2030-03-10'), new DateTimeImmutable('2030-01-31')));
        self::assertSame('month_not_editable', $into->rule);
        self::assertSame(DomainRuleViolation::FORBIDDEN, $into->status);
        $outOf = $this->violation(fn() => $policy->assertCanEdit(new DateTimeImmutable('2030-01-31'), new DateTimeImmutable('2030-03-10')));
        self::assertSame('month_not_editable', $outOf->rule);
    }

    private function policy(bool $editingAllowed, string $now): TimeEditPolicy
    {
        $settings = new Settings();
        $settings->setUsersAreAllowedToChangeTimeEntries($editingAllowed);
        $repo = $this->createStub(SettingsRepository::class);
        $repo->method('getOrCreate')->willReturn($settings);

        return new TimeEditPolicy($repo, new TimeTrackingCalculator(), new MockClock($now));
    }

    private function violation(callable $call): DomainRuleViolation
    {
        try {
            $call();
        } catch (DomainRuleViolation $violation) {
            return $violation;
        }

        self::fail('Expected a DomainRuleViolation');
    }
}
