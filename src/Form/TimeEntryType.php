<?php

namespace App\Form;

use App\Entity\TimeEntry;
use App\Service\LocalDay;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\DateTimeType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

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
                'help' => $running ? 'time_tracking.end_time_help' : null,
                'data' => $stoppedAt,
                'constraints' => [
                    ...($running ? [] : [new Assert\NotNull(message: 'time_entry.end_time_required')]),
                    // A start typed into the gap of the switch to summer time moves an hour later and can pass the end
                    // (00:30–01:15 where the day starts at 01:00). Only when both times were entered: an empty one is
                    // reported at its field, and the times it leaves on the entry are not the user's input
                    new Assert\Callback(static function (mixed $value, ExecutionContextInterface $context): void {
                        $root  = $context->getRoot();
                        $entry = $root->getData();
                        if ($value instanceof DateTimeImmutable && $root->get('startTime')->getData() instanceof DateTimeImmutable
                            && $entry instanceof TimeEntry && $entry->getStoppedAt() <= $entry->getStartedAt()) {
                            $context->buildViolation('time_entry.end_before_start')->addViolation();
                        }
                    }),
                ],
            ]);

        // The times as typed: one in the gap of the switch to summer time (02:30, or 00:30 where it starts at midnight)
        // can be meant for the next day. The transformer refuses such a time, so the fields get it moved past the gap
        $typed = [];
        $builder->addEventListener(FormEvents::PRE_SUBMIT, function (FormEvent $event) use (&$typed) {
            $data  = $event->getData();
            $typed = is_array($data) ? $data : [];

            foreach (['startTime', 'endTime'] as $field) {
                if (is_string($typed[$field] ?? null)) {
                    $data[$field] = self::movePastGap($typed[$field]);
                }
            }
            $event->setData($data);
        });

        $builder->addEventListener(FormEvents::SUBMIT, function (FormEvent $event) use ($dayStart, &$typed) {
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

            [$startHour, $startMinute] = self::wallClock($typed['startTime'] ?? null, $startTime);
            $start = $dayStart->setTime($startHour, $startMinute);
            $entry->setStartedAt($start);

            if ($endTime instanceof DateTimeImmutable) {
                [$endHour, $endMinute] = self::wallClock($typed['endTime'] ?? null, $endTime);

                // An end before the start is on the next calendar day: a day of its own, as 00:30 does not exist on
                // the first one where summer time starts at midnight
                $end = $endHour * 60 + $endMinute < $startHour * 60 + $startMinute
                    ? LocalDay::next($dayStart)->setTime($endHour, $endMinute)
                    : $dayStart->setTime($endHour, $endMinute);

                $entry->setStoppedAt($end);
            }
        });
    }

    /**
     * Moves a time that the switch to summer time skips forward by the length of the gap, as PHP does; any other value,
     * also an invalid one, stays as it is.
     */
    private static function movePastGap(string $submitted): string
    {
        if (preg_match('/^(\d{4}-\d{2}-\d{2})[T ](\d{2}:\d{2})(?::[0-5]\d)?$/', $submitted, $m) !== 1) {
            return $submitted;
        }

        // UTC has no gaps: a value it cannot parse (10:60) or changes (24:00, 31 February) does not exist in any zone
        $wallClock = $m[1] . 'T' . $m[2];
        $utc       = DateTimeImmutable::createFromFormat('Y-m-d\TH:i', $wallClock, new DateTimeZone('UTC'));
        if ($utc === false || $utc->format('Y-m-d\TH:i') !== $wallClock) {
            return $submitted;
        }

        return new DateTimeImmutable($wallClock)->format('Y-m-d\TH:i');
    }

    /**
     * Hour and minute of the submitted value "YYYY-MM-DDTHH:MM" (or with a space, which the transformer also
     * accepts), else of the parsed time.
     *
     * @return array{int, int}
     */
    private static function wallClock(mixed $submitted, DateTimeImmutable $parsed): array
    {
        if (is_string($submitted) && preg_match('/^\d{4}-\d{2}-\d{2}[T ](\d{2}):(\d{2})/', $submitted, $m) === 1) {
            return [(int) $m[1], (int) $m[2]];
        }

        return [(int) $parsed->format('H'), (int) $parsed->format('i')];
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
