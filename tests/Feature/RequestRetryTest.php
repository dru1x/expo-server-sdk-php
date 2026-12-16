<?php

/** @noinspection PhpUnhandledExceptionInspection */

use Dru1x\ExpoPush\Config\RetryConfig;
use Dru1x\ExpoPush\ExpoPush;
use Dru1x\ExpoPush\ExpoPushConnector;
use Dru1x\ExpoPush\PushError\PushErrorCode;
use Dru1x\ExpoPush\PushMessage\PushMessage;
use Dru1x\ExpoPush\PushMessage\PushMessageList;
use Dru1x\ExpoPush\PushToken\PushToken;
use Dru1x\ExpoPush\Request\SendNotificationsRequest;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response as GuzzleResponse;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Saloon\Config;
use Saloon\Contracts\Sender;
use Saloon\Exceptions\Request\FatalRequestException;
use Saloon\Exceptions\Request\RequestException;
use Saloon\Http\Faking\MockClient;
use Saloon\Http\Faking\MockResponse;
use Saloon\Http\PendingRequest;
use Saloon\Http\Request;
use Saloon\Http\Senders\GuzzleSender;

class RequestRetryTest extends TestCase
{
    protected MockClient $mockClient;

    protected function setUp(): void
    {
        parent::setUp();

        MockClient::destroyGlobal();

        $this->mockClient = new MockClient();

        Config::preventStrayRequests();
    }

    #[Test]
    public function transient_server_failures_are_retried_and_eventually_succeed(): void
    {
        $retryConfig = new RetryConfig(tries: 2, retryInterval: 1);

        $service = new ExpoPush(retryConfig: $retryConfig);
        $service->withMockClient($this->mockClient);

        $this->mockClient->addResponses([
            MockResponse::make(status: 500),
            MockResponse::make(
                body: ['data' => [['status' => 'ok', 'id' => 'XXXXXXXX-XXXX-XXXX-XXXX-XXXXXXXXXXXX']]],
                headers: ['Content-Type' => 'application/json'],
            ),
        ]);

        $result = $service->sendNotification($this->makeMessage());

        $this->mockClient->assertSentCount(2, SendNotificationsRequest::class);

        $this->assertFalse($result->hasErrors());
        $this->assertCount(1, $result->tickets);
    }

    #[Test]
    public function fatal_connection_errors_are_retried_and_eventually_succeed(): void
    {
        $retryConfig = new RetryConfig(tries: 2, retryInterval: 1);

        $service = new ExpoPush(retryConfig: $retryConfig);
        $service->withMockClient($this->mockClient);

        $this->mockClient->addResponses([
            MockResponse::make()->throw(
                fn(PendingRequest $pendingRequest) => new FatalRequestException(new RuntimeException('Connection refused'), $pendingRequest),
            ),
            MockResponse::make(
                body: ['data' => [['status' => 'ok', 'id' => 'XXXXXXXX-XXXX-XXXX-XXXX-XXXXXXXXXXXX']]],
                headers: ['Content-Type' => 'application/json'],
            ),
        ]);

        $result = $service->sendNotification($this->makeMessage());

        $this->mockClient->assertSentCount(2, SendNotificationsRequest::class);

        $this->assertFalse($result->hasErrors());
        $this->assertCount(1, $result->tickets);
    }

    #[Test]
    public function exhausting_all_retries_still_results_in_a_push_error(): void
    {
        $retryConfig = new RetryConfig(tries: 2, retryInterval: 1);

        $service = new ExpoPush(retryConfig: $retryConfig);
        $service->withMockClient($this->mockClient);

        $this->mockClient->addResponses([
            MockResponse::make(status: 500),
            MockResponse::make(status: 500),
        ]);

        $result = $service->sendNotification($this->makeMessage());

        $this->mockClient->assertSentCount(2, SendNotificationsRequest::class);

        $this->assertTrue($result->hasErrors());
        $this->assertCount(1, $result->errors);
        $this->assertEquals(PushErrorCode::Failed, $result->errors->get(0)->code);
    }

    #[Test]
    public function client_errors_are_not_retried(): void
    {
        $retryConfig = new RetryConfig(tries: 3, retryInterval: 1);

        $service = new ExpoPush(retryConfig: $retryConfig);
        $service->withMockClient($this->mockClient);

        $this->mockClient->addResponse(
            MockResponse::make(
                body: ['errors' => [['code' => 'PUSH_TOO_MANY_EXPERIENCE_IDS', 'message' => 'Too many experience IDs']]],
                status: 400,
                headers: ['Content-Type' => 'application/json'],
            ),
        );

        $result = $service->sendNotification($this->makeMessage());

        $this->mockClient->assertSentCount(1, SendNotificationsRequest::class);

        $this->assertTrue($result->hasErrors());
        $this->assertEquals(PushErrorCode::PushTooManyExperienceIds, $result->errors->get(0)->code);
    }

