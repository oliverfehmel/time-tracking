<?php

namespace App\Tests\Form;

use App\Entity\AbsenceQuota;
use App\Entity\AbsenceRequest;
use App\Entity\AbsenceType;
use App\Entity\Holiday;
use App\Entity\Settings;
use App\Entity\TimeEntry;
use App\Entity\User;
use App\Entity\WorkLocationType;
use App\Form\AbsenceQuotaType;
use App\Form\AbsenceRequestType;
use App\Form\AbsenceTypeType;
use App\Form\ApiTokenCreateType;
use App\Form\ChangePasswordFormType;
use App\Form\HolidayType;
use App\Form\ProfileType;
use App\Form\ResetPasswordRequestFormType;
use App\Form\SettingsType;
use App\Form\TimeEntryType;
use App\Form\UserCreateType;
use App\Form\UserEditType;
use App\Form\WorkLocationTypeType;
use App\Tests\Support\DatabaseTestCase;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Finder\Finder;
use Symfony\Component\Form\ChoiceList\View\ChoiceGroupView;
use Symfony\Component\Form\ChoiceList\View\ChoiceView;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormView;
use Symfony\Component\Translation\TranslatorBagInterface;
use Symfony\Contracts\Translation\TranslatableInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Every label, help text, placeholder and choice of the forms is a translation key that exists in German and English
 * (a missing key is shown to the user as the raw key), and every visible field has a label or explicitly none
 * (`label => false`): without one, Symfony shows the humanized field name, in English.
 */
final class FormTranslationTest extends DatabaseTestCase
{
    /**
     * @return iterable<string, array{class-string, \Closure(): ?object, array<string,mixed>}>
     */
    public static function formProvider(): iterable
    {
        yield 'absence quota'          => [AbsenceQuotaType::class, static fn() => new AbsenceQuota(), []];
        yield 'absence request'        => [AbsenceRequestType::class, static fn() => new AbsenceRequest(), []];
        yield 'absence type'           => [AbsenceTypeType::class, static fn() => new AbsenceType(), []];
        yield 'api token'              => [ApiTokenCreateType::class, static fn() => null, []];
        yield 'change password'        => [ChangePasswordFormType::class, static fn() => null, []];
        yield 'holiday'                => [HolidayType::class, static fn() => new Holiday(), []];
        yield 'profile'                => [ProfileType::class, static fn() => new User(), []];
        yield 'reset password request' => [ResetPasswordRequestFormType::class, static fn() => null, []];
        yield 'settings'               => [SettingsType::class, static fn() => new Settings(), []];
        yield 'time entry'             => [TimeEntryType::class, static fn() => new TimeEntry(), ['day_start' => new DateTimeImmutable('2026-11-05')]];
        yield 'user create'            => [UserCreateType::class, static fn() => new User(), []];
        yield 'user edit'              => [UserEditType::class, static fn() => new User(), []];
        yield 'work location type'     => [WorkLocationTypeType::class, static fn() => new WorkLocationType(), []];
    }

    public function testEveryFormTypeIsChecked(): void
    {
        $checked = array_map(static fn(array $case) => $case[0], iterator_to_array(self::formProvider()));
        $all     = [];
        foreach (new Finder()->files()->in(dirname(__DIR__, 2) . '/src/Form')->name('*Type.php') as $file) {
            $all[] = 'App\\Form\\' . $file->getBasename('.php');
        }

        // PersonalTimeZoneType and UserBalanceType are embedded types, checked as part of the user (and profile) forms
        self::assertEqualsCanonicalizing(
            array_values(array_diff($all, ['App\\Form\\PersonalTimeZoneType', 'App\\Form\\UserBalanceType'])),
            array_values($checked),
        );
    }

