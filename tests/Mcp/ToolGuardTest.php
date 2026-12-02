<?php

namespace App\Tests\Mcp;

use App\Entity\AbsenceRequest;
use App\Entity\User;
use App\Mcp\Tool\AbsenceTools;
use App\Mcp\Tool\AdminTools;
use App\Mcp\Tool\ReportTools;
use App\Mcp\Tool\TimeEntryTools;
use App\Mcp\Tool\WorkLocationTools;
use App\Tests\Support\DatabaseTestCase;
use Mcp\Exception\ToolCallException;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * The checks the tools make themselves, behind the MCP transport: they still hold when the registry or the input
 * schema let a call through (another client, a future transport, a wrong registry configuration).
 */
final class ToolGuardTest extends DatabaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        self::mockTime('2026-11-05 10:00:00');
    }

    public function testAdminToolsRefuseRegularUsersEvenWhenCalledDirectly(): void
    {
        $pending = $this->factory->absenceRequest($this->factory->user(), $this->factory->absenceType(), '2026-11-20');
        $this->authenticate($this->factory->user());
        $tools = $this->service(AdminTools::class);

        foreach ([
            'users'   => static fn() => $tools->users(),
            'pending' => static fn() => $tools->pending(),
            'approve' => static fn() => $tools->approve($pending->getId()),
            'reject'  => static fn() => $tools->reject($pending->getId(), 'no'),
        ] as $name => $call) {
            self::assertSame('Nur Admins dürfen das.', $this->errorOf($call), $name);
        }

        $this->em->clear();
        self::assertSame(AbsenceRequest::STATUS_PENDING, $this->em->find(AbsenceRequest::class, $pending->getId())->getStatus());
    }

    public function testWritingWithoutABearerCredentialIsRefused(): void
    {
        // e.g. a session login: only bearer credentials carry a write scope
        $this->authenticate($this->factory->user());

        self::assertStringContainsString('nur lesen', $this->errorOf(fn() => $this->service(TimeEntryTools::class)->create('08:00', '09:00')));
        self::assertStringContainsString('nur lesen', $this->errorOf(fn() => $this->service(WorkLocationTools::class)->clear()));
    }

    public function testWithoutAuthenticationNothingIsRead(): void
    {
        self::assertSame('Nicht angemeldet.', $this->errorOf(fn() => $this->service(ReportTools::class)->report()));
    }

    public function testInvalidMonthAndStatusAreToolErrors(): void
    {
        $this->authenticate($this->factory->user());

        self::assertSame('Der Monat muss zwischen 1 und 12 liegen.', $this->errorOf(fn() => $this->service(ReportTools::class)->report(2026, 13)));
        self::assertSame('Der Monat muss zwischen 1 und 12 liegen.', $this->errorOf(fn() => $this->service(ReportTools::class)->report(2026, 0)));
        self::assertStringContainsString('pending, approved, rejected, cancelled', $this->errorOf(fn() => $this->service(AbsenceTools::class)->list(status: 'open')));
    }

    private function authenticate(User $user): void
    {
        $this->service('security.token_storage')->setToken(new UsernamePasswordToken($user, 'mcp', $user->getRoles()));
    }

    private function errorOf(callable $call): string
    {
        try {
            $call();
        } catch (ToolCallException $e) {
            return $e->getMessage();
        }

        self::fail('No tool error');
    }
}
