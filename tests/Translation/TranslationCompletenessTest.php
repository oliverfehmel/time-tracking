<?php

namespace App\Tests\Translation;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;
use Symfony\Component\Yaml\Yaml;

/**
 * The app is German and English: both translation files of a domain have the same keys with the same placeholders,
 * and every key the code or the templates use literally exists. (Form texts: {@see \App\Tests\Form\FormTranslationTest}.)
 */
final class TranslationCompletenessTest extends TestCase
{
    private const array LOCALES = ['de', 'en'];

    /**
     * @return iterable<string, array{string}>
     */
    public static function domainProvider(): iterable
    {
        yield 'messages'   => ['messages'];
        yield 'validators' => ['validators'];
    }

    #[DataProvider('domainProvider')]
    public function testBothLanguagesHaveTheSameKeys(string $domain): void
    {
        $de = self::messages($domain, 'de');
        $en = self::messages($domain, 'en');

        self::assertNotSame([], $de);
        self::assertSame([], array_keys(array_diff_key($de, $en)), 'only in German');
        self::assertSame([], array_keys(array_diff_key($en, $de)), 'only in English');
    }

    #[DataProvider('domainProvider')]
    public function testNoMessageIsEmptyAndPlaceholdersMatch(string $domain): void
    {
        $de       = self::messages($domain, 'de');
        $en       = self::messages($domain, 'en');
        $problems = [];

        foreach ($de as $key => $german) {
            foreach (['de' => $german, 'en' => $en[$key] ?? null] as $locale => $message) {
                if ($message !== null && trim($message) === '') {
                    $problems[] = sprintf('%s (%s) is empty', $key, $locale);
                }
            }
            if (isset($en[$key]) && self::placeholders($german) !== self::placeholders($en[$key])) {
                $problems[] = sprintf('%s: placeholders differ (%s / %s)', $key, implode(', ', self::placeholders($german)), implode(', ', self::placeholders($en[$key])));
            }
        }

        self::assertSame([], $problems);
    }

    public function testKeysUsedInTemplatesExist(): void
    {
        $messages = self::messages('messages', 'de');
        $missing  = [];
        $count    = 0;

        foreach (new Finder()->files()->in(self::root() . '/templates')->name('*.twig') as $file) {
            // a literal key piped into trans, e.g. {{ 'general.save'|trans }} or {{ "x.y"|trans({...}) }}
            preg_match_all('/([\'"])([a-z0-9_]+(?:\.[a-z0-9_]+)+)\1\s*\|\s*trans\b/', $file->getContents(), $matches);
            foreach ($matches[2] as $key) {
                $count++;
                if (!isset($messages[$key])) {
                    $missing[] = sprintf('%s: %s', $file->getRelativePathname(), $key);
                }
            }
        }

        self::assertGreaterThan(100, $count, 'the pattern still finds the keys');
        self::assertSame([], $missing);
    }

    public function testKeysUsedInCodeExist(): void
    {
        $known    = self::messages('messages', 'de') + self::messages('validators', 'de');
        $patterns = [
            '/addFlash\(\s*\'[a-z]+\'\s*,\s*\'([^\']+)\'/',                     // flash messages
            '/DomainRuleViolation\(\s*\'[^\']*\'\s*,\s*\'([^\']+)\'/',            // rule violations
            '/DomainRuleViolation::fromKey\(\s*\'([^\']+)\'/',
            '/new TranslatableMessage\(\s*\'([^\']+)\'/',
            '/->trans\(\s*\'([^\']+)\'/',
            '/buildViolation\(\s*\'([^\']+\.[^\']+)\'/',
            '/\b[a-zA-Z]*[mM]essage\s*:\s*\'([^\']+)\'/',                       // constraint messages
            '/\'(?:label|help|invalid_message)\'\s*=>\s*\'([^\']+)\'/',
        ];
        $missing = [];
        $count   = 0;

        foreach (new Finder()->files()->in(self::root() . '/src')->name('*.php') as $file) {
            foreach ($patterns as $pattern) {
                preg_match_all($pattern, $file->getContents(), $matches);
                foreach ($matches[1] as $key) {
                    $count++;
                    // 'api.problem.' . $code: a prefix completed at runtime
                    if (!isset($known[$key]) && !str_ends_with($key, '.')) {
                        $missing[] = sprintf('%s: %s', $file->getRelativePathname(), $key);
                    }
                }
            }
        }

        self::assertGreaterThan(100, $count, 'the patterns still find the keys');
        self::assertSame([], $missing);
    }

    /**
     * @return array<string,string> flattened: "a.b.c" => message
     */
    private static function messages(string $domain, string $locale): array
    {
        return self::flatten(Yaml::parseFile(sprintf('%s/translations/%s.%s.yaml', self::root(), $domain, $locale)) ?? []);
    }

    /**
     * @param array<int|string,mixed> $tree
     * @return array<string,string>
     */
    private static function flatten(array $tree, string $prefix = ''): array
    {
        $flat = [];
        foreach ($tree as $key => $value) {
            $path = $prefix === '' ? (string) $key : $prefix . '.' . $key;
            if (is_array($value)) {
                $flat += self::flatten($value, $path);
            } else {
                $flat[$path] = (string) $value;
            }
        }

        return $flat;
    }

    /**
     * @return list<string> %name% and {{ name }} placeholders, sorted
     */
    private static function placeholders(string $message): array
    {
        preg_match_all('/%[a-zA-Z_]+%|\{\{\s*[a-zA-Z_]+\s*\}\}/', $message, $matches);
        $found = array_values(array_unique(array_map(static fn(string $p) => preg_replace('/\s+/', '', $p), $matches[0])));
        sort($found);

        return $found;
    }

    private static function root(): string
    {
        return dirname(__DIR__, 2);
    }
}
