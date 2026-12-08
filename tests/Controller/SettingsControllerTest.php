<?php

namespace App\Tests\Controller;

use App\Entity\CrossYearQuota;
use App\Entity\ExternalAccess;
use App\Entity\Settings;
use App\Repository\SettingsRepository;
use App\Service\BrandingManager;
use App\Service\SvgSanitizer;
use App\Tests\Support\FunctionalTestCase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\String\Slugger\SluggerInterface;

final class SettingsControllerTest extends FunctionalTestCase
{
    private ?string $projectDir = null;

    protected function tearDown(): void
    {
        if ($this->projectDir !== null) {
            (new Filesystem())->remove($this->projectDir);
        }

        parent::tearDown();
    }

    public function testSaveAllSettings(): void
    {
        $this->factory->settings([
            'autoPauseAfterSixHours'             => 30,
            'autoPauseAfterNineHours'            => 45,
            'usersAreAllowedToChangeTimeEntries' => false,
            'halfDaysEnabled'                    => false,
            'overtimeCarryOver'                  => false,
            'crossYearQuota'                     => CrossYearQuota::PerDay,
            'apiAccess'                          => ExternalAccess::Everyone,
            'mcpAccess'                          => ExternalAccess::Disabled,
        ]);
        $this->loginAs($this->factory->admin());

        $crawler = $this->client->request('GET', '/settings');
        $form    = $crawler->filter('form[name="settings"]')->form([
            'settings[autoPauseAfterSixHours]'  => '20',
            'settings[autoPauseAfterNineHours]' => '50',
            'settings[apiAccess]'               => ExternalAccess::Admins->value,
            'settings[mcpAccess]'               => ExternalAccess::Everyone->value,
            'settings[crossYearQuota]'          => CrossYearQuota::StartYear->value,
        ]);
        $form['settings[usersAreAllowedToChangeTimeEntries]']->tick();
        $form['settings[halfDaysEnabled]']->tick();
        $form['settings[overtimeCarryOver]']->tick();
        $this->client->submit($form);

        self::assertResponseRedirects('/settings');
        $settings = $this->storedSettings();
        self::assertSame(20, $settings->getAutoPauseAfterSixHours());
        self::assertSame(50, $settings->getAutoPauseAfterNineHours());
        self::assertTrue($settings->isUsersAreAllowedToChangeTimeEntries());
        self::assertTrue($settings->isHalfDaysEnabled());
        self::assertTrue($settings->isOvertimeCarryOver());
        self::assertSame(CrossYearQuota::StartYear, $settings->getCrossYearQuota());
        self::assertSame(ExternalAccess::Admins, $settings->getApiAccess());
        self::assertSame(ExternalAccess::Everyone, $settings->getMcpAccess());
        self::assertNull($settings->getLogoFilename());
    }

    public function testPauseMinutesMustNotBeNegative(): void
    {
        $this->factory->settings(['autoPauseAfterSixHours' => 30]);
        $this->loginAs($this->factory->admin());

        $crawler = $this->client->request('GET', '/settings');
        $this->client->submit($crawler->filter('form[name="settings"]')->form(['settings[autoPauseAfterSixHours]' => '-5']));

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorExists('#settings_autoPauseAfterSixHours.is-invalid');
        self::assertSame(30, $this->storedSettings()->getAutoPauseAfterSixHours());
    }

    public function testPauseMinutesAboveADayAreAFieldError(): void
    {
        $this->factory->settings(['autoPauseAfterSixHours' => 30]);
        $this->loginAs($this->factory->admin());

        $crawler = $this->client->request('GET', '/settings');
        $this->client->submit($crawler->filter('form[name="settings"]')->form(['settings[autoPauseAfterSixHours]' => '3000000000']));

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorExists('#settings_autoPauseAfterSixHours.is-invalid');
        self::assertSame(30, $this->storedSettings()->getAutoPauseAfterSixHours());
    }

    public function testEmptyPauseMinutesAreAFieldError(): void
    {
        $this->factory->settings(['autoPauseAfterNineHours' => 45]);
        $this->loginAs($this->factory->admin());

        $crawler = $this->client->request('GET', '/settings');
        $this->client->submit($crawler->filter('form[name="settings"]')->form(['settings[autoPauseAfterNineHours]' => '']));

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorExists('#settings_autoPauseAfterNineHours.is-invalid');
        self::assertSame(45, $this->storedSettings()->getAutoPauseAfterNineHours());
    }

    public function testEmptyAccessLevelIsAFieldError(): void
    {
        $this->factory->settings(['mcpAccess' => ExternalAccess::Admins]);
        $this->loginAs($this->factory->admin());

        $crawler = $this->client->request('GET', '/settings');
        $form    = $crawler->filter('form[name="settings"]')->form()->disableValidation();
        $this->client->submit($form, ['settings[mcpAccess]' => '']);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorExists('#settings_mcpAccess.is-invalid');
        self::assertSame(ExternalAccess::Admins, $this->storedSettings()->getMcpAccess());
    }

