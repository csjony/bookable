<?php

declare(strict_types=1);

namespace App\Controller;

use App\Booking\BookingException;
use App\Booking\BookingService;
use App\Dto\CreateBooking;
use App\Entity\Booking;
use App\Entity\Space;
use App\Repository\BookingRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/api/bookings')]
final class BookingController extends AbstractController
{
    public function __construct(private readonly BookingService $bookings)
    {
    }

    #[Route('', methods: ['POST'])]
    public function create(#[MapRequestPayload] CreateBooking $in, EntityManagerInterface $em): JsonResponse
    {
        \assert(null !== $in->spaceId && null !== $in->startsAt && null !== $in->endsAt);
        $space = $em->find(Space::class, $in->spaceId);
        if (null === $space) {
            throw new BookingException(404, 'No such space.');
        }
        $booking = $this->bookings->book($space, $this->me(), $in->startsAt, $in->endsAt, $in->title, $in->attendees);

        return $this->json($booking->toArray(), Response::HTTP_CREATED);
    }

    #[Route('/mine', methods: ['GET'])]
    public function mine(BookingRepository $repo, ClockInterface $clock): JsonResponse
    {
        return $this->json(array_map(fn (Booking $b) => $b->toArray(), $repo->upcomingFor($this->me(), $clock->now())));
    }

    #[Route('/{id<\d+>}', methods: ['DELETE'])]
    public function cancel(Booking $booking): Response
    {
        $this->bookings->cancel($booking, $this->me(), $this->isGranted('ROLE_ADMIN'));

        return new Response(status: Response::HTTP_NO_CONTENT);
    }

    private function me(): string
    {
        $user = $this->getUser();
        \assert(null !== $user);

        return $user->getUserIdentifier();
    }
}
