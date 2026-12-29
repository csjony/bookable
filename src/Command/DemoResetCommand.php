<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\ApiToken;
use App\Entity\Booking;
use App\Entity\Person;
use App\Entity\Space;
use App\Entity\SpaceKind;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Uid\Uuid;

/**
 * Wipes the database and loads the public demo: Northwind's Berlin office on two floors, 22
 * people in four teams, four weeks of history (with no-shows) and two weeks ahead, built around
 * whatever "now" is when the server starts. Refuses to run unless APP_DEMO=1.
 */
#[AsCommand(name: 'app:demo:reset', description: 'Reset the database to the public demo data (APP_DEMO=1 only).')]
final class DemoResetCommand
{
    public const string MEMBER_TOKEN = 'bk_demo_maya_2026';
    public const string ADMIN_TOKEN = 'bk_demo_sam_2026';
    private const string ZONE = 'Europe/Berlin';
    private const string DOMAIN = '@northwind.example';

    /** Who the sign-in page offers, in order. */
    public const array SIGN_INS = [
        ['maya', 'Maya Patel', 'Engineering · books rooms and a desk'],
        ['sam', 'Sam Okoye', 'Office manager · sees usage'],
        ['lena', 'Lena Vogel', 'Design'],
        ['daniel', 'Daniel Okafor', 'Sales'],
    ];

    /** @var array<string, list<string>> team => people (first name is the e-mail's local part) */
    private const array TEAMS = [
        'Engineering' => ['Maya Patel', 'Jonas Weber', 'Chloe Martin', 'Omar Haddad', 'Lukas Brandt', 'Priya Shah', 'Tom Fischer', 'Nina Kowalski'],
        'Design' => ['Lena Vogel', 'Aiko Tanaka', 'Mateo Garcia', 'Sofia Bianchi'],
        'Sales' => ['Daniel Okafor', 'Hannah Becker', 'Leo Schmidt', 'Emma Larsen', 'Yusuf Demir', 'Clara Hoffmann'],
        'People & Ops' => ['Sam Okoye', 'Mia Wagner', 'Felix Braun', 'Ines Costa'],
    ];

    /** @var array<string, list<string>> */
    private const array TITLES = [
        'Engineering' => ['Sprint planning', 'Incident review', 'Architecture chat', 'Pairing session', 'Backlog grooming', 'Release check', 'API design review', 'Hiring loop'],
        'Design' => ['Design review', 'User interview', 'Prototype walkthrough', 'Research synthesis', 'Brand workshop'],
        'Sales' => ['Customer demo', 'Deal review', 'Prospect call', 'Renewal planning', 'Pricing discussion', 'Partner meeting'],
        'People & Ops' => ['Interview', 'Onboarding', 'Benefits Q&A', 'Office planning', 'Budget review'],
    ];

