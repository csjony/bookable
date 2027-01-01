<?php

declare(strict_types=1);

namespace App\Booking;

use App\Entity\Booking;
use App\Entity\BookingStatus;
use App\Entity\Space;
use App\Entity\SpaceKind;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Psr\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

final class BookingService
{
    public function __construct(
        private readonly ManagerRegistry $registry,
        private readonly BookingPolicy $policy,
        private readonly ClockInterface $clock,
        private readonly PublicHolidays $holidays,
    ) {
    }

    public function book(
        Space $space,
        string $owner,
        \DateTimeImmutable $start,
        \DateTimeImmutable $end,
        string $title,
        int $attendees,
        ?string $seriesId = null,
    ): Booking {
        $problems = $this->policy->check($space, $start, $end, $attendees, $this->clock->now());
        if ([] !== $problems) {
            throw new BookingException(422, 'The booking breaks a rule.', $problems);
        }
        $booking = (new Booking($space, $owner, $start, $end, trim($title), $attendees, $this->clock->now()))->partOf($seriesId);
        try {
            $this->inTurn($space, $owner, fn () => $this->em()->persist($booking));
        } catch (DriverException $e) {
            $this->explainOverlap($e, $space, $start, $end);
        }

        return $booking;
    }

    /**
     * The same time on the same weekday for a number of weeks. Weeks that can't be booked
     * (taken, closed, too far ahead) are skipped and listed, the rest are booked.
     *
     * @return array{series_id: string, booked: list<Booking>, skipped: list<array{date: string, reason: string}>}
     */
    public function bookWeekly(
        Space $space,
        string $owner,
        \DateTimeImmutable $start,
        \DateTimeImmutable $end,
        string $title,
        int $attendees,
        int $weeks,
    ): array {
        $seriesId = Uuid::v7()->toRfc4122();
        $spaceId = $space->getId();
        $zone = $space->zone();
        $booked = [];
        $skipped = [];
        for ($week = 0; $week < $weeks; ++$week) {
            // Keep the wall-clock time across daylight saving changes.
            $s = $start->setTimezone($zone)->modify("+$week weeks");
            $e = $end->setTimezone($zone)->modify("+$week weeks");
            // A failed insert resets the entity manager, so look the space up again each time.
            $current = $this->em()->find(Space::class, $spaceId);
            \assert($current instanceof Space);
            try {
                $booked[] = $this->book($current, $owner, $s, $e, $title, $attendees, $seriesId);
            } catch (BookingException $ex) {
                $reason = [] !== $ex->violations ? $ex->violations[0]->message : $ex->getMessage();
                $skipped[] = ['date' => $s->format('Y-m-d'), 'reason' => $reason];
            }
        }
        if ([] === $booked) {
            throw new BookingException(409, 'None of those weeks could be booked.', array_map(
                fn (array $w) => new Violation('skipped', $w['date'].': '.$w['reason']),
                $skipped,
            ));
        }

        return ['series_id' => $seriesId, 'booked' => $booked, 'skipped' => $skipped];
    }

    /** Change the times of a booking; the same rules and the same constraints apply. */
    public function move(Booking $booking, string $actor, bool $isAdmin, \DateTimeImmutable $start, \DateTimeImmutable $end): Booking
    {
        $this->mustOwn($booking, $actor, $isAdmin, 'change');
        $space = $booking->getSpace();
        $problems = $this->policy->check($space, $start, $end, $booking->getAttendees(), $this->clock->now());
        if ([] !== $problems) {
            throw new BookingException(422, 'The new times break a rule.', $problems);
        }
        try {
            $this->inTurn($space, $booking->getOwnerEmail(), function () use ($booking, $start, $end) {
                $this->lock($booking);
                if (BookingStatus::Confirmed !== $booking->getStatus()) {
                    throw new BookingException(409, 'Only a confirmed booking can be changed.');
                }
                if ($booking->getStartsAt() <= $this->clock->now()) {
                    throw new BookingException(409, 'This booking has started; it can no longer be moved.');
                }
                $booking->moveTo($start, $end);
            });
        } catch (DriverException $e) {
            $this->explainOverlap($e, $space, $start, $end, $booking->getId());
        }

        return $booking;
    }