    /**
     * @param class-string $type
     * @param \Closure(): ?object $data
     * @param array<string,mixed> $options
     */
    #[DataProvider('formProvider')]
    public function testAllTextsAreTranslated(string $type, \Closure $data, array $options): void
    {
        // half-day fields are only added when the feature is on
        $this->factory->settings(['halfDaysEnabled' => true]);
        $this->factory->absenceType();
        $view = $this->service(FormFactoryInterface::class)->create($type, $data(), $options + ['csrf_protection' => false])->createView();

        $keys       = [];
        $unlabelled = [];
        $this->collect($view, $keys, $unlabelled);
        self::assertNotSame([], $keys);
        self::assertSame([], $unlabelled, 'fields without a label show their humanized name');

        /** @var TranslatorBagInterface&TranslatorInterface $translator */
        $translator = $this->service(TranslatorInterface::class);
        $missing    = [];
        foreach (['de', 'en'] as $locale) {
            $catalogue = $translator->getCatalogue($locale);
            foreach ($keys as [$key, $domain, $where]) {
                if (!$catalogue->defines($key, $domain)) {
                    $missing[] = sprintf('%s: %s (%s, %s)', $where, $key, $domain, $locale);
                }
            }
        }

        self::assertSame([], $missing);
    }

    /**
     * @param list<array{string, string, string}> $keys
     * @param list<string> $unlabelled
     */
    private function collect(FormView $view, array &$keys, array &$unlabelled): void
    {
        $vars   = $view->vars;
        $domain = $vars['translation_domain'] ?? null;
        $where  = $vars['full_name'] ?? '?';

        // the root form and hidden fields render no label
        $visible = $view->parent !== null && !in_array('hidden', $vars['block_prefixes'] ?? [], true);
        // a key or a translatable message; null and '' show the humanized field name instead
        $label = $vars['label'] ?? null;
        if ($visible && $label !== false && !$label instanceof TranslatableInterface && (!is_string($label) || $label === '')) {
            $unlabelled[] = $where;
        }

        if ($domain !== false) {
            $domain ??= 'messages';
            foreach (['label', 'help'] as $var) {
                $this->add($keys, $vars[$var] ?? null, $domain, $where . ' ' . $var);
            }
            foreach (['placeholder', 'title'] as $attr) {
                $this->add($keys, $vars['attr'][$attr] ?? null, $domain, $where . ' attr.' . $attr);
            }
            $this->add($keys, $vars['placeholder'] ?? null, $domain, $where . ' placeholder');

            // Choice labels are translated unless the domain is exactly false (entity and time zone lists);
            // null means the default domain, as in form_div_layout.html.twig
            if (array_key_exists('choice_translation_domain', $vars) && $vars['choice_translation_domain'] !== false) {
                $choiceDomain = $vars['choice_translation_domain'] ?? 'messages';
                $this->addChoices($keys, [...($vars['preferred_choices'] ?? []), ...($vars['choices'] ?? [])], $choiceDomain, $where);
            }
        }

        foreach ($view->children as $child) {
            $this->collect($child, $keys, $unlabelled);
        }
    }

    /**
     * @param list<array{string, string, string}> $keys
     * @param array<ChoiceView|ChoiceGroupView> $choices
     */
    private function addChoices(array &$keys, array $choices, string $domain, string $where): void
    {
        foreach ($choices as $choice) {
            if ($choice instanceof ChoiceGroupView) {
                $this->add($keys, $choice->label, $domain, $where . ' choice group');
                $this->addChoices($keys, $choice->choices, $domain, $where);
            } else {
                $this->add($keys, $choice->label, $domain, $where . ' choice');
            }
        }
    }

    /**
     * @param list<array{string, string, string}> $keys
     */
    private function add(array &$keys, mixed $text, string $domain, string $where): void
    {
        if ($text instanceof TranslatableInterface) {
            // Any translatable (TranslatableMessage, a translatable enum, ...): record the keys it asks for
            $recorder = new class implements TranslatorInterface {
                /** @var list<array{string, string}> */
                public array $requested = [];

                public function trans(string $id, array $parameters = [], ?string $domain = null, ?string $locale = null): string
                {
                    $this->requested[] = [$id, $domain ?? 'messages'];

                    return $id;
                }

                public function getLocale(): string
                {
                    return 'en';
                }
            };
            $text->trans($recorder);
            self::assertNotSame([], $recorder->requested, $where . ': the translatable asks for no key');
            foreach ($recorder->requested as [$id, $textDomain]) {
                $keys[] = [$id, $textDomain, $where];
            }
        } elseif (is_string($text) && $text !== '') {
            $keys[] = [$text, $domain, $where];
        }
    }
}
