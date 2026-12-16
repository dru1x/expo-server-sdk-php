<?php

namespace Dru1x\ExpoPush;

use Dru1x\ExpoPush\Config\RetryConfig;
use Dru1x\ExpoPush\Exception\InvalidPushMessageException;
use Dru1x\ExpoPush\PushError\PushErrorList;
use Dru1x\ExpoPush\PushMessage\PushMessage;
use Dru1x\ExpoPush\PushMessage\PushMessageList;
use Dru1x\ExpoPush\PushReceipt\PushReceiptMap;
use Dru1x\ExpoPush\PushReceipt\PushReceiptIdList;
use Dru1x\ExpoPush\PushTicket\PushTicketMap;
use Dru1x\ExpoPush\Request\GetReceiptsRequest;
use Dru1x\ExpoPush\Request\RequestExceptionHandler;
use Dru1x\ExpoPush\Request\SendNotificationsRequest;
use Dru1x\ExpoPush\Result\GetReceiptsResult;
use Dru1x\ExpoPush\Result\SendNotificationsResult;
use Generator;
use InvalidArgumentException;
use OverflowException;
use Saloon\Exceptions\InvalidPoolItemException;
use Saloon\Http\Faking\MockClient;
use Saloon\Http\Pool;
use Saloon\Http\Response;
use Saloon\RateLimitPlugin\Contracts\RateLimitStore;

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
     * This supports request concurrency, with up to 6 requests being sent at once.
     *
     * Every message is validated before any request is sent, so an invalid message means nothing is sent at all.
     *
     * @param PushMessageList|array<PushMessage> $pushMessages
     *
     * @return SendNotificationsResult
     * @throws InvalidPushMessageException If any message can't be sent; no notifications are sent
     * @throws InvalidPoolItemException
     */
    public function sendNotifications(PushMessageList|array $pushMessages): SendNotificationsResult
    {
        // Ensure push messages are in a collection
        if (is_array($pushMessages)) {
            $pushMessages = new PushMessageList($pushMessages);
        }

        // Validate every message before sending anything, so a bad message can't strand earlier chunks
        $this->validatePushMessages($pushMessages);

        // Prepare ticket and error collections
        $tickets = new PushTicketMap();
        $errors  = new PushErrorList();

        // Prepare a new request pool
        $batchSize = SendNotificationsRequest::MAX_NOTIFICATION_COUNT;
        $pool      = $this->makeRequestPool($batchSize, $pushMessages->notificationCount(), $errors);

        // Split the message collection into a set of requests and add them to the pool
        $pool->setRequests(function () use ($batchSize, $pushMessages): Generator {
            $chunks = $pushMessages->chunkByNotifications($batchSize);

            foreach ($chunks as $pushMessages) {
                yield new SendNotificationsRequest($pushMessages);
            }
        });

        // When a response is received...
        $pool->withResponseHandler(function (Response $response, int $requestIndex) use ($batchSize, $tickets): void {
            $batch  = $response->dtoOrFail();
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
        $batchSize = GetReceiptsRequest::MAX_RECEIPT_COUNT;
        $pool      = $this->makeRequestPool($batchSize, $receiptIds->count(), $errors);

        // Split the receipt ID collection into a set of requests and add them to the pool
        $pool->setRequests(function () use ($batchSize, $receiptIds): Generator {
            $chunks = $receiptIds->chunk($batchSize);

            foreach ($chunks as $chunk) {
                yield new GetReceiptsRequest($chunk);
            }
        });

        // When a response is received...
        $pool->withResponseHandler(function (Response $response) use ($receipts): void {
            $receipts->putAll($response->dtoOrFail());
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
     * Validate every push message in a batch before any of them are sent
     *
     * @throws InvalidPushMessageException If any message can't be sent
     */
    protected function validatePushMessages(PushMessageList $pushMessages): void
    {
        foreach ($pushMessages as $index => $pushMessage) {
            try {
                SendNotificationsRequest::validatePushMessage($pushMessage);
            } catch (InvalidArgumentException|OverflowException $exception) {
                throw new InvalidPushMessageException($index, $exception);
            }
        }
    }

    /**
     * Make a request pool with a concurrency limit and error handler
     *
     * @param int           $batchSize The max number of elements to be sent per request
     * @param int           $totalCount The total number of elements being sent across all requests
     * @param PushErrorList $errors A list in which to store any push errors
     *
     * @return Pool
     */
    protected function makeRequestPool(int $batchSize, int $totalCount, PushErrorList $errors): Pool
    {
        // Make a new pool with a concurrency limit and exception handler
        return $this->connector->pool(
            concurrency: $this->connector::MAX_CONCURRENT_REQUESTS,
            exceptionHandler: new RequestExceptionHandler($batchSize, $totalCount, $errors),
        );
    }
}
