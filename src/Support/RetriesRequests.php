<?php

namespace Dru1x\ExpoPush\Support;

use DateTimeImmutable;
use DateTimeZone;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Promise\Utils;
use Saloon\Exceptions\Request\FatalRequestException;
use Saloon\Exceptions\Request\RequestException;
use Saloon\Http\Connector;
use Saloon\Http\Faking\MockClient;
use Saloon\Http\Request;
use Throwable;

/**
 * This adds a retry capability to asynchronous requests sent through a Saloon connector.
 *
 * @see Connector::send()
 * @see https://github.com/saloonphp/saloon/pull/323
 */
trait RetriesRequests
{
    /**
     * The longest `Retry-After` delay that will be waited for, in milliseconds; a longer one isn't retried
     */
    public const MAX_RETRY_AFTER_MS = 60_000;

    /**
     * Whether to randomise backoff delays ("full jitter"), so concurrent requests don't retry in lockstep
     */
    public bool $useJitter = true;

    /**
     * Send a synchronous request and retry if it fails.
     *
     * @param callable(Throwable, Request): (bool)|null $handleRetry
     * @param int $attempt The index of this request in a sequence of retries
     * @param int $delayMs An optional number of milliseconds to delay this attempt by, without blocking other pooled requests
     *
     * @throws FatalRequestException|RequestException
     */
    protected function sendAsyncWithRetries(Request $request, ?MockClient $mockClient = null, ?callable $handleRetry = null, int $attempt = 1, int $delayMs = 0): PromiseInterface
    {
        // Allow retries by default, unless `$handleRetry` is specified
        if (is_null($handleRetry)) {
            $handleRetry = static fn(Throwable $throwable, Request $request): bool => true;
        }

        // Send off the request asynchronously (deferring it if this is a retry) and register a rejection handler
        return $this->sendAsyncDelayed($request, $mockClient, $delayMs)
            ->otherwise(function (FatalRequestException|RequestException $exception) use ($request, $mockClient, $handleRetry, $attempt) {

                $maxTries = $request->tries ?? $this->tries;
                $retryInterval = $request->retryInterval ?? $this->retryInterval;
                $throwOnMaxTries = $request->throwOnMaxTries ?? $this->throwOnMaxTries;
                $useExponentialBackoff = $request->useExponentialBackoff ?? $this->useExponentialBackoff;

                // Ensure that max tries is 1 or greater, and retry interval is 0 or greater
                $maxTries = max($maxTries, 1);
                $retryInterval = max($retryInterval, 0);

                // Extract the included exception response, if possible
                $exceptionResponse = $exception instanceof RequestException ? $exception->getResponse() : null;

                // Handle a totally failed request
                if ($exception instanceof FatalRequestException) {
                    $exception->getPendingRequest()->executeFatalPipeline($exception);
                }

                // Handle max tries being exhausted
                if ($attempt === $maxTries) {
                    return isset($exceptionResponse) && $throwOnMaxTries === false ? $exceptionResponse : throw $exception;
                }

                // Check if retries are allowed for this request
                $allowRetry = $handleRetry($exception, $request)
                    && $request->handleRetry($exception, $request)
                    && $this->handleRetry($exception, $request);

                // Handle retries being disallowed
                if ($allowRetry === false) {
                    return isset($exceptionResponse) && $throwOnMaxTries === false ? $exceptionResponse : throw $exception;
                }

                // Work out how long to delay the next attempt by, based on the retry config
                $delayMs = $this->calculateRetryDelay($attempt, $retryInterval, $useExponentialBackoff, $this->useJitter);

                // Honour any delay the server asked for, unless it's too long to wait
                $retryAfterMs = $exception instanceof RequestException
                    ? $this->parseRetryAfter($exception->getResponse()->header('Retry-After'))
                    : null;

                if ($retryAfterMs !== null) {
                    if ($retryAfterMs > self::MAX_RETRY_AFTER_MS) {
                        return isset($exceptionResponse) && $throwOnMaxTries === false ? $exceptionResponse : throw $exception;
                    }

                    $delayMs = max($delayMs, $retryAfterMs);
                }

                // Retry the request
                return $this->sendAsyncWithRetries($request, $mockClient, $handleRetry, $attempt + 1, $delayMs);
            });
    }

