<?php

namespace App\Tests\Translation;

use App\Entity\AbsenceRequest;
use App\Entity\CrossYearQuota;
use App\Entity\ExternalAccess;
use App\EventListener\ApiExceptionListener;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionClassConstant;
use Symfony\Component\Finder\Finder;
use Symfony\Component\Yaml\Yaml;

/**
 * The app is German and English: both translation files of a domain have the same keys with the same placeholders,
 * and every key the code or the templates use exists in the domain it is translated in. (Form texts:
 * {@see \App\Tests\Form\FormTranslationTest}.)
 *
 * Found are keys written as a string literal (or both branches of a ternary of literals) where they are translated:
 * piped into `|trans` in templates; in code as argument of `->trans()`, `new TranslatableMessage()`, `addFlash()`,
 * `DomainRuleViolation`, `buildViolation()`, as constraint `…message:`, as `label`/`help`/`title`/`invalid_message`
 * option, and the keys {@see \App\Service\AbsenceRequestValidator} returns. Keys built at runtime are enumerated in
 * {@see testKeysBuiltAtRuntimeExist()}, and a new dynamic prefix fails {@see testEveryDynamicKeyPrefixIsEnumerated()}.
 *
 * Blind spots: keys passed around in variables before they reach one of the places above (except the validator's return
 * values) — a render parameter `title` counts only as a literal `'title' => 'key'`, not when passed through a variable,
 * and whether the template translates it is not checked; double-quoted strings with interpolation and literals with
 * escapes; Twig ternaries whose condition contains parentheses or quotes, `??` fallbacks and single-segment keys in
 * templates; dynamic prefixes in src/ without a dot or not followed directly by a variable (`'foo.' . self::X`); keys
 * built with sprintf(); a literal message key of `new ApiProblem(status, code, key)`; problem codes created with a
 * constant status; values outside the enumerated sets for an existing dynamic prefix; keys translated in the vendor
 * domains {@see self::VENDOR_DOMAINS} (any other unknown literal domain fails; a domain passed as a variable or
 * constant counts as `messages`); and texts that are not translated at all (e.g. hard-coded strings outside these
 * places).
 */
final class TranslationCompletenessTest extends TestCase
{
    private const array LOCALES = ['de', 'en'];

    /** Domains translated by vendor packages; any other domain than these and the app's own is a typo */
    private const array VENDOR_DOMAINS = ['security', 'ResetPasswordBundle'];

    /** Dotted prefixes concatenated in src/ that are no translation keys (none so far) */
    private const array NOT_TRANSLATED_PREFIXES = [];

    /** A single- or double-quoted string literal without escapes or interpolation */
    private const string LITERAL = '(?:\'[^\'\\\\]*\'|"[^"$\\\\]*")';

    /**
     * Calls whose argument is a translation key: [start of the call up to "(", key position, key name, domain
     * position, domain name, default domain].
     */
    private const array CALLS = [
        ['/->trans\(/', 0, 'id', 2, 'domain', 'messages'],
        ['/new TranslatableMessage\(/', 0, 'message', 2, 'domain', 'messages'],
        ['/->addFlash\(/', 1, 'message', null, null, 'messages'],
        ['/new DomainRuleViolation\(/', 1, 'messageKey', 5, 'domain', 'messages'],
        ['/DomainRuleViolation::fromKey\(/', 0, 'messageKey', null, null, 'messages'],
        ['/->buildViolation\(/', 0, 'message', null, null, 'validators'],
    ];

    /** Options and named arguments whose value is a translation key: [prefix, domain] */
    private const array VALUES = [
        ['/(?<![$\w])\w*[mM]essage\s*:(?!:)\s*/', 'validators'],         // constraint messages (not "$message :")
        ['/\'invalid_message\'\s*=>\s*/', 'validators'],
        ['/\'(?:label|help|title)\'\s*=>\s*/', 'messages'],
    ];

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
        $found = [];
        foreach (self::templates() as $path => $code) {
            // a literal (or a ternary of literals) piped into trans: {{ 'general.save'|trans }}, {{ (x ? 'a' : 'b')|trans({...}, 'domain') }}
            $pattern = '/(?<expr>' . self::LITERAL . '|\(\s*[^()\'"]*\?\s*' . self::LITERAL . '\s*:\s*' . self::LITERAL . '\s*\))\s*\|\s*trans\b(?<call>\s*\()?/';
            preg_match_all($pattern, $code, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
            foreach ($matches as $match) {
                $domain = 'messages';
                if (isset($match['call']) && $match['call'][1] >= 0) {
                    $arguments = self::arguments($code, $match['call'][1] + strlen($match['call'][0]));
                    $domain    = self::keys(self::argument($arguments, 1, 'domain') ?? '')[0] ?? 'messages';
                }
                foreach (self::keys(trim($match['expr'][0], '()')) as $key) {
                    if (str_contains($key, '.')) {
                        $found[] = [$path, $key, $domain];
                    }
                }
            }
        }

        self::assertGreaterThan(100, count($found), 'the pattern still finds the keys');
        self::assertSame([], self::missing($found));
    }

