<?php

namespace App\Tests\Api;

use App\Entity\CrossYearQuota;
use App\Entity\ExternalAccess;
use App\Entity\Settings;
use App\Form\SettingsType;
use App\Tests\Service\SettingsAdminServiceTest;
use App\Tests\Support\ApiTestCase;
use App\Tests\Support\RemovesBrandingFiles;

final class SettingsApiTest extends ApiTestCase
{
    use RemovesBrandingFiles;

    public function testAdminReadsAndChangesSettings(): void
    {
        $this->factory->settings(['autoPauseAfterSixHours' => 30, 'halfDaysEnabled' => false, 'mcpAccess' => ExternalAccess::Disabled]);
        $this->actAs($this->factory->admin());

        $body = $this->api('GET', '/api/v1/settings');
        $this->assertStatus(200);
        self::assertSame(30, $body['data']['autoPauseAfterSixHours']);
        self::assertSame('all', $body['data']['apiAccess']);
        self::assertSame('disabled', $body['data']['mcpAccess']);
        self::assertFalse($body['data']['overtimeCarryOver']);
        self::assertSame('per_day', $body['data']['crossYearQuota']);
        self::assertNull($body['data']['logoUrl']);

        $body = $this->api('PATCH', '/api/v1/settings', ['halfDaysEnabled' => true, 'mcpAccess' => 'admins', 'autoPauseAfterNineHours' => 45, 'overtimeCarryOver' => true, 'crossYearQuota' => 'end_year']);
        $this->assertStatus(200);
        self::assertTrue($body['data']['halfDaysEnabled']);
        self::assertTrue($body['data']['overtimeCarryOver']);
        self::assertSame('end_year', $body['data']['crossYearQuota']);
        self::assertSame('admins', $body['data']['mcpAccess']);
        self::assertSame(45, $body['data']['autoPauseAfterNineHours']);
        self::assertSame(30, $body['data']['autoPauseAfterSixHours'], 'unchanged');

        $this->em->clear();
        $stored = $this->em->getRepository(Settings::class)->findOneBy([]);
        self::assertTrue($stored->isHalfDaysEnabled());
        self::assertTrue($stored->isOvertimeCarryOver());
        self::assertSame(CrossYearQuota::EndYear, $stored->getCrossYearQuota());
        self::assertSame(ExternalAccess::Admins, $stored->getMcpAccess());
    }

    public function testRegularUsersCannotReadOrChangeSettings(): void
    {
        $this->actAs($this->factory->user());

        $this->api('GET', '/api/v1/settings');
        $this->assertProblem(403, 'forbidden');
        $this->api('PATCH', '/api/v1/settings', ['halfDaysEnabled' => true]);
        $this->assertProblem(403, 'forbidden');
        $this->apiRaw('PUT', '/api/v1/settings/logo', SettingsAdminServiceTest::png(), 'image/png');
        $this->assertProblem(403, 'forbidden');
    }

    public function testTheApiCannotDisableItself(): void
    {
        $this->factory->settings(['autoPauseAfterSixHours' => 30]);
        $this->actAs($this->factory->admin());

        $body = $this->api('PATCH', '/api/v1/settings', ['apiAccess' => 'disabled', 'autoPauseAfterSixHours' => 0]);
        $this->assertProblem(409, 'would_lock_out');
        $this->assertViolation($body, 'apiAccess', 'would_lock_out');

        $this->em->clear();
        self::assertSame(30, $this->em->getRepository(Settings::class)->findOneBy([])->getAutoPauseAfterSixHours());

        // Disabling the MCP server through the API is fine
        $this->api('PATCH', '/api/v1/settings', ['mcpAccess' => 'disabled']);
        $this->assertStatus(200);
    }

    public function testValidation(): void
    {
        $this->actAs($this->factory->admin());

        $body = $this->api('PATCH', '/api/v1/settings', ['autoPauseAfterSixHours' => -1, 'autoPauseAfterNineHours' => 1441]);
        $this->assertProblem(422, 'validation_failed');
        $this->assertViolation($body, 'autoPauseAfterSixHours');
        $this->assertViolation($body, 'autoPauseAfterNineHours');

        $body = $this->api('PATCH', '/api/v1/settings', ['mcpAccess' => 'nobody']);
        $this->assertProblem(422, 'validation_failed');
        $this->assertViolation($body, 'mcpAccess');

        $body = $this->api('PATCH', '/api/v1/settings', ['crossYearQuota' => 'both_years']);
        $this->assertProblem(422, 'validation_failed');
        $this->assertViolation($body, 'crossYearQuota');
    }

    public function testUploadLogo(): void
    {
        $this->actAs($this->factory->admin());

        $body = $this->apiRaw('PUT', '/api/v1/settings/logo', '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 10 10"><script>alert(1)</script><rect width="10" height="10"/></svg>', 'image/svg+xml');
        $this->assertStatus(200);
        self::assertMatchesRegularExpression('#^http://localhost/uploads/branding/logo-logo-[0-9a-f]+\.svg$#', $body['data']['logoUrl']);

        $file   = basename($body['data']['logoUrl']);
        $stored = (string) file_get_contents(static::getContainer()->getParameter('kernel.cache_dir') . '/branding/public/uploads/branding/' . $file);
        self::assertStringContainsString('<rect', $stored);
        self::assertStringNotContainsString('<script', $stored);

        self::assertSame($body['data']['logoUrl'], $this->api('GET', '/api/v1/settings')['data']['logoUrl']);
    }

    public function testInvalidLogosAreRejected(): void
    {
        $this->actAs($this->factory->admin());

        $body = $this->apiRaw('PUT', '/api/v1/settings/logo', 'just text', 'image/png');
        $this->assertProblem(422, 'validation_failed');
        $this->assertViolation($body, 'logo');

        $this->apiRaw('PUT', '/api/v1/settings/logo', '<svg xmlns="http://www.w3.org/2000/svg"><image href="https://example.com/x.png"/><rect width="1" height="1"/></svg>', 'image/svg+xml');
        $this->assertProblem(422, 'logo_svg_unsupported');

        // A body beyond the limit is rejected as too large (the controller reads only one byte more than allowed)
        $body = $this->apiRaw('PUT', '/api/v1/settings/logo', SettingsAdminServiceTest::png() . str_repeat("\0", SettingsType::MAX_LOGO_BYTES), 'image/png');
        $this->assertProblem(422, 'validation_failed');
        $this->assertViolation($body, 'logo');

        $this->em->clear();
        self::assertNull($this->em->getRepository(Settings::class)->findOneBy([])?->getLogoFilename());
    }
}
