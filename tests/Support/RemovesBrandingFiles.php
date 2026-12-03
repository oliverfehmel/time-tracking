<?php

namespace App\Tests\Support;

use Symfony\Component\Filesystem\Filesystem;

/**
 * For tests that store logos: in the test environment BrandingManager writes into the cache directory
 * (config/services.yaml), which is removed after each test so the files do not pile up.
 */
trait RemovesBrandingFiles
{
    protected function tearDown(): void
    {
        if (static::$booted) {
            new Filesystem()->remove(static::getContainer()->getParameter('kernel.cache_dir') . '/branding');
        }

        parent::tearDown();
    }
}
