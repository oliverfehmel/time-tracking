<?php

namespace App\Service;

use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Mime\MimeTypes;
use Symfony\Component\String\Slugger\SluggerInterface;

class BrandingManager
{
    public function __construct(
        private readonly string $projectDir,
        private readonly SluggerInterface $slugger,
        private readonly SvgSanitizer $svgSanitizer,
    ) {
    }

    /**
     * @throws DomainRuleViolation when the file cannot be read as an image (the form only checks its type)
     */
    public function handleLogoUpload(UploadedFile $file, ?string $oldFilename = null): array
    {
        $filesystem = new Filesystem();

        $brandingDir = $this->projectDir . '/public/uploads/branding';
        $faviconDir = $this->projectDir . '/public/favicon';

        $filesystem->mkdir($brandingDir);
        $filesystem->mkdir($faviconDir);

        $originalName = pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME);
        $safeName = (string) $this->slugger->slug($originalName);

        $mimeType = $file->getMimeType();
        $extension = $file->guessExtension() ?: 'bin';
        if ($mimeType === 'image/svg+xml') {
            $extension = 'svg';
        }

        $filename = sprintf(
            'logo-%s-%s.%s',
            strtolower($safeName),
            uniqid(),
            $extension
        );

        $sourcePath = $brandingDir . '/' . $filename;
        if ($mimeType === 'image/svg+xml') {
            $this->storeSanitizedSvg($file, $sourcePath);
            $filesystem->copy($sourcePath, $faviconDir . '/favicon.svg', true);
            $this->writeManifest($faviconDir);
            $this->deleteOldLogo($brandingDir, $oldFilename);

            return [
                'logoFilename' => $filename,
                'faviconVersion' => (string) time(),
            ];
        }

        $file->move($brandingDir, $filename);

        if (!$mimeType && is_file($sourcePath)) {
            $mimeType = (new MimeTypes())->guessMimeType($sourcePath);
        }

        $sourceImage = $this->createImageResource($sourcePath, $mimeType);

        if (!$sourceImage) {
            $filesystem->remove($sourcePath);
            throw self::unreadableLogo();
        }

        $sizes = [
            'favicon-16x16.png' => 16,
            'favicon-32x32.png' => 32,
            'apple-touch-icon.png' => 180,
            'android-chrome-192x192.png' => 192,
            'android-chrome-512x512.png' => 512,
        ];

        foreach ($sizes as $targetFilename => $size) {
            $this->resizeToPng(
                $sourceImage,
                $faviconDir . '/' . $targetFilename,
                $size,
                $size
            );
        }

        $this->writeManifest($faviconDir);
        $this->deleteOldLogo($brandingDir, $oldFilename);
        // An SVG favicon from an earlier SVG logo would otherwise stay the preferred icon
        $filesystem->remove($faviconDir . '/favicon.svg');

