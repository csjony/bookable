<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\BookingRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * A confirmed booking holds its space for [startsAt, endsAt). The database refuses two
 * confirmed bookings of one space that overlap (an exclusion constraint), so double
 * bookings are impossible even when two requests arrive at the same moment.
 */
#[ORM\Entity(repositoryClass: BookingRepository::class)]
#[ORM\Table(name: 'bookings')]
#[ORM\Index(name: 'bookings_owner_start', columns: ['owner_email', 'starts_at'])]
#[ORM\Index(name: 'bookings_series', columns: ['series_id'])]
class Booking
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 12, enumType: BookingStatus::class)]
    private BookingStatus $status = BookingStatus::Confirmed;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $cancelledAt = null;

    /** Copied from the space, so the database can allow one room and one desk per person at a time. */
    #[ORM\Column(length: 10, enumType: SpaceKind::class)]
    private SpaceKind $kind;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $checkedInAt = null;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $releasedAt = null;

    /** Bookings made together as a weekly series share this id. */
    #[ORM\Column(length: 36, nullable: true)]
    private ?string $seriesId = null;

    public function __construct(
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false)]
        private Space $space,
        #[ORM\Column(length: 180)]
        private string $ownerEmail,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        private \DateTimeImmutable $startsAt,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        private \DateTimeImmutable $endsAt,
        #[ORM\Column(length: 120)]
        private string $title,
        #[ORM\Column]
        private int $attendees = 1,
        ?\DateTimeImmutable $createdAt = null,
    ) {
        $this->createdAt = $createdAt ?? new \DateTimeImmutable();
        $this->kind = $space->getKind();
    }

    public function checkIn(\DateTimeImmutable $at): void
    {
        $this->checkedInAt = $at;
    }

    public function release(\DateTimeImmutable $at): void
    {
        $this->status = BookingStatus::Released;
        $this->releasedAt = $at;
    }

    public function moveTo(\DateTimeImmutable $start, \DateTimeImmutable $end): void
    {
        $this->startsAt = $start;
        $this->endsAt = $end;
    }

    public function partOf(?string $seriesId): self
    {
        $this->seriesId = $seriesId;

        return $this;
    }

    public function getKind(): SpaceKind
    {
        return $this->kind;
    }

    public function getCheckedInAt(): ?\DateTimeImmutable
    {
        return $this->checkedInAt;
    }

    public function getReleasedAt(): ?\DateTimeImmutable
    {
        return $this->releasedAt;
    }

    public function getSeriesId(): ?string
    {
        return $this->seriesId;
    }

    /** Rooms must be checked into between 15 minutes before and 15 minutes after the start. */
    public function needsCheckIn(): bool
    {
        return SpaceKind::Room === $this->kind && null === $this->checkedInAt;
    }

    public function checkInOpensAt(): \DateTimeImmutable
    {
        return $this->startsAt->modify('-15 minutes');
    }

    public function releasesAt(): \DateTimeImmutable
    {
        return $this->startsAt->modify('+15 minutes');
    }

    public function cancel(\DateTimeImmutable $at): void
    {
        $this->status = BookingStatus::Cancelled;
        $this->cancelledAt = $at;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getSpace(): Space
    {
        return $this->space;
    }

    public function getOwnerEmail(): string
    {
        return $this->ownerEmail;
    }

    public function getStartsAt(): \DateTimeImmutable
    {
        return $this->startsAt;
    }

    public function getEndsAt(): \DateTimeImmutable
    {
        return $this->endsAt;
    }

    public function getTitle(): string
    {
        return $this->title;
    }

    public function getAttendees(): int
    {
        return $this->attendees;
    }

    public function getStatus(): BookingStatus
    {
        return $this->status;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getCancelledAt(): ?\DateTimeImmutable
    {
        return $this->cancelledAt;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $zone = $this->space->zone();

        return [
            'id' => $this->id,
            'space' => ['id' => $this->space->getId(), 'name' => $this->space->getName()],
            'owner' => $this->ownerEmail,
            'title' => $this->title,
            'attendees' => $this->attendees,
            'starts_at' => $this->startsAt->setTimezone($zone)->format(\DATE_ATOM),
            'ends_at' => $this->endsAt->setTimezone($zone)->format(\DATE_ATOM),
            'status' => $this->status->value,
            'kind' => $this->kind->value,
            'location' => $this->space->getLocation(),
            'floor' => $this->space->getFloor(),
            'series_id' => $this->seriesId,
            'checked_in_at' => $this->checkedInAt?->setTimezone($zone)->format(\DATE_ATOM),
            'check_in' => $this->needsCheckIn() ? [
                'opens_at' => $this->checkInOpensAt()->setTimezone($zone)->format(\DATE_ATOM),
                'releases_at' => $this->releasesAt()->setTimezone($zone)->format(\DATE_ATOM),
            ] : null,
        ];
    }
}
