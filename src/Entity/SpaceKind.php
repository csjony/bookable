<?php

declare(strict_types=1);

namespace App\Entity;

enum SpaceKind: string
{
    case Room = 'room';
    case Desk = 'desk';

    /** Longest single booking allowed for this kind of space. */
    public function maxMinutes(): int
    {
        return match ($this) {
            self::Room => 4 * 60,
            self::Desk => 10 * 60,
        };
    }
}
