<?php

namespace App\Tests\Mcp;

use App\Entity\ApiToken;
use App\Entity\WorkLocation;
use App\Entity\WorkLocationType;
use App\Tests\Support\McpTestCase;

/**
 * list_work_location_types, set_work_location and clear_work_location. "now" is Thursday 2026-11-05, so October is the
 * oldest month regular users may change.
 */
final class WorkLocationToolsTest extends McpTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        self::mockTime('2026-11-05 10:00:00');
    }

    public function testTypesListOnlyActiveOnesAndMarkTheDefault(): void
    {
        $active   = $this->factory->workLocationType('wl-active');
        $inactive = $this->factory->workLocationType('wl-inactive', active: false);
        $this->actAs($this->factory->user(), ApiToken::SCOPE_READ);

        $types = array_column($this->callTool('list_work_location_types')['types'], null, 'key');

        self::assertSame(['id' => $active->getId(), 'key' => 'wl-active', 'name' => $active->getName(), 'default' => false], $types['wl-active']);
        self::assertArrayNotHasKey('wl-inactive', $types);
        self::assertNotContains($inactive->getId(), array_column($types, 'id'));
        self::assertSame(1, count(array_filter($types, static fn(array $t) => $t['default'])), 'the migrations seed one default type');
    }

    public function testLocationIsFoundByIdKeyOrNameAndSetAgainOnTheSameRecord(): void
    {
        $me   = $this->factory->user();
        $home = $this->factory->workLocationType('wl-home');
        $trip = $this->factory->workLocationType('wl-trip');
        $this->actAs($me);

        self::assertSame(['date' => '2026-11-04', 'workLocation' => $home->getName()], $this->callTool('set_work_location', ['location' => (string) $home->getId(), 'date' => 'yesterday']));
        self::assertSame($trip->getName(), $this->callTool('set_work_location', ['location' => ' WL-TRIP ', 'date' => '2026-11-04'])['workLocation']);
        self::assertSame($home->getName(), $this->callTool('set_work_location', ['location' => mb_strtoupper($home->getName()), 'date' => '2026-11-04'])['workLocation']);
        self::assertSame('2026-11-05', $this->callTool('set_work_location', ['location' => 'wl-trip'])['date'], 'defaults to today');

        $records = $this->em->getRepository(WorkLocation::class)->findBy(['user' => $me], ['date' => 'ASC']);
        self::assertCount(2, $records, 'one record per day');
        self::assertSame($home->getId(), $records[0]->getLocationType()->getId());
    }

    public function testInactiveOrUnknownLocationsAreToolErrorsListingTheChoices(): void
    {
        $me       = $this->factory->user();
        $inactive = $this->factory->workLocationType('wl-closed', active: false);
        $home     = $this->factory->workLocationType('wl-home2');
        $this->actAs($me);

        foreach (['wl-closed', (string) $inactive->getId(), 'Mond'] as $location) {
            $error = $this->toolError('set_work_location', ['location' => $location]);
            self::assertStringContainsString('Unbekannter Arbeitsort', $error, $location);
            self::assertStringContainsString($home->getName(), $error);
        }
        self::assertStringContainsString('Ungültiges Datum', $this->toolError('set_work_location', ['location' => 'wl-home2', 'date' => '05.11.2026']));

        self::assertSame(0, $this->em->getRepository(WorkLocation::class)->count(['user' => $me]));
    }

    public function testClearReportsWhetherARecordExistedAndTheFallback(): void
    {
        $me      = $this->factory->user();
        $default = $this->em->getRepository(WorkLocationType::class)->findOneBy(['isDefault' => true]);
        $this->factory->workLocation($me, '2026-11-04', $this->factory->workLocationType());
        $this->actAs($me);

        self::assertSame(['date' => '2026-11-04', 'removed' => true, 'fallback' => $default->getName()], $this->callTool('clear_work_location', ['date' => '2026-11-04']));
        self::assertFalse($this->callTool('clear_work_location', ['date' => '2026-11-04'])['removed']);
        self::assertFalse($this->callTool('clear_work_location')['removed']);
    }

    public function testRegularUsersAreBoundToTheEditLocks(): void
    {
        $me   = $this->factory->user();
        $type = $this->factory->workLocationType('wl-locked');
        $old  = $this->factory->workLocation($me, '2026-09-30', $type);
        $this->actAs($me);

        self::assertStringContainsString('(month_not_editable)', $this->toolError('set_work_location', ['location' => 'wl-locked', 'date' => '2026-09-29']));
        self::assertStringContainsString('(month_not_editable)', $this->toolError('clear_work_location', ['date' => '2026-09-30']));
        self::assertSame('2026-10-01', $this->callTool('set_work_location', ['location' => 'wl-locked', 'date' => '2026-10-01'])['date'], 'the previous month is open');

        $this->factory->settings(['usersAreAllowedToChangeTimeEntries' => false]);
        self::assertStringContainsString('(time_editing_disabled)', $this->toolError('set_work_location', ['location' => 'wl-locked']));
        self::assertStringContainsString('(time_editing_disabled)', $this->toolError('clear_work_location', ['date' => '2026-10-01']));

        $this->em->clear();
        self::assertNotNull($this->em->find(WorkLocation::class, $old->getId()));
        self::assertSame(2, $this->em->getRepository(WorkLocation::class)->count(['user' => $me->getId()]));
    }

    public function testReadOnlyCredentialChangesNothing(): void
    {
        $me = $this->factory->user();
        $this->factory->workLocationType('wl-ro');
        $this->factory->workLocation($me, '2026-11-05', $this->factory->workLocationType());
        $this->actAs($me, ApiToken::SCOPE_READ);

        self::assertStringContainsString('nur lesen', $this->toolError('set_work_location', ['location' => 'wl-ro', 'date' => '2026-11-04']));
        self::assertStringContainsString('nur lesen', $this->toolError('clear_work_location'));

        self::assertSame(1, $this->em->getRepository(WorkLocation::class)->count(['user' => $me]));
    }

    public function testRegularUsersCannotTouchAnotherUsersDays(): void
    {
        $other = $this->factory->user();
        $this->factory->workLocationType('wl-foreign');
        $this->factory->workLocation($other, '2026-11-05', $this->factory->workLocationType());
        $this->actAs($this->factory->user());

        self::assertStringContainsString('Nur Admins', $this->toolError('set_work_location', ['location' => 'wl-foreign', 'userId' => $other->getId()]));
        self::assertStringContainsString('Nur Admins', $this->toolError('clear_work_location', ['userId' => $other->getId()]));

        self::assertSame(1, $this->em->getRepository(WorkLocation::class)->count(['user' => $other]));
    }

    public function testAdminsChangeOtherUsersDaysWithoutLocks(): void
    {
        $other = $this->factory->user();
        $type  = $this->factory->workLocationType('wl-admin');
        $this->factory->settings(['usersAreAllowedToChangeTimeEntries' => false]);
        $this->actAs($this->factory->admin());

        self::assertSame(['date' => '2026-03-02', 'workLocation' => $type->getName()], $this->callTool('set_work_location', ['location' => 'wl-admin', 'date' => '2026-03-02', 'userId' => $other->getId()]));
        self::assertSame(1, $this->em->getRepository(WorkLocation::class)->count(['user' => $other]));

        self::assertTrue($this->callTool('clear_work_location', ['date' => '2026-03-02', 'userId' => $other->getId()])['removed']);
        self::assertSame(0, $this->em->getRepository(WorkLocation::class)->count(['user' => $other]));

        self::assertStringContainsString('Nicht gefunden', $this->toolError('set_work_location', ['location' => 'wl-admin', 'userId' => 999999]));
    }
}
