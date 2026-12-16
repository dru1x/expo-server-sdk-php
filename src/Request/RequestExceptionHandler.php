<?php

namespace Dru1x\ExpoPush\Request;

use Dru1x\ExpoPush\PushError\PushError;
use Dru1x\ExpoPush\PushError\PushErrorCode;
use Dru1x\ExpoPush\PushError\PushErrorList;
use JsonException;
use Saloon\Exceptions\Request\FatalRequestException;
use Saloon\Exceptions\Request\RequestException;
use Saloon\RateLimitPlugin\Exceptions\RateLimitReachedException;

final class RequestExceptionHandler
{
    public function __construct(protected int $batchSize, protected int $totalCount, protected PushErrorList $errors) {}

    public function __invoke(FatalRequestException|RequestException|RateLimitReachedException $exception, int $requestIndex): void
    {
        // The request completely failed
        if ($exception instanceof FatalRequestException) {
            $this->recordFailure($requestIndex, $exception->getMessage());
            return;
        }

        // A rate limit was reached
        if ($exception instanceof RateLimitReachedException) {
            $this->recordFailure($requestIndex, $exception->getMessage(), PushErrorCode::TooManyRequests);
            return;
        }

        // The request itself was successful, but the response may contain errors
        $response = $exception->getResponse();

        try {
            $responseErrors = $response->json('errors');
        } catch (JsonException) {
            $responseErrors = null;
        }

        // No errors were present in the response body
        if (!is_array($responseErrors) || $responseErrors === []) {
            $this->recordFailure($requestIndex, $exception->getMessage());
            return;
        }

        // Errors were found in the response body
        $this->recordResponseErrors($requestIndex, $responseErrors);
    }

    /**
     * Record a single error covering every item in the given request
     *
     * @param int           $requestIndex The index of the request in the pool
     * @param string        $message A description of what went wrong
     * @param PushErrorCode $code
     *
     * @return void
     */
    public function recordFailure(int $requestIndex, string $message, PushErrorCode $code = PushErrorCode::Failed): void
    {
        [$startIndex, $endIndex] = $this->indexRange($requestIndex);

        $this->errors->push(new PushError(
            code: $code,
            message: $message,
            startIndex: $startIndex,
            endIndex: $endIndex,
        ));
    }

    /**
     * Record the request-level errors from an Expo response body, each covering every item in the given request
     *
     * @param int          $requestIndex The index of the request in the pool
     * @param array<mixed> $responseErrors The `errors` array from the response body
     *
     * @return void
     */
    public function recordResponseErrors(int $requestIndex, array $responseErrors): void
    {
        [$startIndex, $endIndex] = $this->indexRange($requestIndex);

        foreach ($responseErrors as $responseError) {
            $responseError     = is_array($responseError) ? $responseError : [];
            $responseErrorCode = $responseError['code'] ?? null;
            $responseMessage   = $responseError['message'] ?? null;
            $responseDetails   = $responseError['details'] ?? null;

            $this->errors->push(new PushError(
                code: is_string($responseErrorCode)
                    ? PushErrorCode::tryFrom($responseErrorCode) ?? PushErrorCode::Unknown
                    : PushErrorCode::Unknown,
                message: is_string($responseMessage) ? $responseMessage : 'Unknown error',
                details: is_array($responseDetails) ? $responseDetails : null,
                startIndex: $startIndex,
                endIndex: $endIndex,
            ));
        }
    }

    // Internals ----

    /**
     * Get the first and last item indexes covered by the given request
     *
     * @return array{int, int}
     */
    protected function indexRange(int $requestIndex): array
    {
        $startIndex = $requestIndex * $this->batchSize;
        $endIndex   = min($startIndex + $this->batchSize, $this->totalCount) - 1;

        return [$startIndex, $endIndex];
    }
}
