<?php

declare(strict_types=1);

namespace App\Insights;

use App\Booking\PublicHolidays;
use App\Entity\Space;
use App\Entity\SpaceKind;
use App\Repository\SpaceRepository;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;

/**
 * How the office is used over the last few weeks: room use against opening hours, desk
 * occupancy by weekday, no-shows, and meetings that keep taking rooms far bigger than they need.
 */
final class Insights
{
    public function __construct(
        private readonly Connection $db,
        private readonly SpaceRepository $spaces,
        private readonly ClockInterface $clock,
        private readonly PublicHolidays $holidays,
    ) {
    }

    /** @return array<string, mixed> */
    public function report(int $weeks): array
    {
        $all = $this->spaces->findBy(['active' => true], ['floor' => 'ASC', 'name' => 'ASC']);
        if ([] === $all) {
            return ['weeks' => $weeks, 'rooms' => [], 'desks' => [], 'heatmap' => [], 'totals' => null];
        }
        $zone = $all[0]->zone();
        $today = $this->clock->now()->setTimezone($zone)->setTime(0, 0);
        $from = $today->modify(sprintf('-%d weeks', $weeks));
        $days = [];
        for ($d = $from; $d < $today; $d = $d->modify('+1 day')) {
            if ((int) $d->format('N') <= 5 && null === $this->holidays->on($d)) {
                $days[] = $d;
            }
        }

        $rows = $this->db->fetchAllAssociative(
            "SELECT space_id, kind, status, attendees, starts_at, ends_at, checked_in_at
             FROM bookings WHERE status IN ('confirmed', 'released') AND starts_at >= ? AND starts_at < ?",
            [$from->format(\DATE_ATOM), $today->format(\DATE_ATOM)],
        );

        /** @var array<int, array{minutes: int, bookings: int, people: int, no_shows: int, released_minutes: int}> $per */
        $per = [];
        $heat = array_fill(1, 5, array_fill(8, 11, 0));
        $deskDays = array_fill(1, 5, 0);
        $noShows = 0;
        $roomBookings = 0;
        $releasedMinutes = 0;
        foreach ($rows as $r) {
            $id = (int) $r['space_id'];
            $per[$id] ??= ['minutes' => 0, 'bookings' => 0, 'people' => 0, 'no_shows' => 0, 'released_minutes' => 0];
            $start = (new \DateTimeImmutable((string) $r['starts_at']))->setTimezone($zone);
            $end = (new \DateTimeImmutable((string) $r['ends_at']))->setTimezone($zone);
            $minutes = intdiv($end->getTimestamp() - $start->getTimestamp(), 60);
            $weekday = (int) $start->format('N');
            if ('desk' === $r['kind']) {
                if ($weekday <= 5) {
                    ++$deskDays[$weekday];
                }
                $per[$id]['minutes'] += $minutes;
                ++$per[$id]['bookings'];
                continue;
            }
            ++$roomBookings;
            if ('released' === $r['status']) {
                ++$noShows;
                ++$per[$id]['no_shows'];
                $per[$id]['released_minutes'] += max(0, $minutes - 15);
                $releasedMinutes += max(0, $minutes - 15);
                continue;
            }
            $per[$id]['minutes'] += $minutes;
            ++$per[$id]['bookings'];
            $per[$id]['people'] += (int) $r['attendees'];
            if ($weekday <= 5) {
                // Spread the meeting over the hour cells it covers.
                for ($t = $start; $t < $end; $t = $t->modify('+15 minutes')) {
                    $hour = (int) $t->format('G');
                    if ($hour >= 8 && $hour <= 18) {
                        $heat[$weekday][$hour] += 15;
                    }
                }
            }
        }

        $rooms = array_values(array_filter($all, fn (Space $s) => SpaceKind::Room === $s->getKind()));
        $desks = array_values(array_filter($all, fn (Space $s) => SpaceKind::Desk === $s->getKind()));
        $weekdayCount = array_count_values(array_map(fn (\DateTimeImmutable $d) => (int) $d->format('N'), $days));

        $roomRows = [];
        $bookedRoomMinutes = 0;
        $openRoomMinutes = 0;
        foreach ($rooms as $room) {
            $open = $this->openMinutes($room) * \count($days);
            $p = $per[(int) $room->getId()] ?? ['minutes' => 0, 'bookings' => 0, 'people' => 0, 'no_shows' => 0, 'released_minutes' => 0];
            $bookedRoomMinutes += $p['minutes'];
            $openRoomMinutes += $open;
            $avg = $p['bookings'] > 0 ? round($p['people'] / $p['bookings'], 1) : null;
            $roomRows[] = [
                'space' => $room->toArray(),
                'utilisation' => $open > 0 ? round($p['minutes'] / $open, 3) : 0.0,
                'booked_hours' => round($p['minutes'] / 60, 1),
                'meetings' => $p['bookings'],
                'average_people' => $avg,
                'no_shows' => $p['no_shows'],
                // A room for 8 or more that meetings of a third of its size keep taking.
                'oversized' => null !== $avg && $room->getCapacity() >= 8 && $p['bookings'] >= 5 && $avg <= $room->getCapacity() / 3,
            ];
        }
        usort($roomRows, fn (array $a, array $b) => $b['utilisation'] <=> $a['utilisation']);

        $deskByDay = [];
        $deskTotal = 0;
        $deskSlots = 0;
        foreach ([1, 2, 3, 4, 5] as $wd) {
            $slots = \count($desks) * ($weekdayCount[$wd] ?? 0);
            $deskByDay[] = ['weekday' => $wd, 'occupancy' => $slots > 0 ? round($deskDays[$wd] / $slots, 3) : 0.0];
            $deskTotal += $deskDays[$wd];
            $deskSlots += $slots;
        }

        $heatmap = [];
        foreach ($heat as $wd => $hours) {
            foreach ($hours as $hour => $minutes) {
                $capacity = \count($rooms) * ($weekdayCount[$wd] ?? 0) * 60;
                $heatmap[] = ['weekday' => $wd, 'hour' => $hour, 'busy' => $capacity > 0 ? round($minutes / $capacity, 3) : 0.0];
            }
        }

        return [
            'weeks' => $weeks,
            'from' => $from->format('Y-m-d'),
            'to' => $today->modify('-1 day')->format('Y-m-d'),
            'working_days' => \count($days),
            'totals' => [
                'room_utilisation' => $openRoomMinutes > 0 ? round($bookedRoomMinutes / $openRoomMinutes, 3) : 0.0,
                'desk_occupancy' => $deskSlots > 0 ? round($deskTotal / $deskSlots, 3) : 0.0,
                'room_meetings' => $roomBookings - $noShows,
                'no_show_rate' => $roomBookings > 0 ? round($noShows / $roomBookings, 3) : 0.0,
                'hours_given_back' => round($releasedMinutes / 60, 2),
            ],
            'rooms' => $roomRows,
            'desks' => $deskByDay,
            'heatmap' => $heatmap,
        ];
    }

    private function openMinutes(Space $space): int
    {
        return intdiv($space->getClosesAt()->getTimestamp() - $space->getOpensAt()->getTimestamp(), 60);
    }
}
