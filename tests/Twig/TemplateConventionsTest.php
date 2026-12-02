<?php

namespace App\Tests\Twig;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Templates use Stimulus controllers or Turbo attributes (e.g. data-turbo-confirm), never inline scripts.
 */
final class TemplateConventionsTest extends TestCase
{
    public function testNoInlineEventHandlers(): void
    {
        $offenders = [];
        $files     = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__, 2) . '/templates'));
        foreach ($files as $file) {
            if (!$file->isFile() || !str_ends_with($file->getFilename(), '.twig')) {
                continue;
            }
            foreach (file($file->getPathname()) as $number => $line) {
                if (preg_match('/\son[a-z]+\s*=\s*["\']/i', $line)) {
                    $offenders[] = sprintf('%s:%d', $file->getFilename(), $number + 1);
                }
            }
        }

        self::assertSame([], $offenders);
    }
}
