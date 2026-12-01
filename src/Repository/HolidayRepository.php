<?php

namespace App\Repository;

use App\Entity\Holiday;
use App\Entity\User;
use DateTimeImmutable;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\Persistence\ManagerRegistry;
use SortDirection;

class HolidayRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Holiday::class);
    }

    /**
     * @return Holiday[]
     */
    public function findForUserBetween(User $user, DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        return $this->createQueryBuilder('h')
            ->innerJoin('h.users', 'u')
            ->andWhere('u = :user')
            ->andWhere('h.date BETWEEN :from AND :to')
            ->setParameter('user', $user)
            ->setParameter('from', $from, Types::DATE_IMMUTABLE)
            ->setParameter('to', $to, Types::DATE_IMMUTABLE)
            ->orderBy('h.date', SortDirection::Ascending)
            ->getQuery()
            ->getResult();
    }

    /**
     * @param int[] $userIds
     * @return Holiday[]
     */
    public function findForUsersInMonth(array $userIds, DateTimeImmutable $monthStart, DateTimeImmutable $monthEndExclusive): array
    {
        if (empty($userIds)) {
            return [];
        }

        return $this->createQueryBuilder('h')
            ->leftJoin('h.users', 'u')->addSelect('u')
            ->andWhere('u.id IN (:uids)')->setParameter('uids', $userIds)
            ->andWhere('h.date >= :monthStart')->setParameter('monthStart', $monthStart, Types::DATE_IMMUTABLE)
            ->andWhere('h.date < :monthEndExcl')->setParameter('monthEndExcl', $monthEndExclusive, Types::DATE_IMMUTABLE)
            ->orderBy('h.date', SortDirection::Ascending)
            ->getQuery()
            ->getResult();
    }
}
