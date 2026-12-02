<?php

namespace App\Command;

use App\Repository\SettingsRepository;
use App\Service\BrandingManager;
use App\Service\DomainRuleViolation;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'app:branding:sanitize-logo', description: 'Clean the current SVG logo and favicon again with the current rules')]
final class SanitizeLogoCommand
{
    public function __construct(
        private readonly SettingsRepository $settingsRepo,
        private readonly BrandingManager $brandingManager,
    ) {}

    public function __invoke(SymfonyStyle $io): int
    {
        try {
            $cleaned = $this->brandingManager->resanitizeLogo($this->settingsRepo->getOrCreate()->getLogoFilename());
        } catch (DomainRuleViolation) {
            $io->error('The current logo could not be read as an SVG. Upload the logo again in the settings.');

            return Command::FAILURE;
        }

        $io->success($cleaned ? 'The SVG logo and its favicon were cleaned again.' : 'No SVG logo in use; nothing to clean.');

        return Command::SUCCESS;
    }
}
