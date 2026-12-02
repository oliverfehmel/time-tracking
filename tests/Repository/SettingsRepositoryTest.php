<?php

namespace App\Tests\Repository;

use App\Entity\ExternalAccess;
use App\Entity\Settings;
use App\Repository\SettingsRepository;
use App\Tests\Support\DatabaseTestCase;

final class SettingsRepositoryTest extends DatabaseTestCase
{
    private SettingsRepository $repo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->repo = $this->em->getRepository(Settings::class);
        $this->em->createQuery('DELETE FROM ' . Settings::class)->execute();
    }

    public function testCreatesTheSingleRowWithDefaultsOnFirstUse(): void
    {
        $settings = $this->repo->getOrCreate();

        self::assertNotNull($settings->getId(), 'persisted right away');
        self::assertSame(1, $this->repo->count());
        self::assertFalse($settings->isHalfDaysEnabled());
        self::assertTrue($settings->isUsersAreAllowedToChangeTimeEntries());
        self::assertSame(ExternalAccess::Everyone, $settings->getApiAccess());
        self::assertSame(ExternalAccess::Disabled, $settings->getMcpAccess(), 'MCP stays off until an admin enables it');
    }

    public function testReturnsTheStoredRowInsteadOfCreatingAnother(): void
    {
        $settings = $this->repo->getOrCreate();
        $settings->setHalfDaysEnabled(true);
        $this->em->flush();
        $this->em->clear();

        $again = $this->repo->getOrCreate();

        self::assertSame($settings->getId(), $again->getId());
        self::assertTrue($again->isHalfDaysEnabled());
        self::assertSame(1, $this->repo->count());
    }
}
