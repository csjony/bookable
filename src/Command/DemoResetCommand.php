<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\ApiToken;
use App\Entity\Booking;
use App\Entity\Space;
use App\Entity\SpaceKind;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Wipes the database and loads the public demo: an office with rooms and desks,
 * a few people's bookings, and two well-known tokens for the one-click sign-in.
 * Refuses to run unless APP_DEMO=1, so it can never touch a real deployment.
 */
#[AsCommand(name: 'app:demo:reset', description: 'Reset the database to the public demo data (APP_DEMO=1 only).')]
final class DemoResetCommand
{
    public const string MEMBER_TOKEN = 'bk_demo_member_maya_2026';
    public const string ADMIN_TOKEN = 'bk_demo_admin_office_2026';

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly ClockInterface $clock,
        #[Autowire('%env(bool:APP_DEMO)%')]
        private readonly bool $demo,
    ) {
    }

    public function __invoke(SymfonyStyle $io): int
    {
        if (!$this->demo) {
            $io->error('This wipes every booking. It only runs with APP_DEMO=1.');

            return Command::FAILURE;
        }

        $this->em->getConnection()->executeStatement('TRUNCATE bookings, spaces, api_tokens RESTART IDENTITY CASCADE');
        // Forget entities loaded before the wipe; their ids are about to be reused.
        $this->em->clear();

        $zone = 'Europe/Berlin';
        $allWeek = [1, 2, 3, 4, 5, 6, 7];
        $open = new \DateTimeImmutable('08:00');
        $close = new \DateTimeImmutable('20:00');
        /** @var array<string, Space> $spaces */
        $spaces = [];
        foreach ([
            ['Fjord', SpaceKind::Room, 6, 'Floor 2, by the kitchen'],
            ['Atlas', SpaceKind::Room, 12, 'Floor 3, screen and video kit'],
            ['Nook', SpaceKind::Room, 2, 'Floor 2, phone booth'],
            ['Desk A1', SpaceKind::Desk, 1, 'Floor 2, window row'],
            ['Desk A2', SpaceKind::Desk, 1, 'Floor 2, window row'],
            ['Desk B1', SpaceKind::Desk, 1, 'Floor 3, quiet zone'],
        ] as [$name, $kind, $capacity, $where]) {
            $space = new Space($name, $kind, $capacity, $where, $zone, $open, $close, $allWeek);
            $this->em->persist($space);
            $spaces[$name] = $space;
        }

        $this->em->persist(new ApiToken(ApiToken::hash(self::MEMBER_TOKEN), 'maya@northwind.example', false));
        $this->em->persist(new ApiToken(ApiToken::hash(self::ADMIN_TOKEN), 'office@northwind.example', true));

        $today = $this->clock->now()->setTimezone(new \DateTimeZone($zone))->setTime(0, 0);
        $at = fn (int $day, string $time) => new \DateTimeImmutable($today->modify("+$day days")->format('Y-m-d').' '.$time, new \DateTimeZone($zone));
        foreach ([
            ['Fjord', 'jonas@northwind.example', 0, '09:00', '10:00', 'Sprint planning', 6],
            ['Fjord', 'lena@northwind.example', 0, '13:00', '14:30', 'Design review', 4],
            ['Fjord', 'maya@northwind.example', 1, '10:00', '11:00', 'Hiring sync', 3],
            ['Atlas', 'office@northwind.example', 0, '11:00', '12:00', 'All hands', 12],
            ['Atlas', 'omar@northwind.example', 0, '15:00', '17:00', 'Customer workshop', 8],
            ['Nook', 'lena@northwind.example', 0, '10:00', '10:30', 'Call with a supplier', 1],
            ['Desk A1', 'chloe@northwind.example', 0, '08:00', '18:00', 'Focus day', 1],
            ['Desk B1', 'maya@northwind.example', 2, '09:00', '17:00', 'Quiet day', 1],
        ] as [$space, $owner, $day, $from, $to, $title, $people]) {
            $this->em->persist(new Booking($spaces[$space], $owner, $at($day, $from), $at($day, $to), $title, $people));
        }
        $this->em->flush();

        $io->success('Demo data loaded.');

        return Command::SUCCESS;
    }
}
