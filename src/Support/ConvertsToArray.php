<?php

namespace Dru1x\ExpoPush\Support;

/**
 * @internal Not part of the public API: this may change in any release without notice.
 */
trait ConvertsToArray
{
    /**
     * Convert this object to an array
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return get_object_vars($this);
    }
}
