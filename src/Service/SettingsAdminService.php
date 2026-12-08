<?php

namespace App\Service;

use App\Api\Dto\SettingsInput;
use App\Entity\ExternalAccess;
use App\Entity\Settings;
use App\Form\SettingsType;
use App\Repository\SettingsRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Asset\Packages;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\File\File;
use Symfony\Component\HttpFoundation\UrlHelper;
use Symfony\Component\Validator\Exception\ValidationFailedException;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * The general settings as the REST API and the MCP server change them (the admin form applies the same rules):
 * break minutes, edit lock, half days, overtime carry-over, the quota year of absences spanning New Year, who may use the REST API and the MCP server, and the logo.
 *
 * An admin cannot switch off the access path they are using (the REST API through the API, the MCP server through
 * MCP): the call would lock them out, and the confirmation could not even be answered. Switching it off stays possible
 * in the web UI or through the other path.
 */
final readonly class SettingsAdminService
{
    public function __construct(
        private EntityManagerInterface $em,
        private SettingsRepository $settingsRepo,
        private BrandingManager $branding,
        private ValidatorInterface $validator,
        private Packages $packages,
        private UrlHelper $urlHelper,
    ) {}

    public function settings(): Settings
    {
        return $this->settingsRepo->getOrCreate();
    }

    /**
     * @param AccessChannel $via the access path of the caller
     *
     * @throws DomainRuleViolation "would_lock_out" when $via would be disabled
     */
    public function update(SettingsInput $input, AccessChannel $via): Settings
    {
        $ownAccess = match ($via) {
            AccessChannel::Api => $input->apiAccess,
            AccessChannel::Mcp => $input->mcpAccess,
        };
        if ($ownAccess === ExternalAccess::Disabled) {
            throw new DomainRuleViolation('would_lock_out', 'settings.would_lock_out', status: DomainRuleViolation::CONFLICT, propertyPath: $via->value . 'Access');
        }

        $settings = $this->settings();
        $settings->setAutoPauseAfterSixHours($input->autoPauseAfterSixHours);
        $settings->setAutoPauseAfterNineHours($input->autoPauseAfterNineHours);
        $settings->setUsersAreAllowedToChangeTimeEntries($input->usersAreAllowedToChangeTimeEntries);
        $settings->setHalfDaysEnabled($input->halfDaysEnabled);
        $settings->setOvertimeCarryOver($input->overtimeCarryOver);
        $settings->setCrossYearQuota($input->crossYearQuota);
        $settings->setApiAccess($input->apiAccess);
        $settings->setMcpAccess($input->mcpAccess);
        $this->em->flush();

        return $settings;
    }

    /**
     * Replaces the logo (PNG, JPEG, WebP or SVG, at most 4 MB) and the favicons generated from it.
     *
     * @param string $filename the original file name; only used to name the stored file
     *
     * @throws ValidationFailedException for a file of another type, too large or empty (at "logo")
     * @throws DomainRuleViolation       for an unreadable image or an SVG that cannot be stored safely
     */
    public function replaceLogo(string $content, string $filename): Settings
    {
        $filesystem = new Filesystem();
        $path       = $filesystem->tempnam(sys_get_temp_dir(), 'logo');

        try {
            $filesystem->dumpFile($path, $content);
            $file = new File($path);

            $violations = $this->validator->startContext()->atPath('logo')->validate($file, SettingsType::logoConstraint())->getViolations();
            if (count($violations) > 0) {
                throw new ValidationFailedException($filename, $violations);
            }

            $settings = $this->settings();
            try {
                $result = $this->branding->handleLogoUpload($file, $settings->getLogoFilename(), $filename);
            } catch (DomainRuleViolation $violation) {
                // Reported at the form field; here the input is "logo"
                throw new DomainRuleViolation($violation->rule, $violation->messageKey, $violation->parameters, $violation->status, 'logo', $violation->domain);
            }
            $settings->setLogoFilename($result['logoFilename']);
            $settings->setFaviconVersion($result['faviconVersion']);
            $this->em->flush();

            return $settings;
        } finally {
            // Moved away unless it was an SVG (read and written sanitized) or rejected
            $filesystem->remove($path);
        }
    }

    /**
     * Absolute URL of the current logo, null without one.
     */
    public function logoUrl(Settings $settings): ?string
    {
        $filename = $settings->getLogoFilename();

        return $filename === null ? null : $this->urlHelper->getAbsoluteUrl($this->packages->getUrl('uploads/branding/' . $filename));
    }
}
