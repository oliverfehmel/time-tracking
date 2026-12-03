<?php

namespace App\Tests\Twig;

use App\Entity\Settings;
use App\Tests\Support\DatabaseTestCase;
use Symfony\Component\Translation\LocaleSwitcher;
use Twig\Environment;

/**
 * Templates read the global settings (branding, feature toggles) through the `settings` variable, and format day
 * counts with `|days` in the request's language. (The filter itself: {@see AppExtensionTest}.)
 */
final class AppExtensionGlobalsTest extends DatabaseTestCase
{
    public function testTemplatesSeeTheStoredSettings(): void
    {
        $this->factory->settings(['halfDaysEnabled' => true, 'autoPauseAfterSixHours' => 25]);

        $html = $this->render('{{ settings.halfDaysEnabled ? "on" : "off" }} {{ settings.autoPauseAfterSixHours }}');

        self::assertSame('on 25', $html);
    }

    public function testSettingsAreCreatedWhenNoneAreStored(): void
    {
        $this->em->createQuery('DELETE FROM ' . Settings::class)->execute();

        self::assertSame('off', $this->render('{{ settings.halfDaysEnabled ? "on" : "off" }}'));
        self::assertSame(1, $this->em->getRepository(Settings::class)->count());
    }

    public function testDaysFilterFollowsTheLocale(): void
    {
        $locales = $this->service(LocaleSwitcher::class);

        self::assertSame('2,5', $locales->runWithLocale('de', fn() => $this->render('{{ 2.5|days }}')));
        self::assertSame('2.5', $locales->runWithLocale('en', fn() => $this->render('{{ 2.5|days }}')));
    }

    private function render(string $template): string
    {
        $twig = $this->service(Environment::class);

        return $twig->createTemplate($template)->render();
    }
}
