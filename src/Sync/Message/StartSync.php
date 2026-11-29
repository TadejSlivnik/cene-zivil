<?php

namespace App\Sync\Message;

/**
 * Starts a new run of a shop's sync. Handled where it is dispatched (by the scheduler worker, or by `app:sync`).
 */
final readonly class StartSync implements \Stringable
{
    public function __construct(
        /** A Product::SOURCE_* constant. */
        public string $source,
    ) {
    }

    /** Shown by `debug:scheduler`. */
    public function __toString(): string
    {
        return $this->source;
    }
}
