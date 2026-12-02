<?php

namespace App\Tests\Controller;

use App\Entity\ApiToken;
use App\Security\ApiTokenManager;
use App\Tests\Support\FunctionalTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Every admin route (`/admin/*`, `/settings`) is closed to regular users and anonymous visitors.
 */
final class AdminAccessTest extends FunctionalTestCase
{
    /**
     * Admin routes with the placeholders filled in by {@see self::path()}.
     */
    private const array ROUTES = [
        '_admin_users_index'               => ['GET', '/admin/users'],
        '_admin_users_new'                 => ['GET', '/admin/users/new'],
        '_admin_users_edit'                => ['GET', '/admin/users/{user}/edit'],
        '_admin_users_delete'              => ['POST', '/admin/users/{user}/delete'],
        '_admin_users_api_token_revoke'    => ['POST', '/admin/users/api-tokens/{token}/revoke'],
        '_admin_users_oauth_grant_revoke'  => ['POST', '/admin/users/oauth-grants/{grant}/revoke'],
        '_admin_holiday_index'             => ['GET', '/admin/holidays'],
        '_admin_holiday_new'               => ['GET', '/admin/holidays/new'],
        '_admin_holiday_edit'              => ['GET', '/admin/holidays/{holiday}/edit'],
        '_admin_holiday_delete'            => ['POST', '/admin/holidays/{holiday}/delete'],
        '_admin_absence_type_index'        => ['GET', '/admin/absence-types'],
        '_admin_absence_type_new'          => ['GET', '/admin/absence-types/new'],
        '_admin_absence_type_edit'         => ['GET', '/admin/absence-types/{type}/edit'],
        '_admin_absence_quota_index'       => ['GET', '/admin/absence-quotas'],
        '_admin_absence_quota_new'         => ['GET', '/admin/absence-quotas/new'],
        '_admin_absence_quota_edit'        => ['GET', '/admin/absence-quotas/{quota}/edit'],
        '_admin_absence_approvals'         => ['GET', '/admin/absence/approvals'],
        '_admin_absence_approve'           => ['POST', '/admin/absence/{request}/approve'],
        '_admin_absence_reject'            => ['POST', '/admin/absence/{request}/reject'],
        '_admin_time_users'                => ['GET', '/admin/time-tracking'],
        '_admin_time_user_year'            => ['GET', '/admin/time-tracking/{user}/2030'],
        '_admin_work_location_type_index'  => ['GET', '/admin/work-location-types'],
        '_admin_work_location_type_new'    => ['GET', '/admin/work-location-types/new'],
        '_admin_work_location_type_edit'   => ['GET', '/admin/work-location-types/{locationType}/edit'],
        '_settings_edit'                   => ['GET', '/settings'],
    ];

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function adminRoutes(): iterable
    {
        foreach (self::ROUTES as $name => $route) {
            yield $name => $route;
        }
    }

    #[DataProvider('adminRoutes')]
    public function testRegularUserIsForbidden(string $method, string $path): void
    {
        $path = $this->path($path);
        $this->loginAs($this->factory->user());

        $this->client->request($method, $path, ['_token' => 'irrelevant']);

        self::assertResponseStatusCodeSame(403);
    }

    #[DataProvider('adminRoutes')]
    public function testAnonymousVisitorIsSentToLogin(string $method, string $path): void
    {
        $path = $this->path($path);

        $this->client->request($method, $path, ['_token' => 'irrelevant']);

        self::assertResponseRedirects('/login');
    }

    /**
     * State-changing routes are covered by the controller tests.
     *
     * @return iterable<string, array{string}>
     */
    public static function adminPages(): iterable
    {
        foreach (self::ROUTES as $name => [$method, $path]) {
            if ($method === 'GET') {
                yield $name => [$path];
            }
        }
    }

    #[DataProvider('adminPages')]
    public function testAdminCanOpenPages(string $path): void
    {
        $path = $this->path($path);
        $this->loginAs($this->factory->admin());

        $this->client->request('GET', $path);

        self::assertResponseIsSuccessful();
    }

    /**
     * Fails when a new admin route is added without being listed here.
     */
    public function testEveryAdminRouteIsListed(): void
    {
        $adminRoutes = [];
        foreach (static::getContainer()->get(RouterInterface::class)->getRouteCollection() as $name => $route) {
            if (str_starts_with($route->getPath(), '/admin') || str_starts_with($route->getPath(), '/settings')) {
                $adminRoutes[] = $name;
            }
        }
        sort($adminRoutes);
        $listed = array_keys(self::ROUTES);
        sort($listed);

        self::assertSame($adminRoutes, $listed);
    }

    /**
     * The tests above mostly hit `access_control` (`^/admin` in security.yaml) before a controller runs; the
     * controllers must still carry their own check (convention, and the only check for `/settings`).
     */
    public function testEveryAdminControllerRequiresTheAdminRole(): void
    {
        $controllers = [];
        foreach (static::getContainer()->get(RouterInterface::class)->getRouteCollection() as $name => $route) {
            if (array_key_exists($name, self::ROUTES)) {
                $controllers[] = explode('::', (string) $route->getDefault('_controller'))[0];
            }
        }

        foreach (array_unique($controllers) as $class) {
            $roles = array_map(
                static fn(\ReflectionAttribute $attribute) => $attribute->getArguments()[0] ?? null,
                new \ReflectionClass($class)->getAttributes(IsGranted::class),
            );
            self::assertContains('ROLE_ADMIN', $roles, $class . ' lacks #[IsGranted(\'ROLE_ADMIN\')]');
        }
    }

    /**
     * Creates the records the route needs, so that every page renders for admins (and so the access tests do not
     * depend on the order of the access check and the entity lookup).
     */
    private function path(string $template): string
    {
        $user      = $this->factory->user();
        $type      = $this->factory->absenceType();
        [$token]   = static::getContainer()->get(ApiTokenManager::class)->create($user, 'cli', ApiToken::SCOPE_READ, null);

        return strtr($template, [
            '{user}'         => (string) $user->getId(),
            '{token}'        => (string) $token->getId(),
            '{grant}'        => (string) $this->factory->oauthGrant($user)->getId(),
            '{holiday}'      => (string) $this->factory->holiday('2030-12-24', [$user])->getId(),
            '{type}'         => (string) $type->getId(),
            '{quota}'        => (string) $this->factory->quota($user, $type, 2030, 30)->getId(),
            '{request}'      => (string) $this->factory->absenceRequest($user, $type, '2030-03-04')->getId(),
            '{locationType}' => (string) $this->factory->workLocationType()->getId(),
        ]);
    }
}
