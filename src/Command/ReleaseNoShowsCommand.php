<?php

declare(strict_types=1);

namespace App\Command;

use App\Booking\BookingService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'app:bookings:release', description: 'Release rooms nobody checked into within 15 minutes of the start.')]
final class ReleaseNoShowsCommand
{
    public function __construct(private readonly BookingService $bookings)
    {
    }

    public function __invoke(SymfonyStyle $io): int
    {
        $io->success(sprintf('Released %d room bookings.', $this->bookings->releaseNoShows()));

        return Command::SUCCESS;
    }
}
