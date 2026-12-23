<?php

namespace App\Tests\EventListener;

use App\Tests\Support\FunctionalTestCase;
use Monolog\Handler\TestHandler;
use PHPUnit\Framework\Attributes\TestWith;

/**
 * Rejected requests reach the production log, which starts at the level "error" (framework.exceptions).
 */
final class RejectedRequestLogTest extends FunctionalTestCase
{
    #[TestWith(['/admin/users', 403])]
    #[TestWith(['/?_switch_user[]=x', 400])]
    public function testRejectedRequestsAreLoggedAsErrors(string $path, int $status): void
    {
        $this->loginAs($this->factory->user());
        $log = new TestHandler();
        static::getContainer()->get('monolog.logger.request')->pushHandler($log);

        $this->client->request('GET', $path);

        self::assertResponseStatusCodeSame($status);
        self::assertTrue($log->hasErrorThatContains('Uncaught PHP Exception'));
    }
}
