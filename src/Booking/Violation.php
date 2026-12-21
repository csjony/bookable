<?php

declare(strict_types=1);

namespace App\Booking;

final readonly class Violation implements \JsonSerializable
{
    public function __construct(public string $code, public string $message)
    {
    }

    /** @return array{code: string, message: string} */
    public function jsonSerialize(): array
    {
        return ['code' => $this->code, 'message' => $this->message];
    }
}
