<?php

namespace App\Tests\Twig;

use App\Repository\SettingsRepository;
use App\Service\TimeTrackingCalculator;
use App\Twig\AppExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Translation\LocaleSwitcher;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

final class AppExtensionTest extends TestCase
{
    public function testDaysFilter_usesCurrentLocale(): void
    {
        $switcher = new LocaleSwitcher('de', []);
        $twig     = new Environment(new ArrayLoader(['t' => '{{ a|days }} / {{ b|days }} / {{ c|days }}']));
        $twig->addExtension(new AppExtension($this->createStub(SettingsRepository::class), $switcher, new TimeTrackingCalculator()));

        $this->assertSame('2,5 / 3 / ', $twig->render('t', ['a' => 2.5, 'b' => 3.0, 'c' => null]));

        $switcher->setLocale('en');
        $this->assertSame('2.5 / 3 / ', $twig->render('t', ['a' => 2.5, 'b' => 3.0, 'c' => null]));
    }

    public function testSignedDurationFilter(): void
    {
        $twig = new Environment(new ArrayLoader(['t' => '{{ a|signed_duration }} / {{ b|signed_duration }} / {{ c|signed_duration }}']));
        $twig->addExtension(new AppExtension($this->createStub(SettingsRepository::class), new LocaleSwitcher('de', []), new TimeTrackingCalculator()));

        $this->assertSame('-5:00 / +0:00 / +1:30', $twig->render('t', ['a' => -18000, 'b' => 0, 'c' => 5400]));
    }
}
