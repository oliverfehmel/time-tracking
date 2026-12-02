<?php

namespace App\Tests\Entity;

use App\Entity\ExternalAccess;
use App\Entity\Holiday;
use App\Entity\Settings;
use App\Entity\TimeEntry;
use App\Entity\User;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

/**
 * Small entity rules: a running timer, holiday assignments and the defaults of a fresh installation.
 */
final class EntityDefaultsTest extends TestCase
{
    public function testTimeEntryWithoutEndIsARunningTimer(): void
    {
        $entry = new TimeEntry();
        $entry->setStartedAt(new DateTimeImmutable('2030-06-03 08:00'));
        self::assertTrue($entry->isRunning());

        $entry->setStoppedAt(new DateTimeImmutable('2030-06-03 12:00'));
        self::assertFalse($entry->isRunning());
    }

    public function testHolidayIsAssignedToEachUserOnce(): void
    {
        $holiday = new Holiday();
        $anna    = new User();
        $ben     = new User();

        $holiday->addUser($anna)->addUser($anna)->addUser($ben);
        self::assertCount(2, $holiday->getUsers());

        $holiday->removeUser($anna);
        self::assertSame([$ben], array_values($holiday->getUsers()->toArray()));
    }

    public function testNewHolidayIsAFullDay(): void
    {
        self::assertFalse(new Holiday()->isHalfDay());
    }

    public function testSettingsOfAFreshInstallation(): void
    {
        $settings = new Settings();

        // A new installation offers the REST API and has MCP switched off (existing installations get the same
        // values from the migration defaults, see CHANGELOG 1.4.0)
        self::assertSame(ExternalAccess::Everyone, $settings->getApiAccess());
        self::assertSame(ExternalAccess::Disabled, $settings->getMcpAccess());
        self::assertTrue($settings->isUsersAreAllowedToChangeTimeEntries());
        self::assertFalse($settings->isHalfDaysEnabled());
        self::assertSame(0, $settings->getAutoPauseAfterSixHours());
        self::assertSame(0, $settings->getAutoPauseAfterNineHours());
        self::assertNull($settings->getLogoFilename());
    }
}
