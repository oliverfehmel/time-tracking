<?php

namespace App\EventListener;

use App\Entity\User;
use App\Service\UserTimeZone;
use Mcp\Event\RequestEvent as McpRequestEvent;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Every request works in the time zone of the authenticated user (web UI, REST API and MCP alike; while impersonating,
 * the impersonated user's). Runs right after the firewall (priority 8) has authenticated the token.
 */
final readonly class UserTimeZoneListener
{
    public function __construct(
        private Security $security,
        private UserTimeZone $timeZone,
    ) {}

    #[AsEventListener(event: KernelEvents::REQUEST, priority: 7)]
    public function onRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $this->applyCaller();
    }

    /**
     * MCP: before every JSON-RPC request — also each message of a batch, which shares one HTTP request — back to the
     * caller's zone. A previous tool call may have switched to another user's (McpContext::targetUser(),
     * switchToOwner()), and nothing switches back otherwise.
     */
    #[AsEventListener(event: McpRequestEvent::class)]
    public function onMcpRequest(): void
    {
        $this->applyCaller();
    }

    private function applyCaller(): void
    {
        $user = $this->security->getUser();
        $this->timeZone->apply($user instanceof User ? $user : null);
    }

    /**
     * Back to the organisation's zone once the response is sent (not earlier: streamed responses still render), so
     * nothing that runs later in the same process inherits the user's zone.
     */
    #[AsEventListener(event: KernelEvents::TERMINATE)]
    public function onTerminate(): void
    {
        $this->timeZone->apply(null);
    }
}
