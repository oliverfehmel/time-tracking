<?php

namespace App\Form;

use App\Service\UserTimeZone;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\TimezoneType;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * A user's personal time zone: "Default (<organisation zone>)" — stored as null, so it follows APP_TIMEZONE — or a
 * zone from the list.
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
        ]);
    }

    public function getParent(): string
    {
        return TimezoneType::class;
    }
}