    public function checkIn(Booking $booking, string $actor): Booking
    {
        if ($booking->getOwnerEmail() !== $actor) {
            throw new BookingException(403, 'Only the person who booked it can check in.');
        }

        return $this->transaction(function () use ($booking) {
            $this->lock($booking);
            $this->checkInNow($booking);

            return $booking;
        });
    }

    private function checkInNow(Booking $booking): void
    {
        if (BookingStatus::Released === $booking->getStatus()) {
            throw new BookingException(409, 'Nobody checked in within 15 minutes, so the room was released.');
        }
        if (BookingStatus::Confirmed !== $booking->getStatus()) {
            throw new BookingException(409, 'This booking is cancelled.');
        }
        if (null !== $booking->getCheckedInAt()) {
            throw new BookingException(409, 'You have already checked in.');
        }
        $now = $this->clock->now();
        if ($now < $booking->checkInOpensAt()) {
            throw new BookingException(409, sprintf(
                'Check-in opens at %s, 15 minutes before the start.',
                $booking->checkInOpensAt()->setTimezone($booking->getSpace()->zone())->format('H:i'),
            ));
        }
        if ($now >= $booking->getEndsAt()) {
            throw new BookingException(409, 'This booking is over.');
        }
        $booking->checkIn($now);
    }

    /**
     * Gives back rooms nobody checked into within 15 minutes of the start, so a meeting that
     * didn't happen doesn't block the room all afternoon. Cheap enough to run on every request.
     */
    public function releaseNoShows(): int
    {
        $now = $this->clock->now();

        return (int) $this->em()->getConnection()->executeStatement(
            "UPDATE bookings SET status = 'released', released_at = starts_at + interval '15 minutes'
             WHERE status = 'confirmed' AND kind = 'room' AND checked_in_at IS NULL AND starts_at <= ?",
            [$now->modify('-15 minutes')->format(\DATE_ATOM)],
        );
    }

    /** Cancel the bookings of a series that haven't started yet. */
    public function cancelSeries(string $seriesId, string $actor, bool $isAdmin): int
    {
        return $this->transaction(function () use ($seriesId, $actor, $isAdmin) {
            $now = $this->clock->now();
            $n = 0;
            foreach ($this->em()->getRepository(Booking::class)->lockSeries($seriesId) as $b) {
                $this->mustOwn($b, $actor, $isAdmin, 'cancel');
                if ($b->getStartsAt() > $now) {
                    $b->cancel($now);
                    ++$n;
                }
            }
            if (0 === $n) {
                throw new BookingException(404, 'This series has no upcoming bookings.');
            }

            return $n;
        });
    }

    public function cancel(Booking $booking, string $actor, bool $isAdmin): void
    {
        $this->mustOwn($booking, $actor, $isAdmin, 'cancel');
        $this->transaction(function () use ($booking) {
            $this->lock($booking);
            if (BookingStatus::Released === $booking->getStatus()) {
                throw new BookingException(409, 'Nobody checked in, so the room was already released.');
            }
            if (BookingStatus::Confirmed !== $booking->getStatus()) {
                throw new BookingException(409, 'This booking is already cancelled.');
            }
            if ($booking->getEndsAt() <= $this->clock->now()) {
                throw new BookingException(409, 'This booking is over and can no longer be cancelled.');
            }
            $booking->cancel($this->clock->now());
        });
    }

