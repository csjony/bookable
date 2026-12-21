<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Booking\BookingPolicy;
use App\Booking\Violation;
use App\Entity\Space;
use App\Entity\SpaceKind;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class BookingPolicyTest extends TestCase
{
    private const string NOW = '2027-01-04 08:00 UTC'; // a Monday

    private static function room(bool $active = true): Space
    {
        return new Space('Fjord', SpaceKind::Room, 6, 'Floor 2', 'Europe/Berlin',
            new \DateTimeImmutable('08:00'), new \DateTimeImmutable('18:00'), [1, 2, 3, 4, 5], $active);
    }

    /** @return list<string> */
    private static function codes(string $start, string $end, int $attendees = 2, ?Space $space = null): array
    {
        $zone = new \DateTimeZone('Europe/Berlin');
        $violations = (new BookingPolicy())->check(
            $space ?? self::room(),
            new \DateTimeImmutable($start, $zone),
            new \DateTimeImmutable($end, $zone),
            $attendees,
            new \DateTimeImmutable(self::NOW),
        );

        return array_map(fn (Violation $v) => $v->code, $violations);
    }

    public function testAValidBookingPasses(): void
    {
        self::assertSame([], self::codes('2027-01-05 10:00', '2027-01-05 11:30'));
    }

    /** @return iterable<string, array{string, string, int, string}> */
    public static function broken(): iterable
    {
        yield 'ends before it starts' => ['2027-01-05 11:00', '2027-01-05 10:00', 2, 'invalid_times'];
        yield 'off the quarter hour' => ['2027-01-05 10:05', '2027-01-05 11:00', 2, 'not_on_slot'];
        yield 'in the past' => ['2027-01-04 08:00', '2027-01-04 09:00', 2, 'in_the_past'];
        yield 'too far ahead' => ['2027-03-15 10:00', '2027-03-15 11:00', 2, 'too_far_ahead'];
        yield 'room longer than 4 hours' => ['2027-01-05 09:00', '2027-01-05 13:15', 2, 'too_long'];
        yield 'before opening' => ['2027-01-05 07:30', '2027-01-05 09:00', 2, 'outside_hours'];
        yield 'after closing' => ['2027-01-05 17:30', '2027-01-05 18:15', 2, 'outside_hours'];
        yield 'over two days' => ['2027-01-05 17:00', '2027-01-06 09:00', 2, 'spans_days'];
        yield 'on a Saturday' => ['2027-01-09 10:00', '2027-01-09 11:00', 2, 'closed_day'];
        yield 'too many people' => ['2027-01-05 10:00', '2027-01-05 11:00', 7, 'over_capacity'];
        yield 'nobody attending' => ['2027-01-05 10:00', '2027-01-05 11:00', 0, 'attendees'];
    }

    #[DataProvider('broken')]
    public function testRules(string $start, string $end, int $attendees, string $code): void
    {
        self::assertContains($code, self::codes($start, $end, $attendees));
    }

    public function testOpeningHoursAreInTheSpacesTimeZone(): void
    {
        // 07:30 UTC is 08:30 in Berlin in winter, so it's inside opening hours.
        $violations = (new BookingPolicy())->check(
            self::room(),
            new \DateTimeImmutable('2027-01-05 07:30 UTC'),
            new \DateTimeImmutable('2027-01-05 08:30 UTC'),
            2,
            new \DateTimeImmutable(self::NOW),
        );
        self::assertSame([], $violations);
    }

    public function testInactiveSpaceIsRefusedOutright(): void
    {
        self::assertSame(['space_inactive'], self::codes('2027-01-05 10:00', '2027-01-05 11:00', 2, self::room(false)));
    }

    public function testDesksCanBeBookedForAWorkingDay(): void
    {
        $desk = new Space('Desk 14', SpaceKind::Desk, 1, 'Floor 3', 'Europe/Berlin',
            new \DateTimeImmutable('07:00'), new \DateTimeImmutable('19:00'));
        self::assertSame([], self::codes('2027-01-05 08:00', '2027-01-05 17:00', 1, $desk));
    }
}
