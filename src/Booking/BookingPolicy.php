<?php

declare(strict_types=1);

namespace App\Booking;

use App\Entity\Space;

/**
 * Rules a booking request must pass before it reaches the database.
 * Pure: no I/O, so every rule has its own unit test.
 */
final readonly class BookingPolicy
{
    public const int SLOT_MINUTES = 15;
    public const int MAX_DAYS_AHEAD = 60;

    public function __construct(private PublicHolidays $holidays = new PublicHolidays())
    {
    }

    /** @return list<Violation> */
    public function check(
        Space $space,
        \DateTimeImmutable $start,
        \DateTimeImmutable $end,
        int $attendees,
        \DateTimeImmutable $now,
    ): array {
        $out = [];
        $zone = $space->zone();
        $localStart = $start->setTimezone($zone);
        $localEnd = $end->setTimezone($zone);

        if (!$space->isActive()) {
            return [new Violation('space_inactive', 'This space is not available for booking.')];
        }
        if ($end <= $start) {
            return [new Violation('invalid_times', 'The booking must end after it starts.')];
        }
        foreach ([$localStart, $localEnd] as $t) {
            if (0 !== ((int) $t->format('i')) % self::SLOT_MINUTES || '00.000000' !== $t->format('s.u')) {
                $out[] = new Violation('not_on_slot', sprintf('Times must be on the quarter hour, not %s.', $t->format('H:i:s')));
                break;
            }
        }
        if ($start < $now) {
            $out[] = new Violation('in_the_past', 'The booking starts in the past.');
        }
        if ($start > $now->modify(sprintf('+%d days', self::MAX_DAYS_AHEAD))) {
            $out[] = new Violation('too_far_ahead', sprintf('Bookings open %d days ahead.', self::MAX_DAYS_AHEAD));
        }
        $minutes = intdiv($end->getTimestamp() - $start->getTimestamp(), 60);
        if ($minutes > $space->getKind()->maxMinutes()) {
            $out[] = new Violation('too_long', sprintf(
                'A %s can be booked for at most %d hours.',
                $space->getKind()->value,
                intdiv($space->getKind()->maxMinutes(), 60),
            ));
        }

        $day = $localStart->format('Y-m-d');
        if ($localEnd->format('Y-m-d') !== $day && '00:00' !== $localEnd->format('H:i')) {
            $out[] = new Violation('spans_days', 'A booking has to start and end on the same day.');
        } elseif (!\in_array((int) $localStart->format('N'), $space->getOpenDays(), true)) {
            $out[] = new Violation('closed_day', sprintf('%s is closed on %ss.', $space->getName(), $localStart->format('l')));
        } elseif (null !== $holiday = $this->holidays->on($localStart)) {
            $out[] = new Violation('closed_day', sprintf('The office is closed on %s: %s.', $localStart->format('j F'), $holiday));
        } else {
            [$open, $close] = $space->hoursOn($day);
            if ($start < $open || $end > $close) {
                $out[] = new Violation('outside_hours', sprintf(
                    '%s is open %s to %s.',
                    $space->getName(),
                    $open->format('H:i'),
                    $close->format('H:i'),
                ));
            }
        }

        if ($attendees < 1) {
            $out[] = new Violation('attendees', 'At least one person has to attend.');
        } elseif ($attendees > $space->getCapacity()) {
            $out[] = new Violation('over_capacity', sprintf('%s fits %d people.', $space->getName(), $space->getCapacity()));
        }

        return $out;
    }
}
