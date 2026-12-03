<?php

namespace App\Tests\Form;

use App\Entity\TimeEntry;
use App\Form\TimeEntryType;
use App\Tests\Support\DatabaseTestCase;
use DateTimeImmutable;
use InvalidArgumentException;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;

/**
 * The entry form edits the times of one day: only hours and minutes count, the date comes from the day.
 */
final class TimeEntryTypeTest extends DatabaseTestCase
{
    private DateTimeImmutable $day;

    protected function setUp(): void
    {
        parent::setUp();
        $this->day = new DateTimeImmutable('2026-11-05 00:00:00');
    }

    public function testRequiresTheDay(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->service(FormFactoryInterface::class)->create(TimeEntryType::class, new TimeEntry(), ['csrf_protection' => false]);
    }

    public function testNewEntryStartsAtNineWithoutEnd(): void
    {
        $form = $this->form(new TimeEntry());

        self::assertEquals($this->day->setTime(9, 0), $form->get('startTime')->getData());
        self::assertNull($form->get('endTime')->getData());
    }

    public function testExistingTimesArePrefilled(): void
    {
        $entry = $this->entry('2026-11-05 08:15', '12:45');
        $form  = $this->form($entry);

        self::assertSame('2026-11-05T08:15', $form->get('startTime')->getViewData());
        self::assertSame('2026-11-05T12:45', $form->get('endTime')->getViewData());
    }

    public function testTimesAreAppliedToTheDay(): void
    {
        $entry = new TimeEntry();
        $form  = $this->form($entry);

        // the date part of the inputs does not move the entry to another day
        $form->submit(['startTime' => '2026-10-01T08:30', 'endTime' => '2026-12-24T17:15']);

        self::assertTrue($form->isValid(), (string) $form->getErrors(true));
        self::assertSame('2026-11-05 08:30', $entry->getStartedAt()->format('Y-m-d H:i'));
        self::assertSame('2026-11-05 17:15', $entry->getStoppedAt()->format('Y-m-d H:i'));
    }

    public function testEndBeforeStartEndsOnTheNextDay(): void
    {
        $entry = new TimeEntry();
        $form  = $this->form($entry);

        $form->submit(['startTime' => '2026-11-05T22:00', 'endTime' => '2026-11-05T02:30']);

        self::assertTrue($form->isValid());
        self::assertSame('2026-11-05 22:00', $entry->getStartedAt()->format('Y-m-d H:i'));
        self::assertSame('2026-11-06 02:30', $entry->getStoppedAt()->format('Y-m-d H:i'));
    }

    public function testAnEntryWithoutDurationIsRefused(): void
    {
        $form = $this->form(new TimeEntry());

        $form->submit(['startTime' => '2026-11-05T09:00', 'endTime' => '2026-11-05T09:00']);

        self::assertFalse($form->isValid());
        self::assertSame('time_entry.end_before_start', $form->get('endTime')->getErrors()[0]->getMessageTemplate());
    }

    public function testEmptyEndKeepsARunningEntryRunning(): void
    {
        $entry = new TimeEntry();
        $entry->setStartedAt(new DateTimeImmutable('2026-11-05 08:00'));
        $form = $this->form($entry, running: true);

        self::assertFalse($form->get('endTime')->getConfig()->getRequired());
        self::assertSame('time_tracking.end_time_help', $form->get('endTime')->getConfig()->getOption('help'));

        $form->submit(['startTime' => '2026-11-05T07:45', 'endTime' => '']);

        self::assertTrue($form->isValid());
        self::assertSame('2026-11-05 07:45', $entry->getStartedAt()->format('Y-m-d H:i'));
        self::assertNull($entry->getStoppedAt());
    }

    public function testEndIsRequiredUnlessTheEntryIsARunningTimer(): void
    {
        $entry = $this->entry('2026-11-05 08:00', '12:00');
        $form  = $this->form($entry);

        self::assertTrue($form->get('endTime')->getConfig()->getRequired());
        self::assertNull($form->get('endTime')->getConfig()->getOption('help'));

        $form->submit(['startTime' => '2026-11-05T08:30', 'endTime' => '']);

        self::assertFalse($form->isValid());
        $errors = $form->get('endTime')->getErrors();
        self::assertCount(1, $errors);
        self::assertSame('time_entry.end_time_required', $errors[0]->getMessageTemplate());
        self::assertSame('2026-11-05 12:00', $entry->getStoppedAt()->format('Y-m-d H:i'), 'the end is left untouched');
    }

    public function testAClearedEndIsTheOnlyErrorAlsoWhenTheStartPassesTheOldEnd(): void
    {
        // The stored end (12:00) stays on the entry, but the user cleared it: only the missing end is reported
        $entry = $this->entry('2026-11-05 08:00', '12:00');
        $form  = $this->form($entry);

        $form->submit(['startTime' => '2026-11-05T13:00', 'endTime' => '']);

        self::assertFalse($form->isValid());
        $errors = $form->get('endTime')->getErrors();
        self::assertCount(1, $errors);
        self::assertSame('time_entry.end_time_required', $errors[0]->getMessageTemplate());
    }

    public function testAnEmptyStartIsTheOnlyErrorWithAnEnteredEnd(): void
    {
        // Nothing is applied to the entry then, so its times are not the user's input
        $timer = new TimeEntry();
        $timer->setStartedAt(new DateTimeImmutable('2026-11-05 08:00'));

        foreach (['new entry' => [new TimeEntry(), false], 'running timer' => [$timer, true]] as $case => [$entry, $running]) {
            $form = $this->form($entry, $running);
            $form->submit(['startTime' => '', 'endTime' => '2026-11-05T17:00']);

            self::assertFalse($form->isValid(), $case);
            self::assertCount(1, $form->get('startTime')->getErrors(), $case);
            self::assertCount(0, $form->get('endTime')->getErrors(), $case);
        }
    }

    public function testStartIsRequired(): void
    {
        $entry = $this->entry('2026-11-05 08:00', '12:00');
        $form  = $this->form($entry);

        $form->submit(['startTime' => '', 'endTime' => '2026-11-05T13:00']);

        self::assertFalse($form->isValid());
        self::assertCount(1, $form->get('startTime')->getErrors());
        self::assertSame('2026-11-05 08:00', $entry->getStartedAt()->format('Y-m-d H:i'), 'the entry is left untouched');
        self::assertSame('2026-11-05 12:00', $entry->getStoppedAt()->format('Y-m-d H:i'));
    }

    public function testUnparsableStartIsAFieldError(): void
    {
        $form = $this->form($this->entry('2026-11-05 08:00', '12:00'));

        $form->submit(['startTime' => 'noon', 'endTime' => '2026-11-05T13:00']);

        self::assertFalse($form->isValid());
        self::assertFalse($form->get('startTime')->isSynchronized());
    }

    private function entry(string $start, string $endTime): TimeEntry
    {
        $entry = new TimeEntry();
        $entry->setStartedAt(new DateTimeImmutable($start));
        $entry->setStoppedAt(new DateTimeImmutable(substr($start, 0, 10) . ' ' . $endTime));

        return $entry;
    }

    private function form(TimeEntry $entry, bool $running = false): FormInterface
    {
        return $this->service(FormFactoryInterface::class)
            ->create(TimeEntryType::class, $entry, ['day_start' => $this->day, 'running' => $running, 'csrf_protection' => false]);
    }
}
