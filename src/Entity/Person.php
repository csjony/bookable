<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/** A name and team for an e-mail address, so colleagues see who sits where. */
#[ORM\Entity]
#[ORM\Table(name: 'people')]
class Person
{
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(length: 180)]
        private string $email,
        #[ORM\Column(length: 80)]
        private string $name,
        #[ORM\Column(length: 60)]
        private string $team,
    ) {
    }

    public function getEmail(): string
    {
        return $this->email;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getTeam(): string
    {
        return $this->team;
    }
}
