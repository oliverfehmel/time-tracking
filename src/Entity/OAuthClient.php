<?php

namespace App\Entity;

use App\Repository\OAuthClientRepository;
use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * An OAuth client (e.g. claude.ai, Claude Code) registered through dynamic client registration (RFC 7591) to connect
 * to the MCP server. Public clients have no secret and rely on PKCE; for confidential clients only the SHA-256 hash of
 * the secret is stored.
 */
#[ORM\Entity(repositoryClass: OAuthClientRepository::class)]
#[ORM\Table(name: 'oauth_client')]
#[ORM\UniqueConstraint(name: 'uniq_oauth_client_client_id', columns: ['client_id'])]
class OAuthClient
{
    public const string ID_PREFIX     = 'ttc_';
    public const string SECRET_PREFIX = 'tts_';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?DateTimeImmutable $lastUsedAt = null;

    /**
     * @param list<string> $redirectUris
     */
    public function __construct(
        #[ORM\Column(length: 64)]
        private string $clientId,

        #[ORM\Column(length: 100)]
        private string $name,

        #[ORM\Column(type: Types::JSON)]
        private array $redirectUris,

        #[ORM\Column(type: 'datetime_immutable')]
        private DateTimeImmutable $createdAt,

        #[ORM\Column(length: 64, nullable: true)]
        private ?string $clientSecretHash = null,
    ) {}

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getClientId(): string
    {
        return $this->clientId;
    }

    /**
     * Display name sent by the client itself during registration — not verified.
     */
    public function getName(): string
    {
        return $this->name;
    }

    /**
     * @return list<string>
     */
    public function getRedirectUris(): array
    {
        return array_values($this->redirectUris);
    }

    public function getCreatedAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function isConfidential(): bool
    {
        return $this->clientSecretHash !== null;
    }

    public function getClientSecretHash(): ?string
    {
        return $this->clientSecretHash;
    }

    public function getLastUsedAt(): ?DateTimeImmutable
    {
        return $this->lastUsedAt;
    }

    public function markUsed(DateTimeImmutable $now): void
    {
        $this->lastUsedAt = $now;
    }
}
