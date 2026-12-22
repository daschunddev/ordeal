<?php

declare(strict_types=1);

namespace Ordeal\Bridge\Laravel;

use Illuminate\Testing\TestResponse;
use RuntimeException;

/**
 * Treats an HTTP response as the outcome of an action. A 2xx or 3xx status means
 * the action happened and a 4xx means it was refused. A 5xx is a bug and throws
 * the app's exception.
 */
final class Endpoint
{
    private const MAX_BODY_IN_ERROR = 200;

    public static function happened(TestResponse $response): bool
    {
        $httpResponse = $response->baseResponse;
        if ($httpResponse->isServerError()) {
            if ($response->exception !== null) {
                throw $response->exception;
            }

            $body = substr((string) $httpResponse->getContent(), 0, self::MAX_BODY_IN_ERROR);

            throw new RuntimeException("HTTP {$httpResponse->getStatusCode()}: {$body}");
        }

        return !$httpResponse->isClientError();
    }
}