    #[Test]
    public function rate_limited_responses_are_retried_and_eventually_succeed(): void
    {
        $service = new ExpoPush(retryConfig: new RetryConfig(tries: 2, retryInterval: 1));
        $service->withMockClient($this->mockClient);

        $this->mockClient->addResponses([
            MockResponse::make(
                body: ['errors' => [['code' => 'TOO_MANY_REQUESTS', 'message' => 'Slow down']]],
                status: 429,
                headers: ['Content-Type' => 'application/json'],
            ),
            MockResponse::make(
                body: ['data' => [['status' => 'ok', 'id' => 'XXXXXXXX-XXXX-XXXX-XXXX-XXXXXXXXXXXX']]],
                headers: ['Content-Type' => 'application/json'],
            ),
        ]);

        $result = $service->sendNotification($this->makeMessage());

        $this->mockClient->assertSentCount(2, SendNotificationsRequest::class);

        $this->assertFalse($result->hasErrors());
        $this->assertCount(1, $result->tickets);
    }

    #[Test]
    public function rate_limited_responses_are_recorded_as_push_errors_once_retries_are_exhausted(): void
    {
        $service = new ExpoPush(retryConfig: new RetryConfig(tries: 2, retryInterval: 1));
        $service->withMockClient($this->mockClient);

        $this->mockClient->addResponses([
            MockResponse::make(status: 429),
            MockResponse::make(
                body: ['errors' => [['code' => 'TOO_MANY_REQUESTS', 'message' => 'Slow down']]],
                status: 429,
                headers: ['Content-Type' => 'application/json'],
            ),
        ]);

        $result = $service->sendNotification($this->makeMessage());

        $this->mockClient->assertSentCount(2, SendNotificationsRequest::class);

        $this->assertCount(1, $result->errors);
        $this->assertEquals(PushErrorCode::TooManyRequests, $result->errors->get(0)->code);
    }

    #[Test]
    public function a_retry_after_longer_than_the_maximum_is_not_waited_for(): void
    {
        $service = new ExpoPush(retryConfig: new RetryConfig(tries: 3, retryInterval: 1));
        $service->withMockClient($this->mockClient);

        $this->mockClient->addResponse(
            MockResponse::make(status: 429, headers: ['Retry-After' => '3600']),
        );

        $result = $service->sendNotification($this->makeMessage());

        $this->mockClient->assertSentCount(1, SendNotificationsRequest::class);

        $this->assertTrue($result->hasErrors());
    }

    #[Test]
    public function retry_after_is_used_as_the_minimum_retry_delay(): void
    {
        // This test sends through a mocked Guzzle handler rather than a Saloon MockClient, so
        // undo the stray-request prevention enabled in setUp() for the duration of this test
        Config::allowStrayRequests();

        $recordingSender = new RecordingSender([
            new GuzzleResponse(status: 429, headers: ['Retry-After' => '1']),
            new GuzzleResponse(status: 503),
            new GuzzleResponse(
                status: 200,
                headers: ['Content-Type' => 'application/json'],
                body: json_encode(['data' => [['status' => 'ok', 'id' => 'XXXXXXXX-XXXX-XXXX-XXXX-XXXXXXXXXXXX']]]),
            ),
        ]);

        $connector = $this->makeRecordingConnector($recordingSender, new RetryConfig(tries: 3, retryInterval: 2, useJitter: false));

        $connector->sendAsync(new SendNotificationsRequest(new PushMessageList([$this->makeMessage()])))->wait();

        // The 429 asked for 1 second, which beats the 2ms backoff; the 503 had no Retry-After, so the backoff applies
        $this->assertSame([null, 1000, 4], $recordingSender->recordedDelays);
    }

    #[Test]
    public function jitter_randomises_retry_delays_within_the_backoff_delay(): void
    {
        Config::allowStrayRequests();

        $recordingSender = new RecordingSender([
            new GuzzleResponse(status: 500),
            new GuzzleResponse(status: 500),
            new GuzzleResponse(status: 500),
        ]);

        $connector = $this->makeRecordingConnector($recordingSender, new RetryConfig(tries: 3, retryInterval: 2));

        try {
            $connector->sendAsync(new SendNotificationsRequest(new PushMessageList([$this->makeMessage()])))->wait();
        } catch (RequestException) {
            // Expected - every attempt failed
        }

        [$first, $second, $third] = $recordingSender->recordedDelays;

        $this->assertNull($first);
        $this->assertThat($second, $this->logicalOr($this->isNull(), $this->logicalAnd($this->greaterThanOrEqual(0), $this->lessThanOrEqual(2))));
        $this->assertThat($third, $this->logicalOr($this->isNull(), $this->logicalAnd($this->greaterThanOrEqual(0), $this->lessThanOrEqual(4))));
    }

