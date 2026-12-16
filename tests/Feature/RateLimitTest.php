<?php

/** @noinspection PhpUnhandledExceptionInspection */

use Dru1x\ExpoPush\Config\RetryConfig;
use Dru1x\ExpoPush\ExpoPushConnector;
use Dru1x\ExpoPush\PushMessage\PushMessage;
use Dru1x\ExpoPush\PushMessage\PushMessageList;
use Dru1x\ExpoPush\PushToken\PushToken;
use Dru1x\ExpoPush\Request\SendNotificationsRequest;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Saloon\Config;
use Saloon\Exceptions\Request\RequestException;
use Saloon\Http\Faking\MockClient;
use Saloon\Http\Faking\MockResponse;
use Saloon\Http\PendingRequest;
use Saloon\Http\Response;
use Saloon\RateLimitPlugin\Contracts\RateLimitStore;
use Saloon\RateLimitPlugin\Limit;
use Saloon\RateLimitPlugin\Stores\MemoryStore;

class RateLimitTest extends TestCase
{
    protected MemoryStore $store;

    protected function setUp(): void
    {
        parent::setUp();

        MockClient::destroyGlobal();

        Config::preventStrayRequests();

        MemoryStore::clear();

        $this->store = new MemoryStore();
    }

    protected function tearDown(): void
    {
        MemoryStore::clear();

        parent::tearDown();
    }

    #[Test]
    public function failed_responses_count_towards_the_request_limit(): void
    {
        $connector = $this->makeConnector([
            MockResponse::make(status: 500),
            MockResponse::make(status: 400),
        ]);

        $this->sendAndIgnoreFailure($connector);
        $this->sendAndIgnoreFailure($connector);

        $this->assertSame(2, $this->findLimit($connector, 'push-limit')->getHits());
    }

    #[Test]
    public function a_429_marks_the_too_many_attempts_limit_as_exceeded_until_retry_after(): void
    {
        $connector = $this->makeConnector([
            MockResponse::make(status: 429, headers: ['Retry-After' => '30']),
        ]);

        $this->sendAndIgnoreFailure($connector);

        $limit = $this->findLimit($connector, 'too_many_attempts_limit');

        $this->assertTrue($connector->hasReachedRateLimit());
        $this->assertTrue($limit->hasReachedLimit());
        $this->assertEqualsWithDelta(30, $limit->getRemainingSeconds(), 1);
    }

    #[Test]
    public function a_429_without_retry_after_holds_back_requests_for_the_default_backoff(): void
    {
        $connector = $this->makeConnector([
            MockResponse::make(status: 429),
        ]);

        $this->sendAndIgnoreFailure($connector);

        $limit = $this->findLimit($connector, 'too_many_attempts_limit');

        $this->assertTrue($limit->hasReachedLimit());
        $this->assertEqualsWithDelta(ExpoPushConnector::TOO_MANY_REQUESTS_BACKOFF_SECONDS, $limit->getRemainingSeconds(), 1);
    }

    #[Test]
    public function a_429_delays_later_requests_in_the_same_pool(): void
    {
        $connector = $this->makeConnector([
            MockResponse::make(status: 429, headers: ['Retry-After' => '30']),
            $this->makeOkResponse(),
        ]);

        $responses = [];
        $failures  = [];

        $connector
            ->pool(
                requests: [$this->makeRequest(), $this->makeRequest()],
                concurrency: 1,
                responseHandler: function (Response $response) use (&$responses): void {
                    $responses[] = $response;
                },
                exceptionHandler: function (Throwable $exception) use (&$failures): void {
                    $failures[] = $exception;
                },
            )
            ->send()
            ->wait();

        // The first request isn't held back, but the second waits out the Retry-After period
        $this->assertCount(1, $connector->recordedDelays);
        $this->assertEqualsWithDelta(30_000, $connector->recordedDelays[0], 1_000);

        // The second request is delayed rather than failed
        $this->assertCount(1, $failures);
        $this->assertSame(429, $failures[0]->getResponse()->status());
        $this->assertCount(1, $responses);
        $this->assertSame(200, $responses[0]->status());
    }

    #[Test]
    public function a_429_delays_later_requests_sharing_the_rate_limit_store(): void
    {
        $firstConnector = $this->makeConnector([
            MockResponse::make(status: 429, headers: ['Retry-After' => '30']),
        ]);

        $this->sendAndIgnoreFailure($firstConnector);

        $secondConnector = $this->makeConnector([
            $this->makeOkResponse(),
        ]);

        $response = $secondConnector->sendAsync($this->makeRequest())->wait();

        $this->assertSame(200, $response->status());
        $this->assertCount(1, $secondConnector->recordedDelays);
        $this->assertEqualsWithDelta(30_000, $secondConnector->recordedDelays[0], 1_000);
    }

    #[Test]
    public function failed_responses_are_not_recorded_when_rate_limiting_is_disabled(): void
    {
        $connector = $this->makeConnector([
            MockResponse::make(status: 429, headers: ['Retry-After' => '30']),
        ]);

        $connector->useRateLimitPlugin(false);

        $this->sendAndIgnoreFailure($connector);

        $this->assertFalse($connector->hasReachedRateLimit());
        $this->assertSame(0, $this->findLimit($connector, 'push-limit')->getHits());
    }

    // Helpers ----

    /**
     * @param array<int, MockResponse> $responses
     */
    protected function makeConnector(array $responses): DelayRecordingConnector
    {
        $connector = new DelayRecordingConnector(
            rateLimitStore: $this->store,
            retryConfig: new RetryConfig(tries: 1),
        );

        $connector->withMockClient(new MockClient($responses));

        return $connector;
    }

    protected function makeRequest(): SendNotificationsRequest
    {
        return new SendNotificationsRequest(new PushMessageList([
            new PushMessage(to: new PushToken('ExponentPushToken[xxxxxxxxxxxxxxxxxxxxxx]'), title: 'Test Notification'),
        ]));
    }

    protected function makeOkResponse(): MockResponse
    {
        return MockResponse::make(
            body: ['data' => [['status' => 'ok', 'id' => 'XXXXXXXX-XXXX-XXXX-XXXX-XXXXXXXXXXXX']]],
            headers: ['Content-Type' => 'application/json'],
        );
    }

    protected function sendAndIgnoreFailure(ExpoPushConnector $connector): void
    {
        try {
            $connector->sendAsync($this->makeRequest())->wait();
        } catch (RequestException) {
            // The failure itself isn't under test here
        }
    }

    protected function findLimit(ExpoPushConnector $connector, string $name): Limit
    {
        foreach ($connector->getLimits() as $limit) {
            if (str_ends_with($limit->getName(), $name)) {
                return $limit->update($connector->rateLimitStore());
            }
        }

        $this->fail("Limit \"$name\" not found.");
    }
}

// Helper Classes ----

/**
 * Records the delay the rate limiter applies to each held-back request, then clears it so tests don't sleep
 */
class DelayRecordingConnector extends ExpoPushConnector
{
    /** @var array<int, int> */
    public array $recordedDelays = [];

    public function __construct(?RateLimitStore $rateLimitStore, RetryConfig $retryConfig)
    {
        parent::__construct(rateLimitStore: $rateLimitStore, retryConfig: $retryConfig);
    }

    protected function handleExceededLimit(Limit $limit, PendingRequest $pendingRequest): void
    {
        parent::handleExceededLimit($limit, $pendingRequest);

        $this->recordedDelays[] = $pendingRequest->delay()->get();

        $pendingRequest->delay()->set(0);
    }
}