    public function testKeysUsedInCodeExist(): void
    {
        $found = [];
        foreach (self::sources() as $path => $code) {
            foreach (self::CALLS as [$pattern, $keyPosition, $keyName, $domainPosition, $domainName, $defaultDomain]) {
                preg_match_all($pattern, $code, $matches, PREG_OFFSET_CAPTURE);
                foreach ($matches[0] as [$call, $offset]) {
                    $arguments = self::arguments($code, $offset + strlen($call));
                    $domain    = $domainPosition !== null ? (self::keys(self::argument($arguments, $domainPosition, $domainName) ?? '')[0] ?? $defaultDomain) : $defaultDomain;
                    foreach (self::keys(self::argument($arguments, $keyPosition, $keyName) ?? '') as $key) {
                        $found[] = [$path, $key, $domain];
                    }
                }
            }
            foreach (self::VALUES as [$pattern, $domain]) {
                preg_match_all($pattern, $code, $matches, PREG_OFFSET_CAPTURE);
                foreach ($matches[0] as [$prefix, $offset]) {
                    foreach (self::keys(self::expressionAt($code, $offset + strlen($prefix))) as $key) {
                        $found[] = [$path, $key, $domain];
                    }
                }
            }
        }

        // keys returned by the validator are thrown as DomainRuleViolation::fromKey($key)
        $validator = (string) file_get_contents(self::root() . '/src/Service/AbsenceRequestValidator.php');
        preg_match_all('/\breturn\s+(' . self::LITERAL . ')\s*;/', $validator, $matches);
        self::assertNotSame([], $matches[1]);
        foreach ($matches[1] as $literal) {
            $found[] = ['Service/AbsenceRequestValidator.php', substr($literal, 1, -1), 'messages'];
        }

        self::assertGreaterThan(150, count($found), 'the patterns still find the keys');
        self::assertSame([], self::missing($found));
    }

    public function testKeysBuiltAtRuntimeExist(): void
    {
        $found = [];

        foreach (ExternalAccess::cases() as $access) {
            $found[] = ['ExternalAccess::label()', $access->label(), 'messages'];
        }
        foreach (CrossYearQuota::cases() as $charge) {
            $found[] = ['CrossYearQuota::label()', $charge->label(), 'messages'];
        }
        foreach (new ReflectionClass(AbsenceRequest::class)->getConstants() as $name => $status) {
            if (str_starts_with($name, 'STATUS_')) {
                $found[] = ["templates: 'general.' ~ status", 'general.' . $status, 'messages'];
            }
        }
        for ($month = 1; $month <= 12; $month++) {
            $date = new DateTimeImmutable(sprintf('2026-%02d-01', $month));
            foreach (['n', 'F', 'M'] as $format) {
                $found[] = ["templates: 'month.' ~ date('$format')", 'month.' . $date->format($format), 'messages'];
            }
        }
        for ($day = 1; $day <= 7; $day++) {
            $found[] = ["templates: 'weekday.' ~ date('N')", 'weekday.' . $day, 'messages'];
        }
        foreach (self::problemCodes() as $code) {
            $found[] = ["ProblemResponseFactory: 'api.problem.' ~ code", 'api.problem.' . $code, 'messages'];
        }
        foreach (self::templateLoopKeys() as [$path, $key]) {
            $found[] = [$path, $key, 'messages'];
        }

        self::assertSame([], self::missing($found));
    }

