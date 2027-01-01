<?php

declare(strict_types=1);

namespace App\Booking;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/** Days the office is closed although it is a weekday. Which calendar applies is a setting: PUBLIC_HOLIDAYS. */
final readonly class PublicHolidays
{
    private const array FIXED = [
        '01-01' => 'New Year\'s Day',
        '03-08' => 'International Women\'s Day',
        '05-01' => 'Labour Day',
        '10-03' => 'German Unity Day',
        '12-25' => 'Christmas Day',
        '12-26' => 'Second day of Christmas',
    ];
    /** Days after Easter Sunday. */
    private const array EASTER = [-2 => 'Good Friday', 1 => 'Easter Monday', 39 => 'Ascension Day', 50 => 'Whit Monday'];

    public function __construct(#[Autowire(env: 'PUBLIC_HOLIDAYS')] private string $calendar = '')
    {
        if (!\in_array($calendar, ['', 'berlin'], true)) {
            throw new \InvalidArgumentException("PUBLIC_HOLIDAYS is \"$calendar\"; it can be \"berlin\" or empty.");
        }
    }

    /** The holiday's name, or null on an ordinary day. Only the date counts, as written in its own zone. */
    public function on(\DateTimeImmutable $day): ?string
    {
        if ('' === $this->calendar) {
            return null;
        }
        $date = new \DateTimeImmutable($day->format('Y-m-d'), new \DateTimeZone('UTC'));

        return self::FIXED[$date->format('m-d')]
            ?? self::EASTER[intdiv($date->getTimestamp() - self::easter((int) $date->format('Y'))->getTimestamp(), 86400)]
            ?? null;
    }

    /** @return array<string, string> date => name, for the days a calendar shows */
    public function between(\DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $out = [];
        for ($d = $from; $d <= $to; $d = $d->modify('+1 day')) {
            if (null !== $name = $this->on($d)) {
                $out[$d->format('Y-m-d')] = $name;
            }
        }

        return $out;
    }

    /** Easter Sunday, by the anonymous Gregorian algorithm. */
    private static function easter(int $y): \DateTimeImmutable
    {
        $a = $y % 19;
        $b = intdiv($y, 100);
        $c = $y % 100;
        $h = (19 * $a + $b - intdiv($b, 4) - intdiv($b - intdiv($b + 8, 25) + 1, 3) + 15) % 30;
        $l = (32 + 2 * ($b % 4) + 2 * intdiv($c, 4) - $h - ($c % 4)) % 7;
        $m = intdiv($a + 11 * $h + 22 * $l, 451);
        $n = $h + $l - 7 * $m + 114;

        return new \DateTimeImmutable(sprintf('%d-%02d-%02d', $y, intdiv($n, 31), $n % 31 + 1), new \DateTimeZone('UTC'));
    }
}
