<?php

namespace App\Form;

use App\Entity\CrossYearQuota;
use App\Entity\ExternalAccess;
use App\Entity\Settings;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\EnumType;
use Symfony\Component\Form\Extension\Core\Type\FileType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\File;
use Symfony\Component\Validator\Constraints\GreaterThanOrEqual;
use Symfony\Component\Validator\Constraints\LessThanOrEqual;
use Symfony\Component\Validator\Constraints\NotNull;

class SettingsType extends AbstractType
{
    /** A pause of at most a day; larger numbers would not fit the INT column */
    public const int MAX_PAUSE_MINUTES = 1440;

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('autoPauseAfterSixHours', IntegerType::class, [
                'label' => 'settings.auto_pause_after_six_hours.title',
                'required' => true,
                'help' => 'settings.auto_pause_after_six_hours.help',
                'attr' => [
                    'min' => 0,
                    'max' => self::MAX_PAUSE_MINUTES,
                    'inputmode' => 'numeric',
                ],
                'constraints' => [
                    new NotNull(),
                    new GreaterThanOrEqual(0),
                    new LessThanOrEqual(self::MAX_PAUSE_MINUTES),
                ],
                // An empty field fails NotNull; keep the stored minutes instead of writing null into them
                'setter' => static function (Settings $settings, ?int $minutes): void {
                    if ($minutes !== null) {
                        $settings->setAutoPauseAfterSixHours($minutes);
                    }
                },
            ])
            ->add('autoPauseAfterNineHours', IntegerType::class, [
                'label' => 'settings.auto_pause_after_nine_hours.title',
                'required' => true,
                'help' => 'settings.auto_pause_after_nine_hours.help',
                'attr' => [
                    'min' => 0,
                    'max' => self::MAX_PAUSE_MINUTES,
                    'inputmode' => 'numeric',
                ],
                'constraints' => [
                    new NotNull(),
                    new GreaterThanOrEqual(0),
                    new LessThanOrEqual(self::MAX_PAUSE_MINUTES),
                ],
                // An empty field fails NotNull; keep the stored minutes instead of writing null into them
                'setter' => static function (Settings $settings, ?int $minutes): void {
                    if ($minutes !== null) {
                        $settings->setAutoPauseAfterNineHours($minutes);
                    }
                },
            ])
            ->add('usersAreAllowedToChangeTimeEntries', CheckboxType::class, [
                'label' => 'settings.users_are_allowed_to_change_time_entries',
                'required' => false,
            ])
            ->add('halfDaysEnabled', CheckboxType::class, [
                'label' => 'settings.half_days_enabled.title',
                'help' => 'settings.half_days_enabled.help',
                'required' => false,
            ])
            ->add('overtimeCarryOver', CheckboxType::class, [
                'label' => 'settings.overtime_carry_over.title',
                'help' => 'settings.overtime_carry_over.help',
                'required' => false,
            ])
            ->add('crossYearQuota', EnumType::class, [
                'class'        => CrossYearQuota::class,
                'label'        => 'settings.cross_year_quota.title',
                'help'         => 'settings.cross_year_quota.help',
                'choice_label' => static fn(CrossYearQuota $charge) => $charge->label(),
                'constraints'  => [new NotNull()],
                // An empty value fails NotNull; keep the stored choice instead of writing null into it
                'setter'       => static function (Settings $settings, ?CrossYearQuota $charge): void {
                    if ($charge !== null) {
                        $settings->setCrossYearQuota($charge);
                    }
                },
            ])
            ->add('apiAccess', EnumType::class, [
                'class'        => ExternalAccess::class,
                'label'        => 'settings.api_access.title',
                'help'         => 'settings.api_access.help',
                'choice_label' => static fn(ExternalAccess $access) => $access->label(),
                'constraints'  => [new NotNull()],
                // An empty value fails NotNull; keep the stored level instead of writing null into it
                'setter'       => static function (Settings $settings, ?ExternalAccess $access): void {
                    if ($access !== null) {
                        $settings->setApiAccess($access);
                    }
                },
            ])
            ->add('mcpAccess', EnumType::class, [
                'class'        => ExternalAccess::class,
                'label'        => 'settings.mcp_access.title',
                'help'         => 'settings.mcp_access.help',
                'choice_label' => static fn(ExternalAccess $access) => $access->label(),
                'constraints'  => [new NotNull()],
                // An empty value fails NotNull; keep the stored level instead of writing null into it
                'setter'       => static function (Settings $settings, ?ExternalAccess $access): void {
                    if ($access !== null) {
                        $settings->setMcpAccess($access);
                    }
                },
            ])
            ->add('logoFile', FileType::class, [
                'label' => 'settings.logo.title',
                'required' => false,
                'mapped' => false,
                'help' => 'settings.logo.help',
                'attr' => [
                    'accept' => '.png,.jpg,.jpeg,.webp,.svg',
                ],
                'constraints' => [self::logoConstraint()],
            ])
        ;
    }

    /** 4 MB, the largest logo accepted (form, REST API, MCP) */
    public const int MAX_LOGO_BYTES = 4_000_000;

    /**
     * Type and size of a logo, also for logos sent through the REST API or the MCP server.
     */
    public static function logoConstraint(): File
    {
        return new File(
            maxSize: self::MAX_LOGO_BYTES,
            mimeTypes: [
                'image/png',
                'image/jpeg',
                'image/webp',
                'image/svg+xml',
            ],
            mimeTypesMessage: 'settings.logo.invalid_type'
        );
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => Settings::class,
        ]);
    }
}
