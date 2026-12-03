<?php

namespace App\Service;

use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\File\File;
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
     * Stores a new logo (an upload, or a file the REST API or the MCP server wrote from the content they received) and
     * generates the favicons from it. The file is moved or, for an SVG, read; type and size are checked by the caller.
     *
     * @param string|null $originalName the name the logo's file name is derived from; default: the client's file name
     *                                  of an upload, otherwise the file's own name
     *
     * @return array{logoFilename: string, faviconVersion: string}
     *
     * @throws DomainRuleViolation when the file cannot be read as an image (the form only checks its type), or an SVG
     *                             cannot be stored safely and completely (see {@see LogoViolation})
     */
    public function handleLogoUpload(File $file, ?string $oldFilename = null, ?string $originalName = null): array
    {
        $filesystem = new Filesystem();

        $brandingDir = $this->projectDir . '/public/uploads/branding';
        $faviconDir = $this->projectDir . '/public/favicon';

        $filesystem->mkdir($brandingDir);
        $filesystem->mkdir($faviconDir);

        $originalName ??= $file instanceof UploadedFile ? $file->getClientOriginalName() : $file->getFilename();
        $originalName   = pathinfo($originalName, PATHINFO_FILENAME);
        // Short enough for every file system (255 bytes) and the logoFilename column, however long the original name
        $safeName = $this->slugger->slug($originalName)->truncate(50)->toString();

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
            throw LogoViolation::unreadable();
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

    private function storeSanitizedSvg(File $file, string $targetPath): void
    {
        $content = file_get_contents($file->getPathname());
        if ($content === false) {
            throw LogoViolation::unreadable();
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
