<?php

namespace App;

use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\HttpKernel\Kernel as BaseKernel;

class Kernel extends BaseKernel
{
    use MicroKernelTrait;

    /**
     * The whole app computes and displays in the organisation's time zone (APP_TIMEZONE): "today", day boundaries of
     * reports, times shown and entered. The database stores UTC, see {@see Doctrine\UtcDateTimeImmutableType}.
     */
    public function boot(): void
    {
        parent::boot();

        date_default_timezone_set((string) $this->getContainer()->getParameter('app.timezone'));
    }
}
