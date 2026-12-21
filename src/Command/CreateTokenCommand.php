<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\ApiToken;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'app:token:create', description: 'Create an API token for a person. The token is shown once.')]
final class CreateTokenCommand
{
    public function __construct(private readonly EntityManagerInterface $em)
    {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Argument('E-mail of the person the token belongs to')] string $email,
        #[Option('Can create spaces and cancel anyone\'s booking')] bool $admin = false,
    ): int {
        if (false === filter_var($email, \FILTER_VALIDATE_EMAIL)) {
            $io->error('That is not an e-mail address.');

            return Command::INVALID;
        }
        $token = 'bk_'.bin2hex(random_bytes(24));
        $this->em->persist(new ApiToken(ApiToken::hash($token), strtolower($email), $admin));
        $this->em->flush();
        $io->success('Token created. Store it now; only its hash is kept.');
        $io->writeln($token);

        return Command::SUCCESS;
    }
}
