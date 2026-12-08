<?php

namespace App\Tests\Mcp;

use App\Entity\CrossYearQuota;
use App\Entity\ExternalAccess;
use App\Entity\Settings;
use App\Tests\Service\SettingsAdminServiceTest;
use App\Tests\Support\McpTestCase;
use App\Tests\Support\RemovesBrandingFiles;

/**
 * Settings and logo through MCP (admins only).
 */
final class AdminSettingsToolsTest extends McpTestCase
{
    use RemovesBrandingFiles;

    public function testAdminReadsAndChangesSettings(): void
    {
        $this->factory->settings(['autoPauseAfterSixHours' => 30, 'apiAccess' => ExternalAccess::Everyone]);
        $this->actAs($this->factory->admin());

        $settings = $this->callTool('admin_get_settings')['settings'];
        self::assertSame(30, $settings['autoPauseAfterSixHours']);
        self::assertSame('all', $settings['mcpAccess'], 'switched on for the tests');
        self::assertFalse($settings['overtimeCarryOver']);
        self::assertSame('per_day', $settings['crossYearQuota']);
        self::assertNull($settings['logoUrl']);

        $changed = $this->callTool('admin_update_settings', ['halfDaysEnabled' => true, 'apiAccess' => 'disabled', 'mcpAccess' => 'admins', 'usersAreAllowedToChangeTimeEntries' => false, 'overtimeCarryOver' => true, 'crossYearQuota' => 'start_year'])['settings'];
        self::assertTrue($changed['halfDaysEnabled']);
        self::assertTrue($changed['overtimeCarryOver']);
        self::assertSame('start_year', $changed['crossYearQuota']);
        self::assertSame('disabled', $changed['apiAccess'], 'the REST API may be switched off from MCP');
        self::assertSame('admins', $changed['mcpAccess']);
        self::assertFalse($changed['usersAreAllowedToChangeTimeEntries']);
        self::assertSame(30, $changed['autoPauseAfterSixHours'], 'unchanged');

        $this->em->clear();
        self::assertSame(ExternalAccess::Admins, $this->stored()->getMcpAccess());
        self::assertTrue($this->stored()->isOvertimeCarryOver());
        self::assertSame(CrossYearQuota::StartYear, $this->stored()->getCrossYearQuota());
    }

    public function testRulesAreToolErrors(): void
    {
        $this->factory->settings(['autoPauseAfterSixHours' => 30]);
        $this->actAs($this->factory->admin());

        self::assertStringContainsString('(would_lock_out)', $this->toolError('admin_update_settings', ['mcpAccess' => 'disabled', 'autoPauseAfterSixHours' => 0]));
        // Values outside the input schema are refused before the tool runs
        foreach ([['autoPauseAfterNineHours' => 2000], ['apiAccess' => 'nobody'], ['crossYearQuota' => 'both_years']] as $arguments) {
            $response = $this->rpc('tools/call', ['name' => 'admin_update_settings', 'arguments' => $arguments]);
            self::assertStringContainsString((string) array_key_first($arguments), $response['error']['message']);
        }

        $this->em->clear();
        self::assertSame(30, $this->stored()->getAutoPauseAfterSixHours());
        self::assertSame(ExternalAccess::Everyone, $this->stored()->getMcpAccess());
    }

    public function testUploadLogo(): void
    {
        $this->actAs($this->factory->admin());

        $settings = $this->callTool('admin_upload_logo', ['content' => 'data:image/png;base64,' . base64_encode(SettingsAdminServiceTest::png()), 'filename' => 'Firma.png'])['settings'];

        self::assertMatchesRegularExpression('#^http://localhost/uploads/branding/logo-firma-[0-9a-f]+\.png$#', $settings['logoUrl']);
        $this->em->clear();
        self::assertSame(basename($settings['logoUrl']), $this->stored()->getLogoFilename());
        self::assertFileExists(static::getContainer()->getParameter('kernel.cache_dir') . '/branding/public/uploads/branding/' . basename($settings['logoUrl']));
    }

    public function testInvalidLogosAreToolErrors(): void
    {
        $this->actAs($this->factory->admin());

        self::assertStringContainsString('Base64', $this->toolError('admin_upload_logo', ['content' => 'not base64 at all!']));
        self::assertStringContainsString('logo:', $this->toolError('admin_upload_logo', ['content' => base64_encode('just text')]));
        self::assertStringContainsString('(logo_svg_unsupported)', $this->toolError('admin_upload_logo', [
            'content' => base64_encode('<svg xmlns="http://www.w3.org/2000/svg"><image href="https://example.com/x.png"/><rect width="1" height="1"/></svg>'),
        ]));

        $this->em->clear();
        self::assertNull($this->stored()->getLogoFilename());
    }

    private function stored(): Settings
    {
        return $this->em->getRepository(Settings::class)->findOneBy([]);
    }
}
