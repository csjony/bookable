<?php

declare(strict_types=1);

namespace App\Entity;

enum BookingStatus: string
{
    case Confirmed = 'confirmed';
    case Cancelled = 'cancelled';
    /** A room nobody checked into within 15 minutes of the start; the slot went back to everyone. */
    case Released = 'released';
}
