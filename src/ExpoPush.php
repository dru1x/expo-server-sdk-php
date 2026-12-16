<?php

namespace Dru1x\ExpoPush;

use Dru1x\ExpoPush\Config\RetryConfig;
use Dru1x\ExpoPush\PushError\PushErrorList;
use Dru1x\ExpoPush\PushMessage\PushMessage;
use Dru1x\ExpoPush\PushMessage\PushMessageList;
use Dru1x\ExpoPush\PushReceipt\PushReceiptMap;
use Dru1x\ExpoPush\PushReceipt\PushReceiptIdList;
use Dru1x\ExpoPush\PushTicket\PushTicketList;
use Dru1x\ExpoPush\PushTicket\PushTicketMap;
use Dru1x\ExpoPush\Request\GetReceiptsRequest;
use Dru1x\ExpoPush\Request\RequestExceptionHandler;
use Dru1x\ExpoPush\Request\SendNotificationsRequest;
use Dru1x\ExpoPush\Result\GetReceiptsResult;
use Dru1x\ExpoPush\Result\SendNotificationsResult;
use Generator;
use Saloon\Exceptions\InvalidPoolItemException;
use Saloon\Http\Faking\MockClient;
use Saloon\Http\Pool;
use Saloon\Http\Response;
use Saloon\RateLimitPlugin\Contracts\RateLimitStore;
use Throwable;
use UnexpectedValueException;

class ExpoPush
{
    protected ExpoPushConnector $connector;

    public function __construct(
        ?string $authToken = null,
        ?RateLimitStore $rateLimitStore = null,
        ?RetryConfig $retryConfig = new RetryConfig(),
    ) {
        $this->connector = new ExpoPushConnector($authToken, $rateLimitStore, $retryConfig);
    }

    // Interface ----

    /**
     * Send a set of push notifications
     *
     * This supports request concurrency, with up to 6 requests being sent at once
     *
     * @param PushMessageList|array<PushMessage> $pushMessages
     *
     * @return SendNotificationsResult
     * @throws InvalidPoolItemException
     */
    public function sendNotifications(PushMessageList|array $pushMessages): SendNotificationsResult
    {
        // Ensure push messages are in a collection
        if (is_array($pushMessages)) {
            $pushMessages = new PushMessageList($pushMessages);
        }

        // Prepare ticket and error collections
        $tickets = new PushTicketMap();
        $errors  = new PushErrorList();

        // Prepare a new request pool
        $batchSize        = SendNotificationsRequest::MAX_NOTIFICATION_COUNT;
        $exceptionHandler = new RequestExceptionHandler($batchSize, $pushMessages->notificationCount(), $errors);
        $pool             = $this->makeRequestPool($exceptionHandler);

        // Split the message collection into a set of requests and add them to the pool
        $pool->setRequests(function () use ($batchSize, $pushMessages): Generator {
            $chunks = $pushMessages->chunkByNotifications($batchSize);

            foreach ($chunks as $pushMessages) {
                yield new SendNotificationsRequest($pushMessages);
            }
        });

        // When a response is received...
        $pool->withResponseHandler(function (Response $response, int $requestIndex) use ($batchSize, $tickets, $exceptionHandler): void {
            /** @var PushTicketList|null $batch */
            $batch = $this->parseResponse($response, $requestIndex, $exceptionHandler);

            if ($batch === null) {
                return;
            }

            $offset = $requestIndex * $batchSize;

            foreach ($batch as $index => $ticket) {
                $tickets->put($offset + $index, $ticket);
            }
        });

        // Send all the requests
        $pool->send()->wait();

        // Merge all the chunks of push tickets into a single ordered collection and return
        return new SendNotificationsResult($tickets, $errors);
    }

    /**
     * Send a single push notification
     *
     * @param PushMessage $pushMessage
     *
     * @return SendNotificationsResult
     * @throws InvalidPoolItemException
     */
    public function sendNotification(PushMessage $pushMessage): SendNotificationsResult
    {
        return $this->sendNotifications([$pushMessage]);
    }

