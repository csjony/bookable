<?php

declare(strict_types=1);

namespace App\Controller;

use App\Booking\BookingPolicy;
use App\Booking\BookingService;
use App\Booking\PublicHolidays;
use App\Entity\Booking;
use App\Entity\BookingStatus;
use App\Entity\Person;
use App\Entity\Space;
use App\Entity\SpaceKind;
use App\Insights\Insights;
use App\Repository\BookingRepository;
use App\Repository\SpaceRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryParameter;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** The views the web app is built on: the day across every room, the floor plans, finding a room, and usage. */
#[Route('/api')]
final class OfficeController extends AbstractController
{
    public function __construct(
        private readonly SpaceRepository $spaces,
        private readonly BookingRepository $repo,
        private readonly EntityManagerInterface $em,
        private readonly ClockInterface $clock,
    ) {
    }

    #[Route('/me', methods: ['GET'])]
    public function me(PublicHolidays $holidays): JsonResponse
    {
        $person = $this->em->find(Person::class, $this->email());

        return $this->json([
            'email' => $this->email(),
            'name' => $person?->getName() ?? $this->email(),
            'team' => $person?->getTeam(),
            'admin' => $this->isGranted('ROLE_ADMIN'),
            'now' => $this->clock->now()->format(\DATE_ATOM),
            // So the day picker steps over them, as it does over weekends.
            'holidays' => (object) $holidays->between($this->clock->now()->modify('-60 days'), $this->clock->now()->modify(sprintf('+%d days', BookingPolicy::MAX_DAYS_AHEAD + 7))),
        ]);
    }

