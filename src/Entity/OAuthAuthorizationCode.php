<?php

namespace App\Entity;

use App\Repository\OAuthAuthorizationCodeRepository;
use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * One-time authorization code of the authorization code flow with PKCE. Only the SHA-256 hash is stored. After the
 * exchange the code remembers the grant it created, so a replayed code can revoke that grant.
 */
#[ORM\Entity(repositoryClass: OAuthAuthorizationCodeRepository::class)]
#[ORM\Table(name: 'oauth_authorization_code')]
#[ORM\UniqueConstraint(name: 'uniq_oauth_code_hash', columns: ['code_hash'])]
class OAuthAuthorizationCode
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: OAuthGrant::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?OAuthGrant $grant = null;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?DateTimeImmutable $usedAt = null;

    public function __construct(
        #[ORM\ManyToOne(targetEntity: OAuthClient::class)]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private OAuthClient $client,

        #[ORM\ManyToOne(targetEntity: User::class)]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private User $user,

        #[ORM\Column(length: 64)]
        private string $codeHash,

        #[ORM\Column(type: Types::TEXT)]
        private string $redirectUri,

        /** base64url(SHA-256(code_verifier)) */
        #[ORM\Column(length: 128)]
        private string $codeChallenge,

        #[ORM\Column(length: 20)]
        private string $scope,

        #[ORM\Column(type: 'datetime_immutable')]
        private DateTimeImmutable $expiresAt,
    ) {}

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getClient(): OAuthClient
    {
        return $this->client;
    }

    public function getUser(): User
    {
        return $this->user;
    }

    public function getRedirectUri(): string
    {
        return $this->redirectUri;
    }

    public function getCodeChallenge(): string
    {
        return $this->codeChallenge;
    }

    public function getScope(): string
    {
        return $this->scope;
    }

    public function isExpired(DateTimeImmutable $now): bool
    {
        return $this->expiresAt <= $now;
    }

    public function isUsed(): bool
    {
        return $this->usedAt !== null;
    }

    public function getGrant(): ?OAuthGrant
    {
        return $this->grant;
    }

    public function markUsed(OAuthGrant $grant, DateTimeImmutable $now): void
    {
        $this->grant  = $grant;
        $this->usedAt = $now;
    }
}