    /**
     * Get available push receipts with the given IDs
     *
     * This supports request concurrency, with up to 6 requests being sent at once
     *
     * @param PushReceiptIdList|array<string> $receiptIds
     *
     * @return GetReceiptsResult
     * @throws InvalidPoolItemException
     */
    public function getReceipts(PushReceiptIdList|array $receiptIds): GetReceiptsResult
    {
        // Ensure receipt IDs are in a collection
        if (is_array($receiptIds)) {
            $receiptIds = new PushReceiptIdList($receiptIds);
        }

        // Prepare receipt and error collections
        $receipts = new PushReceiptMap();
        $errors   = new PushErrorList();

        // Prepare a new request pool
        $batchSize        = GetReceiptsRequest::MAX_RECEIPT_COUNT;
        $exceptionHandler = new RequestExceptionHandler($batchSize, $receiptIds->count(), $errors);
        $pool             = $this->makeRequestPool($exceptionHandler);

        // Split the receipt ID collection into a set of requests and add them to the pool
        $pool->setRequests(function () use ($batchSize, $receiptIds): Generator {
            $chunks = $receiptIds->chunk($batchSize);

            foreach ($chunks as $chunk) {
                yield new GetReceiptsRequest($chunk);
            }
        });

        // When a response is received...
        $pool->withResponseHandler(function (Response $response, int $requestIndex) use ($receipts, $exceptionHandler): void {
            /** @var PushReceiptMap|null $batch */
            $batch = $this->parseResponse($response, $requestIndex, $exceptionHandler);

            if ($batch !== null) {
                $receipts->putAll($batch);
            }
        });

        // Send all the requests
        $pool->send()->wait();

        // Merge all the chunks of push receipts into a single map and return
        return new GetReceiptsResult($receipts, $errors);
    }

    /**
     * Get the installed version of this SDK
     *
     * @return string
     */
    public function sdkVersion(): string
    {
        return $this->connector->sdkVersion();
    }

    // Internals ----

    /**
     * Use a mock client instead of a real one.
     *
     * This should only be used for testing.
     *
     * @internal
     * @return $this
     */
    public function withMockClient(MockClient $mockClient): self
    {
        $this->connector = $this->connector->withMockClient($mockClient);

        return $this;
    }

    /**
     * Parse a successful response into a DTO, recording any problems with it as push errors
     *
     * Nothing thrown while parsing escapes: a malformed response becomes a `PushError` covering the whole request, so
     * the results of every other request in the pool are kept.
     *
     * @param Response                $response
     * @param int                     $requestIndex The index of the request in the pool
     * @param RequestExceptionHandler $exceptionHandler Records push errors for the request
     *
     * @return mixed The DTO, or null if the response didn't contain any usable data
     */
    protected function parseResponse(Response $response, int $requestIndex, RequestExceptionHandler $exceptionHandler): mixed
    {
        try {
            $body = $response->json();

            if (!is_array($body)) {
                throw new UnexpectedValueException('Response body was not a JSON object');
            }

            // Expo can include request-level errors in a successful response
            $responseErrors = $body['errors'] ?? null;
            $hasErrors      = is_array($responseErrors) && $responseErrors !== [];

            if ($hasErrors) {
                $exceptionHandler->recordResponseErrors($requestIndex, $responseErrors);
            }

            if (!array_key_exists('data', $body)) {
                // A response with neither data nor errors would otherwise look like nothing happened
                if (!$hasErrors) {
                    $exceptionHandler->recordFailure($requestIndex, 'Response did not contain any data');
                }

                return null;
            }

            return $response->dtoOrFail();
        } catch (Throwable $exception) {
            $exceptionHandler->recordFailure($requestIndex, "Response could not be parsed: {$exception->getMessage()}");

            return null;
        }
    }

    /**
     * Make a request pool with a concurrency limit and error handler
     *
     * @param RequestExceptionHandler $exceptionHandler Records push errors for failed requests
     *
     * @return Pool
     */
    protected function makeRequestPool(RequestExceptionHandler $exceptionHandler): Pool
    {
        // Make a new pool with a concurrency limit and exception handler
        return $this->connector->pool(
            concurrency: $this->connector::MAX_CONCURRENT_REQUESTS,
            exceptionHandler: $exceptionHandler,
        );
    }
}
