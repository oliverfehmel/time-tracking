<?php

namespace App\Tests\Security;

use App\Tests\Support\ApiTestCase;

/**
 * 401 and 403 responses of the `api` firewall: RFC 9457 problems with a Bearer challenge.
 */
final class ApiSecurityResponderTest extends ApiTestCase
{
    public function testMissingTokenGetsAChallengeWithoutError(): void
    {
        $this->api('GET', '/api/v1/me', headers: ['Accept-Language' => 'en']);

        $body = $this->assertProblem(401, 'unauthorized');
        self::assertSame(['type' => 'about:blank', 'title' => 'Unauthorized', 'status' => 401, 'code' => 'unauthorized', 'detail' => 'A valid API token is required.'], $body);
        self::assertSame('Bearer realm="time-tracking"', $this->lastResponse()->headers->get('WWW-Authenticate'));
    }

    public function testInvalidTokenGetsAnInvalidTokenChallenge(): void
    {
        $this->withToken('tt_' . str_repeat('0', 64));

        $this->api('GET', '/api/v1/me', headers: ['Accept-Language' => 'de']);

        $body = $this->assertProblem(401, 'unauthorized');
        self::assertSame('Ein gültiges API-Token ist erforderlich.', $body['detail']);
        self::assertSame('Bearer realm="time-tracking", error="invalid_token"', $this->lastResponse()->headers->get('WWW-Authenticate'));
    }

    public function testAccessDeniedIsAForbiddenProblemWithoutChallenge(): void
    {
        $this->actAs($this->factory->user());

        $this->api('POST', '/api/v1/users', ['email' => 'new@example.test', 'name' => 'New', 'password' => 'secret123'], ['Accept-Language' => 'en']);

        $body = $this->assertProblem(403, 'forbidden');
        self::assertSame('You are not allowed to do this.', $body['detail']);
        self::assertFalse($this->lastResponse()->headers->has('WWW-Authenticate'));
    }
}
