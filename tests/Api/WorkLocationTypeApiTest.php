<?php

namespace App\Tests\Api;

use App\Entity\WorkLocationType;
use App\Tests\Support\ApiTestCase;

final class WorkLocationTypeApiTest extends ApiTestCase
{
    public function testAdminCreatesGetsAndUpdatesATypeAndMovesTheDefault(): void
    {
        $previous = $this->factory->workLocationType(default: true);
        $this->actAs($this->factory->admin());

        $created = $this->api('POST', '/api/v1/work-location-types', ['name' => 'Customer site', 'key' => 'customer_site', 'icon' => 'fa-solid fa-building', 'default' => true]);
        $this->assertStatus(201);
        self::assertSame(['key' => 'customer_site', 'name' => 'Customer site', 'icon' => 'fa-solid fa-building', 'active' => true, 'default' => true], array_diff_key($created['data'], ['id' => 0]));
        $id = $created['data']['id'];

        self::assertSame('Customer site', $this->api('GET', "/api/v1/work-location-types/$id")['data']['name']);

        $patched = $this->api('PATCH', "/api/v1/work-location-types/$id", ['active' => false, 'icon' => null]);
        $this->assertStatus(200);
        self::assertFalse($patched['data']['active']);
        self::assertNull($patched['data']['icon']);
        self::assertSame('customer_site', $patched['data']['key']);

        $this->em->clear();
        self::assertFalse($this->em->find(WorkLocationType::class, $previous->getId())->isDefault());
    }

    public function testAdminsReadAndChangeInactiveTypes(): void
    {
        $inactive = $this->factory->workLocationType(active: false);
        $this->actAs($this->factory->admin());

        self::assertFalse($this->api('GET', '/api/v1/work-location-types/' . $inactive->getId())['data']['active']);
        self::assertTrue($this->api('PATCH', '/api/v1/work-location-types/' . $inactive->getId(), ['active' => true])['data']['active']);
        $this->assertStatus(200);
    }

    public function testRegularUsersReadActiveTypesOnly(): void
    {
        $active   = $this->factory->workLocationType();
        $inactive = $this->factory->workLocationType(active: false);
        $this->actAs($this->factory->user());

        self::assertSame($active->getKeyName(), $this->api('GET', '/api/v1/work-location-types/' . $active->getId())['data']['key']);
        $this->api('GET', '/api/v1/work-location-types/' . $inactive->getId());
        $this->assertProblem(404, 'not_found');

        $this->api('POST', '/api/v1/work-location-types', ['name' => 'Mine', 'key' => 'mine']);
        $this->assertProblem(403, 'forbidden');
        $this->api('PATCH', '/api/v1/work-location-types/' . $active->getId(), ['name' => 'Changed']);
        $this->assertProblem(403, 'forbidden');

        $this->em->clear();
        self::assertNotSame('Changed', $this->em->find(WorkLocationType::class, $active->getId())->getName());
    }

    public function testValidationAndDuplicates(): void
    {
        $existing = $this->factory->workLocationType('taken_key');
        $this->actAs($this->factory->admin());

        $body = $this->api('POST', '/api/v1/work-location-types', ['name' => ' ', 'key' => 'Has Spaces', 'icon' => '<i onclick>']);
        $this->assertProblem(422, 'validation_failed');
        $this->assertViolation($body, 'name');
        $this->assertViolation($body, 'key');
        $this->assertViolation($body, 'icon');

        $body = $this->api('POST', '/api/v1/work-location-types', ['name' => 'Newline', 'key' => "home\n", 'icon' => "fa-solid fa-house\n"]);
        $this->assertProblem(422, 'validation_failed');
        $this->assertViolation($body, 'key');
        $this->assertViolation($body, 'icon');

        $body = $this->api('POST', '/api/v1/work-location-types', ['name' => 'Another', 'key' => 'taken_key']);
        $this->assertProblem(409, 'duplicate');
        $this->assertViolation($body, 'key', 'duplicate');

        $this->api('PATCH', '/api/v1/work-location-types/' . $existing->getId(), ['name' => $existing->getName()]);
        $this->assertStatus(200);
        $this->api('PATCH', '/api/v1/work-location-types/999999', ['name' => 'x']);
        $this->assertProblem(404, 'not_found');
    }

    public function testLegacyValuesDoNotBlockChangesOfOtherFields(): void
    {
        $type = $this->factory->workLocationType('Legacy Key', icon: 'fa-solid fa-house fa-2x');
        $type->setIcon('fa-solid fa-house!');
        $this->em->flush();
        $this->actAs($this->factory->admin());

        $body = $this->api('PATCH', '/api/v1/work-location-types/' . $type->getId(), ['name' => 'Renamed']);
        $this->assertStatus(200);
        self::assertSame('Legacy Key', $body['data']['key']);
        self::assertSame('fa-solid fa-house!', $body['data']['icon']);
    }
}
