<?php

namespace App\Tests\Api;

use App\Entity\ResetPasswordRequest;
use App\Entity\User;
use App\Tests\Support\ApiTestCase;

final class UserApiTest extends ApiTestCase
{
    public function testRegularUserOnlySeesThemselves(): void
    {
        $me    = $this->actAs($this->factory->user());
        $other = $this->factory->user();

        $list = $this->api('GET', '/api/v1/users');
        $this->assertStatus(200);
        self::assertSame([$me->getId()], array_column($list['data'], 'id'));
        self::assertSame(['page' => 1, 'perPage' => 50, 'total' => 1], $list['meta']);

        $this->api('GET', '/api/v1/users/' . $me->getId());
        $this->assertStatus(200);

        $this->api('GET', '/api/v1/users/' . $other->getId());
        $this->assertProblem(404, 'not_found');
    }

    public function testAdminListsAllUsersPaginated(): void
    {
        $this->actAs($this->factory->admin());
        $this->factory->user(name: 'Aaron');
        $this->factory->user(name: 'Zoe');

        $page1 = $this->api('GET', '/api/v1/users?perPage=2&page=1');
        $page2 = $this->api('GET', '/api/v1/users?perPage=2&page=2');

        self::assertCount(2, $page1['data']);
        self::assertSame(3, $page1['meta']['total']);
        self::assertCount(1, $page2['data']);
        self::assertSame('Aaron', $page1['data'][0]['name']);
    }

    public function testInvalidPaginationIsRejected(): void
    {
        $this->actAs($this->factory->user());

        $body = $this->api('GET', '/api/v1/users?perPage=500');

        $this->assertProblem(422, 'validation_failed');
        $this->assertViolation($body, 'perPage');
    }

    public function testAdminCreatesUser(): void
    {
        $this->actAs($this->factory->admin());

        $body = $this->api('POST', '/api/v1/users', [
            'email' => 'anna@example.test', 'name' => 'Anna', 'dailyWorkMinutes' => 420, 'admin' => true, 'password' => 'secret123',
        ]);

        $this->assertStatus(201);
        self::assertSame('anna@example.test', $body['data']['email']);
        self::assertTrue($body['data']['admin']);
        self::assertContains('ROLE_ADMIN', $body['data']['roles']);
        self::assertSame(420, $body['data']['dailyWorkMinutes']);
        self::assertArrayNotHasKey('password', $body['data']);

        $user   = $this->em->getRepository(User::class)->find($body['data']['id']);
        $hasher = static::getContainer()->get('security.user_password_hasher');
        self::assertTrue($hasher->isPasswordValid($user, 'secret123'));
    }

    public function testCreateValidation(): void
    {
        $this->actAs($this->factory->admin());

        $body = $this->api('POST', '/api/v1/users', ['email' => 'not-an-email', 'name' => '', 'password' => 'short']);
        $this->assertProblem(422, 'validation_failed');
        $this->assertViolation($body, 'email');
        $this->assertViolation($body, 'name');
        $this->assertViolation($body, 'password');

        $body = $this->api('POST', '/api/v1/users', ['email' => 'ok@example.test', 'name' => 'Ok']);
        $this->assertProblem(422, 'validation_failed');
        $this->assertViolation($body, 'password');
    }

    public function testDuplicateEmailIsConflict(): void
    {
        $this->actAs($this->factory->admin());
        $this->factory->user('taken@example.test');

        $this->api('POST', '/api/v1/users', ['email' => 'taken@example.test', 'name' => 'X', 'password' => 'secret123']);

        $this->assertProblem(409, 'duplicate');
    }

    public function testMalformedJsonAndWrongContentType(): void
    {
        $this->actAs($this->factory->admin());
        $user = $this->factory->user();

        foreach (['POST' => '/api/v1/users', 'PATCH' => '/api/v1/users/' . $user->getId()] as $method => $uri) {
            $this->apiRaw($method, $uri, '{broken', 'application/json');
            $this->assertProblem(400, 'bad_request');

            foreach (['text/plain', 'application/x-www-form-urlencoded'] as $contentType) {
                $this->apiRaw($method, $uri, 'name=x', $contentType);
                $this->assertProblem(415, 'unsupported_media_type');
            }
        }
    }

    public function testPatchAcceptsMergePatchContentType(): void
    {
        $this->actAs($this->factory->admin());
        $user = $this->factory->user(name: 'Old');

        $body = $this->apiRaw('PATCH', '/api/v1/users/' . $user->getId(), '{"name": "New"}', 'application/merge-patch+json');

        $this->assertStatus(200);
        self::assertSame('New', $body['data']['name']);
    }

