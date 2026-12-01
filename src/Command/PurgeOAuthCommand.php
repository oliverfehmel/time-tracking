<?php

namespace App\Command;

use App\Security\OAuth\OAuthServer;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Housekeeping for the MCP OAuth server; suitable for a daily cron job. The server also cleans up opportunistically
 * (expired access tokens on refresh, abandoned registrations on registration), so running it is optional.
 */
#[AsCommand(name: 'app:oauth:purge', description: 'Delete expired OAuth codes, tokens and connections and abandoned client registrations')]
final class PurgeOAuthCommand
{
    public function __construct(private readonly OAuthServer $server) {}

    public function __invoke(SymfonyStyle $io): int
    {
        $deleted = $this->server->purge();

        $io->success(sprintf(
            'Deleted %d authorization codes, %d access tokens, %d connections and %d client registrations.',
            $deleted['codes'],
            $deleted['accessTokens'],
            $deleted['grants'],
            $deleted['clients'],
        ));

        return Command::SUCCESS;
    }
}
