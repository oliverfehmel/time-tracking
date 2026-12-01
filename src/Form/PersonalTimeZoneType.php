<?php

namespace App\Form;

use App\Service\UserTimeZone;
use DateTimeZone;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\ChoiceList\ChoiceList;
use Symfony\Component\Form\Extension\Core\Type\TimezoneType;
use Symfony\Component\OptionsResolver\Options;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * A user's personal time zone: "Default (<organisation zone>)" — stored as null, so it follows APP_TIMEZONE — or a
 * zone from the list.
 *
 * Pass the stored value as `current`: if a tzdata update turned it into a legacy alias (e.g. Europe/Kiev), it is no
 * longer among the offered zones and saving the form would silently reset it to the default — so it is added.
 */
final class PersonalTimeZoneType extends AbstractType
{
    public function __construct(private readonly UserTimeZone $userTimeZone) {}

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'label'       => 'user.time_zone.title',
            'help'        => 'user.time_zone.hint',
            'required'    => false,
            'placeholder' => new TranslatableMessage('user.time_zone.default', ['%zone%' => $this->userTimeZone->defaultZone()]),
            'current'     => null,
        ]);
        $resolver->setAllowedTypes('current', ['null', 'string']);

        $resolver->setNormalizer('choice_loader', function (Options $options, mixed $loader): mixed {
            $current = $options['current'];
            if ($current === null || in_array($current, DateTimeZone::listIdentifiers(), true)
                || !in_array($current, DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true)) {
                return $loader;
            }

            return ChoiceList::lazy($this, static function () use ($current): array {
                $choices = [];
                foreach ([...DateTimeZone::listIdentifiers(), $current] as $zone) {
                    $choices[str_replace(['/', '_'], [' / ', ' '], $zone)] = $zone;
                }
                ksort($choices);

                return $choices;
            }, $current);
        });
    }

    public function getParent(): string
    {
        return TimezoneType::class;
    }
}
