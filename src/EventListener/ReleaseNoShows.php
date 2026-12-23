<?php

declare(strict_types=1);

namespace App\EventListener;

use App\Booking\BookingService;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\RequestEvent;

/**
 * Before answering any API request, give back rooms nobody checked into. Doing it on read
 * means the answer is always current without a scheduler; `app:bookings:release` does the
 * same from cron for installs that want it.
 */
#[AsEventListener(priority: 4)]
final class ReleaseNoShows
{
    public function __construct(private readonly BookingService $bookings)
    {
    }

    public function __invoke(RequestEvent $event): void
    {
        if ($event->isMainRequest() && str_starts_with($event->getRequest()->getPathInfo(), '/api/')) {
            $this->bookings->releaseNoShows();
        }
    }
}
