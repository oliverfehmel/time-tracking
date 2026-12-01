<?php

namespace App\Entity;

use App\Repository\OAuthGrantRepository;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

/**
 * A user's consent for an OAuth client — shown as "connected app" in the profile. Owns the refresh token and the
 * short-lived access tokens; revoking deletes the row and with it every token.
 *
 * The refresh token rotates on every use. Its plain value is derived from the server secret, a per-grant salt and the
 * generation (see {@see \App\Security\OAuth\OAuthServer}), so only its hash is stored, yet a parallel refresh within
 * the grace period can be answered with the current token instead of forking the rotation.
 */
#[ORM\Entity(repositoryClass: OAuthGrantRepository::class)]
#[ORM\Table(name: 'oauth_grant')]
#[ORM\UniqueConstraint(name: 'uniq_oauth_grant_refresh_hash', columns: ['refresh_token_hash'])]
#[ORM\Index(name: 'idx_oauth_grant_previous_refresh_hash', columns: ['previous_refresh_token_hash'])]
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

    #[ORM\Column]
    private int $refreshTokenGeneration = 0;

    #[ORM\Column(length: 64)]
    private string $refreshTokenHash = '';

    #[ORM\Column(type: 'datetime_immutable')]
    private DateTimeImmutable $refreshTokenExpiresAt;

    /** The refresh token replaced by the last rotation */
    #[ORM\Column(length: 64, nullable: true)]
    private ?string $previousRefreshTokenHash = null;

    /** Until then the previous token is answered with the current one (parallel refreshes of one client) */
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

        /** Random per grant; input of the refresh token derivation */
        #[ORM\Column(length: 32)]
        private string $refreshTokenSalt,

        #[ORM\Column(type: 'datetime_immutable')]
        private DateTimeImmutable $createdAt,
    ) {
        $this->refreshTokenExpiresAt = $createdAt;
    }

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

    public function getRefreshTokenSalt(): string
    {
        return $this->refreshTokenSalt;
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

    public function isCurrentRefreshToken(string $hash): bool
    {
        return $this->refreshTokenHash !== '' && hash_equals($this->refreshTokenHash, $hash);
    }

    public function isPreviousRefreshToken(string $hash): bool
    {
        return $this->previousRefreshTokenHash !== null && hash_equals($this->previousRefreshTokenHash, $hash);
    }

    public function isInGracePeriod(DateTimeImmutable $now): bool
    {
        return $this->previousRefreshTokenValidUntil !== null && $this->previousRefreshTokenValidUntil > $now;
    }

    /**
     * Moves to the next refresh token generation; the replaced token stays recognisable as "previous".
     *
     * @param string                 $newHash    hash of the token of generation {@see getRefreshTokenGeneration()} + 1
     * @param DateTimeImmutable|null $graceUntil until then the replaced token is answered with the new one
     */
    public function advanceRefreshToken(string $newHash, DateTimeImmutable $expiresAt, ?DateTimeImmutable $graceUntil): void
    {
        if ($this->refreshTokenHash !== '') {
            $this->previousRefreshTokenHash       = $this->refreshTokenHash;
            $this->previousRefreshTokenValidUntil = $graceUntil;
        }

        ++$this->refreshTokenGeneration;
        $this->refreshTokenHash      = $newHash;
        $this->refreshTokenExpiresAt = $expiresAt;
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
