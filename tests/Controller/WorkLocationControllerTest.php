<?php

namespace App\Tests\Controller;

use App\Entity\WorkLocation;
use App\Tests\Support\FunctionalTestCase;

/**
 * Setting the work location of a day on the day page.
 */
final class WorkLocationControllerTest extends FunctionalTestCase
{
    private const string DAY = '2030-06-03';

    protected function setUp(): void
    {
        parent::setUp();
        self::mockTime(self::DAY . ' 12:00:00');
    }

    public function testInvalidCsrfTokenIsRejected(): void
    {
        $user = $this->factory->user();
        $type = $this->factory->workLocationType();
        $this->factory->settings(['usersAreAllowedToChangeTimeEntries' => true]);
        $this->loginAs($user);

        $this->client->request('POST', '/time-tracking/day/' . self::DAY . '/location', ['_token' => 'invalid', 'location_type_id' => $type->getId()]);

        self::assertResponseRedirects('/time-tracking/day/' . self::DAY);
        $this->assertFlash('error', 'flash.invalid_csrf');
        self::assertNull($this->em->getRepository(WorkLocation::class)->findOneBy(['user' => $user]));
    }

    public function testBlockedWhenEditingIsDisabled(): void
    {
        $user = $this->factory->user();
        $type = $this->factory->workLocationType();
        $this->factory->settings(['usersAreAllowedToChangeTimeEntries' => false]);
        $this->loginAs($user);

        $this->client->request('POST', '/time-tracking/day/' . self::DAY . '/location', ['_token' => 'x', 'location_type_id' => $type->getId()]);

        self::assertResponseRedirects('/');
        self::assertNull($this->em->getRepository(WorkLocation::class)->findOneBy(['user' => $user]));
    }

    public function testInactiveTypeIsRejected(): void
    {
        $user = $this->factory->user();
        $this->factory->workLocationType();
        $inactive = $this->factory->workLocationType(active: false);
        $this->factory->settings(['usersAreAllowedToChangeTimeEntries' => true]);
        $this->loginAs($user);

        $page   = '/time-tracking/day/' . self::DAY;
        $action = $page . '/location';
        $this->client->request('POST', $action, ['_token' => $this->csrfTokenFor($page, $action), 'location_type_id' => $inactive->getId()]);

        self::assertResponseRedirects($page);
        $this->assertFlash('error', 'flash.work_location_invalid');
        self::assertNull($this->em->getRepository(WorkLocation::class)->findOneBy(['user' => $user]));
    }

    public function testRequiresPost(): void
    {
        $this->loginAs($this->factory->user());

        $this->client->request('GET', '/time-tracking/day/' . self::DAY . '/location');

        self::assertResponseStatusCodeSame(405);
    }
}
