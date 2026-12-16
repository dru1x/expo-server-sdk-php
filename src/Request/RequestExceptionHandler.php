<?php

namespace Dru1x\ExpoPush\Request;

use Dru1x\ExpoPush\PushError\PushError;
use Dru1x\ExpoPush\PushError\PushErrorCode;
use Dru1x\ExpoPush\PushError\PushErrorList;
use JsonException;
use Saloon\Exceptions\Request\FatalRequestException;
use Saloon\Exceptions\Request\RequestException;
use Saloon\RateLimitPlugin\Exceptions\RateLimitReachedException;
use Throwable;

final class RequestExceptionHandler
{
    public function __construct(protected int $batchSize, protected int $totalCount, protected PushErrorList $errors) {}

    public function __invoke(Throwable $exception, int $requestIndex): void
    {
        $startIndex = $requestIndex * $this->batchSize;
        $endIndex   = min($startIndex + $this->batchSize, $this->totalCount) - 1;

        // The request completely failed
        if ($exception instanceof FatalRequestException) {
            $this->errors->push(new PushError(
                code: PushErrorCode::Failed,
                message: $exception->getMessage(),
                startIndex: $startIndex,
                endIndex: $endIndex,
            ));
            return;
        }

        // A rate limit was reached
        if ($exception instanceof RateLimitReachedException) {
            $this->errors->push(new PushError(
                code: PushErrorCode::TooManyRequests,
                message: $exception->getMessage(),
                startIndex: $startIndex,
                endIndex: $endIndex,
            ));
            return;
        }

        // Something other than an HTTP failure happened (e.g. the request body couldn't be built)
        if (!$exception instanceof RequestException) {
            $this->errors->push(new PushError(
                code: PushErrorCode::Failed,
                message: $exception->getMessage(),
                startIndex: $startIndex,
                endIndex: $endIndex,
            ));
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
        if (!is_array($responseErrors)) {
            $this->errors->push(new PushError(
                code: PushErrorCode::Failed,
                message: $exception->getMessage(),
                startIndex: $startIndex,
                endIndex: $endIndex,
            ));
            return;
        }

        // Errors were found in the response body
        foreach ($responseErrors as $responseError) {
            $responseErrorCode = $responseError['code'] ?? null;

            $this->errors->push(new PushError(
                code: PushErrorCode::tryFrom($responseErrorCode) ?? PushErrorCode::Unknown,
                message: $responseError['message'] ?? 'Unknown error',
                details: $responseError['details'] ?? null,
                startIndex: $startIndex,
                endIndex: $endIndex,
            ));
        }
    }
}
