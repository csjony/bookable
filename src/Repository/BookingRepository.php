<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Booking;
use App\Entity\BookingStatus;
use App\Entity\Space;
use App\Entity\SpaceKind;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<Booking> */
class BookingRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Booking::class);
    }

    /** @return list<Booking> confirmed bookings of a space overlapping [from, to) */
    public function confirmedBetween(Space $space, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        /** @var list<Booking> */
        return $this->createQueryBuilder('b')
            ->where('b.space = :space')
            ->andWhere('b.status = :confirmed')
            ->andWhere('b.startsAt < :to AND b.endsAt > :from')
            ->setParameter('space', $space)
            ->setParameter('confirmed', BookingStatus::Confirmed)
            ->setParameter('from', $from)
            ->setParameter('to', $to)
            ->orderBy('b.startsAt')
            ->getQuery()
            ->getResult();
    }

    /** @return list<Booking> the confirmed bookings of a series, locked until the transaction ends */
    public function lockSeries(string $seriesId): array
    {
        /** @var list<Booking> */
        return $this->createQueryBuilder('b')
            ->where('b.seriesId = :series')
            ->andWhere('b.status = :confirmed')
            ->setParameter('series', $seriesId)
            ->setParameter('confirmed', BookingStatus::Confirmed)
            ->orderBy('b.id')
            ->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->getResult();
    }

    /** @return list<Booking> */
    public function upcomingFor(string $email, \DateTimeImmutable $now): array
    {
        /** @var list<Booking> */
        return $this->createQueryBuilder('b')
            ->join('b.space', 's')->addSelect('s')
            ->where('b.ownerEmail = :email')
            ->andWhere('b.status = :confirmed')
            ->andWhere('b.endsAt > :now')
            ->setParameter('email', $email)
            ->setParameter('confirmed', BookingStatus::Confirmed)
            ->setParameter('now', $now)
            ->orderBy('b.startsAt')
            ->getQuery()
            ->getResult();
    }

    /** @return list<Booking> confirmed bookings of every space of one kind overlapping [from, to) */
    public function confirmedOfKindBetween(SpaceKind $kind, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        /** @var list<Booking> */
        return $this->createQueryBuilder('b')
            ->join('b.space', 's')->addSelect('s')
            ->where('b.kind = :kind')
            ->andWhere('b.status = :confirmed')
            ->andWhere('b.startsAt < :to AND b.endsAt > :from')
            ->setParameter('kind', $kind)
            ->setParameter('confirmed', BookingStatus::Confirmed)
            ->setParameter('from', $from)
            ->setParameter('to', $to)
            ->orderBy('b.startsAt')
            ->getQuery()
            ->getResult();
    }
}
