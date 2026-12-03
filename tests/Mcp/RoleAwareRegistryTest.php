<?php

namespace App\Tests\Mcp;

use App\Entity\User;
use App\Mcp\RoleAwareRegistry;
use App\Tests\Support\DatabaseTestCase;
use Mcp\Capability\Registry;
use Mcp\Exception\ToolNotFoundException;
use Mcp\Schema\Tool;
use Mcp\Schema\ToolAnnotations;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * The registry decorator that hides admin_* tools from everybody but admins — listing, lookup and paging.
 */
final class RoleAwareRegistryTest extends DatabaseTestCase
{
    private RoleAwareRegistry $registry;

    protected function setUp(): void
    {
        parent::setUp();

        $inner = new Registry();
        foreach (['admin_approve', 'get_status', 'admin_list_users', 'list_holidays'] as $name) {
            $inner->registerTool(new Tool($name, null, ['type' => 'object'], null, new ToolAnnotations()), static fn() => []);
        }
        $this->registry = new RoleAwareRegistry($inner, $this->service(Security::class));
    }

    public function testRegularUsersNeitherSeeNorReachAdminTools(): void
    {
        $this->authenticate($this->factory->user());

        $page = $this->registry->getTools(1);
        self::assertSame(['get_status', 'list_holidays'], self::names($page->references), 'one page, whatever the page size');
        self::assertNull($page->nextCursor);
        self::assertSame([], $this->registry->getTools(1, base64_encode('1'))->references, 'nothing after the only page');

        self::assertTrue($this->registry->hasTool('get_status'));
        self::assertSame('get_status', $this->registry->getTool('get_status')->tool->name);
        self::assertFalse($this->registry->hasTool('admin_list_users'));
        self::assertFalse($this->registry->hasTool('unknown'));

        $this->expectException(ToolNotFoundException::class);
        $this->registry->getTool('admin_list_users');
    }

    public function testWithoutAuthenticationAdminToolsStayHidden(): void
    {
        self::assertSame(['get_status', 'list_holidays'], self::names($this->registry->getTools()->references));
        self::assertFalse($this->registry->hasTool('admin_approve'));
    }

    public function testAdminsGetEveryToolWithTheInnerPaging(): void
    {
        $this->authenticate($this->factory->admin());

        $first = $this->registry->getTools(3);
        self::assertSame(['admin_approve', 'get_status', 'admin_list_users'], self::names($first->references));
        self::assertNotNull($first->nextCursor);
        self::assertSame(['list_holidays'], self::names($this->registry->getTools(3, $first->nextCursor)->references));

        self::assertTrue($this->registry->hasTool('admin_list_users'));
        self::assertSame('admin_list_users', $this->registry->getTool('admin_list_users')->tool->name);
    }

    private function authenticate(User $user): void
    {
        $this->service('security.token_storage')->setToken(new UsernamePasswordToken($user, 'mcp', $user->getRoles()));
    }

    /**
     * @param array<Tool> $tools
     * @return list<string>
     */
    private static function names(array $tools): array
    {
        return array_values(array_map(static fn(Tool $tool) => $tool->name, $tools));
    }
}
