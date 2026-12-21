<?php

declare(strict_types=1);

namespace App\EventListener;

use App\Booking\BookingException;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\Validator\Exception\ValidationFailedException;

/** Every /api error is RFC 9457 problem details, with rule violations or field errors listed. */
#[AsEventListener]
final class ApiExceptionListener
{
    public function __invoke(ExceptionEvent $event): void
    {
        if (!str_starts_with($event->getRequest()->getPathInfo(), '/api/')) {
            return;
        }
        $e = $event->getThrowable();
        $body = ['type' => 'about:blank'];

        if ($e instanceof BookingException) {
            $status = $e->status;
            $body['title'] = $e->getMessage();
            if ([] !== $e->violations) {
                $body['violations'] = $e->violations;
            }
        } elseif ($e instanceof HttpExceptionInterface) {
            $status = $e->getStatusCode();
            $body['title'] = self::title($status, $e->getMessage());
            $previous = $e->getPrevious();
            if ($previous instanceof ValidationFailedException) {
                $status = 422;
                $body['title'] = 'Some fields are not valid.';
                $fields = [];
                foreach ($previous->getViolations() as $v) {
                    $fields[$v->getPropertyPath() ?: '_'] ??= (string) $v->getMessage();
                }
                $body['fields'] = $fields;
            }
        } else {
            return; // a real bug: let Symfony log it and answer 500
        }

        $body['status'] = $status;
        $event->setResponse(new JsonResponse($body, $status, ['Content-Type' => 'application/problem+json']));
    }

    private static function title(int $status, string $message): string
    {
        return match (true) {
            404 === $status => 'Not found.',
            401 === $status => 'Sign in with an API token.',
            403 === $status => 'You are not allowed to do that.',
            '' !== $message && $status < 500 => $message,
            default => 'Something went wrong.',
        };
    }
}
