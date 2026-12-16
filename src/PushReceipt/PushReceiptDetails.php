<?php

namespace Dru1x\ExpoPush\PushReceipt;

use Dru1x\ExpoPush\PushToken\PushToken;
use Dru1x\ExpoPush\Support\ConvertsToJson;
use JsonSerializable;

final readonly class PushReceiptDetails implements JsonSerializable
{
    use ConvertsToJson;

    /**
     * @param PushReceiptErrorCode  $error The error code, or `Unknown` if Expo sent one this SDK doesn't recognise
     * @param PushToken|null       $expoPushToken The token the error relates to, if Expo included a valid one
     * @param string|null          $rawError The `details.error` value exactly as Expo sent it, if any
     * @param array<string, mixed> $raw The whole `details` object exactly as Expo sent it
     */
    public function __construct(
        public PushReceiptErrorCode $error,
        public ?PushToken $expoPushToken,
        public ?string $rawError = null,
        public array $raw = [],
    ) {}

    // JsonSerializable ----

    /**
     * Serialise to the same shape as Expo's `details` object, keeping any fields this SDK doesn't model
     *
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return [
            ...$this->raw,
            'error'         => $this->rawError ?? $this->error->value,
            'expoPushToken' => $this->expoPushToken,
        ];
    }
}
