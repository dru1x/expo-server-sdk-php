<?php

namespace Dru1x\ExpoPush\Support;

/**
 * @internal Not part of the public API: this may change in any release without notice.
 */
trait ConvertsFromArray
{
    /**
     * Create an object from an array
     *
     * @param array<mixed> $data
     */
    public static function fromArray(array $data): static
    {
        return new static(...$data);
    }
}
