<?php

declare(strict_types=1);

namespace App\Dto;

use Symfony\Component\Serializer\Attribute\Context;
use Symfony\Component\Serializer\Normalizer\DateTimeNormalizer;
use Symfony\Component\Validator\Constraints as Assert;

final class MoveBooking
{
    /** With an offset, always: a bare "10:00" would silently mean 10:00 in the server's zone. */
    private const string TIME = 'Y-m-d\TH:i:sP';

    public function __construct(
        #[Assert\NotNull, Context([DateTimeNormalizer::FORMAT_KEY => self::TIME])]
        public ?\DateTimeImmutable $startsAt = null,
        #[Assert\NotNull, Context([DateTimeNormalizer::FORMAT_KEY => self::TIME])]
        public ?\DateTimeImmutable $endsAt = null,
    ) {
    }
}
