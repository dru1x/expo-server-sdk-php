<?php

namespace Dru1x\ExpoPush;

use Composer\InstalledVersions;
use Dru1x\ExpoPush\Config\RetryConfig;
use Dru1x\ExpoPush\Support\RetriesRequests;
use GuzzleHttp\Promise\PromiseInterface;
use JsonException;
use Saloon\Exceptions\Request\FatalRequestException;
use Saloon\Exceptions\Request\RequestException;
use Saloon\Http\Auth\TokenAuthenticator;
use Saloon\Http\Connector;
use Saloon\Http\Faking\MockClient;
use Saloon\Http\Request;
use Saloon\Http\Response;
use Saloon\RateLimitPlugin\Contracts\RateLimitStore;
use Saloon\RateLimitPlugin\Exceptions\LimitException;
use Saloon\RateLimitPlugin\Limit;
use Saloon\RateLimitPlugin\Stores\MemoryStore;
use Saloon\RateLimitPlugin\Traits\HasRateLimits;
use Throwable;

class ExpoPushConnector extends Connector
{
    use HasRateLimits;
    use RetriesRequests;

    public const MAX_CONCURRENT_REQUESTS = 6;

    /**
     * How long to hold back further requests after a 429 response that has no `Retry-After` header
     */
    public const TOO_MANY_REQUESTS_BACKOFF_SECONDS = 5;

    private static ?string $sdkVersion = null;

    public function __construct(
        protected ?string $authToken = null,
        ?RateLimitStore   $rateLimitStore = null,
        RetryConfig       $retryConfig = new RetryConfig(),
    ) {
        $this->rateLimitStore = $rateLimitStore;

        $this->tries = $retryConfig->tries;
        $this->retryInterval = $retryConfig->retryInterval;
        $this->useExponentialBackoff = $retryConfig->useExponentialBackoff;
        $this->throwOnMaxTries = $retryConfig->throwOnMaxTries;
    }

    public function resolveBaseUrl(): string
    {
        return 'https://exp.host/--/api/v2/push';
    }

    // Sending ----

    /**
     * Send a request asynchronously, retrying in the event of transient failures.
     *
     * @param callable(Throwable, Request): (bool)|null $handleRetry
     * @throws FatalRequestException|RequestException
     */
    public function sendAsync(Request $request, ?MockClient $mockClient = null, ?callable $handleRetry = null): PromiseInterface
    {
        return $this->sendAsyncWithRetries($request, $mockClient, $handleRetry);
    }

    // Rate Limits ----

    protected function resolveLimits(): array
    {
        return [
            Limit::allow(6)
                ->everySeconds(1)
                ->sleep()
                ->setPrefix('expo')
                ->name('push-limit'),
        ];
    }

    protected function resolveRateLimitStore(): RateLimitStore
    {
        return $this->rateLimitStore ?? new MemoryStore();
    }

    /**
     * Delay further requests after a 429 response, instead of throwing a RateLimitReachedException
     *
     * The delay lasts for the response's `Retry-After` period, or {@see self::TOO_MANY_REQUESTS_BACKOFF_SECONDS}.
     */
    protected function getTooManyAttemptsLimiter(): Limit
    {
        return Limit::custom($this->handleTooManyAttempts(...))
            ->everySeconds(self::TOO_MANY_REQUESTS_BACKOFF_SECONDS, 'custom')
            ->sleep();
    }

    /**
     * Record a failed response against the rate limits
     *
     * This mirrors the rate limit plugin's response middleware, which never runs for failed asynchronous
     * responses. Failed responses count as a hit, and a 429 marks the "too many attempts" limit as exceeded.
     * Unlike the middleware, this never re-sends the request: retries are left to {@see RetriesRequests}.
     *
     * @throws JsonException|LimitException
     */
    protected function handleFailedResponse(Response $response): void
    {
        if (!$this->rateLimitingEnabled) {
            return;
        }

        $store = $this->rateLimitStore();

        foreach ($this->getLimits() as $limit) {
            $limit->update($store);

            $limit->usesResponse()
                ? $limit->handleResponse($response)
                : $limit->hit();

            $limit->save($store);
        }
    }

    // Helpers ----

    /**
     * Get the installed version of this SDK
     *
     * @return string
     */
    public function sdkVersion(): string
    {
        if (self::$sdkVersion === null) {
            self::$sdkVersion = self::resolveSdkVersion(dirname(__DIR__) . '/composer.json');
        }

        return self::$sdkVersion;
    }

    /**
     * Resolve the installed version from composer.json, falling back to 'unknown' if it can't be determined
     */
    private static function resolveSdkVersion(string $composerJsonPath): string
    {
        if (!is_readable($composerJsonPath)) {
            return 'unknown';
        }

        try {
            $composer = json_decode(file_get_contents($composerJsonPath), flags: JSON_THROW_ON_ERROR);

            return InstalledVersions::getPrettyVersion($composer->name) ?? 'unknown';
        } catch (Throwable) {
            return 'unknown';
        }
    }

    // Internals ----

    /** @inheritDoc */
    protected function defaultHeaders(): array
    {
        return [
            'Accept-Encoding' => 'gzip, deflate',
            'User-Agent' => "expo-server-sdk-php/{$this->sdkVersion()} (dru1x)",
        ];
    }

    /** @inheritDoc */
    protected function defaultAuth(): ?TokenAuthenticator
    {
        return $this->authToken ? new TokenAuthenticator($this->authToken) : null;
    }
}
