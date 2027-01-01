<?php

declare(strict_types=1);

/*
 * One of several processes that all want the same slots at the same moment; see SameMomentTest.
 * Prints what it got for each slot: "booked", or the HTTP status a person would have seen.
 *
 * Usage: php worker.php <space id> <owner> <start time> <slots>
 */

use App\Booking\BookingException;
use App\Booking\BookingService;
use App\Entity\Space;
use App\Kernel;
use Doctrine\Persistence\ManagerRegistry;
use Psr\Container\ContainerInterface;

require dirname(__DIR__).'/bootstrap.php';

[, $spaceId, $owner, $at, $slots] = $argv;
$kernel = new Kernel('test', false);
$kernel->boot();
$container = $kernel->getContainer()->get('test.service_container');
if (!$container instanceof ContainerInterface) {
    throw new LogicException('The test container is not there.');
}
$bookings = $container->get(BookingService::class);
$registry = $container->get(ManagerRegistry::class);
$first = new DateTimeImmutable('2027-01-05T08:00:00+01:00');

$got = [];
for ($i = 0; $i < (int) $slots; ++$i) {
    $space = $registry->getManager()->find(Space::class, (int) $spaceId) ?? throw new LogicException('No such space.');
    $start = $first->modify(sprintf('+%d days +%d minutes', intdiv($i, 30) * 7, $i % 30 * 15));
    // Everyone waits for the same moment, then asks.
    usleep(max(0, (int) (((float) $at + $i * 0.05 - microtime(true)) * 1e6)));
    try {
        $bookings->book($space, $owner, $start, $start->modify('+30 minutes'), 'Race', 1);
        $got[] = 'booked';
    } catch (BookingException $e) {
        $got[] = (string) $e->status;
    } catch (Throwable $e) {
        $got[] = '500 '.$e::class;
        $registry->resetManager();
    }
}
echo json_encode($got), "\n";
