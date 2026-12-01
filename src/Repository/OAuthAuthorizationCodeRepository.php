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
     * Marks an unused code as used in a single statement.
     *
     * @return bool false if another request claimed it first
     */
    public function claim(OAuthAuthorizationCode $code, DateTimeImmutable $now): bool
    {
        return (int) $this->createQueryBuilder('a')
            ->update()
            ->set('a.usedAt', ':now')->setParameter('now', $now)
            ->andWhere('a.id = :id')->setParameter('id', $code->getId())
            ->andWhere('a.usedAt IS NULL')
            ->getQuery()
            ->execute() === 1;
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
