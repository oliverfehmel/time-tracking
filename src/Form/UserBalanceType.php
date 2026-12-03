<?php

namespace App\Form;

use App\Entity\User;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\CallbackTransformer;
use Symfony\Component\Form\Extension\Core\Type\DateType;
use Symfony\Component\Form\Extension\Core\Type\NumberType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Start date and opening value of a user's overtime balance (used when it is carried over between years);
 * embedded with inherit_data into the admin user forms.
 */
final class UserBalanceType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('balanceStartDate', DateType::class, [
                'label'    => 'user.balance_start_date.title',
                'help'     => 'user.balance_start_date.hint',
                'widget'   => 'single_text',
                'input'    => 'datetime_immutable',
                'required' => false,
            ])
            ->add('openingBalanceMinutes', NumberType::class, [
                'label'      => 'user.opening_balance.title',
                'help'       => 'user.opening_balance.hint',
                'scale'      => 2,
                'html5'      => true,
                'required'   => false,
                // Any minute, e.g. a balance taken over from a previous system
                'attr'       => ['step' => 'any'],
            ]);

        $builder->get('openingBalanceMinutes')->addModelTransformer(new CallbackTransformer(
            // Model (min) -> View (hours)
            static fn (?int $minutes) => $minutes === null ? null : $minutes / 60,
            // View (hours, null when empty) -> Model (min); clamped so the int cast cannot overflow — the range check on User reports it
            static fn (int|float|null $hours) => $hours === null ? 0 : (int) round(max(-1e12, min(1e12, $hours * 60))),
        ));
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class'   => User::class,
            'inherit_data' => true,
            'label'        => false,
        ]);
    }
}
