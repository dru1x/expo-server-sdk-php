<?php

namespace Dru1x\ExpoPush\Request;

use Dru1x\ExpoPush\PushReceipt\FailedPushReceipt;
use Dru1x\ExpoPush\PushReceipt\PushReceiptDetails;
use Dru1x\ExpoPush\PushReceipt\PushReceiptErrorCode;
use Dru1x\ExpoPush\PushReceipt\PushReceiptIdList;
use Dru1x\ExpoPush\PushReceipt\PushReceiptMap;
use Dru1x\ExpoPush\PushReceipt\SuccessfulPushReceipt;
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

final class GetReceiptsRequest extends Request implements HasBody
{
    use AcceptsJson;
    use HasJsonBody;
    use CompressesBody;

    public const MAX_RECEIPT_COUNT = 1000;

    protected Method $method = Method::POST;

    public function __construct(protected readonly PushReceiptIdList $pushReceiptIds) {}

    public function resolveEndpoint(): string
    {
        return '/getReceipts';
    }

    // DTO ----

    /**
     * @inheritDoc
     *
     * @param Response $response
     *
     * @return PushReceiptMap Receipts keyed by their ID; receipts that are not yet ready are omitted by Expo
     * @throws UnexpectedValueException If the response body could not be decoded, or contains an invalid receipt
     */
    public function createDtoFromResponse(Response $response): PushReceiptMap
    {
        try {
            $data = $response->json('data');
        } catch (JsonException $exception) {
            throw new UnexpectedValueException(
                message: "Response could not be decoded: {$exception->getMessage()}",
                previous: $exception,
            );
        }

        if (!is_array($data)) {
            throw new UnexpectedValueException('Response did not contain a map of push receipts');
        }

        $receipts = new PushReceiptMap();

        foreach ($data as $id => $receiptData) {

            $id = (string) $id;

            if (!is_array($receiptData)) {
                throw new UnexpectedValueException("Push receipt '$id' is not an object");
            }

            // Parse the receipt status
            $status = is_string($receiptData['status'] ?? null) ? PushStatus::tryFrom($receiptData['status']) : null;

            $receipts->put($id, match ($status) {
                PushStatus::Ok    => $this->makeSuccessfulPushReceipt($id),
                PushStatus::Error => $this->makeFailedPushReceipt($id, $receiptData),
                null              => throw new UnexpectedValueException(
                    "Push receipt '$id' has an unrecognised status: " . json_encode($receiptData['status'] ?? null),
                ),
            });
        }

        return $receipts;
    }

    /**
     * Make a SuccessfulPushReceipt from the given receipt ID
     *
     * @param string $id
     *
     * @return SuccessfulPushReceipt
     */
    protected function makeSuccessfulPushReceipt(string $id): SuccessfulPushReceipt
    {
        return new SuccessfulPushReceipt(
            id: $id,
        );
    }

    /**
     * Make a FailedPushReceipt from the given data
     *
     * Parsing is lenient: a missing message becomes an empty string, and malformed details are ignored.
     *
     * @param string               $id
     * @param array<string, mixed> $data
     *
     * @return FailedPushReceipt
     */
    protected function makeFailedPushReceipt(string $id, array $data): FailedPushReceipt
    {
        $message      = $data['message'] ?? null;
        $details      = is_array($data['details'] ?? null) ? $data['details'] : [];
        $detailsError = $details['error'] ?? null;

        return new FailedPushReceipt(
            id: $id,
            message: is_string($message) ? $message : '',
            details: new PushReceiptDetails(
                error: is_string($detailsError)
                    ? PushReceiptErrorCode::tryFrom($detailsError) ?? PushReceiptErrorCode::Unknown
                    : PushReceiptErrorCode::Unknown,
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
     * @return array{ids: array<int, string>}
     */
    protected function defaultBody(): array
    {
        $this->preventTooManyReceipts();

        return [
            'ids' => $this->pushReceiptIds->toArray(),
        ];
    }

    /**
     * Prevent the max number of receipts per request being exceeded
     *
     * @return void
     */
    protected function preventTooManyReceipts(): void
    {
        if ($this->pushReceiptIds->count() > self::MAX_RECEIPT_COUNT) {
            throw new OverflowException(
                "Cannot send more than " . self::MAX_RECEIPT_COUNT . " push receipt IDs per request",
            );
        }
    }
}
