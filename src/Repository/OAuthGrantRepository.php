<?php

namespace App\Repository;

use App\Entity\OAuthClient;
use App\Entity\OAuthGrant;
use App\Entity\User;
use DateTimeImmutable;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use SortDirection;

/**
 * @extends ServiceEntityRepository<OAuthGrant>
 */
class OAuthGrantRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, OAuthGrant::class);
    }

    /**
     * The grant a refresh token belongs to (the generation is checked by the caller).
     */
    public function findOneByRefreshTokenFamily(string $family): ?OAuthGrant
    {
        return $this->createQueryBuilder('g')
            ->addSelect('c', 'u')->join('g.client', 'c')->join('g.user', 'u')
            ->andWhere('g.refreshTokenFamily = :family')->setParameter('family', $family)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * @return OAuthGrant[] connected apps of a user, newest first
     */
    public function findForUser(User $user): array
    {
        return $this->createQueryBuilder('g')
            ->addSelect('c')->join('g.client', 'c')
            ->andWhere('g.user = :u')->setParameter('u', $user)
            ->orderBy('g.createdAt', SortDirection::Descending)
            ->addOrderBy('g.id', SortDirection::Descending)
            ->getQuery()
            ->getResult();
    }

    /**
     * @return int number of deleted grants
     */
    public function deleteForUserAndClient(User $user, OAuthClient $client): int
    {
        return (int) $this->createQueryBuilder('g')
            ->delete()
            ->andWhere('g.user = :u')->setParameter('u', $user)
            ->andWhere('g.client = :c')->setParameter('c', $client)
            ->getQuery()
            ->execute();
    }

    /**
     * @return int number of deleted grants
     */
    public function deleteExpired(DateTimeImmutable $now): int
    {
        return (int) $this->createQueryBuilder('g')
            ->delete()
            ->andWhere('g.refreshTokenExpiresAt <= :now')->setParameter('now', $now)
            ->getQuery()
            ->execute();
    }
}
