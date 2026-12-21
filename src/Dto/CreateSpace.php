<?php

declare(strict_types=1);

namespace App\Dto;

use App\Entity\SpaceKind;
use Symfony\Component\Validator\Constraints as Assert;

final class CreateSpace
{
    /** @param list<int> $openDays */
    public function __construct(
        #[Assert\NotBlank, Assert\Length(max: 80)]
        public string $name = '',
        #[Assert\NotNull]
        public ?SpaceKind $kind = null,
        #[Assert\Positive, Assert\LessThanOrEqual(200)]
        public int $capacity = 1,
        #[Assert\NotBlank, Assert\Length(max: 120)]
        public string $location = '',
        #[Assert\Timezone]
        public string $timeZone = 'UTC',
        #[Assert\Regex('/^([01]\d|2[0-3]):[0-5]\d$/', message: 'Use HH:MM.')]
        public string $opensAt = '08:00',
        #[Assert\Regex('/^([01]\d|2[0-3]):[0-5]\d$/', message: 'Use HH:MM.')]
        public string $closesAt = '18:00',
        #[Assert\Count(min: 1, max: 7), Assert\All([new Assert\Range(min: 1, max: 7)]), Assert\Unique]
        public array $openDays = [1, 2, 3, 4, 5],
    ) {
    }

    #[Assert\IsTrue(message: 'The space has to close after it opens.')]
    public function isClosingAfterOpening(): bool
    {
        return $this->closesAt > $this->opensAt;
    }
}
