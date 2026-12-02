<?php

namespace App\Command;

use App\Repository\SettingsRepository;
use App\Service\BrandingManager;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Safe to run on every deployment: an SVG logo is cleaned with the current rules (or removed if it cannot be),
 * anything else is left alone. It never fails, so it can run in deploy scripts.
 */
#[AsCommand(name: 'app:branding:sanitize-logo', description: 'Clean the current SVG logo and favicon again with the current rules')]
final class SanitizeLogoCommand
{
    public function __construct(
        private readonly SettingsRepository $settingsRepo,
        private readonly BrandingManager $brandingManager,
        private readonly EntityManagerInterface $em,
    ) {}

    public function __invoke(SymfonyStyle $io): int
    {
        $settings = $this->settingsRepo->getOrCreate();

        switch ($this->brandingManager->resanitizeLogo($settings->getLogoFilename())) {
            case BrandingManager::LOGO_CLEANED:
                $io->success('The SVG logo and its favicon were cleaned again.');
                break;
            case BrandingManager::LOGO_REMOVED:
                $settings->setLogoFilename(null);
                $this->em->flush();
                $io->warning('The SVG logo could not be read under the current rules and was removed. Upload the logo again in the settings.');
                break;
            default:
                $io->success('No SVG logo in use; nothing to clean.');
        }

        return Command::SUCCESS;
    }
}