    /**
     * Every room's bookings on one day. Everyone sees when a room is busy; what the meeting is
     * and who booked it only show to the person who booked it and to admins.
     */
    #[Route('/rooms/day', methods: ['GET'])]
    public function roomsDay(#[MapQueryParameter] ?string $date = null): JsonResponse
    {
        $rooms = $this->spaces->findBy(['kind' => SpaceKind::Room, 'active' => true], ['floor' => 'ASC', 'name' => 'ASC']);
        [$day, $from, $to] = $this->day($date, $rooms);
        if (null === $day) {
            return $this->badDate();
        }
        $byRoom = $this->repo->confirmedOfKindBetween(SpaceKind::Room, $from, $to);
        $names = $this->names($byRoom);

        return $this->json([
            'date' => $day,
            'now' => $this->clock->now()->format(\DATE_ATOM),
            'rooms' => array_map(fn (Space $r) => $r->toArray() + [
                'bookings' => array_values(array_map(
                    fn (Booking $b) => $this->privateView($b, $names),
                    array_filter($byRoom, fn (Booking $b) => $b->getSpace() === $r),
                )),
            ], $rooms),
        ]);
    }

    /** Every desk and who sits there on a day: the point of a desk map is seeing your team. */
    #[Route('/desks', methods: ['GET'])]
    public function desks(#[MapQueryParameter] ?string $date = null): JsonResponse
    {
        $desks = $this->spaces->findBy(['kind' => SpaceKind::Desk, 'active' => true], ['floor' => 'ASC', 'name' => 'ASC']);
        [$day, $from, $to] = $this->day($date, $desks);
        if (null === $day) {
            return $this->badDate();
        }
        $bookings = $this->repo->confirmedOfKindBetween(SpaceKind::Desk, $from, $to);
        $names = $this->names($bookings);
        $me = $this->email();

        return $this->json([
            'date' => $day,
            'floors' => array_values(array_unique(array_map(fn (Space $s) => $s->getFloor(), $desks))),
            'desks' => array_map(function (Space $d) use ($bookings, $names, $me) {
                $taken = array_values(array_filter($bookings, fn (Booking $b) => $b->getSpace() === $d));

                return $d->toArray() + ['booking' => [] === $taken ? null : [
                    'id' => $taken[0]->getId(),
                    'mine' => $taken[0]->getOwnerEmail() === $me,
                    'name' => $names[$taken[0]->getOwnerEmail()]['name'] ?? 'Someone',
                    'team' => $names[$taken[0]->getOwnerEmail()]['team'] ?? null,
                    'starts_at' => $this->local($taken[0]->getStartsAt(), $d),
                    'ends_at' => $this->local($taken[0]->getEndsAt(), $d),
                ]];
            }, $desks),
        ]);
    }

    /**
     * Rooms free for the whole window that fit the group and have what it needs, smallest first,
     * so a pair doesn't take the boardroom. When nothing fits, the nearest free times that day.
     */
    #[Route('/find', methods: ['GET'])]
    public function find(
        BookingService $service,
        BookingPolicy $policy,
        #[MapQueryParameter] string $date,
        #[MapQueryParameter] string $from,
        #[MapQueryParameter] string $to,
        #[MapQueryParameter] int $people = 1,
        #[MapQueryParameter] string $amenities = '',
    ): JsonResponse {
        $wanted = array_values(array_filter(array_map('trim', explode(',', $amenities))));
        $rooms = array_values(array_filter(
            $this->spaces->findBy(['kind' => SpaceKind::Room, 'active' => true]),
            fn (Space $r) => $r->getCapacity() >= max(1, $people) && $r->hasAmenities($wanted),
        ));
        usort($rooms, fn (Space $a, Space $b) => [$a->getCapacity(), $a->getFloor(), $a->getName()] <=> [$b->getCapacity(), $b->getFloor(), $b->getName()]);
        $zone = ($rooms[0] ?? null)?->zone() ?? new \DateTimeZone('UTC');
        $start = \DateTimeImmutable::createFromFormat('!Y-m-d H:i', "$date $from", $zone);
        $end = \DateTimeImmutable::createFromFormat('!Y-m-d H:i', "$date $to", $zone);
        if (false === $start || false === $end || $end <= $start) {
            return $this->json(['type' => 'about:blank', 'title' => 'date must look like 2027-01-04 and from/to like 09:30, with to after from', 'status' => 400], Response::HTTP_BAD_REQUEST);
        }
        $length = $end->getTimestamp() - $start->getTimestamp();
        $matches = [];
        $later = [];
        foreach ($rooms as $room) {
            // Only what could really be booked: open that day, not in the past, not too long.
            $allowed = [] === $policy->check($room, $start, $end, max(1, $people), $this->clock->now());
            if ($allowed && [] === $this->repo->confirmedBetween($room, $start, $end)) {
                $matches[] = $room->toArray() + ['spare_seats' => $room->getCapacity() - max(1, $people)];
                continue;
            }
            foreach ($service->availability($room, $date) as $window) {
                $ws = new \DateTimeImmutable($window['starts_at']);
                $we = new \DateTimeImmutable($window['ends_at']);
                $s = max($ws, $start);
                if ($we->getTimestamp() - $s->getTimestamp() >= $length) {
                    $later[] = ['space' => $room->toArray(), 'starts_at' => $this->local($s, $room), 'ends_at' => $this->local($s->modify("+$length seconds"), $room)];
                    break;
                }
            }
        }
        usort($later, fn (array $a, array $b) => $a['starts_at'] <=> $b['starts_at']);

        return $this->json([
            'date' => $date,
            'from' => $from,
            'to' => $to,
            'people' => max(1, $people),
            'amenities' => $wanted,
            'rooms' => $matches,
            'later' => [] === $matches ? \array_slice($later, 0, 3) : [],
        ]);
    }

    #[Route('/insights', methods: ['GET'])]
    #[IsGranted('ROLE_ADMIN')]
    public function insights(Insights $insights, #[MapQueryParameter] int $weeks = 4): JsonResponse
    {
        return $this->json($insights->report(max(1, min(12, $weeks))));
    }

    /**
     * @param array<string, array{name: string, team: string}> $names
     *
     * @return array<string, mixed>
     */
    private function privateView(Booking $b, array $names): array
    {
        $mine = $b->getOwnerEmail() === $this->email();
        $row = [
            'id' => $b->getId(),
            'starts_at' => $this->local($b->getStartsAt(), $b->getSpace()),
            'ends_at' => $this->local($b->getEndsAt(), $b->getSpace()),
            'mine' => $mine,
            'checked_in' => null !== $b->getCheckedInAt(),
            'series' => null !== $b->getSeriesId(),
        ];
        if ($mine || $this->isGranted('ROLE_ADMIN')) {
            $row['title'] = $b->getTitle();
            $row['attendees'] = $b->getAttendees();
            $row['owner'] = $names[$b->getOwnerEmail()]['name'] ?? $b->getOwnerEmail();
        }

        return $row;
    }

    /**
     * @param list<Booking> $bookings
     *
     * @return array<string, array{name: string, team: string}>
     */
    private function names(array $bookings): array
    {
        $emails = array_values(array_unique(array_map(fn (Booking $b) => $b->getOwnerEmail(), $bookings)));
        $out = [];
        foreach ([] === $emails ? [] : $this->em->getRepository(Person::class)->findBy(['email' => $emails]) as $p) {
            $out[$p->getEmail()] = ['name' => $p->getName(), 'team' => $p->getTeam()];
        }

        return $out;
    }

    /**
     * @param list<Space> $spaces
     *
     * @return array{?string, \DateTimeImmutable, \DateTimeImmutable}
     */
    private function day(?string $date, array $spaces): array
    {
        $zone = ($spaces[0] ?? null)?->zone() ?? new \DateTimeZone('UTC');
        $date ??= $this->clock->now()->setTimezone($zone)->format('Y-m-d');
        $from = \DateTimeImmutable::createFromFormat('!Y-m-d', $date, $zone);
        if (false === $from || $from->format('Y-m-d') !== $date) {
            return [null, new \DateTimeImmutable(), new \DateTimeImmutable()];
        }

        return [$date, $from, $from->modify('+1 day')];
    }

    private function local(\DateTimeImmutable $t, Space $s): string
    {
        return $t->setTimezone($s->zone())->format(\DATE_ATOM);
    }

    private function badDate(): JsonResponse
    {
        return $this->json(['type' => 'about:blank', 'title' => 'date must look like 2027-01-04', 'status' => 400], Response::HTTP_BAD_REQUEST);
    }

    private function email(): string
    {
        $user = $this->getUser();
        \assert(null !== $user);

        return $user->getUserIdentifier();
    }
}
