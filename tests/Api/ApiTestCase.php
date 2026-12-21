<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Entity\ApiToken;
use App\Entity\Space;
use App\Entity\SpaceKind;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/** Real PostgreSQL (the exclusion constraints are the point), clean tables for every test. */
abstract class ApiTestCase extends WebTestCase
{
    protected const string ADMIN = 'admin-token';
    protected const string ANA = 'ana-token';
    protected const string BEN = 'ben-token';

    protected KernelBrowser $client;
    protected EntityManagerInterface $em;
    protected Space $room;
    protected Space $desk;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        \assert($em instanceof EntityManagerInterface);
        $this->em = $em;
        $this->em->getConnection()->executeStatement('TRUNCATE bookings, spaces, api_tokens RESTART IDENTITY CASCADE');

        $this->room = new Space('Fjord', SpaceKind::Room, 6, 'Floor 2', 'Europe/Berlin',
            new \DateTimeImmutable('08:00'), new \DateTimeImmutable('18:00'));
        $this->desk = new Space('Desk 14', SpaceKind::Desk, 1, 'Floor 3', 'Europe/Berlin',
            new \DateTimeImmutable('07:00'), new \DateTimeImmutable('19:00'));
        $this->em->persist($this->room);
        $this->em->persist($this->desk);
        $this->em->persist(new ApiToken(ApiToken::hash(self::ADMIN), 'admin@example.com', true));
        $this->em->persist(new ApiToken(ApiToken::hash(self::ANA), 'ana@example.com'));
        $this->em->persist(new ApiToken(ApiToken::hash(self::BEN), 'ben@example.com'));
        $this->em->flush();
    }

    /**
     * @param array<string, mixed>|null $body
     *
     * @return array{int, mixed}
     */
    protected function api(string $method, string $uri, ?string $token, ?array $body = null): array
    {
        $headers = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];
        if (null !== $token) {
            $headers['HTTP_AUTHORIZATION'] = 'Bearer '.$token;
        }
        $this->client->request($method, $uri, server: $headers, content: null === $body ? null : json_encode($body, \JSON_THROW_ON_ERROR));
        $response = $this->client->getResponse();
        $content = (string) $response->getContent();

        return [$response->getStatusCode(), '' === $content ? null : json_decode($content, true, flags: \JSON_THROW_ON_ERROR)];
    }

    /** @return array{int, mixed} */
    protected function book(string $token, Space $space, string $start, string $end, string $title = 'Planning', int $attendees = 2): array
    {
        return $this->api('POST', '/api/bookings', $token, [
            'space_id' => $space->getId(),
            'starts_at' => $start,
            'ends_at' => $end,
            'title' => $title,
            'attendees' => $attendees,
        ]);
    }
}
