<?php

namespace App\Repository;

use App\Entity\OAuthClient;
use App\Entity\OAuthGrant;
use DateTimeImmutable;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<OAuthClient>
 */
class OAuthClientRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, OAuthClient::class);
    }

    public function findOneByClientId(string $clientId): ?OAuthClient
    {
        return $this->findOneBy(['clientId' => $clientId]);
    }

    /**
     * Removes registrations that never obtained a token (abandoned or junk registrations).
     *
     * @return int number of deleted clients
     */
    public function deleteUnusedRegisteredBefore(DateTimeImmutable $before): int
    {
        $withGrant = $this->getEntityManager()->createQueryBuilder()
            ->select('IDENTITY(g.client)')
            ->from(OAuthGrant::class, 'g');

        return (int) $this->createQueryBuilder('c')
            ->delete()
            ->andWhere('c.lastUsedAt IS NULL')
            ->andWhere('c.createdAt < :before')->setParameter('before', $before)
            ->andWhere(sprintf('c.id NOT IN (%s)', $withGrant->getDQL()))
            ->getQuery()
            ->execute();
    }
}
