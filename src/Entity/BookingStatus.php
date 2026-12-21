<?php

declare(strict_types=1);

namespace App\Entity;

enum BookingStatus: string
{
    case Confirmed = 'confirmed';
    case Cancelled = 'cancelled';
}