    public function testMultiBytePasswordOverTheHasherLimitIsRejected(): void
    {
        $this->actAs($this->factory->admin());

        $body = $this->api('POST', '/api/v1/users', ['email' => 'mb@example.test', 'name' => 'MB', 'password' => str_repeat('€', 2000)]);

        $this->assertProblem(422, 'validation_failed');
        $this->assertViolation($body, 'password');
    }

    public function testPasswordOfSpacesIsRejected(): void
    {
        $this->actAs($this->factory->admin());

        $body = $this->api('POST', '/api/v1/users', ['email' => 'spaces@example.test', 'name' => 'Spaces', 'password' => '        ']);

        $this->assertProblem(422, 'validation_failed');
        $this->assertViolation($body, 'password');
    }

    public function testPatchWithPasswordOverTheHasherLimitIsRejected(): void
    {
        $user = $this->factory->user();
        $hash = $user->getPassword();
        $this->actAs($this->factory->admin());

        $body = $this->api('PATCH', '/api/v1/users/' . $user->getId(), ['password' => str_repeat('€', 2000)]);

        $this->assertProblem(422, 'validation_failed');
        $this->assertViolation($body, 'password');
        self::assertSame($hash, $this->reload($user)->getPassword());
    }

    public function testAdminPatchesUser(): void
    {
        $this->actAs($this->factory->admin());
        $user = $this->factory->user(name: 'Old', dailyWorkMinutes: 480);

        $body = $this->api('PATCH', '/api/v1/users/' . $user->getId(), ['name' => 'New', 'dailyWorkMinutes' => 240]);

        $this->assertStatus(200);
        self::assertSame('New', $body['data']['name']);
        self::assertSame(240, $body['data']['dailyWorkMinutes']);
        self::assertSame($user->getEmail(), $body['data']['email']);
        self::assertFalse($body['data']['admin']);
    }

    public function testAdminSetsAndClearsTheBalanceStartAndOpeningBalance(): void
    {
        $this->actAs($this->factory->admin());

        $body = $this->api('POST', '/api/v1/users', [
            'email' => 'carla@example.test', 'name' => 'Carla', 'password' => 'secret123',
            'balanceStartDate' => '2030-04-01', 'openingBalanceMinutes' => -750,
        ]);

        $this->assertStatus(201);
        self::assertSame('2030-04-01', $body['data']['balanceStartDate']);
        self::assertSame(-750, $body['data']['openingBalanceMinutes']);
        $id = $body['data']['id'];

        // Merge patch: other fields keep both values
        $body = $this->api('PATCH', '/api/v1/users/' . $id, ['name' => 'Carla C.']);
        self::assertSame('2030-04-01', $body['data']['balanceStartDate']);
        self::assertSame(-750, $body['data']['openingBalanceMinutes']);

        $body = $this->api('PATCH', '/api/v1/users/' . $id, ['balanceStartDate' => null, 'openingBalanceMinutes' => 0]);
        $this->assertStatus(200);
        self::assertNull($body['data']['balanceStartDate']);
        self::assertSame(0, $body['data']['openingBalanceMinutes']);
        $user = $this->em->getRepository(User::class)->find($id);
        self::assertNull($this->reload($user)->getBalanceStartDate());
    }

    public function testBalanceFieldsAreValidated(): void
    {
        $this->actAs($this->factory->admin());
        $user = $this->factory->user();

        // Not a date, or a typo far outside any plausible balance (it would make every balance walk through centuries)
        foreach (['2030-02-30', '', '01.04.2030', 'abc', '0202-04-01', '1969-12-31', '3000-01-01'] as $date) {
            $body = $this->api('PATCH', '/api/v1/users/' . $user->getId(), ['balanceStartDate' => $date]);
            $this->assertProblem(422, 'validation_failed');
            $this->assertViolation($body, 'balanceStartDate');
            self::assertCount(1, $body['violations'], 'one violation for ' . var_export($date, true));
        }
        $body = $this->api('PATCH', '/api/v1/users/' . $user->getId(), ['balanceStartDate' => '0202-04-01']);
        self::assertStringContainsString('2999-12-31', $body['violations'][0]['message']);

        $body = $this->api('PATCH', '/api/v1/users/' . $user->getId(), ['openingBalanceMinutes' => 600_001]);
        $this->assertProblem(422, 'validation_failed');
        $this->assertViolation($body, 'openingBalanceMinutes');
        self::assertSame(0, $this->reload($user)->getOpeningBalanceMinutes());
    }

