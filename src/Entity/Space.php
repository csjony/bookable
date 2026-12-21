<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\SpaceRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/** A bookable room or desk, open between two local times on weekdays it lists. */
#[ORM\Entity(repositoryClass: SpaceRepository::class)]
#[ORM\Table(name: 'spaces')]
class Space
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    /**
     * @param list<int> $openDays ISO weekdays, 1 = Monday
     */
    public function __construct(
        #[ORM\Column(length: 80)]
        private string $name,
        #[ORM\Column(length: 10, enumType: SpaceKind::class)]
        private SpaceKind $kind,
        #[ORM\Column]
        private int $capacity,
        #[ORM\Column(length: 120)]
        private string $location,
        #[ORM\Column(length: 64)]
        private string $timeZone,
        #[ORM\Column(type: Types::TIME_IMMUTABLE)]
        private \DateTimeImmutable $opensAt,
        #[ORM\Column(type: Types::TIME_IMMUTABLE)]
        private \DateTimeImmutable $closesAt,
        #[ORM\Column(type: Types::JSON)]
        private array $openDays = [1, 2, 3, 4, 5],
        #[ORM\Column]
        private bool $active = true,
    ) {
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getKind(): SpaceKind
    {
        return $this->kind;
    }

    public function getCapacity(): int
    {
        return $this->capacity;
    }

    public function getLocation(): string
    {
        return $this->location;
    }

    public function zone(): \DateTimeZone
    {
        return new \DateTimeZone($this->timeZone);
    }

    public function getOpensAt(): \DateTimeImmutable
    {
        return $this->opensAt;
    }

    public function getClosesAt(): \DateTimeImmutable
    {
        return $this->closesAt;
    }

    /** @return list<int> */
    public function getOpenDays(): array
    {
        return $this->openDays;
    }

    public function isActive(): bool
    {
        return $this->active;
    }

    /**
     * Opening and closing instants on a local date ('Y-m-d').
     *
     * @return array{\DateTimeImmutable, \DateTimeImmutable}
     */
    public function hoursOn(string $day): array
    {
        $open = new \DateTimeImmutable($day.' '.$this->opensAt->format('H:i'), $this->zone());
        $close = new \DateTimeImmutable($day.' '.$this->closesAt->format('H:i'), $this->zone());

        return [$open, $close];
    }
}
