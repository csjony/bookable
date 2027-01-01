<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Booking\BookingPolicy;
use App\Booking\PublicHolidays;
use App\Booking\Violation;
use App\Entity\Space;
use App\Entity\SpaceKind;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class PublicHolidaysTest extends TestCase
{
    #[TestWith(['2027-01-01', 'New Year\'s Day'])]
    #[TestWith(['2026-04-03', 'Good Friday'])]
    #[TestWith(['2026-04-06', 'Easter Monday'])]
    #[TestWith(['2027-03-26', 'Good Friday'])]
    #[TestWith(['2027-05-06', 'Ascension Day'])]
    #[TestWith(['2027-05-17', 'Whit Monday'])]
    #[TestWith(['2026-12-31', null])]
    #[TestWith(['2027-01-04', null])]
    public function testBerlin(string $day, ?string $name): void
    {
        self::assertSame($name, (new PublicHolidays('berlin'))->on(new \DateTimeImmutable($day.' 23:30', new \DateTimeZone('Europe/Berlin'))));
        self::assertNull((new PublicHolidays())->on(new \DateTimeImmutable($day)));
    }

    public function testNothingCanBeBookedOnOne(): void
    {
        $room = new Space('Atlas', SpaceKind::Room, 6, 'Floor 2', 'Europe/Berlin', new \DateTimeImmutable('08:00'), new \DateTimeImmutable('19:00'));
        $at = fn (string $time) => new \DateTimeImmutable("2027-03-26 $time", new \DateTimeZone('Europe/Berlin'));
        $violations = (new BookingPolicy(new PublicHolidays('berlin')))->check($room, $at('10:00'), $at('11:00'), 2, new \DateTimeImmutable('2027-03-01'));
        self::assertSame(['The office is closed on 26 March: Good Friday.'], array_map(fn (Violation $v) => $v->message, $violations));
    }

    public function testAMisspelledCalendarStopsTheApp(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new PublicHolidays('belrin');
    }
}
