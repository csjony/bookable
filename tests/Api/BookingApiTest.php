<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Entity\Space;
use App\Entity\SpaceKind;
use Doctrine\DBAL\Exception\DriverException;

final class BookingApiTest extends ApiTestCase
{
    public function testNeedsAValidToken(): void
    {
        self::assertSame(401, $this->api('GET', '/api/spaces', null)[0]);
        self::assertSame(401, $this->api('GET', '/api/spaces', 'wrong')[0]);
        self::assertSame(200, $this->api('GET', '/api/spaces', self::ANA)[0]);
    }

    public function testBookAndListMine(): void
    {
        [$status, $body] = $this->book(self::ANA, $this->room, '2027-01-05T10:00:00+01:00', '2027-01-05T11:00:00+01:00');
        self::assertSame(201, $status);
        self::assertSame('Fjord', $body['space']['name']);
        self::assertSame('2027-01-05T10:00:00+01:00', $body['starts_at']);

        [$status, $mine] = $this->api('GET', '/api/bookings/mine', self::ANA);
        self::assertSame(200, $status);
        self::assertCount(1, $mine);
        self::assertSame([], $this->api('GET', '/api/bookings/mine', self::BEN)[1]);
    }

    public function testNoDoubleBookingOfASpace(): void
    {
        $this->book(self::ANA, $this->room, '2027-01-05T10:00:00+01:00', '2027-01-05T11:00:00+01:00');
        [$status, $body] = $this->book(self::BEN, $this->room, '2027-01-05T10:30:00+01:00', '2027-01-05T11:30:00+01:00');
        self::assertSame(409, $status);
        self::assertSame('Fjord is already booked for part of that time.', $body['title']);
        self::assertSame([['code' => 'taken', 'message' => 'Booked from 10:00 to 11:00.']], $body['violations']);

        // Back to back is fine: bookings are [start, end).
        self::assertSame(201, $this->book(self::BEN, $this->room, '2027-01-05T11:00:00+01:00', '2027-01-05T12:00:00+01:00')[0]);
    }

    public function testOnePersonHoldsOneRoomAndOneDeskAtATime(): void
    {
        $other = new Space('Atlas', SpaceKind::Room, 12, 'Floor 3', 'Europe/Berlin', new \DateTimeImmutable('08:00'), new \DateTimeImmutable('18:00'));
        $this->em->persist($other);
        $this->em->flush();
        self::assertSame(201, $this->book(self::ANA, $this->room, '2027-01-05T10:00:00+01:00', '2027-01-05T11:00:00+01:00')[0]);
        // A desk for the day and a meeting room at the same time is normal.
        self::assertSame(201, $this->book(self::ANA, $this->desk, '2027-01-05T09:00:00+01:00', '2027-01-05T17:00:00+01:00', attendees: 1)[0]);
        // Two rooms at once is not.
        [$status, $body] = $this->book(self::ANA, $other, '2027-01-05T10:45:00+01:00', '2027-01-05T12:00:00+01:00');
        self::assertSame(409, $status);
        self::assertSame('You already have a room at that time.', $body['title']);
        self::assertSame('owner_busy', $body['violations'][0]['code']);
    }

    public function testTheDatabaseRefusesOverlapsEvenWithoutTheApp(): void
    {
        $this->book(self::ANA, $this->room, '2027-01-05T10:00:00+01:00', '2027-01-05T11:00:00+01:00');
        $this->expectException(DriverException::class);
        $this->expectExceptionMessage('bookings_no_overlap');
        $this->em->getConnection()->executeStatement(<<<'SQL'
            INSERT INTO bookings (space_id, kind, owner_email, starts_at, ends_at, title, attendees, status, created_at)
            VALUES (?, 'room', 'sneaky@example.com', '2027-01-05 09:30:00+00', '2027-01-05 10:30:00+00', 'x', 1, 'confirmed', now())
            SQL, [$this->room->getId()]);
    }

    public function testRulesComeBackAsReasons(): void
    {
        [$status, $body] = $this->book(self::ANA, $this->room, '2027-01-05T17:30:00+01:00', '2027-01-05T19:00:00+01:00', attendees: 9);
        self::assertSame(422, $status);
        self::assertSame(['outside_hours', 'over_capacity'], array_column($body['violations'], 'code'));
        self::assertSame('Fjord is open 08:00 to 18:00.', $body['violations'][0]['message']);
    }