    public function testUploadSvgLogo(): void
    {
        $this->useTemporaryBrandingDirectory();
        $this->loginAs($this->factory->admin());

        $crawler = $this->client->request('GET', '/settings');
        $form    = $crawler->filter('form[name="settings"]')->form();
        $form['settings[logoFile]']->upload($this->file('company.svg', '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 10 10"><script>alert(1)</script><rect width="10" height="10"/></svg>'));
        $this->client->submit($form);

        self::assertResponseRedirects('/settings');
        $settings = $this->storedSettings();
        self::assertMatchesRegularExpression('/^logo-company-[0-9a-f]+\.svg$/', (string) $settings->getLogoFilename());
        self::assertNotNull($settings->getFaviconVersion());
        $stored = (string) file_get_contents($this->projectDir . '/public/uploads/branding/' . $settings->getLogoFilename());
        self::assertStringContainsString('<rect', $stored);
        self::assertStringNotContainsString('<script', $stored);
        self::assertFileExists($this->projectDir . '/public/favicon/favicon.svg');
    }

    public function testLogoMustBeAnImage(): void
    {
        $this->useTemporaryBrandingDirectory();
        $this->loginAs($this->factory->admin());

        $crawler = $this->client->request('GET', '/settings');
        $form    = $crawler->filter('form[name="settings"]')->form();
        $form['settings[logoFile]']->upload($this->file('notes.txt', 'just text'));
        $this->client->submit($form);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorExists('#settings_logoFile.is-invalid');
        self::assertNull($this->storedSettings()->getLogoFilename());
        // A rejected file is not stored either (guards against uploading before validation)
        self::assertDirectoryDoesNotExist($this->projectDir . '/public/uploads/branding');
    }

    /**
     * Files that pass the type check (the content starts like an SVG or a PNG) but cannot be processed.
     *
     * @return iterable<string, array{string, string, string}>
     */
    public static function brokenLogos(): iterable
    {
        $unreadable  = 'konnte nicht als Bild gelesen werden';
        $unsupported = 'lässt sich nicht sicher übernehmen';

        yield 'SVG that is not well-formed' => ['broken.svg', '<svg xmlns="http://www.w3.org/2000/svg"><rect></svg>', $unreadable];
        yield 'PNG cut off after the header' => ['broken.png', substr(self::png(64, 64), 0, 60), $unreadable];
        yield 'SVG with an embedded font'    => ['font.svg', '<svg xmlns="http://www.w3.org/2000/svg"><style>@font-face{src:url(data:font/woff2;base64,AAAA)}</style><rect width="1" height="1"/></svg>', $unsupported];
        yield 'SVG with nothing to draw'     => ['empty.svg', '<svg xmlns="http://www.w3.org/2000/svg"><defs><rect width="1" height="1"/></defs></svg>', $unsupported];
        yield 'SVG with a linked image'      => ['linked.svg', '<svg xmlns="http://www.w3.org/2000/svg"><image href="https://example.com/logo.png"/><rect width="1" height="1"/></svg>', $unsupported];
    }

    private static function png(int $width, int $height): string
    {
        $image = imagecreatetruecolor($width, $height);
        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }

    #[DataProvider('brokenLogos')]
    public function testBrokenLogoIsAFieldErrorAndNothingIsStored(string $name, string $content, string $message): void
    {
        $this->useTemporaryBrandingDirectory();
        $this->loginAs($this->factory->admin());

        $crawler = $this->client->request('GET', '/settings');
        $form    = $crawler->filter('form[name="settings"]')->form();
        $form['settings[logoFile]']->upload($this->file($name, $content));
        $this->client->submit($form);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorExists('#settings_logoFile.is-invalid');
        self::assertAnySelectorTextContains('.invalid-feedback', $message);
        self::assertNull($this->storedSettings()->getLogoFilename());
        self::assertSame([], glob($this->projectDir . '/public/uploads/branding/*') ?: []);
    }

    /**
     * An SVG favicon may be left over from an earlier SVG logo; it is only linked while the logo is an SVG.
     *
     * @return iterable<string, array{?string, int}>
     */
    public static function svgFavicons(): iterable
    {
        yield 'SVG logo' => ['logo-acme-1a2b.svg', 1];
        yield 'PNG logo' => ['logo-acme-1a2b.png', 0];
        yield 'no logo'  => [null, 0];
    }

    #[DataProvider('svgFavicons')]
    public function testSvgFaviconIsOnlyLinkedForAnSvgLogo(?string $logoFilename, int $links): void
    {
        $this->factory->settings()->setLogoFilename($logoFilename);
        static::getContainer()->get(EntityManagerInterface::class)->flush();

        $this->client->request('GET', '/login');

        self::assertResponseIsSuccessful();
        self::assertSelectorCount($links, 'link[rel="icon"][type="image/svg+xml"]');
        self::assertSelectorExists('link[rel="icon"][type="image/png"]');
    }

    /**
     * The settings as stored in the database (the request's entity manager may still hold unsaved form values).
     */
    private function storedSettings(): Settings
    {
        static::getContainer()->get(EntityManagerInterface::class)->clear();

        return static::getContainer()->get(SettingsRepository::class)->getOrCreate();
    }

    /**
     * Lets uploads land in a temporary project directory instead of the real public/ folder. The kernel must not
     * reboot between requests, otherwise the replaced service is gone.
     */
    private function useTemporaryBrandingDirectory(): void
    {
        $this->projectDir = sys_get_temp_dir() . '/tt-branding-' . bin2hex(random_bytes(4));
        $this->client->disableReboot();
        $container = static::getContainer();
        $container->set(BrandingManager::class, new BrandingManager($this->projectDir, $container->get(SluggerInterface::class), new SvgSanitizer()));
    }

    private function file(string $name, string $content): string
    {
        $dir = $this->projectDir . '/upload';
        (new Filesystem())->dumpFile($dir . '/' . $name, $content);

        return $dir . '/' . $name;
    }
}
