<?php

declare(strict_types=1);

namespace App\Booking;

use App\Entity\Booking;
use App\Entity\BookingStatus;
use App\Entity\Space;
use App\Repository\BookingRepository;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Psr\Clock\ClockInterface;

final class BookingService
{
    public function __construct(
        private readonly ManagerRegistry $registry,
        private readonly BookingPolicy $policy,
        private readonly ClockInterface $clock,
    ) {
    }

    public function book(
        Space $space,
        string $owner,
        \DateTimeImmutable $start,
        \DateTimeImmutable $end,
        string $title,
        int $attendees,
    ): Booking {
        $problems = $this->policy->check($space, $start, $end, $attendees, $this->clock->now());
        if ([] !== $problems) {
            throw new BookingException(422, 'The booking breaks a rule.', $problems);
        }

        $booking = new Booking($space, $owner, $start, $end, trim($title), $attendees, $this->clock->now());
        $em = $this->em();
        try {
            $em->persist($booking);
            $em->flush();
        } catch (DriverException $e) {
            // 23P01: exclusion_violation. The constraints are the single source of truth,
            // so two requests racing for the same slot can't both win.
            if ('23P01' !== $e->getSQLState()) {
                throw $e;
            }
            $this->registry->resetManager();
            if (str_contains($e->getMessage(), 'bookings_owner_no_overlap')) {
                throw new BookingException(409, 'You already have a booking at that time.', [new Violation('owner_busy', 'You can hold one space at a time.')]);
            }
            throw new BookingException(409, sprintf('%s is already booked for part of that time.', $space->getName()), $this->taken($space, $start, $end));
        }

        return $booking;
    }

    public function cancel(Booking $booking, string $actor, bool $isAdmin): void
    {
        if ($booking->getOwnerEmail() !== $actor && !$isAdmin) {
            throw new BookingException(403, 'Only the person who booked it, or an admin, can cancel this booking.');
        }
        if (BookingStatus::Confirmed !== $booking->getStatus()) {
            throw new BookingException(409, 'This booking is already cancelled.');
        }
        if ($booking->getEndsAt() <= $this->clock->now()) {
            throw new BookingException(409, 'This booking is over and can no longer be cancelled.');
        }
        $booking->cancel($this->clock->now());
        $this->em()->flush();
    }

    /**
     * Free time on a local day, as [start, end) windows inside opening hours.
     *
     * @return list<array{starts_at: string, ends_at: string}>
     */
    public function availability(Space $space, string $day): array
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $day, $space->zone());
        if (false === $date || !\in_array((int) $date->format('N'), $space->getOpenDays(), true)) {
            return [];
        }
        [$open, $close] = $space->hoursOn($day);
        $cursor = max($open, $this->clock->now())->setTimezone($space->zone());
        $minute = (int) $cursor->format('i');
        if (0 !== $minute % BookingPolicy::SLOT_MINUTES || '00' !== $cursor->format('s')) {
            // Round up to the next quarter hour.
            $cursor = $cursor
                ->setTime((int) $cursor->format('H'), $minute - $minute % BookingPolicy::SLOT_MINUTES)
                ->modify('+'.BookingPolicy::SLOT_MINUTES.' minutes');
        }

        $free = [];
        $repo = $this->em()->getRepository(Booking::class);
        \assert($repo instanceof BookingRepository);
        foreach ($repo->confirmedBetween($space, $open, $close) as $b) {
            if ($b->getStartsAt() > $cursor) {
                $free[] = [$cursor, $b->getStartsAt()];
            }
            $cursor = max($cursor, $b->getEndsAt());
        }
        if ($cursor < $close) {
            $free[] = [$cursor, $close];
        }

        return array_map(fn (array $w) => [
            'starts_at' => $w[0]->setTimezone($space->zone())->format(\DATE_ATOM),
            'ends_at' => $w[1]->setTimezone($space->zone())->format(\DATE_ATOM),
        ], $free);
    }

    /**
     * What already holds the space, as times only: who booked it stays private.
     * Read with plain SQL, since the entity manager is closed after the failed insert.
     *
     * @return list<Violation>
     */
    private function taken(Space $space, \DateTimeImmutable $start, \DateTimeImmutable $end): array
    {
        $connection = $this->em()->getConnection();
        $rows = $connection->fetchAllAssociative(
            "SELECT starts_at, ends_at FROM bookings
             WHERE space_id = ? AND status = 'confirmed' AND starts_at < ? AND ends_at > ? ORDER BY starts_at",
            [$space->getId(), $end->format(\DATE_ATOM), $start->format(\DATE_ATOM)],
        );

        return array_map(fn (array $r) => new Violation('taken', sprintf(
            'Booked from %s to %s.',
            (new \DateTimeImmutable((string) $r['starts_at']))->setTimezone($space->zone())->format('H:i'),
            (new \DateTimeImmutable((string) $r['ends_at']))->setTimezone($space->zone())->format('H:i'),
        )), $rows);
    }

    private function em(): EntityManagerInterface
    {
        $em = $this->registry->getManager();
        \assert($em instanceof EntityManagerInterface);

        return $em;
    }
}