    /**
     * Free time on a local day, as [start, end) windows inside opening hours.
     *
     * @return list<array{starts_at: string, ends_at: string}>
     */
    public function availability(Space $space, string $day): array
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $day, $space->zone());
        if (false === $date || !\in_array((int) $date->format('N'), $space->getOpenDays(), true) || null !== $this->holidays->on($date)) {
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
    private function taken(Space $space, \DateTimeImmutable $start, \DateTimeImmutable $end, ?int $except = null): array
    {
        $connection = $this->em()->getConnection();
        $rows = $connection->fetchAllAssociative(
            "SELECT starts_at, ends_at FROM bookings
             WHERE space_id = ? AND status = 'confirmed' AND starts_at < ? AND ends_at > ? AND id <> ? ORDER BY starts_at",
            [$space->getId(), $end->format(\DATE_ATOM), $start->format(\DATE_ATOM), $except ?? 0],
        );

        return array_map(fn (array $r) => new Violation('taken', sprintf(
            'Booked from %s to %s.',
            (new \DateTimeImmutable((string) $r['starts_at']))->setTimezone($space->zone())->format('H:i'),
            (new \DateTimeImmutable((string) $r['ends_at']))->setTimezone($space->zone())->format('H:i'),
        )), $rows);
    }

    private function mustOwn(Booking $booking, string $actor, bool $isAdmin, string $verb): void
    {
        if ($booking->getOwnerEmail() !== $actor && !$isAdmin) {
            throw new BookingException(403, sprintf('Only the person who booked it, or an admin, can %s this booking.', $verb));
        }
    }

    /**
     * Writes a booking while nobody else writes one for the same space or person.
     *
     * The exclusion constraints alone keep overlaps out, but PostgreSQL checks them after the
     * row is in, so two overlapping inserts at the same moment can wait for each other and one
     * dies with a deadlock error after a second. Taking turns gives every loser the proper
     * answer, at once. The space always comes before the person, so the turns can't deadlock.
     *
     * @param callable(): void $change
     */
    private function inTurn(Space $space, string $owner, callable $change): void
    {
        $this->transaction(function () use ($space, $owner, $change) {
            $connection = $this->em()->getConnection();
            $connection->executeQuery('SELECT pg_advisory_xact_lock(1, ?)', [$space->getId()]);
            $connection->executeQuery('SELECT pg_advisory_xact_lock(2, hashtext(?))', [$owner]);
            $change();
        });
    }

    /** Reads the booking as it is now and keeps others from changing it until the transaction ends. */
    private function lock(Booking $booking): void
    {
        $this->em()->refresh($booking, LockMode::PESSIMISTIC_WRITE);
    }

    /**
     * @template T
     *
     * @param callable(): T $work
     *
     * @return T
     */
    private function transaction(callable $work): mixed
    {
        $em = $this->em();
        $em->beginTransaction();
        try {
            $result = $work();
            $em->flush();
            $em->commit();

            return $result;
        } catch (\Throwable $e) {
            $em->rollback();
            throw $e;
        }
    }

    /**
     * 23P01 is exclusion_violation: the constraints are the single source of truth, so two
     * requests racing for the same slot can't both win.
     */
    private function explainOverlap(DriverException $e, Space $space, \DateTimeImmutable $start, \DateTimeImmutable $end, ?int $except = null): never
    {
        if ('23P01' !== $e->getSQLState()) {
            throw $e;
        }
        $this->registry->resetManager();
        if (str_contains($e->getMessage(), 'bookings_owner_no_overlap')) {
            $what = SpaceKind::Desk === $space->getKind() ? 'a desk' : 'a room';
            throw new BookingException(409, sprintf('You already have %s at that time.', $what), [new Violation('owner_busy', 'You can hold one room and one desk at a time.')]);
        }
        throw new BookingException(409, sprintf('%s is already booked for part of that time.', $space->getName()), $this->taken($space, $start, $end, $except));
    }

    private function em(): EntityManagerInterface
    {
        $em = $this->registry->getManager();
        \assert($em instanceof EntityManagerInterface);

        return $em;
    }
}
