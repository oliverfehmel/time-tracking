<?php

namespace App\Form;

use App\Entity\AbsenceQuota;
use App\Entity\AbsenceType;
use App\Entity\User;
use App\Repository\SettingsRepository;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\NumberType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\DivisibleBy;
use Symfony\Component\Validator\Constraints\LessThanOrEqual;
use Symfony\Component\Validator\Constraints\NotNull;
use Symfony\Component\Validator\Constraints\PositiveOrZero;
use Symfony\Component\Validator\Constraints\Range;

class AbsenceQuotaType extends AbstractType
{
    public const int MAX_QUOTA_DAYS = 366;
    public const int MIN_YEAR       = 1970;
    public const int MAX_YEAR       = 2999;

    public function __construct(private readonly SettingsRepository $settingsRepository) {}

    /**
     * Kontingent-Feld: Dezimalzahl, bei aktivem Halbtag-Feature in 0,5er-Schritten, sonst ganze Tage.
     * Ein bereits gespeicherter halber Wert (z. B. 27,5) bleibt auch bei deaktiviertem Feature speicherbar,
     * damit Änderungen an anderen Feldern nicht an der Validierung scheitern.
     */
    public static function quotaDaysOptions(bool $halfDaysEnabled, string $label, string $help, ?float $currentValue = null): array
    {
        $allowHalf = $halfDaysEnabled || ($currentValue !== null && fmod($currentValue, 1.0) !== 0.0);
        $step      = $allowHalf ? 0.5 : 1;

        return [
            'label' => $label,
            'required' => false,
            'help' => $help,
            'scale' => 1,
            'html5' => true,
            'attr' => ['min' => 0, 'max' => self::MAX_QUOTA_DAYS, 'step' => $step],
            'constraints' => [
                new PositiveOrZero(),
                // Spalte ist NUMERIC(5,1); ein Jahreskontingent über 366 Tage ist ohnehin nicht sinnvoll
                new LessThanOrEqual(self::MAX_QUOTA_DAYS),
                new DivisibleBy(value: $step, message: $allowHalf ? 'absence.quota.half_day_steps' : 'absence.quota.whole_day_steps'),
            ],
        ];
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('user', EntityType::class, [
                'label' => 'absence.quota.user',
                'class' => User::class,
                'choice_label' => 'email',
                'constraints' => [new NotNull()],
                // An empty field fails NotNull; keep the quota as it is instead of writing null into it
                'setter' => static function (AbsenceQuota $quota, ?User $user): void {
                    if ($user !== null) {
                        $quota->setUser($user);
                    }
                },
            ])
            ->add('type', EntityType::class, [
                'label' => 'absence.quota.type',
                'class' => AbsenceType::class,
                'choice_label' => 'name',
                'constraints' => [new NotNull()],
                'setter' => static function (AbsenceQuota $quota, ?AbsenceType $type): void {
                    if ($type !== null) {
                        $quota->setType($type);
                    }
                },
            ])
            ->add('year', IntegerType::class, [
                'label' => 'absence.quota.year',
                'attr' => ['min' => self::MIN_YEAR, 'max' => self::MAX_YEAR],
                // the same years as the API accepts; larger numbers would not fit the INT column
                'constraints' => [new NotNull(), new Range(min: self::MIN_YEAR, max: self::MAX_YEAR)],
                'setter' => static function (AbsenceQuota $quota, ?int $year): void {
                    if ($year !== null) {
                        $quota->setYear($year);
                    }
                },
            ])
            ->add('quotaDays', NumberType::class, self::quotaDaysOptions(
                $this->settingsRepository->getOrCreate()->isHalfDaysEnabled(),
                'absence.quota.quota_days',
                'absence.quota.empty_unlimited',
                ($options['data'] ?? null) instanceof AbsenceQuota ? $options['data']->getQuotaDays() : null,
            ))
            ->add('allowOverLimit', ChoiceType::class, [
                'label' => 'absence.quota.allow_over_limit',
                'required' => false,
                'choices' => [
                    'general.by_type' => null,
                    'general.allowed' => true,
                    'general.blocked' => false,
                ],
                'help' => 'absence.quota.allow_over_limit_help',
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => AbsenceQuota::class]);
    }
}
