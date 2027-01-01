<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Entity\Person;
use App\Entity\Space;
use App\Entity\SpaceKind;
use Symfony\Component\Clock\MockClock;

/** The clock stands at Monday 4 January 2027, 09:00 in Berlin (08:00 UTC). */
final class OfficeApiTest extends ApiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // Keep one container for the whole test, so moving the clock sticks between requests.
        $this->client->disableReboot();
        $this->room->withAmenities(['screen', 'whiteboard'])->placeAt(2, 100, 100, 'Engineering');
        $this->desk->placeAt(3, 400, 200, 'Sales');
        $this->em->persist(new Person('ana@example.com', 'Ana Lima', 'Sales'));
        $this->em->persist(new Person('ben@example.com', 'Ben Carter', 'Engineering'));
        $this->em->flush();
    }

    /** The test environment swaps the clock service for a MockClock (config/services.yaml). */
    private string $clockService = 'clock';

    private function clock(): MockClock
    {
        $clock = static::getContainer()->get($this->clockService);
        \assert($clock instanceof MockClock);

        return $clock;
    }

    public function testWeeklySeriesSkipsTakenWeeksAndCancelsTogether(): void
    {
        $this->book(self::BEN, $this->room, '2027-01-12T10:00:00+01:00', '2027-01-12T11:00:00+01:00');
        [$status, $body] = $this->api('POST', '/api/bookings', self::ANA, [
            'space_id' => $this->room->getId(), 'starts_at' => '2027-01-05T10:00:00+01:00', 'ends_at' => '2027-01-05T11:00:00+01:00',
            'title' => 'Weekly 1:1', 'attendees' => 2, 'weeks' => 3,
        ]);
        self::assertSame(201, $status);
        self::assertCount(2, $body['booked']);
        self::assertSame(['2027-01-05T10:00:00+01:00', '2027-01-19T10:00:00+01:00'], array_column($body['booked'], 'starts_at'));
        self::assertSame('2027-01-12', $body['skipped'][0]['date']);
        self::assertSame($body['series_id'], $body['booked'][1]['series_id']);

        [$status, $body] = $this->api('DELETE', '/api/bookings/series/'.$body['series_id'], self::ANA);
        self::assertSame(200, $status);
        self::assertSame(2, $body['cancelled']);
        self::assertSame([], $this->api('GET', '/api/bookings/mine', self::ANA)[1]);
    }

    public function testMovingABookingKeepsEveryRule(): void
    {
        $this->book(self::BEN, $this->room, '2027-01-05T12:00:00+01:00', '2027-01-05T13:00:00+01:00');
        $id = $this->book(self::ANA, $this->room, '2027-01-05T10:00:00+01:00', '2027-01-05T11:00:00+01:00')[1]['id'];
        [$status, $body] = $this->api('PATCH', "/api/bookings/$id", self::ANA, ['starts_at' => '2027-01-05T11:30:00+01:00', 'ends_at' => '2027-01-05T12:30:00+01:00']);
        self::assertSame(409, $status);
        self::assertSame('Booked from 12:00 to 13:00.', $body['violations'][0]['message']);
        self::assertSame(403, $this->api('PATCH', "/api/bookings/$id", self::BEN, ['starts_at' => '2027-01-05T10:00:00+01:00', 'ends_at' => '2027-01-05T12:00:00+01:00'])[0]);
        [$status, $body] = $this->api('PATCH', "/api/bookings/$id", self::ANA, ['starts_at' => '2027-01-05T10:00:00+01:00', 'ends_at' => '2027-01-05T12:00:00+01:00']);
        self::assertSame(200, $status);
        self::assertSame('2027-01-05T12:00:00+01:00', $body['ends_at']);
    }

    public function testCheckInWindowAndNoShowsAreReleased(): void
    {
        $kept = $this->book(self::ANA, $this->room, '2027-01-04T09:30:00+01:00', '2027-01-04T10:00:00+01:00')[1]['id'];
        $missed = $this->book(self::BEN, $this->room, '2027-01-04T10:00:00+01:00', '2027-01-04T11:00:00+01:00')[1]['id'];

        [$status, $body] = $this->api('POST', "/api/bookings/$kept/check-in", self::ANA);
        self::assertSame(409, $status);
        self::assertSame('Check-in opens at 09:15, 15 minutes before the start.', $body['title']);
        $this->clock()->modify('+20 minutes'); // 09:20
        self::assertSame(403, $this->api('POST', "/api/bookings/$kept/check-in", self::BEN)[0]);
        [$status, $body] = $this->api('POST', "/api/bookings/$kept/check-in", self::ANA);
        self::assertSame(200, $status);
        self::assertNotNull($body['checked_in_at']);
        self::assertNull($body['check_in']);

        $this->clock()->modify('+56 minutes'); // 10:16: Ben's meeting started 16 minutes ago with nobody there
        [, $day] = $this->api('GET', '/api/rooms/day?date=2027-01-04', self::ANA);
        self::assertSame([$kept], array_column($day['rooms'][0]['bookings'], 'id'));
        [$status, $body] = $this->api('POST', "/api/bookings/$missed/check-in", self::BEN);
        self::assertSame(409, $status);
        self::assertStringContainsString('released', $body['title']);
        // The slot is free again for anyone.
        self::assertSame(201, $this->book(self::ADMIN, $this->room, '2027-01-04T10:30:00+01:00', '2027-01-04T11:00:00+01:00')[0]);
    }

    public function testTheDayAcrossRoomsHidesOtherPeoplesMeetings(): void
    {
        $this->book(self::ANA, $this->room, '2027-01-05T10:00:00+01:00', '2027-01-05T11:00:00+01:00', 'Pricing review');
        [, $asBen] = $this->api('GET', '/api/rooms/day?date=2027-01-05', self::BEN);
        $b = $asBen['rooms'][0]['bookings'][0];
        self::assertFalse($b['mine']);
        self::assertArrayNotHasKey('title', $b);
        self::assertArrayNotHasKey('owner', $b);
        [, $asAdmin] = $this->api('GET', '/api/rooms/day?date=2027-01-05', self::ADMIN);
        self::assertSame('Ana Lima', $asAdmin['rooms'][0]['bookings'][0]['owner']);
        self::assertSame(['screen', 'whiteboard'], $asAdmin['rooms'][0]['amenities']);
        self::assertSame(400, $this->api('GET', '/api/rooms/day?date=05.01.2027', self::BEN)[0]);
    }

    public function testDeskMapShowsWhoSitsWhere(): void
    {
        $this->book(self::ANA, $this->desk, '2027-01-05T09:00:00+01:00', '2027-01-05T17:00:00+01:00', 'Desk', 1);
        [, $body] = $this->api('GET', '/api/desks?date=2027-01-05', self::BEN);
        self::assertSame([3], $body['floors']);
        self::assertSame('Ana Lima', $body['desks'][0]['booking']['name']);
        self::assertSame('Sales', $body['desks'][0]['booking']['team']);
        self::assertSame(['x' => 400, 'y' => 200], $body['desks'][0]['map']);
        [, $mine] = $this->api('GET', '/api/desks?date=2027-01-05', self::ANA);
        self::assertTrue($mine['desks'][0]['booking']['mine']);
    }

    public function testFindPicksTheSmallestRoomThatFitsAndOffersLaterTimes(): void
    {
        $big = (new Space('Atlas', SpaceKind::Room, 12, 'Floor 3', 'Europe/Berlin', new \DateTimeImmutable('08:00'), new \DateTimeImmutable('18:00')))
            ->withAmenities(['screen', 'video', 'whiteboard']);
        $this->em->persist($big);
        $this->em->flush();

        [, $body] = $this->api('GET', '/api/find?date=2027-01-05&from=10:00&to=11:00&people=4&amenities=screen', self::ANA);
        self::assertSame(['Fjord', 'Atlas'], array_column($body['rooms'], 'name'));
        self::assertSame(2, $body['rooms'][0]['spare_seats']);
        [, $body] = $this->api('GET', '/api/find?date=2027-01-05&from=10:00&to=11:00&people=4&amenities=video', self::ANA);
        self::assertSame(['Atlas'], array_column($body['rooms'], 'name'));

        $this->book(self::BEN, $big, '2027-01-05T09:00:00+01:00', '2027-01-05T11:30:00+01:00');
        [, $body] = $this->api('GET', '/api/find?date=2027-01-05&from=10:00&to=11:00&people=8', self::ANA);
        self::assertSame([], $body['rooms']);
        self::assertSame('2027-01-05T11:30:00+01:00', $body['later'][0]['starts_at']);
        self::assertSame(400, $this->api('GET', '/api/find?date=2027-01-05&from=11:00&to=10:00', self::ANA)[0]);
    }

    public function testFindOffersOnlyWhatCanBeBooked(): void
    {
        $find = fn (string $when) => $this->api('GET', "/api/find?$when&people=2", self::ANA)[1]['rooms'];
        self::assertCount(1, $find('date=2027-01-05&from=10:00&to=11:00'));
        self::assertSame([], $find('date=2027-01-09&from=10:00&to=11:00'), 'closed on Saturdays');
        self::assertSame([], $find('date=2027-01-04&from=08:00&to=08:30'), 'already past');
        self::assertSame([], $find('date=2027-01-05&from=10:00&to=16:00'), 'longer than a room can be booked');
    }

    public function testAPublicHolidayIsClosedEverywhere(): void
    {
        self::assertSame('New Year\'s Day', $this->api('GET', '/api/me', self::ANA)[1]['holidays']['2027-01-01']);
        $this->clock()->modify('2027-03-01 08:00:00');
        [$status, $body] = $this->book(self::ANA, $this->room, '2027-03-26T10:00:00+01:00', '2027-03-26T11:00:00+01:00');
        self::assertSame(422, $status);
        self::assertSame('The office is closed on 26 March: Good Friday.', $body['violations'][0]['message']);
        [, $found] = $this->api('GET', '/api/find?date=2027-03-26&from=10:00&to=11:00', self::ANA);
        self::assertSame([[], []], [$found['rooms'], $found['later']]);
    }

    public function testInsightsAreForAdmins(): void
    {
        $db = $this->em->getConnection();
        // Last Tuesday: one meeting held, one no-show.
        $db->executeStatement(<<<'SQL'
            INSERT INTO bookings (space_id, kind, owner_email, starts_at, ends_at, title, attendees, status, created_at, checked_in_at, released_at) VALUES
              (?, 'room', 'ana@example.com', '2026-12-29 09:00:00+00', '2026-12-29 10:00:00+00', 'Held', 4, 'confirmed', '2026-12-20', '2026-12-29 09:02:00+00', NULL),
              (?, 'room', 'ben@example.com', '2026-12-29 12:00:00+00', '2026-12-29 13:00:00+00', 'No-show', 2, 'released', '2026-12-20', NULL, '2026-12-29 12:15:00+00'),
              (?, 'desk', 'ben@example.com', '2026-12-29 08:00:00+00', '2026-12-29 16:00:00+00', 'Desk', 1, 'confirmed', '2026-12-20', NULL, NULL)
            SQL, [$this->room->getId(), $this->room->getId(), $this->desk->getId()]);
        self::assertSame(403, $this->api('GET', '/api/insights', self::ANA)[0]);
        [$status, $body] = $this->api('GET', '/api/insights?weeks=1', self::ADMIN);
        self::assertSame(200, $status);
        self::assertSame(4, $body['working_days']); // New Year's Day was that Friday
        self::assertSame(0.5, $body['totals']['no_show_rate']);
        self::assertSame(0.75, $body['totals']['hours_given_back']);
        self::assertSame(1, $body['rooms'][0]['meetings']);
        self::assertEqualsWithDelta(60 / (10 * 60 * 4), $body['rooms'][0]['utilisation'], 0.001);
        self::assertSame(0.25, $body['totals']['desk_occupancy']);
        self::assertSame(['weekday' => 2, 'occupancy' => 1], $body['desks'][1]);
        self::assertCount(55, $body['heatmap']);
    }
}
