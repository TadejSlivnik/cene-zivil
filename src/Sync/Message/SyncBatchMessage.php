<?php

namespace App\Sync\Message;

/**
 * Fetches and stores one batch of a sync run, then queues the next one. Routed to the async transport.
 */
final readonly class SyncBatchMessage
{
    public function __construct(
        public int $runId,
        public int $cursor,
        /** Failed fetches of this cursor so far. */
        public int $attempt = 0,
    ) {
    }
}
