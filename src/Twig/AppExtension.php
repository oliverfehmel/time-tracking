<?php

namespace App\Twig;

use App\Repository\SettingsRepository;
use App\Service\DayFormatter;
use App\Service\TimeTrackingCalculator;
use Symfony\Component\Translation\LocaleSwitcher;
use Twig\Extension\AbstractExtension;
use Twig\Extension\GlobalsInterface;
use Twig\TwigFilter;

class AppExtension extends AbstractExtension implements GlobalsInterface
{
    public function __construct(
        private readonly SettingsRepository $settingsRepository,
        private readonly LocaleSwitcher $localeSwitcher,
        private readonly TimeTrackingCalculator $calc,
    ) {
    }

    public function getGlobals(): array
    {
        return [
            'settings' => $this->settingsRepository->getOrCreate(),
        ];
    }

    public function getFilters(): array
    {
        return [
            // Tageswerte lokalisiert ausgeben: 3 → „3“, 2.5 → „2,5“ (de) bzw. „2.5“ (en)
            new TwigFilter('days', fn (int|float|null $days): string => DayFormatter::format($days, $this->localeSwitcher->getLocale())),
            // Signed duration from seconds: -18000 → "-5:00", 0 → "+0:00"
            new TwigFilter('signed_duration', $this->calc->formatSignedSeconds(...)),
        ];
    }
}