    public function testBalanceFieldBoundsAreAccepted(): void
    {
        $this->actAs($this->factory->admin());
        $user = $this->factory->user();

        $this->api('PATCH', '/api/v1/users/' . $user->getId(), ['balanceStartDate' => '1970-01-01', 'openingBalanceMinutes' => -600_000]);
        $this->assertStatus(200);
        self::assertSame('1970-01-01', $this->reload($user)->getBalanceStartDate()?->format('Y-m-d'));
        self::assertSame(-600_000, $this->reload($user)->getOpeningBalanceMinutes());

        $this->api('PATCH', '/api/v1/users/' . $user->getId(), ['balanceStartDate' => '2999-12-31', 'openingBalanceMinutes' => 600_000]);
        $this->assertStatus(200);
        self::assertSame('2999-12-31', $this->reload($user)->getBalanceStartDate()?->format('Y-m-d'));
        self::assertSame(600_000, $this->reload($user)->getOpeningBalanceMinutes());
    }

    public function testPatchTypeErrorsAreViolations(): void
    {
        $this->actAs($this->factory->admin());
        $user = $this->factory->user();

        $body = $this->api('PATCH', '/api/v1/users/' . $user->getId(), ['dailyWorkMinutes' => 'eight hours']);

        $this->assertProblem(422, 'validation_failed');
        $this->assertViolation($body, 'dailyWorkMinutes', 'invalid');
    }

    public function testDeleteUserWithPendingPasswordReset(): void
    {
        $user   = $this->factory->user();
        $userId = $user->getId();
        $this->factory->save(new ResetPasswordRequest($user, new \DateTimeImmutable('+1 hour'), 'selector1234567890ab', 'hashed-token'));
        $this->actAs($this->factory->admin());

        $this->api('DELETE', '/api/v1/users/' . $userId);

        $this->assertStatus(204);
        $this->em->clear();
        self::assertNull($this->em->find(User::class, $userId));
        self::assertSame([], $this->em->getRepository(ResetPasswordRequest::class)->findBy(['user' => $userId]));
    }

    public function testAdminCannotDemoteOrDeleteThemselves(): void
    {
        $admin = $this->actAs($this->factory->admin());

        $this->api('PATCH', '/api/v1/users/' . $admin->getId(), ['admin' => false]);
        $this->assertProblem(409, 'cannot_demote_self');

        $this->api('DELETE', '/api/v1/users/' . $admin->getId());
        $this->assertProblem(409, 'cannot_delete_self');
    }

    public function testAdminDeletesUserButNotWhileReferenced(): void
    {
        $this->actAs($this->factory->admin());
        $free = $this->factory->user();
        $busy = $this->factory->user();
        $this->factory->timeEntry($busy, '2026-11-02 08:00', '2026-11-02 12:00');

        $this->api('DELETE', '/api/v1/users/' . $free->getId());
        $this->assertStatus(204);

        $this->api('DELETE', '/api/v1/users/' . $busy->getId());
        $this->assertProblem(409, 'still_referenced');
    }

    public function testRegularUserCannotManageUsers(): void
    {
        $me = $this->actAs($this->factory->user());

        $this->api('POST', '/api/v1/users', ['email' => 'x@example.test', 'name' => 'X', 'password' => 'secret123']);
        $this->assertProblem(403, 'forbidden');

        $this->api('PATCH', '/api/v1/users/' . $me->getId(), ['admin' => true]);
        $this->assertProblem(403, 'forbidden');

        $this->api('DELETE', '/api/v1/users/' . $me->getId());
        $this->assertProblem(403, 'forbidden');
    }

    public function testAdminReadsAnotherUserAndUnknownUsersAreNotFound(): void
    {
        $user = $this->factory->user(name: 'Readable');
        $this->actAs($this->factory->admin());

        self::assertSame('Readable', $this->api('GET', '/api/v1/users/' . $user->getId())['data']['name']);

        $this->api('GET', '/api/v1/users/999999');
        $this->assertProblem(404, 'not_found');
        $this->api('PATCH', '/api/v1/users/999999', ['name' => 'X']);
        $this->assertProblem(404, 'not_found');
        $this->api('DELETE', '/api/v1/users/999999');
        $this->assertProblem(404, 'not_found');
    }

    public function testPatchValidationAndDuplicateEmail(): void
    {
        $this->actAs($this->factory->admin());
        $this->factory->user('taken@example.test');
        $user = $this->factory->user('mine@example.test');

        $body = $this->api('PATCH', '/api/v1/users/' . $user->getId(), ['email' => 'not-an-email', 'dailyWorkMinutes' => 1441]);
        $this->assertProblem(422, 'validation_failed');
        $this->assertViolation($body, 'email');
        $this->assertViolation($body, 'dailyWorkMinutes');

        $this->api('PATCH', '/api/v1/users/' . $user->getId(), ['email' => 'taken@example.test']);
        $this->assertProblem(409, 'duplicate');

        self::assertSame('mine@example.test', $this->reload($user)->getEmail());
    }
}
