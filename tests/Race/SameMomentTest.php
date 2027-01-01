<?php

declare(strict_types=1);

namespace App\Tests\Race;

use App\Tests\Api\ApiTestCase;

/** Eight people press "Book" on the same room at the same moment, sixty times over. */
final class SameMomentTest extends ApiTestCase
{
    private const int PEOPLE = 8;
    private const int SLOTS = 60;

    public function testOneWinsAndEveryoneElseIsToldSo(): void
    {
        $at = microtime(true) + 1.5;
        $workers = [];
        for ($p = 0; $p < self::PEOPLE; ++$p) {
            $pipes = [];
            $process = proc_open(
                [\PHP_BINARY, __DIR__.'/worker.php', (string) $this->room->getId(), "person$p@example.com", (string) $at, (string) self::SLOTS],
                [1 => ['pipe', 'w'], 2 => \STDERR],
                $pipes,
            );
            self::assertIsResource($process);
            $workers[] = [$process, $pipes[1]];
        }
        $answers = [];
        foreach ($workers as [$process, $out]) {
            $answers[] = json_decode((string) stream_get_contents($out), true, flags: \JSON_THROW_ON_ERROR);
            self::assertSame(0, proc_close($process));
        }

        self::assertSame(['409', 'booked'], $this->kinds($answers), 'A booking or a plain "already booked", and never a server error.');

        // Slots are half an hour long and start every quarter hour, so neighbours compete too.
        $db = $this->em->getConnection();
        self::assertSame(0, (int) $db->fetchOne('SELECT count(*) FROM bookings a JOIN bookings b ON a.id < b.id AND a.space_id = b.space_id AND tstzrange(a.starts_at, a.ends_at) && tstzrange(b.starts_at, b.ends_at)'));
        $booked = \count(array_filter(array_merge(...$answers), fn (string $a) => 'booked' === $a));
        self::assertSame($booked, (int) $db->fetchOne('SELECT count(*) FROM bookings'));
        self::assertGreaterThanOrEqual(self::SLOTS / 2, $booked);
    }

    /**
     * @param list<list<string>> $answers
     *
     * @return list<string>
     */
    private function kinds(array $answers): array
    {
        $kinds = array_values(array_unique(array_merge(...$answers)));
        sort($kinds);

        return $kinds;
    }
}