    /**
     * A key built from a prefix at runtime must be enumerated in {@see testKeysBuiltAtRuntimeExist()}.
     */
    public function testEveryDynamicKeyPrefixIsEnumerated(): void
    {
        $prefix   = '([\'"])([a-z][a-z0-9_]*(?:\.[a-z0-9_]+)*[._])\1';
        $loops    = array_unique(array_column(self::templateLoopKeys(), 2));
        $expected = ['templates' => ['api_guide.endpoints.', 'api_guide.errors.status_', 'general.', 'month.', 'weekday.'], 'src' => ['api.problem.', 'settings.cross_year_quota.', 'settings.external_access.']];
        $used     = ['templates' => [], 'src' => []];

        foreach (self::templates() as $code) {
            // ('prefix.' ~ value)|trans, also with one level of nested parentheses: ('month.' ~ d|date('F'))|trans
            preg_match_all('/\(\s*' . $prefix . '\s*~[^()]*(?:\([^()]*\)[^()]*)*\)\s*\|\s*trans\b/', $code, $matches);
            array_push($used['templates'], ...$matches[2]);
        }
        foreach (self::sources() as $code) {
            // Keys have a dot; CSRF token ids like 'delete_user_' . $id do not. A dotted prefix that is no translation
            // key (a file name, a cache key) goes into NOT_TRANSLATED_PREFIXES.
            preg_match_all('/' . $prefix . '\s*\.\s*\$/', $code, $matches);
            array_push($used['src'], ...array_filter(
                $matches[2],
                static fn(string $p) => str_contains($p, '.') && !in_array($p, self::NOT_TRANSLATED_PREFIXES, true),
            ));
        }

        self::assertEqualsCanonicalizing($expected['templates'], array_values(array_unique($used['templates'])));
        self::assertEqualsCanonicalizing($expected['src'], array_values(array_unique($used['src'])));
        self::assertEqualsCanonicalizing(['api_guide.endpoints.', 'api_guide.errors.status_'], array_values($loops), 'expanded from the loops');
    }

    /**
     * @param list<array{string, string, string}> $found [where, key, domain]
     * @return list<string>
     */
    private static function missing(array $found): array
    {
        $missing = [];
        foreach ($found as [$where, $key, $domain]) {
            if (in_array($domain, self::VENDOR_DOMAINS, true)) {
                continue;
            }
            if (!in_array($domain, ['messages', 'validators'], true)) {
                $missing[] = sprintf('%s: %s (unknown domain %s)', $where, $key, $domain);
                continue;
            }
            foreach (self::LOCALES as $locale) {
                if (!isset(self::messages($domain, $locale)[$key])) {
                    $missing[] = sprintf('%s: %s (%s, %s)', $where, $key, $domain, $locale);
                }
            }
        }

        return array_values(array_unique($missing));
    }

    /**
     * The `api.problem.<code>` keys ProblemResponseFactory::create() translates when no detail is given.
     *
     * @return list<string>
     */
    private static function problemCodes(): array
    {
        $codes = array_values(new ReflectionClassConstant(ApiExceptionListener::class, 'HTTP_CODES')->getValue());
        $patterns = [
            '/->create\(\s*\d+\s*,\s*(' . self::LITERAL . ')/',                  // ProblemResponseFactory::create()
            '/new (?:ApiProblem|self)\(\s*\d+\s*,\s*(' . self::LITERAL . ')/',    // ApiProblem (with or without a message key)
            '/ApiProblem::forbidden\(\s*(' . self::LITERAL . ')/',
            '/string \$code\s*=\s*(' . self::LITERAL . ')/',                      // ApiProblem::forbidden() default
            '/HTTP_CODES\[\$status\]\s*\?\?\s*(' . self::LITERAL . ')/',          // fallback for other statuses
        ];
        foreach (self::sources() as $code) {
            foreach ($patterns as $pattern) {
                preg_match_all($pattern, $code, $matches);
                foreach ($matches[1] as $literal) {
                    $codes[] = substr($literal, 1, -1);
                }
            }
        }

        self::assertContains('http_error', $codes);
        self::assertContains('api_disabled', $codes);

        return array_values(array_unique($codes));
    }