        return [
            'logoFilename' => $filename,
            'faviconVersion' => (string) time(),
        ];
    }

    public const string LOGO_CLEANED = 'cleaned';
    public const string LOGO_NOT_SVG = 'not_svg';
    public const string LOGO_REMOVED = 'removed';

    private const int ORPHAN_GRACE_SECONDS = 600;

    /**
     * Cleans the current SVG logo and its favicon copy again, e.g. after the cleaning rules changed. Raster logos are
     * left alone; a leftover favicon.svg next to a raster logo is removed. An SVG logo that cannot be read under the
     * current rules is deleted together with its favicon, so no uncleaned file stays public — the caller must then
     * clear the logo in the settings. Other SVG files in the upload folder (leftovers of failed saves) are deleted.
     *
     * @return self::LOGO_* what happened
     *
     * @throws IOException when a file cannot be written or deleted
     */
    public function resanitizeLogo(?string $logoFilename): string
    {
        $brandingDir = $this->projectDir . '/public/uploads/branding';
        $favicon     = $this->projectDir . '/public/favicon/favicon.svg';
        $filesystem  = new Filesystem();

        // SVGs other than the current logo are leftovers (e.g. a failed save) and were never cleaned again. Recent
        // files are kept: an upload running right now writes its file before it saves the new name in the settings.
        $current = $logoFilename === null ? null : basename($logoFilename);
        foreach (glob($brandingDir . '/*.svg') ?: [] as $file) {
            if (basename($file) !== $current && filemtime($file) < time() - self::ORPHAN_GRACE_SECONDS) {
                $filesystem->remove($file);
            }
        }

        if ($logoFilename === null || !str_ends_with(strtolower($logoFilename), '.svg')) {
            $filesystem->remove($favicon);

            return self::LOGO_NOT_SVG;
        }

        $path    = $brandingDir . '/' . basename($logoFilename);
        $content = is_file($path) ? file_get_contents($path) : false;

        try {
            if ($content === false) {
                throw self::unreadableLogo();
            }
            $clean = $this->svgSanitizer->sanitize($content);
        } catch (DomainRuleViolation) {
            $filesystem->remove([$path, $favicon]);

            return self::LOGO_REMOVED;
        }

        // Write only when something changed: this runs on every deployment, possibly as another user than PHP, and
        // files it rewrote would belong to that user (a later upload could no longer replace them)
        if ($clean !== $content) {
            $filesystem->dumpFile($path, $clean);
        }
        if (!is_file($favicon) || file_get_contents($favicon) !== $clean) {
            $filesystem->dumpFile($favicon, $clean);
        }

        return self::LOGO_CLEANED;
    }

    private function createImageResource(string $path, ?string $mimeType): mixed
    {
        // GD reports broken files as warnings besides returning false; the caller handles false
        return match ($mimeType) {
            'image/png' => @imagecreatefrompng($path),
            'image/jpeg' => @imagecreatefromjpeg($path),
            'image/webp' => @imagecreatefromwebp($path),
            default => null,
        };
    }

    private static function unreadableLogo(): DomainRuleViolation
    {
        return new DomainRuleViolation('logo_unreadable', 'settings.logo.unreadable', propertyPath: 'logoFile');
    }

    private function resizeToPng(mixed $sourceImage, string $targetPath, int $targetWidth, int $targetHeight): void
    {
        $sourceWidth = imagesx($sourceImage);
        $sourceHeight = imagesy($sourceImage);

        $targetImage = imagecreatetruecolor($targetWidth, $targetHeight);

        imagealphablending($targetImage, false);
        imagesavealpha($targetImage, true);

        $transparent = imagecolorallocatealpha($targetImage, 0, 0, 0, 127);
        imagefilledrectangle($targetImage, 0, 0, $targetWidth, $targetHeight, $transparent);

        $ratio = min($targetWidth / $sourceWidth, $targetHeight / $sourceHeight);
        $newWidth = (int) round($sourceWidth * $ratio);
        $newHeight = (int) round($sourceHeight * $ratio);

        $dstX = (int) round(($targetWidth - $newWidth) / 2);
        $dstY = (int) round(($targetHeight - $newHeight) / 2);

        imagecopyresampled(
            $targetImage,
            $sourceImage,
            $dstX,
            $dstY,
            0,
            0,
            $newWidth,
            $newHeight,
            $sourceWidth,
            $sourceHeight
        );

        imagepng($targetImage, $targetPath);
    }

    private function writeManifest(string $faviconDir): void
    {
        $manifest = [
            'name' => 'Time Tracking',
            'short_name' => 'Time',
            'icons' => [
                [
                    'src' => '/favicon/android-chrome-192x192.png',
                    'sizes' => '192x192',
                    'type' => 'image/png',
                ],
                [
                    'src' => '/favicon/android-chrome-512x512.png',
                    'sizes' => '512x512',
                    'type' => 'image/png',
                ],
            ],
            'theme_color' => '#ffffff',
            'background_color' => '#ffffff',
            'display' => 'standalone',
        ];

        file_put_contents(
            $faviconDir . '/site.webmanifest',
            json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)
        );
    }

    private function storeSanitizedSvg(UploadedFile $file, string $targetPath): void
    {
        $content = file_get_contents($file->getPathname());
        if ($content === false) {
            throw self::unreadableLogo();
        }

        if (file_put_contents($targetPath, $this->svgSanitizer->sanitize($content)) === false) {
            // A server problem (permissions, disk), not the uploaded file's fault
            throw new \RuntimeException(sprintf('Could not write the logo to %s.', $targetPath));
        }
    }

    private function deleteOldLogo(string $brandingDir, ?string $oldFilename): void
    {
        if (!$oldFilename) {
            return;
        }

        $oldPath = $brandingDir . '/' . $oldFilename;
        if (is_file($oldPath)) {
            @unlink($oldPath);
        }
    }
}
