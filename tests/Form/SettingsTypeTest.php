<?php

namespace App\Tests\Form;

use App\Entity\CrossYearQuota;
use App\Entity\ExternalAccess;
use App\Entity\Settings;
use App\Form\SettingsType;
use App\Tests\Support\DatabaseTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;

final class SettingsTypeTest extends DatabaseTestCase
{
    public function testMapsAllSettings(): void
    {
        $settings = new Settings();
        $form     = $this->form($settings);

        $form->submit($this->valid([
            'usersAreAllowedToChangeTimeEntries' => '1',
            'apiAccess'                          => 'admins',
            'mcpAccess'                          => 'all',
            'crossYearQuota'                     => 'end_year',
        ]));

        self::assertTrue($form->isValid(), (string) $form->getErrors(true));
        self::assertSame(30, $settings->getAutoPauseAfterSixHours());
        self::assertSame(45, $settings->getAutoPauseAfterNineHours());
        self::assertTrue($settings->isUsersAreAllowedToChangeTimeEntries());
        self::assertSame(ExternalAccess::Admins, $settings->getApiAccess());
        self::assertSame(ExternalAccess::Everyone, $settings->getMcpAccess());
        self::assertSame(CrossYearQuota::EndYear, $settings->getCrossYearQuota());
    }

    public function testCrossYearQuotaChoicesAreTranslated(): void
    {
        $choices = $this->form(new Settings())->createView()['crossYearQuota']->vars['choices'];

        self::assertSame(
            ['per_day' => 'settings.cross_year_quota.per_day', 'start_year' => 'settings.cross_year_quota.start_year', 'end_year' => 'settings.cross_year_quota.end_year'],
            array_column(array_map(static fn($c) => ['value' => $c->value, 'label' => $c->label], $choices), 'label', 'value'),
        );
    }

    public function testUncheckedBoxesSwitchOff(): void
    {
        $settings = new Settings();
        $settings->setUsersAreAllowedToChangeTimeEntries(true);
        $form = $this->form($settings);

        $form->submit($this->valid());

        self::assertTrue($form->isValid());
        self::assertFalse($settings->isUsersAreAllowedToChangeTimeEntries());
    }

    public function testAccessChoicesAreTheTranslatedLevels(): void
    {
        $choices = $this->form(new Settings())->createView()['apiAccess']->vars['choices'];

        self::assertSame(
            ['disabled' => 'settings.external_access.disabled', 'admins' => 'settings.external_access.admins', 'all' => 'settings.external_access.all'],
            array_column(array_map(static fn($c) => ['value' => $c->value, 'label' => $c->label], $choices), 'label', 'value'),
        );
    }

    /**
     * @return iterable<string, array{array<string,string>, string}>
     */
    public static function invalidProvider(): iterable
    {
        yield 'negative pause'      => [['autoPauseAfterSixHours' => '-1'], 'autoPauseAfterSixHours'];
        yield 'empty pause'         => [['autoPauseAfterNineHours' => ''], 'autoPauseAfterNineHours'];
        yield 'pause over a day'    => [['autoPauseAfterSixHours' => '1441'], 'autoPauseAfterSixHours'];
        yield 'pause beyond INT'    => [['autoPauseAfterNineHours' => '3000000000'], 'autoPauseAfterNineHours'];
        yield 'not a number'        => [['autoPauseAfterSixHours' => 'thirty'], 'autoPauseAfterSixHours'];
        yield 'unknown access'      => [['apiAccess' => 'everyone'], 'apiAccess'];
        yield 'empty API access'    => [['apiAccess' => ''], 'apiAccess'];
        yield 'empty MCP access'    => [['mcpAccess' => ''], 'mcpAccess'];
        yield 'unknown year rule'   => [['crossYearQuota' => 'both_years'], 'crossYearQuota'];
        yield 'empty year rule'     => [['crossYearQuota' => ''], 'crossYearQuota'];
    }

    /**
     * @param array<string,string> $override
     */
    #[DataProvider('invalidProvider')]
    public function testInvalidInputIsAFieldError(array $override, string $field): void
    {
        $settings = new Settings();
        $settings->setAutoPauseAfterSixHours(20);
        $settings->setAutoPauseAfterNineHours(40);
        $settings->setApiAccess(ExternalAccess::Admins);
        $settings->setMcpAccess(ExternalAccess::Admins);
        $settings->setCrossYearQuota(CrossYearQuota::StartYear);
        $form = $this->form($settings);

        $form->submit($this->valid($override));

        self::assertFalse($form->get($field)->isValid());
        if (in_array($field, ['apiAccess', 'mcpAccess'], true)) {
            self::assertSame(ExternalAccess::Admins, $field === 'apiAccess' ? $settings->getApiAccess() : $settings->getMcpAccess(), 'the stored level is kept');
        }
        if ($field === 'crossYearQuota') {
            self::assertSame(CrossYearQuota::StartYear, $settings->getCrossYearQuota(), 'the stored choice is kept');
        }
    }

    public function testPausesOfAWholeDayAreAllowed(): void
    {
        $settings = new Settings();
        $form     = $this->form($settings);

        $form->submit($this->valid(['autoPauseAfterSixHours' => '1440', 'autoPauseAfterNineHours' => '1440']));

        self::assertTrue($form->isValid(), (string) $form->getErrors(true));
        self::assertSame(1440, $settings->getAutoPauseAfterSixHours());
        self::assertSame(1440, $settings->getAutoPauseAfterNineHours());
    }

    public function testLogoMustBeAnImage(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'logo');
        file_put_contents($path, "not an image\n");
        $form = $this->form(new Settings());

        $form->submit($this->valid(['logoFile' => new UploadedFile($path, 'logo.png', 'image/png', test: true)]));

        self::assertFalse($form->get('logoFile')->isValid());
        self::assertSame('settings.logo.invalid_type', $form->get('logoFile')->getErrors()[0]->getMessageTemplate());
        unlink($path);
    }

    /**
     * @param array<string,mixed> $override
     * @return array<string,mixed>
     */
    private function valid(array $override = []): array
    {
        return $override + [
            'autoPauseAfterSixHours'  => '30',
            'autoPauseAfterNineHours' => '45',
            'apiAccess'               => 'all',
            'mcpAccess'               => 'disabled',
            'crossYearQuota'          => 'per_day',
        ];
    }

    private function form(Settings $settings): FormInterface
    {
        return $this->service(FormFactoryInterface::class)->create(SettingsType::class, $settings, ['csrf_protection' => false]);
    }
}
