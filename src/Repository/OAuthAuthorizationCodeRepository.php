<?php

namespace App\Repository;

use App\Entity\OAuthAuthorizationCode;
use DateTimeImmutable;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<OAuthAuthorizationCode>
 */
class OAuthAuthorizationCodeRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, OAuthAuthorizationCode::class);
    }

    public function findOneByHash(string $codeHash): ?OAuthAuthorizationCode
    {
        return $this->createQueryBuilder('a')
            ->addSelect('c', 'u')->join('a.client', 'c')->join('a.user', 'u')
            ->andWhere('a.codeHash = :hash')->setParameter('hash', $codeHash)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * Codes are valid for minutes; expired ones are kept a while longer so that a replay is still recognised.
     *
     * @return int number of deleted codes
     */
    public function deleteExpiredBefore(DateTimeImmutable $before): int
    {
        return (int) $this->createQueryBuilder('a')
            ->delete()
            ->andWhere('a.expiresAt <= :before')->setParameter('before', $before)
            ->getQuery()
            ->execute();
    }
}
