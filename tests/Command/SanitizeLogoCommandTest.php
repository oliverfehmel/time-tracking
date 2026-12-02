<?php

namespace App\Tests\Command;

use App\Command\SanitizeLogoCommand;
use App\Repository\SettingsRepository;
use App\Service\BrandingManager;
use App\Service\SvgSanitizer;
use App\Tests\Support\DatabaseTestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\String\Slugger\SluggerInterface;

final class SanitizeLogoCommandTest extends DatabaseTestCase
{
    private string $projectDir;

    protected function setUp(): void
    {
        parent::setUp();
        // Work in a temporary project directory, never in the real public/ folder
        $this->projectDir = sys_get_temp_dir() . '/tt-sanitize-' . bin2hex(random_bytes(4));
        static::getContainer()->set(BrandingManager::class, new BrandingManager(
            $this->projectDir,
            static::getContainer()->get(SluggerInterface::class),
            new SvgSanitizer(),
        ));
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->projectDir);
        parent::tearDown();
    }

    public function testCleansTheCurrentSvgLogo(): void
    {
        $settings = $this->factory->settings();
        $settings->setLogoFilename('logo-old.svg');
        $this->factory->save($settings);
        $file = $this->projectDir . '/public/uploads/branding/logo-old.svg';
        new Filesystem()->dumpFile($file, '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script><rect width="1" height="1"/></svg>');

        $tester = $this->sanitizeLogo();

        $tester->assertCommandIsSuccessful();
        self::assertStringNotContainsString('<script', (string) file_get_contents($file));
        self::assertFileExists($this->projectDir . '/public/favicon/favicon.svg');
    }

    public function testNothingToDoWithoutSvgLogo(): void
    {
        $settings = $this->factory->settings();
        $settings->setLogoFilename(null);
        $this->factory->save($settings);

        $this->sanitizeLogo()->assertCommandIsSuccessful();
    }

    public function testFileSystemErrorsDoNotFailTheDeployment(): void
    {
        $failing = $this->createStub(BrandingManager::class);
        $failing->method('resanitizeLogo')->willThrowException(new IOException('Permission denied'));
        $command = new SanitizeLogoCommand(static::getContainer()->get(SettingsRepository::class), $failing, $this->em);
        $output  = new BufferedOutput();

        $status = $command(new SymfonyStyle(new ArrayInput([]), $output));

        self::assertSame(Command::SUCCESS, $status);
        self::assertStringContainsString('Permission denied', $output->fetch());
    }

    public function testRemovedLogoDoesNotClearANewerLogoSavedMeanwhile(): void
    {
        $settings = $this->factory->settings();
        $settings->setLogoFilename('logo-old.svg');
        $this->factory->save($settings);
        // While the command runs, an upload saves a new logo
        $manager = $this->createStub(BrandingManager::class);
        $manager->method('resanitizeLogo')->willReturnCallback(function (): string {
            $this->em->getConnection()->executeStatement("UPDATE settings SET logo_filename = 'logo-new.svg'");

            return BrandingManager::LOGO_REMOVED;
        });
        $command = new SanitizeLogoCommand(static::getContainer()->get(SettingsRepository::class), $manager, $this->em);

        $command(new SymfonyStyle(new ArrayInput([]), new BufferedOutput()));

        self::assertSame('logo-new.svg', $this->em->getConnection()->fetchOne('SELECT logo_filename FROM settings'));
    }

    public function testUnreadableLogoIsRemovedFromTheSettingsWithoutFailing(): void
    {
        $settings = $this->factory->settings();
        $settings->setLogoFilename('logo-missing.svg');
        $this->factory->save($settings);

        // Never fails: it runs in deploy.sh and the Docker entrypoint
        $tester = $this->sanitizeLogo();

        $tester->assertCommandIsSuccessful();
        self::assertStringContainsString('removed', $tester->getDisplay());
        $this->em->clear();
        self::assertNull(static::getContainer()->get(SettingsRepository::class)->getOrCreate()->getLogoFilename());
    }

    private function sanitizeLogo(): CommandTester
    {
        $tester = new CommandTester(new Application(self::$kernel)->find('app:branding:sanitize-logo'));
        $tester->execute([]);

        return $tester;
    }
}
