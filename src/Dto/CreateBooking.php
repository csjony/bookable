<?php

declare(strict_types=1);

namespace App\Dto;

use Symfony\Component\Validator\Constraints as Assert;

final class CreateBooking
{
    public function __construct(
        #[Assert\NotNull, Assert\Positive]
        public ?int $spaceId = null,
        #[Assert\NotNull]
        public ?\DateTimeImmutable $startsAt = null,
        #[Assert\NotNull]
        public ?\DateTimeImmutable $endsAt = null,
        #[Assert\NotBlank, Assert\Length(max: 120)]
        public string $title = '',
        #[Assert\Positive]
        public int $attendees = 1,
    ) {
    }
}