    /**
     * Keys concatenated with the variable of a loop over a literal list, e.g.
     * `{% for area in ['me', 'users'] %}{{ ('api_guide.endpoints.' ~ area ~ '.name')|trans }}`.
     *
     * @return list<array{string, string, string}> [where, key, prefix]
     */
    private static function templateLoopKeys(): array
    {
        $keys = [];
        foreach (self::templates() as $path => $code) {
            preg_match_all('/\{%[-~]?\s*for\s+(\w+)\s+in\s+\[([^\]]*)\]\s*[-~]?%\}/', $code, $loops, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
            foreach ($loops as [[$tag, $start], [$variable], [$list]]) {
                preg_match_all('/' . self::LITERAL . '/', $list, $values);
                $pattern = '/\(\s*\'([a-z0-9_.]+)\'\s*~\s*' . $variable . '\s*(?:~\s*\'([a-z0-9_.]*)\'\s*)?\)\s*\|\s*trans\b/';
                preg_match_all($pattern, self::loopBody($code, $start + strlen($tag)), $uses, PREG_SET_ORDER);
                foreach ($uses as $use) {
                    foreach ($values[0] as $value) {
                        $keys[] = [$path, $use[1] . substr($value, 1, -1) . ($use[2] ?? ''), $use[1]];
                    }
                }
            }
        }

        return $keys;
    }

    /**
     * The template text from $offset up to the {% endfor %} that closes the loop opened right before it.
     */
    private static function loopBody(string $code, int $offset): string
    {
        $depth = 1;
        preg_match_all('/\{%[-~]?\s*(for|endfor)\b/', $code, $tags, PREG_SET_ORDER | PREG_OFFSET_CAPTURE, $offset);
        foreach ($tags as [[, $position], [$tag]]) {
            $depth += $tag === 'for' ? 1 : -1;
            if ($depth === 0) {
                return substr($code, $offset, $position - $offset);
            }
        }

        return substr($code, $offset);
    }

    /**
     * The keys in an expression: a string literal, or both branches of a ternary of string literals.
     *
     * @return list<string>
     */
    private static function keys(string $expression): array
    {
        $expression = trim($expression);
        if (preg_match('/^' . self::LITERAL . '$/', $expression)) {
            return [substr($expression, 1, -1)];
        }
        if (preg_match('/^[^\'"?]+\?\s*(' . self::LITERAL . ')\s*:\s*(' . self::LITERAL . ')$/', $expression, $m)) {
            return [substr($m[1], 1, -1), substr($m[2], 1, -1)];
        }

        return [];
    }

    /**
     * @param list<string> $arguments
     */
    private static function argument(array $arguments, int $position, ?string $name): ?string
    {
        $positional = [];
        foreach ($arguments as $argument) {
            if (preg_match('/^(\w+)\s*[:=](?![:=>])\s*(.*)$/s', $argument, $m)) {
                if ($m[1] === $name) {
                    return $m[2];
                }
            } else {
                $positional[] = $argument;
            }
        }

        return $positional[$position] ?? null;
    }

    /**
     * The arguments of the call whose "(" ends right before $offset, split at the top-level commas.
     *
     * @return list<string>
     */
    private static function arguments(string $code, int $offset): array
    {
        $arguments = [];
        while (true) {
            $argument    = self::expressionAt($code, $offset);
            $offset     += strlen($argument);
            $arguments[] = trim($argument);
            if (($code[$offset] ?? ')') !== ',') {
                break;
            }
            $offset++;
        }

        return array_values(array_filter($arguments, static fn(string $a) => $a !== ''));
    }

    /**
     * The expression starting at $offset, up to the next top-level ",", ";" or closing bracket.
     */
    private static function expressionAt(string $code, int $offset): string
    {
        $depth = 0;
        $quote = null;
        for ($i = $offset, $length = strlen($code); $i < $length; $i++) {
            $char = $code[$i];
            if ($quote !== null) {
                if ($char === '\\') {
                    $i++;
                } elseif ($char === $quote) {
                    $quote = null;
                }
            } elseif ($char === '\'' || $char === '"') {
                $quote = $char;
            } elseif (str_contains('([{', $char)) {
                $depth++;
            } elseif (str_contains(')]}', $char)) {
                if ($depth === 0) {
                    break;
                }
                $depth--;
            } elseif ($depth === 0 && ($char === ',' || $char === ';')) {
                break;
            }
        }

        return substr($code, $offset, $i - $offset);
    }

    /**
     * @return array<string,string> relative path => contents
     */
    private static function templates(): array
    {
        return self::files('/templates', '*.twig');
    }

    /**
     * @return array<string,string> relative path => contents
     */
    private static function sources(): array
    {
        return self::files('/src', '*.php');
    }

    /**
     * @return array<string,string>
     */
    private static function files(string $directory, string $name): array
    {
        static $cache = [];
        if (!isset($cache[$directory])) {
            $cache[$directory] = [];
            foreach (new Finder()->files()->in(self::root() . $directory)->name($name)->sortByName() as $file) {
                $cache[$directory][$file->getRelativePathname()] = $file->getContents();
            }
        }

        return $cache[$directory];
    }

    /**
     * @return array<string,string> flattened: "a.b.c" => message
     */
    private static function messages(string $domain, string $locale): array
    {
        static $cache = [];

        return $cache[$domain][$locale] ??= self::flatten(Yaml::parseFile(sprintf('%s/translations/%s.%s.yaml', self::root(), $domain, $locale)) ?? []);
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