    public function testInvalidBodiesGetFieldErrors(): void
    {
        [$status, $body] = $this->api('POST', '/api/bookings', self::ANA, ['space_id' => $this->room->getId(), 'title' => '']);
        self::assertSame(422, $status);
        self::assertArrayHasKey('title', $body['fields']);
        self::assertArrayHasKey('startsAt', $body['fields']);

        // A time without an offset could mean any zone.
        [$status, $body] = $this->book(self::ANA, $this->room, '2027-01-05T10:00:00', '2027-01-05T11:00:00+01:00');
        self::assertSame(422, $status);
        self::assertArrayHasKey('startsAt', $body['fields']);
    }

    public function testCancellingFreesTheSlotAndOnlyTheOwnerOrAnAdminCan(): void
    {
        [, $booking] = $this->book(self::ANA, $this->room, '2027-01-05T10:00:00+01:00', '2027-01-05T11:00:00+01:00');
        $id = $booking['id'];
        self::assertSame(403, $this->api('DELETE', "/api/bookings/$id", self::BEN)[0]);
        self::assertSame(204, $this->api('DELETE', "/api/bookings/$id", self::ANA)[0]);
        self::assertSame(409, $this->api('DELETE', "/api/bookings/$id", self::ANA)[0]);
        self::assertSame(201, $this->book(self::BEN, $this->room, '2027-01-05T10:00:00+01:00', '2027-01-05T11:00:00+01:00')[0]);

        [, $bens] = $this->api('GET', '/api/bookings/mine', self::BEN);
        self::assertSame(204, $this->api('DELETE', '/api/bookings/'.$bens[0]['id'], self::ADMIN)[0]);
    }

    public function testAvailabilityAndPrivacyOfOtherPeoplesBookings(): void
    {
        $this->book(self::ANA, $this->room, '2027-01-05T10:00:00+01:00', '2027-01-05T11:30:00+01:00', 'Secret project');
        [$status, $body] = $this->api('GET', '/api/spaces/'.$this->room->getId().'/availability?date=2027-01-05', self::BEN);
        self::assertSame(200, $status);
        self::assertSame([
            ['starts_at' => '2027-01-05T08:00:00+01:00', 'ends_at' => '2027-01-05T10:00:00+01:00'],
            ['starts_at' => '2027-01-05T11:30:00+01:00', 'ends_at' => '2027-01-05T18:00:00+01:00'],
        ], $body['free']);

        [, $seenByBen] = $this->api('GET', '/api/spaces/'.$this->room->getId().'/bookings?date=2027-01-05', self::BEN);
        self::assertArrayNotHasKey('title', $seenByBen[0]);
        self::assertArrayNotHasKey('owner', $seenByBen[0]);
        [, $seenByAna] = $this->api('GET', '/api/spaces/'.$this->room->getId().'/bookings?date=2027-01-05', self::ANA);
        self::assertSame('Secret project', $seenByAna[0]['title']);

        // Today, already partly gone: availability starts now (09:00 Berlin), on the quarter hour.
        [, $today] = $this->api('GET', '/api/spaces/'.$this->room->getId().'/availability?date=2027-01-04', self::BEN);
        self::assertSame('2027-01-04T09:00:00+01:00', $today['free'][0]['starts_at']);
        [, $saturday] = $this->api('GET', '/api/spaces/'.$this->room->getId().'/availability?date=2027-01-09', self::BEN);
        self::assertSame([], $saturday['free']);
    }

    public function testOnlyAdminsCreateSpaces(): void
    {
        $space = ['name' => 'Atrium', 'kind' => 'room', 'capacity' => 12, 'location' => 'Ground floor',
            'time_zone' => 'Europe/Lisbon', 'opens_at' => '09:00', 'closes_at' => '17:00'];
        self::assertSame(403, $this->api('POST', '/api/spaces', self::ANA, $space)[0]);
        [$status, $body] = $this->api('POST', '/api/spaces', self::ADMIN, $space);
        self::assertSame(201, $status);
        self::assertSame('Europe/Lisbon', $body['time_zone']);

        [$status, $body] = $this->api('POST', '/api/spaces', self::ADMIN, [...$space, 'closes_at' => '08:00', 'time_zone' => 'Mars/Base']);
        self::assertSame(422, $status);
        self::assertArrayHasKey('timeZone', $body['fields']);

        [, $rooms] = $this->api('GET', '/api/spaces?kind=room&capacity=10', self::ANA);
        self::assertSame(['Atrium'], array_column($rooms, 'name'));
    }
}
