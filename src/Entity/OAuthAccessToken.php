<?php

namespace App\Entity;

use App\Repository\OAuthAccessTokenRepository;
use App\Security\BearerCredential;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

/**
 * Short-lived OAuth access token for the MCP endpoint (`Authorization: Bearer tto_…`). Only the SHA-256 hash is stored.
 */
#[ORM\Entity(repositoryClass: OAuthAccessTokenRepository::class)]
#[ORM\Table(name: 'oauth_access_token')]
#[ORM\UniqueConstraint(name: 'uniq_oauth_access_token_hash', columns: ['token_hash'])]
class OAuthAccessToken implements BearerCredential
{
    public const string PREFIX = 'tto_';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    public function __construct(
        #[ORM\ManyToOne(targetEntity: OAuthGrant::class)]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private OAuthGrant $grant,

        #[ORM\Column(length: 64)]
        private string $tokenHash,

        #[ORM\Column(type: 'datetime_immutable')]
        private DateTimeImmutable $expiresAt,
    ) {}

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getGrant(): OAuthGrant
    {
        return $this->grant;
    }

    public function getExpiresAt(): DateTimeImmutable
    {
        return $this->expiresAt;
    }

    public function isExpired(DateTimeImmutable $now): bool
    {
        return $this->expiresAt <= $now;
    }

    public function allowsWrite(): bool
    {
        return $this->grant->allowsWrite();
    }
}
