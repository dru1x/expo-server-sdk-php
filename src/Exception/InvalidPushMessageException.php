<?php

namespace Dru1x\ExpoPush\Exception;

use InvalidArgumentException;
use Throwable;

/**
 * Thrown before anything is sent when a push message in a batch can't be sent
 */
final class InvalidPushMessageException extends InvalidArgumentException
{
    /**
     * @param int       $messageIndex The index of the invalid message in the batch passed to `sendNotifications()`
     * @param Throwable $previous The validation failure
     */
    public function __construct(public readonly int $messageIndex, Throwable $previous)
    {
        parent::__construct(
            message: "Push message at index {$messageIndex} is invalid: {$previous->getMessage()}",
            previous: $previous,
        );
    }
}
