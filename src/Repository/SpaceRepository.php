<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Space;
use App\Entity\SpaceKind;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<Space> */
class SpaceRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Space::class);
    }

    /** @return list<Space> */
    public function search(?SpaceKind $kind, int $minCapacity): array
    {
        $qb = $this->createQueryBuilder('s')
            ->where('s.active = true')
            ->andWhere('s.capacity >= :cap')
            ->setParameter('cap', $minCapacity)
            ->orderBy('s.name');
        if (null !== $kind) {
            $qb->andWhere('s.kind = :kind')->setParameter('kind', $kind);
        }

        /** @var list<Space> */
        return $qb->getQuery()->getResult();
    }
}
