<?php

namespace App\Tests\Service;

use App\Entity\ExternalAccess;
use App\Entity\Settings;
use App\Entity\User;
use App\Repository\SettingsRepository;
use App\Service\ExternalAccessPolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ExternalAccessPolicyTest extends TestCase
{
    /**
     * @return iterable<string, array{ExternalAccess, bool, bool}>
     */
    public static function matrix(): iterable
    {
        yield 'disabled, user'  => [ExternalAccess::Disabled, false, false];
        yield 'disabled, admin' => [ExternalAccess::Disabled, true, false];
        yield 'admins, user'    => [ExternalAccess::Admins, false, false];
        yield 'admins, admin'   => [ExternalAccess::Admins, true, true];
        yield 'all, user'       => [ExternalAccess::Everyone, false, true];
        yield 'all, admin'      => [ExternalAccess::Everyone, true, true];
    }

    #[DataProvider('matrix')]
    public function testApiAndMcpFollowTheirOwnSetting(ExternalAccess $access, bool $admin, bool $allowed): void
    {
        $user = new User();
        $user->setRoles($admin ? ['ROLE_ADMIN'] : []);

        // Each path reads only its own setting: the other one is set to the opposite extreme
        $apiPolicy = $this->policy(api: $access, mcp: $allowed ? ExternalAccess::Disabled : ExternalAccess::Everyone);
        self::assertSame($allowed, $apiPolicy->allowsApi($user));

        $mcpPolicy = $this->policy(api: $allowed ? ExternalAccess::Disabled : ExternalAccess::Everyone, mcp: $access);
        self::assertSame($allowed, $mcpPolicy->allowsMcp($user));
    }

    public function testMcpIsEnabledUnlessDisabledForEverybody(): void
    {
        self::assertFalse($this->policy(api: ExternalAccess::Everyone, mcp: ExternalAccess::Disabled)->isMcpEnabled());
        self::assertTrue($this->policy(api: ExternalAccess::Disabled, mcp: ExternalAccess::Admins)->isMcpEnabled());
        self::assertTrue($this->policy(api: ExternalAccess::Disabled, mcp: ExternalAccess::Everyone)->isMcpEnabled());
    }

    private function policy(ExternalAccess $api, ExternalAccess $mcp): ExternalAccessPolicy
    {
        $settings = new Settings();
        $settings->setApiAccess($api);
        $settings->setMcpAccess($mcp);
        $repo = $this->createStub(SettingsRepository::class);
        $repo->method('getOrCreate')->willReturn($settings);

        return new ExternalAccessPolicy($repo);
    }
}
