<?php

namespace App\Repository;

use App\Entity\OAuthAccessToken;
use App\Entity\OAuthGrant;
use DateTimeImmutable;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<OAuthAccessToken>
 */
class OAuthAccessTokenRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, OAuthAccessToken::class);
    }

    public function findOneByHash(string $tokenHash): ?OAuthAccessToken
    {
        return $this->createQueryBuilder('t')
            ->addSelect('g', 'u', 'c')->join('t.grant', 'g')->join('g.user', 'u')->join('g.client', 'c')
            ->andWhere('t.tokenHash = :hash')->setParameter('hash', $tokenHash)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * @return int number of deleted tokens
     */
    public function deleteExpired(DateTimeImmutable $now, ?OAuthGrant $grant = null): int
    {
        $qb = $this->createQueryBuilder('t')
            ->delete()
            ->andWhere('t.expiresAt <= :now')->setParameter('now', $now);

        if ($grant !== null) {
            $qb->andWhere('t.grant = :g')->setParameter('g', $grant);
        }

        return (int) $qb->getQuery()->execute();
    }
}
