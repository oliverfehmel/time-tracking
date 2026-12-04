<?php

namespace App\Service;

use App\Entity\User;
use DateTimeZone;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Twig\Environment;
use Twig\Extension\CoreExtension;

/**
 * The time zone the app works in for a user: their personal one, or the organisation's default (APP_TIMEZONE).
 *
 * The app computes and displays in the PHP default time zone ("today", day boundaries, Twig dates, forms, API, MCP),
 * and the database stores UTC. {@see apply()} switches that default — at the start of every request to the
 * authenticated user, and to another user whose data an admin works on (API userId, MCP userId, admin year report), so
 * a user's days are always their own local days. Switch before loading the user's time entries: hydrated values keep
 * the zone they were read in. To work on several users in a row (e.g. a list), use {@see runAs()}, which switches back
 * to the zone that was in effect before.
 */
final readonly class UserTimeZone
{
    public function __construct(
        #[Autowire(param: 'app.timezone')]
        private string $defaultZone,
        private Environment $twig,
    ) {}

    public function defaultZone(): string
    {
        return $this->defaultZone;
    }

    /**
     * The user's effective time zone; an unknown stored identifier falls back to the default.
     */
    public function zoneOf(?User $user): string
    {
        $zone = $user?->getTimeZone();

        return $zone !== null && self::isIdentifier($zone) ? $zone : $this->defaultZone;
    }

    /**
     * Whether PHP knows $zone as a time zone identifier — also a legacy alias such as Europe/Kiev, but no offset or
     * abbreviation. Deliberately not DateTimeZone::listIdentifiers(): its legacy entries differ between PHP builds.
     */
    public static function isIdentifier(string $zone): bool
    {
        try {
            return (new DateTimeZone($zone))->__serialize()['timezone_type'] === 3;
        } catch (\Exception) {
            return false;
        }
    }

    public function apply(?User $user): void
    {
        $zone = $this->zoneOf($user);
        date_default_timezone_set($zone);
        $this->twig->getExtension(CoreExtension::class)->setTimezone($zone);
    }

    /**
     * Runs $work in the user's zone and switches back to the zone that was in effect before (PHP's and Twig's), also
     * when $work throws.
     *
     * @template T
     * @param callable(): T $work
     * @return T
     */
    public function runAs(?User $user, callable $work): mixed
    {
        $twig         = $this->twig->getExtension(CoreExtension::class);
        $previousPhp  = date_default_timezone_get();
        $previousTwig = $twig->getTimezone();
        $this->apply($user);

        try {
            return $work();
        } finally {
            date_default_timezone_set($previousPhp);
            $twig->setTimezone($previousTwig);
        }
    }
}