    #[Test]
    public function server_failures_are_retried_up_to_three_times_by_default(): void
    {
        $service = new ExpoPush();
        $service->withMockClient($this->mockClient);

        $this->mockClient->addResponses([
            MockResponse::make(status: 500),
            MockResponse::make(status: 500),
            MockResponse::make(status: 500),
        ]);

        $result = $service->sendNotification($this->makeMessage());

        $this->mockClient->assertSentCount(3, SendNotificationsRequest::class);

        $this->assertTrue($result->hasErrors());
        $this->assertCount(1, $result->errors);
        $this->assertEquals(PushErrorCode::Failed, $result->errors->get(0)->code);
    }

    #[Test]
    public function handle_retry_hook_can_prevent_further_retries(): void
    {
        $retryConfig = new RetryConfig(tries: 3, retryInterval: 1);

        $this->mockClient->addResponses([
            MockResponse::make(status: 500),
            MockResponse::make(status: 500),
        ]);

        $connector = new class (retryConfig: $retryConfig) extends ExpoPushConnector {
            public int $handleRetryCalls = 0;

            public function handleRetry(FatalRequestException|RequestException $exception, Request $request): bool
            {
                $this->handleRetryCalls++;

                return false;
            }
        };

        $connector->withMockClient($this->mockClient);

        try {
            $connector->sendAsync(new SendNotificationsRequest(new PushMessageList([$this->makeMessage()])), $this->mockClient)->wait();
            $this->fail('Expected a RequestException to be thrown.');
        } catch (RequestException) {
            // Expected - handleRetry() vetoed the retry
        }

        $this->mockClient->assertSentCount(1, SendNotificationsRequest::class);
        $this->assertSame(1, $connector->handleRetryCalls);
    }

    #[Test]
    public function retries_carry_the_computed_delay_as_a_guzzle_request_option(): void
    {
        // This test sends through a mocked Guzzle handler rather than a Saloon MockClient, so
        // undo the stray-request prevention enabled in setUp() for the duration of this test
        Config::allowStrayRequests();

        $recordingSender = new RecordingSender([
            new GuzzleResponse(status: 500),
            new GuzzleResponse(status: 500),
            new GuzzleResponse(
                status: 200,
                headers: ['Content-Type' => 'application/json'],
                body: json_encode(['data' => [['status' => 'ok', 'id' => 'XXXXXXXX-XXXX-XXXX-XXXX-XXXXXXXXXXXX']]]),
            ),
        ]);

        $retryConfig = new RetryConfig(tries: 3, retryInterval: 2, useExponentialBackoff: true, useJitter: false);

        $connector = new class ($recordingSender, retryConfig: $retryConfig) extends ExpoPushConnector {
            public function __construct(protected Sender $testSender, RetryConfig $retryConfig)
            {
                parent::__construct(retryConfig: $retryConfig);
            }

            public function sender(): Sender
            {
                return $this->testSender;
            }
        };

        $request = new SendNotificationsRequest(new PushMessageList([$this->makeMessage()]));

        $connector->sendAsync($request)->wait();

        // Attempt 1 is sent with no delay; attempts 2 and 3 carry the exponentially-increasing backoff
        $this->assertSame([null, 2, 4], $recordingSender->recordedDelays);
    }

    // Helpers ----

    protected function makeRecordingConnector(Sender $sender, RetryConfig $retryConfig): ExpoPushConnector
    {
        return new class ($sender, retryConfig: $retryConfig) extends ExpoPushConnector {
            public function __construct(protected Sender $testSender, RetryConfig $retryConfig)
            {
                parent::__construct(retryConfig: $retryConfig);
            }

            public function sender(): Sender
            {
                return $this->testSender;
            }
        };
    }

    protected function makeMessage(): PushMessage
    {
        return new PushMessage(to: new PushToken('ExponentPushToken[xxxxxxxxxxxxxxxxxxxxxx]'), title: 'Test Notification');
    }
}

// Helper Classes ----

class RecordingSender extends GuzzleSender
{
    public array $recordedDelays = [];

    /**
     * @param array<int, GuzzleResponse> $mockResponses
     */
    public function __construct(protected array $mockResponses)
    {
        parent::__construct();
    }

    protected function defaultHandlerStack(): HandlerStack
    {
        return HandlerStack::create(new MockHandler($this->mockResponses));
    }

    public function sendAsync(PendingRequest $pendingRequest): PromiseInterface
    {
        $this->recordedDelays[] = $pendingRequest->config()->get('delay');

        return parent::sendAsync($pendingRequest);
    }
}
