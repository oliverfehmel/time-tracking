<?php

namespace App\Mcp;

use App\Api\InputValidator;
use App\Entity\AbsenceType;
use App\Entity\User;
use App\Entity\WorkLocationType;
use App\Repository\UserRepository;
use App\Security\BearerCredential;
use App\Security\Voter\DataAccessVoter;
use App\Service\DomainRuleViolation;
use App\Service\LocalDay;
use App\Service\TimeEditPolicy;
use App\Service\TimeTrackingCalculator;
use App\Service\UserTimeZone;
use DateTimeImmutable;
use DateTimeZone;
use Mcp\Exception\ToolCallException;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Validator\ConstraintViolationInterface;
use Symfony\Component\Validator\Exception\ValidationFailedException;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Shared plumbing of the MCP tools: who is calling, what they may do (same rules as the REST API, see ADR 0001/0002),
 * parsing of the loose date/time input language models send, and turning business rule violations into tool errors
 * the model can read and react to.
 *
 * Tool errors are {@see ToolCallException}s with a translated message (in the request's language, see
 * {@see \App\EventListener\AcceptLanguageListener}); everything else
 * would become an opaque JSON-RPC internal error.
 */
final readonly class McpContext
{
    public const string DATE_TIME = 'Y-m-d H:i';

    public function __construct(
        private Security $security,
        private RequestStack $requestStack,
        private UserRepository $userRepo,
        private TranslatorInterface $translator,
        private ClockInterface $clock,
        private TimeTrackingCalculator $calc,
        private TimeEditPolicy $editPolicy,
        private UserTimeZone $userTimeZone,
        private InputValidator $inputValidator,
    ) {}

    public function user(): User
    {
        $user = $this->security->getUser();
        if (!$user instanceof User) {
            throw new ToolCallException($this->trans('mcp.error.not_authenticated'));
        }

        return $user;
    }

    public function isAdmin(): bool
    {
        return $this->security->isGranted('ROLE_ADMIN');
    }

    /**
     * Admins change data without the edit locks that apply to regular users (same as the REST API).
     */
    public function enforceLocks(): bool
    {
        return !$this->isAdmin();
    }

    /**
     * Write tools require a credential with write scope (OAuth connection with "changes allowed", read/write token).
     */
    public function assertCanWrite(): void
    {
        $credential = $this->requestStack->getCurrentRequest()?->attributes->get(BearerCredential::REQUEST_ATTRIBUTE);
        if (!$credential instanceof BearerCredential || !$credential->allowsWrite()) {
            throw new ToolCallException($this->trans('mcp.error.read_only'));
        }
    }

    public function assertAdmin(): void
    {
        if (!$this->isAdmin()) {
            throw new ToolCallException($this->trans('mcp.error.admin_only'));
        }
    }

    /**
     * The user a tool acts on: the caller, or — for admins only — the user with the given id. Switches to that user's
     * time zone, so call it before loading their data.
     */
    public function targetUser(?int $userId): User
    {
        $current = $this->user();
        if ($userId === null || $userId === $current->getId()) {
            return $current;
        }

        if (!$this->isAdmin()) {
            throw new ToolCallException($this->trans('mcp.error.foreign_user'));
        }

        $user = $this->ensureAccess($this->userRepo->find($userId));
        $this->switchToOwner($user);

        return $user;
    }

    /**
     * Works in the time zone of the user whose data a tool handles — for an admin working on another user's record,
     * that user's zone, so their days are their local days and times in the result are theirs ({@see timeZoneName()}).
     * Values loaded before keep their zone: convert them with {@see local()}.
     */
    public function switchToOwner(User $owner): void
    {
        $this->userTimeZone->apply($owner);
    }

    /**
     * The name of the zone times are currently read and reported in.
     */
    public static function timeZoneName(): string
    {
        return date_default_timezone_get();
    }

    /**
     * A loaded point in time in the current zone (hydrated values keep the zone they were read in).
     */
    public static function local(DateTimeImmutable $value): DateTimeImmutable
    {
        return $value->setTimezone(self::timeZone());
    }

    /**
     * @template T of object
     * @param T|null $subject
     * @return T
     */
    public function ensureAccess(?object $subject): object
    {
        if ($subject === null || !$this->security->isGranted(DataAccessVoter::ACCESS, $subject)) {
            throw new ToolCallException($this->trans('mcp.error.not_found'));
        }

        return $subject;
    }

    /**
     * Runs a domain operation and reports violated business rules and invalid input as tool errors.
     *
     * @template T
     * @param callable(): T $operation
     * @return T
     */
    public function run(callable $operation): mixed
    {
        try {
            return $operation();
        } catch (DomainRuleViolation $violation) {
            throw new ToolCallException(sprintf('%s (%s)', $violation->trans($this->translator), $violation->rule), previous: $violation);
        } catch (ValidationFailedException $e) {
            $fields = array_map(
                static fn(ConstraintViolationInterface $v) => sprintf('%s: %s', $v->getPropertyPath(), $v->getMessage()),
                iterator_to_array($e->getViolations()),
            );

            throw new ToolCallException($this->trans('mcp.error.invalid_input', ['%violations%' => implode(' ', $fields)]), previous: $e);
        }
    }

    /**
     * Validates an input DTO of the REST API with its rules (for a change only the fields the call sets, see
     * {@see InputValidator}); violations become a tool error that names the fields.
     *
     * @param list<string>|null $given the fields the tool call sets; null = all (a new record)
     */
    public function validate(object $input, ?array $given = null): void
    {
        $this->run(fn() => $this->inputValidator->validate($input, $given));
    }

    /**
     * Sets the optional parameters of a change tool that were given (not null) on an input DTO filled with the record's
     * current values.
     *
     * @param array<string,mixed> $values DTO property => parameter value
     * @return list<string> the properties that were set, for {@see validate()}
     */
    public static function overlay(object $input, array $values): array
    {
        $given = [];
        foreach ($values as $property => $value) {
            if ($value !== null) {
                $input->{$property} = $value;
                $given[]            = $property;
            }
        }

        return $given;
    }

    /**
     * A number of days (0.5 = half day) or "unlimited" (null).
     */
    public function parseQuotaDays(float|int|string $value): ?float
    {
        if (is_string($value)) {
            $trimmed = trim($value);
            if (strtolower($trimmed) === 'unlimited') {
                return null;
            }
            if (!is_numeric($trimmed)) {
                throw new ToolCallException($this->trans('mcp.error.invalid_quota_days', ['%value%' => $value]));
            }
            $value = $trimmed;
        }

        return (float) $value;
    }

    /**
     * Finds a type (absence type, work location type) by id, key or name, ignoring case; an unknown value is a tool
     * error listing the names of the candidates.
     *
     * @template T of AbsenceType|WorkLocationType
     * @param list<T> $candidates
     * @return T
     */
    public function pick(array $candidates, string $value, string $errorKey): object
    {
        $needle = mb_strtolower(trim($value));
        // An id beats a key, a key beats a name: "office" is the type with that key, not one that is named so
        foreach ([
            static fn(AbsenceType|WorkLocationType $c) => (string) $c->getId(),
            static fn(AbsenceType|WorkLocationType $c) => mb_strtolower($c->getKeyName()),
            static fn(AbsenceType|WorkLocationType $c) => mb_strtolower($c->getName()),
        ] as $field) {
            foreach ($candidates as $candidate) {
                if ($field($candidate) === $needle) {
                    return $candidate;
                }
            }
        }

        throw new ToolCallException($this->trans($errorKey, [
            '%value%'   => $value,
            '%choices%' => implode(', ', array_map(static fn(AbsenceType|WorkLocationType $c) => $c->getName(), $candidates)),
        ]));
    }

    public function now(): DateTimeImmutable
    {
        return DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone(self::timeZone());
    }

    public function today(): DateTimeImmutable
    {
        return LocalDay::start($this->now());
    }

    /**
     * A calendar day "YYYY-MM-DD" (also "today" and "yesterday"); null/empty means today.
     */
    public function parseDate(?string $value): DateTimeImmutable
    {
        $value = trim((string) $value);

        return match (strtolower($value)) {
            '', 'today'  => $this->today(),
            'yesterday'  => LocalDay::shift($this->today(), '-1 day'),
            default      => self::tryDate($value) ?? throw new ToolCallException($this->trans('mcp.error.invalid_date', ['%value%' => $value])),
        };
    }

    /**
     * A point in time in the current zone (the caller's, or the target user's for admins): "HH:MM" (on $day), "YYYY-MM-DD HH:MM", "YYYY-MM-DDTHH:MM[:SS]" or
     * RFC 3339 with offset. Seconds are dropped for the short forms. A local time that does not exist on that day (in
     * the gap of the switch to summer time) is rejected instead of being moved by an hour.
     *
     * Callers that still choose the day of a bare "HH:MM" (a night shift ending the next morning) pass $strict = false
     * to compare candidates — a time in the gap then stands for the moment the gap begins, so it sorts before every
     * time after the gap — and parse again strictly on the day they chose.
     */
    public function parseDateTime(string $value, DateTimeImmutable $day, bool $strict = true): DateTimeImmutable
    {
        $value = trim($value);

        if (preg_match('/^(\d{1,2})[:.](\d{2})$/', $value, $m) === 1 && (int) $m[1] < 24 && (int) $m[2] < 60) {
            $time = $day->setTime((int) $m[1], (int) $m[2]);
            if (self::isWallClock($time, (int) $m[1], (int) $m[2])) {
                return $time;
            }
            if (!$strict) {
                return self::gapStart($time);
            }
        }

        if (preg_match('/^(\d{4}-\d{2}-\d{2})[ T](\d{1,2}):(\d{2})(?::(\d{2}))?$/', $value, $m) === 1
            && ($date = self::tryDate($m[1])) !== null && (int) $m[2] < 24 && (int) $m[3] < 60 && (int) ($m[4] ?? 0) < 60) {
            $time = $date->setTime((int) $m[2], (int) $m[3], (int) ($m[4] ?? 0));
            if (self::isWallClock($time, (int) $m[2], (int) $m[3])) {
                return $time;
            }
            if (!$strict) {
                return self::gapStart($time);
            }
        }

        // PHP would roll impossible values over (2026-02-30 → March 2nd, 24:00 → the next day), so check them first;
        // offsets as RFC 3339 allows them (hour 00-23, minute 00-59), like the REST API
        if (preg_match('/^(\d{4}-\d{2}-\d{2})T(\d{2}):(\d{2})(?::(\d{2})(?:\.\d+)?)?(?:Z|[+-](?:[01]\d|2[0-3]):[0-5]\d)$/i', $value, $m) === 1
            && self::tryDate($m[1]) !== null && (int) $m[2] < 24 && (int) $m[3] < 60 && (int) ($m[4] ?? 0) < 60) {
            try {
                $parsed = new DateTimeImmutable($value)->setTimezone(self::timeZone());

                // entities store whole seconds
                return $parsed->setTime((int) $parsed->format('H'), (int) $parsed->format('i'), (int) $parsed->format('s'));
            } catch (\Exception) {
                // fall through to the error below
            }
        }

        throw new ToolCallException($this->trans('mcp.error.invalid_time', ['%value%' => $value]));
    }

    /** How far back a time still means "now" (get_status reports minutes, plus the model's round trip) */
    private const int NOW_TOLERANCE_PAST_SECONDS   = 180;
    private const int NOW_TOLERANCE_FUTURE_SECONDS = 60;

    /**
     * Times less than a minute ahead mean "now" — they must not fail as "in the future". For callers who may not change
     * past times, times from the last three minutes mean "now", too: models often send the current HH:MM they got from
     * get_status a little earlier, which must not be refused as a change of past times. Everybody else gets the time
     * they asked for.
     */
    public function earlierTimeOrNull(?DateTimeImmutable $at): ?DateTimeImmutable
    {
        if ($at === null) {
            return null;
        }

        $secondsAgo = $this->now()->getTimestamp() - $at->getTimestamp();
        if ($secondsAgo <= 0) {
            return $secondsAgo > -self::NOW_TOLERANCE_FUTURE_SECONDS ? null : $at;
        }

        return $secondsAgo < self::NOW_TOLERANCE_PAST_SECONDS && !$this->canChangePastTimes() ? null : $at;
    }

    /**
     * Whether the caller may change past times (admins always, regular users while the settings allow it).
     */
    public function canChangePastTimes(): bool
    {
        return !$this->enforceLocks() || $this->editPolicy->isEditingAllowed();
    }

    /**
     * Whether a time input is a bare "HH:MM" (without a date).
     */
    public static function isBareTime(string $value): bool
    {
        return preg_match('/^\d{1,2}[:.]\d{2}$/', trim($value)) === 1;
    }

    public static function formatDateTime(?DateTimeImmutable $value): ?string
    {
        return $value?->setTimezone(self::timeZone())->format(self::DATE_TIME);
    }

    /**
     * Seconds as "H:MM" (negative durations with a minus sign).
     */
    public function duration(int $seconds): string
    {
        return $seconds < 0 ? '-' . $this->calc->formatSeconds(-$seconds) : $this->calc->formatSeconds($seconds);
    }

    public function signedDuration(int $seconds): string
    {
        return $this->calc->formatSignedSeconds($seconds);
    }

    /**
     * @param array<string,string|int|float> $parameters
     */
    public function trans(string $key, array $parameters = []): string
    {
        return $this->translator->trans($key, $parameters);
    }

    public static function timeZone(): DateTimeZone
    {
        return new DateTimeZone(date_default_timezone_get());
    }

    /** The moment the clock jumped over a time that PHP moved forward because it lies in the gap */
    private static function gapStart(DateTimeImmutable $moved): DateTimeImmutable
    {
        // The first entry only describes the window start; whether a transition exactly at the window end is listed
        // depends on the zone data, so the window reaches one second past the moved time (02:00 is moved to the
        // transition itself)
        $timestamp   = $moved->getTimestamp();
        $transitions = $moved->getTimezone()->getTransitions($timestamp - 86400, $timestamp + 1) ?: [];
        $gapStart    = null;
        foreach (array_slice($transitions, 1) as $transition) {
            if ($transition['ts'] <= $timestamp) {
                $gapStart = $transition['ts'];
            }
        }

        return $gapStart === null ? $moved : $moved->setTimestamp($gapStart);
    }

    /** Whether the clock shows the time that was asked for (not so in the gap of the switch to summer time) */
    private static function isWallClock(DateTimeImmutable $time, int $hour, int $minute): bool
    {
        return (int) $time->format('G') === $hour && (int) $time->format('i') === $minute;
    }

    private static function tryDate(string $value): ?DateTimeImmutable
    {
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $value, self::timeZone());

        return $parsed !== false && $parsed->format('Y-m-d') === $value ? $parsed : null;
    }
}
