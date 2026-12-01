<?php

namespace App;

use DateTimeZone;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\HttpKernel\Kernel as BaseKernel;

class Kernel extends BaseKernel
{
    use MicroKernelTrait;

    /**
     * The app computes and displays in the PHP default time zone: the organisation's APP_TIMEZONE, switched per request
     * to the user's personal zone (see Service\UserTimeZone). The database stores UTC, see
     * {@see Doctrine\UtcDateTimeImmutableType}.
     */
    public function boot(): void
    {
        parent::boot();

        $zone = (string) $this->getContainer()->getParameter('app.timezone');
        if (!in_array($zone, DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true)) {
            throw new \InvalidArgumentException(sprintf('APP_TIMEZONE "%s" is not a time zone identifier; use one like "Europe/Berlin" or "UTC".', $zone));
        }

        date_default_timezone_set($zone);
    }
}
