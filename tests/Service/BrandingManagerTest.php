<?php

namespace App\Tests\Service;

use App\Service\BrandingManager;
use App\Service\DomainRuleViolation;
use App\Service\SvgSanitizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\String\Slugger\AsciiSlugger;

final class BrandingManagerTest extends TestCase
{
    private const array FAVICON_SIZES = [
        'favicon-16x16.png'          => 16,
        'favicon-32x32.png'          => 32,
        'apple-touch-icon.png'       => 180,
        'android-chrome-192x192.png' => 192,
        'android-chrome-512x512.png' => 512,
    ];

    private string $projectDir;
    private BrandingManager $manager;

    protected function setUp(): void
    {
        $this->projectDir = sys_get_temp_dir() . '/tt-branding-test-' . bin2hex(random_bytes(4));
        $this->manager    = new BrandingManager($this->projectDir, new AsciiSlugger(), new SvgSanitizer());
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->projectDir);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function rasterImages(): iterable
    {
        yield 'PNG'  => ['png', 'image/png'];
        yield 'JPEG' => ['jpg', 'image/jpeg'];
        yield 'WebP' => ['webp', 'image/webp'];
    }

    #[DataProvider('rasterImages')]
    public function testRasterLogoCreatesAllFaviconSizesAndManifest(string $extension, string $mimeType): void
    {
        // Not square: the favicons keep the aspect ratio inside a square canvas
        $result = $this->manager->handleLogoUpload($this->raster('Company Logo', $extension, 300, 150));

        self::assertMatchesRegularExpression('/^logo-company-logo-[0-9a-f]+\.' . ($extension === 'jpg' ? 'jpg' : $extension) . '$/', $result['logoFilename']);
        self::assertMatchesRegularExpression('/^\d+$/', $result['faviconVersion']);
        self::assertFileExists($this->brandingDir() . '/' . $result['logoFilename']);

        foreach (self::FAVICON_SIZES as $file => $size) {
            $path = $this->faviconDir() . '/' . $file;
            self::assertFileExists($path);
            self::assertSame([$size, $size], array_slice(getimagesize($path), 0, 2), $file);
        }

        $manifest = json_decode((string) file_get_contents($this->faviconDir() . '/site.webmanifest'), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(['192x192', '512x512'], array_column($manifest['icons'], 'sizes'));
    }

    public function testSvgLogoIsSanitisedAndUsedAsFavicon(): void
    {
        $svg = <<<'SVG'
            <svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink" viewBox="0 0 10 10" onload="alert(1)">
              <script>alert(2)</script>
              <foreignObject><iframe src="https://example.org"/></foreignObject>
              <rect width="10" height="10" onclick="alert(4)" fill="#123456"/>
              <a xlink:href="javascript:alert(3)"><circle r="2" fill="#654321"/></a>
            </svg>
            SVG;

        $result = $this->manager->handleLogoUpload($this->upload('brand.svg', $svg));

        self::assertMatchesRegularExpression('/^logo-brand-[0-9a-f]+\.svg$/', $result['logoFilename']);
        $stored = (string) file_get_contents($this->brandingDir() . '/' . $result['logoFilename']);
        self::assertStringContainsString('fill="#123456"', $stored);
        // Links are removed together with their content
        foreach (['<script', 'foreignObject', '<iframe', 'onload', 'onclick', 'javascript:', '<a', '#654321'] as $dangerous) {
            self::assertStringNotContainsString($dangerous, $stored, $dangerous);
        }
        self::assertFileEquals($this->brandingDir() . '/' . $result['logoFilename'], $this->faviconDir() . '/favicon.svg');
        self::assertFileExists($this->faviconDir() . '/site.webmanifest');
    }

    public function testNewLogoReplacesTheOldOne(): void
    {
        $first  = $this->manager->handleLogoUpload($this->raster('first', 'png', 64, 64));
        $second = $this->manager->handleLogoUpload($this->raster('second', 'png', 64, 64), $first['logoFilename']);

        self::assertFileDoesNotExist($this->brandingDir() . '/' . $first['logoFilename']);
        self::assertFileExists($this->brandingDir() . '/' . $second['logoFilename']);
    }

    public function testRasterLogoRemovesTheSvgFaviconOfAnEarlierSvgLogo(): void
    {
        $svg = $this->manager->handleLogoUpload($this->upload('brand.svg', '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 1 1"><rect width="1" height="1"/></svg>'));
        self::assertFileExists($this->faviconDir() . '/favicon.svg');

        $this->manager->handleLogoUpload($this->raster('logo', 'png', 64, 64), $svg['logoFilename']);

        self::assertFileDoesNotExist($this->faviconDir() . '/favicon.svg');
    }

    public function testResanitizeCleansAnExistingSvgLogoAndItsFavicon(): void
    {
        // As stored by an older version, which let animations and tab-obfuscated links through
        $old = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 1 1"><a><animate attributeName="href" to="javascript:alert(1)"/></a><rect width="1" height="1" fill="#123456"/></svg>';
        new Filesystem()->dumpFile($this->brandingDir() . '/logo-old.svg', $old);
        new Filesystem()->dumpFile($this->faviconDir() . '/favicon.svg', $old);

        self::assertSame(BrandingManager::LOGO_CLEANED, $this->manager->resanitizeLogo('logo-old.svg'));

        foreach ([$this->brandingDir() . '/logo-old.svg', $this->faviconDir() . '/favicon.svg'] as $file) {
            $content = (string) file_get_contents($file);
            self::assertStringNotContainsString('javascript', $content, $file);
            self::assertStringContainsString('fill="#123456"', $content, $file);
        }
    }

    public function testResanitizeWithRasterLogoOnlyRemovesALeftoverSvgFavicon(): void
    {
        new Filesystem()->dumpFile($this->faviconDir() . '/favicon.svg', '<svg/>');

        self::assertSame(BrandingManager::LOGO_NOT_SVG, $this->manager->resanitizeLogo('logo-x.png'));
        self::assertSame(BrandingManager::LOGO_NOT_SVG, $this->manager->resanitizeLogo(null));
        self::assertFileDoesNotExist($this->faviconDir() . '/favicon.svg');
    }

    public function testResanitizeDeletesOrphanedSvgUploads(): void
    {
        $fs = new Filesystem();
        $fs->dumpFile($this->brandingDir() . '/logo-current.svg', '<svg xmlns="http://www.w3.org/2000/svg"><rect width="1" height="1"/></svg>');
        $fs->dumpFile($this->brandingDir() . '/logo-orphan.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>');
        $fs->dumpFile($this->brandingDir() . '/logo-uploading.svg', '<svg xmlns="http://www.w3.org/2000/svg"/>');
        $fs->dumpFile($this->brandingDir() . '/logo-raster.png', 'png');
        $fs->touch($this->brandingDir() . '/logo-orphan.svg', time() - 3600);

        $this->manager->resanitizeLogo('logo-current.svg');

        self::assertFileExists($this->brandingDir() . '/logo-current.svg');
        self::assertFileDoesNotExist($this->brandingDir() . '/logo-orphan.svg');
        self::assertFileExists($this->brandingDir() . '/logo-uploading.svg', 'a just written file may belong to an upload in progress');
        self::assertFileExists($this->brandingDir() . '/logo-raster.png', 'only SVGs can carry script');
    }

    public function testResanitizeDoesNotRewriteAlreadyCleanFiles(): void
    {
        $result = $this->manager->handleLogoUpload($this->upload('brand.svg', '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 1 1"><rect width="1" height="1"/></svg>'));
        $logo   = $this->brandingDir() . '/' . $result['logoFilename'];
        $fs     = new Filesystem();
        $fs->touch([$logo, $this->faviconDir() . '/favicon.svg'], time() - 3600);
        clearstatcache();
        $before = [filemtime($logo), filemtime($this->faviconDir() . '/favicon.svg')];

        self::assertSame(BrandingManager::LOGO_CLEANED, $this->manager->resanitizeLogo($result['logoFilename']));

        clearstatcache();
        self::assertSame($before, [filemtime($logo), filemtime($this->faviconDir() . '/favicon.svg')]);
    }

    public function testResanitizeRemovesAnSvgLogoItCannotClean(): void
    {
        // Stored by an older version with a DOCTYPE the current rules reject
        $old = '<!DOCTYPE svg [<!ATTLIST svg onload CDATA "alert(1)">]><svg xmlns="http://www.w3.org/2000/svg"><rect width="1" height="1"/></svg>';
        new Filesystem()->dumpFile($this->brandingDir() . '/logo-old.svg', $old);
        new Filesystem()->dumpFile($this->faviconDir() . '/favicon.svg', $old);

        self::assertSame(BrandingManager::LOGO_REMOVED, $this->manager->resanitizeLogo('logo-old.svg'));
        self::assertFileDoesNotExist($this->brandingDir() . '/logo-old.svg');
        self::assertFileDoesNotExist($this->faviconDir() . '/favicon.svg');
        self::assertSame(BrandingManager::LOGO_REMOVED, $this->manager->resanitizeLogo('logo-missing.svg'));
    }

    public function testMissingOldLogoIsIgnored(): void
    {
        $result = $this->manager->handleLogoUpload($this->raster('logo', 'png', 64, 64), 'logo-gone-123.png');

        self::assertFileExists($this->brandingDir() . '/' . $result['logoFilename']);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function unreadableFiles(): iterable
    {
        yield 'SVG that is not well-formed' => ['broken.svg', '<svg xmlns="http://www.w3.org/2000/svg"><rect></svg>'];
        yield 'XML that is not an SVG'      => ['page.svg', '<?xml version="1.0"?><svg-like><svg/></svg-like>'];
    }

    #[DataProvider('unreadableFiles')]
    public function testUnreadableSvgIsARuleViolationAndKeepsTheOldLogo(string $name, string $content): void
    {
        $old = $this->manager->handleLogoUpload($this->raster('old', 'png', 64, 64));

        try {
            $this->manager->handleLogoUpload($this->upload($name, $content), $old['logoFilename']);
            self::fail('Expected a DomainRuleViolation');
        } catch (DomainRuleViolation $violation) {
            self::assertSame('settings.logo.unreadable', $violation->messageKey);
            self::assertSame('logoFile', $violation->propertyPath);
        }

        self::assertSame([$old['logoFilename']], array_map('basename', glob($this->brandingDir() . '/*')));
    }

    public function testTruncatedImageIsARuleViolationAndLeavesNoFile(): void
    {
        $png = (string) file_get_contents($this->raster('x', 'png', 64, 64)->getPathname());

        $this->expectException(DomainRuleViolation::class);
        try {
            $this->manager->handleLogoUpload($this->upload('cut.png', substr($png, 0, 60)));
        } finally {
            self::assertSame([], glob($this->brandingDir() . '/*'));
        }
    }

    private function raster(string $name, string $extension, int $width, int $height): UploadedFile
    {
        $image = imagecreatetruecolor($width, $height);
        imagefill($image, 0, 0, imagecolorallocate($image, 200, 30, 30));
        $path = $this->tempPath($name . '.' . $extension);
        match ($extension) {
            'png'  => imagepng($image, $path),
            'jpg'  => imagejpeg($image, $path),
            'webp' => imagewebp($image, $path),
        };

        return new UploadedFile($path, $name . '.' . $extension, test: true);
    }

    private function upload(string $name, string $content): UploadedFile
    {
        $path = $this->tempPath($name);
        file_put_contents($path, $content);

        return new UploadedFile($path, $name, test: true);
    }

    private function tempPath(string $name): string
    {
        $dir = $this->projectDir . '/incoming/' . bin2hex(random_bytes(4));
        new Filesystem()->mkdir($dir);

        return $dir . '/' . $name;
    }

    private function brandingDir(): string
    {
        return $this->projectDir . '/public/uploads/branding';
    }

    private function faviconDir(): string
    {
        return $this->projectDir . '/public/favicon';
    }
}
