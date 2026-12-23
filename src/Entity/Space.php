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

    /** Floor, where on the floor plan (0 to 1000 across, 0 to 600 down) and which area. */
    #[ORM\Column]
    private int $floor = 1;

    #[ORM\Column]
    private int $mapX = 0;

    #[ORM\Column]
    private int $mapY = 0;

    #[ORM\Column(length: 60)]
    private string $area = '';

    /** @var list<string> e.g. screen, video, whiteboard, phone */
    #[ORM\Column(type: Types::JSON)]
    private array $amenities = [];

    public function placeAt(int $floor, int $x, int $y, string $area): self
    {
        $this->floor = $floor;
        $this->mapX = $x;
        $this->mapY = $y;
        $this->area = $area;

        return $this;
    }

    /** @param list<string> $amenities */
    public function withAmenities(array $amenities): self
    {
        $this->amenities = array_values(array_unique($amenities));

        return $this;
    }

    public function getFloor(): int
    {
        return $this->floor;
    }

    public function getMapX(): int
    {
        return $this->mapX;
    }

    public function getMapY(): int
    {
        return $this->mapY;
    }

    public function getArea(): string
    {
        return $this->area;
    }

    /** @return list<string> */
    public function getAmenities(): array
    {
        return $this->amenities;
    }

    /** @param list<string> $wanted */
    public function hasAmenities(array $wanted): bool
    {
        return [] === array_diff($wanted, $this->amenities);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'kind' => $this->kind->value,
            'capacity' => $this->capacity,
            'location' => $this->location,
            'floor' => $this->floor,
            'area' => $this->area,
            'map' => ['x' => $this->mapX, 'y' => $this->mapY],
            'amenities' => $this->amenities,
            'time_zone' => $this->timeZone,
            'opens_at' => $this->opensAt->format('H:i'),
            'closes_at' => $this->closesAt->format('H:i'),
            'open_days' => $this->openDays,
        ];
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
