<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\ApiToken;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'app:token:revoke', description: 'Revoke every API token of a person, e.g. when they leave or lose a laptop.')]
final class RevokeTokensCommand
{
    public function __construct(private readonly EntityManagerInterface $em)
    {
    }

    public function __invoke(SymfonyStyle $io, #[Argument('E-mail of the person')] string $email): int
    {
        $tokens = $this->em->getRepository(ApiToken::class)->findBy(['email' => strtolower($email)]);
        foreach ($tokens as $token) {
            $this->em->remove($token);
        }
        $this->em->flush();
        $io->success(sprintf('%d token(s) revoked.', \count($tokens)));

        return Command::SUCCESS;
    }
}
