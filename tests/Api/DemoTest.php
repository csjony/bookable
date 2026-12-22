<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Command\DemoResetCommand;
use Psr\Clock\ClockInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Style\SymfonyStyle;

final class DemoTest extends ApiTestCase
{
    private function resetDemo(bool $demo): int
    {
        $clock = static::getContainer()->get(ClockInterface::class);
        $command = new DemoResetCommand($this->em, $clock, $demo);

        return $command(new SymfonyStyle(new ArrayInput([]), new BufferedOutput()));
    }

    public function testTheWebAppIsServedAndTheDemoIsOffByDefault(): void
    {
        $this->client->request('GET', '/');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('<title>Bookable', (string) $this->client->getResponse()->getContent());

        $this->client->request('GET', '/config.json');
        self::assertSame(['demo' => []], json_decode((string) $this->client->getResponse()->getContent(), true));
    }

    public function testTheResetRefusesOutsideTheDemo(): void
    {
        self::assertSame(Command::FAILURE, $this->resetDemo(false));
        self::assertGreaterThan(0, (int) $this->em->getConnection()->fetchOne('SELECT count(*) FROM spaces'));
    }

    public function testTheDemoDataLoadsAndItsTokensWork(): void
    {
        self::assertSame(Command::SUCCESS, $this->resetDemo(true));

        $this->client->request('GET', '/api/spaces', server: ['HTTP_AUTHORIZATION' => 'Bearer '.DemoResetCommand::MEMBER_TOKEN]);
        self::assertResponseIsSuccessful();
        $names = array_column(json_decode((string) $this->client->getResponse()->getContent(), true), 'name');
        self::assertContains('Fjord', $names);
        self::assertCount(6, $names);

        $this->client->request('GET', '/api/bookings/mine', server: ['HTTP_AUTHORIZATION' => 'Bearer '.DemoResetCommand::MEMBER_TOKEN]);
        self::assertResponseIsSuccessful();
        self::assertNotEmpty(json_decode((string) $this->client->getResponse()->getContent(), true));

        // Running it again starts over instead of piling up.
        self::assertSame(Command::SUCCESS, $this->resetDemo(true));
        self::assertSame(8, (int) $this->em->getConnection()->fetchOne('SELECT count(*) FROM bookings'));
    }
}
