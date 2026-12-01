<?php

namespace App\Security\OAuth;

use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Discovery documents and URLs of the MCP endpoint and its authorization server. URLs are absolute and derived from
 * the current request (host and scheme behind trusted reverse proxies), so the issuer is the URL clients connected to.
 */
final readonly class OAuthMetadata
{
    public const string MCP_ROUTE = '_mcp_endpoint_default';

    public function __construct(private UrlGeneratorInterface $urls) {}

    public function resource(): string
    {
        return $this->urls->generate(self::MCP_ROUTE, [], UrlGeneratorInterface::ABSOLUTE_URL);
    }

    public function issuer(): string
    {
        return rtrim($this->urls->generate('_home', [], UrlGeneratorInterface::ABSOLUTE_URL), '/');
    }

    public function protectedResourceMetadataUrl(): string
    {
        return $this->urls->generate('_oauth_protected_resource_mcp', [], UrlGeneratorInterface::ABSOLUTE_URL);
    }

    /**
     * Values a "resource" parameter (RFC 8707) may carry: the MCP endpoint, or the bare server URL some clients send.
     *
     * @return list<string>
     */
    public function acceptedResources(): array
    {
        return [$this->resource(), $this->issuer()];
    }

    /**
     * OAuth 2.0 Protected Resource Metadata (RFC 9728) of the MCP endpoint.
     *
     * @return array<string,mixed>
     */
    public function protectedResource(): array
    {
        return [
            'resource'                 => $this->resource(),
            'authorization_servers'    => [$this->issuer()],
            'scopes_supported'         => OAuthScope::ALL,
            'bearer_methods_supported' => ['header'],
            'resource_name'            => 'Time Tracking MCP',
        ];
    }

    /**
     * OAuth 2.0 Authorization Server Metadata (RFC 8414).
     *
     * @return array<string,mixed>
     */
    public function authorizationServer(): array
    {
        return [
            'issuer'                                         => $this->issuer(),
            'authorization_endpoint'                         => $this->urls->generate('_oauth_authorize', [], UrlGeneratorInterface::ABSOLUTE_URL),
            'token_endpoint'                                 => $this->urls->generate('_oauth_token', [], UrlGeneratorInterface::ABSOLUTE_URL),
            'registration_endpoint'                          => $this->urls->generate('_oauth_register', [], UrlGeneratorInterface::ABSOLUTE_URL),
            'revocation_endpoint'                            => $this->urls->generate('_oauth_revoke', [], UrlGeneratorInterface::ABSOLUTE_URL),
            'scopes_supported'                               => OAuthScope::ALL,
            'response_types_supported'                       => ['code'],
            'response_modes_supported'                       => ['query'],
            'grant_types_supported'                          => OAuthServer::GRANT_TYPES,
            'token_endpoint_auth_methods_supported'          => OAuthServer::AUTH_METHODS,
            'revocation_endpoint_auth_methods_supported'     => OAuthServer::AUTH_METHODS,
            'code_challenge_methods_supported'               => ['S256'],
            'authorization_response_iss_parameter_supported' => true,
        ];
    }
}