    /**
     * Define whether the request should be retried.
     */
    public function handleRetry(FatalRequestException|RequestException $exception, Request $request): bool
    {
        // Always retry completely failed requests
        if ($exception instanceof FatalRequestException) {
            return true;
        }

        // Otherwise only retry rate-limited (429) responses and responses with a 5xx status
        $status = $exception->getResponse()->status();

        return $status === 429 || $status >= 500;
    }

    /**
     * Send a request asynchronously, deferring its dispatch by the given delay.
     *
     * Unlike `usleep()`, this doesn't block the process - it sets Guzzle's `delay` request
     * option, which is honoured by the underlying handler without stalling other requests
     * that are in flight within the same pool.
     *
     * @see \GuzzleHttp\RequestOptions::DELAY
     */
    protected function sendAsyncDelayed(Request $request, ?MockClient $mockClient = null, int $delayMs = 0): PromiseInterface
    {
        $sender = $this->sender();

        return Utils::task(function () use ($request, $mockClient, $sender, $delayMs) {
            $pendingRequest = $this->createPendingRequest($request, $mockClient)->setAsynchronous(true);

            if ($delayMs > 0) {
                $pendingRequest->config()->add('delay', $delayMs);
            }

            $requestPromise = $pendingRequest->hasFakeResponse()
                ? $this->createFakeResponse($pendingRequest)
                : $sender->sendAsync($pendingRequest);

            return $requestPromise->then(fn($response) => $pendingRequest->executeResponsePipeline($response));
        });
    }

    /**
     * Calculate how long to delay the next retry attempt by, based on the retry config.
     *
     * @param int $attempt The index of the attempt that has just taken place
     * @param int $interval The number of milliseconds to use as the base delay
     * @param bool $useExponentialBackoff If enabled, the interval will be doubled for each subsequent attempt
     * @param bool $useJitter If enabled, a random delay between 0 and the calculated delay is used instead ("full jitter")
     * @return int The delay, in milliseconds
     *
     * @see https://aws.amazon.com/blogs/architecture/exponential-backoff-and-jitter/
     */
    protected function calculateRetryDelay(int $attempt, int $interval, bool $useExponentialBackoff, bool $useJitter = false): int
    {
        $delayMs = $useExponentialBackoff
            ? $interval * (2 ** ($attempt - 1))
            : $interval;

        return $useJitter && $delayMs > 0
            ? random_int(0, $delayMs)
            : $delayMs;
    }

    /**
     * Parse a `Retry-After` header value into a delay in milliseconds
     *
     * @param string|array<string>|null $value Either a number of seconds or an HTTP-date
     * @param int|null $now The current Unix timestamp, for testing
     * @return int|null The delay, or null if the header is missing or invalid
     */
    protected function parseRetryAfter(string|array|null $value, ?int $now = null): ?int
    {
        if (is_array($value)) {
            $value = $value[0] ?? null;
        }

        $value = is_string($value) ? trim($value) : '';

        if ($value === '') {
            return null;
        }

        // A number of seconds
        if (ctype_digit($value)) {
            return (int) $value * 1000;
        }

        // An HTTP-date: IMF-fixdate, or one of the obsolete RFC 850 and asctime formats
        $value = preg_replace('/\s+/', ' ', $value) ?? $value;

        foreach (['D, d M Y H:i:s \G\M\T', 'l, d-M-y H:i:s \G\M\T', 'D M j H:i:s Y'] as $format) {
            $date = DateTimeImmutable::createFromFormat("!$format", $value, new DateTimeZone('UTC'));

            if ($date !== false) {
                return max(0, $date->getTimestamp() - ($now ?? time())) * 1000;
            }
        }

        return null;
    }
}
