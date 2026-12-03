<?php

namespace App\Form;

use App\Entity\TimeEntry;
use DateTimeImmutable;
use InvalidArgumentException;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\DateTimeType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints as Assert;

class TimeEntryType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        /** @var DateTimeImmutable|null $dayStart */
        $dayStart = $options['day_start'];
        if (!$dayStart instanceof DateTimeImmutable) {
            throw new InvalidArgumentException('TimeEntryType requires option "day_start" as DateTimeImmutable.');
        }

        // Initialwerte aus Entity (DateTime -> Time)
        $startedAt = $builder->getData()?->getStartedAt();
        $stoppedAt = $builder->getData()?->getStoppedAt();
        // A running timer keeps running without an end; every other entry needs one (the form starts no timers)
        $running   = $options['running'];

        $builder
            ->add('startTime', DateTimeType::class, [
                'label' => 'general.start',
                'mapped' => false,
                'widget' => 'single_text',
                'input' => 'datetime_immutable',
                'with_seconds' => false,
                'constraints' => [new Assert\NotNull()],
                // model and view in the app time zone (PHP default); the database stores UTC
                'data' => $startedAt ?: $dayStart->setTime(9, 0),
            ])
            ->add('endTime', DateTimeType::class, [
                'label' => 'general.end',
                'mapped' => false,
                'widget' => 'single_text',
                'input' => 'datetime_immutable',
                'with_seconds' => false,
                'required' => !$running,
                'constraints' => $running ? [] : [new Assert\NotNull(message: 'time_entry.end_time_required')],
                'help' => $running ? 'time_tracking.end_time_help' : null,
                'data' => $stoppedAt,
            ]);

        $builder->addEventListener(FormEvents::SUBMIT, function (FormEvent $event) use ($dayStart) {
            /**
             * @var TimeEntry $entry
             * @var DateTimeImmutable|null $startTime
             * @var DateTimeImmutable|null $endTime
             */
            $entry = $event->getData();
            $form = $event->getForm();

            $startTime = $form->get('startTime')->getData();
            $endTime = $form->get('endTime')->getData();

            // Empty or unparsable: NotNull / the transformer report it on the field, the entry stays as it was
            if (!$startTime instanceof DateTimeImmutable) {
                return;
            }

            $start = $dayStart->setTime((int)$startTime->format('H'), (int)$startTime->format('i'));
            $entry->setStartedAt($start);

            if ($endTime instanceof DateTimeImmutable) {
                $end = $dayStart->setTime((int)$endTime->format('H'), (int)$endTime->format('i'));

                if ($end < $start) {
                    $end = $end->modify('+1 day');
                }

                $entry->setStoppedAt($end);
            }
        });
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => TimeEntry::class,
            'day_start' => null,
            'running' => false,
        ]);
        $resolver->setAllowedTypes('running', 'bool');
    }
}
