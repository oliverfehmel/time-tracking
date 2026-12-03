<?php

namespace App\Tests\EventListener;

use App\Api\ApiProblem;
use App\Entity\ApiToken;
use App\Entity\User;
use App\EventListener\ApiRequestListener;
use App\Security\ApiTokenHandler;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

final class ApiRequestListenerTest extends TestCase
{
    public function testReadOnlyTokenMayOnlyRead(): void
    {
        $listener = new ApiRequestListener();
        $token    = new ApiToken(new User(), 'x', str_repeat('a', 64), 'tt_x', ApiToken::SCOPE_READ, new DateTimeImmutable());

        $get = Request::create('/api/v1/time-entries');
        $get->attributes->set(ApiTokenHandler::REQUEST_ATTRIBUTE, $token);
        $listener->enforceTokenScope($this->event($get));

        $post = Request::create('/api/v1/time-entries', 'POST');
        $post->attributes->set(ApiTokenHandler::REQUEST_ATTRIBUTE, $token);

        $this->expectException(ApiProblem::class);
        $listener->enforceTokenScope($this->event($post));
    }

    private function event(Request $request): RequestEvent
    {
        return new RequestEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST);
    }
}
