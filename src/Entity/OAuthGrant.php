<?php

namespace App\Entity;

use App\Repository\OAuthGrantRepository;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

/**
 * A user's consent for an OAuth client — shown as "connected app" in the profile. Holds the current refresh token
 * (hashed, rotated on every use) and owns the short-lived access tokens; revoking deletes the row and with it every
 * token.
 */
#[ORM\Entity(repositoryClass: OAuthGrantRepository::class)]
#[ORM\Table(name: 'oauth_grant')]
#[ORM\UniqueConstraint(name: 'uniq_oauth_grant_refresh_hash', columns: ['refresh_token_hash'])]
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

    /** The refresh token replaced by the last rotation; still accepted for a short grace period (parallel refreshes) */
    #[ORM\Column(length: 64, nullable: true)]
    private ?string $previousRefreshTokenHash = null;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?DateTimeImmutable $previousRefreshTokenValidUntil = null;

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

        #[ORM\Column(length: 64)]
        private string $refreshTokenHash,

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

    public function getRefreshTokenExpiresAt(): DateTimeImmutable
    {
        return $this->refreshTokenExpiresAt;
    }

    public function isExpired(DateTimeImmutable $now): bool
    {
        return $this->refreshTokenExpiresAt <= $now;
    }

    /**
     * Whether $hash is the current refresh token, or the previous one within its grace period.
     */
    public function acceptsRefreshTokenHash(string $hash, DateTimeImmutable $now): bool
    {
        if (hash_equals($this->refreshTokenHash, $hash)) {
            return true;
        }

        return $this->previousRefreshTokenHash !== null
            && $this->previousRefreshTokenValidUntil !== null
            && $this->previousRefreshTokenValidUntil > $now
            && hash_equals($this->previousRefreshTokenHash, $hash);
    }

    public function rotateRefreshToken(string $newHash, DateTimeImmutable $expiresAt, DateTimeImmutable $graceUntil): void
    {
        $this->previousRefreshTokenHash       = $this->refreshTokenHash;
        $this->previousRefreshTokenValidUntil = $graceUntil;
        $this->refreshTokenHash               = $newHash;
        $this->refreshTokenExpiresAt          = $expiresAt;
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
