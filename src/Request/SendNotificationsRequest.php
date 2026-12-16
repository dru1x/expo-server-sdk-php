<?php

namespace Dru1x\ExpoPush\Request;

use Dru1x\ExpoPush\PushMessage\PushMessage;
use Dru1x\ExpoPush\PushMessage\PushMessageList;
use Dru1x\ExpoPush\PushTicket\FailedPushTicket;
use Dru1x\ExpoPush\PushTicket\PushTicketList;
use Dru1x\ExpoPush\PushTicket\PushTicketDetails;
use Dru1x\ExpoPush\PushTicket\PushTicketErrorCode;
use Dru1x\ExpoPush\PushTicket\SuccessfulPushTicket;
use Dru1x\ExpoPush\PushToken\PushToken;
use Dru1x\ExpoPush\Support\PushStatus;
use InvalidArgumentException;
use JsonException;
use OverflowException;
use Saloon\Contracts\Body\HasBody;
use Saloon\Enums\Method;
use Saloon\Http\Request;
use Saloon\Http\Response;
use Saloon\Traits\Plugins\AcceptsJson;
use UnexpectedValueException;

final class SendNotificationsRequest extends Request implements HasBody
{
    use AcceptsJson;
    use HasJsonBody;
    use CompressesBody;

    public const MAX_NOTIFICATION_COUNT = 100;
    public const MAX_MESSAGE_DATA_BYTES = 4096;

    protected Method $method = Method::POST;

    public function __construct(protected readonly PushMessageList $pushMessages) {}

    public function resolveEndpoint(): string
    {
        return '/send';
    }

    // DTO ----

    /**
     * @inheritDoc
     *
     * @param Response $response
     *
     * @return PushTicketList
     * @throws UnexpectedValueException If the response body could not be decoded, or doesn't contain one valid ticket per token
     */
    public function createDtoFromResponse(Response $response): PushTicketList
    {
        try {
            $data = $response->json('data');
        } catch (JsonException $exception) {
            throw new UnexpectedValueException(
                message: "Response could not be decoded: {$exception->getMessage()}",
                previous: $exception,
            );
        }

        if (!is_array($data) || !array_is_list($data)) {
            throw new UnexpectedValueException('Response did not contain a list of push tickets');
        }

        $tokens = $this->pushMessages->getTokens();

        // Tickets are matched to tokens by position, so a count mismatch means none of them can be trusted
        if (count($data) !== $tokens->count()) {
            throw new UnexpectedValueException(
                "Response contained " . count($data) . " push tickets for {$tokens->count()} push tokens",
            );
        }

        $tickets = new PushTicketList();

        foreach ($data as $index => $ticketData) {

            if (!is_array($ticketData)) {
                throw new UnexpectedValueException("Push ticket at index $index is not an object");
            }

            // Get the corresponding token and parse the ticket status
            $token  = $tokens->get($index);
            $status = is_string($ticketData['status'] ?? null) ? PushStatus::tryFrom($ticketData['status']) : null;

            // Instantiate and add a ticket to the collection based on the status
            $tickets->push(match ($status) {
                PushStatus::Ok    => $this->makeSuccessfulPushTicket($token, $ticketData, $index),
                PushStatus::Error => $this->makeFailedPushTicket($token, $ticketData),
                null              => throw new UnexpectedValueException(
                    "Push ticket at index $index has an unrecognised status: " . json_encode($ticketData['status'] ?? null),
                ),
            });
        }

        return $tickets;
    }

    /**
     * Make a SuccessfulPushTicket from the given data
     *
     * @param PushToken            $token
     * @param array<string, mixed> $data
     * @param int                  $index
     *
     * @return SuccessfulPushTicket
     * @throws UnexpectedValueException If the ticket has no receipt ID
     */
    protected function makeSuccessfulPushTicket(PushToken $token, array $data, int $index): SuccessfulPushTicket
    {
        $receiptId = $data['id'] ?? null;

        if (!is_string($receiptId) || $receiptId === '') {
            throw new UnexpectedValueException("Push ticket at index $index has no receipt ID");
        }

        return new SuccessfulPushTicket(
            token: $token,
            receiptId: $receiptId,
        );
    }

    /**
     * Make a FailedPushTicket from the given data
     *
     * Parsing is lenient: a missing message becomes an empty string, and malformed details are ignored.
     *
     * @param PushToken            $token
     * @param array<string, mixed> $data
     *
     * @return FailedPushTicket
     */
    protected function makeFailedPushTicket(PushToken $token, array $data): FailedPushTicket
    {
        $message      = $data['message'] ?? null;
        $details      = is_array($data['details'] ?? null) ? $data['details'] : [];
        $detailsError = $details['error'] ?? null;

        return new FailedPushTicket(
            token: $token,
            message: is_string($message) ? $message : '',
            details: new PushTicketDetails(
                error: is_string($detailsError)
                    ? PushTicketErrorCode::tryFrom($detailsError) ?? PushTicketErrorCode::Unknown
                    : PushTicketErrorCode::Unknown,
                expoPushToken: $this->parseDetailsToken($details['expoPushToken'] ?? null),
            ),
        );
    }

    /**
     * Parse the token included in an error's details, ignoring it if it isn't valid
     */
    protected function parseDetailsToken(mixed $value): ?PushToken
    {
        if (!is_string($value) || $value === '') {
            return null;
        }

        try {
            return new PushToken($value);
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    // Internals ----

    /**
     * @return array<int, PushMessage>
     */
    protected function defaultBody(): array
    {
        $this->preventTooManyMessages();
        $this->preventTooMuchMessageData();

        return $this->pushMessages->toArray();
    }

    /**
     * Prevent the max number of notifications per request being exceeded
     *
     * @return void
     */
    protected function preventTooManyMessages(): void
    {
        if ($this->pushMessages->notificationCount() > self::MAX_NOTIFICATION_COUNT) {
            throw new OverflowException(
                "Cannot send more than " . self::MAX_NOTIFICATION_COUNT . " notifications per request",
            );
        }
    }

    /**
     * Prevent the data field of any message being larger than the limit
     *
     * @return void
     */
    protected function preventTooMuchMessageData(): void
    {
        foreach ($this->pushMessages as $pushMessage) {
            // If there's no data in the push message, there's nothing to do
            if (!$pushMessage->data) {
                continue;
            }

            try {
                // Calculate the size of the data field when converted to JSON
                $dataBytes = strlen(
                    json_encode($pushMessage->data, flags: JSON_THROW_ON_ERROR | $this->jsonFormattingFlags()),
                );
            } catch (JsonException $e) {
                throw new InvalidArgumentException(
                    "Push message data could not be encoded as JSON: {$e->getMessage()}",
                );
            }

            // Check the size of the included data
            if ($dataBytes > self::MAX_MESSAGE_DATA_BYTES) {
                throw new OverflowException(
                    "Individual push message data cannot be larger than " . self::MAX_MESSAGE_DATA_BYTES . " bytes",
                );
            }
        }
    }
}
