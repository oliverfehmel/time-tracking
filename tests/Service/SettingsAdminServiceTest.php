<?php

namespace App\Tests\Service;

use App\Api\Dto\SettingsInput;
use App\Entity\CrossYearQuota;
use App\Entity\ExternalAccess;
use App\Entity\Settings;
use App\Service\AccessChannel;
use App\Service\DomainRuleViolation;
use App\Service\SettingsAdminService;
use App\Tests\Support\DatabaseTestCase;
use App\Tests\Support\RemovesBrandingFiles;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Validator\Exception\ValidationFailedException;

final class SettingsAdminServiceTest extends DatabaseTestCase
{
    use RemovesBrandingFiles;

    public function testUpdateStoresAllValues(): void
    {
        $this->factory->settings();
        $input                                     = new SettingsInput();
        $input->autoPauseAfterSixHours             = 30;
        $input->autoPauseAfterNineHours            = 45;
        $input->usersAreAllowedToChangeTimeEntries = false;
        $input->halfDaysEnabled                    = true;
        $input->overtimeCarryOver                  = true;
        $input->crossYearQuota                     = CrossYearQuota::EndYear;
        $input->apiAccess                          = ExternalAccess::Admins;
        $input->mcpAccess                          = ExternalAccess::Everyone;

        $this->service(SettingsAdminService::class)->update($input, AccessChannel::Api);

        $this->em->clear();
        $stored = $this->stored();
        self::assertSame(30, $stored->getAutoPauseAfterSixHours());
        self::assertSame(45, $stored->getAutoPauseAfterNineHours());
        self::assertFalse($stored->isUsersAreAllowedToChangeTimeEntries());
        self::assertTrue($stored->isHalfDaysEnabled());
        self::assertTrue($stored->isOvertimeCarryOver());
        self::assertSame(CrossYearQuota::EndYear, $stored->getCrossYearQuota());
        self::assertSame(ExternalAccess::Admins, $stored->getApiAccess());
        self::assertSame(ExternalAccess::Everyone, $stored->getMcpAccess());
    }

    /**
     * @return iterable<string, array{AccessChannel, string, string}>
     */
    public static function lockOuts(): iterable
    {
        yield 'REST API through the API' => [AccessChannel::Api, 'apiAccess', 'apiAccess'];
        yield 'MCP through MCP'          => [AccessChannel::Mcp, 'mcpAccess', 'mcpAccess'];
    }

    #[DataProvider('lockOuts')]
    public function testTheAccessPathInUseCannotBeDisabled(AccessChannel $via, string $field, string $propertyPath): void
    {
        $this->factory->settings(['apiAccess' => ExternalAccess::Everyone, 'mcpAccess' => ExternalAccess::Everyone, 'autoPauseAfterSixHours' => 0]);
        $input                         = SettingsInput::fromSettings($this->stored());
        $input->{$field}               = ExternalAccess::Disabled;
        $input->autoPauseAfterSixHours = 30;

        try {
            $this->service(SettingsAdminService::class)->update($input, $via);
            self::fail('No violation');
        } catch (DomainRuleViolation $violation) {
            self::assertSame('would_lock_out', $violation->rule);
            self::assertSame(409, $violation->status);
            self::assertSame($propertyPath, $violation->propertyPath);
        }

        $this->em->clear();
        self::assertSame(0, $this->stored()->getAutoPauseAfterSixHours());
    }

    public function testTheOtherAccessPathCanBeDisabled(): void
    {
        $this->factory->settings(['apiAccess' => ExternalAccess::Everyone, 'mcpAccess' => ExternalAccess::Everyone]);
        $input            = SettingsInput::fromSettings($this->stored());
        $input->apiAccess = ExternalAccess::Disabled;

        $this->service(SettingsAdminService::class)->update($input, AccessChannel::Mcp);

        self::assertSame(ExternalAccess::Disabled, $this->stored()->getApiAccess());
    }

    public function testReplaceLogoStoresTheImageAndItsUrl(): void
    {
        $service  = $this->service(SettingsAdminService::class);
        $settings = $service->replaceLogo(self::png(), 'Company Logo.png');

        self::assertMatchesRegularExpression('/^logo-company-logo-[0-9a-f]+\.png$/', (string) $settings->getLogoFilename());
        self::assertNotNull($settings->getFaviconVersion());
        self::assertFileExists(self::brandingDir() . '/public/uploads/branding/' . $settings->getLogoFilename());
        // Without a request: the host of DEFAULT_URI
        self::assertMatchesRegularExpression('#^https?://[^/]+/uploads/branding/' . preg_quote((string) $settings->getLogoFilename(), '#') . '$#', (string) $service->logoUrl($settings));

        $this->em->clear();
        self::assertSame($settings->getLogoFilename(), $this->stored()->getLogoFilename());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function notALogo(): iterable
    {
        yield 'text'  => ['just text'];
        yield 'empty' => [''];
    }

    #[DataProvider('notALogo')]
    public function testOnlyImagesAreAccepted(string $content): void
    {
        $this->factory->settings();

        try {
            $this->service(SettingsAdminService::class)->replaceLogo($content, 'notes.txt');
            self::fail('No violation');
        } catch (ValidationFailedException $e) {
            self::assertSame('logo', $e->getViolations()[0]->getPropertyPath());
        }

        $this->em->clear();
        self::assertNull($this->stored()->getLogoFilename());
    }

    public function testAnUnreadableImageIsARuleViolation(): void
    {
        $this->expectException(DomainRuleViolation::class);

        $this->service(SettingsAdminService::class)->replaceLogo(substr(self::png(), 0, 60), 'broken.png');
    }

    public function testWithoutLogoThereIsNoUrl(): void
    {
        $service = $this->service(SettingsAdminService::class);

        self::assertNull($service->logoUrl(new Settings()));
    }

    public static function png(): string
    {
        $image = imagecreatetruecolor(64, 32);
        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }

    private static function brandingDir(): string
    {
        return static::getContainer()->getParameter('kernel.cache_dir') . '/branding';
    }

    private function stored(): Settings
    {
        return $this->em->getRepository(Settings::class)->findOneBy([]);
    }
}
