<?php

namespace App\Entity;

use App\Repository\OAuthGrantRepository;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

/**
 * A user's consent for an OAuth client — shown as "connected app" in the profile. Owns the refresh token and the
 * short-lived access tokens; revoking deletes the row and with it every token.
 *
 * The refresh token rotates on every use. It names its family (this grant) and generation and is signed with the app
 * secret (see {@see \App\Security\OAuth\OAuthServer}), so the database only stores family and generation, and a token
 * of any older generation is recognised as reuse.
 */
#[ORM\Entity(repositoryClass: OAuthGrantRepository::class)]
#[ORM\Table(name: 'oauth_grant')]
#[ORM\UniqueConstraint(name: 'uniq_oauth_grant_refresh_family', columns: ['refresh_token_family'])]
class OAuthGrant
{
    /** lastUsedAt is written at most this often to avoid a database write per request */
    private const int LAST_USED_RESOLUTION_SECONDS = 60;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?DateTimeImmutable $lastUsedAt = null;

    /** Generation of the current refresh token; starts at 1 and grows with every rotation */
    #[ORM\Column]
    private int $refreshTokenGeneration = 1;

    /** Until then the previous generation is answered with the current token (parallel refreshes of one client) */
    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?DateTimeImmutable $previousGenerationValidUntil = null;

    public function __construct(
        #[ORM\ManyToOne(targetEntity: User::class)]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private User $user,

        #[ORM\ManyToOne(targetEntity: OAuthClient::class)]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private OAuthClient $client,

        /** {@see ApiToken::SCOPE_READ} or {@see ApiToken::SCOPE_READ_WRITE} */
        #[ORM\Column(length: 20)]
        private string $scope,

        /** Random identifier of the refresh token family, part of every refresh token of this grant */
        #[ORM\Column(length: 32)]
        private string $refreshTokenFamily,

        #[ORM\Column(type: 'datetime_immutable')]
        private DateTimeImmutable $refreshTokenExpiresAt,

        #[ORM\Column(type: 'datetime_immutable')]
        private DateTimeImmutable $createdAt,
    ) {}

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getUser(): User
    {
        return $this->user;
    }

    public function getClient(): OAuthClient
    {
        return $this->client;
    }

    public function getScope(): string
    {
        return $this->scope;
    }

    public function allowsWrite(): bool
    {
        return $this->scope === ApiToken::SCOPE_READ_WRITE;
    }

    public function getCreatedAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getRefreshTokenFamily(): string
    {
        return $this->refreshTokenFamily;
    }

    public function getRefreshTokenGeneration(): int
    {
        return $this->refreshTokenGeneration;
    }

    public function getRefreshTokenExpiresAt(): DateTimeImmutable
    {
        return $this->refreshTokenExpiresAt;
    }

    public function isExpired(DateTimeImmutable $now): bool
    {
        return $this->refreshTokenExpiresAt <= $now;
    }

    /**
     * Whether a token of the previous generation is still answered with the current one.
     */
    public function isPreviousGenerationInGracePeriod(DateTimeImmutable $now): bool
    {
        return $this->previousGenerationValidUntil !== null && $this->previousGenerationValidUntil > $now;
    }

    /**
     * Moves to the next generation; tokens of the replaced one are accepted until $graceUntil.
     */
    public function rotateRefreshToken(DateTimeImmutable $expiresAt, DateTimeImmutable $graceUntil): void
    {
        ++$this->refreshTokenGeneration;
        $this->refreshTokenExpiresAt        = $expiresAt;
        $this->previousGenerationValidUntil = $graceUntil;
    }

    public function getLastUsedAt(): ?DateTimeImmutable
    {
        return $this->lastUsedAt;
    }

    /**
     * @return bool whether lastUsedAt changed (and needs to be flushed)
     */
    public function markUsed(DateTimeImmutable $now): bool
    {
        if ($this->lastUsedAt !== null && $now->getTimestamp() - $this->lastUsedAt->getTimestamp() < self::LAST_USED_RESOLUTION_SECONDS) {
            return false;
        }

        $this->lastUsedAt = $now;

        return true;
    }
}
