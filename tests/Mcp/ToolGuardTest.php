<?php

namespace App\Tests\Mcp;

use App\Entity\AbsenceQuota;
use App\Entity\AbsenceRequest;
use App\Entity\Holiday;
use App\Entity\User;
use App\Mcp\Tool\AbsenceTools;
use App\Mcp\Tool\AdminAbsenceRequestTools;
use App\Mcp\Tool\AdminAbsenceTypeTools;
use App\Mcp\Tool\AdminHolidayTools;
use App\Mcp\Tool\AdminSettingsTools;
use App\Mcp\Tool\AdminUserTools;
use App\Mcp\Tool\AdminWorkLocationTypeTools;
use App\Mcp\Tool\ReportTools;
use App\Mcp\Tool\TimeEntryTools;
use App\Mcp\Tool\WorkLocationTools;
use App\Security\BearerCredential;
use App\Tests\Support\DatabaseTestCase;
use Mcp\Exception\ToolCallException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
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
        $other   = $this->factory->user(name: 'Unchanged');
        $type    = $this->factory->absenceType();
        $pending = $this->factory->absenceRequest($other, $type, '2026-11-20');
        $holiday = $this->factory->holiday('2026-12-24', [$other], name: 'Unchanged holiday');
        $this->factory->workLocationType('guard_location');
        $this->authenticate($this->factory->user());
        $this->withWriteCredential();

        $requests  = $this->service(AdminAbsenceRequestTools::class);
        $users     = $this->service(AdminUserTools::class);
        $holidays  = $this->service(AdminHolidayTools::class);
        $types     = $this->service(AdminAbsenceTypeTools::class);
        $locations = $this->service(AdminWorkLocationTypeTools::class);
        $settings  = $this->service(AdminSettingsTools::class);
        $u         = $other->getId();

        foreach ([
            'pending'         => static fn() => $requests->pending(),
            'approve'         => static fn() => $requests->approve($pending->getId()),
            'reject'          => static fn() => $requests->reject($pending->getId(), 'no'),
            'users'           => static fn() => $users->users(),
            'createUser'      => static fn() => $users->create('new@example.test', 'New', 'secret123', 480),
            'updateUser'      => static fn() => $users->update($u, name: 'Changed'),
            'deleteUser'      => static fn() => $users->delete($u),
            'holidays'        => static fn() => $holidays->list(),
            'createHoliday'   => static fn() => $holidays->create('New', '2026-12-31'),
            'updateHoliday'   => static fn() => $holidays->update($holiday->getId(), name: 'Changed'),
            'deleteHoliday'   => static fn() => $holidays->delete($holiday->getId()),
            'types'           => static fn() => $types->types(),
            'createType'      => static fn() => $types->createType('New', 'new_type'),
            'updateType'      => static fn() => $types->updateType($type->getKeyName(), name: 'Changed'),
            'quotas'          => static fn() => $types->quotas(),
            'setQuota'        => static fn() => $types->setQuota($u, $type->getKeyName(), 5),
            'removeQuota'     => static fn() => $types->removeQuota($u, $type->getKeyName()),
            'locations'       => static fn() => $locations->types(),
            'createLocation'  => static fn() => $locations->create('New', 'new_location'),
            'updateLocation'  => static fn() => $locations->update('guard_location', name: 'Changed'),
            'settings'        => static fn() => $settings->get(),
            'updateSettings'  => static fn() => $settings->update(autoPauseAfterSixHours: 30),
            'uploadLogo'      => static fn() => $settings->uploadLogo(base64_encode('x')),
        ] as $name => $call) {
            self::assertSame('Nur Admins dürfen das.', $this->errorOf($call), $name);
        }

        $this->em->clear();
        self::assertSame(AbsenceRequest::STATUS_PENDING, $this->em->find(AbsenceRequest::class, $pending->getId())->getStatus());
        self::assertSame('Unchanged', $this->em->find(User::class, $u)->getName());
        self::assertSame('Unchanged holiday', $this->em->find(Holiday::class, $holiday->getId())->getName());
        self::assertSame([], $this->em->getRepository(AbsenceQuota::class)->findBy(['user' => $u]));
    }

    public function testInputOutsideTheSchemaIsAToolError(): void
    {
        $this->authenticate($this->factory->admin());
        $this->withWriteCredential();
        $settings = $this->service(AdminSettingsTools::class);

        self::assertStringContainsString('disabled, admins, all', $this->errorOf(static fn() => $settings->update(apiAccess: 'nobody')));
        self::assertStringContainsString('Ungültige Eingabe', $this->errorOf(static fn() => $settings->update(autoPauseAfterSixHours: -5)));
        self::assertStringContainsString('dailyWorkMinutes:', $this->errorOf(fn() => $this->service(AdminUserTools::class)->create('x@example.test', 'X', 'secret123', 5000)));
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

    /**
     * A request authenticated with a read/write bearer credential, so writing tools get past assertCanWrite().
     */
    private function withWriteCredential(): void
    {
        $request = new Request();
        $request->attributes->set(BearerCredential::REQUEST_ATTRIBUTE, new class implements BearerCredential {
            public function allowsWrite(): bool
            {
                return true;
            }
        });
        $this->service(RequestStack::class)->push($request);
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