    /** @var array<string, list<array{int, int}>> */
    private array $busy = [];

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly ClockInterface $clock,
        #[Autowire('%env(bool:APP_DEMO)%')]
        private readonly bool $demo,
    ) {
    }

    public static function tokenFor(string $first): string
    {
        return 'bk_demo_'.$first.'_2026';
    }

    public function __invoke(SymfonyStyle $io): int
    {
        if (!$this->demo) {
            $io->error('This wipes every booking. It only runs with APP_DEMO=1.');

            return Command::FAILURE;
        }
        $this->em->getConnection()->executeStatement('TRUNCATE bookings, spaces, api_tokens, people RESTART IDENTITY CASCADE');
        // Forget entities loaded before the wipe; their ids are about to be reused.
        $this->em->clear();
        $this->busy = [];
        mt_srand(2026);

        $zone = new \DateTimeZone(self::ZONE);
        $now = $this->clock->now()->setTimezone($zone);

        // People and their tokens.
        /** @var array<string, list<string>> $byTeam team => e-mails */
        $byTeam = [];
        foreach (self::TEAMS as $team => $names) {
            foreach ($names as $name) {
                $first = strtolower(explode(' ', $name)[0]);
                $email = $first.self::DOMAIN;
                $this->em->persist(new Person($email, $name, $team));
                $this->em->persist(new ApiToken(ApiToken::hash(self::tokenFor($first)), $email, 'sam' === $first));
                $byTeam[$team][] = $email;
            }
        }

        // The office: two floors, rooms along the top of each plan, desks grouped by team below.
        $weekdays = [1, 2, 3, 4, 5];
        $open = new \DateTimeImmutable('07:00');
        $close = new \DateTimeImmutable('20:00');
        $room = fn (string $name, int $cap, int $floor, int $x, int $y, array $amenities, string $area) => $this->room($name, $cap, $floor, $x, $y, array_values(array_map(strval(...), $amenities)), $area, $open, $close, $weekdays);
        /** @var array<string, Space> $rooms */
        $rooms = [
            'Fjord' => $room('Fjord', 6, 2, 40, 30, ['screen', 'whiteboard'], 'by the kitchen'),
            'Harbour' => $room('Harbour', 4, 2, 270, 30, ['screen', 'video'], 'by the kitchen'),
            'Nook' => $room('Nook', 2, 2, 480, 30, ['phone'], 'phone booth'),
            'Atlas' => $room('Atlas', 12, 3, 40, 30, ['screen', 'video', 'whiteboard'], 'boardroom'),
            'Summit' => $room('Summit', 8, 3, 320, 30, ['screen', 'whiteboard'], 'meeting room'),
            'Booth' => $room('Booth', 1, 3, 560, 30, ['phone'], 'phone booth'),
        ];
        /** @var array<string, list<Space>> $desks team => desks */
        $desks = [];
        $desk = function (string $name, int $floor, int $x, int $y, string $area) use ($weekdays, $open, $close): Space {
            return (new Space($name, SpaceKind::Desk, 1, "Floor $floor, $area", self::ZONE, $open, $close, $weekdays))->placeAt($floor, $x, $y, $area);
        };
        for ($i = 0; $i < 8; ++$i) {
            $desks['Engineering'][] = $desk('A'.($i + 1), 2, 60 + ($i % 4) * 110, 280 + intdiv($i, 4) * 110, 'Engineering');
        }
        for ($i = 0; $i < 4; ++$i) {
            $desks['Design'][] = $desk('D'.($i + 1), 2, 660 + ($i % 2) * 110, 280 + intdiv($i, 2) * 110, 'Design');
        }
        for ($i = 0; $i < 6; ++$i) {
            $desks['Sales'][] = $desk('S'.($i + 1), 3, 60 + ($i % 3) * 110, 280 + intdiv($i, 3) * 110, 'Sales');
        }
        for ($i = 0; $i < 4; ++$i) {
            $desks['People & Ops'][] = $desk('P'.($i + 1), 3, 560 + ($i % 2) * 110, 280 + intdiv($i, 2) * 110, 'People & Ops');
        }
        foreach ($rooms as $s) {
            $this->em->persist($s);
        }
        foreach ($desks as $list) {
            foreach ($list as $s) {
                $this->em->persist($s);
            }
        }

        $today = $now->setTime(0, 0);
        $days = [];
        for ($d = $today->modify('-28 days'); $d <= $today->modify('+13 days'); $d = $d->modify('+1 day')) {
            // Weekdays only, and not Berlin's public holidays, when the office is closed.
            if ((int) $d->format('N') <= 5 && !self::berlinHoliday($d)) {
                $days[] = $d;
            }
        }
        $at = fn (\DateTimeImmutable $day, string $time) => new \DateTimeImmutable($day->format('Y-m-d').' '.$time, $zone);
        $maya = 'maya'.self::DOMAIN;
        $everyone = array_merge(...array_values($byTeam));
        $teamOf = [];
        foreach ($byTeam as $team => $emails) {
            foreach ($emails as $e) {
                $teamOf[$e] = $team;
            }
        }

        // Maya's own week, placed first so it is always there whatever time the demo starts.
        $nextSlot = $now->setTime((int) $now->format('H'), intdiv((int) $now->format('i'), 15) * 15)->modify('+15 minutes');
        if ((int) $now->format('N') <= 5 && $nextSlot >= $at($today, '07:30') && $nextSlot <= $at($today, '19:00')) {
            $this->add($rooms['Harbour'], $maya, $nextSlot, $nextSlot->modify('+45 minutes'), 'Design review with Lena', 3, $now);
        }
        $series = [
            // [room, owner, weekday, from, to, title, people]
            ['Fjord', 'jonas', 1, '09:30', '09:45', 'Product stand-up', 6],
            ['Fjord', 'jonas', 2, '09:30', '09:45', 'Product stand-up', 6],
            ['Fjord', 'jonas', 3, '09:30', '09:45', 'Product stand-up', 6],
            ['Fjord', 'jonas', 4, '09:30', '09:45', 'Product stand-up', 6],
            ['Fjord', 'jonas', 5, '09:30', '09:45', 'Product stand-up', 6],
            ['Summit', 'daniel', 1, '10:00', '11:00', 'Pipeline review', 7],
            ['Harbour', 'lena', 4, '14:00', '15:00', 'Design critique', 4],
            ['Atlas', 'sam', 2, '11:00', '12:00', 'Leadership sync', 4],
            ['Nook', 'maya', 4, '15:00', '15:30', '1:1 with Jonas', 2],
            ['Fjord', 'maya', 3, '11:00', '12:00', 'API design review', 5],
        ];
        foreach ($series as [$roomName, $first, $weekday, $from, $to, $title, $people]) {
            $id = Uuid::v7()->toRfc4122();
            foreach ($days as $d) {
                if ((int) $d->format('N') === $weekday) {
                    $this->add($rooms[$roomName], $first.self::DOMAIN, $at($d, $from), $at($d, $to), $title, $people, $now, $id);
                }
            }
        }

        // Desks: busiest mid-week, fewer booked the further ahead you look; people sit with their team.
        $attendance = [1 => 0.55, 2 => 0.85, 3 => 0.8, 4 => 0.72, 5 => 0.35];
        foreach ($days as $d) {
            $ahead = (int) $today->diff($d)->format('%r%a');
            $taken = [];
            foreach ($everyone as $email) {
                $p = ($attendance[(int) $d->format('N')] ?? 0.0) * ($ahead > 5 ? 0.45 : ($ahead > 1 ? 0.8 : 1.0));
                if ($email === $maya && $ahead >= 0 && $ahead <= 1) {
                    $p = 1.0;
                }
                if (mt_rand() / mt_getrandmax() > $p) {
                    continue;
                }
                $mine = array_values(array_filter($desks[$teamOf[$email]], fn (Space $s) => !isset($taken[$s->getName()])));
                $pool = [] !== $mine ? $mine : array_values(array_filter(array_merge(...array_values($desks)), fn (Space $s) => !isset($taken[$s->getName()])));
                if ([] === $pool) {
                    continue;
                }
                $chosen = $email === $maya ? ($pool[min(2, \count($pool) - 1)]) : $pool[mt_rand(0, \count($pool) - 1)];
                $taken[$chosen->getName()] = true;
                [$from, $to] = [['09:00', '17:00'], ['08:30', '16:30'], ['10:00', '18:00'], ['09:00', '17:30']][mt_rand(0, 3)];
                $this->add($chosen, $email, $at($d, $from), $at($d, $to), 'Desk', 1, $now);
            }
        }

        // Ad hoc meetings filling each room's day.
        $busyness = ['Fjord' => 0.5, 'Harbour' => 0.55, 'Nook' => 0.45, 'Atlas' => 0.22, 'Summit' => 0.45, 'Booth' => 0.35];
        foreach ($days as $d) {
            $ahead = (int) $today->diff($d)->format('%r%a');
            foreach ($rooms as $name => $r) {
                $t = $at($d, '08:00');
                while ($t < $at($d, '18:30')) {
                    $chance = $busyness[$name] * ($ahead > 5 ? 0.4 : ($ahead > 0 ? 0.75 : 1.0));
                    if (mt_rand() / mt_getrandmax() > $chance) {
                        $t = $t->modify('+30 minutes');
                        continue;
                    }
                    $minutes = [30, 45, 60, 60, 90][mt_rand(0, 4)];
                    $end = $t->modify("+$minutes minutes");
                    $owner = $everyone[mt_rand(0, \count($everyone) - 1)];
                    $people = match ($name) {
                        'Atlas' => mt_rand(2, 5),
                        'Summit' => mt_rand(3, 8),
                        'Nook' => 2,
                        'Booth' => 1,
                        default => mt_rand(2, $r->getCapacity()),
                    };
                    $titles = self::TITLES[$teamOf[$owner]];
                    $title = \in_array($name, ['Nook', 'Booth'], true) ? ['Phone call', 'Video call', 'Focus call'][mt_rand(0, 2)] : $titles[mt_rand(0, \count($titles) - 1)];
                    $this->add($r, $owner, $t, $end, $title, $people, $now);
                    $t = $end->modify('+'.[0, 15, 30][mt_rand(0, 2)].' minutes');
                }
            }
        }

        $this->em->flush();
        $io->success('Demo data loaded.');

        return Command::SUCCESS;
    }

    /**
     * @param list<string> $amenities
     * @param list<int>    $days
     */
    private function room(string $name, int $cap, int $floor, int $x, int $y, array $amenities, string $area, \DateTimeImmutable $open, \DateTimeImmutable $close, array $days): Space
    {
        return (new Space($name, SpaceKind::Room, $cap, "Floor $floor, $area", self::ZONE, $open, $close, $days))
            ->placeAt($floor, $x, $y, $area)->withAmenities($amenities);
    }

    /**
     * Adds a booking unless it would clash: a space holds one booking at a time, a person one
     * room and one desk. Past rooms were mostly checked into; about one in seven was a no-show.
     */
    private function add(Space $space, string $owner, \DateTimeImmutable $start, \DateTimeImmutable $end, string $title, int $people, \DateTimeImmutable $now, ?string $series = null): void
    {
        $s = $start->getTimestamp();
        $e = $end->getTimestamp();
        $keys = ['space:'.spl_object_id($space), $owner.':'.$space->getKind()->value];
        foreach ($keys as $key) {
            foreach ($this->busy[$key] ?? [] as [$bs, $be]) {
                if ($s < $be && $e > $bs) {
                    return;
                }
            }
        }
        foreach ($keys as $key) {
            $this->busy[$key][] = [$s, $e];
        }
        $created = min($now, $start->modify('-'.mt_rand(1, 9).' days'));
        $booking = (new Booking($space, $owner, $start, $end, $title, $people, $created))->partOf($series);
        if (SpaceKind::Room === $space->getKind() && $start <= $now) {
            $isMayasNext = 'maya'.self::DOMAIN === $owner && $start > $now->modify('-15 minutes');
            if ($start <= $now->modify('-15 minutes') && mt_rand(1, 100) <= 14) {
                $booking->release($start->modify('+15 minutes'));
            } elseif (!$isMayasNext) {
                $booking->checkIn($start->modify(sprintf('%+d minutes', mt_rand(-6, 9))));
            }
        }
        $this->em->persist($booking);
    }

    /** Berlin's public holidays: the fixed ones, Women's Day, and those that move with Easter. */
    public static function berlinHoliday(\DateTimeImmutable $d): bool
    {
        if (\in_array($d->format('m-d'), ['01-01', '03-08', '05-01', '10-03', '12-25', '12-26'], true)) {
            return true;
        }
        // Easter Sunday, by the anonymous Gregorian algorithm.
        $y = (int) $d->format('Y');
        $a = $y % 19;
        $b = intdiv($y, 100);
        $c = $y % 100;
        $h = (19 * $a + $b - intdiv($b, 4) - intdiv($b - intdiv($b + 8, 25) + 1, 3) + 15) % 30;
        $l = (32 + 2 * ($b % 4) + 2 * intdiv($c, 4) - $h - ($c % 4)) % 7;
        $m = intdiv($a + 11 * $h + 22 * $l, 451);
        $easter = new \DateTimeImmutable(sprintf('%d-%02d-%02d', $y, intdiv($h + $l - 7 * $m + 114, 31), ($h + $l - 7 * $m + 114) % 31 + 1));
        $offset = (int) round(((new \DateTimeImmutable($d->format('Y-m-d')))->getTimestamp() - $easter->getTimestamp()) / 86400);

        // Good Friday, Easter Monday, Ascension Day, Whit Monday.
        return \in_array($offset, [-2, 1, 39, 50], true);
    }
}
