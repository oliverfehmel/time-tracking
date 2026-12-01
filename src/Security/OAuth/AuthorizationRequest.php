<?php

namespace App\Security\OAuth;

use App\Entity\OAuthClient;

/**
 * A validated authorization request (GET/POST /oauth/authorize).
 */
final readonly class AuthorizationRequest
{
    /**
     * @param list<string> $scopes
     */
    public function __construct(
        public OAuthClient $client,
        public string $redirectUri,
        public ?string $state,
        public string $codeChallenge,
        public array $scopes,
        public ?string $resource,
    ) {}

    public function wantsWrite(): bool
    {
        return OAuthScope::wantsWrite($this->scopes);
    }

    /**
     * The request parameters, to carry them through the consent form.
     *
     * @return array<string,string>
     */
    public function toParameters(): array
    {
        return array_filter([
            'response_type'         => 'code',
            'client_id'             => $this->client->getClientId(),
            'redirect_uri'          => $this->redirectUri,
            'state'                 => $this->state,
            'code_challenge'        => $this->codeChallenge,
            'code_challenge_method' => 'S256',
            'scope'                 => implode(' ', $this->scopes),
            'resource'              => $this->resource,
        ], static fn(?string $value) => $value !== null);
    }
}
