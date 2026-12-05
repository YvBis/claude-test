<?php

declare(strict_types=1);

namespace App\Infrastructure\Api\EventSubscriber;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Single envelope for `/api` failures reaching `kernel.exception`
 * (except `/api/doc*`, which keeps the framework behavior).
 *
 * Priority -10: after the security `ExceptionListener` (1), which rewrites
 * `AccessDeniedException` to `AccessDeniedHttpException` or answers 401
 * itself via the entry point, and after `logKernelException` (0), which
 * already logs uncaught throwables — so this listener logs nothing. The
 * response stops propagation, shielding it from `onKernelException` (-128).
 *
 * Guard order matters: an already-set response (security, Lexik) wins;
 * `AccessDeniedHttpException` becomes the generic 403 envelope (the message
 * is never leaked); `UnauthorizedHttpException` becomes the bare 401 envelope
 * used by the controller identity guard; a throttled request becomes the 429
 * envelope; any other `HttpExceptionInterface` keeps the framework rendering;
 * only a non-HTTP throwable becomes the bare 500 envelope.
 */
final class ApiExceptionSubscriber implements EventSubscriberInterface
{
    #[\Override]
    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::EXCEPTION => ['onKernelException', -10]];
    }

    public function onKernelException(ExceptionEvent $event): void
    {
        $path = $event->getRequest()->getPathInfo();
        if (!\str_starts_with($path, '/api') || \str_starts_with($path, '/api/doc')) {
            return;
        }

        if ($event->getResponse() instanceof Response) {
            return;
        }

        $throwable = $event->getThrowable();

        // Specific before general: AccessDeniedHttpException IS-A
        // HttpExceptionInterface, so this branch must stay first — the guard
        // below would otherwise swallow the 403 envelope into a no-op.
        if ($throwable instanceof AccessDeniedHttpException) {
            $event->setResponse(new JsonResponse(
                ['error' => 'Forbidden', 'message' => 'Forbidden'],
                Response::HTTP_FORBIDDEN,
            ));

            return;
        }

        // Must precede the HttpExceptionInterface no-op below, which would let
        // a 429 escape without the envelope.
        if ($throwable instanceof TooManyRequestsHttpException) {
            $response = new JsonResponse(
                ['error' => 'Too Many Requests', 'message' => $throwable->getMessage()],
                Response::HTTP_TOO_MANY_REQUESTS,
            );

            $retryAfter = $throwable->getHeaders()['Retry-After'] ?? null;
            if (null !== $retryAfter) {
                $response->headers->set('Retry-After', (string) $retryAfter);
            }

            $event->setResponse($response);

            return;
        }

        // Must precede the generic HttpExceptionInterface no-op: the framework
        // would otherwise render the exception in its own 401 body shape.
        if ($throwable instanceof UnauthorizedHttpException) {
            $event->setResponse(new JsonResponse(
                ['error' => 'Unauthorized'],
                Response::HTTP_UNAUTHORIZED,
            ));

            return;
        }

        if ($throwable instanceof HttpExceptionInterface) {
            return;
        }

        $event->setResponse(new JsonResponse(
            ['error' => 'Internal Server Error'],
            Response::HTTP_INTERNAL_SERVER_ERROR,
        ));
    }
}
