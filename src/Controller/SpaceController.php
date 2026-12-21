<?php

declare(strict_types=1);

namespace App\Controller;

use App\Booking\BookingService;
use App\Dto\CreateSpace;
use App\Entity\Space;
use App\Entity\SpaceKind;
use App\Repository\BookingRepository;
use App\Repository\SpaceRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryParameter;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/api/spaces')]
final class SpaceController extends AbstractController
{
    public function __construct(private readonly SpaceRepository $spaces)
    {
    }

    #[Route('', methods: ['GET'])]
    public function list(
        #[MapQueryParameter] ?string $kind = null,
        #[MapQueryParameter] int $capacity = 1,
    ): JsonResponse {
        $kindEnum = null === $kind ? null : SpaceKind::tryFrom($kind);
        if (null !== $kind && null === $kindEnum) {
            return $this->json(['title' => 'kind must be room or desk'], Response::HTTP_BAD_REQUEST);
        }

        return $this->json(array_map($this->view(...), $this->spaces->search($kindEnum, max(1, $capacity))));
    }

    #[Route('', methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function create(#[MapRequestPayload] CreateSpace $in, EntityManagerInterface $em): JsonResponse
    {
        \assert(null !== $in->kind);
        $space = new Space(
            $in->name,
            $in->kind,
            $in->capacity,
            $in->location,
            $in->timeZone,
            new \DateTimeImmutable($in->opensAt),
            new \DateTimeImmutable($in->closesAt),
            array_values(array_map(intval(...), $in->openDays)),
        );
        $em->persist($space);
        $em->flush();

        return $this->json($this->view($space), Response::HTTP_CREATED);
    }

    #[Route('/{id<\d+>}/availability', methods: ['GET'])]
    public function availability(Space $space, BookingService $bookings, #[MapQueryParameter] string $date): JsonResponse
    {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            return $this->json(['title' => 'date must look like 2027-01-04'], Response::HTTP_BAD_REQUEST);
        }

        return $this->json(['space' => $this->view($space), 'date' => $date, 'free' => $bookings->availability($space, $date)]);
    }

    #[Route('/{id<\d+>}/bookings', methods: ['GET'])]
    public function bookings(Space $space, BookingRepository $repo, #[MapQueryParameter] string $date): JsonResponse
    {
        $from = \DateTimeImmutable::createFromFormat('!Y-m-d', $date, $space->zone());
        if (false === $from) {
            return $this->json(['title' => 'date must look like 2027-01-04'], Response::HTTP_BAD_REQUEST);
        }
        $list = $repo->confirmedBetween($space, $from, $from->modify('+1 day'));

        // Everyone sees when a space is busy; only the owner and admins see who booked it.
        return $this->json(array_map(function ($b) {
            $row = $b->toArray();
            if ($b->getOwnerEmail() !== $this->getUser()?->getUserIdentifier() && !$this->isGranted('ROLE_ADMIN')) {
                unset($row['owner'], $row['title']);
            }

            return $row;
        }, $list));
    }

    /** @return array<string, mixed> */
    private function view(Space $s): array
    {
        return [
            'id' => $s->getId(),
            'name' => $s->getName(),
            'kind' => $s->getKind()->value,
            'capacity' => $s->getCapacity(),
            'location' => $s->getLocation(),
            'time_zone' => $s->zone()->getName(),
            'opens_at' => $s->getOpensAt()->format('H:i'),
            'closes_at' => $s->getClosesAt()->format('H:i'),
            'open_days' => $s->getOpenDays(),
        ];
    }
}
