<?php

namespace App\Service;

use Symfony\Contracts\Translation\TranslatorInterface;

final class WorkLocationCsvBuilder
{
    public function __construct(private readonly TranslatorInterface $translator) {}

    public function build(array $months): string
    {
        $counts = [];
        foreach ($months as $month) {
            foreach ($month['days'] as $day) {
                if ($day['netSeconds'] > 0 && $day['workLocationName'] !== null) {
                    $name = $day['workLocationName'];
                    $counts[$name] = ($counts[$name] ?? 0) + 1;
                }
            }
        }

        arsort($counts);

        $header = $this->escapeValue($this->translator->trans('time_tracking.csv.location'))
            . ',' . $this->escapeValue($this->translator->trans('time_tracking.csv.days'));
        $rows   = ["\xEF\xBB\xBF" . $header . "\r\n"];
        foreach ($counts as $name => $days) {
            $rows[] = $this->escapeValue($name) . ',' . $days . "\r\n";
        }

        return implode('', $rows);
    }

    private function escapeValue(string $value): string
    {
        if (str_contains($value, ',') || str_contains($value, '"') || str_contains($value, "\n")) {
            return '"' . str_replace('"', '""', $value) . '"';
        }
        return $value;
    }
}
