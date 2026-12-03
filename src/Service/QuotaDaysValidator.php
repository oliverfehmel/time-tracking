<?php

namespace App\Service;

use App\Form\AbsenceQuotaType;
use App\Repository\SettingsRepository;
use Symfony\Component\Validator\Exception\ValidationFailedException;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Applies the quota rules of the admin forms to API and MCP input: 0 to 366 days, 0.5 steps while half days are
 * enabled, whole days otherwise — a stored half value stays valid.
 */
final readonly class QuotaDaysValidator
{
    public function __construct(
        private SettingsRepository $settingsRepo,
        private ValidatorInterface $validator,
    ) {}

    /**
     * @throws ValidationFailedException with the first violation at $propertyPath
     */
    public function validate(?float $days, ?float $currentValue, string $propertyPath): void
    {
        if ($days === null) {
            return;
        }

        $options    = AbsenceQuotaType::quotaDaysOptions($this->settingsRepo->getOrCreate()->isHalfDaysEnabled(), '', '', $currentValue);
        $violations = $this->validator->startContext()->atPath($propertyPath)->validate($days, $options['constraints'])->getViolations();

        if (count($violations) > 0) {
            throw new ValidationFailedException($days, $violations);
        }
    }
}
