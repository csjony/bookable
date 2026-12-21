<?php

declare(strict_types=1);

namespace App\Booking;

/** A booking request that can't be honoured, with the HTTP status and reasons to report. */
final class BookingException extends \RuntimeException
{
    /** @param list<Violation> $violations */
    public function __construct(public readonly int $status, string $message, public readonly array $violations = [])
    {
        parent::__construct($message);
    }
}
